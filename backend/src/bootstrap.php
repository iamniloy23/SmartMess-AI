<?php
declare(strict_types=1);

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '3306';
    $name = getenv('DB_NAME') ?: 'smartmess_ai';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASS') ?: '';
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";

    // Railway may wake an idle Staging MySQL service on the first request.
    // Retry only transient connection failures; invalid credentials, schema
    // errors and other permanent failures still surface immediately.
    $deadline = microtime(true) + 20.0;
    $attempt = 0;
    do {
        $attempt++;
        try {
            $connection = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 3,
            ]);

            // Keep API timestamps consistent: database-generated times are UTC.
            // The frontend converts these UTC values to the manager's local timezone.
            $connection->exec("SET time_zone = '+00:00'");

            $pdo = $connection;
            return $pdo;
        } catch (PDOException $exception) {
            $driverCode = isset($exception->errorInfo[1])
                ? (int)$exception->errorInfo[1]
                : 0;
            $transientConnectionFailure = in_array(
                $driverCode,
                [2002, 2003, 2006, 2013],
                true
            );

            if (!$transientConnectionFailure || microtime(true) >= $deadline) {
                throw $exception;
            }

            // Back off gently while MySQL finishes starting, capped at 1.5 sec.
            usleep((int)(min(1500, 250 * $attempt) * 1000));
        }
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Database connection did not become available in time.');
}

function json_response(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_data(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return $_POST ?: [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function require_fields(array $data, array $fields): void {
    foreach ($fields as $field) {
        if (!isset($data[$field]) || trim((string)$data[$field]) === '') {
            json_response(['error' => "Missing required field: {$field}"], 422);
        }
    }
}

function issue_token(int $userId): string {
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $days = max(1, (int)(getenv('TOKEN_TTL_DAYS') ?: 14));
    $stmt = db()->prepare('INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))');
    $stmt->execute([$userId, $hash, $days]);
    return $token;
}

function current_user(): ?array {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/Bearer\s+(\S+)/i', $header, $matches)) return null;
    $hash = hash('sha256', $matches[1]);
    $stmt = db()->prepare('SELECT u.id,u.role,u.full_name,u.login_id,u.email,u.phone,t.id AS token_id FROM api_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.expires_at>NOW() LIMIT 1');
    $stmt->execute([$hash]);
    return $stmt->fetch() ?: null;
}

function auth_user(array $roles = []): array {
    $user = current_user();
    if (!$user) json_response(['error' => 'Unauthenticated'], 401);
    if ($roles && !in_array($user['role'], $roles, true)) json_response(['error' => 'Forbidden for this role'], 403);
    return $user;
}

function active_membership(int $userId, ?int $messId = null): ?array {
    $sql = 'SELECT mm.*,m.name AS mess_name,m.mess_code FROM memberships mm JOIN messes m ON m.id=mm.mess_id WHERE mm.user_id=? AND mm.status="active"';
    $params = [$userId];
    if ($messId !== null) { $sql .= ' AND mm.mess_id=?'; $params[] = $messId; }
    $sql .= ' ORDER BY mm.id DESC LIMIT 1';
    $stmt = db()->prepare($sql); $stmt->execute($params);
    return $stmt->fetch() ?: null;
}

/**
 * Resolve a manager's active mess. The browser supplies X-Mess-Id, but the
 * value is never trusted until ownership is checked against the authenticated
 * manager. Legacy single-mess accounts remain compatible without a header.
 */
function manager_mess(int $managerId, ?int $messId = null): array {
    $headerValue = trim((string)($_SERVER['HTTP_X_MESS_ID'] ?? ''));
    $headerMessId = null;
    if ($headerValue !== '') {
        if (!ctype_digit($headerValue) || (int)$headerValue < 1) {
            json_response(['error' => 'Invalid active mess selection.'], 400);
        }
        $headerMessId = (int)$headerValue;
    }

    $countStmt = db()->prepare('SELECT COUNT(*) FROM messes WHERE manager_id = ?');
    $countStmt->execute([$managerId]);
    $ownedMessCount = (int)$countStmt->fetchColumn();

    if ($messId !== null) {
        if ($headerMessId !== null && $headerMessId !== $messId) {
            json_response(['error' => 'The requested mess does not match the active mess selection.'], 403);
        }
        if ($headerMessId === null && $ownedMessCount > 1) {
            json_response(['error' => 'Select an active mess before accessing mess data.'], 409);
        }
        $resolvedMessId = $messId;
    } elseif ($headerMessId !== null) {
        $resolvedMessId = $headerMessId;
    } elseif ($ownedMessCount === 1) {
        $stmt = db()->prepare('SELECT id FROM messes WHERE manager_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$managerId]);
        $resolvedMessId = (int)$stmt->fetchColumn();
    } elseif ($ownedMessCount > 1) {
        json_response(['error' => 'Select an active mess before accessing mess data.'], 409);
    } else {
        json_response(['error' => 'Mess not found for this manager'], 404);
    }

    $stmt = db()->prepare('SELECT * FROM messes WHERE manager_id = ? AND id = ? LIMIT 1');
    $stmt->execute([$managerId, $resolvedMessId]);
    $mess = $stmt->fetch();
    if (!$mess) {
        json_response(['error' => 'Mess not found for this manager'], 404);
    }
    return $mess;
}

/**
 * Add mess ownership to notifications so manager inbox items can be filtered
 * to the active mess. Existing rows remain nullable and are not attributed to
 * a mess they may not belong to.
 */
function ensure_notifications_mess_scope_schema(): void {
    static $ready = false;
    if ($ready) return;

    $pdo = db();
    $column = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = "notifications"
           AND COLUMN_NAME = "mess_id"'
    );
    $column->execute();
    if ((int)$column->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE notifications ADD COLUMN mess_id BIGINT UNSIGNED NULL AFTER user_id');
    }

    $index = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = "notifications"
           AND INDEX_NAME = "idx_notifications_user_mess_created"'
    );
    $index->execute();
    if ((int)$index->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE notifications ADD INDEX idx_notifications_user_mess_created (user_id, mess_id, created_at)');
    }

    $ready = true;
}

function notify_user(int $userId, string $title, string $body, ?int $messId = null): void {
    ensure_notifications_mess_scope_schema();
    $stmt = db()->prepare('INSERT INTO notifications (user_id,mess_id,title,body) VALUES (?,?,?,?)');
    $stmt->execute([$userId, $messId, $title, $body]);
}
