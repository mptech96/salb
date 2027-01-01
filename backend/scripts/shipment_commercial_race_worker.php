<?php

use App\Services\EnterpriseInvoiceService;
use App\Services\WeighbridgeMutationService;
use App\Services\WeighbridgeService;
use App\Support\ApiExceptionMessage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\UomStageAProof;

require __DIR__.'/../vendor/autoload.php';
if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3339' || ! preg_match('/^sulb_ship_test_[a-f0-9]{16}$/D', getenv('DB_DATABASE') ?: '')) {
    exit(2);
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/../tests/Support/UomStageAProof.php';
UomStageAProof::guard();
if (DB::table('companies')->where('id', 1)->value('company_name') !== 'UOM lock only') {
    exit(2);
}
fwrite(STDOUT, 'READY '.DB::selectOne('SELECT CONNECTION_ID() id')->id."\n");
fflush(STDOUT);
try {
    if (($argv[1] ?? '') === 'delete-card') {
        app(WeighbridgeMutationService::class)->delete(1, (int) $argv[3], 1, 1);
    } elseif (($argv[1] ?? '') === 'weight') {
        app(WeighbridgeService::class)->recordWeight((int) $argv[3], ['company_id' => 1, 'branch_id' => 1, 'event_type' => 'EMPTY', 'weight_kg' => '1000', 'created_by' => 1]);
    } elseif (($argv[1] ?? '') === 'invoice') {
        app(EnterpriseInvoiceService::class)->saveDraft('PURCHASE', ['supplier_id' => 1, 'shipment_ids' => [(int) $argv[2]], 'invoice_date' => '2026-12-01', 'currency_code' => 'SAR'], 1, 1, 1);
    } else {
        exit(2);
    }fwrite(STDOUT, "SUCCESS\n");
} catch (Throwable $e) {
    fwrite(STDOUT, 'REJECTED '.ApiExceptionMessage::for($e)."\n");
    exit(1);
}
