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
        $out['asset_link'] = $error->privateDetails;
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
