<?php
declare(strict_types=1);

/**
 * Firebase Cloud Messaging HTTP v1 integration.
 *
 * The service-account JSON is supplied only through the protected
 * FCM_SERVICE_ACCOUNT_JSON environment variable. Never commit credentials.
 */

function sm_fcm_ensure_schema(): void {
    static $ready = false;
    if ($ready) return;

    db()->exec('CREATE TABLE IF NOT EXISTS device_fcm_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        identifier_type VARCHAR(20) NOT NULL DEFAULT "token",
        token_value TEXT NOT NULL,
        platform VARCHAR(20) NOT NULL DEFAULT "android",
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        last_seen_at DATETIME NOT NULL,
        UNIQUE KEY uniq_device_fcm_token_hash (token_hash),
        INDEX idx_device_fcm_user_active (user_id, is_active),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    $identifierTypeColumn = db()->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = "device_fcm_tokens"
           AND COLUMN_NAME = "identifier_type"'
    );
    $identifierTypeColumn->execute();
    if ((int)$identifierTypeColumn->fetchColumn() === 0) {
        db()->exec('ALTER TABLE device_fcm_tokens ADD COLUMN identifier_type VARCHAR(20) NOT NULL DEFAULT "token" AFTER token_hash');
    }

    $ready = true;
}

