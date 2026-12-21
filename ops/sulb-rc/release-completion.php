<?php
/** Post-DDL completion only. Original receipts are never rewritten or re-dated. */
function releaseCompletionAllowedPaths(): array {
    return ['ops/sulb-rc/release-completion.php','ops/sulb-rc/test-release-completion.php',
        'ops/sulb-rc/test-release-completion.py','ops/sulb-rc/release-fence.php',
        'ops/sulb-rc/deploy-reviewed-release.sh','ops/sulb-rc/release-qualification.php',
        'ops/sulb-rc/release.json','ops/sulb-rc/post-ddl-completion.md',
        '.github/workflows/sulb-production-upgrade-qa.yml'];
}
function releaseCompletionGit(array $args): string {
    $pipes=[];$p=proc_open(array_merge(['git','-C','/home/sulb-release'],$args),
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('RELEASE_COMPLETION_GIT_REQUIRED');
    $out=stream_get_contents($pipes[1],1048577);fclose($pipes[1]);
    if(proc_close($p)!==0||strlen($out)>1048576)throw new RuntimeException('RELEASE_COMPLETION_GIT_REQUIRED');
    return $out;
}
function releaseCompletionBinding(array $release,string $backup,array $post,string $postHash,string $head,callable $git): void {
    $c=$release['post_ddl_completion']??[];
    if(($c['authorized']??false)!==true||($release['deployment_authorized']??false)!==true||($release['release_decision']??null)!=='GO')throw new RuntimeException('RELEASE_COMPLETION_OWNER_AUTHORIZATION_REQUIRED');
    if(($c['source_commit']??null)!=='e5880a90a060277ea0bf68ef447d4c8081aad6a8'
        ||$backup!=='/home/mgye-api-sulb/sulb-release-backup.5e10041ed1ab9325'
        ||($c['backup_directory']??null)!==$backup
        ||($post['approved_commit']??null)!==$c['source_commit']
        ||($post['release_postcheck']??null)!=='PASS'||($post['write_fence_release_authorized']??null)!==true
        ||($post['original_lot_gl_unchanged']??null)!==true||($post['idempotency']??null)!=='PASS'
        ||($c['postcheck_sha256']??null)!==$postHash)throw new RuntimeException('RELEASE_COMPLETION_ORIGINAL_POSTCHECK_REQUIRED');
    if(!preg_match('/^[a-f0-9]{40}$/D',$head))throw new RuntimeException('RELEASE_COMPLETION_HEAD_REQUIRED');
    $git(['merge-base','--is-ancestor',$c['source_commit'],$head]);
    if(trim($git(['status','--porcelain']))!=='')throw new RuntimeException('RELEASE_COMPLETION_DIRTY_CHECKOUT');
    $paths=explode("\0",rtrim($git(['diff','--name-only','-z',$c['source_commit'],$head]),"\0"));
    if(!$paths||array_diff($paths,releaseCompletionAllowedPaths()))throw new RuntimeException('RELEASE_COMPLETION_PAYLOAD_CHANGED');
}
function requireReleasePostcheckBinding(array $release,string $backup,array $post,string $head): void {
    if(($post['release_postcheck']??null)!=='PASS')throw new RuntimeException('RELEASE_POSTCHECK_REQUIRED_BEFORE_HTTP');
    if(isset($release['post_ddl_completion'])){
        releaseCompletionBinding($release,$backup,$post,hash_file('sha256',$backup.'/postcheck-private.json'),$head,'releaseCompletionGit');
        $file=$backup.'/completion-live-private.json';accountPrivate($file);
        requireReleaseCompletionLiveProof(json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR),$head,hash_file('sha256',$backup.'/postcheck-private.json'));
        return;
    }
    if(($post['approved_commit']??null)!==$head)throw new RuntimeException('RELEASE_POSTCHECK_SOURCE_BINDING');
}
function requireReleaseCompletionLiveProof(array $proof,string $head,string $hash): void {
    if(($proof['approved_commit']??null)!==$head||($proof['postcheck_sha256']??null)!==$hash
        ||($proof['live_account_session_and_process_fence']??null)!=='PASS'||($proof['site_runtime']??null)!=='PASS'
        ||($proof['ddl_permitted']??null)!==false||!is_int($proof['created_unix']??null)
        ||$proof['created_unix']>time()||time()-$proof['created_unix']>300)throw new RuntimeException('RELEASE_COMPLETION_LIVE_PROOF_REQUIRED');
}
function releaseCompletionEvidence(array $release,string $backup,string $head): array {
    require_once __DIR__.'/production-derived.php';require_once __DIR__.'/production-upgrade-runtime.php';
    $files=['postcheck-private.json','ordered-upgrade-events.jsonl','migration-summary.json','restore-summary.json','activation-summary.json'];$values=[];
    foreach($files as$name){$path=$backup.'/'.$name;accountPrivate($path);if(filesize($path)>262144)throw new RuntimeException('RELEASE_COMPLETION_EVIDENCE_SIZE');$values[$name]=file_get_contents($path);}
    $post=json_decode($values['postcheck-private.json'],true,512,JSON_THROW_ON_ERROR);
    releaseCompletionBinding($release,$backup,$post,hash('sha256',$values['postcheck-private.json']),$head,'releaseCompletionGit');
    if(($release['post_ddl_completion']['journal_sha256']??null)!==hash('sha256',$values['ordered-upgrade-events.jsonl']))throw new RuntimeException('RELEASE_COMPLETION_JOURNAL_CHANGED');
    $rows=array_map(fn($s)=>json_decode($s,true,512,JSON_THROW_ON_ERROR),preg_split('/\r?\n/',trim($values['ordered-upgrade-events.jsonl'])));
    verifyCompletedUpgradeJournal($rows,\Sulb\Release\ProductionUpgradeExecutor::plan(dirname(__DIR__,2)));
    $m=json_decode($values['migration-summary.json'],true,512,JSON_THROW_ON_ERROR);
    $r=json_decode($values['restore-summary.json'],true,512,JSON_THROW_ON_ERROR);
    $a=json_decode($values['activation-summary.json'],true,512,JSON_THROW_ON_ERROR);
    if(($m['ordered_adapters_applied']??null)!==18||($m['derived_balances_applied']??null)!==true
        ||($r['backup_restore_verification']??null)!=='PASS'||($r['production_connected']??null)!==false
        ||($r['host_production_identities_unchanged']??null)!==true||($a['activation']??null)!=='PASS')throw new RuntimeException('RELEASE_COMPLETION_STAGES_REQUIRED');
    if(file_exists($backup.'/release-summary.json'))throw new RuntimeException('RELEASE_COMPLETION_ALREADY_RECORDED');
    foreach(['application-copy-started','account-lock-audit.json']as$name)accountPrivate($backup.'/'.$name);
    return ['source_commit'=>$post['approved_commit'],'postcheck_sha256'=>hash('sha256',$values['postcheck-private.json']),'journal_sha256'=>hash('sha256',$values['ordered-upgrade-events.jsonl'])];
}
function releaseReadinessHttpCommand(string $url,bool $backend): array {
    $expected=$backend?'https://api.sulb.mgye.tech/up':'https://sulb.mgye.tech/';
    if($url!==$expected)throw new RuntimeException('RELEASE_HTTP_PROBE_SCOPE_REQUIRED');
    // /up is legitimately rendered HTML by Laravel maintenance. Probe the existing API fence instead.
    $target=$backend?'https://api.sulb.mgye.tech/api/test':$url;
    return ['curl','--silent','--show-error','--max-time','30','--header','Accept: application/json',
        '--header','Accept-Encoding: identity','--write-out',"\n%{http_code}",$target];
}
function retainReleaseCompletionReceipt(string $path,string $backup): void {
    if(file_exists($path)||is_link($path)){
        accountPrivate($path);$retain=$backup.'/completion-retained-'.basename($path).'-'.bin2hex(random_bytes(8));
        if(!rename($path,$retain))throw new RuntimeException('RELEASE_COMPLETION_RETAIN_FAILED');
    }
}
