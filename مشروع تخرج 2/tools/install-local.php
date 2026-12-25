<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$schemaFile = $root . '/database/schema-draft.sql';
$envFile = $root . '/.env';
if (!is_file($schemaFile)) {
    fwrite(STDERR, "Schema file not found.\n");
    exit(1);
}
if (is_file($envFile)) {
    fwrite(STDERR, ".env already exists; refusing to overwrite it.\n");
    exit(1);
}

$host = getenv('DB_ADMIN_HOST') ?: '127.0.0.1';
$port = getenv('DB_ADMIN_PORT') ?: '3306';
$adminUser = getenv('DB_ADMIN_USER') ?: 'root';
$adminPassword = getenv('DB_ADMIN_PASSWORD') ?: '';

try {
    $admin = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $adminUser,
        $adminPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
    $existingDb = $admin->query("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'dawri'")->fetchColumn();
    if ($existingDb) {
        throw new RuntimeException("Database 'dawri' already exists; refusing to change existing data.");
    }
    $existingUser = $admin->query("SELECT COUNT(*) FROM mysql.user WHERE User = 'dawri_app' AND Host = 'localhost'")->fetchColumn();
    if ((int)$existingUser > 0) {
        throw new RuntimeException("Database user 'dawri_app' already exists; refusing to change its credentials.");
    }

    $applicationPassword = bin2hex(random_bytes(32));
    $setupToken = bin2hex(random_bytes(24));
    $admin->exec("CREATE DATABASE dawri CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new PDO(
        "mysql:host={$host};port={$port};dbname=dawri;charset=utf8mb4",
        $adminUser,
        $adminPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $sql = file_get_contents($schemaFile);
    $sql = preg_replace('/^\s*--.*$/m', '', (string)$sql);
    $statements = array_filter(array_map('trim', explode(';', (string)$sql)));
    foreach ($statements as $statement) {
        if (preg_match('/^(CREATE DATABASE|USE\s+)/i', $statement)) {
            continue;
        }
        $db->exec($statement);
    }

    $quotedPassword = $admin->quote($applicationPassword);
    $admin->exec("CREATE USER 'dawri_app'@'localhost' IDENTIFIED BY {$quotedPassword}");
    $admin->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON dawri.* TO 'dawri_app'@'localhost'");

    $env = implode("\n", [
        'APP_ENV=local',
        'APP_TIMEZONE=Asia/Hebron',
        'DB_HOST=127.0.0.1',
        'DB_PORT=' . $port,
        'DB_NAME=dawri',
        'DB_USER=dawri_app',
        'DB_PASSWORD=' . $applicationPassword,
        'SETUP_TOKEN=' . $setupToken,
        '',
    ]);
    if (file_put_contents($envFile, $env, LOCK_EX) === false) {
        throw new RuntimeException('Could not write local .env file.');
    }
    $tokenFile = $root . '/storage/setup-token.txt';
    if (file_put_contents($tokenFile, $setupToken . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('Could not write one-time setup token file.');
    }

    fwrite(STDOUT, "Dawri database installed on {$host}:{$port}.\n");
    fwrite(STDOUT, "Created 8 tables and granted the app user only SELECT/INSERT/UPDATE/DELETE on dawri.*.\n");
    fwrite(STDOUT, "Local settings were written to .env. Create the first administrator at setup-admin.html using the code in storage/setup-token.txt.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Database installation failed: ' . $error->getMessage() . "\n");
    exit(1);
}