function sm_fcm_base64url_encode(string $value): string {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

/**
 * Exchange a signed service-account JWT for an OAuth access token.
 * The result is cached for the current PHP request.
 */
function sm_fcm_access_token(): array {
    static $cachedToken = null;
    static $cachedUntil = 0;
    static $cachedProject = null;
    static $cachedClientEmail = null;

    if (is_string($cachedToken) && $cachedUntil > time() + 60 && is_string($cachedProject) && is_string($cachedClientEmail)) {
        return ['access_token' => $cachedToken, 'project_id' => $cachedProject, 'service_account_email' => $cachedClientEmail];
    }

    $rawCredentials = trim((string)(getenv('FCM_SERVICE_ACCOUNT_JSON') ?: ''));
    if ($rawCredentials === '') {
        throw new RuntimeException('FCM service-account configuration is missing.');
    }

    $credentials = json_decode($rawCredentials, true);
    if (!is_array($credentials)) {
        throw new RuntimeException('FCM service-account configuration is invalid JSON.');
    }

    $clientEmail = trim((string)($credentials['client_email'] ?? ''));
    $privateKey = (string)($credentials['private_key'] ?? '');
    $projectId = trim((string)($credentials['project_id'] ?? ''));
    $tokenUri = trim((string)($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token'));

    if (
        $clientEmail === '' ||
        $privateKey === '' ||
        $projectId === '' ||
        !preg_match('#^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[^\s]*)?$#i', $tokenUri)
    ) {
        throw new RuntimeException('FCM service-account configuration is incomplete.');
    }

    $issuedAt = time();
    $header = sm_fcm_base64url_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $claims = sm_fcm_base64url_encode(json_encode([
        'iss' => $clientEmail,
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => $tokenUri,
        'iat' => $issuedAt,
        'exp' => $issuedAt + 3600
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    $unsignedJwt = $header . '.' . $claims;
    $signature = '';
    if (!openssl_sign($unsignedJwt, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not sign the FCM service-account assertion.');
    }

    $assertion = $unsignedJwt . '.' . sm_fcm_base64url_encode($signature);
    $requestBody = http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $assertion
    ]);

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
            'content' => $requestBody,
            'timeout' => 15,
            'ignore_errors' => true
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
    ]);

    $responseBody = @file_get_contents($tokenUri, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    preg_match('/\s([0-9]{3})\s/', $statusLine, $statusMatches);
    $status = (int)($statusMatches[1] ?? 0);
    $response = is_string($responseBody) ? json_decode($responseBody, true) : null;

    if ($status !== 200 || !is_array($response) || empty($response['access_token'])) {
        throw new RuntimeException('FCM OAuth token request failed with HTTP ' . $status . '.');
    }

    $cachedToken = (string)$response['access_token'];
    $cachedUntil = time() + max(60, (int)($response['expires_in'] ?? 3600));
    $cachedProject = $projectId;
    $cachedClientEmail = $clientEmail;

    return ['access_token' => $cachedToken, 'project_id' => $projectId, 'service_account_email' => $clientEmail];
}

/**
 * Send one FCM HTTP v1 notification. No token or credential is written to logs.
 */
function sm_fcm_send_to_token(string $deviceToken, string $title, string $body, array $data = [], string $identifierType = 'token'): array {
    $auth = sm_fcm_access_token();
    $url = 'https://fcm.googleapis.com/v1/projects/' .
        rawurlencode($auth['project_id']) . '/messages:send';

    $safeData = [];
    foreach ($data as $key => $value) {
        if (is_string($key) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key)) {
            $safeData[$key] = is_scalar($value) ? (string)$value : '';
        }
    }

    $targetField = $identifierType === 'fid' ? 'fid' : 'token';
    $payload = [
        'message' => [
            $targetField => $deviceToken,
            'notification' => [
                'title' => mb_substr($title, 0, 120),
                'body' => mb_substr($body, 0, 2000)
            ],
            'android' => ['priority' => 'HIGH']
        ]
    ];
    if ($safeData) {
        $payload['message']['data'] = $safeData;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Authorization: Bearer {$auth['access_token']}\r\nContent-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n",
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'timeout' => 15,
            'ignore_errors' => true
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
    ]);

    $responseBody = @file_get_contents($url, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    preg_match('/\s([0-9]{3})\s/', $statusLine, $statusMatches);
    $status = (int)($statusMatches[1] ?? 0);
    $response = is_string($responseBody) ? json_decode($responseBody, true) : null;

    if ($status >= 200 && $status < 300) {
        return ['ok' => true, 'unregistered' => false];
    }

    $responseText = is_string($responseBody) ? $responseBody : '';
    $unregistered = $status === 404 && str_contains($responseText, 'UNREGISTERED');
    $errorPayload = is_array($response) ? ($response['error'] ?? []) : [];
    $errorStatus = is_array($errorPayload) ? trim((string)($errorPayload['status'] ?? '')) : '';
    $errorMessage = is_array($errorPayload) ? trim((string)($errorPayload['message'] ?? '')) : '';
    if ($errorMessage === '') {
        $errorMessage = 'The FCM API did not return a readable error message.';
    }
    $errorMessage = mb_substr($errorMessage, 0, 300);
    error_log(
        'FCM HTTP v1 send rejected by credential ' . $auth['service_account_email'] .
        ' (credential project ' . $auth['project_id'] . '): HTTP ' . $status .
        ($errorStatus !== '' ? ' (' . $errorStatus . ')' : '') .
        ': ' . $errorMessage
    );

    return [
        'ok' => false,
        'unregistered' => $unregistered,
        'http_status' => $status
    ];
}

/**
 * Push a saved notice to all active devices of one user.
 * A missing configuration or FCM outage is returned as delivery failure;
 * callers must not roll back already-persisted notifications.
 */
function sm_fcm_send_to_user(int $userId, string $title, string $body, array $data = []): array {
    sm_fcm_ensure_schema();

    $stmt = db()->prepare(
        'SELECT id, token_value, identifier_type FROM device_fcm_tokens
         WHERE user_id = ? AND is_active = 1
         ORDER BY id'
    );
    $stmt->execute([$userId]);
    $tokens = $stmt->fetchAll();

    if (!$tokens) {
        return [
            'registered' => 0,
            'sent' => 0,
            'failed' => 0,
            'configured' => trim((string)(getenv('FCM_SERVICE_ACCOUNT_JSON') ?: '')) !== ''
        ];
    }

    $configured = trim((string)(getenv('FCM_SERVICE_ACCOUNT_JSON') ?: '')) !== '';
    if (!$configured) {
        error_log('FCM is not configured; persistent in-app notice was retained.');
        return [
            'registered' => count($tokens),
            'sent' => 0,
            'failed' => count($tokens),
            'configured' => false
        ];
    }

    $sent = 0;
    $failed = 0;
    foreach ($tokens as $tokenRow) {
        try {
            $result = sm_fcm_send_to_token(
                (string)$tokenRow['token_value'],
                $title,
                $body,
                $data,
                (string)($tokenRow['identifier_type'] ?? 'token')
            );
            if ($result['ok']) {
                $sent++;
            } else {
                $failed++;
                if ($result['unregistered']) {
                    db()->prepare(
                        'UPDATE device_fcm_tokens SET is_active = 0, updated_at = NOW()
                         WHERE id = ? AND user_id = ?'
                    )->execute([(int)$tokenRow['id'], $userId]);
                }
            }
        } catch (Throwable $error) {
            $failed++;
            error_log('FCM delivery failed for user ' . $userId . ': ' . $error->getMessage());
        }
    }

    return [
        'registered' => count($tokens),
        'sent' => $sent,
        'failed' => $failed,
        'configured' => true
    ];
}

function sm_fcm_store_user_token(
    int $userId,
    string $token,
    string $platform = 'android',
    string $identifierType = 'token'
): void {
    sm_fcm_ensure_schema();
    if (!in_array($identifierType, ['fid', 'token'], true)) {
        throw new InvalidArgumentException('Unsupported FCM identifier type.');
    }
    // Preserve hashes for existing legacy tokens while namespacing FIDs.
    $hashInput = $identifierType === 'fid' ? 'fid:' . $token : $token;
    $hash = hash('sha256', $hashInput);
    db()->prepare(
        'INSERT INTO device_fcm_tokens
            (user_id, token_hash, identifier_type, token_value, platform, is_active, last_seen_at)
         VALUES (?, ?, ?, ?, ?, 1, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE
            user_id = VALUES(user_id),
            identifier_type = VALUES(identifier_type),
            token_value = VALUES(token_value),
            platform = VALUES(platform),
            is_active = 1,
            last_seen_at = UTC_TIMESTAMP(),
            updated_at = UTC_TIMESTAMP()'
    )->execute([$userId, $hash, $identifierType, $token, $platform]);
}

function sm_fcm_remove_user_token(int $userId, string $token, string $identifierType = 'token'): void {
    sm_fcm_ensure_schema();
    $hashInput = $identifierType === 'fid' ? 'fid:' . $token : $token;
    db()->prepare(
        'DELETE FROM device_fcm_tokens WHERE user_id = ? AND token_hash = ?'
    )->execute([$userId, hash('sha256', $hashInput)]);
}
