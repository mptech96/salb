<?php
/** Strict comparison of authenticated table definitions; original archive hashes stay unchanged. */
require_once __DIR__.'/../sulb-rc/history-archive.php';
function updateDdlTokens(string $sql): array
{
    // Quoted identifiers/literals/comments are opaque: whitespace/default text inside them is significant.
    $pattern = '/`(?:``|[^`])*`|\'(?:\\\\.|\'\'|[^\'\\\\])*\'|"(?:\\\\.|""|[^"\\\\])*"|\/\*[\s\S]*?\*\/|[A-Za-z_][A-Za-z0-9_$]*|[0-9]+|[^\s]/';
    preg_match_all($pattern,$sql,$m);
    return $m[0];
}
function updateDdlDefinition(string $sql): array
{
    $tokens=updateDdlTokens($sql);$open=array_search('(',$tokens,true);
    if($open===false)throw new RuntimeException('UPDATE_TABLE_DEFINITION_INVALID');
    $parts=[];$part=[];$depth=1;$end=null;
    for($i=$open+1,$n=count($tokens);$i<$n;$i++){
        $token=$tokens[$i];if($token==='(')$depth++;if($token===')')$depth--;
        if($depth===0){$parts[]=$part;$end=$i;break;}
        if($token===',' && $depth===1){$parts[]=$part;$part=[];}else $part[]=$token;
    }
    if($end===null)throw new RuntimeException('UPDATE_TABLE_DEFINITION_INVALID');
    $out=['header'=>array_slice($tokens,0,$open),'columns'=>[],'indexes'=>[],'foreign_keys'=>[],'checks'=>[],'other'=>[],'options'=>[]];
    foreach($parts as $clause){
        $first=$clause[0]??'';
        $kind=str_starts_with($first,'`')?'columns':(in_array(strtoupper($first),['PRIMARY','UNIQUE','KEY','INDEX','FULLTEXT','SPATIAL'],true)?'indexes':(in_array('FOREIGN',$clause,true)?'foreign_keys':(in_array('CHECK',$clause,true)?'checks':'other')));
        $out[$kind][]=$clause;
    }
    // Only the table's next auto-increment value is data-dependent. Column AUTO_INCREMENT is retained.
    $options=array_slice($tokens,$end+1);
    for($i=0;$i<count($options);$i++){
        if($options[$i]==='AUTO_INCREMENT' && ($options[$i+1]??null)==='=' && preg_match('/^[0-9]+$/D',$options[$i+2]??'')){$i+=2;continue;}
        $out['options'][]=$options[$i];
    }
    foreach(['indexes','foreign_keys','checks'] as $kind)usort($out[$kind],fn($a,$b)=>strcmp(json_encode($a,JSON_THROW_ON_ERROR),json_encode($b,JSON_THROW_ON_ERROR)));
    return $out;
}
function updateCanonicalInventory(array $inventory):array
{
    ksort($inventory,SORT_STRING);$out=[];
    foreach($inventory as $name=>$table){
        $columns=[];
        foreach($table['columns'] as $column){ksort($column,SORT_STRING);$columns[]=$column;}
        $out[$name]=['definition'=>updateDdlDefinition($table['ddl']),'columns'=>$columns];
    }
    return $out;
}
function updateSchemaComparison(array $source,array $restored):array
{
    $a=updateCanonicalInventory($source);$b=updateCanonicalInventory($restored);
    $counts=['missing_tables'=>count(array_diff_key($a,$b)),'unexpected_tables'=>count(array_diff_key($b,$a)),'column_definitions'=>0,'column_metadata'=>0,'indexes'=>0,'foreign_keys'=>0,'checks'=>0,'table_options'=>0,'other_definition'=>0,'representation_only_tables'=>0,'column_metadata_key_order_only_tables'=>0,'ddl_layout_or_counter_only_tables'=>0];$affected=0;
    foreach(array_intersect_key($a,$b)as $name=>$table){
        $other=$b[$name];$different=false;
        foreach(['columns'=>'column_definitions','indexes'=>'indexes','foreign_keys'=>'foreign_keys','checks'=>'checks','options'=>'table_options','header'=>'other_definition','other'=>'other_definition']as $part=>$category){
            if($table['definition'][$part]!==$other['definition'][$part]){$counts[$category]++;$different=true;}
        }
        if($table['columns']!==$other['columns']){$counts['column_metadata']++;$different=true;}
        if($different)$affected++;else {
            if($source[$name]['ddl']!==$restored[$name]['ddl'])$counts['ddl_layout_or_counter_only_tables']++;
            if($source[$name]['columns']!==$restored[$name]['columns'])$counts['column_metadata_key_order_only_tables']++;
            if($source[$name]['ddl']!==$restored[$name]['ddl'] || $source[$name]['columns']!==$restored[$name]['columns'])$counts['representation_only_tables']++;
        }
    }
    $equal=$a===$b;
    return ['match'=>$equal,'source_table_count'=>count($a),'restored_table_count'=>count($b),'affected_tables'=>$affected+$counts['missing_tables']+$counts['unexpected_tables'],'differences'=>$counts,'table_order_only'=>array_keys($source)!==array_keys($restored) && $equal,'source_canonical_sha256'=>hash('sha256',json_encode($a,JSON_THROW_ON_ERROR)),'restored_canonical_sha256'=>hash('sha256',json_encode($b,JSON_THROW_ON_ERROR))];
}
function updateAuthenticatedInventory(string $archive,string $key,array $manifest):array
{
    historyVerify($archive,$key,$manifest);$source=[];
    foreach(historyRecords($archive,$key)as $record)if($record['kind']==='table')$source[$record['name']]=$record['definition'];
    if(!hash_equals($manifest['inventory_sha256'],historyInventoryHash($source)))throw new RuntimeException('UPDATE_AUTHENTICATED_SOURCE_SCHEMA_BINDING_FAILED');
    return $source;
}
