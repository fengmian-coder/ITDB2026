<?php
/**
 * WorldCup Journey - C/D 空库还原与重复部署真实回归
 * 模块：C/D；负责人：B 协助；依赖：MySQL、PHP 8.2、C 建表文件及统一数据包
 * 最近修改：2026-11-11
 * 运行：php tests/integration/deployment.php，结束仅删除本次随机生成的测试库。
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
defined('YII_ENV') || define('YII_ENV', 'test');
defined('YII_DEBUG') || define('YII_DEBUG', false);
require $root . '/vendor/yiisoft/yii2/Yii.php';
$config = require $root . '/config/db.php';
$name = 'wcj_deploy_test_' . bin2hex(random_bytes(6));
$recovery = $name . '_recovery';
$directory = $root . '/runtime/' . $name;
$dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . $name, $config['dsn']);
$pdo = new PDO($config['dsn'], $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$assertions = 0;
$server = null;
$check = static function (bool $condition, string $label) use (&$assertions): void {
    if (!$condition) { throw new RuntimeException('FAIL ' . $label); }
    ++$assertions;
};
$run = static function (array $command, string $input = '') use ($root): array {
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root,
        null, ['bypass_shell' => true]);
    if (!is_resource($process)) { throw new RuntimeException('Unable to start deployment test'); }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($process), $output, $errors];
};
try {
    if (!preg_match('/^wcj_deploy_test_[a-f0-9]{12}$/D', $name)) { throw new RuntimeException('Unsafe test database name'); }
    mkdir($directory);
    $configurationRoot = $directory . '/first-run';
    mkdir($configurationRoot); mkdir($configurationRoot . '/scripts'); mkdir($configurationRoot . '/config');
    $configure = $configurationRoot . '/scripts/configure-local.php';
    copy($root . '/scripts/configure-local.php', $configure);
    $check($run([PHP_BINARY, $configure, '--check'])[0] === 2, 'missing local config requests first setup');
    $testConfig = ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'test_only_config',
        'username' => 'test_only_user', 'password' => 'TEST ONLY 中文 \"quoted\" $value'];
    $check($run([PHP_BINARY, $configure], json_encode($testConfig))[0] === 0, 'first setup saves valid config');
    $local = require $configurationRoot . '/config/db.local.php';
    $check($local['password'] === $testConfig['password'] && $local['username'] === $testConfig['username'], 'special characters preserved in private config');
    $hash = hash_file('sha256', $configurationRoot . '/config/db.local.php');
    $check($run([PHP_BINARY, $configure, '--check'])[0] === 0, 'existing config detected');
    $check($run([PHP_BINARY, $configure], '{}')[0] === 0
        && hash_file('sha256', $configurationRoot . '/config/db.local.php') === $hash, 'existing credentials retained');
    unlink($configurationRoot . '/config/db.local.php');
    $testConfig['database'] = 'invalid;dbname';
    $check($run([PHP_BINARY, $configure], json_encode($testConfig))[0] === 1
        && !is_file($configurationRoot . '/config/db.local.php'), 'unsafe config rejected before write');
    $dbConfig = $config;
    $dbConfig['dsn'] = $dsn;
    $console = $directory . '/console.php';
    $bootstrap = 'require ' . var_export($root . '/vendor/autoload.php', true) . '; require '
        . var_export($root . '/vendor/yiisoft/yii2/Yii.php', true) . ';';
    file_put_contents($console, '<?php define("YII_ENV", "prod"); define("YII_DEBUG", false);' . $bootstrap
        . '$config=require ' . var_export($root . '/config/console.php', true) . ';'
        . '$config["components"]["db"]["dsn"]=' . var_export($dsn, true) . ';'
        . '$config["runtimePath"]=' . var_export($directory, true) . ';'
        . '$app=new yii\console\Application($config); if(isset($argv[1])) Yii::setAlias("@app/data", $argv[1]);'
        . 'exit($app->runAction("deploy/prepare"));');
    [$status, $output, $error] = $run([PHP_BINARY, $console]);
    $check($status === 0, 'fresh deploy command ' . $error);
    $pdo->exec('USE `' . $name . '`');
    $check(count($pdo->query('SHOW TABLES')->fetchAll()) === 15, '15 C tables restored');
    foreach (['national_team' => 48, 'tournament_team' => 48, 'wc_match' => 104, 'match_story' => 8,
        'admin_user' => 1, 'project_team' => 1, 'project_member' => 4, 'project_document' => 19] as $table => $count) {
        $check((int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() === $count, 'deployment row count ' . $table);
    }
    $check((int) $pdo->query('SELECT COUNT(*) FROM tournament_team WHERE final_result_code IS NULL')->fetchColumn() === 0, 'final results restored');
    $check((int) $pdo->query('SELECT COUNT(*) FROM match_story WHERE is_published=1')->fetchColumn() === 8, 'published stories restored');
    $check((int) $pdo->query("SELECT COUNT(*) FROM tournament_team WHERE JSON_TYPE(profile_json)='OBJECT'")->fetchColumn() === 48, '48 profile JSON objects restored');
    $check((int) $pdo->query("SELECT COUNT(*) FROM tournament_team WHERE JSON_LENGTH(profile_json,'$.players')=3 AND JSON_UNQUOTE(JSON_EXTRACT(profile_json,'$.coach_name'))<>''")->fetchColumn() === 48, 'each profile has coach and three players');
    preg_match('/Generated password \(shown once\): (\S+)/', $output, $credential);
    $admin = $pdo->query('SELECT username,password_hash FROM admin_user')->fetch(PDO::FETCH_ASSOC);
    $check($admin['username'] === 'wcj_admin' && isset($credential[1])
        && password_verify($credential[1], $admin['password_hash']), 'generated local administrator credential');
    unset($credential, $output);
    $snapshot = static function () use ($pdo): string {
        $data = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $rows = array_map('json_encode', $pdo->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC));
            sort($rows); $data[$table] = $rows;
        }
        return hash('sha256', json_encode($data));
    };
    $before = $snapshot();
    [$status, $output, $error] = $run([PHP_BINARY, $console]);
    $check($status === 0, 'repeat deploy command ' . $error);
    $check($snapshot() === $before, 'repeat keeps every value, timestamp, administrator and document');
    $check(!str_contains($output, 'Generated password'), 'repeat preserves existing administrator');

    // Verify upgrades from old personal uploads, draft attachments and the retired internal guide.
    $aBundle = json_decode(file_get_contents($root . '/data/a-documents-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $cBundle = json_decode(file_get_contents($root . '/data/c-documents-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $superseded = array_merge($aBundle['superseded_documents'], $cBundle['superseded_documents']);
    $ownerA = $pdo->query("SELECT id,project_team_id FROM project_member WHERE display_name='卢苑'")->fetch(PDO::FETCH_ASSOC);
    $legacyInsert = $pdo->prepare('INSERT INTO project_document (project_team_id,member_id,document_type,title,relative_path,original_name,file_size) VALUES (?,?,?,?,?,?,?)');
    $retiredGuideId = null;
    foreach ($superseded as $entry) {
        $legacyInsert->execute([$ownerA['project_team_id'], $entry['document_type'] === 'PERSONAL' ? $ownerA['id'] : null,
            $entry['document_type'], $entry['title'], $entry['relative_path'], $entry['original_name'], $entry['file_size']]);
        if ($entry['title'] === '团队项目协作规范与接口约定 V1.1') {
            $retiredGuideId = $pdo->lastInsertId();
        }
    }
    $check($retiredGuideId !== null && (int) $pdo->query('SELECT COUNT(*) FROM project_document')->fetchColumn() === 19 + count($superseded),
        'older attachments registered, including the internal guide');
    [$status, $output, $error] = $run([PHP_BINARY, $console]);
    $check($status === 0 && $snapshot() === $before, 'legacy attachments replaced while all current records and other tables are preserved');
    $backups = glob($directory . '/backups/assignment-bundle-*/records.json');
    $backupFiles = [];
    foreach ($backups as $backup) {
        foreach (json_decode(file_get_contents($backup), true, 512, JSON_THROW_ON_ERROR)['documents'] as $record) {
            $backupFiles[$record['relative_path']] = dirname($backup) . '/' . basename($record['relative_path']);
        }
    }
    $check(count($backups) === 2 && count($backupFiles) === count($superseded), 'all old records backed up before replacement');
    foreach ($superseded as $entry) {
        $check(isset($backupFiles[$entry['relative_path']])
            && hash_file('sha256', $backupFiles[$entry['relative_path']]) === $entry['sha256']
            && hash_file('sha256', $root . '/data/' . $entry['relative_path']) === $entry['sha256'], 'old attachment retained and backup verified');
    }
    [$status] = $run([PHP_BINARY, $console]);
    $check($status === 0 && $snapshot() === $before && count(glob($directory . '/backups/assignment-bundle-*/records.json')) === 2, 'replacement is repeatable without duplicates or extra backups');

    $pdo->exec("UPDATE tournament SET name = CONCAT(name, '（后台修改）') WHERE year = 2026");
    $edited = $snapshot();
    $pdo->exec('ALTER TABLE project_team DROP COLUMN retired_document_paths');
    [$status, $output, $error] = $run([PHP_BINARY, $console]);
    $check($status === 0 && str_contains($output, '沿用已初始化的 2026 届赛事数据。')
        && $snapshot() === $edited, 'restart upgrades the older schema and keeps edited tournament data ' . $error);

    // HTTP 直接使用还原库，验证公开页面、资料下载及后台访问控制。
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $router = $directory . '/router.php';
    file_put_contents($router, '<?php define("YII_ENV", "prod"); define("YII_DEBUG", false);' . $bootstrap
        . '$config=require ' . var_export($root . '/config/web.php', true) . ';'
        . '$config["components"]["db"]["dsn"]=' . var_export($dsn, true) . ';'
        . '(new yii\web\Application($config))->run();');
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/web', $router],
        [0 => ['pipe', 'r'], 1 => ['file', $directory . '/server.log', 'a'], 2 => ['file', $directory . '/server.log', 'a']], $pipes, $root,
        null, ['bypass_shell' => true]);
    if (!is_resource($server)) { throw new RuntimeException('Preview server failed'); }
    fclose($pipes[0]);
    for ($attempt = 0; $attempt < 50; ++$attempt) {
        $socket = @fsockopen('127.0.0.1', $port);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    $client = curl_init();
    curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true]);
    foreach (['site/index', 'national-team/index', 'national-team/compare', 'insight/index',
        'wc-match/index', 'document/index', 'auth/login'] as $route) {
        curl_setopt($client, CURLOPT_URL, 'http://127.0.0.1:' . $port . '/index.php?r=' . $route);
        $html = curl_exec($client);
        $check($html !== false && (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 200, 'restored public route ' . $route);
    }
    $entryUrl = 'http://127.0.0.1:' . $port . '/index.php';
    curl_setopt($client, CURLOPT_URL, $entryUrl . '?r=project-team/index');
    $page = new DOMDocument();
    $page->loadHTML((string) curl_exec($client), LIBXML_NOERROR | LIBXML_NOWARNING);
    $query = new DOMXPath($page);
    $teamRows = '//section[contains(concat(" ", normalize-space(@class), " "), " project-team-documents ")]//article';
    $check($query->query($teamRows)->length === 6, 'team assignment list shows six entries');
    $presentation = $query->query($teamRows . '[h4[normalize-space(.)="项目展示"] or div/h4[normalize-space(.)="项目展示"]]');
    $check($presentation->length === 1 && $query->query('.//a', $presentation->item(0))->length === 2
        && str_contains($presentation->item(0)->textContent, '下载 PDF')
        && str_contains($presentation->item(0)->textContent, '下载 PPTX'), 'presentation formats share one row');
    $teamFiles = array_filter(array_merge($aBundle['documents'], $cBundle['documents']),
        static fn (array $file): bool => $file['document_type'] === 'TEAM');
    $entriesByName = array_column($teamFiles, null, 'original_name');
    $downloads = $query->query($teamRows . '//a');
    $check($downloads->length === 7, 'seven team attachment links');
    foreach ($downloads as $link) {
        $file = $entriesByName[$link->getAttribute('title')] ?? null;
        $check($file !== null, 'expected link label ' . $link->getAttribute('title'));
        curl_setopt($client, CURLOPT_URL, $entryUrl . '?' . parse_url($link->getAttribute('href'), PHP_URL_QUERY));
        $body = curl_exec($client);
        $check($body !== false && (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 200
            && strlen($body) === $file['file_size'] && hash('sha256', $body) === $file['sha256'], 'download bytes ' . $file['original_name']);
        unset($entriesByName[$file['original_name']]);
    }
    $check($entriesByName === [], 'every formal attachment is downloadable');
    curl_setopt($client, CURLOPT_URL, $entryUrl . '?r=document/download&id=' . $retiredGuideId);
    curl_exec($client);
    $check((int) curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 404, 'old link to internal guide removed');
    $champion = (int) $pdo->query("SELECT id FROM national_team WHERE fifa_code='ESP'")->fetchColumn();
    $runnerUp = (int) $pdo->query("SELECT id FROM national_team WHERE fifa_code='ARG'")->fetchColumn();
    foreach (['national-team/view&id=' . $champion, 'national-team/compare&left_id=' . $champion . '&right_id=' . $runnerUp] as $route) {
        curl_setopt($client, CURLOPT_URL, 'http://127.0.0.1:' . $port . '/index.php?r=' . $route);
        $html = curl_exec($client);
        $check($html !== false && (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 200 && str_contains($html, '冠军'),
            'restored sourced final result displayed ' . $route);
    }
    curl_setopt($client, CURLOPT_URL, 'http://127.0.0.1:' . $port . '/index.php?r=admin-story/index');
    curl_exec($client);
    $check((int) curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 403, 'restored backend requires login');
    curl_close($client);

    // 下架和替换内置作业只操作当前随机测试库与文件副本。
    $shadowData = $directory . '/attachment-test';
    yii\helpers\FileHelper::copyDirectory($root . '/data', $shadowData);
    $consoleConfig = (static fn () => require $root . '/config/console.php')();
    $consoleConfig['components']['db']['dsn'] = $dsn;
    $consoleConfig['runtimePath'] = $directory;
    new yii\console\Application($consoleConfig);
    Yii::setAlias('@app/data', $shadowData);
    $storage = new app\services\DocumentStorageService();
    $removed = app\models\ProjectDocument::findOne(['title' => '需求文档']);
    $check($removed !== null, 'bundled requirements are registered');
    $removedId = $removed->id;
    $removedPath = $storage->resolve($removed);
    $storage->delete($removed);
    $check(is_file($removedPath) && app\models\ProjectDocument::findOne($removedId) === null,
        'retiring a stock attachment leaves the shipped file in place');
    $replacement = app\models\ProjectDocument::findOne(['title' => '设计文档']);
    $originalPath = $storage->resolve($replacement);
    $upload = $directory . '/attachment-test-upload.txt';
    file_put_contents($upload, 'Temporary attachment replacement for restart verification.');
    $replacement->uploadFile = new yii\web\UploadedFile([
        'name' => 'replacement.txt', 'tempName' => $upload, 'size' => filesize($upload), 'error' => UPLOAD_ERR_OK,
    ]);
    $check($storage->save($replacement) && is_file($originalPath)
        && $storage->resolve($replacement) !== $originalPath, 'replacing a stock attachment leaves the original in place');
    $edited = $snapshot();
    [$status, , $error] = $run([PHP_BINARY, $console, $shadowData]);
    $check($status === 0 && $snapshot() === $edited, 'retired and replaced attachments stay removed after restart ' . $error);
    $missing = app\models\ProjectDocument::findOne(['title' => '用户手册']);
    $missingPath = $storage->resolve($missing);
    $check(unlink($missingPath) && $missing->delete() === 1, 'legacy removal simulated on the test copy');
    [$status, $output] = $run([PHP_BINARY, $console, $shadowData]);
    $check($status === 0 && str_contains($output, '本地缺少附件')
        && app\models\ProjectDocument::findOne(['title' => '用户手册']) === null,
        'restart succeeds with a warning when a legacy removal also erased the shipped file');
    Yii::setAlias('@app/data', null);
    Yii::$app->db->close();

    // 仅在另一个本次创建的空测试库模拟 DDL 中断，检查检查点续建及未知表保护。
    $pdo->exec('CREATE DATABASE `' . $recovery . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
    $pdo->exec('USE `' . $recovery . '`');
    $sql = file_get_contents($root . '/data/install.sql');
    preg_match('/CREATE TABLE `tournament` \([\s\S]*?\) ENGINE=InnoDB[^;]*;/', $sql, $first);
    $pdo->exec($first[0]);
    $dbConfig['dsn'] = preg_replace('/dbname=[^;]+/', 'dbname=' . $recovery, $config['dsn']);
    new yii\console\Application(['id' => 'deploy-test', 'basePath' => $root, 'runtimePath' => $directory, 'components' => ['db' => $dbConfig]]);
    $setup = new app\services\DatabaseSetupService();
    $failed = false;
    try { $setup->prepare(); } catch (RuntimeException $exception) { $failed = str_contains($exception->getMessage(), '检查点'); }
    $check($failed && count($pdo->query('SHOW TABLES')->fetchAll()) === 1, 'unknown partial schema preserved');
    $marker = $directory . '/deploy-schema-' . hash('sha256', $dbConfig['dsn']) . '.json';
    file_put_contents($marker, json_encode(['schema_sha256' => hash('sha256', $sql)]));
    $resumed = $setup->prepare();
    $check(count($resumed['created_tables']) === 14 && count($pdo->query('SHOW TABLES')->fetchAll()) === 15, 'own interrupted schema resumes');
    $check(!is_file($marker), 'completed schema checkpoint removed');
    $check($setup->prepare()['created_tables'] === [], 'existing complete schema preserved');
    $pdo->exec('CREATE TABLE test_only_unrelated (id INT)');
    $failed = false;
    try { $setup->prepare(); } catch (RuntimeException $exception) { $failed = str_contains($exception->getMessage(), '项目之外'); }
    $check($failed && count($pdo->query('SHOW TABLES')->fetchAll()) === 16, 'unrelated tables protected');
    echo "PASS {$assertions} real deployment/database checks\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (Yii::$app !== null && Yii::$app->has('db')) { Yii::$app->db->close(); }
    $pdo->exec('USE information_schema');
    foreach ([$name, $recovery] as $testDatabase) {
        $pdo->exec('DROP DATABASE IF EXISTS `' . $testDatabase . '`');
    }
    // runtime 内仅保留被忽略的测试日志供失败排查，删除含连接配置的辅助 PHP。
    foreach (glob($directory . '/*.php') as $file) { unlink($file); }
    if (isset($shadowData) && is_dir($shadowData)) { yii\helpers\FileHelper::removeDirectory($shadowData); }
    if (isset($upload) && is_file($upload)) { unlink($upload); }
    if (isset($configurationRoot) && is_dir($configurationRoot)) {
        foreach ([$configurationRoot . '/scripts/configure-local.php', $configurationRoot . '/config/db.local.php'] as $file) {
            if (is_file($file)) { unlink($file); }
        }
        rmdir($configurationRoot . '/scripts'); rmdir($configurationRoot . '/config'); rmdir($configurationRoot);
    }
    echo "Temporary deployment databases removed\n";
}
