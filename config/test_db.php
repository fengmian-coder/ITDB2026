<?php

$db = require __DIR__ . '/db.php';
$database = getenv('WCJ_ACCEPTANCE_DATABASE');
if ($database === false) {
    $database = 'yii2basic_test';
} elseif (!preg_match('/\Awcj_acceptance_[a-f0-9]{16}\z/', $database)) {
    throw new RuntimeException('Invalid acceptance database name.');
}

// Keep the configured MySQL host and port but always use an isolated test database.
$db['dsn'] = preg_replace('/(^mysql:|;)dbname=[^;]+(?=;|$)/', '$1dbname=' . $database, $db['dsn'], -1, $count);
if (!str_starts_with($db['dsn'], 'mysql:') || $count !== 1) {
    throw new RuntimeException('The local database DSN must be a MySQL DSN with one dbname.');
}

return $db;
