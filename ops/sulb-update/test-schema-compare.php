<?php
require_once __DIR__.'/schema-compare.php';
$n=0;
function check(bool $ok):void {global $n;$n++;if(!$ok)throw new RuntimeException('SCHEMA_COMPARISON_REGRESSION_FAILED_'.$n);}
$columns=[['COLUMN_NAME'=>'id','DATA_TYPE'=>'bigint','EXTRA'=>'auto_increment','GENERATION_EXPRESSION'=>''],['COLUMN_NAME'=>'note','DATA_TYPE'=>'varchar','EXTRA'=>'','GENERATION_EXPRESSION'=>'']];
$ddl="CREATE TABLE `qa` (\n  `id` bigint NOT NULL AUTO_INCREMENT,\n  `note` varchar(20) DEFAULT 'keep  two spaces',\n  PRIMARY KEY (`id`),\n  KEY `k_note` (`note`),\n  CONSTRAINT `fk_qa` FOREIGN KEY (`id`) REFERENCES `parent` (`id`),\n  CONSTRAINT `check_qa` CHECK (`id` > 0)\n) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$a=['qa'=>['ddl'=>$ddl,'columns'=>$columns,'estimated_bytes'=>1024],'parent'=>['ddl'=>'CREATE TABLE `parent` (`id` bigint NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB','columns'=>[$columns[0]],'estimated_bytes'=>512]];
$b=array_reverse($a,true);$b['qa']['ddl']=str_replace('AUTO_INCREMENT=15','AUTO_INCREMENT=99',$ddl);$b['qa']['columns']=array_map('array_reverse',$columns);$b['qa']['estimated_bytes']=999999;
check(historyInventoryHash($a)!==historyInventoryHash($b));$r=updateSchemaComparison($a,$b);check($r['match']);check($r['table_order_only']);check($r['affected_tables']===0);check($r['differences']['representation_only_tables']===1);
$b=$a;$b['qa']['ddl']=str_replace(' ENGINE=InnoDB AUTO_INCREMENT=15'," ENGINE=InnoDB\n AUTO_INCREMENT=42",$ddl);check(updateSchemaComparison($a,$b)['match']);
$b=$a;$b['qa']['ddl']=str_replace("  PRIMARY KEY (`id`),\n  KEY `k_note` (`note`),","  KEY `k_note` (`note`),\n  PRIMARY KEY (`id`),",$ddl);check(updateSchemaComparison($a,$b)['match']);
foreach(['bigint NOT NULL'=>'bigint NULL','KEY `k_note` (`note`)'=>'KEY `k_note` (`id`)','REFERENCES `parent` (`id`)'=>'REFERENCES `other` (`id`)','CHECK (`id` > 0)'=>'CHECK (`id` >= 0)','utf8mb4_unicode_ci'=>'utf8mb4_bin',"'keep  two spaces'"=>"'keep two spaces'",'`id` bigint NOT NULL AUTO_INCREMENT'=>'`id` bigint NOT NULL']as $old=>$new){$b=$a;$b['qa']['ddl']=str_replace($old,$new,$ddl);check(!updateSchemaComparison($a,$b)['match']);}
$b=$a;unset($b['parent']);$r=updateSchemaComparison($a,$b);check(!$r['match']);check($r['differences']['missing_tables']===1);
$b=$a;$b['qa']['columns']=array_reverse($columns);check(!updateSchemaComparison($a,$b)['match']);
$b=$a;$b['qa']['columns'][0]['EXTRA']='';check(!updateSchemaComparison($a,$b)['match']);
check(!str_contains(json_encode($r),'keep  two spaces'));check(!str_contains(json_encode($r),'parent'));
$b=$a;$a['qa']['ddl']=str_replace("'keep  two spaces'","'keep\r\ntwo spaces'",$ddl);$b['qa']['ddl']=str_replace("'keep  two spaces'","'keep\ntwo spaces'",$ddl);check(!updateSchemaComparison($a,$b)['match']);
$mapping=['utf8mb4_general_ci'=>'utf8mb4','utf8mb4_bin'=>'utf8mb4','latin1_swedish_ci'=>'latin1'];
$before=['qa'=>['ddl'=>"CREATE TABLE `qa` (`name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'safe') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",'columns'=>[]]];
$after=$before;$after['qa']['ddl']=str_replace('COLLATE utf8mb4_general_ci','CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci',$before['qa']['ddl']);
check(!updateSchemaComparison($before,$after)['match']);$r=updateSchemaComparison($before,$after,$mapping);check($r['match']);check($r['column_diagnostics']['charset_representation_only_columns']===1);
check(array_keys($r['column_diagnostics']['properties'])===['REDUNDANT_CHARACTER_SET_DECLARATION']);
check(updateSchemaComparison($after,$before,$mapping)['match']);
foreach(['CHARACTER SET utf8mb4'=>'CHARACTER SET latin1','varchar(100)'=>'varchar(101)','utf8mb4_general_ci'=>'utf8mb4_bin','NOT NULL'=>'NULL',"DEFAULT 'safe'"=>"DEFAULT 'changed'"] as $old=>$new){$bad=$after;$bad['qa']['ddl']=str_replace($old,$new,$after['qa']['ddl']);check(!updateSchemaComparison($before,$bad,$mapping)['match']);}
check(!updateSchemaComparison($before,$after,['utf8mb4_general_ci'=>'latin1'])['match']);
$bad=$after;$bad['qa']['ddl']=str_replace('varchar(100)','decimal(12,3)',$after['qa']['ddl']);$r=updateSchemaComparison($before,$bad,$mapping);check(isset($r['column_diagnostics']['properties']['TYPE_LENGTH_PRECISION']));
check(!str_contains(json_encode($r),"'safe'"));check(!str_contains(json_encode($r),'`name`'));
$numeric=['qa'=>['ddl'=>'CREATE TABLE `qa` (`amount` decimal(12,3) NOT NULL) ENGINE=InnoDB','columns'=>[]]];$bad=$numeric;$bad['qa']['ddl']=str_replace('decimal(12,3)','decimal(12,4)',$numeric['qa']['ddl']);check(!updateSchemaComparison($numeric,$bad,$mapping)['match']);
$generated=['qa'=>['ddl'=>"CREATE TABLE `qa` (`name` varchar(100) COLLATE utf8mb4_general_ci GENERATED ALWAYS AS (concat('x','y')) STORED) ENGINE=InnoDB",'columns'=>[]]];
$bad=$generated;$bad['qa']['ddl']=str_replace("concat('x','y')","concat('x','z')",$generated['qa']['ddl']);check(!updateSchemaComparison($generated,$bad,$mapping)['match']);
$bad=$generated;$bad['qa']['ddl']=str_replace('STORED','VIRTUAL',$generated['qa']['ddl']);check(!updateSchemaComparison($generated,$bad,$mapping)['match']);
echo json_encode(['schema_comparison_tests'=>'PASS','assertions'=>$n,'database_connections'=>0]).PHP_EOL;
