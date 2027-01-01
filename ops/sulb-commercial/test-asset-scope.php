<?php

require_once __DIR__.'/asset-scope.php';
require_once __DIR__.'/diagnostics.php';
require_once __DIR__.'/../sulb-rc/asset-backup.php';
if (PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0) {
    echo "asset_scope_tests=LINUX_ROOT_REQUIRED\n";
    exit(78);
}
$tests = 0;
$assertions = 0;
function checkAsset($ok): void
{
    global $assertions;
    if (! $ok) {
        throw new RuntimeException('ASSET_TEST_ASSERTION');
    }$assertions++;
}
function fixtureAsset(): array
{
    $base = sys_get_temp_dir().'/sulb-asset-scope-'.bin2hex(random_bytes(8));
    mkdir($base, 0700);
    $home = $base.'/site';
    $root = $home.'/htdocs/api';
    mkdir($root.'/public', 0700, true);
    mkdir($root.'/storage/app/public', 0700, true);
    file_put_contents($root.'/storage/app/public/customer.txt', 'synthetic attachment');
    symlink($root.'/storage/app/public', $root.'/public/storage');

    return [$base, ['name' => 'backend', 'root' => $root, 'home' => $home, 'uid' => 0, 'gid' => 0]];
}
function externalizeAsset(array $site): string
{
    mkdir($site['home'].'/shared', 0700);
    $target = $site['home'].'/shared/storage';
    rename($site['root'].'/storage', $target);
    symlink($target, $site['root'].'/storage');

    return $target;
}
function removeAssetFixture(string $base): void
{
    if (! preg_match('#^'.preg_quote(sys_get_temp_dir(), '#').'/sulb-asset-scope-[a-f0-9]{16}$#D', $base) || realpath($base) !== $base) {
        throw new RuntimeException('FIXTURE_SCOPE');
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) {
        $p = $entry->getPathname();
        if (is_link($p) || ! is_dir($p)) {
            unlink($p);
        } else {
            rmdir($p);
        }
    }rmdir($base);
}
function caseAsset(callable $fn): void
{
    global $tests;
    [$base,$site] = fixtureAsset();
    try {
        $fn($site, $base);
        $tests++;
    } finally {
        removeAssetFixture($base);
    }
}
function rejectAsset(callable $fn, string $code): Throwable
{
    try {
        $fn();
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== $code) {
            throw new RuntimeException('ASSET_TEST_EXPECTED_'.$code.'_ACTUAL_'.$e->getMessage());
        }
        checkAsset($e->getMessage() === $code);

        return $e;
    }throw new RuntimeException('EXPECTED_ASSET_REFUSAL');
}
caseAsset(function ($s) {
    $p = commercialAssetScope([$s]);
    checkAsset(count($p['sites']['backend']['roots']) === 1);
    checkAsset($p['sites']['backend']['bytes'] === strlen('synthetic attachment'));
    checkAsset($p['sites']['backend']['links'][0]['classification'] === 'INTERNAL_ALREADY_COVERED');
});
caseAsset(function ($s, $base) {
    $target = externalizeAsset($s);
    $p = commercialAssetScope([$s]);
    checkAsset(count($p['sites']['backend']['roots']) === 2);
    checkAsset($p['sites']['backend']['bytes'] === strlen('synthetic attachment'));
    checkAsset(in_array('LARAVEL_STORAGE_ROOT', array_column($p['sites']['backend']['links'], 'classification'), true));
    $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
    captureReleaseAssets($s['root'], $base.'/assets.enc', $key, $base.'/tar.log', $p);
    verifyReleaseAssets($base.'/assets.enc', $key, $base.'/tar.log');
    $gzip = fopen($base.'/assets.tar.gz', 'xb');
    streamReleaseAssets($base.'/assets.enc', $key, $gzip);
    fclose($gzip);
    $process = proc_open(['tar', '-xOzf', $base.'/assets.tar.gz', 'shared/storage/app/public/customer.txt'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $base.'/tar.log', 'a']], $pipes);
    $contents = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    checkAsset(proc_close($process) === 0 && $contents === 'synthetic attachment');
    checkAsset(is_link($s['root'].'/storage') && realpath($s['root'].'/storage') === $target);
    sodium_memzero($key);
});
caseAsset(function ($s) {
    mkdir($s['home'].'/unrelated', 0700);
    symlink($s['home'].'/unrelated', $s['root'].'/public/other');
    $e = rejectAsset(fn () => commercialAssetScope([$s]), 'RELEASE_EXTERNAL_BACKUP_SYMLINK_REQUIRES_REVIEW');
    checkAsset($e instanceof CommercialAssetLinkFailure && $e->privateDetails['source'] === $s['root'].'/public/other');
    checkAsset($e->privateDetails['target'] === $s['home'].'/unrelated');
    checkAsset(is_link($s['root'].'/public/other'));
});
caseAsset(function ($s, $base) {
    mkdir($base.'/outside/storage/app/public', 0700, true);
    rename($s['root'].'/storage', $s['home'].'/retained');
    symlink($base.'/outside/storage', $s['root'].'/storage');
    rejectAsset(fn () => commercialAssetScope([$s]), 'COMMERCIAL_ASSET_TARGET_OUTSIDE_SITE_HOME');
});
caseAsset(function ($s) {
    unlink($s['root'].'/public/storage');
    symlink($s['root'].'/public/storage', $s['root'].'/public/storage');
    rejectAsset(fn () => commercialAssetScope([$s]), 'COMMERCIAL_ASSET_LINK_UNRESOLVED');
});
caseAsset(function ($s) {
    mkdir($s['root'].'/a');
    mkdir($s['root'].'/b');
    symlink($s['root'].'/b', $s['root'].'/a/next');
    symlink($s['root'].'/a', $s['root'].'/b/next');
    rejectAsset(fn () => commercialAssetScope([$s]), 'COMMERCIAL_ASSET_LINK_CYCLE');
});
caseAsset(function ($s) {
    unlink($s['root'].'/public/storage');
    symlink($s['root'].'/missing', $s['root'].'/public/storage');
    $e = rejectAsset(fn () => commercialAssetScope([$s]), 'COMMERCIAL_ASSET_LINK_UNRESOLVED');
    checkAsset($e->privateDetails['target'] === false);
});
caseAsset(function ($s) {
    externalizeAsset($s);
    lchown($s['root'].'/storage', 60001);
    rejectAsset(fn () => commercialAssetScope([$s]), 'COMMERCIAL_ASSET_LINK_OWNER_REQUIRED');
});
caseAsset(function ($s) {
    externalizeAsset($s);
    chmod($s['home'].'/shared', 0777);
    $error = rejectAsset(fn () => commercialAssetScope([$s]), 'COMMERCIAL_ASSET_PATH_OWNERSHIP_REQUIRED');
    $failure = commercialFailureSummary($error, 'BACKUP_REVIEW_ASSET_LINKS');
    $chain = $failure['asset_link']['ownership_chain']['target'];
    $row = array_values(array_filter($chain, fn ($entry) => $entry['path'] === $s['home'].'/shared'))[0];
    checkAsset($row['uid'] === 0 && $row['mode'] === '0777');
});
caseAsset(function ($s) {
    externalizeAsset($s);
    $p = commercialAssetScope([$s]);
    mkdir($s['home'].'/other/storage/app/public', 0700, true);
    unlink($s['root'].'/storage');
    symlink($s['home'].'/other/storage', $s['root'].'/storage');
    rejectAsset(fn () => commercialAssetTarArguments($s['root'], $p), 'COMMERCIAL_ASSET_SCOPE_DRIFT');
});
caseAsset(function ($s) {
    $target = externalizeAsset($s);
    posix_mkfifo($target.'/pipe', 0600);
    rejectAsset(fn () => commercialAssetScope([$s]), 'COMMERCIAL_ASSET_SPECIAL_FILE_REJECTED');
});
caseAsset(function ($s) {
    mkdir($s['root'].'/storage/logs');
    file_put_contents($s['root'].'/storage/logs/live.log', 'before');
    $p = commercialAssetScope([$s]);
    file_put_contents($s['root'].'/storage/logs/live.log', 'after', FILE_APPEND);
    checkAsset(commercialAssetScope([$s]) === $p);
});
caseAsset(function ($s) {
    $s['name'] = 'frontend';
    externalizeAsset($s);
    rejectAsset(fn () => commercialAssetScope([$s]), 'RELEASE_EXTERNAL_BACKUP_SYMLINK_REQUIRES_REVIEW');
});
caseAsset(function ($s) {
    $target = externalizeAsset($s);
    mkdir($target.'/private');
    symlink($target.'/private', $target.'/app/public/sibling');
    $p = commercialAssetScope([$s]);
    checkAsset(count($p['sites']['backend']['roots']) === 2);
});
caseAsset(function ($s) {
    $target = externalizeAsset($s);
    unlink($s['root'].'/public/storage');
    symlink('../storage/app/public', $s['root'].'/public/storage');
    checkAsset(count(commercialAssetScope([$s])['sites']['backend']['roots']) === 2);
});
echo json_encode(['asset_scope_tests' => 'PASS', 'tests' => $tests, 'assertions' => $assertions, 'database_connections' => 0, 'production_changes' => false]).PHP_EOL;
