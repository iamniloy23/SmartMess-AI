<?php
declare(strict_types=1);

/**
 * Shared account verification and recovery for students, managers, and staff.
 * Delivery credentials are read only from server-side environment variables.
 */

function sm_otp_column_exists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function sm_otp_index_exists(PDO $pdo, string $table, string $index): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    $stmt->execute([$table, $index]);
    return (int)$stmt->fetchColumn() > 0;
}

function sm_otp_unique_column_index_exists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
           AND COLUMN_NAME = ? AND NON_UNIQUE = 0'
    );
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function sm_otp_ensure_schema(): void {
    static $ready = false;
    if ($ready) return;

    $pdo = db();
    if (!sm_otp_column_exists($pdo, 'users', 'email_verified_at')) {
        $pdo->exec('ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL AFTER email');
    }
    if (!sm_otp_column_exists($pdo, 'users', 'phone_verified_at')) {
        $pdo->exec('ALTER TABLE users ADD COLUMN phone_verified_at DATETIME NULL AFTER phone');
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS account_otp_challenges (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        challenge_id_hash CHAR(64) NOT NULL,
        user_id BIGINT UNSIGNED NULL,
        purpose VARCHAR(32) NOT NULL,
        target_type ENUM("email", "phone") NOT NULL,
        target_value VARCHAR(190) NULL,
        otp_hash VARCHAR(255) NOT NULL,
        payload_json JSON NULL,
        failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        request_ip VARCHAR(45) NULL,
        expires_at DATETIME NOT NULL,
        consumed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_account_otp_challenge_hash (challenge_id_hash),
        INDEX idx_account_otp_target_created (target_type, target_value, created_at),
        INDEX idx_account_otp_user_created (user_id, purpose, created_at),
        INDEX idx_account_otp_ip_created (request_ip, created_at),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    if (!sm_otp_column_exists($pdo, 'account_otp_challenges', 'request_ip')) {
        $pdo->exec('ALTER TABLE account_otp_challenges ADD COLUMN request_ip VARCHAR(45) NULL AFTER failed_attempts');
    }
    if (!sm_otp_index_exists($pdo, 'account_otp_challenges', 'idx_account_otp_ip_created')) {
        $pdo->exec('ALTER TABLE account_otp_challenges ADD INDEX idx_account_otp_ip_created (request_ip, created_at)');
    }

    // Enforce unique phone login where existing data permits it. If older data
    // contains duplicates, preserve it and reject ambiguous phone logins.
    if (!sm_otp_unique_column_index_exists($pdo, 'users', 'phone')) {
        $duplicates = (int)$pdo->query(
            'SELECT COUNT(*) FROM (
                SELECT phone FROM users
                WHERE phone IS NOT NULL
                GROUP BY phone HAVING COUNT(*) > 1
            ) duplicate_phones'
        )->fetchColumn();
        if ($duplicates === 0) {
            $pdo->exec('ALTER TABLE users ADD UNIQUE KEY uniq_users_phone_login (phone)');
        }
    }

    $pdo->exec('DELETE FROM account_otp_challenges WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)');
    $ready = true;
}

function sm_otp_normalize_contact(string $type, string $value): string {
    $value = trim($value);
    if ($type === 'email') {
        $value = strtolower($value);
        if (!filter_var($value, FILTER_VALIDATE_EMAIL) || strlen($value) > 190) {
            json_response(['error' => 'Please enter a valid email address.'], 422);
        }
        return $value;
    }

    if ($type !== 'phone') {
        json_response(['error' => 'Choose email or phone verification.'], 422);
    }

    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (str_starts_with($digits, '00880')) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '01')) {
        $digits = '88' . $digits;
    }
    if (!preg_match('/^8801[3-9][0-9]{8}$/', $digits)) {
        json_response(['error' => 'Enter a valid Bangladesh mobile number, such as 01XXXXXXXXX.'], 422);
    }
    return '+' . $digits;
}

