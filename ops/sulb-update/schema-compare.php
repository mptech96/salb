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
/** Mapping is read from the owned server, never guessed from a collation prefix. */
function updateCollationCharsets(PDO $db):array
{
    $out=[];
    foreach($db->query('SELECT COLLATION_NAME,CHARACTER_SET_NAME FROM information_schema.COLLATIONS')->fetchAll(PDO::FETCH_ASSOC) as $row)$out[$row['COLLATION_NAME']]=$row['CHARACTER_SET_NAME'];
    if(!$out)throw new RuntimeException('UPDATE_COLLATION_MAPPING_REQUIRED');
    return $out;
}
function updateColumnCharset(array $tokens,array $collationCharsets):array
{
    $depth=0;$collations=[];$charsets=[];
    for($i=1;$i<count($tokens);$i++){
        if($tokens[$i]==='(')$depth++;elseif($tokens[$i]===')')$depth--;
        if($depth!==0)continue;
        if($tokens[$i]==='COLLATE' && isset($tokens[$i+1]))$collations[$i]=$tokens[$i+1];
        if($tokens[$i]==='CHARACTER' && ($tokens[$i+1]??null)==='SET' && isset($tokens[$i+2]))$charsets[$i]=$tokens[$i+2];
    }
    if(count($collations)!==1 || count($charsets)>1)return $tokens;
    $position=array_key_first($collations);$collation=$collations[$position];$charset=$collationCharsets[$collation]??null;
    if(!is_string($charset))return $tokens;
    // Keep explicit declarations unchanged, including any conflict that must be rejected.
    if($charsets)return $tokens;
    array_splice($tokens,$position,0,['CHARACTER','SET',$charset]);
    return $tokens;
}
function updateColumnProperties(array $tokens):array
{
    $out=['COLUMN_IDENTITY'=>[$tokens[0]??null],'TYPE_LENGTH_PRECISION'=>[]];$group='TYPE_LENGTH_PRECISION';$depth=0;
    $starts=['CHARACTER'=>'CHARACTER_SET','COLLATE'=>'COLLATION','NOT'=>'NULLABILITY','NULL'=>'NULLABILITY','DEFAULT'=>'DEFAULT','GENERATED'=>'GENERATED','AS'=>'GENERATED','VIRTUAL'=>'GENERATED','STORED'=>'GENERATED','AUTO_INCREMENT'=>'AUTO_INCREMENT','COMMENT'=>'COMMENT','ON'=>'ON_UPDATE','INVISIBLE'=>'VISIBILITY','VISIBLE'=>'VISIBILITY'];
    for($i=1;$i<count($tokens);$i++){
        $token=$tokens[$i];
        if($depth===0 && isset($starts[$token]) && !($token==='NULL' && ($tokens[$i-1]??null)==='DEFAULT'))$group=$starts[$token];
        $out[$group][]=$token;
        if($token==='(')$depth++;elseif($token===')')$depth--;
    }
    return $out;
}
function updateColumnDiagnostics(array $source,array $restored,array $collationCharsets):array
{
    $properties=[];$examples=[];$affected=0;$representation=0;
    foreach(array_intersect_key($source,$restored) as $tableName=>$table){
        $a=updateDdlDefinition($table['ddl'])['columns'];$b=updateDdlDefinition($restored[$tableName]['ddl'])['columns'];
        foreach($a as $i=>$column){
            $other=$b[$i]??[];if($column===$other)continue;$affected++;
            $left=updateColumnCharset($column,$collationCharsets);$right=updateColumnCharset($other,$collationCharsets);
            $changed=[];
            if($left===$right){$representation++;$changed=['REDUNDANT_CHARACTER_SET_DECLARATION'];}
            else {
                $p=updateColumnProperties($left);$q=updateColumnProperties($right);
                foreach(array_unique(array_merge(array_keys($p),array_keys($q)))as $property)if(($p[$property]??null)!==($q[$property]??null))$changed[]=$property;
                if(!$changed)$changed=['COLUMN_DEFINITION_REQUIRES_REVIEW'];
            }
            foreach($changed as $property)$properties[$property]=($properties[$property]??0)+1;
            if(count($examples)<5)$examples[]=['column_reference'=>substr(hash('sha256',$tableName.':'.($column[0]??'').':'.$i),0,16),'properties'=>$changed,'source_definition_sha256'=>hash('sha256',json_encode($column,JSON_THROW_ON_ERROR)),'restored_definition_sha256'=>hash('sha256',json_encode($other,JSON_THROW_ON_ERROR))];
        }
    }
    return ['different_column_count'=>$affected,'charset_representation_only_columns'=>$representation,'properties'=>$properties,'examples'=>$examples];
}
function updateCanonicalInventory(array $inventory,array $collationCharsets=[]):array
{
    ksort($inventory,SORT_STRING);$out=[];
    foreach($inventory as $name=>$table){
        $columns=[];
        foreach($table['columns'] as $column){ksort($column,SORT_STRING);$columns[]=$column;}
        $definition=updateDdlDefinition($table['ddl']);
        $definition['columns']=array_map(fn($column)=>updateColumnCharset($column,$collationCharsets),$definition['columns']);
        $out[$name]=['definition'=>$definition,'columns'=>$columns];
    }
    return $out;
}
function updateSchemaComparison(array $source,array $restored,array $collationCharsets=[]):array
{
    $a=updateCanonicalInventory($source,$collationCharsets);$b=updateCanonicalInventory($restored,$collationCharsets);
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
    return ['match'=>$equal,'column_diagnostics'=>updateColumnDiagnostics($source,$restored,$collationCharsets),'source_table_count'=>count($a),'restored_table_count'=>count($b),'affected_tables'=>$affected+$counts['missing_tables']+$counts['unexpected_tables'],'differences'=>$counts,'table_order_only'=>array_keys($source)!==array_keys($restored) && $equal,'source_canonical_sha256'=>hash('sha256',json_encode($a,JSON_THROW_ON_ERROR)),'restored_canonical_sha256'=>hash('sha256',json_encode($b,JSON_THROW_ON_ERROR))];
}
function updateAuthenticatedInventory(string $archive,string $key,array $manifest):array
{
    historyVerify($archive,$key,$manifest);$source=[];
    foreach(historyRecords($archive,$key)as $record)if($record['kind']==='table')$source[$record['name']]=$record['definition'];
    if(!hash_equals($manifest['inventory_sha256'],historyInventoryHash($source)))throw new RuntimeException('UPDATE_AUTHENTICATED_SOURCE_SCHEMA_BINDING_FAILED');
    return $source;
}
