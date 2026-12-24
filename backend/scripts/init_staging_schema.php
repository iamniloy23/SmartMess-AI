<?php
declare(strict_types=1);

/**
 * One-time additive schema bootstrap for the isolated SmartMess staging DB.
 *
 * Safety:
 * - Refuses to run outside the named staging environment/project.
 * - Refuses an unexpected database name.
 * - Creates only tables from the canonical schema using IF NOT EXISTS.
 * - Refuses to modify a partially populated database.
 * - Never imports or copies production data.
 */

require_once __DIR__ . '/../src/bootstrap.php';

function staging_schema_fail(string $message): never {
    fwrite(STDERR, "STAGING SCHEMA BOOTSTRAP FAILED: {$message}\n");
    exit(1);
}

$environmentName = strtolower(trim((string)(getenv('RAILWAY_ENVIRONMENT_NAME') ?: '')));
$projectId = trim((string)(getenv('RAILWAY_PROJECT_ID') ?: ''));

if ($environmentName !== 'staging') {
    staging_schema_fail('This script is restricted to the Railway staging environment.');
}
if ($projectId !== '44b397b2-5425-44f5-87f9-48a78fe9c4f9') {
    staging_schema_fail('Unexpected Railway project. No database changes were made.');
}

$pdo = db();
$databaseName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($databaseName !== 'railway') {
    staging_schema_fail('Unexpected database name. Expected the isolated staging database.');
}

$schemaPath = __DIR__ . '/../database/schema.sql';
$schema = @file_get_contents($schemaPath);
if (!is_string($schema) || trim($schema) === '') {
    staging_schema_fail('Canonical backend/database/schema.sql could not be read.');
}

// The schema file is the source of truth. CREATE DATABASE and USE are omitted
// because Railway supplies a pre-created database through DB_NAME.
$schema = preg_replace('/^[ \t]*--.*(?:\R|$)/m', '', $schema) ?? $schema;
$statements = [];
foreach (explode(';', $schema) as $rawStatement) {
    $statement = trim($rawStatement);
    if ($statement === '') {
        continue;
    }
    if (preg_match('/^(CREATE\s+DATABASE|USE\s+)/i', $statement)) {
        continue;
    }
    if (!preg_match('/^CREATE\s+TABLE\s+\x60?([A-Za-z0-9_]+)\x60?\s*\(/i', $statement, $matches)) {
        continue;
    }

    $tableName = $matches[1];
    $idempotentStatement = preg_replace(
        '/^CREATE\s+TABLE\s+/i',
        'CREATE TABLE IF NOT EXISTS ',
        $statement,
        1
    );
    if (!is_string($idempotentStatement)) {
        staging_schema_fail("Could not prepare table definition for {$tableName}.");
    }
    $statements[$tableName] = $idempotentStatement;
}

if (count($statements) < 20) {
    staging_schema_fail('The canonical schema did not contain the expected set of table definitions.');
}

$existingTables = $pdo->query(
    'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
)->fetchAll(PDO::FETCH_COLUMN);
$existingTables = array_map('strval', $existingTables);

$missingTables = array_values(array_diff(array_keys($statements), $existingTables));
if (count($existingTables) > 0) {
    if (count($missingTables) === 0) {
        fwrite(STDOUT, "Staging schema is already initialized; no changes were made.\n");
        exit(0);
    }

    staging_schema_fail(
        'The database contains some tables but is missing canonical tables (' .
        implode(', ', array_slice($missingTables, 0, 8)) .
        '). Refusing to change a partially populated database.'
    );
}

$created = 0;
foreach ($statements as $tableName => $statement) {
    try {
        $pdo->exec($statement);
        $created++;
    } catch (Throwable $error) {
        staging_schema_fail(
            "Could not create table {$tableName}: " . $error->getMessage()
        );
    }
}

$finalTables = $pdo->query(
    'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
)->fetchAll(PDO::FETCH_COLUMN);
$missingAfterCreate = array_values(array_diff(array_keys($statements), array_map('strval', $finalTables)));

if ($missingAfterCreate) {
    staging_schema_fail(
        'Schema verification failed; missing tables: ' . implode(', ', $missingAfterCreate)
    );
}

fwrite(
    STDOUT,
    'Staging schema initialized successfully. Canonical tables created: ' . $created . ".\n"
);