function sm_otp_phone_key(string $value): string {
    $digits = preg_replace('/\\D+/', '', $value) ?? '';
    if (str_starts_with($digits, '00880')) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '01')) {
        return '880' . substr($digits, 1);
    }
    return $digits;
}

function sm_otp_mask_contact(string $type, string $value): string {
    if ($type === 'email') {
        $parts = explode('@', $value, 2);
        $local = $parts[0] ?? '';
        $domain = $parts[1] ?? '';
        $visible = $local !== '' ? substr($local, 0, 1) : '';
        return $visible . str_repeat('*', max(3, strlen($local) - 1)) . '@' . $domain;
    }

    $digits = preg_replace('/\D+/', '', $value) ?? '';
    return '+********' . substr($digits, -4);
}

function sm_otp_email_is_configured(): bool {
    return trim((string)getenv('SMTP_HOST')) !== ''
        && trim((string)getenv('SMTP_USER')) !== ''
        && trim((string)getenv('SMTP_PASS')) !== ''
        && filter_var((string)getenv('SMTP_FROM_ADDRESS'), FILTER_VALIDATE_EMAIL) !== false;
}

function sm_otp_phone_is_configured(): bool {
    return trim((string)getenv('SMS_API_KEY')) !== '';
}

function sm_otp_send_email(string $to, string $code): void {
    if (!sm_otp_email_is_configured()) {
        throw new RuntimeException('Email OTP delivery is not configured on the server.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Email delivery requires the PHP cURL extension.');
    }

    $host = trim((string)getenv('SMTP_HOST'));
    $port = max(1, (int)(getenv('SMTP_PORT') ?: 587));
    $encryption = strtolower(trim((string)(getenv('SMTP_ENCRYPTION') ?: 'starttls')));
    $scheme = $encryption === 'ssl' || $port === 465 ? 'smtps://' : 'smtp://';
    $from = trim((string)getenv('SMTP_FROM_ADDRESS'));
    $fromName = trim((string)(getenv('SMTP_FROM_NAME') ?: 'SmartMess AI'));
    $subject = 'Your SmartMess AI verification code';
    $bodyText = "Your SmartMess AI verification code is: {$code}\r\n\r\n"
        . "This code expires in 10 minutes and can only be used once.\r\n"
        . "Do not share this code with anyone. If you did not request it, ignore this email.";

    $message = 'To: ' . $to . "\r\n"
        . 'From: ' . $fromName . ' <' . $from . ">\r\n"
        . 'Subject: ' . $subject . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n"
        . "\r\n" . $bodyText . "\r\n";

    $stream = fopen('php://temp', 'r+');
    if ($stream === false) throw new RuntimeException('Could not prepare the verification email.');
    fwrite($stream, $message);
    rewind($stream);

    $curl = curl_init($scheme . $host . ':' . $port);
    if ($curl === false) {
        fclose($stream);
        throw new RuntimeException('Could not start the email delivery connection.');
    }

    $options = [
        CURLOPT_USERNAME => trim((string)getenv('SMTP_USER')),
        CURLOPT_PASSWORD => (string)getenv('SMTP_PASS'),
        CURLOPT_MAIL_FROM => '<' . $from . '>',
        CURLOPT_MAIL_RCPT => ['<' . $to . '>'],
        CURLOPT_UPLOAD => true,
        CURLOPT_READDATA => $stream,
        CURLOPT_INFILESIZE => strlen($message),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_NOSIGNAL => true,
    ];
    if ($scheme === 'smtp://') {
        $options[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
    }
    curl_setopt_array($curl, $options);
    $result = curl_exec($curl);
    $error = curl_error($curl);
    curl_close($curl);
    fclose($stream);

    if ($result === false) {
        throw new RuntimeException('Email could not be sent. Check the SMTP settings. ' . $error);
    }
}

function sm_otp_send_phone(string $to, string $code): void {
    if (!sm_otp_phone_is_configured()) {
        throw new RuntimeException('SMS OTP delivery is not configured on the server.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('SMS delivery requires the PHP cURL extension.');
    }

    $phone = ltrim($to, '+');
    $message = "Your SmartMess AI verification code is {$code}. It expires in 10 minutes. Do not share it.";
    $fields = [
        'api_key' => trim((string)getenv('SMS_API_KEY')),
        'msg' => $message,
        'to' => $phone,
    ];
    $senderId = trim((string)getenv('SMS_SENDER_ID'));
    if ($senderId !== '') $fields['sender_id'] = $senderId;

    $url = trim((string)(getenv('SMS_API_URL') ?: 'https://api.sms.net.bd/sendsms'));
    $curl = curl_init($url);
    if ($curl === false) throw new RuntimeException('Could not start the SMS delivery connection.');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $response = curl_exec($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException('SMS could not be sent. Check the SMS gateway settings. ' . $error);
    }
    $payload = json_decode((string)$response, true);
    if (!is_array($payload) || (int)($payload['error'] ?? -1) !== 0) {
        throw new RuntimeException('The SMS gateway rejected the verification message.');
    }
}

function sm_otp_send(string $type, string $to, string $code): void {
    if ($type === 'email') {
        sm_otp_send_email($to, $code);
        return;
    }
    sm_otp_send_phone($to, $code);
}

function sm_otp_create_challenge(
    string $purpose,
    string $type,
    ?string $target,
    ?int $userId = null,
    ?array $payload = null,
    bool $deliver = true
): array {
    $pdo = db();
    $requestIp = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    if ($requestIp !== '') {
        $ipRate = $pdo->prepare(
            'SELECT COUNT(*) FROM account_otp_challenges
             WHERE request_ip = ? AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)'
        );
        $ipRate->execute([$requestIp]);
        if ((int)$ipRate->fetchColumn() >= 20) {
            throw new RuntimeException('Too many verification requests from this network. Try again later.');
        }
    }
    if ($deliver && $target !== null) {
        $rate = $pdo->prepare(
            'SELECT COUNT(*) AS total, MAX(TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP())) AS last_age
             FROM account_otp_challenges
             WHERE target_type = ? AND target_value = ?
               AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)'
        );
        $rate->execute([$type, $target]);
        $limits = $rate->fetch() ?: ['total' => 0, 'last_age' => null];
        if ((int)$limits['total'] >= 3) {
            throw new RuntimeException('Too many OTP requests. Try again in 10 minutes.');
        }
        if ($limits['last_age'] !== null && (int)$limits['last_age'] < 30) {
            throw new RuntimeException('Please wait 30 seconds before requesting another OTP.');
        }
    }

    $challengeId = bin2hex(random_bytes(32));
    $code = (string)random_int(0, 999999);
    $code = str_pad($code, 6, '0', STR_PAD_LEFT);
    $tokenHash = hash('sha256', $challengeId);

    $stmt = $pdo->prepare(
        'INSERT INTO account_otp_challenges
            (challenge_id_hash, user_id, purpose, target_type, target_value, otp_hash, payload_json, request_ip, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))'
    );
    $stmt->execute([
        $tokenHash,
        $userId,
        $purpose,
        $type,
        $target,
        password_hash($code, PASSWORD_DEFAULT),
        $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE),
        $requestIp !== '' ? $requestIp : null,
    ]);

    $id = (int)$pdo->lastInsertId();
    if ($deliver && $target !== null) {
        try {
            sm_otp_send($type, $target, $code);
        } catch (Throwable $error) {
            $pdo->prepare('UPDATE account_otp_challenges SET consumed_at = UTC_TIMESTAMP() WHERE id = ?')
                ->execute([$id]);
            throw $error;
        }
    }

    return [
        'challenge_id' => $challengeId,
        'masked_destination' => $target === null ? null : sm_otp_mask_contact($type, $target),
        'expires_in' => 600,
    ];
}

