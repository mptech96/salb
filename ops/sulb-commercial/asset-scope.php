<?php

/** Narrow Laravel storage aliases only. No symlink dereference in tar, no production edits. */
final class CommercialAssetLinkFailure extends RuntimeException
{
    public function __construct(string $reason, public array $privateDetails)
    {
        parent::__construct($reason);
    }
}
function commercialAssetFacts(string $path): array
{
    clearstatcache(true, $path);
    $s = @lstat($path);
    if ($s === false) {
        throw new RuntimeException('COMMERCIAL_ASSET_PATH_MISSING');
    }

    return ['path' => $path, 'uid' => $s['uid'], 'gid' => $s['gid'], 'mode' => $s['mode'] & 07777, 'device' => $s['dev'], 'inode' => $s['ino'], 'links' => $s['nlink'], 'size' => $s['size'], 'mtime' => $s['mtime'], 'ctime' => $s['ctime']];
}
function commercialAssetInside(string $path, string $root): bool
{
    return $path === $root || str_starts_with($path, $root.'/');
}
function commercialAssetLexicalTarget(string $source, string $raw): string
{
    $path = str_starts_with($raw, '/') ? $raw : dirname($source).'/'.$raw;
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }if ($part === '..') {
            array_pop($parts);

            continue;
        }$parts[] = $part;
    }

    return '/'.implode('/', $parts);
}
function commercialAssetTrustedPath(string $path, array $site): array
{
    if (! commercialAssetInside($path, $site['home'])) {
        throw new RuntimeException('COMMERCIAL_ASSET_TARGET_OUTSIDE_SITE_HOME');
    }
    $chain = [];
    $current = $path;
    while (true) {
        $s = commercialAssetFacts($current);
        $chain[] = $s;
        if (is_link($current) || ! in_array($s['uid'], [0, $site['uid']], true) || ($s['mode'] & 0002) || (($s['mode'] & 0020) && ! in_array($s['gid'], [0, $site['gid']], true))) {
            throw new RuntimeException('COMMERCIAL_ASSET_PATH_OWNERSHIP_REQUIRED');
        }
        if ($current === $site['home']) {
            break;
        }
        $current = dirname($current);
    }

    return $chain;
}
function commercialAssetScope(array $sites): array
{
    clearstatcache(true);
    $scope = ['format' => 'SULB_COMMERCIAL_ASSETS_V1', 'sites' => []];
    foreach ($sites as $site) {
        $root = $site['root'];
        $home = $site['home'];
        if (realpath($root) !== $root || realpath($home) !== $home || ! is_dir($root) || is_link($root)) {
            throw new RuntimeException('COMMERCIAL_ASSET_CANONICAL_ROOT_REQUIRED');
        }
        commercialAssetTrustedPath($root, $site);
        $queue = [$root];
        $visited = [];
        $files = [];
        $links = [];
        $edges = [];
        $extra = [];
        $bytes = 0;
        $entries = 0;
        while ($queue) {
            $scan = array_shift($queue);
            if (isset($visited[$scan])) {
                continue;
            }$visited[$scan] = true;
            $skip = [$root.'/storage/logs', $root.'/storage/framework/cache', $root.'/.next/cache'];
            if ($scan !== $root && basename($scan) === 'storage') {
                array_push($skip, $scan.'/logs', $scan.'/framework/cache');
            }
            $filter = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($scan, FilesystemIterator::SKIP_DOTS), fn ($entry) => ! in_array($entry->getPathname(), $skip, true));
            $it = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it as $entry) {
                $p = $entry->getPathname();
                if (isset($files[$p])) {
                    continue;
                }
                if (++$entries > 250000 || $it->getDepth() > 128) {
                    throw new RuntimeException('COMMERCIAL_ASSET_ENTRY_LIMIT');
                }
                $s = commercialAssetFacts($p);
                $files[$p] = hash('sha256', json_encode($s, JSON_THROW_ON_ERROR));
                if ($s['device'] !== commercialAssetFacts($home)['device']) {
                    throw new RuntimeException('RELEASE_BACKUP_NESTED_FILESYSTEM_REVIEW');
                }
                if (is_link($p)) {
                    $target = @realpath($p);
                    $row = ['source' => $p, 'link' => $s, 'raw_target' => readlink($p), 'target' => $target, 'classification' => 'UNREVIEWED'];
                    try {
                        if (! in_array($s['uid'], [0, $site['uid']], true)) {
                            throw new RuntimeException('COMMERCIAL_ASSET_LINK_OWNER_REQUIRED');
                        }
                        $row['source_parent_chain'] = commercialAssetTrustedPath(dirname($p), $site);
                        if ($target === false) {
                            throw new RuntimeException('COMMERCIAL_ASSET_LINK_UNRESOLVED');
                        }
                        $coveredStorage = false;
                        if ($scan !== $root) {
                            foreach (array_keys($extra) as $qualified) {
                                if (commercialAssetInside($target, $qualified)) {
                                    $coveredStorage = true;
                                }
                            }
                        }
                        if (commercialAssetInside($target, $scan) || commercialAssetInside($target, $root) || $coveredStorage) {
                            $row['classification'] = 'INTERNAL_ALREADY_COVERED';
                        } else {
                            if ($site['name'] !== 'backend') {
                                throw new RuntimeException('RELEASE_EXTERNAL_BACKUP_SYMLINK_REQUIRES_REVIEW');
                            }
                            $storage = @realpath($root.'/storage');
                            $public = @realpath($root.'/storage/app/public');
                            $rootAlias = $p === $root.'/storage' && $target === $storage && basename($target) === 'storage';
                            $publicAlias = $p === $root.'/public/storage' && $target === $public;
                            $lexical = commercialAssetLexicalTarget($p, $row['raw_target']);
                            if (($rootAlias && $lexical !== $target) || ($publicAlias && ! in_array($lexical, [$root.'/storage/app/public', $target], true))) {
                                throw new RuntimeException('COMMERCIAL_ASSET_INDIRECT_LINK_REQUIRES_REVIEW');
                            }
                            if (! $rootAlias && ! $publicAlias) {
                                throw new RuntimeException('RELEASE_EXTERNAL_BACKUP_SYMLINK_REQUIRES_REVIEW');
                            }
                            if (! is_dir($target)) {
                                throw new RuntimeException('COMMERCIAL_ASSET_STORAGE_DIRECTORY_REQUIRED');
                            }
                            $row['target_chain'] = commercialAssetTrustedPath($target, $site);
                            $row['classification'] = $rootAlias ? 'LARAVEL_STORAGE_ROOT' : 'LARAVEL_PUBLIC_STORAGE';
                            $extra[$target] = true;
                            $queue[] = $target;
                        }
                        if (is_dir($target)) {
                            $edges[dirname($p)][] = $target;
                        }
                        $links[] = $row;
                    } catch (Throwable $e) {
                        $row['reason'] = $e->getMessage();
                        throw new CommercialAssetLinkFailure($e->getMessage(), $row);
                    }

                    continue;
                }
                if (is_dir($p)) {
                    $edges[dirname($p)][] = $p;

                    continue;
                }
                if (! is_file($p)) {
                    throw new RuntimeException('COMMERCIAL_ASSET_SPECIAL_FILE_REJECTED');
                }
                if (! commercialAssetInside($p, $root)) {
                    commercialAssetTrustedPath($p, $site);
                    if ($s['links'] !== 1) {
                        throw new RuntimeException('COMMERCIAL_ASSET_EXTERNAL_HARDLINK_REJECTED');
                    }
                }
                $bytes += $s['size'];
            }
            $files[$scan] = hash('sha256', json_encode(commercialAssetFacts($scan), JSON_THROW_ON_ERROR));
        }
        // Detect ancestor and multi-directory link cycles without traversing any link.
        $colors = [];
        $visit = function ($node, $depth = 0) use (&$visit, &$colors, $edges) {
            if (($colors[$node] ?? 0) === 1) {
                throw new RuntimeException('COMMERCIAL_ASSET_LINK_CYCLE');
            }
            if (($colors[$node] ?? 0) === 2) {
                return;
            }if ($depth > 256) {
                throw new RuntimeException('COMMERCIAL_ASSET_ENTRY_LIMIT');
            }
            $colors[$node] = 1;
            foreach ($edges[$node] ?? [] as $next) {
                $visit($next, $depth + 1);
            }$colors[$node] = 2;
        };
        foreach (array_keys($edges) as $node) {
            $visit($node);
        }
        $roots = [$root];
        $targets = array_keys($extra);
        usort($targets, fn ($a, $b) => strlen($a) <=> strlen($b));
        foreach ($targets as $target) {
            $covered = false;
            foreach ($roots as $prior) {
                if (commercialAssetInside($target, $prior)) {
                    $covered = true;
                }
            }if (! $covered) {
                $roots[] = $target;
            }
        }
        ksort($files);
        $scope['sites'][$site['name']] = ['site' => $site, 'roots' => $roots, 'links' => $links, 'entry_count' => count($files), 'inventory_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)), 'bytes' => $bytes];
    }

    return $scope;
}
function commercialAssetTarArguments(string $source, array $scope): array
{
    $sites = array_column(array_values($scope['sites']), 'site');
    $now = commercialAssetScope($sites);
    if ($now !== $scope) {
        throw new RuntimeException('COMMERCIAL_ASSET_SCOPE_DRIFT');
    }
    foreach ($scope['sites'] as $row) {
        if ($row['site']['root'] !== $source) {
            continue;
        }
        $home = $row['site']['home'];
        $args = ['tar', '--one-file-system'];
        foreach ($row['roots'] as $root) {
            $relative = substr($root, strlen($home) + 1);
            if ($root === $source) {
                foreach (['storage/logs', 'storage/framework/cache', '.next/cache'] as $exclude) {
                    $args[] = '--exclude='.$relative.'/'.$exclude;
                }
            } elseif (basename($root) === 'storage') {
                foreach (['logs', 'framework/cache'] as $exclude) {
                    $args[] = '--exclude='.$relative.'/'.$exclude;
                }
            }
        }
        array_push($args, '-czf', '-', '-C', $home, '--');
        foreach ($row['roots'] as $root) {
            $args[] = substr($root, strlen($home) + 1);
        }

        return $args;
    }
    throw new RuntimeException('COMMERCIAL_ASSET_SOURCE_NOT_QUALIFIED');
}
function commercialLiveAssetScope(): array
{
    $parent = lstat('/home');
    if (! $parent || is_link('/home') || $parent['uid'] !== 0 || ($parent['mode'] & 0022)) {
        throw new RuntimeException('COMMERCIAL_ASSET_HOME_PARENT_UNTRUSTED');
    }
    $sites = [];
    foreach (['backend' => ['mgye-api-sulb', COMMERCIAL_BACK], 'frontend' => ['mgye-sulb', COMMERCIAL_FRONT]] as $name => [$user,$root]) {
        $u = posix_getpwnam($user);
        if (! $u) {
            throw new RuntimeException('COMMERCIAL_ASSET_SITE_USER_REQUIRED');
        }
        $group = posix_getgrgid($u['gid']);
        if (! $group || array_diff($group['members'], ['root', $user])) {
            throw new RuntimeException('COMMERCIAL_ASSET_SITE_GROUP_UNTRUSTED');
        }
        $sites[] = ['name' => $name, 'root' => $root, 'home' => '/home/'.$user, 'uid' => $u['uid'], 'gid' => $u['gid']];
    }

    return commercialAssetScope($sites);
}
