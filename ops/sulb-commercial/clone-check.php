<?php

use App\Services\EnterpriseInvoiceService;
use App\Services\ShipmentService;
use App\Support\ReleaseWriteFence;

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/../sulb-rc/history-native-context.php';
require_once __DIR__.'/financial-smoke.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
try {
    commercialRequire(count($argv) === 3 && in_array($argv[1], ['old-boot', 'financial-smoke'], true), 'COMMERCIAL_CLONE_MODE_REQUIRED');
    $work = $argv[2];
    $c = commercialPrivate($work.'/commercial-old-boot-context.json');
    verifyHistoryNativeContext($c['native_context'], $c['socket'], $c['datadir']);
    $db = new PDO('mysql:unix_socket='.$c['socket'].';dbname='.$c['database'], 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true]);
    commercialRequire($c['database'] !== 'sulbprod' && rtrim($db->query('SELECT @@datadir')->fetchColumn(), '/') === $c['datadir'], 'COMMERCIAL_OWNED_CLONE_REQUIRED');
    $root = $argv[1] === 'old-boot' ? $c['old_root'] : dirname(__DIR__, 2).'/backend';
    foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_CONFIG_CACHE' => $work.'/no-config.php', 'APP_ROUTES_CACHE' => $work.'/no-routes.php', 'DB_URL' => '', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_DATABASE' => $c['database'], 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SOCKET' => $c['socket'], 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $k => $v) {
        putenv($k.'='.$v);
    }
    $loader = require $root.'/vendor/autoload.php';
    $loader->setPsr4('App\\', [$root.'/app/']);
    foreach ($loader->getClassMap() as $class => $file) {
        if (str_starts_with($class, 'App\\')) {
            $target = $root.'/app/'.substr(str_replace('\\', '/', $class), 4).'.php';
            if (is_file($target)) {
                $loader->addClassMap([$class => $target]);
            }
        }
    }ReleaseWriteFence::permitOwnedQa($db, $c['native_context'], $c['socket'], $c['datadir'], $c['database']);
    $app = commercialBootstrap($root, $db);
    $proof = commercialPrivate($work.'/history-result.json');
    if ($argv[1] === 'old-boot') {
        $db->exec('START TRANSACTION READ ONLY');
        commercialIntegrity($db);
        commercialRequire(commercialNoNewMeanings($db), 'COMMERCIAL_OLD_CODE_NEW_DATA_BLOCKED');
        $app->make(ShipmentService::class);
        $app->make(EnterpriseInvoiceService::class);
        $db->rollBack();
        $proof['old_code_boot_after_schema'] = 'PASS';
    } else {
        $proof = array_merge($proof, commercialFinancialSmoke($app));
    }
    // Retain prior intermediate proof as evidence, never overwrite an original source artifact.
    rename($work.'/history-result.json', $work.'/history-result-before-'.$argv[1].'.json');
    historyPrivateJson($work.'/history-result.json', $proof);
    echo json_encode(['clone_step' => $argv[1], 'result' => 'PASS', 'production_connected' => false]).PHP_EOL;
    exit(0);
} catch (Throwable$e) {
    echo json_encode(['clone_step' => $argv[1] ?? null, 'result' => 'BLOCKED', 'reason' => preg_match('/^[A-Z0-9_]+$/D', $e->getMessage()) ? $e->getMessage() : 'COMMERCIAL_PRIVATE_CLONE_FAILURE', 'production_connected' => false]).PHP_EOL;
    exit(78);
}