function sm_otp_find_challenge(string $challengeId, string $purpose): array {
    if (!preg_match('/^[a-f0-9]{64}$/', $challengeId)) {
        json_response(['error' => 'The verification code is invalid or expired.'], 422);
    }
    $stmt = db()->prepare(
        'SELECT * FROM account_otp_challenges
         WHERE challenge_id_hash = ? AND purpose = ?
           AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()
         LIMIT 1'
    );
    $stmt->execute([hash('sha256', $challengeId), $purpose]);
    $challenge = $stmt->fetch();
    if (!$challenge || (int)$challenge['failed_attempts'] >= 5) {
        json_response(['error' => 'The verification code is invalid or expired.'], 422);
    }
    return $challenge;
}

function sm_otp_check_code(array $challenge, string $code): void {
    if (!preg_match('/^[0-9]{6}$/', $code) || !password_verify($code, $challenge['otp_hash'])) {
        $next = (int)$challenge['failed_attempts'] + 1;
        db()->prepare(
            'UPDATE account_otp_challenges
             SET failed_attempts = ?, consumed_at = CASE WHEN ? >= 5 THEN UTC_TIMESTAMP() ELSE consumed_at END
             WHERE id = ? AND consumed_at IS NULL'
        )->execute([$next, $next, $challenge['id']]);
        json_response(['error' => 'The verification code is invalid or expired.'], 422);
    }
}

