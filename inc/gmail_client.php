<?php
/**
 * DMARCConsole Gmail API client (Phase 3.38).
 *
 * Minimal REST client for the delegated mailbox access the report
 * fetcher needs: list unread messages in the Inbox, fetch a message's
 * raw MIME content, and file it afterwards. Plain curl, no SDK — the
 * same dependency-free approach as the Microsoft Graph client.
 *
 * Authentication is OAuth 2.0 delegated with a long-lived refresh
 * token (scope: gmail.modify + openid/email), obtained through the
 * panel's connect flow (admin/oauth/google_callback.php). Access
 * tokens are cached by the caller through the token store callbacks:
 *
 *   $store = [
 *     'load' => function () { return ['refresh_token' => ..., 'access_token' => ..., 'expires_at' => ...]; },
 *     'save' => function ($tokens) { ... persist all three ... },
 *   ];
 *
 * Google does not rotate refresh tokens on use (the stored one stays
 * valid until revoked), but the persistence path is identical to the
 * Graph client's so both sources behave the same way.
 *
 * Filing model: Gmail has labels instead of folders. move_to:<name>
 * applies the label "DMARCConsole/<name>" (created on first use) and
 * removes the message from the Inbox; the nightly cleanup ages mail
 * out of those labels. The gmail.modify scope deliberately excludes
 * permanent deletion — the 'delete' filing action and the cleanup
 * TRASH messages instead, and Google empties the trash automatically
 * after 30 days.
 */

class DmarcGmailClient {
    private $client_id;
    private $client_secret;
    private $store;
    private $access_token = null;

    const API_BASE = 'https://gmail.googleapis.com/gmail/v1';
    const SCOPE = 'openid email https://www.googleapis.com/auth/gmail.modify';
    const LABEL_PREFIX = 'DMARCConsole/';

    public function __construct($client_id, $client_secret, array $store) {
        $this->client_id = $client_id;
        $this->client_secret = $client_secret;
        $this->store = $store;
    }

    /** Path prefix for mailbox operations (the signed-in account). */
    private function base() {
        return '/users/me';
    }

    /** Token endpoint. */
    public function token_url() {
        return 'https://oauth2.googleapis.com/token';
    }

