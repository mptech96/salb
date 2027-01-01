<?php

namespace Tests\Integration\Shipments;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;

final class CommercialDeploymentSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';
        SyntheticShipmentCommercialFixture::install();
        require_once base_path('../ops/sulb-commercial/schema-contract.php');
        require_once base_path('../ops/sulb-commercial/financial-smoke.php');
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    public function test_exact_two_additive_migrations_preserve_all_original_rows_and_constraints_then_financial_smoke_passes(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $before = \commercialMetadata($pdo);
        \commercialBefore($before);
        $rows = \commercialRowProof($pdo, $before);
        $oldMigrationCount = DB::table('migrations')->count();
        $paths = array_map(fn ($r) => base_path('../'.$r['path']), \commercialPlan()['migrations']);
        app('migrator')->run($paths, ['step' => false]);
        $after = \commercialMetadata($pdo);
        \commercialAfter($before, $after);
        self::assertSame($rows, \commercialRowProof($pdo, $before));
        self::assertTrue(\commercialNoNewMeanings($pdo));
        self::assertSame($oldMigrationCount + 2, DB::table('migrations')->count());
        self::assertSame(2, DB::table('migrations')->whereIn('migration', array_column(\commercialPlan()['migrations'], 'name'))->count());
        $proof = \commercialFinancialSmoke(app());
        self::assertSame('PASS', $proof['financial_smoke']);
        self::assertFalse(\commercialNoNewMeanings($pdo));
        self::assertSame(0, \commercialIntegrity($pdo)['foreign_key_orphans']);
    }

    public function test_partial_schema_and_unrelated_schema_change_are_rejected(): void
    {
        $pdo = DB::connection()->getPdo();
        $before = \commercialMetadata($pdo);
        foreach (\commercialPlan()['migrations'] as $r) {
            (require base_path('../'.$r['path']))->up();
        }
        try {
            \commercialBefore(\commercialMetadata($pdo));
            self::fail('Partial/repeated upgrade admitted');
        } catch (\RuntimeException$e) {
            self::assertSame('COMMERCIAL_ALREADY_OR_PARTIALLY_APPLIED', $e->getMessage());
        }
        DB::statement('ALTER TABLE users ADD COLUMN qa_unapproved VARCHAR(10) NULL');
        try {
            \commercialAfter($before, \commercialMetadata($pdo));
            self::fail('Extra DDL accepted');
        } catch (\RuntimeException$e) {
            self::assertSame('COMMERCIAL_COLUMN_SCOPE_CHANGED', $e->getMessage());
        }

    }

    public function test_failure_after_second_ddl_but_before_migration_log_retains_additive_schema_and_original_rows(): void
    {
        $pdo = DB::connection()->getPdo();
        $before = \commercialMetadata($pdo);
        $rows = \commercialRowProof($pdo, $before);
        DB::unprepared("CREATE TRIGGER qa_refuse_commercial_log BEFORE INSERT ON migrations FOR EACH ROW BEGIN IF NEW.migration='2026_12_31_000029_add_shipment_cost_financial_treatment' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA_COMMERICAL_LOG_FAILURE'; END IF; END");
        try {
            app('migrator')->run(array_map(fn ($r) => base_path('../'.$r['path']), \commercialPlan()['migrations']), ['step' => false]);
            self::fail('Injected log failure ignored');
        } catch (QueryException$e) {
            self::assertStringContainsString('QA_COMMERICAL_LOG_FAILURE', $e->getMessage());
        }
        self::assertTrue(Schema::hasColumn('shipment_costs', 'claim_journal_id'));
        self::assertSame(1, DB::table('migrations')->whereIn('migration', array_column(\commercialPlan()['migrations'], 'name'))->count());
        self::assertSame($rows, \commercialRowProof($pdo, $before));
        try {
            \commercialBefore(\commercialMetadata($pdo));
            self::fail('Partial completion was silently retried');
        } catch (\RuntimeException$e) {
            self::assertSame('COMMERCIAL_ALREADY_OR_PARTIALLY_APPLIED', $e->getMessage());
        }
    }
}