function sm_otp_consume(array $challenge): void {
    $stmt = db()->prepare(
        'UPDATE account_otp_challenges SET consumed_at = UTC_TIMESTAMP(), payload_json = NULL
         WHERE id = ? AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()'
    );
    $stmt->execute([(int)$challenge['id']]);
    if ($stmt->rowCount() !== 1) {
        json_response(['error' => 'The verification code is invalid or expired.'], 422);
    }
}

function sm_otp_find_user(string $identity): ?array {
    $identity = trim($identity);
    $lower = strtolower($identity);
    $phone = preg_replace('/\D+/', '', $identity) ?? '';
    $phoneCandidates = [$identity];
    if (str_starts_with($phone, '00880')) {
        $phone = substr($phone, 2);
    }
    if (strlen($phone) === 11 && str_starts_with($phone, '01')) {
        $phoneCandidates[] = '+88' . $phone;
        $phoneCandidates[] = '88' . $phone;
    } elseif (strlen($phone) === 13 && str_starts_with($phone, '880')) {
        $phoneCandidates[] = $phone;
        $phoneCandidates[] = '+' . $phone;
        $phoneCandidates[] = '0' . substr($phone, 3);
    }
    $phoneCandidates = array_values(array_unique($phoneCandidates));

    $sql = 'SELECT * FROM users WHERE login_id = ? OR email = ?';
    $params = [$identity, $lower];
    foreach ($phoneCandidates as $candidate) {
        $sql .= ' OR phone = ?';
        $params[] = $candidate;
    }
    $stmt = db()->prepare($sql . ' ORDER BY id DESC LIMIT 3');
    $stmt->execute($params);
    $users = $stmt->fetchAll();
    return count($users) === 1 ? $users[0] : null;
}

function sm_otp_assert_contact_available(string $type, string $value, ?int $excludeUserId = null): void {
    $column = $type === 'email' ? 'email' : 'phone';
    $candidates = [$value];
    if ($type === 'phone') {
        $digits = preg_replace('/\\D+/', '', $value) ?? '';
        if (strlen($digits) === 13 && str_starts_with($digits, '880')) {
            $candidates[] = $digits;
            $candidates[] = '0' . substr($digits, 3);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '01')) {
            $candidates[] = '+88' . $digits;
            $candidates[] = '88' . $digits;
        }
    }
    $candidates = array_values(array_unique($candidates));
    $placeholders = implode(',', array_fill(0, count($candidates), '?'));
    $sql = "SELECT id FROM users WHERE {$column} IN ({$placeholders})";
    $params = $candidates;
    if ($excludeUserId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeUserId;
    }
    $sql .= ' LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    if ($stmt->fetch()) {
        json_response(['error' => 'This ' . $type . ' address is already linked to another account.'], 409);
    }
}

