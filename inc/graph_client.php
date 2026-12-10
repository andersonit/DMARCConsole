<?php
/**
 * DMARCConsole Microsoft Graph client (Phase 3.37).
 *
 * Minimal REST client for the delegated mailbox access the report
 * fetcher needs: list unread messages in the Inbox, fetch a message's
 * raw MIME content, and file it afterwards (move to a folder, mark
 * read, or delete). Plain curl, no SDK — the same dependency-free
 * approach as the rest of the codebase.
 *
 * Authentication is OAuth 2.0 delegated with a long-lived refresh
 * token (scope: Mail.ReadWrite + offline_access), obtained through the
 * panel's connect flow (admin/oauth/microsoft_callback.php). Access
 * tokens are cached by the caller through the token store callbacks:
 *
 *   $store = [
 *     'load' => function () { return ['refresh_token' => ..., 'access_token' => ..., 'expires_at' => ...]; },
 *     'save' => function ($tokens) { ... persist all three ... },
 *   ];
 *
 * Microsoft rotates the refresh token on use; every successful refresh
 * is saved through the store so the next run uses the current one.
 */

class DmarcGraphClient {
    private $tenant_id;
    private $client_id;
    private $client_secret;
    private $store;
    private $mailbox_address = '';
    private $access_token = null;

    const GRAPH_BASE = 'https://graph.microsoft.com/v1.0';
    // Mail.ReadWrite covers the signed-in user's own mailbox;
    // Mail.ReadWrite.Shared covers reading AND filing (moves) in a
    // shared mailbox that user has access to. (Mail.Read.Shared is the
    // read-only variant — not enough, the fetcher files messages.)
    // openid/profile yield an id_token whose claims name the connected
    // account — the /me profile read is NOT guaranteed with mail-only
    // tokens, so identity comes from the token, not an API call.
    const SCOPE = 'openid profile https://graph.microsoft.com/Mail.ReadWrite https://graph.microsoft.com/Mail.ReadWrite.Shared offline_access';

    /**
     * $mailbox_address: empty reads the signed-in user's own mailbox
     * (/me); an address reads that shared mailbox instead
     * (/users/<address>), which requires the signed-in user to have
     * access to it (e.g. Full Access in Exchange) and the
     * Mail.ReadWrite.Shared scope above.
     */
    public function __construct($tenant_id, $client_id, $client_secret, array $store, $mailbox_address = '') {
        $this->tenant_id = $tenant_id;
        $this->client_id = $client_id;
        $this->client_secret = $client_secret;
        $this->store = $store;
        $this->mailbox_address = trim((string)$mailbox_address);
    }

    /** Path prefix for mailbox operations: /me or /users/<address>. */
    private function base() {
        return $this->mailbox_address === ''
            ? '/me'
            : '/users/' . rawurlencode($this->mailbox_address);
    }

    /** Token endpoint for this tenant. */
    public function token_url() {
        return 'https://login.microsoftonline.com/' . rawurlencode($this->tenant_id) . '/oauth2/v2.0/token';
    }

    /** Authorize endpoint for this tenant. */
    public function authorize_url() {
        return 'https://login.microsoftonline.com/' . rawurlencode($this->tenant_id) . '/oauth2/v2.0/authorize';
    }

    /**
     * Return a valid access token, refreshing (and persisting the
     * rotated refresh token) when the cached one is missing or expiring
     * within 60 seconds.
     */
    public function access_token() {
        if ($this->access_token !== null) {
            return $this->access_token;
        }
        $tokens = ($this->store['load'])();
        if (!empty($tokens['access_token']) && intval($tokens['expires_at'] ?? 0) > time() + 60) {
            $this->access_token = $tokens['access_token'];
            return $this->access_token;
        }
        if (empty($tokens['refresh_token'])) {
            throw new Exception('Microsoft account is not connected (no refresh token stored).');
        }
        $response = $this->http_form($this->token_url(), [
            'client_id' => $this->client_id,
            'client_secret' => $this->client_secret,
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'scope' => self::SCOPE,
        ]);
        $this->persist_token_response($response, $tokens);
        return $this->access_token;
    }

    /** Exchange an authorization code for the initial token set. */
    public function exchange_code($code, $redirect_uri) {
        $tokens = ($this->store['load'])();
        $response = $this->http_form($this->token_url(), [
            'client_id' => $this->client_id,
            'client_secret' => $this->client_secret,
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirect_uri,
            'scope' => self::SCOPE,
        ]);
        $this->persist_token_response($response, $tokens);
        return $response;
    }

