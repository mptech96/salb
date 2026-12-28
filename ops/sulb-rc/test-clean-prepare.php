<?php
require __DIR__.'/clean-prepare.php';
$n=0;$ok=function($v)use(&$n){if(!$v)throw new RuntimeException('CLEAN_ACCEPTANCE_'.$n);$n++;};
$reject=function($f,$code)use($ok){try{$f();$ok(false);}catch(RuntimeException $e){$ok($e->getMessage()===$code);}};
cleanPreparationPolicy('--prepare',CLEAN_SOURCE_COMMIT,true,true);$ok(true);
foreach(['--switch','--execute','--release','--migrate']as$m)$reject(fn()=>cleanPreparationPolicy($m,CLEAN_SOURCE_COMMIT,true,true),'CLEAN_PREPARATION_ONLY');
$reject(fn()=>cleanPreparationPolicy('--prepare',str_repeat('0',40),true,true),'CLEAN_SOURCE_COMMIT_REQUIRED');
$reject(fn()=>cleanPreparationPolicy('--prepare',CLEAN_SOURCE_COMMIT,false,true),'CLEAN_EXISTING_ISOLATION_REQUIRED');
$reject(fn()=>cleanPreparationPolicy('--prepare',CLEAN_SOURCE_COMMIT,true,false),'CLEAN_EXISTING_ISOLATION_REQUIRED');
$base=sys_get_temp_dir().'/sulb-clean-unit-'.bin2hex(random_bytes(8));mkdir($base);mkdir($base.'/vendor');mkdir($base.'/app');file_put_contents($base.'/app/code.php','unchanged');file_put_contents($base.'/.env','PRIVATE');file_put_contents($base.'/vendor/runtime','ignored');
try{$before=cleanHashes($base);$ok(array_keys($before)===['app/code.php']);file_put_contents($base.'/.env','PRIVATE_CHANGED');$ok(cleanHashes($base)===$before);file_put_contents($base.'/app/code.php','changed');$ok(cleanHashes($base)!==$before);}finally{unlink($base.'/app/code.php');unlink($base.'/.env');unlink($base.'/vendor/runtime');rmdir($base.'/vendor');rmdir($base.'/app');rmdir($base);}
$source=file_get_contents(__DIR__.'/clean-prepare.php');
foreach(['migrate:fresh','migrate:reset','artisan up','ACCOUNT UNLOCK','--recover-postbackup','--complete-after-ddl']as$forbidden)$ok(!str_contains($source,$forbidden));
$ok(str_contains($source,'START TRANSACTION')===false&&str_contains($source,"SET SESSION TRANSACTION READ ONLY"));
$ok(str_contains($source,"historyCapture(")&&str_contains($source,"--verify-release-backup")&&str_contains($source,"historyInventoryHash($"));
$ok(str_contains($source,"--no-scripts")&&str_contains($source,"--no-plugins")&&str_contains($source,"runuser"));
$s=['uid'=>1003,'gid'=>1005,'mode'=>0100664,'nlink'=>1];cleanEnvSourcePolicy($s,1003,1005,true);$ok(true);
foreach(['world'=>['mode'=>0100666],'wrong_group'=>['gid'=>999],'shared_group'=>[],'wrong_owner'=>['uid'=>999],'hardlink'=>['nlink'=>2]]as$case=>$changes){$bad=array_replace($s,$changes);$reject(fn()=>cleanEnvSourcePolicy($bad,1003,1005,$case!=='shared_group'),'CLEAN_PRIVATE_ENV_SOURCE_REQUIRED');}
$ok(cleanRootToolEnvironment()['PATH']==='/usr/sbin:/usr/bin:/sbin:/bin');
if(PHP_OS_FAMILY==='Linux'){$p=proc_open(['/bin/sh','-c','command -v runuser'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes,null,cleanRootToolEnvironment());$path=trim(stream_get_contents($pipes[1]));fclose($pipes[1]);$ok(proc_close($p)===0&&preg_match('#^/(?:usr/)?sbin/runuser$#D',$path)===1);}
echo "PASS $n clean preparation acceptance checks; production_connections=0\n";
