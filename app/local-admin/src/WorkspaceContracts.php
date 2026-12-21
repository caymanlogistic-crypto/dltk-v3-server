<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

const WORKSPACE_CONTRACT_CUSTOMER='СПокупателем';
const WORKSPACE_CONTRACT_CARRIER='СПоставщиком';

function workspace_contract_party_records(string $resource,array $inns,bool $live=false): array {
    if (!$inns) return [];
    $prefix=$live ? onec_data_schema_prefix() : '';
    $schema=$prefix!=='' ? rtrim($prefix,'.') : runtime_config()['DB_NAME'];
    $expression="JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"ИНН\"'))";
    $indexFilter='';
    $values=implode(',',array_fill(0,count($inns),'?'));
    $parameters=[$resource,...$inns];
    if (in_array($resource,['counterparties','organizations'],true)
        && count(preg_grep('/^(?:\d{10}|\d{12})$/D',$inns))===count($inns)) {
        static $indexedInn=[];
        $indexedInn[$schema]??=(bool)wquery("SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=? AND TABLE_NAME='onec_data_records'
            AND INDEX_NAME='onec_ezz_party_inn' AND COLUMN_NAME='ezz_party_inn' LIMIT 1",[$schema])->fetchColumn();
        if ($indexedInn[$schema]) {
            $indexFilter=" AND ezz_party_inn IN ($values)";
            array_push($parameters,...$inns);
        }
    }
    $rows=wquery("SELECT ref_key,payload,$expression AS inn FROM {$prefix}onec_data_records WHERE resource=? AND source_present=1
        AND $expression IN ($values)$indexFilter",$parameters);
    $groups=[];
    foreach ($rows as $row) $groups[$row['inn']][]=$row;
    return $groups;
}

function workspace_contract_parties(string $resource,string $inn,string $kpp='',?array $rows=null,
    bool $allowBlockedFallback=false): array {
    $rows??=workspace_contract_party_records($resource,[$inn])[$inn]??[];
    $matches=$blocked=[];
    foreach ($rows as $row) {
        $party=json_decode($row['payload'],true);
        if (!is_array($party) || !empty($party['DeletionMark']) || !empty($party['IsFolder'])
            || !empty($party['ВАрхиве'])
            || ($kpp!=='' && trim((string)($party['КПП']??''))!==$kpp)) continue;
        $reference=onec_data_guid($row['ref_key']);
        if ($reference===null) continue;
        if (empty($party['dv_Заблокирован'])) $matches[$reference]=$party;
        elseif ($allowBlockedFallback) $blocked[$reference]=$party;
    }
    return $matches ?: $blocked;
}

function workspace_contract_kind(string $kind): string {
    return match ($kind) {
        WORKSPACE_CONTRACT_CUSTOMER=>'С покупателем',
        WORKSPACE_CONTRACT_CARRIER=>'С поставщиком',
        default=>trim(preg_replace('/(?<=[а-яёА-ЯЁ])(?=[А-ЯЁ])/u',' ',$kind)??$kind),
    };
}

function workspace_contract_date(?string $value): string {
    $day=substr($value??'',0,10);
    return $day>='1000-01-01' && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day)
        && checkdate((int)substr($day,5,2),(int)substr($day,8,2),(int)$day) ? $day : '';
}

function workspace_contract_status(array $row,string $day): string {
    if (!empty($row['DeletionMark'])) return 'Помечен на удаление';
    if (!empty($row['ДоговорЗакрыт'])) return 'Закрыт';
    $start=workspace_contract_date($row['Дата']??null);
    $end=workspace_contract_date($row['СрокДействия']??null);
    if ($start!=='' && $start>$day) return 'Ещё не действует';
    if ($end!=='' && $end<$day) return 'Истёк';
    return 'Действует';
}

// A counterparty may be both a customer and a carrier under the same organisation.
function workspace_contract_key(string $party,string $org,string $kind): string {
    return 'contract_default_'.hash('sha256',wjson([$party,$org,$kind]));
}

function workspace_contract_preferred(string $party,string $org,string $kind): ?string {
    $ref=wquery("SELECT value->>'$.ref' FROM workspace_meta WHERE `key`=?",
        [workspace_contract_key($party,$org,$kind)])->fetchColumn();
    return onec_data_guid($ref);
}

function workspace_contract_defaults(): array {
    $saved=[];
    foreach (wquery("SELECT value FROM workspace_meta WHERE `key` LIKE 'contract!_default!_%' ESCAPE '!'") as $row) {
        $item=json_decode($row['value'],true,16,JSON_THROW_ON_ERROR);
        $saved[workspace_contract_key($item['party'],$item['org'],$item['kind'])]=$item['ref'];
    }
    return $saved;
}

function workspace_contract_identity(array $row): ?array {
    $party=onec_data_guid($row['Owner_Key']??null)??onec_data_guid($row['Контрагент_Key']??null);
    $org=onec_data_guid($row['Организация_Key']??null);
    $ref=onec_data_guid($row['Ref_Key']??null);
    $kind=$row['ВидДоговора']??'';
    return $party && $org && $ref && in_array($kind,[WORKSPACE_CONTRACT_CUSTOMER,WORKSPACE_CONTRACT_CARRIER],true)
        ? compact('party','org','kind','ref') : null;
}

function workspace_contract_load(string $ref): ?array {
    $json=wquery("SELECT payload FROM onec_data_records WHERE resource='contracts' AND ref_key=? AND source_present=1",
        [$ref])->fetchColumn();
    return $json ? json_decode($json,true,64,JSON_THROW_ON_ERROR) : null;
}

// Save inside the caller's write transaction. An automatic choice must still match its known preference.
function workspace_contract_remember(array $choice,?array $expected=null): void {
    if (!workspace_db()->inTransaction()) throw new LogicException('Saving a contract preference requires a transaction.');
    $key=workspace_contract_key($choice['party'],$choice['org'],$choice['kind']);
    $previous=wquery('SELECT value FROM workspace_meta WHERE `key`=? FOR UPDATE',[$key])->fetchColumn();
    $old=$previous ? json_decode($previous,true,16,JSON_THROW_ON_ERROR) : null;
    if (($old['ref']??null)===$choice['ref']) return;
    if ($expected!==null && ($old['ref']??null)!==$expected['ref']) return;
    wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) AS incoming ON DUPLICATE KEY UPDATE value=incoming.value',
        [$key,wjson($choice)]);
    workspace_audit(['category'=>'client_invoice','action'=>'set_contract_default','label'=>'Договор по умолчанию',
        'before'=>$old,'after'=>$choice]);
}

