<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/account_security.php';
require __DIR__ . '/../src/fcm.php';

header('Access-Control-Allow-Origin: *'); // Restrict this to your deployed frontend domain before production.
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Mess-Id');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$path = preg_replace('#^/api#', '', rtrim($path, '/')) ?: '/';
$data = request_data();

function guard_assigned_mess_id(int $userId, $requestedMessId = null): int {
    $stmt = db()->prepare(
        'SELECT DISTINCT mess_id FROM mess_staff
         WHERE user_id = ? AND staff_role = "guard"
         ORDER BY mess_id'
    );
    $stmt->execute([$userId]);
    $availableMessIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    if (!$availableMessIds) {
        json_response(['error' => 'This guard account is not assigned to a mess. Contact your manager.'], 403);
    }

    if ($requestedMessId === null || trim((string)$requestedMessId) === '') {
        if (count($availableMessIds) > 1) {
            json_response([
                'error' => 'Select one of your assigned messes before accessing students or gate records.',
                'mess_selection_required' => true
            ], 409);
        }
        return $availableMessIds[0];
    }

    $selectedMessId = filter_var($requestedMessId, FILTER_VALIDATE_INT);
    if ($selectedMessId === false || (int)$selectedMessId < 1) {
        json_response(['error' => 'Invalid mess selection.'], 422);
    }
    if (!in_array((int)$selectedMessId, $availableMessIds, true)) {
        json_response(['error' => 'You are not assigned to the selected mess.'], 403);
    }

    return (int)$selectedMessId;
}


/**
 * Private manager-only spending tracker. Records are scoped to manager_id,
 * not mess_id, so they never enter student shared-bill calculations.
 */
