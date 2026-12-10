<?php
/**
 * DMARCConsole raw MIME message parser (Phase 3.37).
 *
 * The IMAP fetcher walks messages with the c-client extension, but the
 * Microsoft Graph and Gmail API ingestion sources hand over the full raw
 * message instead. This parser turns a raw RFC 5322 message into the
 * same shapes the fetcher's classification logic consumes:
 *
 *   [
 *     'subject'     => string (MIME-decoded),
 *     'message_id'  => string|null (without angle brackets),
 *     'raw_headers' => string (the outer header block, as received),
 *     'parts'       => list of leaf parts, each:
 *       [
 *         'content_type' => 'application/octet-stream' (lowercase),
 *         'type'         => 'application',
 *         'subtype'      => 'octet-stream',
 *         'filename'     => string ('' when unnamed),
 *         'body'         => string (transfer-decoded),
 *       ]
 *   ]
 *
 * Deliberately small: report mail is simple (a body part plus one
 * attachment, occasionally a multipart/report forensic message). It
 * handles nested multiparts, base64 and quoted-printable encodings,
 * RFC 2047 header decoding, and RFC 2231-split parameters are NOT
 * supported (report senders do not use them).
 */

function dmarc_mime_parse_params($header_value) {
    // Split "value; a=1; b=\"two; still two\"" on semicolons outside quotes.
    $segments = [];
    $buf = '';
    $in_quotes = false;
    $len = strlen($header_value);
    for ($i = 0; $i < $len; $i++) {
        $ch = $header_value[$i];
        if ($ch === '"') {
            $in_quotes = !$in_quotes;
            $buf .= $ch;
        } elseif ($ch === ';' && !$in_quotes) {
            $segments[] = $buf;
            $buf = '';
        } else {
            $buf .= $ch;
        }
    }
    $segments[] = $buf;

    $main = trim(array_shift($segments));
    $params = [];
    foreach ($segments as $segment) {
        if (preg_match('/^\s*([A-Za-z0-9!#$&^_.+-]+)\s*=\s*(.*)$/', $segment, $m)) {
            $value = trim($m[2]);
            if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
                $value = stripcslashes(substr($value, 1, -1));
            }
            $params[strtolower($m[1])] = $value;
        }
    }
    return [$main, $params];
}

function dmarc_mime_parse_header_block($block) {
    // Unfold continuation lines, then split into lowercase-keyed fields.
    // Repeated headers keep the first value (all the fetcher reads are
    // singletons: Subject, Message-ID, Content-*).
    $headers = [];
    $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $block);
    foreach (preg_split('/\r\n|\r|\n/', $unfolded) as $line) {
        if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $line, $m)) {
            $key = strtolower($m[1]);
            if (!array_key_exists($key, $headers)) {
                $headers[$key] = trim($m[2]);
            }
        }
    }
    return $headers;
}

function dmarc_mime_split_head_body($raw) {
    $pos = strpos($raw, "\r\n\r\n");
    if ($pos !== false) {
        return [substr($raw, 0, $pos), substr($raw, $pos + 4)];
    }
    $pos = strpos($raw, "\n\n");
    if ($pos !== false) {
        return [substr($raw, 0, $pos), substr($raw, $pos + 2)];
    }
    return [$raw, ''];
}

function dmarc_mime_walk($headers, $body, &$parts) {
    [$content_type_main, $ct_params] = dmarc_mime_parse_params($headers['content-type'] ?? 'text/plain');
    $content_type = strtolower(trim($content_type_main));
    if ($content_type === '' || strpos($content_type, '/') === false) {
        $content_type = 'text/plain';
    }
    [$type, $subtype] = explode('/', $content_type, 2);

    if ($type === 'multipart' && !empty($ct_params['boundary'])) {
        $boundary = $ct_params['boundary'];
        // Segments: preamble, one per part, closing segment after "--b--".
        $segments = explode('--' . $boundary, $body);
        array_shift($segments); // preamble
        foreach ($segments as $segment) {
            if (strncmp($segment, '--', 2) === 0) {
                break; // closing delimiter; the rest is epilogue
            }
            // Strip the CRLF that frames each segment.
            if (strncmp($segment, "\r\n", 2) === 0) {
                $segment = substr($segment, 2);
            } elseif (strncmp($segment, "\n", 1) === 0) {
                $segment = substr($segment, 1);
            }
            if (substr($segment, -2) === "\r\n") {
                $segment = substr($segment, 0, -2);
            } elseif (substr($segment, -1) === "\n") {
                $segment = substr($segment, 0, -1);
            }
            if (trim($segment) === '') {
                continue;
            }
            [$seg_head, $seg_body] = dmarc_mime_split_head_body($segment);
            dmarc_mime_walk(dmarc_mime_parse_header_block($seg_head), $seg_body, $parts);
        }
        return;
    }

    $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
    if ($encoding === 'base64') {
        $decoded = base64_decode($body);
        $body = $decoded === false ? '' : $decoded;
    } elseif ($encoding === 'quoted-printable') {
        $body = quoted_printable_decode($body);
    }

    $filename = '';
    if (isset($headers['content-disposition'])) {
        [, $disp_params] = dmarc_mime_parse_params($headers['content-disposition']);
        if (!empty($disp_params['filename'])) {
            $filename = $disp_params['filename'];
        }
    }
    if ($filename === '' && !empty($ct_params['name'])) {
        $filename = $ct_params['name'];
    }
    if ($filename !== '' && function_exists('mb_decode_mimeheader')) {
        $filename = mb_decode_mimeheader($filename);
    }

    $parts[] = [
        'content_type' => $content_type,
        'type' => $type,
        'subtype' => $subtype,
        'filename' => $filename,
        'body' => $body,
    ];
}

function dmarc_parse_mime_message($raw) {
    [$head, $body] = dmarc_mime_split_head_body($raw);
    $headers = dmarc_mime_parse_header_block($head);

    $parts = [];
    dmarc_mime_walk($headers, $body, $parts);

    $subject = $headers['subject'] ?? '';
    if ($subject !== '' && function_exists('mb_decode_mimeheader')) {
        $subject = mb_decode_mimeheader($subject);
    }

    $message_id = null;
    if (!empty($headers['message-id']) && preg_match('/<([^>]+)>/', $headers['message-id'], $m)) {
        $message_id = trim($m[1]);
    }

    return [
        'subject' => $subject,
        'message_id' => $message_id,
        'raw_headers' => $head,
        'parts' => $parts,
    ];
}
