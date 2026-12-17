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
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // Keep API timestamps consistent: database-generated times are UTC.
    // The frontend converts these UTC values to the manager's local timezone.
    $pdo->exec("SET time_zone = '+00:00'");

    return $pdo;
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
    // Account-security columns are added lazily for existing production databases.
    if (function_exists('sm_otp_ensure_schema')) sm_otp_ensure_schema();
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/Bearer\s+(\S+)/i', $header, $matches)) return null;
    $hash = hash('sha256', $matches[1]);
    $stmt = db()->prepare('SELECT u.id,u.role,u.full_name,u.login_id,u.email,u.email_verified_at,u.phone,u.phone_verified_at,t.id AS token_id FROM api_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.expires_at>NOW() LIMIT 1');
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

function manager_mess(int $managerId, ?int $messId = null): array {
    $sql = 'SELECT * FROM messes WHERE manager_id=?'; $params = [$managerId];
    if ($messId !== null) { $sql .= ' AND id=?'; $params[] = $messId; }
    $sql .= ' ORDER BY id DESC LIMIT 1';
    $stmt = db()->prepare($sql); $stmt->execute($params); $mess = $stmt->fetch();
    if (!$mess) json_response(['error' => 'Mess not found for this manager'], 404);
    return $mess;
}

function notify_user(int $userId, string $title, string $body): void {
    $stmt = db()->prepare('INSERT INTO notifications (user_id,title,body) VALUES (?,?,?)');
    $stmt->execute([$userId,$title,$body]);
}
