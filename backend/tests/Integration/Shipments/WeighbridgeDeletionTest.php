<?php

namespace Tests\Integration\Shipments;

use App\Services\ShipmentCommercialPolicy;
use App\Services\ShipmentService;
use App\Services\WeighbridgeMutationService;
use App\Services\WeighbridgeService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;

final class WeighbridgeDeletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';
        SyntheticShipmentCommercialFixture::install();
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    private function card(bool $closed = true, ?int $shipment = null): int
    {
        return DB::table('weighbridge_cards')->insertGetId(['company_id' => 1, 'branch_id' => 1, 'shipment_id' => $shipment, 'card_number' => 'LOCAL-'.bin2hex(random_bytes(4)), 'item_id' => 2, 'opened_at' => '2026-12-01 08:00:00', 'status' => $closed ? 'CLOSED' : 'OPEN', 'net_weight_kg' => $closed ? '10' : '0', 'loaded_weight_kg' => $closed ? '20' : '0', 'empty_weight_kg' => $closed ? '10' : '0']);
    }

    private function shipment(): int
    {
        return app(ShipmentService::class)->save(['branch_id' => 1, 'shipment_type' => 'PURCHASE', 'shipment_date' => '2026-12-01', 'supplier_id' => 1, 'currency_code' => 'SAR'], 1, 1, 1);
    }

    public function test_open_unassigned_card_is_physically_deleted_with_readings_and_audit(): void
    {
        $id = $this->card(false);
        DB::table('shipment_weights')->insert(['company_id' => 1, 'branch_id' => 1, 'weighbridge_card_id' => $id, 'event_type' => 'LOADED', 'effective_weight_type' => 'LOADED', 'weight_kg' => 20, 'recorded_at' => '2026-12-01 08:00:00']);
        app(WeighbridgeMutationService::class)->delete(1, $id, 1, 1);
        self::assertSame(0, DB::table('weighbridge_cards')->count());
        self::assertSame(0, DB::table('shipment_weights')->count());
        self::assertSame(1, DB::table('audit_logs')->where('action_type', 'DELETE')->count());
    }

    public function test_closed_card_deletion_recalculates_remaining_weights_prices_and_resets_ready(): void
    {
        $sid = $this->shipment();
        $a = $this->card(true, $sid);
        $b = $this->card(true, $sid);
        app(WeighbridgeService::class)->aggregateShipment($sid);
        app(WeighbridgeService::class)->syncShipmentItemsFromCards($sid);
        $item = DB::table('shipment_items')->where('shipment_id', $sid)->first();
        DB::table('shipment_items')->where('id', $item->id)->update(['unit_price_per_kg' => 2, 'unit_price' => 2000]);
        DB::table('shipments')->where('id', $sid)->update(['commercial_status' => 'READY', 'status' => 'READY']);
        $result = app(WeighbridgeMutationService::class)->delete(1, $a, 1, 1);
        $saved = DB::table('shipment_items')->where('id', $item->id)->first();
        self::assertSame('10.000', $saved->gross_qty_kg);
        self::assertSame('20.000', $saved->total_before_vat);
        self::assertSame('20.000', $saved->base_total_before_vat);
        self::assertSame('DRAFT', $result['shipment']['shipment']->commercial_status);
        self::assertSame($b, (int) DB::table('weighbridge_cards')->value('id'));
        app(WeighbridgeMutationService::class)->delete(1, $b, 1, 1);
        self::assertSame('0.000', DB::table('shipment_items')->where('id', $item->id)->value('gross_qty_kg'));
        self::assertSame('0.000', DB::table('shipments')->where('id', $sid)->value('physical_net_weight_kg'));
        self::assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_draft_invoice_link_prevents_card_deletion_without_partial_effect(): void
    {
        $sid = $this->shipment();
        $id = $this->card(true, $sid);
        DB::table('invoice_shipment_links')->insert(['company_id' => 1, 'branch_id' => 1, 'invoice_type' => 'PURCHASE', 'invoice_id' => 12, 'shipment_id' => $sid]);
        try {
            app(WeighbridgeMutationService::class)->delete(1, $id, 1, 1);
            self::fail('Invoice link bypassed');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('فاتورة', $e->getMessage());
        }self::assertSame(1, DB::table('weighbridge_cards')->count());
        self::assertSame(0, DB::table('audit_logs')->where('module_name', 'WEIGHBRIDGE')->count());
    }

    public function test_other_company_or_branch_cannot_delete_card(): void
    {
        $id = $this->card();
        foreach ([[2, 2], [1, 2]] as [$company,$branch]) {
            try {
                app(WeighbridgeMutationService::class)->delete($company, $id, 1, $branch);
                self::fail('Scope bypassed');
            } catch (\RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }self::assertSame(1, DB::table('weighbridge_cards')->count());
    }

    public function test_unknown_foreign_key_reference_and_stock_effect_prevent_deletion(): void
    {
        $id = $this->card();
        Schema::create('qa_card_effect', function ($t) {
            $t->id();
            $t->unsignedBigInteger('card_ref');
            $t->foreign('card_ref')->references('id')->on('weighbridge_cards');
        });
        DB::table('qa_card_effect')->insert(['card_ref' => $id]);
        try {
            app(WeighbridgeMutationService::class)->delete(1, $id, 1, 1);
            self::fail('FK effect bypassed');
        } catch (\RuntimeException $e) {
            self::assertNotEmpty($e->getMessage());
        }self::assertSame(1, DB::table('weighbridge_cards')->count());
    }

    public function test_second_delete_is_rejected_and_does_not_touch_other_cards(): void
    {
        $a = $this->card(false);
        $b = $this->card(false);
        app(WeighbridgeMutationService::class)->delete(1, $a, 1, 1);
        try {
            app(WeighbridgeMutationService::class)->delete(1, $a, 1, 1);
            self::fail('Deleted twice');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('حُذف', $e->getMessage());
        }self::assertSame($b, (int) DB::table('weighbridge_cards')->value('id'));
        self::assertSame(1, DB::table('audit_logs')->count());
    }

    public function test_failure_during_actual_delete_rolls_back_children_and_audit_together(): void
    {
        $id = $this->card(false);
        DB::table('shipment_weights')->insert(['company_id' => 1, 'branch_id' => 1, 'weighbridge_card_id' => $id, 'event_type' => 'LOADED', 'effective_weight_type' => 'LOADED', 'weight_kg' => 20, 'recorded_at' => '2026-12-01 08:00:00']);
        DB::unprepared("CREATE TRIGGER qa_refuse_card_delete BEFORE DELETE ON weighbridge_cards FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic delete failure'");
        try {
            app(WeighbridgeMutationService::class)->delete(1, $id, 1, 1);
            self::fail('Injected failure ignored');
        } catch (QueryException $e) {
            self::assertStringContainsString('synthetic delete failure', $e->getMessage());
        }self::assertSame(1, DB::table('weighbridge_cards')->count());
        self::assertSame(1, DB::table('shipment_weights')->count());
        self::assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_recalculation_preserves_original_ton_precision_and_rejects_excessive_discount(): void
    {
        (require base_path('database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php'))->up();
        $sid = $this->shipment();
        $a = $this->card(true, $sid);
        $b = $this->card(true, $sid);
        DB::table('weighbridge_cards')->where('id', $b)->update(['net_weight_kg' => '1000000']);
        app(WeighbridgeService::class)->syncShipmentItemsFromCards($sid);
        $line = DB::table('shipment_items')->where('shipment_id', $sid)->first();
        $snapshot = app(ShipmentCommercialPolicy::class)->snapshot(['unit_price' => '0.000555', 'price_unit' => 'TON'], 'SAR', 1, false);
        DB::table('shipment_items')->where('id', $line->id)->update(['preliminary_price_state' => 'SET', 'preliminary_price_snapshot' => $snapshot, 'unit_price_per_kg' => '0.000001', 'discount_amount' => '0']);
        app(WeighbridgeMutationService::class)->delete(1, $a, 1, 1);
        self::assertSame('0.555', DB::table('shipment_items')->where('id', $line->id)->value('total_before_vat'));
        self::assertEquals(json_decode($snapshot, true), json_decode(DB::table('shipment_items')->where('id', $line->id)->value('preliminary_price_snapshot'), true));
        DB::table('shipment_items')->where('id', $line->id)->update(['discount_amount' => '0.001']);
        try {
            app(WeighbridgeMutationService::class)->delete(1, $b, 1, 1);
            self::fail('A financial discount was silently removed');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('الخصم المالي', $e->getMessage());
        }
        self::assertSame(1, DB::table('weighbridge_cards')->count());
        self::assertSame(1, DB::table('audit_logs')->where('module_name', 'WEIGHBRIDGE')->count());
    }
}
