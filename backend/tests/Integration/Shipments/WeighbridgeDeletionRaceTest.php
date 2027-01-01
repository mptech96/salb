<?php

namespace Tests\Integration\Shipments;

use App\Services\EnterpriseInvoiceService;
use App\Services\ShipmentService;
use App\Services\WeighbridgeMutationService;
use App\Services\WeighbridgeService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;

final class WeighbridgeDeletionRaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';
        SyntheticShipmentCommercialFixture::install(true);
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    private function source(): array
    {
        $sid = app(ShipmentService::class)->save(['branch_id' => 1, 'shipment_type' => 'PURCHASE', 'shipment_date' => '2026-12-01', 'supplier_id' => 1, 'currency_code' => 'SAR'], 1, 1, 1);
        $card = DB::table('weighbridge_cards')->insertGetId(['company_id' => 1, 'branch_id' => 1, 'shipment_id' => $sid, 'item_id' => 2, 'card_number' => 'QA-RACE', 'opened_at' => '2026-12-01 08:00:00', 'status' => 'CLOSED', 'net_weight_kg' => 10]);
        app(WeighbridgeService::class)->syncShipmentItemsFromCards($sid);
        DB::table('shipments')->where('id', $sid)->update(['commercial_status' => 'READY', 'status' => 'READY']);

        return [$sid, $card];
    }

    private function waiting(string $operation, int $shipment, int $card): Process
    {
        $child = new Process([PHP_BINARY, base_path('scripts/shipment_commercial_race_worker.php'), $operation, (string) $shipment, (string) $card], base_path());
        $child->setTimeout(25);
        $child->start();
        try {
            $until = microtime(true) + 8;
            while (! str_contains($child->getOutput(), 'READY') && $child->isRunning() && microtime(true) < $until) {
                usleep(10000);
            }self::assertSame(1, preg_match('/READY (\d+)/', $child->getOutput(), $match), $child->getOutput().$child->getErrorOutput());
            $observer = new \PDO('mysql:host=127.0.0.1;port=3339;charset=utf8mb4', 'root', '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $query = $observer->prepare('SELECT COUNT(*) FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID=w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID=?');
            $waiting = false;
            $until = microtime(true) + 8;
            do {
                $query->execute([(int) $match[1]]);
                $waiting = (int) $query->fetchColumn() > 0;
                if ($waiting) {
                    break;
                }usleep(10000);
            } while ($child->isRunning() && microtime(true) < $until);
            self::assertTrue($waiting, 'Actual InnoDB wait required: '.$child->getOutput().$child->getErrorOutput());

            return $child;
        } catch (\Throwable $e) {
            $child->stop(1);
            throw $e;
        }
    }

    public function test_invoice_wins_then_waiting_card_delete_is_rejected_without_losing_card(): void
    {
        [$sid,$card] = $this->source();
        $child = null;
        DB::beginTransaction();
        try {
            app(EnterpriseInvoiceService::class)->saveDraft('PURCHASE', ['supplier_id' => 1, 'shipment_ids' => [$sid], 'invoice_date' => '2026-12-01', 'currency_code' => 'SAR'], 1, 1, 1);
            $child = $this->waiting('delete-card', $sid, $card);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($child) {
                $child->stop(1);
            }throw $e;
        }$child->wait();
        self::assertSame(1, $child->getExitCode(), $child->getOutput().$child->getErrorOutput());
        self::assertSame(1, DB::table('weighbridge_cards')->count());
        self::assertSame(1, DB::table('invoice_shipment_links')->count());
        self::assertSame(0, DB::table('audit_logs')->where('module_name', 'WEIGHBRIDGE')->count());
    }

    public function test_card_delete_wins_then_waiting_invoice_cannot_use_stale_ready_or_weight(): void
    {
        [$sid,$card] = $this->source();
        $child = null;
        DB::beginTransaction();
        try {
            DB::table('shipments')->where('id', $sid)->lockForUpdate()->first();
            $child = $this->waiting('invoice', $sid, $card);
            app(WeighbridgeMutationService::class)->delete(1, $card, 1, 1);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($child) {
                $child->stop(1);
            }throw $e;
        }$child->wait();
        self::assertSame(1, $child->getExitCode(), $child->getOutput().$child->getErrorOutput());
        self::assertSame(0, DB::table('purchase_invoices')->count());
        self::assertSame(0, DB::table('invoice_shipment_links')->count());
        self::assertSame(0, DB::table('weighbridge_cards')->count());
        self::assertSame('DRAFT', DB::table('shipments')->where('id', $sid)->value('commercial_status'));
        self::assertSame('0.000', DB::table('shipment_items')->where('shipment_id', $sid)->value('accepted_qty_kg'));
    }

    public function test_deleted_card_cannot_receive_a_waiting_weight(): void
    {
        [$sid,$card] = $this->source();
        DB::table('shipments')->where('id', $sid)->update(['commercial_status' => 'DRAFT', 'status' => 'DRAFT']);
        DB::table('weighbridge_cards')->where('id', $card)->update(['status' => 'OPEN']);
        $child = null;
        DB::beginTransaction();
        try {
            DB::table('shipments')->where('id', $sid)->lockForUpdate()->first();
            $child = $this->waiting('weight', $sid, $card);
            app(WeighbridgeMutationService::class)->delete(1, $card, 1, 1);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($child) {
                $child->stop(1);
            }throw $e;
        }
        $child->wait();
        self::assertSame(1, $child->getExitCode(), $child->getOutput().$child->getErrorOutput());
        self::assertSame(0, DB::table('weighbridge_cards')->count());
        self::assertSame(0, DB::table('shipment_weights')->count());
    }
}
