<?php

declare(strict_types=1);

// Read only this checkout's local .env. Never print credentials or query results.
try {
    $backend = dirname(__DIR__).'/my-bagisto-store';
    require $backend.'/vendor/autoload.php';
    $settings = Dotenv\Dotenv::createArrayBacked($backend)->load();
    $host = $settings['DB_HOST'] ?? '';
    $database = $settings['DB_DATABASE'] ?? '';
    $port = filter_var($settings['DB_PORT'] ?? '3306', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);

    if (($settings['APP_ENV'] ?? null) !== 'local'
        || ($settings['DB_CONNECTION'] ?? null) !== 'mysql'
        || ! in_array($host, ['127.0.0.1', 'localhost'], true)
        || ! empty($settings['DB_URL'])
        || ! $port
        || ! preg_match('/^[a-zA-Z0-9_]+$/D', $database)) {
        throw new LogicException('Expected a local MySQL connection in my-bagisto-store/.env.');
    }

    if (($argv[1] ?? '') === '--port') {
        echo $port.PHP_EOL;
        exit(0);
    }

    try {
        $connection = new PDO("mysql:host=127.0.0.1;port=$port;dbname=$database;charset=utf8mb4",
            $settings['DB_USERNAME'] ?? '', $settings['DB_PASSWORD'] ?? '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 3,
            ]);
        $identity = $connection->query('SELECT DATABASE() AS db, @@port AS port, @@datadir AS datadir')
            ->fetch(PDO::FETCH_ASSOC);
        $normalizePath = static fn (string $path): string => strtolower(rtrim(str_replace('\\', '/', $path), '/'));
        if ($identity['db'] !== $database || (int) $identity['port'] !== $port
            || $normalizePath($identity['datadir']) !== $normalizePath($argv[1] ?? '')) {
            throw new LogicException('The MySQL listener does not use the expected PHPStudy data directory.');
        }
        $connection->query('SELECT 1 FROM migrations LIMIT 1');
    } catch (PDOException $error) {
        throw new LogicException('MySQL database check failed (SQLSTATE '.$error->getCode().'). Check the service, credentials and schema.');
    }

    echo "MySQL ready at 127.0.0.1:$port".PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof LogicException ? $error->getMessage().PHP_EOL : "The local database configuration could not be loaded.\n");
    exit(1);
}
