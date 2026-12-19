<?php
declare(strict_types=1);

/**
 * Repair the imported SmartMess Showcase mess location hierarchy.
 *
 * CLI only. Dry-run is the default. No schema changes are performed.
 * The script only targets mess ID 5 / SM-SHOW-2026.
 *
 * It restores the 3 floors, 6 blocks and 35 membership assignments from the
 * original synthetic dataset; scopes existing cleaning duties by the assigned
 * student's location; and adds clearly-labelled demo floor/block expenses.
 * Existing 16 utility bills and their shares are verified but never modified.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

$options = [
    'mode' => 'dry-run',
    'file' => null,
    'mess-id' => 5,
    'manager-login' => null,
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $options['mode'] = 'apply';
    } elseif ($arg === '--dry-run') {
        $options['mode'] = 'dry-run';
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage:\n";
        echo "php backend/scripts/repair_showcase_locations.php --file=/path/to/smartmess_showcase_dataset.json [--mess-id=5] [--manager-login=LOGIN] [--dry-run|--apply]\n\n";
        echo "--dry-run is the default and writes nothing.\n";
        echo "--apply requires typing APPLY SHOWCASE LOCATION REPAIR.\n";
        exit(0);
    } elseif (str_starts_with($arg, '--file=')) {
        $options['file'] = substr($arg, 7);
    } elseif (str_starts_with($arg, '--mess-id=')) {
        $options['mess-id'] = (int)substr($arg, 10);
    } elseif (str_starts_with($arg, '--manager-login=')) {
        $options['manager-login'] = substr($arg, 16);
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        exit(2);
    }
}

function promptValue(string $label, string $default = ''): string {
    fwrite(STDOUT, $label . ($default !== '' ? " [{$default}]" : '') . ': ');
    $value = trim((string)fgets(STDIN));
    return $value !== '' ? $value : $default;
}

function promptSecret(string $label): string {
    fwrite(STDOUT, $label . ': ');
    if (function_exists('shell_exec')) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    $value = rtrim((string)fgets(STDIN), "\r\n");
    if (function_exists('shell_exec')) {
        @shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, "\n");
    }
    return $value;
}

function cents(mixed $amount): int {
    if (!is_numeric($amount)) {
        throw new RuntimeException('Encountered a non-numeric money value.');
    }
    return (int)round((float)$amount * 100);
}

function money(int $amountCents): string {
    return number_format($amountCents / 100, 2, '.', '');
}

function compositeKey(string ...$parts): string {
    return implode("\x1F", $parts);
}

function uniqueRefMap(array $rows, string $label): array {
    $map = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row) || empty($row['ref']) || isset($map[$row['ref']])) {
            throw new RuntimeException("Missing or duplicate reference in {$label} row {$index}.");
        }
        $map[(string)$row['ref']] = $row;
    }
    return $map;
}

function validateDataset(array $dataset): array {
    if (($dataset['metadata']['synthetic_data'] ?? false) !== true) {
        throw new RuntimeException('Dataset is not marked as synthetic.');
    }
    if (($dataset['mess']['mess_code'] ?? '') !== 'SM-SHOW-2026') {
        throw new RuntimeException('Unexpected showcase mess code.');
    }

    foreach (['floors', 'blocks', 'students', 'expenses', 'cleaning_duties'] as $field) {
        if (!isset($dataset[$field]) || !is_array($dataset[$field])) {
            throw new RuntimeException("Dataset field '{$field}' is missing or invalid.");
        }
    }

    if (count($dataset['floors']) !== 3 || count($dataset['blocks']) !== 6 ||
        count($dataset['students']) !== 35 || count($dataset['expenses']) !== 16 ||
        count($dataset['cleaning_duties']) !== 55) {
        throw new RuntimeException('Unexpected showcase dataset counts; expected 3 floors, 6 blocks, 35 students, 16 utility bills and 55 cleaning duties.');
    }

    $floors = uniqueRefMap($dataset['floors'], 'floors');
    $blocks = uniqueRefMap($dataset['blocks'], 'blocks');
    $studentsByRef = uniqueRefMap($dataset['students'], 'students');

    $floorNames = [];
    foreach ($floors as $ref => $floor) {
        $name = trim((string)($floor['name'] ?? ''));
        if ($name === '' || isset($floorNames[$name])) {
            throw new RuntimeException('Floor names must be non-empty and unique.');
        }
        $floorNames[$name] = $ref;
    }

    $blockNames = [];
    foreach ($blocks as $ref => $block) {
        $floorRef = (string)($block['floor_ref'] ?? '');
        $name = trim((string)($block['name'] ?? ''));
        if (!isset($floors[$floorRef]) || $name === '') {
            throw new RuntimeException("Invalid parent floor or name for block {$ref}.");
        }
        $key = compositeKey($floorRef, $name);
        if (isset($blockNames[$key])) {
            throw new RuntimeException("Duplicate block name within floor for {$ref}.");
        }
        $blockNames[$key] = $ref;
    }

    $membershipRefs = [];
    $studentByMembershipRef = [];
    foreach ($studentsByRef as $studentRef => $student) {
        if (($student['role'] ?? '') !== 'student' ||
            empty($student['login_id']) ||
            empty($student['membership']['ref']) ||
            empty($student['membership']['floor_ref']) ||
            empty($student['membership']['block_ref'])) {
            throw new RuntimeException("Student {$studentRef} has incomplete membership/location data.");
        }
        $membership = $student['membership'];
        if (!isset($floors[$membership['floor_ref']]) ||
            !isset($blocks[$membership['block_ref']])) {
            throw new RuntimeException("Student {$studentRef} references an unknown floor or block.");
        }
        if ($blocks[$membership['block_ref']]['floor_ref'] !== $membership['floor_ref']) {
            throw new RuntimeException("Student {$studentRef} block does not belong to the referenced floor.");
        }
        if (isset($membershipRefs[$membership['ref']])) {
            throw new RuntimeException('Duplicate membership reference in student dataset.');
        }
        $membershipRefs[$membership['ref']] = true;
        $studentByMembershipRef[$membership['ref']] = $student;
    }

    $dutyScopeByName = [
        'Staircase cleaning' => 'floor',
        'Washroom inspection' => 'block',
        'Common room cleaning' => 'block',
        'Garbage disposal' => 'block',
        'Kitchen and dining area' => 'mess',
    ];
    $scopeCounts = ['mess' => 0, 'floor' => 0, 'block' => 0];
    foreach ($dataset['cleaning_duties'] as $index => $duty) {
        if (empty($duty['membership_ref']) ||
            !isset($studentByMembershipRef[$duty['membership_ref']])) {
            throw new RuntimeException("Cleaning duty row {$index} has no valid assigned student.");
        }
        $name = (string)($duty['duty_name'] ?? '');
        if (!isset($dutyScopeByName[$name])) {
            throw new RuntimeException("Unrecognized cleaning duty type '{$name}'.");
        }
        $scopeCounts[$dutyScopeByName[$name]]++;
    }
    if ($scopeCounts !== ['mess' => 6, 'floor' => 14, 'block' => 35]) {
        throw new RuntimeException('Unexpected cleaning-duty category counts; refusing to apply an unreviewed distribution.');
    }

    foreach ($dataset['expenses'] as $expense) {
        if (($expense['scope_type'] ?? '') !== 'mess' ||
            !empty($expense['floor_ref']) || !empty($expense['block_ref'])) {
            throw new RuntimeException('The original 16 utility bills are expected to remain whole-mess expenses.');
        }
    }

    return [
        'floors' => $floors,
        'blocks' => $blocks,
        'students' => $studentsByRef,
        'student_by_membership_ref' => $studentByMembershipRef,
        'duty_scope_by_name' => $dutyScopeByName,
        'duty_scope_counts' => $scopeCounts,
    ];
}

function schemaPreflight(PDO $pdo): void {
    $required = [
        'users' => ['id', 'role', 'email', 'login_id'],
        'messes' => ['id', 'manager_id', 'mess_code'],
        'mess_location_migrations' => ['mess_id', 'version'],
        'mess_floors' => ['id', 'mess_id', 'name'],
        'mess_blocks' => ['id', 'mess_id', 'floor_id', 'name'],
        'memberships' => ['id', 'mess_id', 'user_id', 'status', 'floor_id', 'block_id'],
        'expenses' => ['id', 'mess_id', 'expense_type', 'amount', 'bill_month', 'created_by', 'scope_type', 'block_id', 'floor_id', 'scope_label_snapshot', 'created_at'],
        'expense_shares' => ['id', 'expense_id', 'membership_id', 'share_amount'],
        'cleaning_duties' => ['id', 'mess_id', 'duty_date', 'duty_name', 'membership_id', 'scope_type', 'block_id', 'floor_id', 'scope_label_snapshot'],
    ];

    $engineQuery = $pdo->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $columnQuery = $pdo->prepare(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );

    foreach ($required as $table => $columns) {
        $engineQuery->execute([$table]);
        $engine = $engineQuery->fetchColumn();
        if (!$engine || strtoupper((string)$engine) !== 'INNODB') {
            throw new RuntimeException("Required table {$table} is missing or is not InnoDB.");
        }
        $columnQuery->execute([$table]);
        $available = array_fill_keys($columnQuery->fetchAll(PDO::FETCH_COLUMN), true);
        $missing = array_values(array_filter(
            $columns,
            static fn(string $column): bool => !isset($available[$column])
        ));
        if ($missing) {
            throw new RuntimeException("Table {$table} is missing columns: " . implode(', ', $missing));
        }
    }
}

function dutyTarget(string $dutyName, array $memberLocation, array $floorNameByRef, array $blockNameByRef): array {
    $scopeMap = [
        'Staircase cleaning' => 'floor',
        'Washroom inspection' => 'block',
        'Common room cleaning' => 'block',
        'Garbage disposal' => 'block',
        'Kitchen and dining area' => 'mess',
    ];
    $scope = $scopeMap[$dutyName] ?? null;
    if ($scope === null) {
        throw new RuntimeException("No location-scope rule exists for duty '{$dutyName}'.");
    }
    if ($scope === 'mess') {
        return ['scope_type' => 'mess', 'floor_id' => null, 'block_id' => null, 'label' => 'Whole mess'];
    }

    $floorRef = (string)$memberLocation['floor_ref'];
    $blockRef = (string)$memberLocation['block_ref'];
    if (!isset($floorNameByRef[$floorRef], $blockNameByRef[$blockRef])) {
        throw new RuntimeException('Cannot resolve a cleaning duty location from its assigned student.');
    }
    if ($scope === 'floor') {
        return [
            'scope_type' => 'floor',
            'floor_id' => $memberLocation['floor_id'],
            'block_id' => null,
            'label' => 'Floor ' . $floorNameByRef[$floorRef],
        ];
    }
    return [
        'scope_type' => 'block',
        'floor_id' => $memberLocation['floor_id'],
        'block_id' => $memberLocation['block_id'],
        'label' => 'Floor ' . $floorNameByRef[$floorRef] . ' · ' . $blockNameByRef[$blockRef],
    ];
}

function validateShareRows(PDO $pdo, int $expenseId, array $expectedMemberIds, int $expectedShareCents): void {
    $stmt = $pdo->prepare(
        'SELECT membership_id, share_amount FROM expense_shares WHERE expense_id = ? ORDER BY membership_id'
    );
    $stmt->execute([$expenseId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $actual = [];
    foreach ($rows as $row) {
        $memberId = (int)$row['membership_id'];
        if (isset($actual[$memberId])) {
            throw new RuntimeException("Duplicate share row for expense {$expenseId}.");
        }
        $actual[$memberId] = cents($row['share_amount']);
    }
    $expected = [];
    foreach ($expectedMemberIds as $memberId) {
        $expected[(int)$memberId] = $expectedShareCents;
    }
    ksort($actual);
    ksort($expected);
    if ($actual !== $expected) {
        throw new RuntimeException("Existing location expense {$expenseId} has unexpected member shares.");
    }
}

function loadRepairPlan(PDO $pdo, array $dataset, array $index, int $messId, string $managerLogin): array {
    schemaPreflight($pdo);

    $messQuery = $pdo->prepare(
        'SELECT m.id, m.manager_id, m.mess_code, u.login_id AS manager_login, u.role AS manager_role
         FROM messes m JOIN users u ON u.id = m.manager_id
         WHERE m.id = ? LIMIT 1'
    );
    $messQuery->execute([$messId]);
    $mess = $messQuery->fetch(PDO::FETCH_ASSOC);
    if (!$mess || $mess['mess_code'] !== 'SM-SHOW-2026') {
        throw new RuntimeException("Mess ID {$messId} is not the expected SmartMess Showcase Mess.");
    }
    if ($mess['manager_role'] !== 'manager' || $mess['manager_login'] !== $managerLogin) {
        throw new RuntimeException('The supplied manager Login ID does not own the showcase mess.');
    }

    $migrationQuery = $pdo->prepare(
        'SELECT COUNT(*) FROM mess_location_migrations WHERE mess_id = ? AND version = ?'
    );
    $migrationQuery->execute([$messId, 'reset-old-floor-block-setup-v1']);
    if ((int)$migrationQuery->fetchColumn() !== 1) {
        throw new RuntimeException('Expected one-time location reset migration record was not found; refusing to repair an unknown state.');
    }

    $floorRowsQuery = $pdo->prepare('SELECT id, name FROM mess_floors WHERE mess_id = ? ORDER BY id');
    $floorRowsQuery->execute([$messId]);
    $floorRows = $floorRowsQuery->fetchAll(PDO::FETCH_ASSOC);
    if (count($floorRows) !== 0 && count($floorRows) !== count($index['floors'])) {
        throw new RuntimeException('Showcase mess has a partial or unexpected floor set; manual review is required.');
    }

    $floorIdByRef = [];
    $floorNameToId = [];
    foreach ($floorRows as $row) {
        $name = (string)$row['name'];
        $ref = null;
        foreach ($index['floors'] as $candidateRef => $candidate) {
            if ($candidate['name'] === $name) {
                $ref = $candidateRef;
                break;
            }
        }
        if ($ref === null || isset($floorIdByRef[$ref])) {
            throw new RuntimeException("Unexpected or duplicate showcase floor '{$name}'.");
        }
        $floorIdByRef[$ref] = (int)$row['id'];
        $floorNameToId[$name] = (int)$row['id'];
    }

    $blockRowsQuery = $pdo->prepare(
        'SELECT b.id, b.name, b.floor_id, f.name AS floor_name
         FROM mess_blocks b
         JOIN mess_floors f ON f.id = b.floor_id
         WHERE b.mess_id = ?
         ORDER BY b.id'
    );
    $blockRowsQuery->execute([$messId]);
    $blockRows = $blockRowsQuery->fetchAll(PDO::FETCH_ASSOC);
    if (count($blockRows) !== 0 && count($blockRows) !== count($index['blocks'])) {
        throw new RuntimeException('Showcase mess has a partial or unexpected block set; manual review is required.');
    }
    if ($blockRows && count($floorIdByRef) !== count($index['floors'])) {
        throw new RuntimeException('Blocks exist but the expected floor set is incomplete.');
    }

    $blockIdByRef = [];
    foreach ($blockRows as $row) {
        $floorRef = null;
        foreach ($index['floors'] as $candidateRef => $candidate) {
            if ($candidate['name'] === $row['floor_name']) {
                $floorRef = $candidateRef;
                break;
            }
        }
        if ($floorRef === null) {
            throw new RuntimeException('A showcase block points to an unexpected floor.');
        }
        $key = compositeKey($floorRef, (string)$row['name']);
        $blockRef = null;
        foreach ($index['blocks'] as $candidateRef => $candidate) {
            if (compositeKey((string)$candidate['floor_ref'], (string)$candidate['name']) === $key) {
                $blockRef = $candidateRef;
                break;
            }
        }
        if ($blockRef === null || isset($blockIdByRef[$blockRef])) {
            throw new RuntimeException("Unexpected or duplicate showcase block '{$row['name']}'.");
        }
        $blockIdByRef[$blockRef] = (int)$row['id'];
    }

    $memberByRef = [];
    $memberByLogin = [];
    $members = [];
    $memberQuery = $pdo->prepare(
        'SELECT u.id AS user_id, u.role, u.email, mm.id AS membership_id,
                mm.status, mm.floor_id, mm.block_id
         FROM users u
         LEFT JOIN memberships mm ON mm.user_id = u.id AND mm.mess_id = ?
         WHERE u.login_id = ?'
    );

    foreach ($index['students'] as $studentRef => $student) {
        $memberQuery->execute([$messId, $student['login_id']]);
        $matches = $memberQuery->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches) !== 1) {
            throw new RuntimeException("Expected exactly one user/membership row for Login ID {$student['login_id']}.");
        }
        $row = $matches[0];
        if ($row['role'] !== 'student' || $row['email'] !== $student['email'] ||
            $row['membership_id'] === null || $row['status'] !== 'active') {
            throw new RuntimeException("Student identity or active membership mismatch for {$student['login_id']}.");
        }

        $memberId = (int)$row['membership_id'];
        $membershipRef = (string)$student['membership']['ref'];
        $floorRef = (string)$student['membership']['floor_ref'];
        $blockRef = (string)$student['membership']['block_ref'];
        $expectedFloorId = $floorIdByRef[$floorRef] ?? null;
        $expectedBlockId = $blockIdByRef[$blockRef] ?? null;

        if ($row['floor_id'] !== null &&
            ($expectedFloorId === null || (int)$row['floor_id'] !== $expectedFloorId)) {
            throw new RuntimeException("Existing floor assignment conflicts with source data for {$student['login_id']}.");
        }
        if ($row['block_id'] !== null &&
            ($expectedBlockId === null || (int)$row['block_id'] !== $expectedBlockId)) {
            throw new RuntimeException("Existing block assignment conflicts with source data for {$student['login_id']}.");
        }

        $memberByRef[$membershipRef] = $memberId;
        $memberByLogin[$student['login_id']] = $memberId;
        $members[] = [
            'id' => $memberId,
            'login_id' => $student['login_id'],
            'floor_ref' => $floorRef,
            'block_ref' => $blockRef,
            'floor_id' => $expectedFloorId,
            'block_id' => $expectedBlockId,
            'current_floor_id' => $row['floor_id'] === null ? null : (int)$row['floor_id'],
            'current_block_id' => $row['block_id'] === null ? null : (int)$row['block_id'],
        ];
    }
    if (count(array_unique(array_column($members, 'id'))) !== 35) {
        throw new RuntimeException('Student memberships are not unique.');
    }

    $activeCountQuery = $pdo->prepare(
        'SELECT COUNT(*) FROM memberships WHERE mess_id = ? AND status = "active"'
    );
    $activeCountQuery->execute([$messId]);
    if ((int)$activeCountQuery->fetchColumn() !== 35) {
        throw new RuntimeException('Showcase mess must have exactly 35 active memberships.');
    }

    $floorNameByRef = [];
    foreach ($index['floors'] as $ref => $floor) {
        $floorNameByRef[$ref] = (string)$floor['name'];
    }
    $blockNameByRef = [];
    foreach ($index['blocks'] as $ref => $block) {
        $blockNameByRef[$ref] = (string)$block['name'];
    }

    $memberLocationByRef = [];
    foreach ($index['students'] as $student) {
        $membership = $student['membership'];
        $memberLocationByRef[$membership['ref']] = [
            'floor_ref' => (string)$membership['floor_ref'],
            'block_ref' => (string)$membership['block_ref'],
            'floor_id' => $floorIdByRef[$membership['floor_ref']] ?? null,
            'block_id' => $blockIdByRef[$membership['block_ref']] ?? null,
        ];
    }

    $dutyScopeCounts = ['mess' => 0, 'floor' => 0, 'block' => 0];
    $expectedDutyGroups = [];
    foreach ($dataset['cleaning_duties'] as $duty) {
        $scope = $index['duty_scope_by_name'][$duty['duty_name']];
        $dutyScopeCounts[$scope]++;
        $memberId = $memberByRef[$duty['membership_ref']];
        $key = compositeKey((string)$duty['duty_date'], (string)$duty['duty_name'], (string)$memberId);
        $expectedDutyGroups[$key][] = [
            'scope_type' => $scope,
            'member_ref' => (string)$duty['membership_ref'],
            'membership_id' => $memberId,
        ];
    }

    $dutyRowsQuery = $pdo->prepare(
        'SELECT id, duty_date, duty_name, membership_id, scope_type, floor_id, block_id
         FROM cleaning_duties
         WHERE mess_id = ?
         ORDER BY id'
    );
    $dutyRowsQuery->execute([$messId]);
    $dutyRows = $dutyRowsQuery->fetchAll(PDO::FETCH_ASSOC);
    if (count($dutyRows) !== 55) {
        throw new RuntimeException('Expected exactly 55 existing showcase cleaning duties.');
    }
    $dutyRowsByKey = [];
    foreach ($dutyRows as $row) {
        $key = compositeKey((string)$row['duty_date'], (string)$row['duty_name'], (string)$row['membership_id']);
        $dutyRowsByKey[$key][] = $row;
    }

    $dutyUpdates = [];
    foreach ($expectedDutyGroups as $key => $expectedRows) {
        $actualRows = $dutyRowsByKey[$key] ?? [];
        if (count($actualRows) !== count($expectedRows)) {
            throw new RuntimeException('Cleaning-duty rows do not match the original dataset by date, type and student.');
        }
        foreach ($actualRows as $actual) {
            $expected = $expectedRows[0];
            $location = $memberLocationByRef[$expected['member_ref']];
            $target = dutyTarget(
                (string)$actual['duty_name'],
                $location,
                $floorNameByRef,
                $blockNameByRef
            );
            $targetFloorId = $target['floor_id'] ?? null;
            $targetBlockId = $target['block_id'] ?? null;

            $isOriginal = $actual['scope_type'] === 'mess' &&
                $actual['floor_id'] === null && $actual['block_id'] === null;
            $isAlreadyCorrect = $actual['scope_type'] === $target['scope_type'] &&
                (($actual['floor_id'] === null && $targetFloorId === null) ||
                    ($actual['floor_id'] !== null && $targetFloorId !== null && (int)$actual['floor_id'] === (int)$targetFloorId)) &&
                (($actual['block_id'] === null && $targetBlockId === null) ||
                    ($actual['block_id'] !== null && $targetBlockId !== null && (int)$actual['block_id'] === (int)$targetBlockId));
            if (!$isOriginal && !$isAlreadyCorrect) {
                throw new RuntimeException("Existing cleaning-duty scope conflicts with the showcase repair plan (duty ID {$actual['id']}).");
            }

            $dutyUpdates[] = [
                'id' => (int)$actual['id'],
                'scope_type' => $target['scope_type'],
                'floor_id' => $targetFloorId,
                'block_id' => $targetBlockId,
                'scope_label_snapshot' => $target['label'],
                'already_correct' => $isAlreadyCorrect,
            ];
        }
    }
    if (count($dutyUpdates) !== 55) {
        throw new RuntimeException('Not all 55 cleaning duties were mapped.');
    }

    $memberIds = array_map(static fn(array $row): int => (int)$row['id'], $members);
    sort($memberIds);

    // Verify the original 16 utility bills and their shares without changing them.
    if (count($dataset['expenses']) !== 16) {
        throw new RuntimeException('Expected exactly 16 source utility bills.');
    }
    $baseExpenseQuery = $pdo->prepare(
        'SELECT id, amount, scope_type, floor_id, block_id
         FROM expenses
         WHERE mess_id = ? AND expense_type = ? AND bill_month = ?'
    );
    $baseShareQuery = $pdo->prepare(
        'SELECT membership_id, share_amount FROM expense_shares WHERE expense_id = ? ORDER BY membership_id'
    );
    foreach ($dataset['expenses'] as $sourceExpense) {
        $baseExpenseQuery->execute([$messId, $sourceExpense['expense_type'], $sourceExpense['bill_month']]);
        $rows = $baseExpenseQuery->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new RuntimeException("Expected exactly one original utility bill: {$sourceExpense['expense_type']} / {$sourceExpense['bill_month']}.");
        }
        $bill = $rows[0];
        if (cents($bill['amount']) !== cents($sourceExpense['amount']) ||
            $bill['scope_type'] !== 'mess' || $bill['floor_id'] !== null || $bill['block_id'] !== null) {
            throw new RuntimeException("Original utility bill was changed unexpectedly: {$sourceExpense['expense_type']} / {$sourceExpense['bill_month']}.");
        }
        $baseShareQuery->execute([(int)$bill['id']]);
        $shares = $baseShareQuery->fetchAll(PDO::FETCH_ASSOC);
        $actualShareIds = array_map(static fn(array $row): int => (int)$row['membership_id'], $shares);
        sort($actualShareIds);
        $shareTotal = array_sum(array_map(static fn(array $row): int => cents($row['share_amount']), $shares));
        if ($actualShareIds !== $memberIds || $shareTotal !== cents($bill['amount'])) {
            throw new RuntimeException("Original utility bill shares are not balanced: {$sourceExpense['expense_type']} / {$sourceExpense['bill_month']}.");
        }
    }

    // Build 9 new synthetic examples: 3 floor bills and 6 block bills.
    // Every area resident contributes BDT 100.00 to its example bill.
    $demoExpenseTypeFloor = 'Showcase demo: Floor cleaning supplies';
    $demoExpenseTypeBlock = 'Showcase demo: Block maintenance';
    $demoExpensePlans = [];
    $floorMembers = [];
    $blockMembers = [];

    foreach ($dataset['students'] as $student) {
        $membership = $student['membership'];
        $floorMembers[$membership['floor_ref']][] = $memberByRef[$membership['ref']];
        $blockMembers[$membership['block_ref']][] = $memberByRef[$membership['ref']];
    }

    foreach ($index['floors'] as $floorRef => $floor) {
        $ids = $floorMembers[$floorRef] ?? [];
        if (!$ids) {
            throw new RuntimeException("No students are assigned to floor {$floor['name']}.");
        }
        sort($ids);
        $demoExpensePlans[] = [
            'expense_type' => $demoExpenseTypeFloor,
            'bill_month' => '2026-12',
            'scope_type' => 'floor',
            'floor_ref' => $floorRef,
            'block_ref' => null,
            'floor_id' => $floorIdByRef[$floorRef] ?? null,
            'block_id' => null,
            'scope_label_snapshot' => 'Floor ' . $floor['name'],
            'member_ids' => $ids,
            'amount_cents' => count($ids) * 10000,
            'existing_id' => null,
        ];
    }

    foreach ($index['blocks'] as $blockRef => $block) {
        $ids = $blockMembers[$blockRef] ?? [];
        if (!$ids) {
            throw new RuntimeException("No students are assigned to block {$block['name']}.");
        }
        sort($ids);
        $floor = $index['floors'][$block['floor_ref']];
        $demoExpensePlans[] = [
            'expense_type' => $demoExpenseTypeBlock,
            'bill_month' => '2026-12',
            'scope_type' => 'block',
            'floor_ref' => (string)$block['floor_ref'],
            'block_ref' => $blockRef,
            'floor_id' => $floorIdByRef[$block['floor_ref']] ?? null,
            'block_id' => $blockIdByRef[$blockRef] ?? null,
            'scope_label_snapshot' => 'Floor ' . $floor['name'] . ' · ' . $block['name'],
            'member_ids' => $ids,
            'amount_cents' => count($ids) * 10000,
            'existing_id' => null,
        ];
    }

    $demoRowsQuery = $pdo->prepare(
        'SELECT id, expense_type, amount, bill_month, scope_type, floor_id, block_id, created_by
         FROM expenses
         WHERE mess_id = ? AND expense_type IN (?, ?)'
    );
    $demoRowsQuery->execute([$messId, $demoExpenseTypeFloor, $demoExpenseTypeBlock]);
    $existingDemoRows = $demoRowsQuery->fetchAll(PDO::FETCH_ASSOC);

    if (count($floorIdByRef) !== count($index['floors']) ||
        count($blockIdByRef) !== count($index['blocks'])) {
        if ($existingDemoRows) {
            throw new RuntimeException('Location demo expenses exist while the location hierarchy is incomplete.');
        }
    } else {
        $demoByKey = [];
        foreach ($demoExpensePlans as $planIndex => $expensePlan) {
            $key = compositeKey(
                $expensePlan['scope_type'],
                (string)$expensePlan['floor_id'],
                (string)($expensePlan['block_id'] ?? '')
            );
            $demoByKey[$key] = $planIndex;
        }

        foreach ($existingDemoRows as $existing) {
            if ($existing['bill_month'] !== '2026-12') {
                throw new RuntimeException('A showcase demo expense exists outside the planned December 2026 period.');
            }
            $key = compositeKey(
                (string)$existing['scope_type'],
                (string)$existing['floor_id'],
                (string)($existing['block_id'] ?? '')
            );
            if (!isset($demoByKey[$key])) {
                throw new RuntimeException('An unexpected showcase demo expense already exists.');
            }
            $planIndex = $demoByKey[$key];
            if ($demoExpensePlans[$planIndex]['existing_id'] !== null) {
                throw new RuntimeException('Duplicate showcase demo expense for an area.');
            }
            $plan = $demoExpensePlans[$planIndex];
            if (cents($existing['amount']) !== $plan['amount_cents'] ||
                (int)$existing['created_by'] !== (int)$mess['manager_id']) {
                throw new RuntimeException("Existing demo expense does not match its planned amount or manager.");
            }
            validateShareRows($pdo, (int)$existing['id'], $plan['member_ids'], 10000);
            $demoExpensePlans[$planIndex]['existing_id'] = (int)$existing['id'];
        }
    }

    $membersNeedingAssignment = 0;
    foreach ($members as $member) {
        if ($member['floor_id'] === null || $member['block_id'] === null ||
            $member['current_floor_id'] !== $member['floor_id'] ||
            $member['current_block_id'] !== $member['block_id']) {
            $membersNeedingAssignment++;
        }
    }
    $dutiesNeedingScope = count(array_filter(
        $dutyUpdates,
        static fn(array $duty): bool => !$duty['already_correct']
    ));
    $demoExpensesToAdd = count(array_filter(
        $demoExpensePlans,
        static fn(array $expense): bool => $expense['existing_id'] === null
    ));

    return [
        'mess_id' => $messId,
        'manager_id' => (int)$mess['manager_id'],
        'manager_login' => $managerLogin,
        'floor_count' => count($floorIdByRef),
        'block_count' => count($blockIdByRef),
        'floor_id_by_ref' => $floorIdByRef,
        'block_id_by_ref' => $blockIdByRef,
        'members' => $members,
        'duty_updates' => $dutyUpdates,
        'duty_scope_counts' => $dutyScopeCounts,
        'members_needing_assignment' => $membersNeedingAssignment,
        'duties_needing_scope' => $dutiesNeedingScope,
        'demo_expenses' => $demoExpensePlans,
        'demo_expenses_to_add' => $demoExpensesToAdd,
        'original_utility_bills_verified' => count($dataset['expenses']),
    ];
}

function printPlan(array $plan, string $mode): void {
    echo "\nSmartMess showcase location repair\n";
    echo "Mode: {$mode}\n";
    echo "Database: railway\n";
    echo "Mess ID: {$plan['mess_id']} (SM-SHOW-2026)\n";
    echo "Manager Login ID: {$plan['manager_login']}\n\n";
    echo "Floors already present: {$plan['floor_count']} / 3\n";
    echo "Blocks already present: {$plan['block_count']} / 6\n";
    echo "Student memberships needing location assignment: {$plan['members_needing_assignment']} / 35\n";
    echo "Cleaning duties needing location scope: {$plan['duties_needing_scope']} / 55\n";
    echo "  Whole-mess duties: {$plan['duty_scope_counts']['mess']}\n";
    echo "  Floor duties: {$plan['duty_scope_counts']['floor']}\n";
    echo "  Block duties: {$plan['duty_scope_counts']['block']}\n";
    echo "Original whole-mess utility bills verified and preserved: {$plan['original_utility_bills_verified']}\n";
    echo "New floor/block demo expenses to add: {$plan['demo_expenses_to_add']} / 9\n";
    foreach ($plan['demo_expenses'] as $expense) {
        $location = $expense['scope_label_snapshot'];
        echo "  {$location}: BDT " . money($expense['amount_cents']) .
            " (" . count($expense['member_ids']) . " shares of BDT 100.00)\n";
    }
}

function applyRepair(PDO $pdo, array $dataset, array $index, int $messId, string $managerLogin): void {
    $pdo->beginTransaction();
    try {
        $plan = loadRepairPlan($pdo, $dataset, $index, $messId, $managerLogin);

        // Restore floors by their dataset names.
        $floorLookup = $pdo->prepare('SELECT id FROM mess_floors WHERE mess_id = ? AND name = ? LIMIT 1');
        $insertFloor = $pdo->prepare('INSERT INTO mess_floors (mess_id, name) VALUES (?, ?)');
        $floorIdsByName = [];
        foreach ($index['floors'] as $floor) {
            $floorLookup->execute([$messId, $floor['name']]);
            $id = $floorLookup->fetchColumn();
            if (!$id) {
                $insertFloor->execute([$messId, $floor['name']]);
                $id = $pdo->lastInsertId();
            }
            $floorIdsByName[$floor['name']] = (int)$id;
        }

        // Restore blocks using the correct parent floor.
        $blockLookup = $pdo->prepare(
            'SELECT id FROM mess_blocks WHERE mess_id = ? AND floor_id = ? AND name = ? LIMIT 1'
        );
        $insertBlock = $pdo->prepare(
            'INSERT INTO mess_blocks (mess_id, floor_id, name) VALUES (?, ?, ?)'
        );
        foreach ($index['blocks'] as $block) {
            $floorName = $index['floors'][$block['floor_ref']]['name'];
            $floorId = $floorIdsByName[$floorName];
            $blockLookup->execute([$messId, $floorId, $block['name']]);
            $id = $blockLookup->fetchColumn();
            if (!$id) {
                $insertBlock->execute([$messId, $floorId, $block['name']]);
            }
        }

        // Re-read the now-complete locations and validate all references again.
        $plan = loadRepairPlan($pdo, $dataset, $index, $messId, $managerLogin);
        if ($plan['floor_count'] !== 3 || $plan['block_count'] !== 6) {
            throw new RuntimeException('Location hierarchy was not restored completely.');
        }

        $updateMember = $pdo->prepare(
            'UPDATE memberships SET floor_id = ?, block_id = ? WHERE id = ? AND mess_id = ?'
        );
        foreach ($plan['members'] as $member) {
            $updateMember->execute([
                $member['floor_id'],
                $member['block_id'],
                $member['id'],
                $messId,
            ]);
        }

        $updateDuty = $pdo->prepare(
            'UPDATE cleaning_duties
             SET scope_type = ?, floor_id = ?, block_id = ?, scope_label_snapshot = ?
             WHERE id = ? AND mess_id = ?'
        );
        foreach ($plan['duty_updates'] as $duty) {
            $updateDuty->execute([
                $duty['scope_type'],
                $duty['floor_id'],
                $duty['block_id'],
                $duty['scope_label_snapshot'],
                $duty['id'],
                $messId,
            ]);
        }

        $insertExpense = $pdo->prepare(
            'INSERT INTO expenses
                (mess_id, expense_type, amount, bill_month, created_by, scope_type,
                 block_id, floor_id, scope_label_snapshot, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertShare = $pdo->prepare(
            'INSERT INTO expense_shares (expense_id, membership_id, share_amount) VALUES (?, ?, ?)'
        );
        $createdAt = gmdate('Y-m-d H:i:s');

        foreach ($plan['demo_expenses'] as $expense) {
            if ($expense['existing_id'] !== null) {
                continue;
            }
            $insertExpense->execute([
                $messId,
                $expense['expense_type'],
                money($expense['amount_cents']),
                $expense['bill_month'],
                $plan['manager_id'],
                $expense['scope_type'],
                $expense['block_id'],
                $expense['floor_id'],
                $expense['scope_label_snapshot'],
                $createdAt,
            ]);
            $expenseId = (int)$pdo->lastInsertId();
            foreach ($expense['member_ids'] as $memberId) {
                $insertShare->execute([$expenseId, $memberId, '100.00']);
            }
        }

        // Verify the final state before committing anything.
        $finalPlan = loadRepairPlan($pdo, $dataset, $index, $messId, $managerLogin);
        if ($finalPlan['floor_count'] !== 3 || $finalPlan['block_count'] !== 6 ||
            $finalPlan['members_needing_assignment'] !== 0 ||
            $finalPlan['duties_needing_scope'] !== 0 ||
            $finalPlan['demo_expenses_to_add'] !== 0) {
            throw new RuntimeException('Post-repair verification failed; transaction will be rolled back.');
        }

        $pdo->commit();
        echo "\nREPAIR SUCCESSFUL\n";
        echo "Mess ID: {$messId}\n";
        echo "Floors: 3\nBlocks: 6\nStudents assigned: 35\n";
        echo "Cleaning duties scoped: 55 (6 whole mess, 14 floor, 35 block)\n";
        echo "Original utility bills changed: 0\n";
        echo "Area-specific demo expenses present: 9\n";
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

try {
    if ($options['file'] === null) {
        throw new RuntimeException('Supply --file=/path/to/smartmess_showcase_dataset.json.');
    }
    if ($options['mess-id'] !== 5) {
        throw new RuntimeException('This repair script is restricted to showcase mess ID 5.');
    }

    $file = realpath($options['file']);
    if ($file === false || !is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Dataset file was not found or is unreadable.');
    }
    $dataset = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($dataset)) {
        throw new RuntimeException('Dataset JSON root must be an object.');
    }
    $index = validateDataset($dataset);

    echo "SmartMess showcase location repair\nMode: {$options['mode']}\n";
    $host = promptValue('MySQL tunnel host', getenv('DB_HOST') ?: '127.0.0.1');
    $port = promptValue('MySQL tunnel port (shown by railway connect)', getenv('DB_PORT') ?: '');
    $database = promptValue('MySQL database name', getenv('DB_NAME') ?: 'railway');
    $username = promptValue('MySQL username', getenv('DB_USER') ?: 'root');
    $managerLogin = $options['manager-login'] ?: promptValue('Existing manager Login ID');
    $password = promptSecret('Current MySQL password (hidden)');

    if ($host === '' || $port === '' || !ctype_digit($port) ||
        $database === '' || $username === '' || $managerLogin === '' || $password === '') {
        throw new RuntimeException('Database connection details and manager Login ID are required.');
    }

    putenv('DB_HOST=' . $host);
    putenv('DB_PORT=' . $port);
    putenv('DB_NAME=' . $database);
    putenv('DB_USER=' . $username);
    putenv('DB_PASS=' . $password);
    require __DIR__ . '/../src/bootstrap.php';

    $pdo = db();
    $plan = loadRepairPlan($pdo, $dataset, $index, 5, $managerLogin);
    printPlan($plan, $options['mode']);

    if ($options['mode'] === 'dry-run') {
        echo "\nDRY RUN PASSED — no database rows were changed.\n";
        exit(0);
    }

    echo "\nThis repair affects only Mess ID 5 (SM-SHOW-2026).\n";
    echo "It restores locations and student assignments, scopes existing cleaning duties,\n";
    echo "and adds 9 clearly-labelled synthetic floor/block demo expenses.\n";
    echo "The original 16 utility bills and their existing shares will not be changed.\n";
    if (promptValue('Type APPLY SHOWCASE LOCATION REPAIR') !== 'APPLY SHOWCASE LOCATION REPAIR') {
        throw new RuntimeException('Confirmation mismatch. Nothing was changed.');
    }

    applyRepair($pdo, $dataset, $index, 5, $managerLogin);
} catch (Throwable $error) {
    fwrite(STDERR, "\nSHOWCASE REPAIR STOPPED: " . $error->getMessage() . "\n");
    exit(1);
}