    private function persist_token_response($response, $previous) {
        if (!is_array($response) || empty($response['access_token'])) {
            $detail = $response['error_description'] ?? $response['error'] ?? 'no access_token in response';
            throw new Exception('Microsoft token request failed: ' . $detail);
        }
        $this->access_token = $response['access_token'];
        ($this->store['save'])([
            'refresh_token' => $response['refresh_token'] ?? ($previous['refresh_token'] ?? ''),
            'access_token' => $response['access_token'],
            'expires_at' => time() + intval($response['expires_in'] ?? 3600),
        ]);
    }

    /** POST an application/x-www-form-urlencoded form; returns decoded JSON. */
    private function http_form($url, array $fields) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new Exception('Microsoft token request failed (network): ' . $error);
        }
        $decoded = json_decode($body, true);
        if ($status >= 400) {
            $detail = $decoded['error_description'] ?? $decoded['error'] ?? ('HTTP ' . $status);
            throw new Exception('Microsoft token request failed: ' . $detail);
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Authenticated Graph request. Returns the decoded JSON body (or the
     * raw body when $raw is true). Throws on HTTP >= 400 with the Graph
     * error message.
     */
    public function request($method, $path, $body = null, $raw = false) {
        $url = ($path[0] === '/') ? self::GRAPH_BASE . $path : $path;
        $ch = curl_init($url);
        $headers = ['Authorization: Bearer ' . $this->access_token()];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        if (!$raw) {
            $headers[] = 'Accept: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $response_body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response_body === false) {
            throw new Exception('Microsoft Graph request failed (network): ' . $error);
        }
        if ($status >= 400) {
            $decoded = json_decode($response_body, true);
            $detail = $decoded['error']['message'] ?? ('HTTP ' . $status);
            throw new Exception('Microsoft Graph request failed: ' . $detail);
        }
        if ($raw) {
            return $response_body;
        }
        if ($response_body === '') {
            return [];
        }
        $decoded = json_decode($response_body, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** All top-level mail folders: list of ['id' =>, 'displayName' =>]. */
    public function list_folders() {
        $result = $this->request('GET', $this->base() . '/mailFolders?$top=100&$select=id,displayName');
        return $result['value'] ?? [];
    }

    /** Find a top-level folder id by display name (case-insensitive). */
    public function find_folder_id($display_name) {
        foreach ($this->list_folders() as $folder) {
            if (isset($folder['displayName']) && strcasecmp($folder['displayName'], $display_name) === 0) {
                return $folder['id'];
            }
        }
        return null;
    }

    /** Create a top-level mail folder; returns its id. */
    public function create_folder($display_name) {
        $result = $this->request('POST', $this->base() . '/mailFolders', ['displayName' => $display_name]);
        if (empty($result['id'])) {
            throw new Exception('Microsoft Graph did not return an id for the new folder "' . $display_name . '".');
        }
        return $result['id'];
    }

    /** Find a folder by name, creating it when missing. */
    public function ensure_folder_id($display_name) {
        $id = $this->find_folder_id($display_name);
        return $id !== null ? $id : $this->create_folder($display_name);
    }

    /** Child folders of a parent folder: list of ['id' =>, 'displayName' =>]. */
    public function list_child_folders($parent_id) {
        $result = $this->request('GET', $this->base() . '/mailFolders/' . rawurlencode($parent_id) . '/childFolders?$top=100&$select=id,displayName');
        return $result['value'] ?? [];
    }

    /** Find a child folder id by display name (case-insensitive). */
    public function find_child_folder_id($parent_id, $display_name) {
        foreach ($this->list_child_folders($parent_id) as $folder) {
            if (isset($folder['displayName']) && strcasecmp($folder['displayName'], $display_name) === 0) {
                return $folder['id'];
            }
        }
        return null;
    }

    /** Create a child folder under a parent folder; returns its id. */
    public function create_child_folder($parent_id, $display_name) {
        $result = $this->request('POST', $this->base() . '/mailFolders/' . rawurlencode($parent_id) . '/childFolders', ['displayName' => $display_name]);
        if (empty($result['id'])) {
            throw new Exception('Microsoft Graph did not return an id for the new folder "' . $display_name . '".');
        }
        return $result['id'];
    }

    /** Find a child folder by name, creating it when missing. */
    public function ensure_child_folder_id($parent_id, $display_name) {
        $id = $this->find_child_folder_id($parent_id, $display_name);
        return $id !== null ? $id : $this->create_child_folder($parent_id, $display_name);
    }

    /**
     * Messages in a folder received before an ISO-8601 cutoff, oldest
     * first. $folder_ref is a folder id or a well-known name ('inbox',
     * 'deleteditems'). When $seen_only, only read messages match.
     * Returns up to $limit entries of ['id' =>, 'receivedDateTime' =>].
     */
    public function list_old_messages($folder_ref, $cutoff_iso, $seen_only, $limit = 100) {
        $filter = 'receivedDateTime lt ' . $cutoff_iso;
        if ($seen_only) {
            $filter .= ' and isRead eq true';
        }
        $path = $this->base() . '/mailFolders/' . rawurlencode($folder_ref) . '/messages'
            . '?$filter=' . rawurlencode($filter)
            . '&$select=id,receivedDateTime'
            . '&$orderby=' . rawurlencode('receivedDateTime asc')
            . '&$top=' . intval($limit);
        $result = $this->request('GET', $path);
        return $result['value'] ?? [];
    }

    /** Permanently delete a message (does not pass through Deleted Items). */
    public function permanent_delete_message($message_id) {
        $this->request('POST', $this->base() . '/messages/' . rawurlencode($message_id) . '/permanentDelete');
    }

    /**
     * Unread messages in a folder, oldest first.
     * Returns list of ['id' =>, 'subject' =>].
     */
    public function list_unread($folder_id, $limit = 50) {
        $path = $this->base() . '/mailFolders/' . rawurlencode($folder_id) . '/messages'
            . '?$filter=' . rawurlencode('isRead eq false')
            . '&$select=id,subject'
            . '&$orderby=' . rawurlencode('receivedDateTime asc')
            . '&$top=' . intval($limit);
        $result = $this->request('GET', $path);
        return $result['value'] ?? [];
    }

    /** The message's full raw MIME content. */
    public function get_message_mime($message_id) {
        return $this->request('GET', $this->base() . '/messages/' . rawurlencode($message_id) . '/$value', null, true);
    }

    public function mark_read($message_id) {
        $this->request('PATCH', $this->base() . '/messages/' . rawurlencode($message_id), ['isRead' => true]);
    }

    public function move_message($message_id, $destination_folder_id) {
        $this->request('POST', $this->base() . '/messages/' . rawurlencode($message_id) . '/move', ['destinationId' => $destination_folder_id]);
    }

    public function delete_message($message_id) {
        $this->request('DELETE', $this->base() . '/messages/' . rawurlencode($message_id));
    }
}

/**
 * Token store backed by the admin_settings table (mysqli handle), in
 * the shape DmarcGraphClient consumes. Shared by the panel connect flow
 * and the CLI fetcher so token rotation persists identically in both.
 */
function dmarc_ms_token_store_mysqli($db) {
    $read = function () use ($db) {
        $tokens = ['refresh_token' => '', 'access_token' => '', 'expires_at' => 0];
        $result = $db->query("SELECT setting_key, setting_value FROM admin_settings WHERE setting_key IN ('ms_refresh_token', 'ms_access_token', 'ms_token_expires')");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                if ($row['setting_key'] === 'ms_refresh_token') {
                    $tokens['refresh_token'] = (string)$row['setting_value'];
                } elseif ($row['setting_key'] === 'ms_access_token') {
                    $tokens['access_token'] = (string)$row['setting_value'];
                } elseif ($row['setting_key'] === 'ms_token_expires') {
                    $tokens['expires_at'] = intval($row['setting_value']);
                }
            }
        }
        return $tokens;
    };
    $write = function ($tokens) use ($db) {
        $values = [
            'ms_refresh_token' => (string)($tokens['refresh_token'] ?? ''),
            'ms_access_token' => (string)($tokens['access_token'] ?? ''),
            'ms_token_expires' => (string)intval($tokens['expires_at'] ?? 0),
        ];
        $stmt = $db->prepare("
            INSERT INTO admin_settings (setting_key, setting_value, setting_type, updated_at)
            VALUES (?, ?, 'string', NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ");
        foreach ($values as $key => $value) {
            $stmt->bind_param('ss', $key, $value);
            $stmt->execute();
        }
        $stmt->close();
    };
    return ['load' => $read, 'save' => $write];
}
