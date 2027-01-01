<?php

/** No raw exception messages, SQL, arguments, environment or subscriber rows are logged. */
function commercialCheckpoint(string $stage): void
{
    if (! preg_match('/^[A-Z][A-Z0-9_]{1,95}$/D', $stage)) {
        throw new LogicException('COMMERCIAL_INVALID_DIAGNOSTIC_STAGE');
    }
    $GLOBALS['commercial_runtime_stage'] = $stage;
}
function commercialFailureSummary(Throwable $error, string $stage): array
{
    $message = $error->getMessage();
    $reason = preg_match('/^[A-Z][A-Z0-9_]{4,127}$/D', $message) ? $message : 'COMMERCIAL_PRIVATE_RUNTIME_FAILURE';
    if ($error instanceof PDOException) {
        $reason = 'COMMERCIAL_DATABASE_OPERATION_FAILED';
    } elseif ($error instanceof Error && preg_match('/^Call to undefined function [A-Za-z_\\\\][A-Za-z0-9_\\\\]*\(\)$/D', $message)) {
        $reason = 'COMMERCIAL_RUNTIME_DEPENDENCY_MISSING';
    }
    $out = ['stage' => preg_match('/^[A-Z][A-Z0-9_]{1,95}$/D', $stage) ? $stage : 'UNKNOWN', 'reason' => $reason,
        'error_type' => get_class($error), 'source_file' => basename($error->getFile()), 'source_line' => $error->getLine()];
    if ($error instanceof PDOException) {
        $state = $error->errorInfo[0] ?? (string) $error->getCode();
        if (preg_match('/^[A-Z0-9]{5}$/D', $state)) {
            $out['sqlstate'] = $state;
        }
        if (isset($error->errorInfo[1]) && is_numeric($error->errorInfo[1])) {
            $out['driver_code'] = (int) $error->errorInfo[1];
        }
    }

    if ($error instanceof CommercialAssetLinkFailure) {
        $details = $error->privateDetails;
        foreach (['source', 'target'] as $role) {
            $path = $details[$role] ?? null;
            if ($role === 'target' && $path === false && isset($details['source'],$details['raw_target'])) {
                $path = commercialAssetLexicalTarget($details['source'], $details['raw_target']);
            }
            if (! is_string($path)) {
                continue;
            }
            for ($depth = 0; $depth < 128; $depth++) {
                clearstatcache(true, $path);
                $stat = @lstat($path);
                $details['ownership_chain'][$role][] = $stat === false ? ['path' => $path, 'available' => false] : ['path' => $path, 'available' => true, 'uid' => $stat['uid'], 'gid' => $stat['gid'], 'mode' => sprintf('%04o', $stat['mode'] & 07777), 'is_link' => is_link($path), 'device' => $stat['dev'], 'inode' => $stat['ino']];
                $parent = dirname($path);
                if ($parent === $path) {
                    break;
                }$path = $parent;
            }
        }
        $out['asset_link'] = $details;
    }

    return $out;
}
function commercialPersistFailure(string $work, array $failure): bool
{
    if (PHP_OS_FAMILY !== 'Linux' || ! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        return false;
    }
    if (! preg_match('#^/home/mgye-api-sulb/sulb-commercial-[a-f0-9]{16}$#D', $work) || realpath($work) !== $work || is_link($work) || fileowner($work) !== 0 || (fileperms($work) & 0077) !== 0) {
        return false;
    }
    try {
        historyPrivateJson($work.'/failure-'.bin2hex(random_bytes(8)).'.json', $failure + ['recorded_unix' => time()]);

        return true;
    } catch (Throwable $ignored) {
        return false;
    }
}
