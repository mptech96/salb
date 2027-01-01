<?php

/** Narrow additive schema contract. Pure checks never authorize production writes. */
require_once __DIR__.'/../sulb-rc/history-archive.php';
function commercialColumns(): array
{
    return [
        'company_settings' => ['shipment_pricing_mode' => ['varchar', true, null]],
        'shipment_items' => ['preliminary_price_state' => ['varchar', false, 'LEGACY'], 'preliminary_price_snapshot' => ['json', true, null]],
        'shipment_costs' => ['cost_bearer' => ['varchar', false, 'COMPANY'], 'billing_treatment' => ['varchar', false, 'INTERNAL'], 'billing_item_id' => ['bigint', true, null], 'financial_treatment' => ['varchar', false, 'COMPANY'], 'payer_type' => ['varchar', true, null], 'payer_id' => ['bigint', true, null], 'claim_party_type' => ['varchar', true, null], 'claim_party_id' => ['bigint', true, null], 'claim_account_id' => ['bigint', true, null], 'claim_journal_id' => ['bigint', true, null], 'settlement_journal_id' => ['bigint', true, null], 'billing_tax_code_id' => ['bigint', true, null], 'financial_policy_snapshot' => ['json', true, null]],
        'purchase_invoice_lines' => ['final_price_state' => ['varchar', false, 'LEGACY'], 'source_pricing_snapshot' => ['json', true, null], 'shipment_cost_id' => ['bigint', true, null], 'billing_cost_snapshot' => ['json', true, null]],
        'sales_invoice_lines' => ['final_price_state' => ['varchar', false, 'LEGACY'], 'source_pricing_snapshot' => ['json', true, null], 'shipment_cost_id' => ['bigint', true, null], 'billing_cost_snapshot' => ['json', true, null]],
    ];
}
function commercialForeignKeys(): array
{
    return ['shipment_costs' => ['billing_item_id' => 'items', 'claim_account_id' => 'accounts', 'claim_journal_id' => 'journal_entries', 'settlement_journal_id' => 'journal_entries', 'billing_tax_code_id' => 'tax_codes'], 'purchase_invoice_lines' => ['shipment_cost_id' => 'shipment_costs'], 'sales_invoice_lines' => ['shipment_cost_id' => 'shipment_costs']];
}
function commercialPlan(): array
{
    return json_decode(file_get_contents(__DIR__.'/release-plan.json'), true, 512, JSON_THROW_ON_ERROR);
}
function commercialRequire(bool $ok, string $code): void
{
    if (! $ok) {
        throw new RuntimeException($code);
    }
}
function commercialMetadata(PDO $db): array
{
    $out = ['tables' => [], 'objects' => []];
    foreach ($db->query('SELECT TABLE_NAME,ENGINE,TABLE_TYPE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC) as $t) {
        commercialRequire($t['ENGINE'] === 'InnoDB' && $t['TABLE_TYPE'] === 'BASE TABLE', 'COMMERCIAL_INNODB_TABLES_REQUIRED');
        $name = $t['TABLE_NAME'];
        $id = historyId($name);
        $columns = $db->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,DATA_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,GENERATION_EXPRESSION,CHARACTER_SET_NAME,COLLATION_NAME,COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $columns->execute([$name]);
        $cols = [];
        foreach ($columns->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['COLUMN_NAME']] = $c;
        }
        $indexes = $db->query('SHOW INDEX FROM '.$id)->fetchAll(PDO::FETCH_ASSOC);
        $indices = [];
        foreach ($indexes as $i) {
            unset($i['Cardinality']);
            $indices[$i['Key_name']][] = $i;
        }
        $q = $db->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION');
        $q->execute([$name]);
        $fks = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $fk) {
            commercialRequire($fk['REFERENCED_TABLE_SCHEMA'] === $db->query('SELECT DATABASE()')->fetchColumn(), 'COMMERCIAL_CROSS_SCHEMA_REFERENCE');
            unset($fk['REFERENCED_TABLE_SCHEMA']);
            $fks[$fk['CONSTRAINT_NAME']][] = $fk;
        }
        $checks = $db->prepare("SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=DATABASE() AND tc.TABLE_NAME=? AND tc.CONSTRAINT_TYPE='CHECK' ORDER BY tc.CONSTRAINT_NAME");
        $checks->execute([$name]);
        $out['tables'][$name] = ['checks' => $checks->fetchAll(PDO::FETCH_ASSOC), 'engine' => $t['ENGINE'], 'collation' => $t['TABLE_COLLATION'], 'columns' => $cols, 'indexes' => $indices, 'foreign_keys' => $fks];
    }
    foreach (['TRIGGERS' => ['TRIGGER_NAME', 'ACTION_STATEMENT'], 'ROUTINES' => ['ROUTINE_NAME', 'ROUTINE_DEFINITION'], 'EVENTS' => ['EVENT_NAME', 'EVENT_DEFINITION']] as $table => [$name,$body]) {
        $schema = $table === 'TRIGGERS' ? 'TRIGGER_SCHEMA' : ($table === 'ROUTINES' ? 'ROUTINE_SCHEMA' : 'EVENT_SCHEMA');
        $out['objects'][$table] = $db->query('SELECT * FROM information_schema.'.historyId($table).' WHERE '.historyId($schema).'=DATABASE() ORDER BY '.historyId($name))->fetchAll(PDO::FETCH_ASSOC);
    }

    return $out;
}
function commercialBefore(array $state): void
{
    foreach (commercialColumns() as $table => $columns) {
        commercialRequire(isset($state['tables'][$table]), 'COMMERCIAL_BASE_TABLE_REQUIRED');
        foreach ($columns as $name => $spec) {
            commercialRequire(! isset($state['tables'][$table]['columns'][$name]), 'COMMERCIAL_ALREADY_OR_PARTIALLY_APPLIED');
        }
    }
    foreach (['items', 'accounts', 'journal_entries', 'tax_codes', 'migrations'] as $table) {
        commercialRequire(isset($state['tables'][$table]), 'COMMERCIAL_DEPENDENCY_TABLE_REQUIRED');
    }
    foreach (commercialForeignKeys() as $table => $links) {
        foreach ($links as $target) {
            $column = $state['tables'][$target]['columns']['id'] ?? [];
            commercialRequire(($column['COLUMN_TYPE'] ?? null) === 'bigint unsigned', 'COMMERCIAL_FK_TARGET_TYPE_REQUIRED');
        }
    }
}
function commercialAfter(array $before, array $after): void
{
    commercialRequire(array_keys($before['tables']) === array_keys($after['tables']), 'COMMERCIAL_TABLE_SET_CHANGED');
    commercialRequire($before['objects'] === $after['objects'], 'COMMERCIAL_DATABASE_OBJECTS_CHANGED');
    $additions = commercialColumns();
    $expectedForeign = commercialForeignKeys();
    foreach ($before['tables'] as $table => $old) {
        $new = $after['tables'][$table];
        commercialRequire($old['checks'] === $new['checks'], 'COMMERCIAL_CHECK_CONSTRAINT_CHANGED');
        commercialRequire($old['engine'] === $new['engine'] && $old['collation'] === $new['collation'], 'COMMERCIAL_TABLE_OPTIONS_CHANGED');
        foreach ($old['columns'] as $name => $definition) {
            commercialRequire(($new['columns'][$name] ?? null) === $definition, 'COMMERCIAL_EXISTING_COLUMN_CHANGED');
        }
        $added = array_diff_key($new['columns'], $old['columns']);
        $want = $additions[$table] ?? [];
        commercialRequire(count($added) === count($want) && ! array_diff_key($added, $want), 'COMMERCIAL_COLUMN_SCOPE_CHANGED');
        foreach ($want as $name => [$type,$nullable,$default]) {
            $c = $added[$name];
            if ($type === 'varchar') {
                commercialRequire($c['COLUMN_TYPE'] === 'varchar('.(in_array($name, ['preliminary_price_state', 'final_price_state'], true) ? 12 : 20).')', 'COMMERCIAL_NEW_COLUMN_LENGTH_CHANGED');
            }commercialRequire($c['DATA_TYPE'] === $type && ($c['IS_NULLABLE'] === 'YES') === $nullable && $c['COLUMN_DEFAULT'] === $default && ($type !== 'bigint' || $c['COLUMN_TYPE'] === 'bigint unsigned'), 'COMMERCIAL_NEW_COLUMN_DEFINITION_CHANGED');
        }
        foreach (['indexes', 'foreign_keys'] as $key) {
            foreach ($old[$key] as $name => $definition) {
                commercialRequire(($new[$key][$name] ?? null) === $definition, 'COMMERCIAL_EXISTING_CONSTRAINT_CHANGED');
            }
        }
        $fks = array_diff_key($new['foreign_keys'], $old['foreign_keys']);
        $targets = $expectedForeign[$table] ?? [];
        commercialRequire(count($fks) === count($targets), 'COMMERCIAL_FK_SCOPE_CHANGED');
        $seen = [];
        foreach ($fks as $fk) {
            commercialRequire(count($fk) === 1, 'COMMERCIAL_COMPOSITE_FK_UNEXPECTED');
            $f = $fk[0];
            $column = $f['COLUMN_NAME'];
            commercialRequire(($targets[$column] ?? null) === $f['REFERENCED_TABLE_NAME'] && $f['REFERENCED_COLUMN_NAME'] === 'id' && in_array($f['DELETE_RULE'], ['RESTRICT', 'NO ACTION'], true) && in_array($f['UPDATE_RULE'], ['RESTRICT', 'NO ACTION'], true), 'COMMERCIAL_FK_RULE_CHANGED');
            $seen[] = $column;
        }
        $indices = array_diff_key($new['indexes'], $old['indexes']);
        commercialRequire(count($indices) === count($targets), 'COMMERCIAL_INDEX_SCOPE_CHANGED');
        foreach ($indices as $index) {
            commercialRequire(count($index) === 1 && isset($targets[$index[0]['Column_name']]) && (int) $index[0]['Non_unique'] === 1 && $index[0]['Index_type'] === 'BTREE', 'COMMERCIAL_INDEX_DEFINITION_CHANGED');
        }
    }
}
function commercialRowProof(PDO $db, array $metadata): array
{
    $out = [];
    $names = array_column(commercialPlan()['migrations'], 'name');
    $buffered = $db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        foreach ($metadata['tables'] as $table => $shape) {
            $columns = array_values($shape['columns']);
            $select = implode(',', array_map(fn ($c) => historyId($c['COLUMN_NAME']), $columns));
            $sql = 'SELECT '.$select.' FROM '.historyId($table);
            $args = [];
            if ($table === 'migrations') {
                $sql .= ' WHERE migration NOT IN (?,?)';
                $args = $names;
            }$q = $db->prepare($sql);
            $q->execute($args);
            $stats = historyStatsInit();
            while (($row = $q->fetch(PDO::FETCH_NUM)) !== false) {
                historyStatsAdd($stats, historyRow($row));
            }$out[$table] = historyStatsFinish($stats);
            $q->closeCursor();
        }

    } finally {
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
    }

    return $out;
}
function commercialNoNewMeanings(PDO $db): bool
{
    foreach (commercialColumns() as $table => $columns) {
        foreach ($columns as $name => [$type,$null,$default]) {
            $sql = 'SELECT 1 FROM '.historyId($table).' WHERE '.historyId($name).($default === null ? ' IS NOT NULL' : ' <> '.$db->quote($default)).' LIMIT 1';
            if ($db->query($sql)->fetchColumn() !== false) {
                return false;
            }
        }
    }

    return true;
}
function commercialIntegrity(PDO $db): array
{
    $orphans = 0;
    $schema = $db->query('SELECT DATABASE()')->fetchColumn();
    $rows = $db->query('SELECT TABLE_NAME,CONSTRAINT_NAME,COLUMN_NAME,REFERENCED_TABLE_SCHEMA,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
    $fks = [];
    foreach ($rows as $r) {
        commercialRequire($r['REFERENCED_TABLE_SCHEMA'] === $schema, 'COMMERCIAL_EXTERNAL_FK');
        $fks[$r['TABLE_NAME'].'.'.$r['CONSTRAINT_NAME']][] = $r;
    }
    foreach ($fks as $fk) {
        $join = [];
        $nonnull = [];
        foreach ($fk as $r) {
            $join[] = 'c.'.historyId($r['COLUMN_NAME']).'=p.'.historyId($r['REFERENCED_COLUMN_NAME']);
            $nonnull[] = 'c.'.historyId($r['COLUMN_NAME']).' IS NOT NULL';
        }$orphans += (int) $db->query('SELECT COUNT(*) FROM '.historyId($fk[0]['TABLE_NAME']).' c LEFT JOIN '.historyId($fk[0]['REFERENCED_TABLE_NAME']).' p ON '.implode(' AND ', $join).' WHERE '.implode(' AND ', $nonnull).' AND p.'.historyId($fk[0]['REFERENCED_COLUMN_NAME']).' IS NULL')->fetchColumn();
    }
    $unbalanced = (int) $db->query('SELECT COUNT(*) FROM (SELECT journal_entry_id FROM journal_entry_lines GROUP BY journal_entry_id HAVING SUM(debit)<>SUM(credit)) q')->fetchColumn();
    commercialRequire($orphans === 0, 'COMMERCIAL_FOREIGN_KEY_ORPHANS');
    commercialRequire($unbalanced === 0, 'COMMERCIAL_UNBALANCED_EXISTING_JOURNAL');

    return ['foreign_key_orphans' => $orphans, 'unbalanced_journals' => $unbalanced];
}