    /** Authorize endpoint. */
    public function authorize_url() {
        return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    /**
     * Return a valid access token, refreshing when the cached one is
     * missing or expiring within 60 seconds.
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
            throw new Exception('Gmail account is not connected (no refresh token stored).');
        }
        $response = $this->http_form($this->token_url(), [
            'client_id' => $this->client_id,
            'client_secret' => $this->client_secret,
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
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
        ]);
        $this->persist_token_response($response, $tokens);
        return $response;
    }

    private function persist_token_response($response, $previous) {
        if (!is_array($response) || empty($response['access_token'])) {
            $detail = $response['error_description'] ?? $response['error'] ?? 'no access_token in response';
            throw new Exception('Google token request failed: ' . $detail);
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
            throw new Exception('Google token request failed (network): ' . $error);
        }
        $decoded = json_decode($body, true);
        if ($status >= 400) {
            $detail = $decoded['error_description'] ?? $decoded['error'] ?? ('HTTP ' . $status);
            throw new Exception('Google token request failed: ' . $detail);
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Authenticated Gmail API request. Returns the decoded JSON body.
     * Throws on HTTP >= 400 with the Google error message.
     */
    public function request($method, $path, $body = null) {
        $url = ($path[0] === '/') ? self::API_BASE . $path : $path;
        $ch = curl_init($url);
        $headers = ['Authorization: Bearer ' . $this->access_token(), 'Accept: application/json'];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $response_body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response_body === false) {
            throw new Exception('Gmail API request failed (network): ' . $error);
        }
        if ($status >= 400) {
            $decoded = json_decode($response_body, true);
            $detail = $decoded['error']['message'] ?? ('HTTP ' . $status);
            throw new Exception('Gmail API request failed: ' . $detail);
        }
        if ($response_body === '') {
            return [];
        }
        $decoded = json_decode($response_body, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Unread messages in the Inbox, oldest first.
     * Returns a list of message ids (strings).
     */
    public function list_unread($limit = 50) {
        $path = $this->base() . '/messages?q=' . rawurlencode('is:unread in:inbox')
            . '&maxResults=' . intval($limit);
        $result = $this->request('GET', $path);
        $ids = [];
        foreach (($result['messages'] ?? []) as $message) {
            if (!empty($message['id'])) {
                $ids[] = $message['id'];
            }
        }
        // Gmail returns newest first; the fetcher works oldest first.
        return array_reverse($ids);
    }

    /** The message's full raw MIME content (decoded from base64url). */
    public function get_message_mime($message_id) {
        $result = $this->request('GET', $this->base() . '/messages/' . rawurlencode($message_id) . '?format=raw');
        $raw = $result['raw'] ?? '';
        $decoded = base64_decode(strtr($raw, '-_', '+/'), true);
        if ($decoded === false) {
            throw new Exception('Gmail API returned an undecodable raw message.');
        }
        return $decoded;
    }

    /** Add and/or remove labels on a message. */
    public function modify_labels($message_id, array $add_label_ids, array $remove_label_ids) {
        $body = [];
        if (!empty($add_label_ids)) {
            $body['addLabelIds'] = array_values($add_label_ids);
        }
        if (!empty($remove_label_ids)) {
            $body['removeLabelIds'] = array_values($remove_label_ids);
        }
        if (empty($body)) {
            return;
        }
        $this->request('POST', $this->base() . '/messages/' . rawurlencode($message_id) . '/modify', $body);
    }

    public function mark_read($message_id) {
        $this->modify_labels($message_id, [], ['UNREAD']);
    }

    /** Move a message to the trash (Google purges trash after 30 days). */
    public function trash_message($message_id) {
        $this->request('POST', $this->base() . '/messages/' . rawurlencode($message_id) . '/trash');
    }

    /** All labels in the mailbox: list of ['id' =>, 'name' =>]. */
    public function list_labels() {
        $result = $this->request('GET', $this->base() . '/labels');
        return $result['labels'] ?? [];
    }

    /** Find a label id by name (case-insensitive). */
    public function find_label_id($name) {
        foreach ($this->list_labels() as $label) {
            if (isset($label['name']) && strcasecmp($label['name'], $name) === 0) {
                return $label['id'];
            }
        }
        return null;
    }

    /** Create a label; returns its id. Nested names ("A/B") are fine. */
    public function create_label($name) {
        $result = $this->request('POST', $this->base() . '/labels', [
            'name' => $name,
            'labelListVisibility' => 'labelShow',
            'messageListVisibility' => 'show',
        ]);
        if (empty($result['id'])) {
            throw new Exception('Gmail API did not return an id for the new label "' . $name . '".');
        }
        return $result['id'];
    }

    /** Find a label by name, creating it when missing. */
    public function ensure_label_id($name) {
        $id = $this->find_label_id($name);
        return $id !== null ? $id : $this->create_label($name);
    }

    /**
     * Message ids carrying a label (a label id, or a system label such
     * as INBOX) received before a date (Y/m/d), oldest first. When
     * $seen_only, only read messages match. Returns up to $limit ids.
     * Gmail search dates are day-granular, like IMAP's BEFORE.
     */
    public function list_old_messages($label_id, $cutoff_ymd, $seen_only, $limit = 100) {
        $query = 'before:' . $cutoff_ymd . ($seen_only ? ' is:read' : '');
        $path = $this->base() . '/messages?labelIds=' . rawurlencode($label_id)
            . '&q=' . rawurlencode($query)
            . '&maxResults=' . intval($limit);
        $result = $this->request('GET', $path);
        $ids = [];
        foreach (($result['messages'] ?? []) as $message) {
            if (!empty($message['id'])) {
                $ids[] = $message['id'];
            }
        }
        return array_reverse($ids);
    }
}

/**
 * Token store backed by the admin_settings table (mysqli handle), in
 * the shape DmarcGmailClient consumes. Shared by the panel connect flow
 * and the CLI fetcher so tokens persist identically in both.
 */
function dmarc_google_token_store_mysqli($db) {
    $read = function () use ($db) {
        $tokens = ['refresh_token' => '', 'access_token' => '', 'expires_at' => 0];
        $result = $db->query("SELECT setting_key, setting_value FROM admin_settings WHERE setting_key IN ('google_refresh_token', 'google_access_token', 'google_token_expires')");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                if ($row['setting_key'] === 'google_refresh_token') {
                    $tokens['refresh_token'] = (string)$row['setting_value'];
                } elseif ($row['setting_key'] === 'google_access_token') {
                    $tokens['access_token'] = (string)$row['setting_value'];
                } elseif ($row['setting_key'] === 'google_token_expires') {
                    $tokens['expires_at'] = intval($row['setting_value']);
                }
            }
        }
        return $tokens;
    };
    $write = function ($tokens) use ($db) {
        $values = [
            'google_refresh_token' => (string)($tokens['refresh_token'] ?? ''),
            'google_access_token' => (string)($tokens['access_token'] ?? ''),
            'google_token_expires' => (string)intval($tokens['expires_at'] ?? 0),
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