function sm_otp_dispatch(string $method, string $path, array $data): bool {
    $routes = [
        '/auth/register', '/auth/verify-registration', '/auth/login',
        '/auth/forgot-password', '/auth/reset-password',
        '/me/contact/request', '/me/contact/verify',
    ];
    if ($method !== 'POST' || !in_array($path, $routes, true)) return false;
    sm_otp_ensure_schema();

    if ($method === 'POST' && $path === '/auth/register') {
        require_fields($data, ['role', 'full_name', 'login_id', 'password']);
        if (!in_array($data['role'], ['student', 'manager'], true)) {
            json_response(['error' => 'Only student and manager self-registration is allowed.'], 422);
        }

        $name = trim((string)$data['full_name']);
        $loginId = trim((string)$data['login_id']);
        $password = (string)$data['password'];
        if ($name === '' || strlen($name) > 120 || $loginId === '' || strlen($loginId) > 80) {
            json_response(['error' => 'Please enter a valid name and Login ID.'], 422);
        }
        if (strlen($password) < 8) {
            json_response(['error' => 'Password must contain at least 8 characters.'], 422);
        }

        $email = trim((string)($data['email'] ?? ''));
        $phone = trim((string)($data['phone'] ?? ''));
        if ($email === '' && $phone === '') {
            json_response(['error' => 'Add an email address or phone number for account verification.'], 422);
        }
        $email = $email === '' ? null : sm_otp_normalize_contact('email', $email);
        $phone = $phone === '' ? null : sm_otp_normalize_contact('phone', $phone);
        $type = strtolower(trim((string)($data['verification_method'] ?? ($email !== null ? 'email' : 'phone'))));
        if (($type === 'email' && $email === null) || ($type === 'phone' && $phone === null)) {
            json_response(['error' => 'Add the contact method selected for verification.'], 422);
        }
        if (!in_array($type, ['email', 'phone'], true)) {
            json_response(['error' => 'Choose email or phone verification.'], 422);
        }

        $existing = db()->prepare('SELECT id FROM users WHERE login_id = ? LIMIT 1');
        $existing->execute([$loginId]);
        if ($existing->fetch()) json_response(['error' => 'This Login ID is already in use.'], 409);
        if ($email !== null) sm_otp_assert_contact_available('email', $email);
        if ($phone !== null) sm_otp_assert_contact_available('phone', $phone);

        $target = $type === 'email' ? $email : $phone;
        if (($type === 'email' && !sm_otp_email_is_configured()) || ($type === 'phone' && !sm_otp_phone_is_configured())) {
            json_response(['error' => 'The selected OTP delivery method is not configured yet. Please contact the SmartMess administrator.'], 503);
        }

        $pending = [
            'role' => $data['role'],
            'full_name' => $name,
            'login_id' => $loginId,
            'email' => $email,
            'phone' => $phone,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ];
        try {
            $challenge = sm_otp_create_challenge('registration', $type, $target, null, $pending);
        } catch (Throwable $error) {
            json_response(['error' => $error->getMessage()], 429);
        }
        json_response([
            'verification_required' => true,
            'message' => 'Enter the verification code sent to your contact.',
            'challenge_id' => $challenge['challenge_id'],
            'masked_destination' => $challenge['masked_destination'],
            'expires_in' => $challenge['expires_in'],
        ], 201);
    }

    if ($method === 'POST' && $path === '/auth/verify-registration') {
        require_fields($data, ['challenge_id', 'otp']);
        $challenge = sm_otp_find_challenge((string)$data['challenge_id'], 'registration');
        sm_otp_check_code($challenge, trim((string)$data['otp']));
        if (!empty($challenge['user_id']) || empty($challenge['payload_json'])) {
            json_response(['error' => 'The verification request is invalid or expired.'], 422);
        }
        $pending = json_decode((string)$challenge['payload_json'], true);
        if (!is_array($pending)) json_response(['error' => 'The registration request is invalid.'], 422);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            sm_otp_consume($challenge);
            $nowEmail = $challenge['target_type'] === 'email' ? gmdate('Y-m-d H:i:s') : null;
            $nowPhone = $challenge['target_type'] === 'phone' ? gmdate('Y-m-d H:i:s') : null;
            $insert = $pdo->prepare(
                'INSERT INTO users
                    (role, full_name, login_id, email, email_verified_at, phone, phone_verified_at, password_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $pending['role'], $pending['full_name'], $pending['login_id'],
                $pending['email'], $nowEmail, $pending['phone'], $nowPhone,
                $pending['password_hash'],
            ]);
            $userId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException && (int)($error->errorInfo[1] ?? 0) === 1062) {
                json_response(['error' => 'This Login ID, email, or phone number is already in use.'], 409);
            }
            throw $error;
        }

        $token = issue_token($userId);
        json_response([
            'user' => [
                'id' => $userId,
                'role' => $pending['role'],
                'full_name' => $pending['full_name'],
                'login_id' => $pending['login_id'],
                'email' => $pending['email'],
                'phone' => $pending['phone'],
                'email_verified_at' => $nowEmail,
                'phone_verified_at' => $nowPhone,
            ],
            'token' => $token,
        ], 201);
    }

    if ($method === 'POST' && $path === '/auth/login') {
        $identity = trim((string)($data['identity'] ?? $data['login_id'] ?? ''));
        $password = (string)($data['password'] ?? '');
        if ($identity === '' || $password === '') {
            json_response(['error' => 'Enter your Login ID, email or phone number and password.'], 422);
        }
        $user = sm_otp_find_user($identity);
        $emailMatch = $user && !empty($user['email_verified_at'])
            && strtolower((string)$user['email']) === strtolower($identity);
        $phoneMatch = $user && !empty($user['phone_verified_at'])
            && sm_otp_phone_key($identity) !== ''
            && sm_otp_phone_key($identity) === sm_otp_phone_key((string)$user['phone']);
        $loginIdMatch = $user && strcasecmp((string)$user['login_id'], $identity) === 0;
        if (!$user || (!$loginIdMatch && !$emailMatch && !$phoneMatch)
            || !password_verify($password, $user['password_hash'])) {
            json_response(['error' => 'Invalid login credentials.'], 401);
        }
        $token = issue_token((int)$user['id']);
        json_response([
            'user' => [
                'id' => (int)$user['id'],
                'role' => $user['role'],
                'full_name' => $user['full_name'],
                'login_id' => $user['login_id'],
                'email' => $user['email'],
                'phone' => $user['phone'],
            ],
            'token' => $token,
        ]);
    }

    if ($method === 'POST' && $path === '/auth/forgot-password') {
        $identity = trim((string)($data['identity'] ?? ''));
        $type = strtolower(trim((string)($data['method'] ?? 'email')));
        if ($identity === '' || !in_array($type, ['email', 'phone'], true)) {
            json_response(['error' => 'Enter your account ID and choose email or phone verification.'], 422);
        }
        if (($type === 'email' && !sm_otp_email_is_configured()) || ($type === 'phone' && !sm_otp_phone_is_configured())) {
            json_response(['error' => 'The selected OTP delivery method is not configured yet. Please contact the SmartMess administrator.'], 503);
        }

        $user = sm_otp_find_user($identity);
        $target = $user && !empty($user[$type]) ? (string)$user[$type] : null;
        if ($target !== null && $type === 'phone') {
            // Normalize legacy Bangladesh numbers before delivering the SMS.
            $target = sm_otp_normalize_contact('phone', $target);
        }
        try {
            $challenge = sm_otp_create_challenge(
                'password_reset',
                $type,
                $target,
                $user ? (int)$user['id'] : null,
                null,
                $target !== null
            );
        } catch (Throwable $error) {
            // Do not reveal whether the supplied account exists.
            error_log('[SmartMess OTP] Password-reset delivery was unavailable: ' . $error->getMessage());
            try {
                $challenge = sm_otp_create_challenge('password_reset', $type, null, null, null, false);
            } catch (Throwable $rateError) {
                json_response(['error' => 'Too many password reset requests. Please try again later.'], 429);
            }
        }
        json_response([
            'ok' => true,
            'challenge_id' => $challenge['challenge_id'],
            'message' => 'If the account and contact details match, a verification code has been sent.',
            'expires_in' => $challenge['expires_in'],
        ]);
    }

    if ($method === 'POST' && $path === '/auth/reset-password') {
        require_fields($data, ['challenge_id', 'otp', 'new_password']);
        $newPassword = (string)$data['new_password'];
        if (strlen($newPassword) < 8) {
            json_response(['error' => 'New password must contain at least 8 characters.'], 422);
        }
        $challenge = sm_otp_find_challenge((string)$data['challenge_id'], 'password_reset');
        sm_otp_check_code($challenge, trim((string)$data['otp']));
        if (empty($challenge['user_id'])) {
            json_response(['error' => 'The verification code is invalid or expired.'], 422);
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            sm_otp_consume($challenge);
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int)$challenge['user_id']]);
            if ($challenge['target_type'] === 'email') {
                $pdo->prepare('UPDATE users SET email_verified_at = UTC_TIMESTAMP() WHERE id = ?')
                    ->execute([(int)$challenge['user_id']]);
            } else {
                $pdo->prepare('UPDATE users SET phone_verified_at = UTC_TIMESTAMP() WHERE id = ?')
                    ->execute([(int)$challenge['user_id']]);
            }
            $pdo->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([(int)$challenge['user_id']]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        json_response(['ok' => true, 'message' => 'Password reset successfully. Please log in with your new password.']);
    }

    if ($method === 'POST' && $path === '/me/contact/request') {
        $user = auth_user();
        $type = strtolower(trim((string)($data['contact_type'] ?? '')));
        if (!in_array($type, ['email', 'phone'], true)) {
            json_response(['error' => 'Choose email or phone.'], 422);
        }
        require_fields($data, ['value']);
        $value = sm_otp_normalize_contact($type, (string)$data['value']);
        sm_otp_assert_contact_available($type, $value, (int)$user['id']);
        if (($type === 'email' && !sm_otp_email_is_configured()) || ($type === 'phone' && !sm_otp_phone_is_configured())) {
            json_response(['error' => 'The selected OTP delivery method is not configured yet. Please contact the SmartMess administrator.'], 503);
        }
        $purpose = $type === 'email' ? 'change_email' : 'change_phone';
        try {
            $challenge = sm_otp_create_challenge($purpose, $type, $value, (int)$user['id']);
        } catch (Throwable $error) {
            json_response(['error' => $error->getMessage()], 429);
        }
        json_response([
            'ok' => true,
            'challenge_id' => $challenge['challenge_id'],
            'masked_destination' => $challenge['masked_destination'],
            'expires_in' => $challenge['expires_in'],
            'message' => 'A verification code has been sent to the new contact.',
        ]);
    }

    if ($method === 'POST' && $path === '/me/contact/verify') {
        $user = auth_user();
        require_fields($data, ['challenge_id', 'otp', 'contact_type']);
        $type = strtolower(trim((string)$data['contact_type']));
        if (!in_array($type, ['email', 'phone'], true)) json_response(['error' => 'Choose email or phone.'], 422);
        $purpose = $type === 'email' ? 'change_email' : 'change_phone';
        $challenge = sm_otp_find_challenge((string)$data['challenge_id'], $purpose);
        sm_otp_check_code($challenge, trim((string)$data['otp']));
        if ((int)($challenge['user_id'] ?? 0) !== (int)$user['id']) {
            json_response(['error' => 'The verification request does not belong to this account.'], 403);
        }

        $value = (string)$challenge['target_value'];
        sm_otp_assert_contact_available($type, $value, (int)$user['id']);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            sm_otp_consume($challenge);
            if ($type === 'email') {
                $pdo->prepare('UPDATE users SET email = ?, email_verified_at = UTC_TIMESTAMP() WHERE id = ?')
                    ->execute([$value, (int)$user['id']]);
            } else {
                $pdo->prepare('UPDATE users SET phone = ?, phone_verified_at = UTC_TIMESTAMP() WHERE id = ?')
                    ->execute([$value, (int)$user['id']]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        json_response(['ok' => true, 'message' => ucfirst($type) . ' updated and verified successfully.']);
    }

    return false;
}
