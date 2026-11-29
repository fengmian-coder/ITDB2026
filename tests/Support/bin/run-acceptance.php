<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';

$database = 'wcj_acceptance_' . bin2hex(random_bytes(8));
$env = [
    'WCJ_ACCEPTANCE_DATABASE' => $database,
    'NO_PROXY' => 'localhost,127.0.0.1,::1',
];
$server = null;
$serverLog = null;
$pdo = null;
$created = false;
$result = 1;

try {
    $config = require $root . '/config/db.php';
    if (!str_starts_with($config['dsn'], 'mysql:')) {
        throw new RuntimeException('The acceptance suite requires the local MySQL configuration.');
    }
    $dsnParts = array_filter(explode(';', substr($config['dsn'], 6)),
        static fn (string $part): bool => $part !== '' && !str_starts_with($part, 'dbname='));
    $pdo = new PDO('mysql:' . implode(';', $dsnParts), $config['username'], $config['password']);
    $pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
    $created = true;

    $prepare = new Process([PHP_BINARY, '-r', <<<'PHP'
        define('YII_ENV', 'prod');
        define('YII_DEBUG', false);
        require 'vendor/autoload.php';
        require 'vendor/yiisoft/yii2/Yii.php';
        $config = require 'config/console.php';
        $config['components']['db'] = (static fn () => require 'config/test_db.php')();
        exit((new yii\console\Application($config))->runAction('deploy/prepare'));
        PHP], $root, $env, null, 180);
    if ($prepare->run() !== 0) {
        throw new RuntimeException('Acceptance database setup failed. ' . trim($prepare->getErrorOutput()));
    }

    $socket = @stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Cannot allocate a localhost test port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    if ($address === false) {
        throw new RuntimeException('Cannot read the localhost test port.');
    }

    $serverLog = tmpfile();
    if ($serverLog === false) {
        throw new RuntimeException('Cannot create the acceptance server log.');
    }
    $serverEnv = array_replace(getenv(), $env);
    unset($serverEnv['PHP_CLI_SERVER_WORKERS']);
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', 'web'],
        [0 => ['pipe', 'r'], 1 => $serverLog, 2 => $serverLog], $pipes, $root, $serverEnv, ['bypass_shell' => true]);
    if (!is_resource($server)) {
        throw new RuntimeException('Cannot start the acceptance web server.');
    }
    fclose($pipes[0]);
    $ready = false;
    for ($attempt = 0; $attempt < 50 && proc_get_status($server)['running']; ++$attempt) {
        $connection = @stream_socket_client('tcp://' . $address, $errorCode, $error, 0.1);
        if ($connection !== false) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        rewind($serverLog);
        throw new RuntimeException('Acceptance web server did not start. ' . trim(stream_get_contents($serverLog)));
    }

    $suite = new Process([PHP_BINARY, 'vendor/bin/codecept', 'run', 'Acceptance',
        '-o', 'modules: config: PhpBrowser: url: http://' . $address], $root, $env, null, 120);
    $result = $suite->run(static function (string $type, string $output): void {
        fwrite($type === Process::ERR ? STDERR : STDOUT, $output);
    });
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_resource($serverLog)) {
        fclose($serverLog);
    }
    if ($created) {
        $pdo->exec("DROP DATABASE `$database`");
    }
}

exit($result);
