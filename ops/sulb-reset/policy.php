<?php
/** Project-specific reviewed classification; unknown tables/relationships fail closed. */
function resetClasses(array $tables):array {
    $keep=explode(' ','users companies branches user_roles roles permissions role_permissions user_permission_overrides personal_access_tokens password_reset_tokens sessions support_sessions plans plan_features feature_catalog subscriptions subscription_invoices subscription_payments subscription_entitlement_snapshots company_entitlement_overrides company_settings company_provisioning_requests company_currencies currencies exchange_rates accounting_settings branch_financial_settings financial_years financial_year_closures cost_centers expense_types voucher_types tax_codes document_sequences sulb_document_sequences migrations uom_operational_schema uom_units audit_logs');
    $delete=explode(' ','cache cache_locks cars commercial_return_lines commercial_return_lot_sources commercial_returns customer_branches customers data_import_batches data_migration_batches data_migration_row_logs drivers expenses failed_jobs fixed_asset_categories fixed_asset_depreciation fixed_asset_maintenance fixed_asset_movements fixed_assets inventory_lot_movements inventory_lot_value_balances inventory_lots inventory_operation_costs inventory_operation_lines inventory_operation_lot_links inventory_operations invoice_shipment_links item_categories item_groups item_uom_heads item_uom_mappings item_uom_price_heads item_uom_prices items job_batches jobs journal_entries journal_entry_lines official_document_attachments official_documents opening_balance_batches opening_balance_lines opening_fixed_asset_lines opening_inventory_lines purchase_invoice_lines purchase_invoice_shipments purchase_invoices purchase_order_lines purchase_orders road_waybills sales_invoice_lines sales_invoices sales_line_lot_sources sales_line_sources sales_quotation_lines sales_quotations shipment_adjustments shipment_cost_allocation_receipts shipment_cost_distribution shipment_costs shipment_item_sources shipment_items shipment_weights shipments stock_movements supplier_branches suppliers vouchers uom_cost_contract_issues uom_cost_contracts uom_document_snapshots uom_inventory_adjustments uom_invoice_header_cost_receipts uom_item_modes uom_lot_capitalization_events uom_processing_commands uom_processing_cost_sources uom_processing_recipes weighbridge_card_item_allocations weighbridge_card_items weighbridge_cards worker_attendance worker_commissions worker_loans worker_salary_lines worker_salary_runs workers');
    $partial=['accounts','financial_accounts','entity_addresses'];$out=[];
    foreach($tables as$t){if(in_array($t,$keep,true))$out[$t]='PRESERVE';elseif(in_array($t,$delete,true))$out[$t]='CLEAR_OPERATIONAL';elseif(in_array($t,$partial,true))$out[$t]='SELECTIVE';else throw new RuntimeException('RESET_UNCLASSIFIED_TABLE_'.$t);}ksort($out);return$out;
}
function resetDecoded(string $archive,string $key,array $manifest):array {
    historyVerify($archive,$key,$manifest);$rows=[];$definitions=[];$name=null;
    foreach(historyRecords($archive,$key)as$r){if($r['kind']==='table'){$name=$r['name'];$definitions[$name]=$r['definition'];$rows[$name]=[];}
        elseif($r['kind']==='row'){$v=[];foreach($r['values']as$x){$b=$x===null?null:base64_decode($x,true);if($b===false)throw new RuntimeException('RESET_ARCHIVE_ENCODING');$v[]=$b;}$rows[$name][]=array_combine(array_column($definitions[$name]['columns'],'COLUMN_NAME'),$v);}}
    return[$definitions,$rows];
}
function resetBootstrapCodes(string $root):array {
    $s=file_get_contents($root.'/backend/app/Domain/Accounting/Services/AccountingBootstrapService.php');$start=strpos($s,'$definitions = [');$end=strpos($s,'foreach ($definitions');if($start===false||$end===false||$end<=$start)throw new RuntimeException('RESET_BASELINE_ACCOUNT_SOURCE_REQUIRED');
    preg_match_all("/\['([0-9]+)'/",substr($s,$start,$end-$start),$m);if(count($m[1])!==84||count(array_unique($m[1]))!==84)throw new RuntimeException('RESET_BASELINE_ACCOUNT_CODES_CHANGED');return$m[1];
}
function resetForeignGroups(array $fk):array {
    $out=[];foreach($fk as$f){if(($f['REFERENCED_TABLE_SCHEMA']??'sulbprod')!=='sulbprod')throw new RuntimeException('RESET_EXTERNAL_REFERENCE_FORBIDDEN');$out[$f['TABLE_NAME'].'.'.$f['CONSTRAINT_NAME']][]=$f;}return$out;
}
function resetPlan(array $definitions,array $rows,array $fk,array $codes,array $triggers):array {
    $classes=resetClasses(array_keys($definitions));$delete=[];$keepIds=[];$counts=[];$pk=[];
    foreach($rows['branch_financial_settings']??[]as$r)foreach(['default_cash_financial_account_id','default_bank_financial_account_id','default_wallet_financial_account_id']as$k)if($r[$k]??null)$keepIds['financial_accounts'][(string)$r[$k]]=true;
    foreach($rows['financial_accounts']??[]as$r)if(isset($keepIds['financial_accounts'][(string)$r['id']]))$keepIds['accounts'][(string)$r['gl_account_id']]=true;
    foreach(['accounting_settings'=>'account_id','expense_types'=>'account_id']as$t=>$column)foreach($rows[$t]??[]as$r)if($r[$column]??null)$keepIds['accounts'][(string)$r[$column]]=true;
    foreach($rows['accounts']??[]as$r)if(in_array((string)$r['account_code'],$codes,true))$keepIds['accounts'][(string)$r['id']]=true;
    do{$changed=false;foreach($rows['accounts']??[]as$r)if(isset($keepIds['accounts'][(string)$r['id']])&&($r['parent_id']??null)&&!isset($keepIds['accounts'][(string)$r['parent_id']])){$keepIds['accounts'][(string)$r['parent_id']]=true;$changed=true;}}while($changed);
    foreach($classes as$t=>$class){$pk[$t]=historyReadKeys($definitions[$t]);foreach($rows[$t]as$i=>$r){$remove=$class==='CLEAR_OPERATIONAL';if($class==='SELECTIVE'){
                if($t==='entity_addresses'){if(!in_array(strtoupper((string)$r['entity_type']),['COMPANY','BRANCH','CUSTOMER','SUPPLIER'],true))throw new RuntimeException('RESET_UNKNOWN_ADDRESS_OWNER');$remove=in_array(strtoupper((string)$r['entity_type']),['CUSTOMER','SUPPLIER'],true);}
                else$remove=!isset($keepIds[$t][(string)$r['id']]);
            }if($remove){if(!$pk[$t])throw new RuntimeException('RESET_PRIMARY_KEY_REQUIRED_'.$t);$delete[$t][$i]=true;}}
        $counts[$t]=['class'=>$class,'preserve'=>count($rows[$t])-count($delete[$t]??[]),'delete'=>count($delete[$t]??[])];}
    $nodes=[];$after=[];$degree=[];foreach($delete as$t=>$indices)foreach($indices as$i=>$_){$n=$t.':'.$i;$nodes[$n]=[$t,$i];$degree[$n]=0;}
    foreach(resetForeignGroups($fk)as$group){$child=$group[0]['TABLE_NAME'];$parent=$group[0]['REFERENCED_TABLE_NAME'];if(!isset($rows[$parent],$rows[$child]))throw new RuntimeException('RESET_FK_TABLE_REQUIRED');
        $index=[];foreach($rows[$parent]as$j=>$p){$values=[];foreach($group as$f)$values[]=$p[$f['REFERENCED_COLUMN_NAME']];$key=json_encode($values,JSON_THROW_ON_ERROR);if(isset($index[$key]))throw new RuntimeException('RESET_REFERENCED_KEY_NOT_UNIQUE');$index[$key]=$j;}
        foreach($rows[$child]as$i=>$c){$values=[];foreach($group as$f)$values[]=$c[$f['COLUMN_NAME']];if(in_array(null,$values,true))continue;$j=$index[json_encode($values,JSON_THROW_ON_ERROR)]??null;if($j===null)throw new RuntimeException('RESET_PREEXISTING_FOREIGN_KEY_ORPHAN');
            if(isset($delete[$parent][$j])){if(!isset($delete[$child][$i]))throw new RuntimeException('RESET_PROTECTED_ROW_REFERENCES_DELETED_PARENT_'.$child.'_'.$parent);$a=$child.':'.$i;$b=$parent.':'.$j;if($a!==$b&&!isset($after[$a][$b])){$after[$a][$b]=true;$degree[$b]++;}}
        }
    }
    $queue=[];foreach($degree as$n=>$d)if($d===0)$queue[]=$n;$ordered=[];for($i=0;$i<count($queue);$i++){$n=$queue[$i];[$t,$row]=$nodes[$n];$key=[];foreach($pk[$t]as$k)$key[$k]=$rows[$t][$row][$k];$ordered[]=['table'=>$t,'key'=>$key];foreach($after[$n]??[]as$b=>$_)if(--$degree[$b]===0)$queue[]=$b;}
    if(count($ordered)!==count($nodes))throw new RuntimeException('RESET_CYCLIC_DELETE_REFERENCES_REQUIRE_EXPLICIT_REVIEW');
    foreach($triggers as$t)if($t['EVENT_MANIPULATION']==='DELETE'&&($counts[$t['EVENT_OBJECT_TABLE']]['delete']??0)>0&&str_contains(strtoupper($t['ACTION_STATEMENT']),'SIGNAL'))throw new RuntimeException('RESET_TRIGGER_GUARD_REQUIRES_REVIEW_'.$t['TRIGGER_NAME']);
    $logical=[['subscriptions','company_id','companies'],['subscriptions','plan_id','plans'],['users','company_id','companies'],['users','branch_id','branches'],['subscription_invoices','subscription_id','subscriptions'],['subscription_payments','subscription_id','subscriptions'],['subscription_payments','invoice_id','subscription_invoices']];
    foreach($logical as[$t,$column,$parent])foreach($rows[$t]??[]as$r){$value=$r[$column]??null;if($value===null||$value==='')continue;$found=false;foreach($rows[$parent]??[]as$p)if((string)$p['id']===(string)$value){if(isset($r['company_id'],$p['company_id'])&&$r['company_id']!==$p['company_id'])throw new RuntimeException('RESET_PROTECTED_TENANT_RELATION_MISMATCH');$found=true;break;}if(!$found)throw new RuntimeException('RESET_PROTECTED_LOGICAL_REFERENCE_ORPHAN');}
    return['format'=>'SULB_REVIEWED_RESET_PLAN_V1','tables'=>$counts,'ordered_deletes'=>$ordered,'delete_rows'=>count($ordered),'preserved_rows'=>array_sum(array_column($counts,'preserve')),'deletion_authorized'=>false,'retention_review_required'=>true,'counter_reuse_authorized'=>false];
}
function resetPreservedDigest(array $definitions,array $rows,array $plan):array {
    $deleted=[];foreach($plan['ordered_deletes']as$d)$deleted[$d['table']][json_encode($d['key'],JSON_THROW_ON_ERROR)]=true;$out=[];
    foreach($definitions as$t=>$definition){$keys=historyReadKeys($definition);$s=historyStatsInit();foreach($rows[$t]as$r){$pk=[];foreach($keys as$k)$pk[$k]=$r[$k];if(isset($deleted[$t][json_encode($pk,JSON_THROW_ON_ERROR)]))continue;historyStatsAdd($s,historyRow(array_values($r)));}$out[$t]=historyStatsFinish($s);}return$out;
}
function resetNativeIdentity(array $v,string $dir):void {
    if(!preg_match('/^sulb_hist_restore_[a-f0-9]{16}$/D',$v['db'])||!preg_match('#/sulb-shipment-[a-f0-9]{32}$#D',rtrim($dir,'/'))||rtrim($v['d'],'/')!==$dir||(int)$v['offline']!==1||!str_starts_with($v['v'],'8.4.'))throw new RuntimeException('RESET_ONLY_OWNED_OFFLINE_REHEARSAL_ALLOWED');
}
function resetAssertIsolated(PDO $db,string $dir):void {resetNativeIdentity($db->query('SELECT DATABASE() db,@@datadir d,@@skip_networking offline,VERSION() v')->fetch(PDO::FETCH_ASSOC),$dir);}
function resetRehearse(PDO $db,string $dir,array $plan):void {
    resetAssertIsolated($db,$dir);if((int)$db->query('SELECT @@foreign_key_checks')->fetchColumn()!==1)throw new RuntimeException('RESET_FOREIGN_KEYS_MUST_REMAIN_ENABLED');
    $db->beginTransaction();try{foreach($plan['ordered_deletes']as$d){$where=[];$params=[];foreach($d['key']as$k=>$v){$where[]=historyId($k).'=?';$params[]=$v;}$q=$db->prepare('DELETE FROM '.historyId($d['table']).' WHERE '.implode(' AND ',$where));$q->execute($params);if($q->rowCount()!==1)throw new RuntimeException('RESET_DELETE_ROW_COUNT_DRIFT');}
        foreach($plan['tables']as$t=>$counts)if((int)$db->query('SELECT COUNT(*) FROM '.historyId($t))->fetchColumn()!==$counts['preserve'])throw new RuntimeException('RESET_PRESERVED_COUNT_MISMATCH');
        $out=[];foreach(historyInventory($db)as$t=>$def){$s=historyStatsInit();$q=$db->query('SELECT '.historySelectColumns($def['columns']).' FROM '.historyId($t));while(($row=$q->fetch(PDO::FETCH_NUM))!==false)historyStatsAdd($s,historyRow($row));$q->closeCursor();$out[$t]=historyStatsFinish($s);}
        if($out!==$plan['preserved_digests'])throw new RuntimeException('RESET_PRESERVED_BYTES_MISMATCH');
    }finally{if($db->inTransaction())$db->rollBack();}
}
