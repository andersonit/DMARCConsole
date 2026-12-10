<?php
/**
 * API: summary recipients.
 *
 *   GET  /api/v1/recipients.php    list recipients with their domain
 *                                  subscriptions
 *   POST /api/v1/recipients.php    {"email": "...", "name": "...",
 *                                   "frequency": "daily"|"weekly",
 *                                   "domain_ids": [1, 2]}
 *                                  Recipients created through the API
 *                                  are enabled and verified, exactly
 *                                  like recipients an admin adds in
 *                                  the panel.
 */

require_once __DIR__ . '/bootstrap.php';

function api_recipient_shape($conn, $row) {
    $domainIds = [];
    $stmt = $conn->prepare('SELECT domain_id FROM dmarc_recipient_domains WHERE recipient_id = ? ORDER BY domain_id');
    $stmt->bind_param('i', $row['id']);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($d = $res->fetch_row()) {
        $domainIds[] = intval($d[0]);
    }
    $stmt->close();
    return [
        'id' => intval($row['id']),
        'email' => $row['email'],
        'name' => $row['recipient_name'],
        'frequency' => $row['report_frequency'],
        'enabled' => (bool)$row['enabled'],
        'verified' => (bool)$row['verified'],
        'domain_ids' => $domainIds,
    ];
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $rows = [];
    $result = $conn->query('SELECT id, email, recipient_name, report_frequency, enabled, verified FROM dmarc_recipients ORDER BY email');
    while ($row = $result->fetch_assoc()) {
        $rows[] = api_recipient_shape($conn, $row);
    }
    api_out($rows, 200, ['count' => count($rows)]);
}

if ($method === 'POST') {
    $body = api_body();
    $email = trim($body['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 64) {
        api_fail(422, 'invalid_email', 'Provide a valid email address in "email".');
    }
    $name = trim($body['name'] ?? '');
    $frequency = $body['frequency'] ?? 'weekly';
    if (!in_array($frequency, ['daily', 'weekly'], true)) {
        api_fail(422, 'invalid_frequency', 'Frequency must be "daily" or "weekly".');
    }
    $domainIds = [];
    if (isset($body['domain_ids'])) {
        if (!is_array($body['domain_ids'])) {
            api_fail(422, 'invalid_domains', '"domain_ids" must be an array of domain ids.');
        }
        foreach ($body['domain_ids'] as $d) {
            $domainIds[] = intval($d);
        }
        $domainIds = array_values(array_unique($domainIds));
        foreach ($domainIds as $d) {
            $stmt = $conn->prepare('SELECT id FROM dmarc_domains WHERE id = ?');
            $stmt->bind_param('i', $d);
            $stmt->execute();
            $found = (bool)$stmt->get_result()->fetch_row();
            $stmt->close();
            if (!$found) {
                api_fail(422, 'unknown_domain', "Domain id $d does not exist.");
            }
        }
    }
    $stmt = $conn->prepare('SELECT id FROM dmarc_recipients WHERE email = ?');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    if ($exists) {
        api_fail(409, 'recipient_exists', 'A recipient with that email already exists.');
    }
    $stmt = $conn->prepare('INSERT INTO dmarc_recipients (email, recipient_name, report_frequency, enabled, verified, email_verified_at, created_time, updated_time) VALUES (?, ?, ?, 1, 1, NOW(), NOW(), NOW())');
    $stmt->bind_param('sss', $email, $name, $frequency);
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();
    if ($domainIds) {
        $stmt = $conn->prepare('INSERT INTO dmarc_recipient_domains (recipient_id, domain_id) VALUES (?, ?)');
        foreach ($domainIds as $d) {
            $stmt->bind_param('ii', $id, $d);
            $stmt->execute();
        }
        $stmt->close();
    }
    $stmt = $conn->prepare('SELECT id, email, recipient_name, report_frequency, enabled, verified FROM dmarc_recipients WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    api_out(api_recipient_shape($conn, $row), 201);
}

api_fail(405, 'method_not_allowed', 'Method not allowed on this endpoint.');
