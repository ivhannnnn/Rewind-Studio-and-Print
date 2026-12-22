<?php
/**
 * Database migrations.   php deploy/migrate.php [--app=/path/to/site]
 *
 * Uses the connection in the site's own db.php. Applied files are recorded in
 * schema_migrations, so each one in migrations/ runs once, in name order.
 * Name new files YYYY_MM_DD_what_it_does.sql.
 *
 * MySQL cannot roll back ALTER/CREATE. If a file fails halfway, fix the
 * database by hand before running again, and keep each file to one change.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Already part of schema.sql, so never replayed.
const BASELINE_MIGRATIONS = [
    'add_bot_reply_to_contact_messages.sql',
    'add_completed_at_to_bookings.sql',
    'add_payment_plan_to_bookings.sql',
    'add_phone_number_to_bookings.sql',
    'add_prenup_date_location_to_bookings.sql',
    'add_reply_columns_to_contact_messages.sql',
    'create_contact_message_replies_table.sql',
    'create_contact_messages_table.sql',
    'create_message_tables.sql',
    'create_services_tables.sql',
];

function fail(string $msg): never
{
    fwrite(STDERR, "migrate: $msg\n");
    exit(1);
}

function run_sql(mysqli $conn, string $sql): void
{
    $conn->multi_query($sql);
    do {
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->more_results() && $conn->next_result());
}

/** ALTER statements for columns that schema.sql has but existing tables lack. */
function missing_columns(mysqli $conn, string $schema): array
{
    $have = [];
    $res = $conn->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');
    foreach ($res->fetch_all() as [$table, $column]) {
        $have[$table][$column] = true;
    }
    $missing = [];
    preg_match_all('/CREATE TABLE IF NOT EXISTS `(\w+)` \((.*?)\n\)/s', $schema, $tables, PREG_SET_ORDER);
    foreach ($tables as [, $table, $body]) {
        if (!isset($have[$table])) {
            continue;
        }
        preg_match_all('/^  `(\w+)` (.+?),?$/m', $body, $columns, PREG_SET_ORDER);
        foreach ($columns as [, $column, $definition]) {
            if (!isset($have[$table][$column])) {
                $missing[] = "ALTER TABLE `$table` ADD COLUMN `$column` $definition;";
            }
        }
    }
    return $missing;
}

$app = rtrim(getopt('', ['app:'])['app'] ?? dirname(__DIR__), '/');
is_file("$app/db.php") || fail("$app/db.php not found. Create db.php and config.php there first.");

try {
    require "$app/db.php";
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $lock = $conn->query("SELECT GET_LOCK(CONCAT('migrate_', DATABASE()), 30)")->fetch_row()[0];
    (int) $lock === 1 || fail('another migration is running.');

    $record = function (string $name) use ($conn): void {
        $stmt = $conn->prepare('INSERT INTO schema_migrations (name) VALUES (?)');
        $stmt->bind_param('s', $name);
        $stmt->execute();
    };

    if ($conn->query("SHOW TABLES LIKE 'schema_migrations'")->num_rows === 0) {
        $schema  = file_get_contents(__DIR__ . '/schema.sql');
        $missing = missing_columns($conn, $schema);
        if ($missing) {
            fail("this database is older than deploy/schema.sql. Nothing was changed.\n"
                . "Back it up, run these, then try again:\n  " . implode("\n  ", $missing));
        }
        run_sql($conn, $schema);
        $conn->query('CREATE TABLE schema_migrations (
            name       VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        array_map($record, BASELINE_MIGRATIONS);
        echo "baseline recorded\n";
    }

    // The baseline list is checked too, in case recording it was interrupted.
    $applied = array_merge(
        BASELINE_MIGRATIONS,
        array_column($conn->query('SELECT name FROM schema_migrations')->fetch_all(), 0)
    );
    $files = array_map('basename', glob(dirname(__DIR__) . '/migrations/*.sql'));
    sort($files);
    $pending = array_diff($files, $applied);

    foreach ($pending as $name) {
        echo "applying $name\n";
        run_sql($conn, file_get_contents(dirname(__DIR__) . "/migrations/$name"));
        $record($name);
    }
    echo $pending ? count($pending) . " applied\n" : "nothing to apply\n";
} catch (Throwable $e) {
    fail($e->getMessage());
}