function workspace_contracts_grid_model(): array {
    workspace_role_matrix_require('catalog.contracts');
    $columns=[];
    foreach (['Контрагент','Номер договора','Дата договора','Организация','По умолчанию','Вид договора',
        'Состояние','ИНН','КПП','Наименование','Действует до','Валюта'] as $label) {
        $columns[]=['letter'=>column_letter(count($columns)+1),'label'=>$label,
            'filter'=>false,'readOnly'=>'Договоры загружаются из 1С.'];
    }
    return ['id'=>0,'directoryKey'=>'contracts','slug'=>'catalog-contracts','title'=>'Договоры','columns'=>$columns];
}

function workspace_contracts_grid_data(?array $requested,bool $complete,bool $ignoreToolbar): array {
    $model=workspace_contracts_grid_model();
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $from=<<<'SQL'
        FROM onec_data_records c
        LEFT JOIN onec_data_records p ON p.resource='counterparties' AND p.source_present=1
            AND p.ref_key=c.payload->>'$.Owner_Key'
        LEFT JOIN onec_data_records o ON o.resource='organizations' AND o.source_present=1
            AND o.ref_key=c.payload->>'$."Организация_Key"'
        WHERE c.resource='contracts' AND c.source_present=1 AND c.payload->>'$.IsFolder'='false'
        SQL;
    if ($search!=='') {
        $from.=<<<'SQL'
             AND LOCATE(LOWER(?),LOWER(CONCAT_WS(' ',p.payload->>'$.Description',p.payload->>'$."ИНН"',
                p.payload->>'$."КПП"',c.payload->>'$."Номер"',c.payload->>'$.Description',o.payload->>'$.Description')))>0
            SQL;
    }
    $ids=array_map('intval',wquery("SELECT c.record_id $from ORDER BY p.payload->>'$.Description',c.record_date DESC,c.record_id",
        $search==='' ? [] : [$search])->fetchAll(PDO::FETCH_COLUMN));
    $positions=array_flip($ids);
    $visible=$requested===null ? ($complete ? $ids : array_slice($ids,0,50)) : array_values(array_intersect($requested,$ids));
    $defaults=workspace_contract_defaults();
    $today=date('Y-m-d');
    $date=static fn(?string $v): string=>implode('.',array_reverse(explode('-',workspace_contract_date($v))));
    $currencies=[];
    foreach (wquery("SELECT ref_key,payload->>'$.Description' name FROM onec_data_records
        WHERE resource='currencies' AND source_present=1") as $currency) $currencies[$currency['ref_key']]=$currency['name'];
    $rows=[];
    foreach (array_chunk($visible,200) as $batch) {
        $slots=implode(',',array_fill(0,count($batch),'?'));
        $sql=<<<'SQL'
            SELECT c.record_id,c.payload,p.payload->>'$.Description' party,p.payload->>'$."ИНН"' inn,
                p.payload->>'$."КПП"' kpp,o.payload->>'$.Description' org
            SQL;
        $records=wquery("$sql $from AND c.record_id IN ($slots)",$search==='' ? $batch : [$search,...$batch])->fetchAll();
        $records=array_column($records,null,'record_id');
        foreach ($batch as $id) {
            $r=$records[$id]??null;
            if (!$r) continue;
            $p=json_decode($r['payload'],true,64,JSON_THROW_ON_ERROR);
            $identity=workspace_contract_identity($p);
            $status=workspace_contract_status($p,$today);
            $chosen=$identity && $status==='Действует' &&
                ($defaults[workspace_contract_key($identity['party'],$identity['org'],$identity['kind'])]??null)===$identity['ref'];
            $values=[$r['party']??'',$p['Номер']??'',$date($p['Дата']??null),$r['org']??'',$chosen?'Да':'',
                workspace_contract_kind($p['ВидДоговора']??''),$status,$r['inn']??'',$r['kpp']??'',$p['Description']??'',
                $date($p['СрокДействия']??null),$currencies[$p['ВалютаВзаиморасчетов_Key']??'']??''];
            $rows[]=['rowIndex'=>$id,'rowLabel'=>$positions[$id]+1,'values'=>array_combine(range('A','L'),$values)];
        }
    }
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>$rows,'rowIds'=>$ids,'palette'=>[],
        'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>$search]];
}
