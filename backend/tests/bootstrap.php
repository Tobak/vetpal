<?php

/*
 * PHPUnit bootstrap: autoload, then make sure the testing databases from
 * .env.testing exist (MySQL must be running), so `php artisan test` works on
 * a fresh machine. Their tables are built by the tests (RefreshDatabase).
 */

use Dotenv\Dotenv;

require __DIR__.'/../vendor/autoload.php';

$env = Dotenv::parse(file_get_contents(__DIR__.'/../.env.testing'));

foreach ([$env['DB_DATABASE'], $env['LEGACY_DB_DATABASE']] as $database) {
    // Never create (and so later rebuild) anything but a test database.
    if (! preg_match('/^[a-z0-9_]+_test(_legacy)?$/', $database)) {
        fwrite(STDERR, "Refusing to use '$database' for tests: test database names must end in _test or _test_legacy.\n");
        exit(1);
    }
    try {
        $pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']}", $env['DB_USERNAME'], $env['DB_PASSWORD'] ?? '');
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        fwrite(STDERR, "Can't prepare test database '$database': {$e->getMessage()}\nIs MySQL running?\n");
        exit(1);
    }
}
