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
    public function test_encrypted_current_clone_archive_and_exact_two_migrations_preserve_original_rows():void
    {
        $db=DB::connection()->getPdo();$db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES,true);$db->exec("SET SESSION time_zone='+00:00'");
        $before=\commercialMetadata($db);\commercialBefore($before);$rows=\commercialRowProof($db,$before);$old=DB::table('migrations')->count();
        $dir=sys_get_temp_dir().'/sulb-update-crypto-'.bin2hex(random_bytes(8));mkdir($dir,0700);$file=$dir.'/snapshot.enc';$key=sodium_crypto_secretstream_xchacha20poly1305_keygen();
        try {
            $manifest=\historyCapture($db,$file,$key,16777216,null,['inventory_sha256'=>\historyInventoryHash(\historyInventory($db))]);
            \historyVerify($file,$key,$manifest);self::assertTrue($manifest['consistent_snapshot']);self::assertGreaterThan(0,$manifest['bytes']);
            $wrong=$manifest;$wrong['file_sha256']=str_repeat('0',64);
            try {\historyVerify($file,$key,$wrong);self::fail('Tampered backup accepted');}catch(\RuntimeException $e){self::assertSame('HISTORY_FILE_INTEGRITY_FAILED',$e->getMessage());}
            app('migrator')->run(array_map(fn($r)=>base_path('../'.$r['path']),\commercialPlan()['migrations']),['step'=>false]);
            \commercialAfter($before,\commercialMetadata($db));self::assertSame($rows,\commercialRowProof($db,$before));self::assertSame($old+2,DB::table('migrations')->count());self::assertTrue(\commercialNoNewMeanings($db));self::assertSame(0,\commercialIntegrity($db)['foreign_key_orphans']);
        }finally{sodium_memzero($key);if(is_file($file))unlink($file);rmdir($dir);}
    }
}