function ensure_manager_personal_finance_schema(): void {
    $pdo = db();
    $pdo->exec('CREATE TABLE IF NOT EXISTS manager_personal_budgets (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        manager_id BIGINT UNSIGNED NOT NULL,
        budget_month CHAR(7) NOT NULL,
        budget_limit DECIMAL(12,2) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_manager_personal_budget_month (manager_id, budget_month),
        FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE IF NOT EXISTS manager_personal_expenses (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        manager_id BIGINT UNSIGNED NOT NULL,
        spent_on DATE NOT NULL,
        category VARCHAR(60) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        description VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_manager_personal_expenses_date (manager_id, spent_on, id),
        FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
}

function ensure_expense_payments_schema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS expense_payments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        membership_id BIGINT UNSIGNED NOT NULL,
        bill_month CHAR(7) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        method VARCHAR(30) NOT NULL,
        transaction_id VARCHAR(100) NOT NULL,
        status ENUM("submitted", "approved", "rejected") NOT NULL DEFAULT "submitted",
        reviewed_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        reviewed_at TIMESTAMP NULL DEFAULT NULL,
        INDEX idx_expense_payments_membership_month_status (membership_id, bill_month, status),
        INDEX idx_expense_payments_created_at (created_at),
        FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE,
        FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB');
}

function ensure_weekly_menu_templates_table(): void {
    db()->exec(
        'CREATE TABLE IF NOT EXISTS weekly_menu_templates (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            mess_id BIGINT UNSIGNED NOT NULL,
            weekday TINYINT UNSIGNED NOT NULL,
            breakfast TEXT NULL,
            lunch TEXT NULL,
            dinner TEXT NULL,
            updated_by BIGINT UNSIGNED NOT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_mess_weekday_menu (mess_id, weekday),
            FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
            FOREIGN KEY (updated_by) REFERENCES users(id)
        ) ENGINE=InnoDB'
    );
}
function ensure_meal_finance_schema(int $messId, int $managerId): void {
    $pdo = db();

    $pdo->exec('CREATE TABLE IF NOT EXISTS mess_meal_prices (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mess_id BIGINT UNSIGNED NOT NULL,
        meal_type ENUM("breakfast", "lunch", "dinner") NOT NULL,
        price DECIMAL(10,2) NOT NULL DEFAULT 0,
        updated_by BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_mess_meal_price (mess_id, meal_type),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
        FOREIGN KEY (updated_by) REFERENCES users(id)
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS meal_wallets (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        membership_id BIGINT UNSIGNED NOT NULL,
        balance DECIMAL(12,2) NOT NULL DEFAULT 0,
        reserved_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_meal_wallet_membership (membership_id),
        FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS meal_wallet_transactions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        wallet_id BIGINT UNSIGNED NOT NULL,
        transaction_type ENUM("top_up", "reservation", "charge", "release", "refund", "adjustment") NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        balance_after DECIMAL(12,2) NOT NULL,
        reserved_balance_after DECIMAL(12,2) NOT NULL DEFAULT 0,
        note VARCHAR(255) NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_meal_wallet_transactions_wallet_date (wallet_id, created_at),
        FOREIGN KEY (wallet_id) REFERENCES meal_wallets(id) ON DELETE CASCADE,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS meal_wallet_topup_requests (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mess_id BIGINT UNSIGNED NOT NULL,
        membership_id BIGINT UNSIGNED NOT NULL,
        wallet_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        payment_method ENUM("cash", "bkash", "nagad", "other") NOT NULL,
        transaction_id VARCHAR(100) NULL,
        student_note VARCHAR(255) NULL,
        status ENUM("pending", "approved", "rejected") NOT NULL DEFAULT "pending",
        review_note VARCHAR(255) NULL,
        reviewed_by BIGINT UNSIGNED NULL,
        reviewed_at TIMESTAMP NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_meal_wallet_topups_mess_status (mess_id, status, created_at),
        INDEX idx_meal_wallet_topups_membership (membership_id, created_at),
        UNIQUE KEY uniq_meal_wallet_topup_transaction (mess_id, transaction_id),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
        FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE,
        FOREIGN KEY (wallet_id) REFERENCES meal_wallets(id) ON DELETE CASCADE,
        FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS meal_reservations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mess_id BIGINT UNSIGNED NOT NULL,
        membership_id BIGINT UNSIGNED NOT NULL,
        wallet_id BIGINT UNSIGNED NOT NULL,
        meal_date DATE NOT NULL,
        meal_type ENUM("breakfast", "lunch", "dinner") NOT NULL,
        price DECIMAL(12,2) NOT NULL,
        status ENUM("reserved", "charged", "released") NOT NULL DEFAULT "reserved",
        served_at TIMESTAMP NULL,
        finalized_at TIMESTAMP NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_member_meal_reservation (membership_id, meal_date, meal_type),
        INDEX idx_mess_meal_reservations (mess_id, meal_date, meal_type, status),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
        FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE,
        FOREIGN KEY (wallet_id) REFERENCES meal_wallets(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS meal_serving_confirmations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mess_id BIGINT UNSIGNED NOT NULL,
        meal_date DATE NOT NULL,
        meal_type ENUM("breakfast", "lunch", "dinner") NOT NULL,
        served_count INT UNSIGNED NOT NULL DEFAULT 0,
        confirmed_by BIGINT UNSIGNED NOT NULL,
        confirmed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_mess_meal_serving_confirmation (mess_id, meal_date, meal_type),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
        FOREIGN KEY (confirmed_by) REFERENCES users(id)
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS meal_food_expenses (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mess_id BIGINT UNSIGNED NOT NULL,
        purchase_date DATE NOT NULL,
        merchant VARCHAR(180) NULL,
        amount DECIMAL(12,2) NOT NULL,
        items_text TEXT NULL,
        ocr_text MEDIUMTEXT NULL,
        receipt_filename VARCHAR(180) NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_meal_food_expenses_mess_date (mess_id, purchase_date, id),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
        FOREIGN KEY (created_by) REFERENCES users(id)
    ) ENGINE=InnoDB');

    // Seed the suggested starting prices only for meals that do not have a price yet.
    $seed = $pdo->prepare(
        'INSERT IGNORE INTO mess_meal_prices (mess_id, meal_type, price, updated_by)
         VALUES (?, ?, ?, ?)'
    );
    foreach (['breakfast' => '30.00', 'lunch' => '50.00', 'dinner' => '40.00'] as $mealType => $price) {
        $seed->execute([$messId, $mealType, $price, $managerId]);
    }
}

function location_column_exists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}
function ensure_mess_coordinates_schema(): void {
    static $ready = false;
    if ($ready) return;

    $pdo = db();
    if (!location_column_exists($pdo, 'messes', 'latitude')) {
        $pdo->exec('ALTER TABLE messes ADD COLUMN latitude DECIMAL(10,7) NULL AFTER address');
    }
    if (!location_column_exists($pdo, 'messes', 'longitude')) {
        $pdo->exec('ALTER TABLE messes ADD COLUMN longitude DECIMAL(10,7) NULL AFTER latitude');
    }

    $ready = true;
}

function location_index_exists(PDO $pdo, string $table, string $index): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $stmt->execute([$table, $index]);
    return (int)$stmt->fetchColumn() > 0;
}
function location_foreign_key_exists(PDO $pdo, string $table, string $column, string $referencedTable): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME = ?');
    $stmt->execute([$table, $column, $referencedTable]);
    return (int)$stmt->fetchColumn() > 0;
}
function ensure_mess_location_schema(?int $messId = null, bool $resetOldLocations = false): void {
    $pdo = db();

    // Correct hierarchy: a mess contains floors, and each floor contains blocks.
    $pdo->exec('CREATE TABLE IF NOT EXISTS mess_floors (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mess_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(60) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_mess_floor_name (mess_id, name),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE IF NOT EXISTS mess_blocks (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mess_id BIGINT UNSIGNED NOT NULL,
        floor_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(60) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_floor_block_name (floor_id, name),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
        FOREIGN KEY (floor_id) REFERENCES mess_floors(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    $columns = [
        'memberships' => ['block_id' => 'BIGINT UNSIGNED NULL', 'floor_id' => 'BIGINT UNSIGNED NULL'],
        'expenses' => ['scope_type' => 'VARCHAR(12) NOT NULL DEFAULT "mess"', 'block_id' => 'BIGINT UNSIGNED NULL', 'floor_id' => 'BIGINT UNSIGNED NULL', 'scope_label_snapshot' => 'VARCHAR(180) NULL'],
        'cleaning_duties' => ['scope_type' => 'VARCHAR(12) NOT NULL DEFAULT "mess"', 'block_id' => 'BIGINT UNSIGNED NULL', 'floor_id' => 'BIGINT UNSIGNED NULL', 'scope_label_snapshot' => 'VARCHAR(180) NULL', 'completed_at' => 'TIMESTAMP NULL DEFAULT NULL']
    ];
    foreach ($columns as $table => $tableColumns) {
        foreach ($tableColumns as $column => $definition) {
            if (!location_column_exists($pdo, $table, $column)) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            }
        }
    }

    // The previous release stored floors under blocks. Convert its existing
    // records first, then remove the obsolete floor-side block_id column.
    $hasLegacyFloorParent = location_column_exists($pdo, 'mess_floors', 'block_id');
    if (!location_column_exists($pdo, 'mess_blocks', 'floor_id')) {
        $pdo->exec('ALTER TABLE mess_blocks ADD COLUMN floor_id BIGINT UNSIGNED NULL AFTER mess_id');
    }
    // Convert the old hierarchy for other messes before removing its legacy column.
    if ($hasLegacyFloorParent && $resetOldLocations && $messId !== null) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS system_schema_migrations (
            version VARCHAR(100) PRIMARY KEY,
            applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB');
        $globalVersion = 'floor-parent-block-child-conversion-v1';
        $globalCheck = $pdo->prepare('SELECT version FROM system_schema_migrations WHERE version = ? LIMIT 1');
        $globalCheck->execute([$globalVersion]);

        if (!$globalCheck->fetchColumn()) {
        $pdo->exec('UPDATE expenses e
            LEFT JOIN mess_blocks b ON b.id = e.block_id
            LEFT JOIN mess_floors f ON f.id = e.floor_id
            SET e.scope_label_snapshot = CASE
                WHEN e.scope_type = "mess" THEN "Whole mess"
                WHEN e.scope_type = "block" THEN CONCAT("Block ", COALESCE(b.name, "previous block"))
                WHEN e.scope_type = "floor" THEN CONCAT("Block ", COALESCE(b.name, "previous block"), " · Floor ", COALESCE(f.name, "previous floor"))
                ELSE "Whole mess"
            END
            WHERE e.scope_label_snapshot IS NULL');
        $pdo->exec('UPDATE cleaning_duties cd
            LEFT JOIN mess_blocks b ON b.id = cd.block_id
            LEFT JOIN mess_floors f ON f.id = cd.floor_id
            SET cd.scope_label_snapshot = CASE
                WHEN cd.scope_type = "mess" THEN "Whole mess"
                WHEN cd.scope_type = "block" THEN CONCAT("Block ", COALESCE(b.name, "previous block"))
                WHEN cd.scope_type = "floor" THEN CONCAT("Block ", COALESCE(b.name, "previous block"), " · Floor ", COALESCE(f.name, "previous floor"))
                ELSE "Whole mess"
            END
            WHERE cd.scope_label_snapshot IS NULL');

        $pdo->beginTransaction();
        try {
            $floorRows = $pdo->query(
                'SELECT f.id, f.mess_id, f.block_id, f.name, b.name AS old_block_name
                 FROM mess_floors f
                 LEFT JOIN mess_blocks b ON b.id = f.block_id
                 ORDER BY f.id'
            )->fetchAll(PDO::FETCH_ASSOC);

            $canonicalFloors = [];
            $floorMap = [];
            foreach ($floorRows as $floor) {
                $floorKey = (int)$floor['mess_id'] . ':' . mb_strtolower(trim((string)$floor['name']), 'UTF-8');
                if (!isset($canonicalFloors[$floorKey])) {
                    $canonicalFloors[$floorKey] = (int)$floor['id'];
                }
                $floorMap[(int)$floor['id']] = $canonicalFloors[$floorKey];
            }

            $pairMap = [];
            $blockForCanonicalPair = [];
            $oldBlockFloors = [];
            $oldBlockReused = [];
            foreach ($floorRows as $floor) {
                $oldFloorId = (int)$floor['id'];
                $oldBlockId = (int)($floor['block_id'] ?? 0);
                $oldBlockName = trim((string)($floor['old_block_name'] ?? ''));
                if ($oldBlockId < 1 || $oldBlockName === '') continue;

                $newFloorId = $floorMap[$oldFloorId];
                $canonicalPair = $oldBlockId . ':' . $newFloorId;
                if (!isset($blockForCanonicalPair[$canonicalPair])) {
                    if (empty($oldBlockReused[$oldBlockId])) {
                        $newBlockId = $oldBlockId;
                        $updateOldBlock = $pdo->prepare(
                            'UPDATE mess_blocks SET floor_id = ? WHERE id = ? AND mess_id = ?'
                        );
                        $updateOldBlock->execute([$newFloorId, $oldBlockId, (int)$floor['mess_id']]);
                        $oldBlockReused[$oldBlockId] = true;
                    } else {
                        $insertBlock = $pdo->prepare(
                            'INSERT INTO mess_blocks (mess_id, floor_id, name) VALUES (?, ?, ?)'
                        );
                        $insertBlock->execute([(int)$floor['mess_id'], $newFloorId, $oldBlockName]);
                        $newBlockId = (int)$pdo->lastInsertId();
                    }
                    $blockForCanonicalPair[$canonicalPair] = $newBlockId;
                    $oldBlockFloors[$oldBlockId][$newFloorId] = $oldFloorId;
                }
                $pairMap[$oldBlockId . ':' . $oldFloorId] = [
                    'block_id' => $blockForCanonicalPair[$canonicalPair],
                    'floor_id' => $newFloorId
                ];
            }

            $members = $pdo->query(
                'SELECT id, mess_id, block_id, floor_id FROM memberships
                 WHERE block_id IS NOT NULL OR floor_id IS NOT NULL'
            )->fetchAll(PDO::FETCH_ASSOC);
            $updateMember = $pdo->prepare(
                'UPDATE memberships SET block_id = ?, floor_id = ? WHERE id = ?'
            );
            foreach ($members as $member) {
                $oldBlockId = (int)($member['block_id'] ?? 0);
                $oldFloorId = (int)($member['floor_id'] ?? 0);
                $mapped = $pairMap[$oldBlockId . ':' . $oldFloorId] ?? null;
                if (!$mapped && $oldBlockId > 0 && $oldFloorId === 0) {
                    $choices = $oldBlockFloors[$oldBlockId] ?? [];
                    if (count($choices) === 1) {
                        $onlyOldFloorId = (int)reset($choices);
                        $mapped = $pairMap[$oldBlockId . ':' . $onlyOldFloorId] ?? null;
                    }
                }
                if ($mapped) {
                    $updateMember->execute([$mapped['block_id'], $mapped['floor_id'], (int)$member['id']]);
                } elseif ($oldBlockId === 0 && $oldFloorId > 0 && isset($floorMap[$oldFloorId])) {
                    $updateMember->execute([null, $floorMap[$oldFloorId], (int)$member['id']]);
                } else {
                    $updateMember->execute([null, null, (int)$member['id']]);
                }
            }

            foreach (['expenses', 'cleaning_duties'] as $table) {
                $records = $pdo->query(
                    "SELECT id, block_id, floor_id FROM {$table}
                     WHERE scope_type = 'floor' AND block_id IS NOT NULL AND floor_id IS NOT NULL"
                )->fetchAll(PDO::FETCH_ASSOC);
                $updateAreaRecord = $pdo->prepare(
                    "UPDATE {$table} SET scope_type = 'block', block_id = ?, floor_id = ? WHERE id = ?"
                );
                foreach ($records as $record) {
                    $mapped = $pairMap[(int)$record['block_id'] . ':' . (int)$record['floor_id']] ?? null;
                    if ($mapped) {
                        $updateAreaRecord->execute([$mapped['block_id'], $mapped['floor_id'], (int)$record['id']]);
                    } else {
                        $clearRecord = $pdo->prepare("UPDATE {$table} SET block_id = NULL, floor_id = NULL WHERE id = ?");
                        $clearRecord->execute([(int)$record['id']]);
                    }
                }
                $pdo->exec("UPDATE {$table} SET block_id = NULL, floor_id = NULL WHERE scope_type = 'block'");
            }

            foreach ($floorMap as $oldFloorId => $newFloorId) {
                if ($oldFloorId === $newFloorId) continue;
                foreach (['memberships', 'expenses', 'cleaning_duties'] as $table) {
                    $updateFloor = $pdo->prepare("UPDATE {$table} SET floor_id = ? WHERE floor_id = ?");
                    $updateFloor->execute([$newFloorId, $oldFloorId]);
                }
                $deleteDuplicateFloor = $pdo->prepare('DELETE FROM mess_floors WHERE id = ?');
                $deleteDuplicateFloor->execute([$oldFloorId]);
            }

            $pdo->exec('UPDATE memberships SET block_id = NULL WHERE block_id IN (SELECT id FROM mess_blocks WHERE floor_id IS NULL)');
            foreach (['expenses', 'cleaning_duties'] as $table) {
                $pdo->exec("UPDATE {$table} SET block_id = NULL, floor_id = NULL WHERE block_id IN (SELECT id FROM mess_blocks WHERE floor_id IS NULL)");
            }
            $pdo->exec('DELETE FROM mess_blocks WHERE floor_id IS NULL');
            $pdo->prepare('INSERT INTO system_schema_migrations (version) VALUES (?)')->execute([$globalVersion]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        }

        // Remove the legacy floor-to-block foreign key before dropping the
        // old block index it depends on. MySQL rejects dropping a referenced index.
        $legacyFloorFkStmt = $pdo->prepare(
            'SELECT DISTINCT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
               AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME = ?'
        );
        $legacyFloorFkStmt->execute(['mess_floors', 'block_id', 'mess_blocks']);
        foreach ($legacyFloorFkStmt->fetchAll(PDO::FETCH_COLUMN) as $constraintName) {
            $safeConstraintName = preg_replace('/[^A-Za-z0-9_]/', '', (string)$constraintName);
            if ($safeConstraintName !== '') {
                $pdo->exec("ALTER TABLE mess_floors DROP FOREIGN KEY {$safeConstraintName}");
            }
        }
        // Keep the mess_id foreign key supported when replacing the old
        // unique (mess_id, name) index with the new (floor_id, name) index.
        if (!location_index_exists($pdo, 'mess_blocks', 'idx_mess_blocks_mess_id')) {
            $pdo->exec('ALTER TABLE mess_blocks ADD INDEX idx_mess_blocks_mess_id (mess_id)');
        }
        if (location_index_exists($pdo, 'mess_blocks', 'uniq_mess_block_name')) {
            $pdo->exec('ALTER TABLE mess_blocks DROP INDEX uniq_mess_block_name');
        }
        if (location_index_exists($pdo, 'mess_floors', 'uniq_block_floor_name')) {
            $pdo->exec('ALTER TABLE mess_floors DROP INDEX uniq_block_floor_name');
        }
        $pdo->exec('ALTER TABLE mess_floors DROP COLUMN block_id');
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS mess_location_migrations (
        mess_id BIGINT UNSIGNED NOT NULL,
        version VARCHAR(80) NOT NULL,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (mess_id, version),
        FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    // Reset only this manager's mess, once. Preserve every existing bill,
    // individual payment share, and cleaning record, including its old area label.
    $version = 'reset-old-floor-block-setup-v1';
    if ($resetOldLocations && $messId !== null) {
        $check = $pdo->prepare('SELECT version FROM mess_location_migrations WHERE mess_id = ? AND version = ? LIMIT 1');
        $check->execute([$messId, $version]);
        if (!$check->fetchColumn()) {
            $pdo->beginTransaction();
            try {
                $snapshotExpenses = $pdo->prepare('UPDATE expenses e
                    LEFT JOIN mess_blocks b ON b.id = e.block_id
                    LEFT JOIN mess_floors f ON f.id = e.floor_id
                    SET e.scope_label_snapshot = CASE
                        WHEN e.scope_type = "mess" THEN "Whole mess"
                        WHEN e.scope_type = "block" THEN CONCAT("Block ", COALESCE(b.name, "previous block"))
                        WHEN e.scope_type = "floor" THEN CONCAT("Block ", COALESCE(b.name, "previous block"), " · Floor ", COALESCE(f.name, "previous floor"))
                        ELSE "Whole mess"
                    END
                    WHERE e.mess_id = ? AND e.scope_label_snapshot IS NULL');
                $snapshotExpenses->execute([$messId]);

                $snapshotCleaning = $pdo->prepare('UPDATE cleaning_duties cd
                    LEFT JOIN mess_blocks b ON b.id = cd.block_id
                    LEFT JOIN mess_floors f ON f.id = cd.floor_id
                    SET cd.scope_label_snapshot = CASE
                        WHEN cd.scope_type = "mess" THEN "Whole mess"
                        WHEN cd.scope_type = "block" THEN CONCAT("Block ", COALESCE(b.name, "previous block"))
                        WHEN cd.scope_type = "floor" THEN CONCAT("Block ", COALESCE(b.name, "previous block"), " · Floor ", COALESCE(f.name, "previous floor"))
                        ELSE "Whole mess"
                    END
                    WHERE cd.mess_id = ? AND cd.scope_label_snapshot IS NULL');
                $snapshotCleaning->execute([$messId]);

                $clearMembers = $pdo->prepare('UPDATE memberships SET block_id = NULL, floor_id = NULL WHERE mess_id = ?');
                $clearMembers->execute([$messId]);
                $clearExpenses = $pdo->prepare('UPDATE expenses SET block_id = NULL, floor_id = NULL WHERE mess_id = ?');
                $clearExpenses->execute([$messId]);
                $clearCleaning = $pdo->prepare('UPDATE cleaning_duties SET block_id = NULL, floor_id = NULL WHERE mess_id = ?');
                $clearCleaning->execute([$messId]);

                // Remove this mess's child blocks and parent floors separately.
                $deleteBlocks = $pdo->prepare('DELETE FROM mess_blocks WHERE mess_id = ?');
                $deleteBlocks->execute([$messId]);
                $deleteFloors = $pdo->prepare('DELETE FROM mess_floors WHERE mess_id = ?');
                $deleteFloors->execute([$messId]);

                $pdo->prepare('INSERT INTO mess_location_migrations (mess_id, version) VALUES (?, ?)')->execute([$messId, $version]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
    }

    // Add the new hierarchy constraints only after the legacy floor-side
    // parent column has been removed; this avoids a temporary circular FK.
    if (!location_column_exists($pdo, 'mess_floors', 'block_id')) {
        if (!location_index_exists($pdo, 'mess_blocks', 'uniq_floor_block_name')) {
            $pdo->exec('ALTER TABLE mess_blocks ADD UNIQUE KEY uniq_floor_block_name (floor_id, name)');
        }
        if (!location_index_exists($pdo, 'mess_floors', 'uniq_mess_floor_name')) {
            $pdo->exec('ALTER TABLE mess_floors ADD UNIQUE KEY uniq_mess_floor_name (mess_id, name)');
        }
        if (!location_foreign_key_exists($pdo, 'mess_blocks', 'floor_id', 'mess_floors')) {
            $pdo->exec('ALTER TABLE mess_blocks ADD CONSTRAINT fk_mess_blocks_floor FOREIGN KEY (floor_id) REFERENCES mess_floors(id) ON DELETE CASCADE');
        }
    }
}

try {
    if (sm_otp_dispatch($method, $path, $data)) exit;

    if ($method === 'GET' && $path === '/health') json_response(['ok'=>true,'service'=>'SmartMess AI API']);

    if ($method === 'POST' && $path === '/auth/register') {
        require_fields($data, ['role','full_name','login_id','password']);
        if (!in_array($data['role'], ['student','manager'], true)) json_response(['error'=>'Only student and manager self-registration is allowed'],422);
        $stmt = db()->prepare('INSERT INTO users (role,full_name,login_id,email,phone,password_hash) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$data['role'],$data['full_name'],$data['login_id'],$data['email'] ?? null,$data['phone'] ?? null,password_hash($data['password'], PASSWORD_DEFAULT)]);
        $id = (int)db()->lastInsertId();
        $token = issue_token($id);
        json_response(['user'=>['id'=>$id,'role'=>$data['role'],'full_name'=>$data['full_name'],'login_id'=>$data['login_id']],'token'=>$token],201);
    }

    if ($method === 'POST' && $path === '/auth/login') {
        require_fields($data, ['login_id','password']);
        $stmt = db()->prepare('SELECT * FROM users WHERE login_id=? OR email=? LIMIT 1');
        $stmt->execute([$data['login_id'],$data['login_id']]); $user=$stmt->fetch();
        if (!$user || !password_verify($data['password'],$user['password_hash'])) json_response(['error'=>'Invalid login credentials'],401);
        if (($user['role'] ?? '') === 'guard') {
            $assignment = db()->prepare(
                'SELECT 1 FROM mess_staff WHERE user_id = ? AND staff_role = "guard" LIMIT 1'
            );
            $assignment->execute([(int)$user['id']]);
            if (!$assignment->fetchColumn()) {
                json_response(['error' => 'This guard account is no longer assigned to a mess. Contact your manager.'], 403);
            }
        }
        $token=issue_token((int)$user['id']);
        json_response(['user'=>['id'=>(int)$user['id'],'role'=>$user['role'],'full_name'=>$user['full_name'],'login_id'=>$user['login_id']],'token'=>$token]);
    }

    if ($method === 'POST' && $path === '/auth/logout') {
        $u=auth_user(); db()->prepare('DELETE FROM api_tokens WHERE id=?')->execute([$u['token_id']]); json_response(['ok'=>true]);
    }
    if ($method === 'GET' && $path === '/me') {
        $u = auth_user();

        // Apply the account-security migration only when a profile is requested,
        // not on every authenticated API request.
        sm_otp_ensure_schema();
        $verificationStmt = db()->prepare(
            'SELECT email_verified_at, phone_verified_at FROM users WHERE id = ? LIMIT 1'
        );
        $verificationStmt->execute([(int)$u['id']]);
        $u = array_merge($u, $verificationStmt->fetch() ?: []);

        unset($u['token_id']);
        $membership = active_membership((int)$u['id']);

        if ($membership) {
            ensure_mess_location_schema();
            $locationStmt = db()->prepare(
                'SELECT b.name AS block_name, f.name AS floor_name
                 FROM memberships mm
                 LEFT JOIN mess_blocks b ON b.id = mm.block_id
                 LEFT JOIN mess_floors f ON f.id = mm.floor_id
                 WHERE mm.id = ? LIMIT 1'
            );
            $locationStmt->execute([$membership['id']]);
            $location = $locationStmt->fetch() ?: [];
            $membership['block_name'] = $location['block_name'] ?? null;
            $membership['floor_name'] = $location['floor_name'] ?? null;
        }

        json_response(['user' => $u, 'membership' => $membership]);
    }

    if ($method === 'PUT' && $path === '/me') {
        $u=auth_user();
        $name=trim((string)($data['full_name']??$u['full_name']));
        if($name==='')json_response(['error'=>'Full name cannot be empty'],422);
        // Contact changes require the dedicated OTP verification endpoints.
        db()->prepare('UPDATE users SET full_name=? WHERE id=?')->execute([$name,$u['id']]);
        json_response(['ok'=>true]);
    }
    // Change password for the authenticated user.
    if ($method === 'POST' && $path === '/me/change-password') {
        $u = auth_user();

        $currentPassword = (string)($data['current_password'] ?? '');
        $newPassword = (string)($data['new_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '') {
            json_response([
                'error' => 'Please provide both passwords.'
            ], 422);
        }

        if (strlen($newPassword) < 8) {
            json_response([
                'error' => 'New password must contain at least 8 characters.'
            ], 422);
        }

        if ($currentPassword === $newPassword) {
            json_response([
                'error' => 'New password must be different from the current password.'
            ], 422);
        }

        $stmt = db()->prepare(
            'SELECT password_hash FROM users WHERE id = ? LIMIT 1'
        );

        $stmt->execute([$u['id']]);
        $account = $stmt->fetch();

        if (
            !$account ||
            !password_verify(
                $currentPassword,
                $account['password_hash']
            )
        ) {
            json_response([
                'error' => 'Current password is incorrect.'
            ], 422);
        }

        $newHash = password_hash(
            $newPassword,
            PASSWORD_DEFAULT
        );

        db()->prepare(
            'UPDATE users SET password_hash = ? WHERE id = ?'
        )->execute([
            $newHash,
            $u['id']
        ]);

        json_response([
            'ok' => true,
            'message' => 'Password changed successfully.'
        ]);
    }
    if ($method === 'POST' && $path === '/staff') {
        $u = auth_user(['manager']);
        require_fields($data, ['full_name', 'staff_code', 'password']);
        if (isset($data['staff_role']) && $data['staff_role'] !== 'guard') {
            json_response(['error' => 'Only security guard accounts can be created here.'], 422);
        }

        $mess = manager_mess((int)$u['id']);
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO users (role,full_name,login_id,password_hash) VALUES (?,?,?,?)')
            ->execute(['guard', $data['full_name'], $data['staff_code'], password_hash($data['password'], PASSWORD_DEFAULT)]);
        $guardId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO mess_staff (mess_id,user_id,staff_role,staff_code,created_by) VALUES (?,?,?,?,?)')
            ->execute([$mess['id'], $guardId, 'guard', $data['staff_code'], $u['id']]);
        $pdo->commit();

        json_response([
            'user_id' => $guardId,
            'staff_code' => $data['staff_code'],
            'role' => 'guard'
        ], 201);
    }
    if ($method === 'PUT' && preg_match('#^/staff/(\\d+)/password$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['new_password']);
        $newPassword = (string)$data['new_password'];
        if (strlen($newPassword) < 8 || strlen($newPassword) > 200) {
            json_response(['error' => 'Password must contain between 8 and 200 characters.'], 422);
        }
        $staffId = (int)$m[1];
        $check = db()->prepare(
            'SELECT ms.user_id FROM mess_staff ms
             WHERE ms.id = ? AND ms.mess_id = ? AND ms.staff_role = "guard" LIMIT 1'
        );
        $check->execute([$staffId, (int)$mess['id']]);
        $guard = $check->fetch();
        if (!$guard) json_response(['error' => 'Guard not found in the selected mess.'], 404);

        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND role = "guard"')
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int)$guard['user_id']]);
        $pdo->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([(int)$guard['user_id']]);
        $pdo->commit();
        json_response(['ok' => true, 'message' => 'Guard password updated.']);
    }

    if ($method === 'DELETE' && preg_match('#^/staff/(\\d+)$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        $staffId = (int)$m[1];
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $check = $pdo->prepare(
                'SELECT ms.user_id FROM mess_staff ms
                 WHERE ms.id = ? AND ms.mess_id = ? AND ms.staff_role = "guard" FOR UPDATE'
            );
            $check->execute([$staffId, (int)$mess['id']]);
            $guard = $check->fetch();
            if (!$guard) {
                $pdo->rollBack();
                json_response(['error' => 'Guard not found in the selected mess.'], 404);
            }

            $pdo->prepare('DELETE FROM mess_staff WHERE id = ? AND mess_id = ?')
                ->execute([$staffId, (int)$mess['id']]);
            $remaining = $pdo->prepare('SELECT COUNT(*) FROM mess_staff WHERE user_id = ?');
            $remaining->execute([(int)$guard['user_id']]);
            $hasOtherAssignments = (int)$remaining->fetchColumn() > 0;
            if (!$hasOtherAssignments) {
                $pdo->prepare('DELETE FROM api_tokens WHERE user_id = ?')
                    ->execute([(int)$guard['user_id']]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        json_response(['ok' => true, 'history_preserved' => true]);
    }

        // List guard accounts belonging to the authenticated manager's mess.
    if ($method === 'GET' && $path === '/staff') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        $stmt = db()->prepare(
            'SELECT
                ms.id AS staff_record_id,
                ms.user_id,
                ms.staff_role,
                ms.staff_code,
                ms.created_at,
                u.full_name,
                u.login_id
             FROM mess_staff ms
             JOIN users u ON u.id = ms.user_id
             WHERE ms.mess_id = ? AND ms.staff_role = "guard"
             ORDER BY ms.created_at DESC'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'staff' => $stmt->fetchAll()
        ]);
    }
    // Map endpoints are returned at runtime so tile/geocoding providers can be
    // switched from Railway variables without requiring a new mobile APK.
    if ($method === 'GET' && $path === '/maps/config') {
        $mapsApiKey = trim((string)(getenv('GOOGLE_MAPS_WEB_API_KEY') ?: ''));
        $osmTileUrl = trim((string)(getenv('OSM_TILE_URL_TEMPLATE') ?: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'));
        $osmGeocodingBaseUrl = trim((string)(getenv('OSM_GEOCODING_BASE_URL') ?: 'https://nominatim.openstreetmap.org'));
        json_response([
            'maps_api_key' => $mapsApiKey,
            'available' => $mapsApiKey !== '',
            'osm_tile_url_template' => $osmTileUrl,
            'osm_geocoding_base_url' => $osmGeocodingBaseUrl
        ]);
    }

    // Nominatim's public service is shared by the whole application. Cache
    // normalized queries in MySQL and enforce one upstream request per second
    // globally, rather than separately on each student's phone.
    if ($method === 'GET' && $path === '/maps/places/search') {
        $query = trim((string)($_GET['q'] ?? ''));
        $query = preg_replace('/\s+/', ' ', $query) ?? $query;
        if (mb_strlen($query) < 2 || mb_strlen($query) > 120) {
            json_response(['error' => 'Enter a search between 2 and 120 characters.'], 422);
        }

        $baseUrl = rtrim(trim((string)(getenv('OSM_GEOCODING_BASE_URL') ?: 'https://nominatim.openstreetmap.org')), '/');
        if (!preg_match('#^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[^\s]*)?$#i', $baseUrl)) {
            json_response(['error' => 'The configured place-search service URL is invalid.'], 503);
        }

        $pdo = db();
        $pdo->exec('CREATE TABLE IF NOT EXISTS map_place_search_cache (
            query_hash CHAR(64) PRIMARY KEY,
            query_text VARCHAR(120) NOT NULL,
            results_json LONGTEXT NOT NULL,
            cached_at DATETIME NOT NULL,
            INDEX idx_map_place_search_cache_time (cached_at)
        ) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE IF NOT EXISTS map_place_search_rate_limits (
            service_key VARCHAR(40) PRIMARY KEY,
            next_request_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB');
        $pdo->exec("INSERT IGNORE INTO map_place_search_rate_limits (service_key, next_request_at) VALUES ('nominatim', '1970-01-01 00:00:00.000000')");

        $queryHash = hash('sha256', mb_strtolower($query));
        $pdo->beginTransaction();
        $cacheStmt = $pdo->prepare('SELECT results_json FROM map_place_search_cache WHERE query_hash = ? AND cached_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) LIMIT 1');
        $cacheStmt->execute([$queryHash]);
        $cachedJson = $cacheStmt->fetchColumn();
        if ($cachedJson !== false) {
            $pdo->commit();
            $cachedResults = json_decode((string)$cachedJson, true);
            json_response(['results' => is_array($cachedResults) ? $cachedResults : [], 'cached' => true]);
        }

        $rateStmt = $pdo->query("SELECT (next_request_at > UTC_TIMESTAMP(6)) AS waiting FROM map_place_search_rate_limits WHERE service_key = 'nominatim' FOR UPDATE");
        $rateState = $rateStmt->fetch();
        if ((int)($rateState['waiting'] ?? 0) === 1) {
            $pdo->commit();
            header('Retry-After: 1');
            json_response(['error' => 'Place search is busy. Please wait a moment and try again.'], 429);
        }

        $pdo->exec("UPDATE map_place_search_rate_limits SET next_request_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE service_key = 'nominatim'");
        $pdo->commit();

        $searchUrl = $baseUrl . '/search?' . http_build_query([
            'q' => $query,
            'format' => 'jsonv2',
            'addressdetails' => '1',
            'countrycodes' => 'bd',
            'limit' => '6'
        ]);
        $requestContext = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Accept: application/json\r\nUser-Agent: SmartMessAI/1.2 (+https://smartmess-ai-public.vercel.app; contact: smartmessai@gmail.com)\r\n",
                'timeout' => 12,
                'ignore_errors' => true
            ]
        ]);
        $responseBody = @file_get_contents($searchUrl, false, $requestContext);
        $statusLine = $http_response_header[0] ?? '';
        preg_match('/\s([0-9]{3})\s/', $statusLine, $statusMatches);
        $upstreamStatus = (int)($statusMatches[1] ?? 0);
        if ($responseBody === false || $upstreamStatus !== 200) {
            if ($upstreamStatus === 429) {
                json_response(['error' => 'Place search is temporarily busy. Please try again later.'], 503);
            }
            json_response(['error' => 'The place-search service is temporarily unavailable.'], 502);
        }

        $upstreamResults = json_decode($responseBody, true);
        if (!is_array($upstreamResults)) {
            json_response(['error' => 'The place-search service returned an invalid response.'], 502);
        }

        $cacheWrite = $pdo->prepare('INSERT INTO map_place_search_cache (query_hash, query_text, results_json, cached_at) VALUES (?, ?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE query_text = VALUES(query_text), results_json = VALUES(results_json), cached_at = UTC_TIMESTAMP()');
        $cacheWrite->execute([$queryHash, $query, json_encode($upstreamResults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        json_response(['results' => $upstreamResults, 'cached' => false]);
    }

    if ($method === 'POST' && $path === '/messes') {
        $u = auth_user(['manager']);
        require_fields($data, ['name']);
        ensure_mess_coordinates_schema();

        $latitudeText = trim((string)($data['latitude'] ?? ''));
        $longitudeText = trim((string)($data['longitude'] ?? ''));
        if (($latitudeText === '') !== ($longitudeText === '')) {
            json_response(['error' => 'Provide both map coordinates or leave both empty.'], 422);
        }

        $latitude = null;
        $longitude = null;
        if ($latitudeText !== '') {
            if (!is_numeric($latitudeText) || !is_numeric($longitudeText)) {
                json_response(['error' => 'Map coordinates must be valid numbers.'], 422);
            }
            $latitude = (float)$latitudeText;
            $longitude = (float)$longitudeText;
            if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                json_response(['error' => 'Map coordinates are outside their valid range.'], 422);
            }
        }

        $name = trim((string)$data['name']);
        if ($name === '' || mb_strlen($name) > 150) {
            json_response(['error' => 'Mess name must contain 1 to 150 characters.'], 422);
        }
        $address = trim((string)($data['address'] ?? ''));
        if (mb_strlen($address) > 255) {
            json_response(['error' => 'Address must be 255 characters or fewer.'], 422);
        }

        $code = strtoupper(preg_replace('/[^A-Z0-9]/', '', substr($name, 0, 3))) . '-' . random_int(1000, 9999);
        $stmt = db()->prepare(
            'INSERT INTO messes (manager_id, name, mess_code, address, latitude, longitude, capacity)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int)$u['id'],
            $name,
            $code,
            $address === '' ? null : $address,
            $latitude,
            $longitude,
            max(1, (int)($data['capacity'] ?? 50))
        ]);
        json_response(['id' => (int)db()->lastInsertId(), 'mess_code' => $code], 201);
    }
    // Return only this manager's messes for the portal's active-mess selector.
    if ($method === 'GET' && $path === '/my-messes') {
        $u = auth_user(['manager']);
        ensure_mess_coordinates_schema();
        $stmt = db()->prepare(
            'SELECT m.id, m.name, m.mess_code, m.address, m.latitude, m.longitude, m.capacity, m.created_at,
                    (SELECT COUNT(*) FROM memberships mm
                     WHERE mm.mess_id = m.id AND mm.status = "active") AS active_members
             FROM messes m
             WHERE m.manager_id = ?
             ORDER BY m.id DESC'
        );
        $stmt->execute([(int)$u['id']]);
        json_response(['messes' => $stmt->fetchAll()]);
    }

    // Get the manager's explicitly selected mess.
    if ($method === 'GET' && $path === '/my-mess') {
        $u = auth_user(['manager']);
        ensure_mess_coordinates_schema();

        // Find the manager's most recently created mess.
        $mess = manager_mess((int)$u['id']);

        $stmt = db()->prepare(
            'SELECT
                id,
                name,
                mess_code,
                address,
                latitude,
                longitude,
                capacity,
                (
                    SELECT COUNT(*)
                    FROM memberships mm
                    WHERE mm.mess_id = messes.id
                    AND mm.status = "active"
                ) AS active_members
            FROM messes
            WHERE id = ?
            LIMIT 1'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'mess' => $stmt->fetch()
        ]);
    }

    // Update the authenticated manager's mess information.
    if ($method === 'PUT' && $path === '/my-mess') {
        $u = auth_user(['manager']);
        ensure_mess_coordinates_schema();
        $mess = manager_mess((int)$u['id']);

        $name = trim((string)($data['name'] ?? ''));
        $address = trim((string)($data['address'] ?? ''));

        $latitude = $mess['latitude'] ?? null;
        $longitude = $mess['longitude'] ?? null;
        $coordinatesProvided = array_key_exists('latitude', $data) || array_key_exists('longitude', $data);
        if ($coordinatesProvided) {
            $latitudeText = trim((string)($data['latitude'] ?? ''));
            $longitudeText = trim((string)($data['longitude'] ?? ''));

            if ($latitudeText === '' && $longitudeText === '') {
                $latitude = null;
                $longitude = null;
            } elseif ($latitudeText === '' || $longitudeText === '') {
                json_response(['error' => 'Enter both latitude and longitude, or clear both fields.'], 422);
            } elseif (!is_numeric($latitudeText) || !is_numeric($longitudeText)) {
                json_response(['error' => 'Latitude and longitude must be valid numbers.'], 422);
            } else {
                $latitude = (float)$latitudeText;
                $longitude = (float)$longitudeText;
                if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                    json_response(['error' => 'Latitude must be between -90 and 90, and longitude between -180 and 180.'], 422);
                }
            }
        }

        $capacity = filter_var(
            $data['capacity'] ?? null,
            FILTER_VALIDATE_INT
        );

        $nameLength = function_exists('mb_strlen')
            ? mb_strlen($name, 'UTF-8')
            : strlen($name);

        $addressLength = function_exists('mb_strlen')
            ? mb_strlen($address, 'UTF-8')
            : strlen($address);

        if ($name === '') {
            json_response(['error' => 'Mess name cannot be empty.'], 422);
        }

        if ($nameLength > 150) {
            json_response(['error' => 'Mess name cannot exceed 150 characters.'], 422);
        }

        if ($addressLength > 255) {
            json_response(['error' => 'Address cannot exceed 255 characters.'], 422);
        }

        if ($capacity === false || $capacity < 1) {
            json_response(['error' => 'Capacity must be a whole number greater than zero.'], 422);
        }

        // Count the currently active members.
        $stmt = db()->prepare(
            'SELECT COUNT(*)
            FROM memberships
            WHERE mess_id = ? AND status = "active"'
        );

        $stmt->execute([(int)$mess['id']]);
        $activeMembers = (int)$stmt->fetchColumn();

        if ($capacity < $activeMembers) {
            json_response([
                'error' => "Capacity cannot be lower than the {$activeMembers} active members."
            ], 422);
        }

        // Update only the mess owned by this manager.
        db()->prepare(
            'UPDATE messes
            SET name = ?, address = ?, capacity = ?, latitude = ?, longitude = ?
            WHERE id = ? AND manager_id = ?'
        )->execute([
            $name,
            $address === '' ? null : $address,
            $capacity,
            $latitude,
            $longitude,
            (int)$mess['id'],
            (int)$u['id']
        ]);

        json_response([
            'ok' => true,
            'message' => 'Mess details updated successfully.'
        ]);
    }

    if ($method === 'GET' && $path === '/areas') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_mess_location_schema();

        $blockStmt = db()->prepare(
            'SELECT b.id, b.name, b.floor_id, f.name AS floor_name
             FROM mess_blocks b
             JOIN mess_floors f ON f.id = b.floor_id
             WHERE b.mess_id = ?
             ORDER BY f.name, b.name'
        );
        $blockStmt->execute([$mess['id']]);

        $floorStmt = db()->prepare(
            'SELECT id, name FROM mess_floors WHERE mess_id = ? ORDER BY name'
        );
        $floorStmt->execute([$mess['id']]);

        json_response(['blocks' => $blockStmt->fetchAll(), 'floors' => $floorStmt->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/blocks') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_mess_location_schema();
        $floorId = filter_var($data['floor_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string)($data['name'] ?? ''));

        if ($floorId === false || $floorId < 1) {
            json_response(['error' => 'Please select a valid floor.'], 422);
        }
        if ($name === '' || mb_strlen($name) > 60) {
            json_response(['error' => 'Block name must contain 1 to 60 characters.'], 422);
        }

        $floorStmt = db()->prepare('SELECT id FROM mess_floors WHERE id = ? AND mess_id = ? LIMIT 1');
        $floorStmt->execute([$floorId, $mess['id']]);
        if (!$floorStmt->fetch()) json_response(['error' => 'Selected floor was not found in your mess.'], 404);

        $exists = db()->prepare(
            'SELECT id FROM mess_blocks WHERE floor_id = ? AND LOWER(name) = LOWER(?) LIMIT 1'
        );
        $exists->execute([$floorId, $name]);
        if ($exists->fetch()) json_response(['error' => 'This block already exists on the selected floor.'], 409);

        $stmt = db()->prepare('INSERT INTO mess_blocks (mess_id, floor_id, name) VALUES (?, ?, ?)');
        $stmt->execute([$mess['id'], $floorId, $name]);
        json_response(['ok' => true, 'id' => (int)db()->lastInsertId()], 201);
    }

    if ($method === 'POST' && $path === '/floors') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_mess_location_schema();
        $name = trim((string)($data['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 60) {
            json_response(['error' => 'Floor name must contain 1 to 60 characters.'], 422);
        }

        $exists = db()->prepare(
            'SELECT id FROM mess_floors WHERE mess_id = ? AND LOWER(name) = LOWER(?) LIMIT 1'
        );
        $exists->execute([$mess['id'], $name]);
        if ($exists->fetch()) json_response(['error' => 'This floor already exists in your mess.'], 409);

        $stmt = db()->prepare('INSERT INTO mess_floors (mess_id, name) VALUES (?, ?)');
        $stmt->execute([$mess['id'], $name]);
        json_response(['ok' => true, 'id' => (int)db()->lastInsertId()], 201);
    }

    // Search coordinates are supplied only for this request and are never stored.
    if ($method === 'POST' && $path === '/messes/nearby') {
        auth_user(['student']);
        ensure_mess_coordinates_schema();

        $latitudeRaw = $data['latitude'] ?? null;
        $longitudeRaw = $data['longitude'] ?? null;
        $radiusRaw = $data['radius_km'] ?? 5;

        if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw) || !is_numeric($radiusRaw)) {
            json_response(['error' => 'Valid latitude, longitude and radius are required.'], 422);
        }

        $latitude = (float)$latitudeRaw;
        $longitude = (float)$longitudeRaw;
        $radiusKm = (float)$radiusRaw;
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            json_response(['error' => 'Latitude or longitude is outside its valid range.'], 422);
        }
        if ($radiusKm < 1 || $radiusKm > 50) {
            json_response(['error' => 'Search radius must be between 1 and 50 km.'], 422);
        }

        $distanceExpression = '6371.0088 * ACOS(LEAST(1.0, GREATEST(-1.0,
            COS(RADIANS(?)) * COS(RADIANS(m.latitude)) *
            COS(RADIANS(m.longitude) - RADIANS(?)) +
            SIN(RADIANS(?)) * SIN(RADIANS(m.latitude))
        )))';

        $stmt = db()->prepare(
            'SELECT m.id, m.name, m.mess_code, m.address, m.latitude, m.longitude,
                    m.capacity,
                    (SELECT COUNT(*) FROM memberships mm
                     WHERE mm.mess_id = m.id AND mm.status = "active") AS active_members,
                    ' . $distanceExpression . ' AS distance_km
             FROM messes m
             WHERE m.latitude IS NOT NULL
               AND m.longitude IS NOT NULL
               AND m.capacity > (
                   SELECT COUNT(*) FROM memberships mm
                   WHERE mm.mess_id = m.id AND mm.status = "active"
               )
             HAVING distance_km <= ?
             ORDER BY distance_km ASC, m.name ASC'
        );
        $stmt->execute([$latitude, $longitude, $latitude, $radiusKm]);
        $messes = $stmt->fetchAll();

        $locatedAvailableStmt = db()->query(
            'SELECT COUNT(*) FROM messes m
             WHERE m.latitude IS NOT NULL AND m.longitude IS NOT NULL
               AND m.capacity > (
                   SELECT COUNT(*) FROM memberships mm
                   WHERE mm.mess_id = m.id AND mm.status = "active"
               )'
        );

        json_response([
            'messes' => $messes,
            'radius_km' => $radiusKm,
            'has_located_available_messes' => (int)$locatedAvailableStmt->fetchColumn() > 0
        ]);
    }

    // Public-to-authenticated-students directory of messes with available capacity.
    if ($method === 'GET' && $path === '/messes') {
        auth_user(['student']);
        ensure_mess_coordinates_schema();
        $stmt = db()->query(
            'SELECT m.id, m.name, m.mess_code, m.address, m.latitude, m.longitude, m.capacity,
                    (SELECT COUNT(*) FROM memberships mm
                     WHERE mm.mess_id = m.id AND mm.status = "active") AS active_members
             FROM messes m
             WHERE m.capacity > (
                 SELECT COUNT(*) FROM memberships mm
                 WHERE mm.mess_id = m.id AND mm.status = "active"
             )
             ORDER BY m.name ASC'
        );
        json_response(['messes' => $stmt->fetchAll()]);
    }

    if ($method === 'GET' && preg_match('#^/messes/([A-Za-z0-9-]+)$#',$path,$m)) {
        $stmt=db()->prepare('SELECT id,name,mess_code,address,capacity,(SELECT COUNT(*) FROM memberships mm WHERE mm.mess_id=messes.id AND mm.status="active") AS active_members FROM messes WHERE mess_code=? LIMIT 1');$stmt->execute([$m[1]]);$mess=$stmt->fetch();
        if(!$mess)json_response(['error'=>'Mess ID not found'],404);json_response(['mess'=>$mess]);
    }
    if ($method === 'POST' && $path === '/messes/join') {
        $u = auth_user(['student']);
        require_fields($data, ['mess_code']);

        $pdo = db();
        try {
            $pdo->beginTransaction();

            // Serialize join submissions with manager approvals for this student.
            $studentLock = $pdo->prepare(
                'SELECT id FROM users WHERE id = ? AND role = "student" FOR UPDATE'
            );
            $studentLock->execute([(int)$u['id']]);
            if (!$studentLock->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'Student account not found'], 404);
            }

            if (active_membership((int)$u['id'])) {
                $pdo->rollBack();
                json_response(['error' => 'Leave your current mess before joining another'], 409);
            }

            $messStmt = $pdo->prepare('SELECT * FROM messes WHERE mess_code = ? LIMIT 1');
            $messStmt->execute([$data['mess_code']]);
            $mess = $messStmt->fetch();
            if (!$mess) {
                $pdo->rollBack();
                json_response(['error' => 'Mess not found'], 404);
            }

            // Lock the mess row so join requests and manager approvals serialize
            // capacity checks against the same configured capacity.
            $capacityMessStmt = $pdo->prepare(
                'SELECT id, capacity FROM messes WHERE id = ? FOR UPDATE'
            );
            $capacityMessStmt->execute([(int)$mess['id']]);
            $capacityMess = $capacityMessStmt->fetch();
            if (!$capacityMess) {
                $pdo->rollBack();
                json_response(['error' => 'Mess not found'], 404);
            }
            $activeCountStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM memberships WHERE mess_id = ? AND status = "active"'
            );
            $activeCountStmt->execute([(int)$mess['id']]);
            $activeCount = (int)$activeCountStmt->fetchColumn();
            if ($activeCount >= (int)$capacityMess['capacity']) {
                $pdo->rollBack();
                json_response(['error' => 'This mess is full and cannot accept new join requests.'], 409);
            }

            $membershipStmt = $pdo->prepare(
                'INSERT INTO memberships (mess_id, user_id, status)
                 VALUES (?, ?, "pending")
                 ON DUPLICATE KEY UPDATE status = "pending"'
            );
            $membershipStmt->execute([(int)$mess['id'], (int)$u['id']]);

            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        try {
            notify_user(
                (int)$mess['manager_id'],
                'New join request',
                $u['full_name'] . ' requested to join ' . $mess['name'],
                (int)$mess['id']
            );
        } catch (Throwable $notificationError) {
            error_log('Failed to create join-request notification: ' . $notificationError->getMessage());
        }

        json_response(['ok' => true, 'status' => 'pending'], 201);
    }
    if ($method === 'POST' && $path === '/messes/leave') {
        $u = auth_user(['student']);
        $pdo = db();

        try {
            $pdo->beginTransaction();

            // Lock the student row so an approval cannot run concurrently with leaving.
            $studentLock = $pdo->prepare(
                'SELECT id FROM users WHERE id = ? AND role = "student" FOR UPDATE'
            );
            $studentLock->execute([(int)$u['id']]);
            if (!$studentLock->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'Student account not found'], 404);
            }

            // Also clears duplicate active rows created by the previous approval bug.
            $leaveStmt = $pdo->prepare(
                'UPDATE memberships
                 SET status = "left", left_at = NOW()
                 WHERE user_id = ? AND status = "active"'
            );
            $leaveStmt->execute([(int)$u['id']]);
            $leftCount = $leaveStmt->rowCount();

            if ($leftCount === 0) {
                $pdo->rollBack();
                json_response(['error' => 'No active mess'], 404);
            }

            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        json_response([
            'ok' => true,
            'history_preserved' => true,
            'left_count' => $leftCount
        ]);
    }
    if ($method === 'GET' && preg_match('#^/messes/(\\d+)/join-requests$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id'], (int)$m[1]);
        $stmt = db()->prepare(
            'SELECT mm.id AS membership_id, u.full_name, u.login_id, mm.created_at
             FROM memberships mm
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ? AND mm.status = "pending"
             ORDER BY mm.created_at'
        );
        $stmt->execute([(int)$mess['id']]);
        json_response(['requests' => $stmt->fetchAll()]);
    }
    if ($method === 'POST' && preg_match('#^/join-requests/(\\d+)/review$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['decision']);

        if (!in_array($data['decision'], ['approve', 'reject'], true)) {
            json_response(['error' => 'Decision must be approve or reject'], 422);
        }

        $pdo = db();
        // Read the student ID first; every operation that can change a student's
        // active membership then locks this same users row before touching memberships.
        $candidateStmt = $pdo->prepare(
            'SELECT mm.user_id
             FROM memberships mm
             JOIN messes me ON me.id = mm.mess_id
             WHERE mm.id = ? AND me.manager_id = ? AND mm.mess_id = ?
             LIMIT 1'
        );
        $candidateStmt->execute([(int)$m[1], (int)$u['id'], (int)$mess['id']]);
        $candidate = $candidateStmt->fetch();
        if (!$candidate) {
            json_response(['error' => 'Join request not found in the selected mess'], 404);
        }

        $cancelledRequests = [];
        try {
            $pdo->beginTransaction();

            // This parent-row lock serializes approvals from different mess managers.
            $studentLock = $pdo->prepare(
                'SELECT id FROM users WHERE id = ? AND role = "student" FOR UPDATE'
            );
            $studentLock->execute([(int)$candidate['user_id']]);
            if (!$studentLock->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'Student account not found'], 404);
            }

            // Serialize all approvals for this mess, including approvals by
            // different students, before counting active memberships.
            $capacityMessStmt = $pdo->prepare(
                'SELECT id, capacity FROM messes WHERE id = ? AND manager_id = ? FOR UPDATE'
            );
            $capacityMessStmt->execute([(int)$mess['id'], (int)$u['id']]);
            $capacityMess = $capacityMessStmt->fetch();
            if (!$capacityMess) {
                $pdo->rollBack();
                json_response(['error' => 'Mess not found in the selected account.'], 404);
            }

            // Re-check the request after acquiring the student lock. Another
            // manager may have approved a different request while we were waiting.
            $requestStmt = $pdo->prepare(
                'SELECT mm.id, mm.user_id, mm.mess_id, me.name, u.full_name
                 FROM memberships mm
                 JOIN messes me ON me.id = mm.mess_id
                 JOIN users u ON u.id = mm.user_id
                 WHERE mm.id = ? AND me.manager_id = ? AND mm.mess_id = ? AND mm.status = "pending"
                 FOR UPDATE'
            );
            $requestStmt->execute([(int)$m[1], (int)$u['id'], (int)$mess['id']]);
            $request = $requestStmt->fetch();
            if (!$request) {
                $pdo->rollBack();
                json_response([
                    'error' => 'This join request is no longer pending. The student may have joined another mess.'
                ], 409);
            }

            $status = $data['decision'] === 'approve' ? 'active' : 'rejected';
            if ($status === 'active') {
                $capacityCountStmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM memberships WHERE mess_id = ? AND status = "active"'
                );
                $capacityCountStmt->execute([(int)$mess['id']]);
                $activeCount = (int)$capacityCountStmt->fetchColumn();
                if ($activeCount >= (int)$capacityMess['capacity']) {
                    $pdo->rollBack();
                    json_response([
                        'error' => 'This mess is full. The join request remains pending and can be approved when a place becomes available.'
                    ], 409);
                }
                $activeStmt = $pdo->prepare(
                    'SELECT me.id, me.name
                     FROM memberships mm
                     JOIN messes me ON me.id = mm.mess_id
                     WHERE mm.user_id = ? AND mm.status = "active"
                     ORDER BY mm.id DESC
                     LIMIT 1'
                );
                $activeStmt->execute([(int)$request['user_id']]);
                $existingActiveMess = $activeStmt->fetch();

                if ($existingActiveMess) {
                    $pdo->rollBack();
                    json_response([
                        'error' => 'This student already belongs to ' . $existingActiveMess['name'] .
                            '. Ask the student to leave their current mess before approving another request.'
                    ], 409);
                }

                // Closing other pending requests prevents other managers from
                // approving this student into a second mess later.
                $otherRequestsStmt = $pdo->prepare(
                    'SELECT mm.id, mm.mess_id, me.manager_id, me.name
                     FROM memberships mm
                     JOIN messes me ON me.id = mm.mess_id
                     WHERE mm.user_id = ? AND mm.status = "pending" AND mm.id <> ?
                     ORDER BY mm.id'
                );
                $otherRequestsStmt->execute([(int)$request['user_id'], (int)$request['id']]);
                $cancelledRequests = $otherRequestsStmt->fetchAll();
            }

            $updateRequestStmt = $pdo->prepare(
                'UPDATE memberships
                 SET status = ?, joined_at = IF(? = "active", NOW(), joined_at)
                 WHERE id = ? AND status = "pending"'
            );
            $updateRequestStmt->execute([$status, $status, (int)$request['id']]);

            if ($status === 'active' && $cancelledRequests) {
                $cancelOtherRequestsStmt = $pdo->prepare(
                    'UPDATE memberships
                     SET status = "rejected"
                     WHERE user_id = ? AND status = "pending" AND id <> ?'
                );
                $cancelOtherRequestsStmt->execute([(int)$request['user_id'], (int)$request['id']]);
            }

            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        // Notification failures must not undo or misreport a committed approval.
        try {
            if ($status === 'active') {
                $studentMessage = 'You joined ' . $request['name'] . '.';
                if ($cancelledRequests) {
                    $studentMessage .= ' Your other pending join requests were automatically closed.';
                }
                notify_user(
                    (int)$request['user_id'],
                    'Mess join request approved',
                    $studentMessage,
                    (int)$request['mess_id']
                );

                foreach ($cancelledRequests as $otherRequest) {
                    notify_user(
                        (int)$otherRequest['manager_id'],
                        'Join request closed',
                        $request['full_name'] . ' joined ' . $request['name'] .
                            ', so this request was automatically closed.',
                        (int)$otherRequest['mess_id']
                    );
                }
            } else {
                notify_user(
                    (int)$request['user_id'],
                    'Mess join request rejected',
                    'Your request to join ' . $request['name'] . ' was rejected.',
                    (int)$request['mess_id']
                );
            }
        } catch (Throwable $notificationError) {
            error_log('Failed to create join-review notification: ' . $notificationError->getMessage());
        }

        json_response([
            'ok' => true,
            'status' => $status,
            'cancelled_requests' => count($cancelledRequests)
        ]);
    }
    if ($method === 'POST' && preg_match('#^/members/(\d+)/remove$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        $stmt = db()->prepare(
            'SELECT mm.id FROM memberships mm
             JOIN messes me ON me.id = mm.mess_id
             WHERE mm.id = ? AND me.manager_id = ? AND mm.mess_id = ? AND mm.status = "active"'
        );
        $stmt->execute([(int)$m[1], (int)$u['id'], (int)$mess['id']]);
        if (!$stmt->fetch()) json_response(['error' => 'Active member not found in the selected mess'], 404);
        db()->prepare('UPDATE memberships SET status = "removed", left_at = NOW() WHERE id = ?')
            ->execute([(int)$m[1]]);
        json_response(['ok' => true, 'history_preserved' => true]);
    }
    if ($method === 'GET' && preg_match('#^/messes/(\d+)/members$#', $path, $m)) {
        $u = auth_user(['manager']);
        ensure_mess_location_schema();

        $mess = manager_mess(
            (int)$u['id'],
            (int)$m[1]
        );

        $stmt = db()->prepare(
            'SELECT
                mm.id,
                mm.user_id,
                mm.room_label,
                mm.monthly_rent,
                mm.status,
                mm.created_at,
                mm.joined_at,
                mm.left_at,
                mm.block_id,
                mm.floor_id,
                b.name AS block_name,
                f.name AS floor_name,
                u.full_name,
                u.login_id,
                u.email,
                u.phone
            FROM memberships mm
            JOIN users u ON u.id = mm.user_id
            LEFT JOIN mess_blocks b ON b.id = mm.block_id
            LEFT JOIN mess_floors f ON f.id = mm.floor_id
            WHERE mm.mess_id = ?
            ORDER BY mm.created_at DESC'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'members' => $stmt->fetchAll()
        ]);
    }
    if ($method === 'POST' && preg_match('#^/members/(\d+)/rent$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['monthly_rent']);
        if (!is_numeric($data['monthly_rent']) || (float)$data['monthly_rent'] < 0) {
            json_response(['error' => 'Monthly rent must be a valid non-negative amount.'], 422);
        }
        $stmt = db()->prepare(
            'SELECT mm.id FROM memberships mm
             JOIN messes me ON me.id = mm.mess_id
             WHERE mm.id = ? AND me.manager_id = ? AND mm.mess_id = ?'
        );
        $stmt->execute([(int)$m[1], (int)$u['id'], (int)$mess['id']]);
        if (!$stmt->fetch()) json_response(['error' => 'Member not found in the selected mess'], 404);
        db()->prepare('UPDATE memberships SET monthly_rent = ? WHERE id = ?')
            ->execute([(float)$data['monthly_rent'], (int)$m[1]]);
        json_response(['ok' => true]);
    }
    // Manager assigns or updates a student's room number.
    if ($method === 'POST' && preg_match('#^/members/(\d+)/room$#', $path, $m)) {
        $u = auth_user(['manager']);

        $membershipId = (int)$m[1];

        $roomLabel = trim(
            (string)($data['room_label'] ?? '')
        );

        if (strlen($roomLabel) > 30) {
            json_response([
                'error' => 'Room number must be 30 characters or fewer.'
            ], 422);
        }

        // Verify that this active student belongs to the selected mess.
        $mess = manager_mess((int)$u['id']);
        $stmt = db()->prepare(
            'SELECT mm.id FROM memberships mm
             WHERE mm.id = ? AND mm.mess_id = ? AND mm.status = "active"
             LIMIT 1'
        );
        $stmt->execute([$membershipId, (int)$mess['id']]);

        if (!$stmt->fetch()) {
            json_response([
                'error' => 'Active student not found in your mess.'
            ], 404);
        }

        db()->prepare(
            'UPDATE memberships
            SET room_label = ?
            WHERE id = ?'
        )->execute([
            $roomLabel,
            $membershipId
        ]);

        json_response([
            'ok' => true,
            'room_label' => $roomLabel
        ]);
    }
    if ($method === 'POST' && preg_match('#^/members/(\d+)/location$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_mess_location_schema();

        $membershipId = (int)$m[1];
        $blockId = isset($data['block_id']) && $data['block_id'] !== ''
            ? filter_var($data['block_id'], FILTER_VALIDATE_INT) : null;
        $floorId = isset($data['floor_id']) && $data['floor_id'] !== ''
            ? filter_var($data['floor_id'], FILTER_VALIDATE_INT) : null;

        if ($blockId === false || $floorId === false) {
            json_response(['error' => 'Invalid block or floor selection.'], 422);
        }
        if ($floorId !== null && $floorId < 1) {
            json_response(['error' => 'Select a valid floor.'], 422);
        }
        if ($blockId !== null && ($blockId < 1 || $floorId === null)) {
            json_response(['error' => 'Select a floor before selecting a block.'], 422);
        }

        $memberStmt = db()->prepare(
            'SELECT id FROM memberships
             WHERE id = ? AND mess_id = ? AND status = "active" LIMIT 1'
        );
        $memberStmt->execute([$membershipId, $mess['id']]);
        if (!$memberStmt->fetch()) json_response(['error' => 'Active student not found in your mess.'], 404);

        if ($blockId !== null) {
            $blockStmt = db()->prepare('SELECT id FROM mess_blocks WHERE id = ? AND mess_id = ? AND floor_id = ? LIMIT 1');
            $blockStmt->execute([$blockId, $mess['id'], $floorId]);
            if (!$blockStmt->fetch()) json_response(['error' => 'Selected block does not belong to the selected floor.'], 422);
        }

        if ($floorId !== null) {
            $floorStmt = db()->prepare(
                'SELECT id FROM mess_floors WHERE id = ? AND mess_id = ? LIMIT 1'
            );
            $floorStmt->execute([$floorId, $mess['id']]);
            if (!$floorStmt->fetch()) json_response(['error' => 'Selected floor was not found in your mess.'], 422);
        }

        db()->prepare('UPDATE memberships SET block_id = ?, floor_id = ? WHERE id = ?')
            ->execute([$blockId, $floorId, $membershipId]);

        json_response(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/rent-payments') {
        $u = auth_user(['manager', 'student']);

        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $scopeSql = 'mm.mess_id = ?';
            $scopeValue = (int)$mess['id'];
        } else {
            $membership = active_membership((int)$u['id']);
            if (!$membership) {
                json_response(['payments' => []]);
            }
            $scopeSql = 'rp.membership_id = ?';
            $scopeValue = (int)$membership['id'];
        }

        $stmt = db()->prepare(
            'SELECT
                rp.id,
                rp.membership_id,
                rp.bill_month,
                rp.amount,
                rp.method,
                rp.transaction_id,
                rp.status,
                rp.created_at,
                rp.reviewed_at,
                student.full_name,
                student.login_id
             FROM rent_payments rp
             JOIN memberships mm ON mm.id = rp.membership_id
             JOIN users student ON student.id = mm.user_id
             WHERE ' . $scopeSql . '
             ORDER BY rp.created_at DESC, rp.id DESC'
        );
        $stmt->execute([$scopeValue]);

        json_response(['payments' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/rent-payments') {

        $u = auth_user(['student']);

        $mm = active_membership((int)$u['id']);

        if (!$mm) {
            json_response([
                'error' => 'Join a mess first'
            ], 409);
        }

        require_fields($data, [
            'bill_month',
            'method',
            'transaction_id'
        ]);

        // Always use the rent assigned by the manager.
        // Never trust the amount supplied by the student.
        $amount = (float)$mm['monthly_rent'];

        if ($amount <= 0) {
            json_response([
                'error' => 'Your manager has not assigned your rent yet.'
            ], 409);
        }

        $billMonth = (string)$data['bill_month'];

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billMonth)) {
            json_response([
                'error' => 'Invalid payment month. Use YYYY-MM.'
            ], 422);
        }

        $methodName = trim((string)$data['method']);
        $transactionId = trim((string)$data['transaction_id']);

        $stmt = db()->prepare(
            'INSERT INTO rent_payments
            (membership_id, bill_month, amount, method, transaction_id)
            VALUES (?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $mm['id'],
            $billMonth,
            $amount,
            $methodName,
            $transactionId
        ]);

        json_response([
            'id' => (int)db()->lastInsertId(),
            'amount' => $amount,
            'status' => 'submitted'
        ], 201);
    }

    if ($method === 'POST' && preg_match('#^/rent-payments/(\d+)/review$#',$path,$m)) {
        $u=auth_user(['manager']);require_fields($data,['decision']);if(!in_array($data['decision'],['approved','rejected'],true))json_response(['error'=>'Decision must be approved or rejected'],422);
        $mess = manager_mess((int)$u['id']);
        $stmt = db()->prepare(
            'UPDATE rent_payments rp
             JOIN memberships mm ON mm.id = rp.membership_id
             JOIN messes me ON me.id = mm.mess_id
             SET rp.status = ?, rp.reviewed_by = ?, rp.reviewed_at = NOW()
             WHERE rp.id = ? AND me.manager_id = ? AND mm.mess_id = ?'
        );
        $stmt->execute([$data['decision'], $u['id'], (int)$m[1], $u['id'], (int)$mess['id']]);
        if (!$stmt->rowCount()) json_response(['error' => 'Payment not found in the selected mess'], 404);
        json_response(['ok' => true, 'status' => $data['decision']]);
    }
    

    // Manager-only private personal finance. These records are not shared mess bills.
    if ($method === 'GET' && $path === '/manager-personal-finance') {
        $u = auth_user(['manager']);
        ensure_manager_personal_finance_schema();

        $month = trim((string)($_GET['month'] ?? date('Y-m')));
        if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            json_response(['error' => 'Invalid month. Use YYYY-MM.'], 422);
        }

        $monthStart = new DateTimeImmutable($month . '-01');
        $nextMonthStart = $monthStart->modify('+1 month');
        $previousMonthStart = $monthStart->modify('-1 month');
        $startDate = $monthStart->format('Y-m-d');
        $endDate = $nextMonthStart->format('Y-m-d');
        $previousStart = $previousMonthStart->format('Y-m-d');

        $pdo = db();
        $budgetStmt = $pdo->prepare(
            'SELECT budget_limit FROM manager_personal_budgets
             WHERE manager_id = ? AND budget_month = ? LIMIT 1'
        );
        $budgetStmt->execute([(int)$u['id'], $month]);
        $budgetLimit = (float)($budgetStmt->fetchColumn() ?: 0);

        $expenseStmt = $pdo->prepare(
            'SELECT id, spent_on, category, amount, description, created_at
             FROM manager_personal_expenses
             WHERE manager_id = ? AND spent_on >= ? AND spent_on < ?
             ORDER BY spent_on DESC, id DESC'
        );
        $expenseStmt->execute([(int)$u['id'], $startDate, $endDate]);
        $expenses = $expenseStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($expenses as &$expense) {
            $expense['id'] = (int)$expense['id'];
            $expense['amount'] = (float)$expense['amount'];
        }
        unset($expense);

        $totalStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
             FROM manager_personal_expenses
             WHERE manager_id = ? AND spent_on >= ? AND spent_on < ?'
        );
        $totalStmt->execute([(int)$u['id'], $startDate, $endDate]);
        $totalSpent = (float)$totalStmt->fetchColumn();

        $previousStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
             FROM manager_personal_expenses
             WHERE manager_id = ? AND spent_on >= ? AND spent_on < ?'
        );
        $previousStmt->execute([
            (int)$u['id'],
            $previousStart,
            $startDate
        ]);
        $previousTotal = (float)$previousStmt->fetchColumn();

        $categoryStmt = $pdo->prepare(
            'SELECT category, COALESCE(SUM(amount), 0) AS total
             FROM manager_personal_expenses
             WHERE manager_id = ? AND spent_on >= ? AND spent_on < ?
             GROUP BY category
             ORDER BY total DESC, category ASC'
        );
        $categoryStmt->execute([(int)$u['id'], $startDate, $endDate]);
        $categoryTotals = array_map(static function (array $row): array {
            return [
                'category' => (string)$row['category'],
                'total' => (float)$row['total']
            ];
        }, $categoryStmt->fetchAll(PDO::FETCH_ASSOC));

        json_response([
            'month' => $month,
            'previous_month' => $previousMonthStart->format('Y-m'),
            'budget_limit' => $budgetLimit,
            'total_spent' => $totalSpent,
            'remaining' => $budgetLimit > 0 ? round($budgetLimit - $totalSpent, 2) : null,
            'previous_month_total' => $previousTotal,
            'expenses' => $expenses,
            'category_totals' => $categoryTotals
        ]);
    }

    if ($method === 'PUT' && $path === '/manager-personal-budget') {
        $u = auth_user(['manager']);
        ensure_manager_personal_finance_schema();
        require_fields($data, ['budget_month', 'budget_limit']);

        $month = trim((string)$data['budget_month']);
        $amountInput = $data['budget_limit'];
        if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            json_response(['error' => 'Invalid budget month. Use YYYY-MM.'], 422);
        }
        if (!is_numeric($amountInput) || (float)$amountInput < 0 || (float)$amountInput > 9999999999.99) {
            json_response(['error' => 'Budget limit must be zero or a valid positive amount.'], 422);
        }
        $amount = round((float)$amountInput, 2);
        db()->prepare(
            'INSERT INTO manager_personal_budgets (manager_id, budget_month, budget_limit)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE budget_limit = VALUES(budget_limit), updated_at = CURRENT_TIMESTAMP'
        )->execute([(int)$u['id'], $month, $amount]);

        json_response([
            'ok' => true,
            'budget_month' => $month,
            'budget_limit' => $amount
        ]);
    }

    if ($method === 'POST' && $path === '/manager-personal-expenses') {
        $u = auth_user(['manager']);
        ensure_manager_personal_finance_schema();
        require_fields($data, ['spent_on', 'category', 'amount']);

        $spentOn = trim((string)$data['spent_on']);
        $category = trim((string)$data['category']);
        $amountInput = $data['amount'];
        $description = trim((string)($data['description'] ?? ''));

        $date = preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $spentOn)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $spentOn)
            : false;
        if (!$date || $date->format('Y-m-d') !== $spentOn) {
            json_response(['error' => 'Please enter a valid expense date.'], 422);
        }
        if ($category === '' || mb_strlen($category, 'UTF-8') > 60) {
            json_response(['error' => 'Category must contain 1 to 60 characters.'], 422);
        }
        if (!is_numeric($amountInput) || (float)$amountInput <= 0 || (float)$amountInput > 9999999999.99) {
            json_response(['error' => 'Amount must be greater than zero and within the supported limit.'], 422);
        }
        if (mb_strlen($description, 'UTF-8') > 255) {
            json_response(['error' => 'Description cannot exceed 255 characters.'], 422);
        }

        $amount = round((float)$amountInput, 2);
        $pdo = db();
        $pdo->prepare(
            'INSERT INTO manager_personal_expenses (manager_id, spent_on, category, amount, description)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            (int)$u['id'],
            $spentOn,
            $category,
            $amount,
            $description !== '' ? $description : null
        ]);

        json_response([
            'id' => (int)$pdo->lastInsertId(),
            'spent_on' => $spentOn,
            'category' => $category,
            'amount' => $amount
        ], 201);
    }

    if ($method === 'PUT' && preg_match('#^/manager-personal-expenses/(\\d+)$#', $path, $m)) {
        $u = auth_user(['manager']);
        ensure_manager_personal_finance_schema();
        require_fields($data, ['spent_on', 'category', 'amount']);

        $expenseId = (int)$m[1];
        $spentOn = trim((string)$data['spent_on']);
        $category = trim((string)$data['category']);
        $amountInput = $data['amount'];
        $description = trim((string)($data['description'] ?? ''));

        $date = preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $spentOn)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $spentOn)
            : false;
        if (!$date || $date->format('Y-m-d') !== $spentOn) {
            json_response(['error' => 'Please enter a valid expense date.'], 422);
        }
        if ($category === '' || mb_strlen($category, 'UTF-8') > 60) {
            json_response(['error' => 'Category must contain 1 to 60 characters.'], 422);
        }
        if (!is_numeric($amountInput) || (float)$amountInput <= 0 || (float)$amountInput > 9999999999.99) {
            json_response(['error' => 'Amount must be greater than zero and within the supported limit.'], 422);
        }
        if (mb_strlen($description, 'UTF-8') > 255) {
            json_response(['error' => 'Description cannot exceed 255 characters.'], 422);
        }

        $existing = db()->prepare(
            'SELECT id FROM manager_personal_expenses WHERE id = ? AND manager_id = ? LIMIT 1'
        );
        $existing->execute([$expenseId, (int)$u['id']]);
        if (!$existing->fetchColumn()) {
            json_response(['error' => 'Personal expense not found.'], 404);
        }

        $amount = round((float)$amountInput, 2);
        db()->prepare(
            'UPDATE manager_personal_expenses
             SET spent_on = ?, category = ?, amount = ?, description = ?
             WHERE id = ? AND manager_id = ?'
        )->execute([
            $spentOn,
            $category,
            $amount,
            $description !== '' ? $description : null,
            $expenseId,
            (int)$u['id']
        ]);

        json_response(['ok' => true, 'id' => $expenseId]);
    }

    if ($method === 'DELETE' && preg_match('#^/manager-personal-expenses/(\\d+)$#', $path, $m)) {
        $u = auth_user(['manager']);
        ensure_manager_personal_finance_schema();
        $stmt = db()->prepare(
            'DELETE FROM manager_personal_expenses WHERE id = ? AND manager_id = ?'
        );
        $stmt->execute([(int)$m[1], (int)$u['id']]);
        if (!$stmt->rowCount()) {
            json_response(['error' => 'Personal expense not found.'], 404);
        }
        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/expenses') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_mess_location_schema();
        require_fields($data, ['expense_type', 'amount', 'bill_month']);

        $expenseType = trim((string)$data['expense_type']);
        $amountInput = $data['amount'];
        $billMonth = (string)$data['bill_month'];
        $scopeType = (string)($data['scope_type'] ?? 'mess');
        $blockId = isset($data['block_id']) && $data['block_id'] !== ''
            ? filter_var($data['block_id'], FILTER_VALIDATE_INT) : null;
        $floorId = isset($data['floor_id']) && $data['floor_id'] !== ''
            ? filter_var($data['floor_id'], FILTER_VALIDATE_INT) : null;

        if ($expenseType === '' || mb_strlen($expenseType) > 60) {
            json_response(['error' => 'Expense type must contain 1 to 60 characters.'], 422);
        }
        if (!is_numeric($amountInput) || (float)$amountInput <= 0) {
            json_response(['error' => 'Amount must be greater than zero.'], 422);
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billMonth)) {
            json_response(['error' => 'Invalid bill month. Use YYYY-MM.'], 422);
        }
        if (!in_array($scopeType, ['mess', 'block', 'floor'], true)) {
            json_response(['error' => 'Invalid bill sharing scope.'], 422);
        }
        if ($blockId === false || $floorId === false) {
            json_response(['error' => 'Invalid block or floor selection.'], 422);
        }

        $amount = round((float)$amountInput, 2);
        if ($scopeType === 'mess') {
            $blockId = null;
            $floorId = null;
        } else {
            if ($floorId === null || $floorId < 1) {
                json_response(['error' => 'Select a floor for this bill.'], 422);
            }
            $floorStmt = db()->prepare('SELECT id FROM mess_floors WHERE id = ? AND mess_id = ? LIMIT 1');
            $floorStmt->execute([$floorId, $mess['id']]);
            if (!$floorStmt->fetch()) json_response(['error' => 'Selected floor was not found in your mess.'], 404);

            if ($scopeType === 'floor') {
                $blockId = null;
            } else {
                if ($blockId === null || $blockId < 1) {
                    json_response(['error' => 'Select a block for this bill.'], 422);
                }
                $blockStmt = db()->prepare(
                    'SELECT id FROM mess_blocks WHERE id = ? AND mess_id = ? AND floor_id = ? LIMIT 1'
                );
                $blockStmt->execute([$blockId, $mess['id'], $floorId]);
                if (!$blockStmt->fetch()) json_response(['error' => 'Selected block does not belong to the selected floor.'], 422);
            }
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $memberSql = 'SELECT id FROM memberships WHERE mess_id = ? AND status = "active"';
            $memberParams = [$mess['id']];
            if ($scopeType === 'block') {
                $memberSql .= ' AND block_id = ? AND floor_id = ?';
                $memberParams[] = $blockId;
                $memberParams[] = $floorId;
            } elseif ($scopeType === 'floor') {
                $memberSql .= ' AND floor_id = ?';
                $memberParams[] = $floorId;
            }
            $memberSql .= ' ORDER BY id';

            $stmt = $pdo->prepare($memberSql);
            $stmt->execute($memberParams);
            $members = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $count = count($members);

            if ($count === 0) {
                $pdo->rollBack();
                json_response([
                    'error' => 'No active students are assigned to the selected area. Assign students to that block or floor first.'
                ], 409);
            }

            $pdo->prepare(
                'INSERT INTO expenses
                    (mess_id, expense_type, amount, bill_month, created_by, scope_type, block_id, floor_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$mess['id'], $expenseType, $amount, $billMonth, $u['id'], $scopeType, $blockId, $floorId]);

            $expenseId = (int)$pdo->lastInsertId();
            $totalCents = (int)round($amount * 100);
            $baseShare = intdiv($totalCents, $count);
            $remainder = $totalCents % $count;
            $insertShare = $pdo->prepare(
                'INSERT INTO expense_shares (expense_id, membership_id, share_amount) VALUES (?, ?, ?)'
            );

            foreach ($members as $index => $membershipId) {
                $shareCents = $baseShare + ($index < $remainder ? 1 : 0);
                $insertShare->execute([
                    $expenseId, $membershipId, number_format($shareCents / 100, 2, '.', '')
                ]);
            }

            $pdo->commit();

            $scopeLabel = 'Whole mess';
            if ($scopeType === 'floor') {
                $scopeStmt = $pdo->prepare('SELECT name FROM mess_floors WHERE id = ?');
                $scopeStmt->execute([$floorId]);
                $scopeLabel = 'Floor ' . (string)$scopeStmt->fetchColumn();
            } elseif ($scopeType === 'block') {
                $scopeStmt = $pdo->prepare(
                    'SELECT b.name AS block_name, f.name AS floor_name
                     FROM mess_blocks b JOIN mess_floors f ON f.id = b.floor_id
                     WHERE b.id = ?'
                );
                $scopeStmt->execute([$blockId]);
                $area = $scopeStmt->fetch() ?: [];
                $scopeLabel = 'Floor ' . ($area['floor_name'] ?? '') . ' · Block ' . ($area['block_name'] ?? '');
            }

            json_response([
                'id' => $expenseId,
                'member_count' => $count,
                'allocated_total' => $amount,
                'average_share' => round($amount / $count, 2),
                'scope_label' => $scopeLabel,
                'message' => 'Expense distributed successfully'
            ], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    if ($method === 'GET' && $path === '/expenses') {
        $u = auth_user(['manager', 'student']);
        ensure_mess_location_schema();

        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $stmt = db()->prepare(
                'SELECT e.id, e.expense_type, e.amount, e.bill_month, e.created_at,
                        e.scope_type, e.block_id, e.floor_id,
                        COALESCE(e.scope_label_snapshot, CASE
                            WHEN e.scope_type = "mess" THEN "Whole mess"
                            WHEN e.scope_type = "floor" THEN CONCAT("Floor ", COALESCE(f.name, ""))
                            WHEN f.id IS NULL THEN CONCAT("Block ", COALESCE(b.name, ""))
                            ELSE CONCAT("Floor ", COALESCE(f.name, ""), " · Block ", COALESCE(b.name, ""))
                        END) AS scope_label,
                        COUNT(es.id) AS member_count,
                        COALESCE(SUM(es.share_amount), 0) AS allocated_total
                 FROM expenses e
                 LEFT JOIN mess_blocks b ON b.id = e.block_id
                 LEFT JOIN mess_floors f ON f.id = e.floor_id
                 LEFT JOIN expense_shares es ON es.expense_id = e.id
                 WHERE e.mess_id = ?
                 GROUP BY e.id, e.expense_type, e.amount, e.bill_month, e.created_at,
                          e.scope_type, e.block_id, e.floor_id, b.name, f.name
                 ORDER BY e.bill_month DESC, e.id DESC'
            );
            $stmt->execute([$mess['id']]);

            $shareStmt = db()->prepare(
                'SELECT es.id, es.expense_id, es.membership_id, es.share_amount,
                        e.expense_type, e.bill_month, e.scope_type,
                        COALESCE(e.scope_label_snapshot, CASE
                            WHEN e.scope_type = "mess" THEN "Whole mess"
                            WHEN e.scope_type = "floor" THEN CONCAT("Floor ", COALESCE(f.name, ""))
                            WHEN f.id IS NULL THEN CONCAT("Block ", COALESCE(b.name, ""))
                            ELSE CONCAT("Floor ", COALESCE(f.name, ""), " · Block ", COALESCE(b.name, ""))
                        END) AS scope_label,
                        u.full_name, u.login_id, mm.status AS membership_status
                 FROM expense_shares es
                 JOIN expenses e ON e.id = es.expense_id
                 JOIN memberships mm ON mm.id = es.membership_id
                 JOIN users u ON u.id = mm.user_id
                 LEFT JOIN mess_blocks b ON b.id = e.block_id
                 LEFT JOIN mess_floors f ON f.id = e.floor_id
                 WHERE e.mess_id = ?
                 ORDER BY e.bill_month DESC, e.id DESC, u.full_name'
            );
            $shareStmt->execute([$mess['id']]);
            json_response(['expenses' => $stmt->fetchAll(), 'shares' => $shareStmt->fetchAll()]);
        }

        $mm = active_membership((int)$u['id']);
        if (!$mm) json_response(['expenses' => []]);

        $stmt = db()->prepare(
            'SELECT e.id, e.expense_type, e.amount, e.bill_month, e.created_at,
                    es.share_amount AS my_share, e.scope_type,
                    COALESCE(e.scope_label_snapshot, CASE
                        WHEN e.scope_type = "mess" THEN "Whole mess"
                        WHEN e.scope_type = "block" THEN CONCAT("Block ", COALESCE(b.name, ""))
                        ELSE CONCAT("Block ", COALESCE(b.name, ""), " · Floor ", COALESCE(f.name, ""))
                    END) AS scope_label
             FROM expenses e
             JOIN expense_shares es ON es.expense_id = e.id
             LEFT JOIN mess_blocks b ON b.id = e.block_id
             LEFT JOIN mess_floors f ON f.id = e.floor_id
             WHERE e.mess_id = ? AND es.membership_id = ?
             ORDER BY e.bill_month DESC, e.id DESC'
        );
        $stmt->execute([$mm['mess_id'], $mm['id']]);
        json_response(['expenses' => $stmt->fetchAll()]);
    }

    // Submit the remaining shared-bill balance.
    if ($method === 'POST' && $path === '/expense-payments') {

        $u = auth_user(['student']);
        ensure_expense_payments_schema();

        $mm = active_membership((int)$u['id']);

        if (!$mm) {
            json_response(['error' => 'Join a mess first'], 409);
        }

        require_fields($data, [
            'bill_month',
            'method',
            'transaction_id'
        ]);

        $billMonth = (string)$data['bill_month'];
        $methodName = trim((string)$data['method']);
        $transactionId = trim((string)$data['transaction_id']);

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billMonth)) {
            json_response(['error' => 'Invalid bill month. Use YYYY-MM.'], 422);
        }

        if (!in_array($methodName, ['bKash', 'Nagad', 'Rocket', 'Cash'], true)) {
            json_response(['error' => 'Invalid payment method.'], 422);
        }

        if ($transactionId === '') {
            json_response(['error' => 'Payment reference is required.'], 422);
        }

        $pdo = db();

        // Calculate the total shared bills allocated to this student.
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(es.share_amount), 0)
            FROM expense_shares es
            JOIN expenses e ON e.id = es.expense_id
            WHERE es.membership_id = ?
            AND e.bill_month = ?'
        );

        $stmt->execute([$mm['id'], $billMonth]);

        $totalDue = round((float)$stmt->fetchColumn(), 2);

        if ($totalDue <= 0) {
            json_response([
                'error' => 'No shared bills found for this month.'
            ], 409);
        }

        // Calculate how much has already been approved.
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
            FROM expense_payments
            WHERE membership_id = ?
            AND bill_month = ?
            AND status = "approved"'
        );

        $stmt->execute([$mm['id'], $billMonth]);

        $alreadyPaid = round((float)$stmt->fetchColumn(), 2);

        // Calculate the outstanding balance.
        $remaining = round($totalDue - $alreadyPaid, 2);

        if ($remaining <= 0) {
            json_response([
                'error' => 'All shared bills for this month are already paid.'
            ], 409);
        }

        // Do not allow multiple unresolved submissions.
        $stmt = $pdo->prepare(
            'SELECT id
            FROM expense_payments
            WHERE membership_id = ?
            AND bill_month = ?
            AND status = "submitted"
            LIMIT 1'
        );

        $stmt->execute([$mm['id'], $billMonth]);

        if ($stmt->fetch()) {
            json_response([
                'error' => 'A shared-bill payment is already awaiting manager approval.'
            ], 409);
        }

        // Only charge the remaining balance.
        $stmt = $pdo->prepare(
            'INSERT INTO expense_payments
            (membership_id, bill_month, amount, method, transaction_id)
            VALUES (?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $mm['id'],
            $billMonth,
            $remaining,
            $methodName,
            $transactionId
        ]);

        json_response([
            'id' => (int)$pdo->lastInsertId(),
            'total_due' => $totalDue,
            'already_paid' => $alreadyPaid,
            'amount' => $remaining,
            'status' => 'submitted'
        ], 201);
    }

    // Get shared-bill payment history.
    if ($method === 'GET' && $path === '/expense-payments') {

        $u = auth_user(['manager', 'student']);
        ensure_expense_payments_schema();

        if ($u['role'] === 'manager') {

            $mess = manager_mess((int)$u['id']);

            $stmt = db()->prepare(
                'SELECT
                    ep.id,
                    ep.bill_month,
                    ep.amount,
                    ep.method,
                    ep.transaction_id,
                    ep.status,
                    ep.created_at,
                    ep.reviewed_at,
                    u.full_name,
                    u.login_id
                FROM expense_payments ep
                JOIN memberships mm ON mm.id = ep.membership_id
                JOIN users u ON u.id = mm.user_id
                WHERE mm.mess_id = ?
                ORDER BY ep.created_at DESC'
            );

            $stmt->execute([$mess['id']]);

        } else {

            $mm = active_membership((int)$u['id']);

            if (!$mm) {
                json_response(['payments' => []]);
            }

            $stmt = db()->prepare(
                'SELECT
                    id,
                    bill_month,
                    amount,
                    method,
                    transaction_id,
                    status,
                    created_at,
                    reviewed_at
                FROM expense_payments
                WHERE membership_id = ?
                ORDER BY created_at DESC'
            );

            $stmt->execute([$mm['id']]);
        }

        json_response([
            'payments' => $stmt->fetchAll()
        ]);
    }


    // Manager approves or rejects a shared-bill payment.
    if (
        $method === 'POST' && preg_match('#^/expense-payments/(\d+)/review$#', $path, $m)
    ) {

        $u = auth_user(['manager']);
        ensure_expense_payments_schema();

        require_fields($data, ['decision']);

        $decision = $data['decision'];

        if (!in_array($decision, ['approved', 'rejected'], true)) {
            json_response([
                'error' => 'Decision must be approved or rejected.'
            ], 422);
        }

        $pdo = db();
        $mess = manager_mess((int)$u['id']);

        // Confirm that this payment belongs to the manager's mess.
        $stmt = $pdo->prepare(
            'SELECT
                ep.id,
                ep.status,
                mm.user_id
            FROM expense_payments ep
            JOIN memberships mm ON mm.id = ep.membership_id
            WHERE ep.id = ?
            AND mm.mess_id = ?
            LIMIT 1'
        );

        $stmt->execute([
            (int)$m[1],
            $mess['id']
        ]);

        $payment = $stmt->fetch();

        if (!$payment) {
            json_response([
                'error' => 'Payment not found.'
            ], 404);
        }

        if ($payment['status'] !== 'submitted') {
            json_response([
                'error' => 'This payment has already been reviewed.'
            ], 409);
        }

        $stmt = $pdo->prepare(
            'UPDATE expense_payments
            SET status = ?, reviewed_by = ?, reviewed_at = NOW()
            WHERE id = ? AND status = "submitted"'
        );

        $stmt->execute([
            $decision,
            $u['id'],
            (int)$m[1]
        ]);

        if (!$stmt->rowCount()) {
            json_response([
                'error' => 'Payment could not be updated.'
            ], 409);
        }

        notify_user(
            (int)$payment['user_id'],
            'Shared bill payment ' . $decision,
            $decision === 'approved'
                ? 'Your shared bill payment has been approved.'
                : 'Your shared bill payment was rejected. Please contact your manager.',
            (int)$mess['id']
        );

        json_response([
            'ok' => true,
            'status' => $decision
        ]);
    }


    if ($method === 'GET' && $path === '/meal-prices') {
        $u = auth_user(['manager', 'student']);
        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $messId = (int)$mess['id'];
            $managerId = (int)$u['id'];
        } else {
            $membership = active_membership((int)$u['id']);
            if (!$membership) json_response(['error' => 'Join a mess first.'], 409);
            $messId = (int)$membership['mess_id'];
            $managerStmt = db()->prepare('SELECT manager_id FROM messes WHERE id = ? LIMIT 1');
            $managerStmt->execute([$messId]);
            $managerId = (int)$managerStmt->fetchColumn();
        }

        ensure_meal_finance_schema($messId, $managerId);
        $stmt = db()->prepare(
            'SELECT meal_type, price, updated_at
             FROM mess_meal_prices
             WHERE mess_id = ?
             ORDER BY FIELD(meal_type, "breakfast", "lunch", "dinner")'
        );
        $stmt->execute([$messId]);
        json_response(['prices' => $stmt->fetchAll()]);
    }

    if ($method === 'PUT' && $path === '/meal-prices') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['breakfast', 'lunch', 'dinner']);
        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);

        $prices = [];
        foreach (['breakfast', 'lunch', 'dinner'] as $mealType) {
            if (!is_numeric($data[$mealType])) {
                json_response(['error' => ucfirst($mealType) . ' price must be a valid number.'], 422);
            }
            $price = (float)$data[$mealType];
            if (!is_finite($price) || $price < 0 || $price > 1000000) {
                json_response(['error' => ucfirst($mealType) . ' price must be between 0 and 1,000,000.'], 422);
            }
            $prices[$mealType] = number_format(round($price * 100) / 100, 2, '.', '');
        }

        $stmt = db()->prepare(
            'INSERT INTO mess_meal_prices (mess_id, meal_type, price, updated_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE price = VALUES(price), updated_by = VALUES(updated_by)'
        );
        foreach ($prices as $mealType => $price) {
            $stmt->execute([(int)$mess['id'], $mealType, $price, (int)$u['id']]);
        }

        json_response(['ok' => true, 'prices' => $prices]);
    }

    // Manager finance summary keeps rent, shared bills and meal charges separate.
    if ($method === 'GET' && $path === '/mess-finance') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);
        ensure_expense_payments_schema();

        $month = trim((string)($_GET['month'] ?? date('Y-m')));
        if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            json_response(['error' => 'Invalid month. Use YYYY-MM.'], 422);
        }

        $selectedMonthStart = new DateTimeImmutable($month . '-01');
        $firstMonthStart = $selectedMonthStart->modify('-5 months');
        $nextMonthStart = $selectedMonthStart->modify('+1 month');
        $firstMonth = $firstMonthStart->format('Y-m');
        $nextMonth = $nextMonthStart->format('Y-m');
        $firstDate = $firstMonthStart->format('Y-m-d');
        $nextDate = $nextMonthStart->format('Y-m-d');
        $messId = (int)$mess['id'];
        $pdo = db();

        $rentStmt = $pdo->prepare(
            'SELECT rp.bill_month AS month, COALESCE(SUM(rp.amount), 0) AS total
             FROM rent_payments rp
             JOIN memberships mm ON mm.id = rp.membership_id
             WHERE mm.mess_id = ?
               AND rp.status = "approved"
               AND rp.bill_month >= ?
               AND rp.bill_month < ?
             GROUP BY rp.bill_month'
        );
        $rentStmt->execute([$messId, $firstMonth, $nextMonth]);

        $sharedBillStmt = $pdo->prepare(
            'SELECT bill_month AS month, COALESCE(SUM(amount), 0) AS total
             FROM expenses
             WHERE mess_id = ? AND bill_month >= ? AND bill_month < ?
             GROUP BY bill_month'
        );
        $sharedBillStmt->execute([$messId, $firstMonth, $nextMonth]);

        $sharedCollectionStmt = $pdo->prepare(
            'SELECT ep.bill_month AS month, COALESCE(SUM(ep.amount), 0) AS total
             FROM expense_payments ep
             JOIN memberships mm ON mm.id = ep.membership_id
             WHERE mm.mess_id = ?
               AND ep.status = "approved"
               AND ep.bill_month >= ?
               AND ep.bill_month < ?
             GROUP BY ep.bill_month'
        );
        $sharedCollectionStmt->execute([$messId, $firstMonth, $nextMonth]);

        // Count only meals that were confirmed as served and charged to student wallets.
        // Wallet top-ups are intentionally not counted as meal collections until consumed.
        $mealStmt = $pdo->prepare(
            'SELECT DATE_FORMAT(meal_date, "%Y-%m") AS month,
                    COALESCE(SUM(price), 0) AS total,
                    COUNT(*) AS served_meals
             FROM meal_reservations
             WHERE mess_id = ?
               AND status = "charged"
               AND meal_date >= ?
               AND meal_date < ?
             GROUP BY DATE_FORMAT(meal_date, "%Y-%m")'
        );
        $mealStmt->execute([$messId, $firstDate, $nextDate]);

        $mealFoodStmt = $pdo->prepare(
            'SELECT DATE_FORMAT(purchase_date, "%Y-%m") AS month,
                    COALESCE(SUM(amount), 0) AS total,
                    COUNT(*) AS receipt_count
             FROM meal_food_expenses
             WHERE mess_id = ? AND purchase_date >= ? AND purchase_date < ?
             GROUP BY DATE_FORMAT(purchase_date, "%Y-%m")'
        );
        $mealFoodStmt->execute([$messId, $firstDate, $nextDate]);

        $mealFoodByMonth = [];
        foreach ($mealFoodStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mealFoodByMonth[(string)$row['month']] = [
                'total' => (float)$row['total'],
                'receipt_count' => (int)$row['receipt_count']
            ];
        }

        $rentByMonth = [];
        foreach ($rentStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rentByMonth[(string)$row['month']] = (float)$row['total'];
        }

        $sharedBillsByMonth = [];
        foreach ($sharedBillStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sharedBillsByMonth[(string)$row['month']] = (float)$row['total'];
        }

        $sharedCollectionsByMonth = [];
        foreach ($sharedCollectionStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sharedCollectionsByMonth[(string)$row['month']] = (float)$row['total'];
        }

        $mealsByMonth = [];
        foreach ($mealStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mealsByMonth[(string)$row['month']] = [
                'total' => (float)$row['total'],
                'served_meals' => (int)$row['served_meals']
            ];
        }

        $history = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $historyMonth = $selectedMonthStart->modify('-' . $offset . ' months')->format('Y-m');
            $mealSummary = $mealsByMonth[$historyMonth] ?? ['total' => 0.0, 'served_meals' => 0];
            $mealFoodSummary = $mealFoodByMonth[$historyMonth] ?? ['total' => 0.0, 'receipt_count' => 0];
            $history[] = [
                'month' => $historyMonth,
                'rent_collected' => $rentByMonth[$historyMonth] ?? 0.0,
                'shared_bills_total' => $sharedBillsByMonth[$historyMonth] ?? 0.0,
                'shared_bills_collected' => $sharedCollectionsByMonth[$historyMonth] ?? 0.0,
                'meal_charges_collected' => $mealSummary['total'],
                'served_meals' => $mealSummary['served_meals'],
                'meal_food_costs' => $mealFoodSummary['total'],
                'meal_food_receipts' => $mealFoodSummary['receipt_count']
            ];
        }

        json_response([
            'month' => $month,
            'history' => $history
        ]);
    }

    // AI receipt scanning is manager-only and uses the existing Python AI service.
    if ($method === 'POST' && $path === '/receipt-scan') {
        $u = auth_user(['manager']);
        manager_mess((int)$u['id']);
        require_fields($data, ['image_base64', 'mime_type']);

        $mimeType = strtolower(trim((string)$data['mime_type']));
        if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            json_response(['error' => 'Upload a JPG, PNG or WEBP receipt image.'], 415);
        }

        $imageBase64 = (string)$data['image_base64'];
        if (strlen($imageBase64) > 7000000) {
            json_response(['error' => 'Receipt image must be smaller than 5 MB.'], 413);
        }
        $imageBytes = base64_decode($imageBase64, true);
        if ($imageBytes === false || strlen($imageBytes) < 16 || strlen($imageBytes) > 5 * 1024 * 1024) {
            json_response(['error' => 'Receipt image data is invalid or larger than 5 MB.'], 422);
        }

        $aiServiceToken = trim((string)(getenv('AI_SERVICE_TOKEN') ?: ''));
        if ($aiServiceToken === '') {
            json_response(['error' => 'Receipt scanner connection is not configured. Set AI_SERVICE_TOKEN on both Railway services.'], 503);
        }

        $aiBaseUrl = rtrim(
            getenv('AI_SERVICE_URL') ?: 'http://127.0.0.1:8001',
            '/'
        );
        $ch = curl_init($aiBaseUrl . '/scan-receipt');
        if ($ch === false) {
            json_response(['error' => 'Could not start the receipt scanner connection.'], 503);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'image_base64' => $imageBase64,
                'mime_type' => $mimeType
            ]),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $aiServiceToken
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60
        ]);
        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            error_log('[SmartMess receipt scanner] AI service connection failed: ' . $curlError);
            json_response(['error' => 'Could not connect to the AI receipt scanner. Check the AI service deployment.'], 503);
        }

        $scanResult = json_decode($response, true);
        if ($httpStatus < 200 || $httpStatus >= 300 || !is_array($scanResult)) {
            $detail = is_array($scanResult) ? (string)($scanResult['detail'] ?? $scanResult['error'] ?? '') : '';
            json_response([
                'error' => $detail !== '' ? $detail : 'The AI receipt scanner could not read this image.'
            ], $httpStatus >= 400 && $httpStatus < 500 ? $httpStatus : 502);
        }

        json_response($scanResult);
    }

    if ($method === 'GET' && $path === '/meal-food-expenses') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);

        $timezone = new DateTimeZone('Asia/Dhaka');
        $monthStart = (new DateTimeImmutable('first day of this month', $timezone))->format('Y-m-d');
        $nextMonth = (new DateTimeImmutable('first day of next month', $timezone))->format('Y-m-d');
        $stmt = db()->prepare(
            'SELECT id, purchase_date, merchant, amount, items_text,
                    receipt_filename, created_at
             FROM meal_food_expenses
             WHERE mess_id = ?
               AND purchase_date >= ?
               AND purchase_date < ?
             ORDER BY purchase_date DESC, id DESC'
        );
        $stmt->execute([(int)$mess['id'], $monthStart, $nextMonth]);
        json_response(['expenses' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($method === 'POST' && $path === '/meal-food-expenses') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);
        require_fields($data, ['purchase_date', 'amount']);

        $purchaseDate = trim((string)$data['purchase_date']);
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $purchaseDate);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $purchaseDate) {
            json_response(['error' => 'Please enter a valid purchase date.'], 422);
        }

        $amountInput = $data['amount'];
        if (!is_numeric($amountInput) || !is_finite((float)$amountInput) ||
            (float)$amountInput <= 0 || (float)$amountInput > 100000000) {
            json_response(['error' => 'Enter a valid food purchase amount greater than zero.'], 422);
        }

        $merchant = trim((string)($data['merchant'] ?? ''));
        $itemsText = trim((string)($data['items_text'] ?? ''));
        $ocrText = trim((string)($data['ocr_text'] ?? ''));
        $receiptFilename = trim((string)($data['receipt_filename'] ?? ''));

        if (mb_strlen($merchant, 'UTF-8') > 180) {
            json_response(['error' => 'Shop name cannot exceed 180 characters.'], 422);
        }
        if (mb_strlen($itemsText, 'UTF-8') > 8000) {
            json_response(['error' => 'Item details cannot exceed 8,000 characters.'], 422);
        }
        if (mb_strlen($ocrText, 'UTF-8') > 20000) {
            json_response(['error' => 'OCR text cannot exceed 20,000 characters.'], 422);
        }
        if (mb_strlen($receiptFilename, 'UTF-8') > 180) {
            json_response(['error' => 'Receipt filename cannot exceed 180 characters.'], 422);
        }

        $amount = round((float)$amountInput, 2);
        $stmt = db()->prepare(
            'INSERT INTO meal_food_expenses
                (mess_id, purchase_date, merchant, amount, items_text,
                 ocr_text, receipt_filename, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int)$mess['id'],
            $purchaseDate,
            $merchant !== '' ? $merchant : null,
            $amount,
            $itemsText !== '' ? $itemsText : null,
            $ocrText !== '' ? $ocrText : null,
            $receiptFilename !== '' ? $receiptFilename : null,
            (int)$u['id']
        ]);

        json_response([
            'ok' => true,
            'id' => (int)db()->lastInsertId(),
            'purchase_date' => $purchaseDate,
            'merchant' => $merchant,
            'amount' => $amount
        ], 201);
    }

    // Monthly Meal Finance export: wallet ledger entries plus receipt-based food purchases.
    if ($method === 'GET' && $path === '/meal-finance-report') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);

        $month = trim((string)($_GET['month'] ?? date('Y-m')));
        if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            json_response(['error' => 'Invalid month. Use YYYY-MM.'], 422);
        }

        $monthStart = new DateTimeImmutable($month . '-01');
        $nextMonthStart = $monthStart->modify('+1 month');
        $startDate = $monthStart->format('Y-m-d');
        $nextDate = $nextMonthStart->format('Y-m-d');
        $messId = (int)$mess['id'];
        $pdo = db();

        $transactionStmt = $pdo->prepare(
            'SELECT mwt.id AS transaction_id, mm.id AS membership_id,
                    u.full_name, u.login_id, mm.room_label,
                    mwt.transaction_type, mwt.amount, mwt.balance_after,
                    mwt.reserved_balance_after, mwt.note, mwt.created_at
             FROM meal_wallet_transactions mwt
             JOIN meal_wallets mw ON mw.id = mwt.wallet_id
             JOIN memberships mm ON mm.id = mw.membership_id
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ?
               AND mwt.created_at >= ?
               AND mwt.created_at < ?
             ORDER BY mwt.created_at, mwt.id'
        );
        $transactionStmt->execute([$messId, $startDate, $nextDate]);

        $foodExpenseStmt = $pdo->prepare(
            'SELECT id, purchase_date, merchant, amount, items_text,
                    receipt_filename, created_at
             FROM meal_food_expenses
             WHERE mess_id = ?
               AND purchase_date >= ?
               AND purchase_date < ?
             ORDER BY purchase_date, id'
        );
        $foodExpenseStmt->execute([$messId, $startDate, $nextDate]);

        json_response([
            'month' => $month,
            'transactions' => $transactionStmt->fetchAll(PDO::FETCH_ASSOC),
            'food_expenses' => $foodExpenseStmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }

    if ($method === 'GET' && $path === '/meal-wallets') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);

        $createWallets = db()->prepare(
            'INSERT IGNORE INTO meal_wallets (membership_id)
             SELECT id FROM memberships
             WHERE mess_id = ? AND status = "active"'
        );
        $createWallets->execute([(int)$mess['id']]);

        $stmt = db()->prepare(
            'SELECT
                mm.id AS membership_id,
                u.full_name,
                u.login_id,
                mm.room_label,
                mw.id AS wallet_id,
                mw.balance,
                mw.reserved_balance,
                (mw.balance - mw.reserved_balance) AS available_balance
             FROM memberships mm
             JOIN users u ON u.id = mm.user_id
             JOIN meal_wallets mw ON mw.membership_id = mm.id
             WHERE mm.mess_id = ? AND mm.status = "active"
             ORDER BY u.full_name, mm.id'
        );
        $stmt->execute([(int)$mess['id']]);
        json_response(['wallets' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && preg_match('#^/meal-wallets/(\d+)/top-up$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['amount']);
        $membershipId = (int)$m[1];
        $amountInput = $data['amount'];
        $note = trim((string)($data['note'] ?? ''));

        if (!is_numeric($amountInput) || !is_finite((float)$amountInput) ||
            (float)$amountInput < 0.01 || (float)$amountInput > 1000000) {
            json_response(['error' => 'Top-up amount must be between ৳0.01 and ৳1,000,000.'], 422);
        }
        if (strlen($note) > 255) {
            json_response(['error' => 'Note must be 255 characters or fewer.'], 422);
        }

        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);
        $memberStmt = db()->prepare(
            'SELECT id FROM memberships
             WHERE id = ? AND mess_id = ? AND status = "active"
             LIMIT 1'
        );
        $memberStmt->execute([$membershipId, (int)$mess['id']]);
        if (!$memberStmt->fetch()) {
            json_response(['error' => 'Active student not found in your mess.'], 404);
        }

        $amountCents = (int)round((float)$amountInput * 100);
        $amount = number_format($amountCents / 100, 2, '.', '');
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT IGNORE INTO meal_wallets (membership_id) VALUES (?)')
                ->execute([$membershipId]);
            $walletStmt = $pdo->prepare(
                'SELECT id, balance, reserved_balance
                 FROM meal_wallets
                 WHERE membership_id = ?
                 FOR UPDATE'
            );
            $walletStmt->execute([$membershipId]);
            $wallet = $walletStmt->fetch();
            if (!$wallet) {
                throw new RuntimeException("Could not create the student's meal wallet.");
            }

            $newBalanceCents = (int)round((float)$wallet['balance'] * 100) + $amountCents;
            $newBalance = number_format($newBalanceCents / 100, 2, '.', '');
            $pdo->prepare('UPDATE meal_wallets SET balance = ? WHERE id = ?')
                ->execute([$newBalance, (int)$wallet['id']]);
            $pdo->prepare(
                'INSERT INTO meal_wallet_transactions
                    (wallet_id, transaction_type, amount, balance_after, reserved_balance_after, note, created_by)
                 VALUES (?, "top_up", ?, ?, ?, ?, ?)'
            )->execute([
                (int)$wallet['id'],
                $amount,
                $newBalance,
                $wallet['reserved_balance'],
                $note === '' ? null : $note,
                (int)$u['id']
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        json_response(['ok' => true, 'new_balance' => $newBalance], 201);
    }

    if ($method === 'GET' && $path === '/meal-wallet-topup-requests') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);

        $dhakaTimezone = new DateTimeZone('Asia/Dhaka');
        $utcTimezone = new DateTimeZone('UTC');
        $monthStartUtc = (new DateTimeImmutable('first day of this month 00:00:00', $dhakaTimezone))
            ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');
        $nextMonthUtc = (new DateTimeImmutable('first day of next month 00:00:00', $dhakaTimezone))
            ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');
        $stmt = db()->prepare(
            'SELECT r.id, r.membership_id, r.amount, r.payment_method,
                    r.transaction_id, r.student_note, r.status, r.created_at,
                    r.reviewed_at, r.review_note, u.full_name, u.login_id,
                    mm.room_label
             FROM meal_wallet_topup_requests r
             JOIN memberships mm ON mm.id = r.membership_id
             JOIN users u ON u.id = mm.user_id
             WHERE r.mess_id = ?
               AND r.created_at >= ?
               AND r.created_at < ?
             ORDER BY CASE WHEN r.status = "pending" THEN 0 ELSE 1 END,
                      r.id DESC'
        );
        $stmt->execute([(int)$mess['id'], $monthStartUtc, $nextMonthUtc]);
        json_response(['requests' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($method === 'POST' && preg_match('#^/meal-wallet-topup-requests/(\\d+)/review$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['decision']);
        $decision = strtolower(trim((string)$data['decision']));
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            json_response(['error' => 'Choose approve or reject.'], 422);
        }
        $reviewNote = trim((string)($data['review_note'] ?? ''));
        if (strlen($reviewNote) > 255) {
            json_response(['error' => 'Review note must be 255 characters or fewer.'], 422);
        }

        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $requestStmt = $pdo->prepare(
                'SELECT id, membership_id, wallet_id, amount, payment_method,
                        transaction_id, status
                 FROM meal_wallet_topup_requests
                 WHERE id = ? AND mess_id = ?
                 FOR UPDATE'
            );
            $requestStmt->execute([(int)$m[1], (int)$mess['id']]);
            $request = $requestStmt->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                $pdo->rollBack();
                json_response(['error' => 'Top-up request not found.'], 404);
            }
            if ($request['status'] !== 'pending') {
                $pdo->rollBack();
                json_response(['error' => 'This top-up request has already been reviewed.'], 409);
            }

            $newBalance = null;
            if ($decision === 'approved') {
                $walletStmt = $pdo->prepare(
                    'SELECT id, membership_id, balance, reserved_balance
                     FROM meal_wallets WHERE id = ? FOR UPDATE'
                );
                $walletStmt->execute([(int)$request['wallet_id']]);
                $wallet = $walletStmt->fetch(PDO::FETCH_ASSOC);
                if (!$wallet || (int)$wallet['membership_id'] !== (int)$request['membership_id']) {
                    throw new RuntimeException('The student wallet could not be verified.');
                }

                $amountCents = (int)round((float)$request['amount'] * 100);
                $balanceCents = (int)round((float)$wallet['balance'] * 100);
                $newBalance = number_format(($balanceCents + $amountCents) / 100, 2, '.', '');
                $pdo->prepare('UPDATE meal_wallets SET balance = ? WHERE id = ?')
                    ->execute([$newBalance, (int)$wallet['id']]);

                $description = 'Approved top-up request #' . (int)$request['id']
                    . ' via ' . $request['payment_method'];
                if (!empty($request['transaction_id'])) {
                    $description .= ' (Transaction ID: ' . $request['transaction_id'] . ')';
                }
                $pdo->prepare(
                    'INSERT INTO meal_wallet_transactions
                        (wallet_id, transaction_type, amount, balance_after,
                         reserved_balance_after, note, created_by)
                     VALUES (?, "top_up", ?, ?, ?, ?, ?)'
                )->execute([
                    (int)$wallet['id'],
                    number_format($amountCents / 100, 2, '.', ''),
                    $newBalance,
                    $wallet['reserved_balance'],
                    $description,
                    (int)$u['id']
                ]);
            }

            $pdo->prepare(
                'UPDATE meal_wallet_topup_requests
                 SET status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP,
                     review_note = ?
                 WHERE id = ?'
            )->execute([
                $decision,
                (int)$u['id'],
                $reviewNote === '' ? null : $reviewNote,
                (int)$request['id']
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        json_response([
            'ok' => true,
            'status' => $decision,
            'new_balance' => $newBalance
        ]);
    }

    if ($method === 'POST' && $path === '/meal-wallet/top-up-requests') {
        $u = auth_user(['student']);
        $membership = active_membership((int)$u['id']);
        if (!$membership) json_response(['error' => 'Join a mess first.'], 409);
        require_fields($data, ['amount', 'payment_method']);

        $amountInput = $data['amount'];
        if (!is_numeric($amountInput) || !is_finite((float)$amountInput) ||
            (float)$amountInput < 0.01 || (float)$amountInput > 1000000) {
            json_response(['error' => 'Top-up amount must be between ৳0.01 and ৳1,000,000.'], 422);
        }
        $paymentMethod = strtolower(trim((string)$data['payment_method']));
        if (!in_array($paymentMethod, ['cash', 'bkash', 'nagad', 'other'], true)) {
            json_response(['error' => 'Choose a valid payment method.'], 422);
        }
        $transactionId = trim((string)($data['transaction_id'] ?? ''));
        if (strlen($transactionId) > 100) {
            json_response(['error' => 'Transaction ID must be 100 characters or fewer.'], 422);
        }
        if (in_array($paymentMethod, ['bkash', 'nagad'], true) && $transactionId === '') {
            json_response(['error' => 'Enter the transaction ID for this payment.'], 422);
        }
        $studentNote = trim((string)($data['student_note'] ?? ''));
        if (strlen($studentNote) > 255) {
            json_response(['error' => 'Note must be 255 characters or fewer.'], 422);
        }

        $managerStmt = db()->prepare('SELECT manager_id FROM messes WHERE id = ? LIMIT 1');
        $managerStmt->execute([(int)$membership['mess_id']]);
        $managerId = (int)$managerStmt->fetchColumn();
        ensure_meal_finance_schema((int)$membership['mess_id'], $managerId);

        $amountCents = (int)round((float)$amountInput * 100);
        if ($amountCents < 1) {
            json_response(['error' => 'Top-up amount must be at least ৳0.01.'], 422);
        }
        $amount = number_format($amountCents / 100, 2, '.', '');
        $pdo = db();
        $pdo->prepare('INSERT IGNORE INTO meal_wallets (membership_id) VALUES (?)')
            ->execute([(int)$membership['id']]);
        $walletStmt = $pdo->prepare(
            'SELECT id FROM meal_wallets WHERE membership_id = ? LIMIT 1'
        );
        $walletStmt->execute([(int)$membership['id']]);
        $walletId = (int)$walletStmt->fetchColumn();
        if ($walletId <= 0) {
            throw new RuntimeException('Could not load your meal wallet.');
        }

        $insert = $pdo->prepare(
            'INSERT INTO meal_wallet_topup_requests
                (mess_id, membership_id, wallet_id, amount, payment_method,
                 transaction_id, student_note)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        try {
            $insert->execute([
                (int)$membership['mess_id'],
                (int)$membership['id'],
                $walletId,
                $amount,
                $paymentMethod,
                $transactionId === '' ? null : $transactionId,
                $studentNote === '' ? null : $studentNote
            ]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                json_response(['error' => 'This transaction ID has already been submitted for this mess.'], 409);
            }
            throw $e;
        }
        json_response([
            'ok' => true,
            'request_id' => (int)$pdo->lastInsertId(),
            'status' => 'pending',
            'amount' => $amount
        ], 201);
    }

    if ($method === 'GET' && $path === '/meal-wallet') {
        $u = auth_user(['student']);
        $membership = active_membership((int)$u['id']);
        if (!$membership) json_response(['error' => 'Join a mess first.'], 409);

        $managerStmt = db()->prepare('SELECT manager_id FROM messes WHERE id = ? LIMIT 1');
        $managerStmt->execute([(int)$membership['mess_id']]);
        $managerId = (int)$managerStmt->fetchColumn();
        ensure_meal_finance_schema((int)$membership['mess_id'], $managerId);
        db()->prepare('INSERT IGNORE INTO meal_wallets (membership_id) VALUES (?)')
            ->execute([(int)$membership['id']]);

        $walletStmt = db()->prepare(
            'SELECT id, balance, reserved_balance, (balance - reserved_balance) AS available_balance
             FROM meal_wallets WHERE membership_id = ? LIMIT 1'
        );
        $walletStmt->execute([(int)$membership['id']]);
        $wallet = $walletStmt->fetch();
        $historyStmt = db()->prepare(
            'SELECT transaction_type, amount, balance_after, note, created_at
             FROM meal_wallet_transactions
             WHERE wallet_id = ?
             ORDER BY id DESC
             LIMIT 50'
        );
        $historyStmt->execute([(int)$wallet['id']]);
        $requestsStmt = db()->prepare(
            'SELECT id, amount, payment_method, transaction_id, student_note,
                    status, review_note, created_at, reviewed_at
             FROM meal_wallet_topup_requests
             WHERE membership_id = ?
             ORDER BY id DESC
             LIMIT 20'
        );
        $requestsStmt->execute([(int)$membership['id']]);
        json_response([
            'wallet' => $wallet,
            'transactions' => $historyStmt->fetchAll(),
            'topup_requests' => $requestsStmt->fetchAll()
        ]);
    }

    if ($method === 'GET' && $path === '/meal-reservations') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        $mealDate = trim((string)($_GET['meal_date'] ?? ''));
        $mealType = trim((string)($_GET['meal_type'] ?? ''));
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $mealDate);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $mealDate) {
            json_response(['error' => 'Select a valid meal date.'], 422);
        }
        if (!in_array($mealType, ['breakfast', 'lunch', 'dinner'], true)) {
            json_response(['error' => 'Select a valid meal type.'], 422);
        }

        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);
        $confirmationStmt = db()->prepare(
            'SELECT meal_date, meal_type, served_count, confirmed_at
             FROM meal_serving_confirmations
             WHERE mess_id = ? AND meal_date = ? AND meal_type = ? LIMIT 1'
        );
        $confirmationStmt->execute([(int)$mess['id'], $mealDate, $mealType]);
        $confirmation = $confirmationStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $reservationStmt = db()->prepare(
            'SELECT r.membership_id, r.price, r.status, r.served_at, r.finalized_at,
                    u.full_name, u.login_id, mm.room_label, mm.status AS membership_status
             FROM meal_reservations r
             JOIN memberships mm ON mm.id = r.membership_id
             JOIN users u ON u.id = mm.user_id
             WHERE r.mess_id = ? AND r.meal_date = ? AND r.meal_type = ?
             ORDER BY u.full_name, r.membership_id'
        );
        $reservationStmt->execute([(int)$mess['id'], $mealDate, $mealType]);
        json_response([
            'confirmation' => $confirmation,
            'reservations' => $reservationStmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }

    if ($method === 'POST' && $path === '/meal-reservations/confirm') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        // served_members is a JSON array. Do not pass it through require_fields(),
        // which casts values to strings and triggers PHP's array-to-string warning.
        require_fields($data, ['meal_date', 'meal_type']);

        $mealDate = trim((string)$data['meal_date']);
        $mealType = trim((string)$data['meal_type']);
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $mealDate);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $mealDate) {
            json_response(['error' => 'Select a valid meal date.'], 422);
        }
        if (!in_array($mealType, ['breakfast', 'lunch', 'dinner'], true)) {
            json_response(['error' => 'Select a valid meal type.'], 422);
        }
        $timezone = new DateTimeZone('Asia/Dhaka');
        $todayDhaka = new DateTimeImmutable('today', $timezone);
        if ($mealDate > $todayDhaka->format('Y-m-d')) {
            json_response(['error' => 'You can confirm meal servings only on or after the meal date.'], 422);
        }
        $servingEndTimes = [
            'breakfast' => ['hour' => 9, 'label' => '9:00 AM'],
            'lunch' => ['hour' => 14, 'label' => '2:00 PM'],
            'dinner' => ['hour' => 21, 'label' => '9:00 PM']
        ];
        $mealDayDhaka = DateTimeImmutable::createFromFormat('!Y-m-d', $mealDate, $timezone);
        $servingAvailableAt = $mealDayDhaka->setTime($servingEndTimes[$mealType]['hour'], 0, 0);
        if (new DateTimeImmutable('now', $timezone) < $servingAvailableAt) {
            json_response([
                'error' => 'Confirm ' . $mealType . ' servings after the meal window ends at ' .
                    $servingEndTimes[$mealType]['label'] . ' Bangladesh time.'
            ], 409);
        }
        if (!array_key_exists('served_members', $data) || !is_array($data['served_members'])) {
            json_response(['error' => 'Served students must be submitted as a list.'], 422);
        }

        $servedIds = [];
        foreach ($data['served_members'] as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                json_response(['error' => 'The served student list contains an invalid student.'], 422);
            }
            $servedIds[] = (int)$id;
        }
        $servedIds = array_values(array_unique($servedIds));

        ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $existingConfirmation = $pdo->prepare(
                'SELECT id FROM meal_serving_confirmations
                 WHERE mess_id = ? AND meal_date = ? AND meal_type = ? FOR UPDATE'
            );
            $existingConfirmation->execute([(int)$mess['id'], $mealDate, $mealType]);
            if ($existingConfirmation->fetch()) {
                $pdo->rollBack();
                json_response(['error' => 'Meal servings have already been confirmed for this date and meal.'], 409);
            }

            $reservationStmt = $pdo->prepare(
                'SELECT id, membership_id, wallet_id, price
                 FROM meal_reservations
                 WHERE mess_id = ? AND meal_date = ? AND meal_type = ? AND status = "reserved"
                 ORDER BY membership_id FOR UPDATE'
            );
            $reservationStmt->execute([(int)$mess['id'], $mealDate, $mealType]);
            $reservations = $reservationStmt->fetchAll(PDO::FETCH_ASSOC);
            $reservedMembershipIds = array_map(
                static fn($row) => (int)$row['membership_id'],
                $reservations
            );
            if (array_diff($servedIds, $reservedMembershipIds)) {
                $pdo->rollBack();
                json_response(['error' => 'Only students with a reserved meal can be marked as served.'], 422);
            }

            $pdo->prepare(
                'INSERT INTO meal_serving_confirmations
                    (mess_id, meal_date, meal_type, served_count, confirmed_by)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                (int)$mess['id'], $mealDate, $mealType, count($servedIds), (int)$u['id']
            ]);

            $servedLookup = array_fill_keys($servedIds, true);
            $walletStmt = $pdo->prepare(
                'SELECT id, balance, reserved_balance FROM meal_wallets WHERE id = ? FOR UPDATE'
            );
            $walletUpdate = $pdo->prepare(
                'UPDATE meal_wallets SET balance = ?, reserved_balance = ? WHERE id = ?'
            );
            $transactionInsert = $pdo->prepare(
                'INSERT INTO meal_wallet_transactions
                    (wallet_id, transaction_type, amount, balance_after, reserved_balance_after, note, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $reservationUpdate = $pdo->prepare(
                'UPDATE meal_reservations
                 SET status = ?, served_at = ?, finalized_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );

            $totalChargedCents = 0;
            foreach ($reservations as $reservation) {
                $membershipId = (int)$reservation['membership_id'];
                $walletId = (int)$reservation['wallet_id'];
                $priceCents = (int)round((float)$reservation['price'] * 100);
                $isServed = isset($servedLookup[$membershipId]);

                $walletStmt->execute([$walletId]);
                $wallet = $walletStmt->fetch(PDO::FETCH_ASSOC);
                if (!$wallet) throw new RuntimeException('A meal wallet could not be found during serving confirmation.');

                $balanceCents = (int)round((float)$wallet['balance'] * 100);
                $reservedCents = (int)round((float)$wallet['reserved_balance'] * 100);
                if ($reservedCents < $priceCents || ($isServed && $balanceCents < $priceCents)) {
                    throw new RuntimeException('A wallet balance no longer matches its reservation. No meal charges were applied.');
                }

                $newReservedCents = $reservedCents - $priceCents;
                $newBalanceCents = $isServed ? $balanceCents - $priceCents : $balanceCents;
                $newBalance = number_format($newBalanceCents / 100, 2, '.', '');
                $newReserved = number_format($newReservedCents / 100, 2, '.', '');
                $amount = number_format($priceCents / 100, 2, '.', '');
                $transactionType = $isServed ? 'charge' : 'release';
                $note = $isServed
                    ? 'Meal served: ' . $mealType . ' on ' . $mealDate
                    : 'Meal not served; reservation released: ' . $mealType . ' on ' . $mealDate;

                $walletUpdate->execute([$newBalance, $newReserved, $walletId]);
                $transactionInsert->execute([
                    $walletId, $transactionType, $amount, $newBalance, $newReserved,
                    $note, (int)$u['id']
                ]);
                $reservationUpdate->execute([
                    $isServed ? 'charged' : 'released',
                    $isServed ? date('Y-m-d H:i:s') : null,
                    (int)$reservation['id']
                ]);

                if ($isServed) $totalChargedCents += $priceCents;
            }

            $actualCount = count($servedIds);
            $plannedCount = count($reservations);
            $mealRecordStmt = $pdo->prepare(
                'INSERT INTO meal_records
                    (mess_id, meal_date, meal_type, planned_count, actual_count, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    planned_count = VALUES(planned_count),
                    actual_count = VALUES(actual_count),
                    recorded_by = VALUES(recorded_by)'
            );
            $mealRecordStmt->execute([
                (int)$mess['id'], $mealDate, $mealType,
                $plannedCount, $actualCount, (int)$u['id']
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        json_response([
            'ok' => true,
            'served_count' => count($servedIds),
            'planned_count' => count($reservations),
            'total_charged' => number_format($totalChargedCents / 100, 2, '.', '')
        ]);
    }

    if ($method === 'POST' && $path === '/meal-plans') {
        $u = auth_user(['student']);
        $mm = active_membership((int)$u['id']);
        if (!$mm) json_response(['error' => 'Join a mess first.'], 409);

        require_fields($data, ['plan_date']);

        // Use Bangladesh time for the meal-plan deadline.
        $timezone = new DateTimeZone('Asia/Dhaka');
        $dateString = (string)$data['plan_date'];
        $mealDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateString, $timezone);
        if (!$mealDate || $mealDate->format('Y-m-d') !== $dateString) {
            json_response(['error' => 'Invalid meal date. Use YYYY-MM-DD.'], 422);
        }

        // Deadline: 9:00 PM on the day before the meal.
        $deadline = $mealDate->modify('-1 day')->setTime(21, 0, 0);
        $now = new DateTimeImmutable('now', $timezone);
        if ($now >= $deadline) {
            json_response([
                'error' => 'Meal-plan deadline has passed. Plans must be submitted by 9:00 PM on the previous day. Contact your manager for changes.'
            ], 409);
        }

        $selectedMeals = [];
        foreach (['breakfast', 'lunch', 'dinner'] as $mealType) {
            $raw = $data[$mealType] ?? 0;
            if (is_bool($raw)) {
                $selectedMeals[$mealType] = $raw;
            } elseif (in_array(trim((string)$raw), ['0', '1'], true)) {
                $selectedMeals[$mealType] = trim((string)$raw) === '1';
            } else {
                json_response(['error' => 'Meal selections must be either 0 or 1.'], 422);
            }
        }

        $managerStmt = db()->prepare('SELECT manager_id FROM messes WHERE id = ? LIMIT 1');
        $managerStmt->execute([(int)$mm['mess_id']]);
        $managerId = (int)$managerStmt->fetchColumn();
        ensure_meal_finance_schema((int)$mm['mess_id'], $managerId);

        $priceStmt = db()->prepare(
            'SELECT meal_type, price FROM mess_meal_prices WHERE mess_id = ?'
        );
        $priceStmt->execute([(int)$mm['mess_id']]);
        $priceCents = [];
        foreach ($priceStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $priceCents[(string)$row['meal_type']] = (int)round((float)$row['price'] * 100);
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $planLock = $pdo->prepare(
                'SELECT id FROM meal_plans WHERE membership_id = ? AND plan_date = ? FOR UPDATE'
            );
            $planLock->execute([(int)$mm['id'], $dateString]);

            $pdo->prepare('INSERT IGNORE INTO meal_wallets (membership_id) VALUES (?)')
                ->execute([(int)$mm['id']]);
            $walletStmt = $pdo->prepare(
                'SELECT id, balance, reserved_balance
                 FROM meal_wallets WHERE membership_id = ? FOR UPDATE'
            );
            $walletStmt->execute([(int)$mm['id']]);
            $wallet = $walletStmt->fetch(PDO::FETCH_ASSOC);
            if (!$wallet) throw new RuntimeException('Could not load your meal wallet.');

            $balanceCents = (int)round((float)$wallet['balance'] * 100);
            $reservedCents = (int)round((float)$wallet['reserved_balance'] * 100);
            $walletId = (int)$wallet['id'];

            $reservationLock = $pdo->prepare(
                'SELECT id, price, status FROM meal_reservations
                 WHERE membership_id = ? AND meal_date = ? AND meal_type = ? FOR UPDATE'
            );
            $insertReservation = $pdo->prepare(
                'INSERT INTO meal_reservations
                    (mess_id, membership_id, wallet_id, meal_date, meal_type, price, status)
                 VALUES (?, ?, ?, ?, ?, ?, "reserved")'
            );
            $updateReservation = $pdo->prepare(
                'UPDATE meal_reservations
                 SET price = ?, status = "reserved", served_at = NULL, finalized_at = NULL
                 WHERE id = ?'
            );
            $updateWallet = $pdo->prepare(
                'UPDATE meal_wallets SET reserved_balance = ? WHERE id = ?'
            );
            $insertTransaction = $pdo->prepare(
                'INSERT INTO meal_wallet_transactions
                    (wallet_id, transaction_type, amount, balance_after, reserved_balance_after, note, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );

            // Release meals that were turned off before reserving newly selected
            // meals. This lets students switch meal types using the amount just
            // released, while keeping the whole plan update atomic.
            foreach (['breakfast', 'lunch', 'dinner'] as $mealType) {
                if ($selectedMeals[$mealType]) continue;
                $reservationLock->execute([(int)$mm['id'], $dateString, $mealType]);
                $reservation = $reservationLock->fetch(PDO::FETCH_ASSOC);
                if (!$reservation || $reservation['status'] !== 'reserved') continue;

                $releaseCents = (int)round((float)$reservation['price'] * 100);
                $reservedCents = max(0, $reservedCents - $releaseCents);
                $newReserved = number_format($reservedCents / 100, 2, '.', '');
                $pdo->prepare(
                    'UPDATE meal_reservations
                     SET status = "released", finalized_at = CURRENT_TIMESTAMP
                     WHERE id = ?'
                )->execute([(int)$reservation['id']]);
                $updateWallet->execute([$newReserved, $walletId]);
                $insertTransaction->execute([
                    $walletId, 'release',
                    number_format($releaseCents / 100, 2, '.', ''),
                    number_format($balanceCents / 100, 2, '.', ''),
                    $newReserved,
                    'Released ' . $mealType . ' reservation for ' . $dateString,
                    (int)$u['id']
                ]);
            }

            foreach (['breakfast', 'lunch', 'dinner'] as $mealType) {
                $reservationLock->execute([(int)$mm['id'], $dateString, $mealType]);
                $reservation = $reservationLock->fetch(PDO::FETCH_ASSOC);

                if ($selectedMeals[$mealType]) {
                    if ($reservation && $reservation['status'] === 'reserved') {
                        // Keep the original price snapshot for an existing reservation.
                        continue;
                    }
                    if ($reservation && $reservation['status'] === 'charged') {
                        $pdo->rollBack();
                        json_response(['error' => 'This meal has already been charged and cannot be changed.'], 409);
                    }

                    $cost = $priceCents[$mealType] ?? 0;
                    $availableCents = $balanceCents - $reservedCents;
                    if ($availableCents < $cost) {
                        $pdo->rollBack();
                        json_response([
                            'error' => 'Insufficient available meal balance for ' . $mealType .
                                '. Required: ৳' . number_format($cost / 100, 2) .
                                '; available: ৳' . number_format(max(0, $availableCents) / 100, 2) . '.'
                        ], 409);
                    }

                    $reservedCents += $cost;
                    $newReserved = number_format($reservedCents / 100, 2, '.', '');
                    if ($reservation) {
                        $updateReservation->execute([
                            number_format($cost / 100, 2, '.', ''),
                            (int)$reservation['id']
                        ]);
                    } else {
                        $insertReservation->execute([
                            (int)$mm['mess_id'], (int)$mm['id'], $walletId,
                            $dateString, $mealType,
                            number_format($cost / 100, 2, '.', '')
                        ]);
                    }
                    $updateWallet->execute([$newReserved, $walletId]);
                    $insertTransaction->execute([
                        $walletId, 'reservation',
                        number_format($cost / 100, 2, '.', ''),
                        number_format($balanceCents / 100, 2, '.', ''),
                        $newReserved,
                        'Reserved for ' . $mealType . ' on ' . $dateString,
                        (int)$u['id']
                    ]);
                } elseif ($reservation && $reservation['status'] === 'reserved') {
                    $releaseCents = (int)round((float)$reservation['price'] * 100);
                    $reservedCents = max(0, $reservedCents - $releaseCents);
                    $newReserved = number_format($reservedCents / 100, 2, '.', '');
                    $pdo->prepare(
                        'UPDATE meal_reservations
                         SET status = "released", finalized_at = CURRENT_TIMESTAMP
                         WHERE id = ?'
                    )->execute([(int)$reservation['id']]);
                    $updateWallet->execute([$newReserved, $walletId]);
                    $insertTransaction->execute([
                        $walletId, 'release',
                        number_format($releaseCents / 100, 2, '.', ''),
                        number_format($balanceCents / 100, 2, '.', ''),
                        $newReserved,
                        'Released ' . $mealType . ' reservation for ' . $dateString,
                        (int)$u['id']
                    ]);
                }
            }

            $planSave = $pdo->prepare(
                'INSERT INTO meal_plans
                    (membership_id, plan_date, breakfast, lunch, dinner)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    breakfast = VALUES(breakfast),
                    lunch = VALUES(lunch),
                    dinner = VALUES(dinner)'
            );
            $planSave->execute([
                (int)$mm['id'], $dateString,
                $selectedMeals['breakfast'] ? 1 : 0,
                $selectedMeals['lunch'] ? 1 : 0,
                $selectedMeals['dinner'] ? 1 : 0
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $walletAfterStmt = $pdo->prepare(
            'SELECT balance, reserved_balance, (balance - reserved_balance) AS available_balance
             FROM meal_wallets WHERE id = ? LIMIT 1'
        );
        $walletAfterStmt->execute([$walletId]);
        json_response(['ok' => true, 'wallet' => $walletAfterStmt->fetch()]);
    }
    if ($method === 'POST' && $path === '/ratings') {
        $u = auth_user(['student']);
        require_fields($data, ['meal_date', 'meal_type', 'rating']);

        $mealDate = trim((string)$data['meal_date']);
        $parsedDate = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $mealDate,
            new DateTimeZone('Asia/Dhaka')
        );
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (
            !$parsedDate ||
            $parsedDate->format('Y-m-d') !== $mealDate ||
            ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        ) {
            json_response(['error' => 'Meal date must use YYYY-MM-DD format.'], 422);
        }

        $mealType = strtolower(trim((string)$data['meal_type']));
        if (!in_array($mealType, ['breakfast', 'lunch', 'dinner'], true)) {
            json_response(['error' => 'Meal type must be breakfast, lunch, or dinner.'], 422);
        }

        $rating = filter_var($data['rating'], FILTER_VALIDATE_INT);
        if ($rating === false || $rating < 1 || $rating > 5) {
            json_response(['error' => 'Rating must be a whole number from 1 to 5.'], 422);
        }

        $commentValue = $data['comment'] ?? null;
        if ($commentValue !== null && !is_string($commentValue)) {
            json_response(['error' => 'Comment must be text.'], 422);
        }
        $comment = $commentValue === null ? null : trim($commentValue);
        if ($comment !== null && mb_strlen($comment, 'UTF-8') > 2000) {
            json_response(['error' => 'Comment must be 2,000 characters or fewer.'], 422);
        }
        if ($comment === '') $comment = null;

        $membership = active_membership((int)$u['id']);
        if (!$membership) {
            json_response(['error' => 'You must be an active mess member to rate a meal.'], 403);
        }

        $managerStmt = db()->prepare('SELECT manager_id FROM messes WHERE id = ? LIMIT 1');
        $managerStmt->execute([(int)$membership['mess_id']]);
        $managerId = (int)$managerStmt->fetchColumn();
        if ($managerId < 1) {
            json_response(['error' => 'Mess manager could not be found.'], 404);
        }

        ensure_meal_finance_schema((int)$membership['mess_id'], $managerId);

        $reservationStmt = db()->prepare(
            'SELECT id FROM meal_reservations
             WHERE membership_id = ? AND meal_date = ? AND meal_type = ? AND status = "charged"
             LIMIT 1'
        );
        $reservationStmt->execute([
            (int)$membership['id'],
            $mealDate,
            $mealType
        ]);
        if (!$reservationStmt->fetchColumn()) {
            json_response(['error' => 'You can rate a meal only after your manager confirms it was served.'], 409);
        }

        $ratingStmt = db()->prepare(
            'INSERT INTO ratings (membership_id, meal_date, meal_type, rating, comment)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                rating = VALUES(rating),
                comment = VALUES(comment)'
        );
        $ratingStmt->execute([
            (int)$membership['id'],
            $mealDate,
            $mealType,
            $rating,
            $comment
        ]);

        json_response([
            'ok' => true,
            'meal_date' => $mealDate,
            'meal_type' => $mealType,
            'rating' => $rating
        ]);
    }

    if ($method === 'GET' && $path === '/meal-plans') {
        $u = auth_user();
        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            ensure_meal_finance_schema((int)$mess['id'], (int)$u['id']);
            $stmt = db()->prepare(
                'SELECT mp.*, u.full_name
                 FROM meal_plans mp
                 JOIN memberships mm ON mm.id = mp.membership_id
                 JOIN users u ON u.id = mm.user_id
                 WHERE mm.mess_id = ?
                 ORDER BY mp.plan_date DESC'
            );
            $stmt->execute([(int)$mess['id']]);
        } elseif ($u['role'] === 'student') {
            $mm = active_membership((int)$u['id']);
            if (!$mm) json_response(['plans' => []]);

            $managerStmt = db()->prepare('SELECT manager_id FROM messes WHERE id = ? LIMIT 1');
            $managerStmt->execute([(int)$mm['mess_id']]);
            ensure_meal_finance_schema((int)$mm['mess_id'], (int)$managerStmt->fetchColumn());
            $monthStart = (new DateTimeImmutable(
                'first day of this month',
                new DateTimeZone('Asia/Dhaka')
            ))->format('Y-m-d');

            $stmt = db()->prepare(
                'SELECT mp.*,
                    (SELECT r.status FROM meal_reservations r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "breakfast" LIMIT 1) AS breakfast_reservation_status,
                    (SELECT r.price FROM meal_reservations r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "breakfast" LIMIT 1) AS breakfast_reserved_price,
                    (SELECT r.status FROM meal_reservations r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "lunch" LIMIT 1) AS lunch_reservation_status,
                    (SELECT r.price FROM meal_reservations r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "lunch" LIMIT 1) AS lunch_reserved_price,
                    (SELECT r.status FROM meal_reservations r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "dinner" LIMIT 1) AS dinner_reservation_status,
                    (SELECT r.price FROM meal_reservations r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "dinner" LIMIT 1) AS dinner_reserved_price,
                    (SELECT r.rating FROM ratings r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "breakfast" LIMIT 1) AS breakfast_rating,
                    (SELECT r.comment FROM ratings r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "breakfast" LIMIT 1) AS breakfast_rating_comment,
                    (SELECT r.rating FROM ratings r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "lunch" LIMIT 1) AS lunch_rating,
                    (SELECT r.comment FROM ratings r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "lunch" LIMIT 1) AS lunch_rating_comment,
                    (SELECT r.rating FROM ratings r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "dinner" LIMIT 1) AS dinner_rating,
                    (SELECT r.comment FROM ratings r
                     WHERE r.membership_id = mp.membership_id AND r.meal_date = mp.plan_date
                       AND r.meal_type = "dinner" LIMIT 1) AS dinner_rating_comment
                 FROM meal_plans mp
                 WHERE mp.membership_id = ? AND mp.plan_date >= ?
                 ORDER BY mp.plan_date DESC'
            );
            $stmt->execute([(int)$mm['id'], $monthStart]);
        } else {
            json_response(['plans' => []]);
        }
        json_response(['plans' => $stmt->fetchAll()]);
    }
    if ($method === 'POST' && $path === '/menus') {
        $u=auth_user(['manager']);$mess=manager_mess((int)$u['id']);require_fields($data,['menu_date']);$stmt=db()->prepare('INSERT INTO menus (mess_id,menu_date,breakfast,lunch,dinner,updated_by) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE breakfast=VALUES(breakfast),lunch=VALUES(lunch),dinner=VALUES(dinner),updated_by=VALUES(updated_by)');$stmt->execute([$mess['id'],$data['menu_date'],$data['breakfast']??'',$data['lunch']??'',$data['dinner']??'',$u['id']]);json_response(['ok'=>true]);
    }
    if ($method === 'POST' && $path === '/menu-templates') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['weekday']);

        $weekday = filter_var($data['weekday'], FILTER_VALIDATE_INT);
        if ($weekday === false || $weekday < 0 || $weekday > 6) {
            json_response(['error' => 'Weekday must be between 0 (Sunday) and 6 (Saturday).'], 422);
        }

        $meals = [];
        foreach (['breakfast', 'lunch', 'dinner'] as $field) {
            $value = trim((string)($data[$field] ?? ''));
            if (strlen($value) > 5000) {
                json_response(['error' => ucfirst($field) . ' must be 5,000 characters or fewer.'], 422);
            }
            $meals[] = $value;
        }

        ensure_weekly_menu_templates_table();
        $stmt = db()->prepare(
            'INSERT INTO weekly_menu_templates
                (mess_id, weekday, breakfast, lunch, dinner, updated_by)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                breakfast = VALUES(breakfast),
                lunch = VALUES(lunch),
                dinner = VALUES(dinner),
                updated_by = VALUES(updated_by)'
        );
        $stmt->execute([$mess['id'], $weekday, $meals[0], $meals[1], $meals[2], $u['id']]);

        json_response(['ok' => true]);
    }
    if ($method === 'GET' && $path === '/menus') {
        $u=auth_user();$mm=active_membership((int)$u['id']);
        if($u['role']==='manager')$mess=manager_mess((int)$u['id']);elseif($mm)$mess=['id'=>$mm['mess_id']];else json_response(['menus'=>[],'weekly_templates'=>[]]);

        ensure_weekly_menu_templates_table();

        $stmt=db()->prepare('SELECT menu_date,breakfast,lunch,dinner FROM menus WHERE mess_id=? ORDER BY menu_date DESC');
        $stmt->execute([$mess['id']]);
        $templateStmt = db()->prepare(
            'SELECT weekday, breakfast, lunch, dinner, updated_at
             FROM weekly_menu_templates
             WHERE mess_id = ?
             ORDER BY weekday ASC'
        );
        $templateStmt->execute([$mess['id']]);

        json_response([
            'menus' => $stmt->fetchAll(),
            'weekly_templates' => $templateStmt->fetchAll()
        ]);
    }
    if ($method === 'GET' && $path === '/cleaning-duties') {
        $u = auth_user();
        $mm = active_membership((int)$u['id']);
        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $whereClause = 'WHERE cd.mess_id = ?';
            $params = [(int)$mess['id']];
        } elseif ($mm) {
            $mess = ['id' => $mm['mess_id']];
            $timezone = new DateTimeZone('Asia/Dhaka');
            $monthStart = (new DateTimeImmutable('first day of this month', $timezone))->format('Y-m-d');
            $nextMonth = (new DateTimeImmutable('first day of next month', $timezone))->format('Y-m-d');
            $whereClause = 'WHERE cd.mess_id = ?
                            AND cd.membership_id = ?
                            AND cd.duty_date >= ?
                            AND cd.duty_date < ?';
            $params = [(int)$mess['id'], (int)$mm['id'], $monthStart, $nextMonth];
        } else {
            json_response(['duties' => []]);
        }

        ensure_mess_location_schema();
        $stmt = db()->prepare(
            'SELECT cd.*, u.full_name,
                    COALESCE(cd.scope_label_snapshot, CASE
                        WHEN cd.scope_type = "mess" THEN "Whole mess"
                        WHEN cd.scope_type = "floor" THEN CONCAT("Floor ", COALESCE(f.name, ""))
                        WHEN f.id IS NULL THEN CONCAT("Block ", COALESCE(b.name, ""))
                        ELSE CONCAT("Floor ", COALESCE(f.name, ""), " · Block ", COALESCE(b.name, ""))
                    END) AS scope_label
             FROM cleaning_duties cd
             LEFT JOIN memberships mm ON mm.id = cd.membership_id
             LEFT JOIN users u ON u.id = mm.user_id
             LEFT JOIN mess_blocks b ON b.id = cd.block_id
             LEFT JOIN mess_floors f ON f.id = cd.floor_id
             ' . $whereClause . '
             ORDER BY cd.duty_date DESC, cd.id DESC'
        );
        $stmt->execute($params);
        json_response(['duties' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && preg_match('#^/cleaning-duties/(\\d+)/complete$#', $path, $m)) {
        $u = auth_user(['student']);
        $mm = active_membership((int)$u['id']);
        if (!$mm) {
            json_response(['error' => 'Join a mess first.'], 409);
        }

        ensure_mess_location_schema();
        $timezone = new DateTimeZone('Asia/Dhaka');
        $monthStart = (new DateTimeImmutable('first day of this month', $timezone))->format('Y-m-d');
        $nextMonth = (new DateTimeImmutable('first day of next month', $timezone))->format('Y-m-d');

        $dutyStmt = db()->prepare(
            'SELECT id, completed_at
             FROM cleaning_duties
             WHERE id = ?
               AND mess_id = ?
               AND membership_id = ?
               AND duty_date >= ?
               AND duty_date < ?
             LIMIT 1'
        );
        $dutyStmt->execute([
            (int)$m[1],
            (int)$mm['mess_id'],
            (int)$mm['id'],
            $monthStart,
            $nextMonth
        ]);
        $duty = $dutyStmt->fetch();
        if (!$duty) {
            json_response(['error' => 'This cleaning duty was not found in your current-month assignments.'], 404);
        }

        if ($duty['completed_at'] === null) {
            db()->prepare(
                'UPDATE cleaning_duties
                 SET completed_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND completed_at IS NULL'
            )->execute([(int)$duty['id']]);
        }

        $completedStmt = db()->prepare(
            'SELECT completed_at FROM cleaning_duties WHERE id = ? LIMIT 1'
        );
        $completedStmt->execute([(int)$duty['id']]);
        json_response([
            'ok' => true,
            'completed_at' => $completedStmt->fetchColumn()
        ]);
    }

    if ($method === 'POST' && $path === '/cleaning-duties') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        ensure_mess_location_schema();
        require_fields($data, ['duty_date', 'duty_name', 'membership_id']);

        $dutyDate = (string)$data['duty_date'];
        $dutyName = trim((string)$data['duty_name']);
        $membershipId = filter_var($data['membership_id'], FILTER_VALIDATE_INT);
        $scopeType = (string)($data['scope_type'] ?? 'mess');
        $blockId = isset($data['block_id']) && $data['block_id'] !== ''
            ? filter_var($data['block_id'], FILTER_VALIDATE_INT) : null;
        $floorId = isset($data['floor_id']) && $data['floor_id'] !== ''
            ? filter_var($data['floor_id'], FILTER_VALIDATE_INT) : null;

        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dutyDate);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $dutyDate) {
            json_response(['error' => 'Invalid duty date.'], 422);
        }
        $todayInDhaka = (new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')))->format('Y-m-d');
        if ($dutyDate < $todayInDhaka) {
            json_response(['error' => 'Cleaning duties cannot be assigned for previous days. Choose today or a future date.'], 422);
        }
        if ($dutyName === '' || mb_strlen($dutyName) > 100) {
            json_response(['error' => 'Duty name must contain 1 to 100 characters.'], 422);
        }
        if ($membershipId === false || $membershipId < 1) {
            json_response(['error' => 'Invalid student membership.'], 422);
        }
        if (!in_array($scopeType, ['mess', 'block', 'floor'], true)) {
            json_response(['error' => 'Invalid cleaning scope.'], 422);
        }
        if ($blockId === false || $floorId === false) {
            json_response(['error' => 'Invalid block or floor selection.'], 422);
        }

        if ($scopeType === 'mess') {
            $blockId = null;
            $floorId = null;
        } else {
            if ($floorId === null || $floorId < 1) {
                json_response(['error' => 'Select a floor for this cleaning duty.'], 422);
            }
            $floorStmt = db()->prepare('SELECT id FROM mess_floors WHERE id = ? AND mess_id = ? LIMIT 1');
            $floorStmt->execute([$floorId, $mess['id']]);
            if (!$floorStmt->fetch()) json_response(['error' => 'Selected floor was not found in your mess.'], 404);

            if ($scopeType === 'floor') {
                $blockId = null;
            } else {
                if ($blockId === null || $blockId < 1) {
                    json_response(['error' => 'Select a block for this cleaning duty.'], 422);
                }
                $blockStmt = db()->prepare(
                    'SELECT id FROM mess_blocks WHERE id = ? AND mess_id = ? AND floor_id = ? LIMIT 1'
                );
                $blockStmt->execute([$blockId, $mess['id'], $floorId]);
                if (!$blockStmt->fetch()) json_response(['error' => 'Selected block does not belong to the selected floor.'], 422);
            }
        }

        $memberStmt = db()->prepare(
            'SELECT id, user_id, block_id, floor_id
             FROM memberships
             WHERE id = ? AND mess_id = ? AND status = "active" LIMIT 1'
        );
        $memberStmt->execute([$membershipId, $mess['id']]);
        $member = $memberStmt->fetch();
        if (!$member) {
            json_response(['error' => 'Selected student is not an active member of your mess.'], 404);
        }
        if ($scopeType === 'block' &&
            ((int)$member['block_id'] !== (int)$blockId || (int)$member['floor_id'] !== (int)$floorId)) {
            json_response(['error' => 'The selected student is not assigned to this block on the selected floor.'], 422);
        }
        if ($scopeType === 'floor' && (int)$member['floor_id'] !== (int)$floorId) {
            json_response(['error' => 'The selected student is not assigned to this floor.'], 422);
        }

        $stmt = db()->prepare(
            'INSERT INTO cleaning_duties
                (mess_id, duty_date, duty_name, membership_id, created_by, scope_type, block_id, floor_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$mess['id'], $dutyDate, $dutyName, $membershipId, $u['id'], $scopeType, $blockId, $floorId]);
        $dutyId = (int)db()->lastInsertId();

        $scopeLabel = 'Whole mess';
        if ($scopeType === 'floor') {
            $scopeStmt = db()->prepare('SELECT name FROM mess_floors WHERE id = ?');
            $scopeStmt->execute([$floorId]);
            $scopeLabel = 'Floor ' . (string)$scopeStmt->fetchColumn();
        } elseif ($scopeType === 'block') {
            $scopeStmt = db()->prepare(
                'SELECT b.name AS block_name, f.name AS floor_name
                 FROM mess_blocks b JOIN mess_floors f ON f.id = b.floor_id
                 WHERE b.id = ?'
            );
            $scopeStmt->execute([$blockId]);
            $area = $scopeStmt->fetch() ?: [];
            $scopeLabel = 'Floor ' . ($area['floor_name'] ?? '') . ' · Block ' . ($area['block_name'] ?? '');
        }

        notify_user(
            (int)$member['user_id'],
            'New cleaning duty assigned',
            $dutyName . ' · ' . $dutyDate . ' · ' . $scopeLabel,
            (int)$mess['id']
        );
        json_response(['id' => $dutyId, 'scope_label' => $scopeLabel, 'ok' => true], 201);
    }

    if ($method === 'PUT' && $path === '/devices/fcm-token') {
        $u = auth_user(['student']);
        $identifier = trim((string)($data['identifier'] ?? $data['token'] ?? ''));
        $identifierType = trim((string)($data['identifier_type'] ?? 'token'));
        $platform = trim((string)($data['platform'] ?? 'android'));
        if (
            $identifier === '' ||
            strlen($identifier) > 4096 ||
            $platform !== 'android' ||
            !in_array($identifierType, ['fid', 'token'], true)
        ) {
            json_response(['error' => 'A valid Android FCM installation identifier is required.'], 422);
        }
        sm_fcm_store_user_token((int)$u['id'], $identifier, $platform, $identifierType);
        json_response(['ok' => true]);
    }

    if ($method === 'DELETE' && $path === '/devices/fcm-token') {
        $u = auth_user(['student']);
        $identifier = trim((string)($data['identifier'] ?? $data['token'] ?? ''));
        $identifierType = trim((string)($data['identifier_type'] ?? 'token'));
        if (
            $identifier === '' ||
            strlen($identifier) > 4096 ||
            !in_array($identifierType, ['fid', 'token'], true)
        ) {
            json_response(['error' => 'A valid FCM installation identifier is required.'], 422);
        }
        sm_fcm_remove_user_token((int)$u['id'], $identifier, $identifierType);
        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/notices') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['title', 'body', 'target_type']);
        $title = trim((string)$data['title']);
        $body = trim((string)$data['body']);
        $targetType = trim((string)$data['target_type']);
        if ($title === '' || mb_strlen($title) > 120 || $body === '' || mb_strlen($body) > 2000) {
            json_response(['error' => 'Title must be 1-120 characters and body 1-2000 characters.'], 422);
        }
        if (!in_array($targetType, ['whole_mess', 'floor', 'block', 'individual_student'], true)) {
            json_response(['error' => 'Invalid notice target type.'], 422);
        }

        $pdo = db();
        $recipientSql = '';
        $recipientParams = [(int)$mess['id']];
        if ($targetType === 'whole_mess') {
            $recipientSql = 'SELECT DISTINCT mm.user_id FROM memberships mm
                WHERE mm.mess_id = ? AND mm.status = "active" ORDER BY mm.user_id';
        } elseif ($targetType === 'floor') {
            require_fields($data, ['floor_id']);
            $floorId = filter_var($data['floor_id'], FILTER_VALIDATE_INT);
            if (!$floorId || $floorId < 1) json_response(['error' => 'Invalid floor.'], 422);
            $targetCheck = $pdo->prepare('SELECT id FROM mess_floors WHERE id = ? AND mess_id = ?');
            $targetCheck->execute([$floorId, (int)$mess['id']]);
            if (!$targetCheck->fetch()) json_response(['error' => 'Floor not found in the selected mess.'], 404);
            $recipientSql = 'SELECT DISTINCT mm.user_id FROM memberships mm
                WHERE mm.mess_id = ? AND mm.status = "active" AND mm.floor_id = ? ORDER BY mm.user_id';
            $recipientParams[] = $floorId;
        } elseif ($targetType === 'block') {
            require_fields($data, ['block_id']);
            $blockId = filter_var($data['block_id'], FILTER_VALIDATE_INT);
            if (!$blockId || $blockId < 1) json_response(['error' => 'Invalid block.'], 422);
            $targetCheck = $pdo->prepare('SELECT id FROM mess_blocks WHERE id = ? AND mess_id = ?');
            $targetCheck->execute([$blockId, (int)$mess['id']]);
            if (!$targetCheck->fetch()) json_response(['error' => 'Block not found in the selected mess.'], 404);
            $recipientSql = 'SELECT DISTINCT mm.user_id FROM memberships mm
                WHERE mm.mess_id = ? AND mm.status = "active" AND mm.block_id = ? ORDER BY mm.user_id';
            $recipientParams[] = $blockId;
        } else {
            require_fields($data, ['student_id']);
            $studentId = filter_var($data['student_id'], FILTER_VALIDATE_INT);
            if (!$studentId || $studentId < 1) json_response(['error' => 'Invalid student.'], 422);
            $recipientSql = 'SELECT DISTINCT mm.user_id FROM memberships mm
                WHERE mm.mess_id = ? AND mm.status = "active" AND mm.user_id = ? AND EXISTS (
                    SELECT 1 FROM users su WHERE su.id = mm.user_id AND su.role = "student"
                ) ORDER BY mm.user_id';
            $recipientParams[] = $studentId;
        }

        $recipientStmt = $pdo->prepare($recipientSql);
        $recipientStmt->execute($recipientParams);
        $recipientIds = array_map('intval', $recipientStmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$recipientIds) {
            json_response(['error' => 'No active students match this notice target.'], 409);
        }

        // Persist the in-app notice fan-out first. Push delivery is deliberately
        // outside the transaction and cannot roll back these saved notifications.
        ensure_notifications_mess_scope_schema();
        $pdo->beginTransaction();
        try {
            $insertNotice = $pdo->prepare(
                'INSERT INTO notifications (user_id, mess_id, title, body) VALUES (?, ?, ?, ?)'
            );
            foreach ($recipientIds as $recipientId) {
                $insertNotice->execute([$recipientId, (int)$mess['id'], $title, $body]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        $pushSent = 0;
        $pushFailed = 0;
        $pushRegisteredDeviceCount = 0;
        $pushMissingDeviceCount = 0;
        foreach ($recipientIds as $recipientId) {
            try {
                $delivery = sm_fcm_send_to_user($recipientId, $title, $body, [
                    'type' => 'notice',
                    'mess_id' => (string)$mess['id']
                ]);
                $registeredDevices = (int)($delivery['registered'] ?? 0);
                $pushRegisteredDeviceCount += $registeredDevices;
                if ($registeredDevices === 0) {
                    $pushMissingDeviceCount++;
                }
                $pushSent += (int)$delivery['sent'];
                $pushFailed += (int)$delivery['failed'];
            } catch (Throwable $error) {
                $pushFailed++;
                error_log('FCM notice delivery failed for recipient ' . $recipientId . ': ' . $error->getMessage());
            }
        }

        json_response([
            'ok' => true,
            'recipients_count' => count($recipientIds),
            'push_registered_device_count' => $pushRegisteredDeviceCount,
            'push_missing_device_count' => $pushMissingDeviceCount,
            'push_sent_count' => $pushSent,
            'push_failed_count' => $pushFailed
        ], 201);
    }

    if ($method === 'GET' && $path === '/notifications') {
        $u = auth_user();
        ensure_notifications_mess_scope_schema();

        if ($u['role'] === 'student') {
            // Database-generated timestamps are stored in UTC; filter by the
            // current calendar month in Bangladesh time.
            $dhakaTimezone = new DateTimeZone('Asia/Dhaka');
            $utcTimezone = new DateTimeZone('UTC');
            $monthStartUtc = (new DateTimeImmutable('first day of this month 00:00:00', $dhakaTimezone))
                ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');
            $nextMonthUtc = (new DateTimeImmutable('first day of next month 00:00:00', $dhakaTimezone))
                ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');

            $stmt = db()->prepare(
                'SELECT id, title, body, read_at,
                        DATE_FORMAT(created_at, \'%Y-%m-%dT%H:%i:%sZ\') AS created_at
                 FROM notifications
                 WHERE user_id = ?
                   AND created_at >= ?
                   AND created_at < ?
                 ORDER BY created_at DESC, id DESC
                 LIMIT 100'
            );
            $stmt->execute([(int)$u['id'], $monthStartUtc, $nextMonthUtc]);
        } else {
            $mess = manager_mess((int)$u['id']);
            $stmt = db()->prepare(
                'SELECT id, title, body, read_at,
                        DATE_FORMAT(created_at, \'%Y-%m-%dT%H:%i:%sZ\') AS created_at
                 FROM notifications
                 WHERE user_id = ? AND mess_id = ?
                 ORDER BY created_at DESC, id DESC
                 LIMIT 100'
            );
            $stmt->execute([(int)$u['id'], (int)$mess['id']]);
        }

        json_response(['notifications' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && preg_match('#^/notifications/(\\d+)/read$#', $path, $m)) {
        $u = auth_user();
        $notificationId = (int)$m[1];
        ensure_notifications_mess_scope_schema();

        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $check = db()->prepare(
                'SELECT id FROM notifications
                 WHERE id = ? AND user_id = ? AND mess_id = ? LIMIT 1'
            );
            $check->execute([$notificationId, (int)$u['id'], (int)$mess['id']]);
            if (!$check->fetch()) json_response(['error' => 'Notification not found in the selected mess'], 404);
            db()->prepare(
                'UPDATE notifications SET read_at = COALESCE(read_at, NOW())
                 WHERE id = ? AND user_id = ? AND mess_id = ?'
            )->execute([$notificationId, (int)$u['id'], (int)$mess['id']]);
        } else {
            $check = db()->prepare(
                'SELECT id FROM notifications WHERE id = ? AND user_id = ? LIMIT 1'
            );
            $check->execute([$notificationId, (int)$u['id']]);
            if (!$check->fetch()) json_response(['error' => 'Notification not found'], 404);
            db()->prepare(
                'UPDATE notifications SET read_at = COALESCE(read_at, NOW())
                 WHERE id = ? AND user_id = ?'
            )->execute([$notificationId, (int)$u['id']]);
        }

        json_response(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/issues') {
        $u = auth_user(['manager', 'student']);

        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $scopeSql = 'i.mess_id = ?';
            $scopeValues = [(int)$mess['id']];
        } else {
            $membership = active_membership((int)$u['id']);
            if (!$membership) {
                json_response(['issues' => []]);
            }

            // Issue timestamps are stored in UTC. Use Bangladesh calendar-month
            // boundaries so reports from the current local month are included.
            $dhakaTimezone = new DateTimeZone('Asia/Dhaka');
            $utcTimezone = new DateTimeZone('UTC');
            $monthStartUtc = (new DateTimeImmutable('first day of this month 00:00:00', $dhakaTimezone))
                ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');
            $nextMonthUtc = (new DateTimeImmutable('first day of next month 00:00:00', $dhakaTimezone))
                ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');

            $scopeSql = 'i.membership_id = ? AND i.created_at >= ? AND i.created_at < ?';
            $scopeValues = [(int)$membership['id'], $monthStartUtc, $nextMonthUtc];
        }

        $stmt = db()->prepare(
            'SELECT
                i.id,
                i.topic,
                i.message,
                i.status,
                i.created_at,
                student.full_name,
                student.login_id,
                (
                    SELECT ir.reply
                    FROM issue_replies ir
                    WHERE ir.issue_id = i.id
                    ORDER BY ir.created_at DESC, ir.id DESC
                    LIMIT 1
                ) AS manager_reply
             FROM issues i
             JOIN memberships mm ON mm.id = i.membership_id
             JOIN users student ON student.id = mm.user_id
             WHERE ' . $scopeSql . '
             ORDER BY i.created_at DESC, i.id DESC'
        );
        $stmt->execute($scopeValues);

        json_response(['issues' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/issues') {
        $u=auth_user(['student']);$mm=active_membership((int)$u['id']);if(!$mm)json_response(['error'=>'Join a mess first'],409);require_fields($data,['topic','message']);$stmt=db()->prepare('INSERT INTO issues (mess_id,membership_id,topic,message) VALUES (?,?,?,?)');$stmt->execute([$mm['mess_id'],$mm['id'],$data['topic'],$data['message']]);json_response(['id'=>(int)db()->lastInsertId(),'status'=>'Open'],201);
    }
    if ($method === 'POST' && preg_match('#^/issues/(\d+)/reply$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['reply']);
        $stmt = db()->prepare(
            'SELECT i.id, i.membership_id, mm.user_id
             FROM issues i
             JOIN messes me ON me.id = i.mess_id
             JOIN memberships mm ON mm.id = i.membership_id
             WHERE i.id = ? AND me.manager_id = ? AND i.mess_id = ?'
        );
        $stmt->execute([(int)$m[1], (int)$u['id'], (int)$mess['id']]);
        $issue = $stmt->fetch();
        if (!$issue) json_response(['error' => 'Issue not found in the selected mess'], 404);
        db()->prepare('INSERT INTO issue_replies (issue_id, manager_id, reply) VALUES (?, ?, ?)')
            ->execute([$issue['id'], $u['id'], $data['reply']]);
        db()->prepare('UPDATE issues SET status = "Replied" WHERE id = ?')->execute([$issue['id']]);
        notify_user((int)$issue['user_id'], 'Manager replied to your report', $data['reply'], (int)$mess['id']);
        json_response(['ok' => true]);
    }

    // Manager dashboard read endpoints for meal serving and gate activity.
    if ($method === 'GET' && $path === '/meal-records') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        $stmt = db()->prepare(
            'SELECT id, meal_date, meal_type, planned_count, actual_count, recorded_by, created_at
             FROM meal_records
             WHERE mess_id = ?
             ORDER BY meal_date DESC, FIELD(meal_type, "breakfast", "lunch", "dinner"), id DESC'
        );
        $stmt->execute([(int)$mess['id']]);

        json_response(['records' => $stmt->fetchAll()]);
    }

    // Guards can load only active residents in an explicitly selected assigned mess.
    if ($method === 'GET' && $path === '/guard/messes') {
        $u = auth_user(['guard']);
        $stmt = db()->prepare(
            'SELECT DISTINCT m.id AS mess_id, m.name AS mess_name, m.mess_code
             FROM mess_staff ms
             JOIN messes m ON m.id = ms.mess_id
             WHERE ms.user_id = ? AND ms.staff_role = "guard"
             ORDER BY m.name ASC, m.id ASC'
        );
        $stmt->execute([(int)$u['id']]);
        json_response(['messes' => $stmt->fetchAll()]);
    }

    if ($method === 'GET' && $path === '/guard/members') {
        $u = auth_user(['guard']);
        $messId = guard_assigned_mess_id((int)$u['id'], $_GET['mess_id'] ?? null);

        $membersStmt = db()->prepare(
            'SELECT mm.id AS membership_id, u.full_name, u.login_id, mm.room_label
             FROM memberships mm
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ? AND mm.status = "active"
             ORDER BY u.full_name ASC, mm.id ASC'
        );
        $membersStmt->execute([$messId]);
        json_response(['members' => $membersStmt->fetchAll()]);
    }

    if ($method === 'GET' && $path === '/gate-events') {
        $u = auth_user(['manager', 'student', 'guard']);

        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $whereClause = 'er.mess_id = ?';
            $whereValues = [(int)$mess['id']];
        } elseif ($u['role'] === 'guard') {
            $guardMessId = guard_assigned_mess_id((int)$u['id'], $_GET['mess_id'] ?? null);
            // A guard may view gate activity only for an explicitly selected assigned mess.
            $whereClause = 'er.mess_id = ?';
            $whereValues = [$guardMessId];
        } else {
            $membership = active_membership((int)$u['id']);
            if (!$membership) {
                json_response(['records' => []]);
            }

            // Movement timestamps are stored in UTC. Filter using Bangladesh
            // calendar-month boundaries for the student history page.
            $dhakaTimezone = new DateTimeZone('Asia/Dhaka');
            $utcTimezone = new DateTimeZone('UTC');
            $monthStartUtc = (new DateTimeImmutable('first day of this month 00:00:00', $dhakaTimezone))
                ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');
            $nextMonthUtc = (new DateTimeImmutable('first day of next month 00:00:00', $dhakaTimezone))
                ->setTimezone($utcTimezone)->format('Y-m-d H:i:s');

            $whereClause = 'er.membership_id = ? AND er.occurred_at >= ? AND er.occurred_at < ?';
            $whereValues = [(int)$membership['id'], $monthStartUtc, $nextMonthUtc];
        }

        $stmt = db()->prepare(
            'SELECT
                er.id,
                er.membership_id,
                er.event_type,
                er.occurred_at,
                er.corrected_at,
                student.full_name AS student_name,
                guard.full_name AS guard_name
             FROM entry_exit_records er
             JOIN memberships mm ON mm.id = er.membership_id
             LEFT JOIN users student ON student.id = mm.user_id
             LEFT JOIN users guard ON guard.id = er.recorded_by
             WHERE ' . $whereClause . '
             ORDER BY er.occurred_at DESC, er.id DESC'
        );
        $stmt->execute($whereValues);

        json_response(['records' => $stmt->fetchAll()]);
    }

    if ($method === 'GET' && $path === '/gate-events/audit') {
        $u = auth_user(['manager']);

        $mess = manager_mess((int)$u['id']);
        $stmt = db()->prepare(
            'SELECT
                al.id,
                al.created_at,
                al.old_value,
                al.new_value,
                al.reason,
                actor.full_name AS actor_name,
                student.full_name AS student_name
             FROM audit_logs al
             JOIN entry_exit_records er
                ON er.id = al.entity_id
                AND al.entity_type = "entry_exit_record"
                AND al.action = "correct"
             JOIN messes me
                ON me.id = er.mess_id
                AND me.manager_id = ?
             LEFT JOIN memberships mm ON mm.id = er.membership_id
             LEFT JOIN users student ON student.id = mm.user_id
             LEFT JOIN users actor ON actor.id = al.actor_id
             WHERE al.entity_type = "entry_exit_record"
               AND al.action = "correct"
               AND er.mess_id = ?
             ORDER BY al.created_at DESC, al.id DESC'
        );
        $stmt->execute([(int)$u['id'], (int)$mess['id']]);

        json_response(['audit_logs' => $stmt->fetchAll()]);
    }

    // Phase 2: guards can write only to an assigned, explicitly selected mess.
    if ($method === 'POST' && $path === '/gate-events') {
        $u = auth_user(['guard']);
        require_fields($data, ['membership_id', 'event_type']);
        if (!in_array($data['event_type'], ['ENTRY', 'EXIT'], true)) {
            json_response(['error' => 'event_type must be ENTRY or EXIT'], 422);
        }

        $messId = guard_assigned_mess_id((int)$u['id'], $data['mess_id'] ?? null);
        $membershipStmt = db()->prepare(
            'SELECT id, mess_id FROM memberships
             WHERE id = ? AND status = "active" AND mess_id = ?
             LIMIT 1'
        );
        $membershipStmt->execute([(int)$data['membership_id'], $messId]);
        $membership = $membershipStmt->fetch();
        if (!$membership) {
            json_response(['error' => 'Active member not found in the selected mess.'], 404);
        }

        $insert = db()->prepare(
            'INSERT INTO entry_exit_records (mess_id, membership_id, event_type, recorded_by)
             VALUES (?, ?, ?, ?)'
        );
        $insert->execute([
            $messId,
            (int)$data['membership_id'],
            $data['event_type'],
            (int)$u['id']
        ]);
        json_response([
            'id' => (int)db()->lastInsertId(),
            'server_time' => gmdate('Y-m-d\\TH:i:s\\Z')
        ], 201);
    }
    if ($method === 'POST' && preg_match('#^/gate-events/(\d+)/correct$#', $path, $m)) {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);
        require_fields($data, ['event_type', 'reason']);
        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT er.* FROM entry_exit_records er
             JOIN messes me ON me.id = er.mess_id
             WHERE er.id = ? AND me.manager_id = ? AND er.mess_id = ?'
        );
        $stmt->execute([(int)$m[1], (int)$u['id'], (int)$mess['id']]);
        $old = $stmt->fetch();
        if (!$old) json_response(['error' => 'Record not found in the selected mess'], 404);
        if (!in_array($data['event_type'], ['ENTRY', 'EXIT'], true)) {
            json_response(['error' => 'Invalid event type'], 422);
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE entry_exit_records SET event_type = ?, corrected_at = NOW() WHERE id = ?')
            ->execute([$data['event_type'], $old['id']]);
        $pdo->prepare(
            'INSERT INTO audit_logs (actor_id, entity_type, entity_id, action, old_value, new_value, reason)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $u['id'], 'entry_exit_record', $old['id'], 'correct',
            json_encode($old), json_encode(['event_type' => $data['event_type']]), $data['reason']
        ]);
        $pdo->commit();
        json_response(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/reports') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        // Monthly expense report
        $stmt = db()->prepare(
            'SELECT bill_month, SUM(amount) AS total
            FROM expenses
            WHERE mess_id = ?
            GROUP BY bill_month
            ORDER BY bill_month DESC'
        );

        $stmt->execute([$mess['id']]);
        $expenses = $stmt->fetchAll();

        // Student meal ratings and comments from the last 30 Bangladesh calendar dates.
        $ratingToday = new DateTimeImmutable('today', new DateTimeZone('Asia/Dhaka'));
        $ratingStartDate = $ratingToday->modify('-29 days')->format('Y-m-d');
        $ratingEndDate = $ratingToday->format('Y-m-d');

        $ratingStmt = db()->prepare(
            'SELECT
                r.id,
                r.meal_date,
                r.meal_type,
                r.rating,
                r.comment,
                r.created_at,
                u.full_name AS student_name
            FROM ratings r
            JOIN memberships mm ON mm.id = r.membership_id
            JOIN users u ON u.id = mm.user_id
            WHERE mm.mess_id = ?
              AND r.meal_date BETWEEN ? AND ?
            ORDER BY r.meal_date DESC, r.created_at DESC'
        );

        $ratingStmt->execute([$mess['id'], $ratingStartDate, $ratingEndDate]);
        $ratings = $ratingStmt->fetchAll();

        json_response([
            'expenses' => $expenses,
            'ratings' => $ratings
        ]);
    }

    json_response(['error'=>'Route not found','method'=>$method,'path'=>$path],404);
} catch (PDOException $e) {
    $sqlState = $e->errorInfo[0] ?? (string)$e->getCode();
    $driverCode = $e->errorInfo[1] ?? $e->getCode();
    error_log(sprintf(
        '[SmartMess API] PDOException on %s %s (SQLSTATE %s, driver code %s) at %s:%d: %s',
        $method,
        $path,
        (string)$sqlState,
        (string)$driverCode,
        $e->getFile(),
        $e->getLine(),
        $e->getMessage()
    ));
    // Keep database details in Railway logs, never in the public API response.
    json_response(['error'=>'Database error'],500);
} catch (Throwable $e) {
    if (getenv('APP_DEBUG') === 'true') json_response(['error'=>'Server error','detail'=>$e->getMessage()],500);
    json_response(['error'=>'Server error'],500);
}
