<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$admin = require_admin();
if (!is_post()) {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the backup button in Admin Settings.');
}
verify_csrf();
// The backup holds every member's private data, so it needs the password again (see admin.php).
if (!admin_recently_confirmed($admin)) {
    flash('error', 'Downloading a backup needs your password again. Confirm it below, then try again.');
    redirect('admin?tab=settings&section=maintenance#admin-reauth');
}
record_admin_action((int) $admin['id'], 'download_backup', 'database', null, 'Database backup');
$pdo = db();
$quoteIdentifier = static fn (string $identifier): string => '`' . str_replace('`', '``', $identifier) . '`';
$tables = array_map(
    static fn (array $row): string => (string) array_values($row)[0],
    $pdo->query('SHOW TABLES')->fetchAll()
);
$createStatements = [];
$dependencies = [];
foreach ($tables as $table) {
    $quoted = $quoteIdentifier($table);
    $row = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM);
    if (!$row || !isset($row[1])) {
        throw new RuntimeException('Could not read the database schema for table ' . $table . '.');
    }
    $createStatements[$table] = (string) $row[1];
    preg_match_all('/\bREFERENCES\s+`([^`]+)`/i', $createStatements[$table], $matches);
    $dependencies[$table] = array_values(array_intersect($matches[1], $tables));
}

$orderedTables = [];
$pending = array_fill_keys($tables, true);
while ($pending) {
    $progress = false;
    foreach (array_keys($pending) as $table) {
        $unmet = array_intersect($dependencies[$table], array_keys($pending));
        if ($unmet) {
            continue;
        }
        $orderedTables[] = $table;
        unset($pending[$table]);
        $progress = true;
    }
    if (!$progress) {
        throw new RuntimeException('The database contains a circular table dependency; no backup was started.');
    }
}

if (!$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false)) {
    throw new RuntimeException('The database driver could not start a streaming backup.');
}

header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="euphoria-exchange-backup-' . gmdate('Y-m-d-His') . '.sql"');
header('Cache-Control: no-store, private');
echo "-- Euphoria Exchange database backup\n";
echo "-- Restore into a newly created empty database. This file contains private account and message data.\n";
echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";

foreach ($orderedTables as $table) {
    echo $createStatements[$table] . ";\n\n";
}

foreach ($orderedTables as $table) {
    $quoted = $quoteIdentifier($table);
    $statement = $pdo->query('SELECT * FROM ' . $quoted);
    while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
        $columns = array_map($quoteIdentifier, array_keys($row));
        $values = [];
        foreach (array_values($row) as $value) {
            if ($value === null) {
                $values[] = 'NULL';
                continue;
            }
            $quotedValue = $pdo->quote((string) $value);
            if ($quotedValue === false) {
                throw new RuntimeException('Could not encode a database value for the backup.');
            }
            $values[] = $quotedValue;
        }
        echo 'INSERT INTO ' . $quoted . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', $values) . ");\n";
    }
    $statement->closeCursor();
}
echo "\nSET FOREIGN_KEY_CHECKS=1;\n";
