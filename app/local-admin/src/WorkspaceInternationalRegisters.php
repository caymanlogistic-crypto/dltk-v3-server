<?php
declare(strict_types=1);

function workspace_international_register_columns(string $view): array {
    static $schema;
    $schema??=json_decode(file_get_contents(__DIR__.'/international-registers.json'),true,512,JSON_THROW_ON_ERROR);
    return $schema[$view];
}

function workspace_international_new_request(array $table,array $values): array {
    $sequenceKey='international_request_sequence';
    $sequence=(int)wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$sequenceKey])->fetchColumn();
    $existing=(int)wquery("SELECT MAX(CAST(SUBSTRING(v.number,3) AS UNSIGNED)) FROM (
        SELECT JSON_UNQUOTE(JSON_EXTRACT(r.values_json,IF(t.slug=?,'$.F','$.B'))) AS number
        FROM records r JOIN table_definitions t ON t.id=r.table_id WHERE t.slug IN (?,?)
        ) v WHERE v.number REGEXP '^MP[0-9]{1,9}$'",
        [WORKSPACE_INTERNATIONAL_REQUESTS,...array_keys(WORKSPACE_INTERNATIONAL_VIEWS)])->fetchColumn();
    $next=max($sequence,$existing)+1;
    if ($next>999999999) throw new ApiError('request_sequence','Исчерпана нумерация запросов.',409);
    workspace_undo_exclude(static fn()=>wquery('INSERT INTO workspace_meta(`key`,value) VALUES(?,?)
        ON DUPLICATE KEY UPDATE value=VALUES(value)',[$sequenceKey,wjson($next)]));
    $values['F']=sprintf('MP%05d',$next);
    $values['B']=workspace_trip_today()->format('d.m.Y');
    $values['C']=workspace_current_user()['name'];
    $created=wquery("SELECT e.name FROM catalog_entries e JOIN catalog_bindings b ON b.catalog_id=e.catalog_id
        WHERE b.table_id=? AND b.field_key='A' AND e.normalized=? AND e.active=1",[$table['id'],'создан'])->fetchColumn();
    if ($created!==false) $values['A']=$created;
    return $values;
}

function workspace_international_catalog_accepts_details(string $slug,string $field,string $value,int $catalog): bool {
    if ($slug===WORKSPACE_INTERNATIONAL_TABLE) {
        if (in_array($field,['P','Q'],true)) {
            workspace_catalog_validate_name($value);
            return true;
        }
        if ($field==='W') return preg_match('/^(?:Да · .+|Нет|Клиент думает)$/uiD',$value)===1;
        if ($field==='O' && str_contains($value,' · ')) {
            return (bool)vitrine_find_catalog_entry($catalog,explode(' · ',$value,2)[0]);
        }
    }
    return (($slug===WORKSPACE_INTERNATIONAL_TABLE && $field==='L') ||
        ($slug===WORKSPACE_INTERNATIONAL_REQUESTS && $field==='K')) &&
        preg_match('/^(?:Мест|Упаковка|Объём, м³|Размеры|Примечание): \S/u',$value)===1;
}

function workspace_international_register_value(string $slug,string $field,string $value): string {
    if ($slug!==WORKSPACE_INTERNATIONAL_TABLE) return $value;
    if ($field==='M' && $value!=='') {
        if (!preg_match('/^\d{1,3}$/D',trim($value)) || (int)$value<1 || (int)$value>200) {
            throw new ApiError('international_quantity','Укажите целое количество контейнеров от 1 до 200.');
        }
        return (string)(int)$value;
    }
    if ($field==='W' && $value!=='') {
        $parts=explode(' · ',$value,2);
        $state=match (mb_strtolower(trim($parts[0]))) {
            'да'=>'Да','нет'=>'Нет','клиент думает'=>'Клиент думает',default=>null,
        };
        if ($state!==null) {
            $address=trim($parts[1]??'');
            if ($state==='Да' && $address==='') throw new ApiError('international_pickup','Укажите адрес автовывоза.');
            return $state.($state==='Да' ? ' · '.$address : '');
        }
    }
    if ($field==='B' && preg_match('/^MP[0-9]{1,9}$/iD',trim($value))) return strtoupper(trim($value));
    return in_array($field,['P','Q'],true) ? mb_strtoupper(trim($value)) : $value;
}

function workspace_international_request_stage(array $table,array $record,array &$values,string $status,array $actor,string $request,string $operation): array {
    $fields=match (vitrine_status_key($status)) {
        'ждем ставки'=>['U'],
        'прокотировано'=>['U','V'],
        default=>[],
    };
    $patches=[];
    $time=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('d.m.Y H:i');
    foreach ($fields as $field) {
        if (workspace_string($values[$field]??'')!=='') continue;
        $patch=vitrine_update_catalog_value($table,$record,$values,$field,$time,'',$actor,'edit',$request,$operation,false,publish:false);
        if ($patch && workspace_can('field',$field,'view',$table['id'])) $patches[]=$patch;
    }
    return $patches;
}

function workspace_international_request_choices(): array {
    $id=workspace_international_resources()['tables'][WORKSPACE_INTERNATIONAL_REQUESTS]??0;
    if (!$id || !workspace_can('table',(string)$id,'view',$id) || !workspace_can('field','F','view',$id)) return [];
    $options=[];
    foreach (wquery("SELECT JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.F')) AS number
        FROM records WHERE table_id=? AND archived=0 AND row_num>1 ORDER BY row_num DESC LIMIT 300",
        [$id]) as $request) {
        $number=$request['number']??'';
        if (preg_match('/^MP[0-9]{1,9}$/D',$number)) $options[$number]=['value'=>$number,'label'=>$number];
    }
    return array_values($options);
}

function workspace_international_fill_from_request(array $table,array $record,array &$values,string $number,array $actor,string $request,string $operation): array {
    $number=mb_strtoupper(trim($number));
    if (!preg_match('/^MP[0-9]{1,9}$/D',$number)) return [];
    $sourceTable=workspace_international_resources()['tables'][WORKSPACE_INTERNATIONAL_REQUESTS]??0;
    if (!$sourceTable || !workspace_can('table',(string)$sourceTable,'view',$sourceTable) ||
        !workspace_can('field','F','view',$sourceTable)) return [];
    $source=wquery("SELECT r.id,r.values_json FROM records r WHERE r.table_id=? AND r.archived=0
        AND JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.F'))=? LIMIT 2",[$sourceTable,$number])->fetchAll();
    if (count($source)!==1) return [];
    $data=json_decode($source[0]['values_json'],true,512,JSON_THROW_ON_ERROR);
    $targetBindings=vitrine_generic_catalog_bindings($table);
    $sourceBindings=vitrine_generic_catalog_bindings(['id'=>$sourceTable,'internationalRegisters'=>true,'slug'=>WORKSPACE_INTERNATIONAL_REQUESTS]);
    $patches=[];
    foreach (['E'=>'E','R'=>'G','O'=>'H','P'=>'N','X'=>'O'] as $target=>$field) {
        if (workspace_string($values[$target]??'')!=='' || !workspace_can('field',$field,'view',$sourceTable) ||
            !workspace_can('field',$target,'view',$table['id']) || !workspace_can('field',$target,'edit',$table['id'])) continue;
        $value=workspace_string($data[$field]??'');
        if ($value==='') continue;
        $catalog=$targetBindings[$target]??null;
        $entry=null;
        if ($target!=='X') {
            if ($catalog===null || ($sourceBindings[$field]??null)!==$catalog || !workspace_can('catalog',(string)$catalog,'view',$sourceTable) ||
                !workspace_can('catalog',(string)$catalog,'view',$table['id'])) continue;
            $entry=wquery("SELECT e.id,e.name FROM record_references rr JOIN catalog_entries e ON e.id=rr.entry_id
                WHERE rr.record_id=? AND rr.field_key=? AND e.catalog_id=? AND e.active=1",
                [$source[0]['id'],$field,$catalog])->fetch() ?: vitrine_find_catalog_entry($catalog,$value);
            if (!$entry) continue;
            $value=workspace_international_register_value($table['slug'],$target,$entry['name']);
        }
        $patch=vitrine_update_catalog_value($table,$record,$values,$target,$value,'',$actor,'edit',$request,$operation,false,publish:false);
        if ($patch && $entry) {
            wquery('INSERT INTO record_references(record_id,field_key,entry_id) VALUES(?,?,?)
                ON DUPLICATE KEY UPDATE entry_id=VALUES(entry_id)',[$record['id'],$target,$entry['id']]);
            $patch+=['referenceId'=>(int)$entry['id'],'catalogId'=>$catalog];
        }
        if ($patch) $patches[]=$patch;
    }
    return $patches;
}


function workspace_international_customer_emails(array $table): array {
    if ($table['slug']!==WORKSPACE_INTERNATIONAL_TABLE || empty($table['internationalRegisters']) ||
        !workspace_can('field','E','view',$table['id']) || !workspace_can('field','F','view',$table['id'])) return [];
    $catalog=vitrine_generic_catalog_bindings($table)['E']??null;
    if ($catalog!==null && !workspace_can('catalog',(string)$catalog,'view',$table['id'])) return [];
    $groups=[];
    foreach (wquery("SELECT DISTINCT JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.E')) AS client,
        JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.F')) AS emails FROM records WHERE table_id=? AND archived=0",
        [$table['id']]) as $known) {
        if (trim($known['client']??'')==='') continue;
        $client=vitrine_catalog_key($known['client']);
        preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i',$known['emails']??'',$matches);
        foreach ($matches[0] as $email) $groups[$client][strtolower($email)]=$email;
    }
    return array_map(static fn(array $emails): array=>array_values($emails),$groups);
}
