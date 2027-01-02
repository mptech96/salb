<?php
namespace Tests\Integration\Shipments;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;
final class PreparedUpdateDatabaseTest extends TestCase
{
    protected function setUp():void
    {
        parent::setUp();require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';SyntheticShipmentCommercialFixture::install();require_once base_path('../ops/sulb-commercial/schema-contract.php');
    }
    protected function tearDown():void {DB::disconnect();parent::tearDown();}
    public function test_actual_mysql_ddl_replay_preserves_column_definitions():void
    {
        require_once base_path('../ops/sulb-update/schema-compare.php');
        $db=DB::connection()->getPdo();$db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES,true);
        $source=\historyInventory($db);$name='sulb_ship_test_'.bin2hex(random_bytes(8));
        $db->exec('CREATE DATABASE '.\historyId($name).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        try {
            $clone=new \PDO('mysql:host=127.0.0.1;port=3339;dbname='.$name,'root','',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_STRINGIFY_FETCHES=>true]);
            $clone->exec("SET SESSION sql_mode=CONCAT(@@sql_mode,',NO_AUTO_VALUE_ON_ZERO')");$clone->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach($source as $table)$clone->exec($table['ddl']);
            $clone->exec('SET FOREIGN_KEY_CHECKS=1');
            $restored=\historyInventory($clone);
            $raw=\updateSchemaComparison($source,$restored);
            self::assertFalse($raw['match']);self::assertGreaterThan(0,$raw['differences']['column_definitions']);
            $comparison=\updateSchemaComparison($source,$restored,\updateCollationCharsets($clone));
            self::assertTrue($comparison['match'],json_encode($comparison));
            self::assertSame(0,$comparison['affected_tables']);self::assertGreaterThan(0,$comparison['column_diagnostics']['charset_representation_only_columns']);
            self::assertSame(['REDUNDANT_CHARACTER_SET_DECLARATION'],array_keys($comparison['column_diagnostics']['properties']));
            $clone->exec('ALTER TABLE accounting_settings MODIFY setting_key varchar(101) COLLATE utf8mb4_general_ci NOT NULL');
            $changed=\updateSchemaComparison($source,\historyInventory($clone),\updateCollationCharsets($clone));
            self::assertFalse($changed['match']);self::assertSame(1,$changed['affected_tables']);

        } finally {$db->exec('DROP DATABASE '.\historyId($name));}
    }
    public function test_schema_comparison_accepts_representation_only_and_rejects_real_new_schema():void
    {
        require_once base_path('../ops/sulb-update/schema-compare.php');
        $db=DB::connection()->getPdo();$db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES,true);
        $source=\historyInventory($db);$restored=array_reverse($source,true);
        foreach($restored as &$table){
            foreach($table['columns'] as &$column)$column=array_reverse($column,true);
            unset($column);
            $table['ddl']=str_replace(' ENGINE=InnoDB'," ENGINE=InnoDB\n",$table['ddl']);
        }unset($table);
        self::assertNotSame(\historyInventoryHash($source),\historyInventoryHash($restored));
        $proof=\updateSchemaComparison($source,$restored);self::assertTrue($proof['match']);self::assertSame(0,$proof['affected_tables']);
        app('migrator')->run(array_map(fn($r)=>base_path('../'.$r['path']),\commercialPlan()['migrations']),['step'=>false]);
        $difference=\updateSchemaComparison($source,\historyInventory($db));self::assertFalse($difference['match']);self::assertSame(5,$difference['affected_tables']);
        self::assertGreaterThan(0,$difference['differences']['column_definitions']);self::assertGreaterThan(0,$difference['differences']['foreign_keys']);
    }
    public function test_encrypted_current_clone_archive_and_exact_two_migrations_preserve_original_rows():void
    {
        $db=DB::connection()->getPdo();$db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES,true);$db->exec("SET SESSION time_zone='+00:00'");
        $before=\commercialMetadata($db);\commercialBefore($before);$rows=\commercialRowProof($db,$before);$old=DB::table('migrations')->count();
        $dir=sys_get_temp_dir().'/sulb-update-crypto-'.bin2hex(random_bytes(8));mkdir($dir,0700);$file=$dir.'/snapshot.enc';$key=sodium_crypto_secretstream_xchacha20poly1305_keygen();
        try {
            $manifest=\historyCapture($db,$file,$key,16777216,null,['inventory_sha256'=>\historyInventoryHash(\historyInventory($db))]);
            require_once base_path('../ops/sulb-update/schema-compare.php');
            $authenticated=\updateAuthenticatedInventory($file,$key,$manifest);self::assertSame($manifest['inventory_sha256'],\historyInventoryHash($authenticated));
            \historyVerify($file,$key,$manifest);self::assertTrue($manifest['consistent_snapshot']);self::assertGreaterThan(0,$manifest['bytes']);
            $wrong=$manifest;$wrong['file_sha256']=str_repeat('0',64);
            try {\historyVerify($file,$key,$wrong);self::fail('Tampered backup accepted');}catch(\RuntimeException $e){self::assertSame('HISTORY_FILE_INTEGRITY_FAILED',$e->getMessage());}
            app('migrator')->run(array_map(fn($r)=>base_path('../'.$r['path']),\commercialPlan()['migrations']),['step'=>false]);
            \commercialAfter($before,\commercialMetadata($db));self::assertSame($rows,\commercialRowProof($db,$before));self::assertSame($old+2,DB::table('migrations')->count());self::assertTrue(\commercialNoNewMeanings($db));self::assertSame(0,\commercialIntegrity($db)['foreign_key_orphans']);
        }finally{sodium_memzero($key);if(is_file($file))unlink($file);rmdir($dir);}
    }
}
