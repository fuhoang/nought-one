<?php

$api = realpath(__DIR__.'/../../../api');
require $api.'/vendor/autoload.php';
$envFile = $api.'/.env.testing';
$values = is_file($envFile) ? Dotenv\Dotenv::parse(file_get_contents($envFile)) : [];
if (getenv('DB_DATABASE') !== 'nought_one_e2e') {
    exit("Refusing to prepare any database except nought_one_e2e.\n");
}
try {
    $pdo = new PDO(
        'pgsql:host='.(getenv('DB_HOST') ?: ($values['DB_HOST'] ?? '127.0.0.1'))
            .';port='.(getenv('DB_PORT') ?: ($values['DB_PORT'] ?? '5432')).';dbname=postgres',
        getenv('DB_USERNAME') ?: ($values['DB_USERNAME'] ?? null),
        getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : ($values['DB_PASSWORD'] ?? null),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    if (! $pdo->query("SELECT 1 FROM pg_database WHERE datname = 'nought_one_e2e'")->fetchColumn()) {
        $pdo->exec('CREATE DATABASE nought_one_e2e');
    }
    echo "Isolated E2E database ready.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Could not prepare the isolated E2E database. Check local PostgreSQL access.\n");
    exit(1);
}
