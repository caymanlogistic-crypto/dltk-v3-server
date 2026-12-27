<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecPages.php';
require_once __DIR__.'/WorkspaceTripBillingTransport.php';
require_once __DIR__.'/WorkspaceContracts.php';
require_once __DIR__.'/WorkspaceClientInvoiceSources.php';
require_once __DIR__.'/WorkspaceTripBillingComposition.php';

const CLIENT_INVOICE_BASE_HISTORY_START='2026-11-01';
const CLIENT_INVOICE_DEFAULT_UNIT='усл.';
const TRIP_BILLING_TEXT_FIELDS = [
    '{контейнер}'=>['H'], '{маршрут}'=>['E','K'], '{откуда}'=>['E'], '{куда}'=>['K'],
    '{дата рейса}'=>['F'], '{госномер}'=>['O'], '{сдача}'=>['M'], '{водитель}'=>['P'],
];

function client_invoice_text_markup(string $text): string {
    $parts=preg_split('/(\{[^{}]*\})/u',$text,-1,PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    foreach ($parts as &$part) {
        $escaped=htmlspecialchars($part,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $part=isset(TRIP_BILLING_TEXT_FIELDS[$part]) ? '<strong class="vitrine-invoice-token">'.$escaped.'</strong>' : $escaped;
    }
    return implode('',$parts);
}

function client_invoice_catalog(bool $write=false): int {
    workspace_role_matrix_require('accounting.templates.view');
    workspace_role_matrix_require('catalog.clients');
    $directory=workspace_client_grid_catalog();
    if (!$directory) throw new ApiError('forbidden','Справочник «Клиенты» недоступен.',403);
    $catalog=(int)$directory['id'];
    workspace_require('catalog',(string)$catalog,'view');
    if ($write && !client_invoice_can_edit($catalog)) {
        throw new ApiError('forbidden','Нет права на изменение шаблонов счетов.',403);
    }
    return $catalog;
}

function client_invoice_can_edit(int $catalog): bool {
    return workspace_role_matrix_can('accounting.templates.edit')
        && workspace_role_matrix_can('catalog.edit') && workspace_can('catalog',(string)$catalog,'edit');
}

function client_invoice_context(int $clientId,bool $write=false): array {
    $catalog=client_invoice_catalog($write);
    $canEdit=client_invoice_can_edit($catalog);
    if ($clientId===0) return ['id'=>0,'name'=>'Базовый шаблон счёта','inn'=>'','legalName'=>'','canEdit'=>$canEdit];
    $client=wquery("SELECT id,name,active FROM catalog_entries e WHERE catalog_id=? AND id=?
        AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))",[$catalog,$clientId])->fetch();
    if (!$client || !$client['active']) throw new ApiError('not_found','Активный клиент не найден.',404);
    $requisites=workspace_client_requisites($catalog,[$clientId])[$clientId]??[];
    return ['id'=>$clientId,'name'=>$client['name'],'inn'=>$requisites['D']??'',
        'legalName'=>$requisites['E']??'', 'canEdit'=>$canEdit];
}

function client_invoice_base_grid(?array $client=null): array {
    $labels=['A'=>'Код 1С','B'=>'Услуга 1С','C'=>$client===null ? 'Текст в базовом шаблоне' : 'Текст в шаблоне',
        'E'=>'Графа Автовывоза','G'=>'Ед.','I'=>'НДС'];
    $columns=[];
    foreach ($labels as $letter=>$label) $columns[]=['letter'=>$letter,'label'=>$label];
    return ['id'=>0,'slug'=>'invoice-templates','title'=>$client===null ? 'Базовый шаблон' : 'Шаблон счёта · '.$client['name'],
        'directoryKey'=>'invoice-templates-base','defaultHiddenColumns'=>[],'columns'=>$columns];
}

function client_invoice_list_grid(): array {
    return ['id'=>0,'slug'=>'invoice-templates','title'=>'Шаблоны счетов','directoryKey'=>'invoice-templates',
        'defaultHiddenColumns'=>[],'columns'=>[
            ['letter'=>'A','label'=>'Клиент'],
            ['letter'=>'B','label'=>'ИНН'],
            ['letter'=>'C','label'=>'Услуг в шаблоне'],
        ]];
}

function client_invoice_page(array $query): array {
    $catalog=client_invoice_catalog();
    $view=($query['tab']??null)==='individual' || (!isset($query['tab']) && isset($query['client'])) ? 'individual' : 'base';
    $search=is_string($query['q']??null) ? mb_substr(trim($query['q']),0,100) : '';
    $canEdit=client_invoice_can_edit($catalog);
    $editorClientId=$view==='individual'
        ? filter_var($query['client']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
    $editorClient=$editorClientId ? client_invoice_context($editorClientId) : null;
    $clientSearch=is_string($query['clientQ']??null) ? mb_substr(trim($query['clientQ']),0,100) : '';
    $clients=[];
    $baseRows=[];
    $baseSources=null;
    $baseState=null;
    if ($view==='base' || $editorClient!==null) {
        $baseClient=$editorClient??client_invoice_context(0);
        $baseState=$editorClient!==null || !$canEdit
            ? client_invoice_saved_state($baseClient) : client_invoice_state($baseClient);
        if ($editorClient!==null && ($baseState['revision']===0 || $baseState['archived'])) {
            throw new ApiError('not_found','Индивидуальный шаблон не найден.',404);
        }
        $baseSources=trip_billing_product_sources($editorClient['id']??null,$baseState['template']['tripSourceColumns']??[]);
        $details=client_invoice_grid_details($baseState);
        $lines=$details['lines']??[];
        $baseRows=$editorClient===null ? client_invoice_base_rows($search,$lines,$baseSources)
            : client_invoice_base_rows($search,$baseState['invoiceLines'],$baseSources,$lines);
    } elseif ($view==='individual') {
        $clients=client_invoice_individual_rows($catalog,$search);
    }
    return compact('view','search','clients','baseRows','baseSources','baseState','editorClient','clientSearch','canEdit');
}

function client_invoice_individual_rows(int $catalog,string $search=''): array {
    $where="COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.details,'$.archived')),'false')<>'true'";
    $args=[$catalog];
    if ($search!=='') {
        $where.=" AND (LOCATE(?,LOWER(e.name))>0 OR LOCATE(?,JSON_UNQUOTE(JSON_EXTRACT(r.value,'$.D')))>0)";
        array_push($args,mb_strtolower($search),$search);
    }
    $rows=wquery("SELECT e.id,e.name,t.revision,JSON_LENGTH(t.details,'$.lines') AS line_count,
        JSON_UNQUOTE(JSON_EXTRACT(r.value,'$.D')) AS inn
        FROM catalog_entries e JOIN client_invoice_templates t ON t.client_id=e.id
        LEFT JOIN workspace_meta r ON r.key=CONCAT('client_requisites_',e.id)
        WHERE e.catalog_id=? AND e.active=1
        AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))
        AND ($where) ORDER BY e.name,e.id",$args)->fetchAll();
    return array_values(workspace_directory_order_entries($rows,'invoice-templates'));
}

function client_invoice_reorder_individual(array $input): array {
    $source=$input['source']??null;
    $target=$input['target']??null;
    $after=$input['after']??null;
    if (!is_int($source) || !is_int($target) || $source===$target || !is_bool($after)) {
        throw new ApiError('invalid_order','Выберите две разные строки шаблонов.');
    }
    $search=client_invoice_text($input['search']??'',100,'Поиск компании');
    $key=workspace_directory_row_order_key('invoice-templates');
    // Lock the saved order before this transaction reads the directory snapshot.
    wquery("INSERT INTO workspace_meta(`key`,value) VALUES(?,'[]') ON DUPLICATE KEY UPDATE value=workspace_meta.value",[$key]);
    $catalog=client_invoice_catalog(true);
    $all=array_map('intval',array_column(client_invoice_individual_rows($catalog),'id'));
    $visible=$search==='' ? $all : array_map('intval',array_column(client_invoice_individual_rows($catalog,$search),'id'));
    $original=array_search($source,$visible,true);
    if ($original===false || !in_array($target,$visible,true)) {
        throw new ApiError('not_found','Шаблон больше не доступен. Обновите список.',404);
    }
    $next=$visible;
    array_splice($next,$original,1);
    $position=array_search($target,$next,true)+(int)$after;
    array_splice($next,$position,0,[$source]);
    if ($next===$visible) return ['changed'=>false];
    $visibleIds=array_fill_keys($visible,true);
    $index=0;
    $order=array_map(static function(int $id) use ($visibleIds,$next,&$index): int {
        return isset($visibleIds[$id]) ? $next[$index++] : $id;
    },$all);
    wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($order),$key]);
    workspace_audit(['label'=>'Порядок индивидуальных шаблонов','before'=>$original+1,'after'=>$position+1,
        'row'=>$source,'action'=>'reorder','category'=>'catalog-order']);
    return ['changed'=>true];
}

function client_invoice_companies(string $search): array {
    $catalog=client_invoice_catalog(true);
    return wquery("SELECT e.id,e.name,JSON_UNQUOTE(JSON_EXTRACT(r.value,'$.D')) AS inn
        FROM catalog_entries e LEFT JOIN client_invoice_templates t ON t.client_id=e.id
        LEFT JOIN workspace_meta r ON r.key=CONCAT('client_requisites_',e.id)
        WHERE e.catalog_id=? AND e.active=1
        AND (t.client_id IS NULL OR JSON_UNQUOTE(JSON_EXTRACT(t.details,'$.archived'))='true')
        AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))
        AND (?='' OR LOCATE(?,LOWER(e.name))>0 OR LOCATE(?,JSON_UNQUOTE(JSON_EXTRACT(r.value,'$.D')))>0)
        ORDER BY e.name,e.id LIMIT 50",[$catalog,$search,mb_strtolower($search),$search])->fetchAll();
}

function client_invoice_json(array $row): array {
    return json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
}

function client_invoice_onec_prefix(): string {
    if (!trip_billing_live_configured() && !trip_billing_diadoc_only()) return '';
    $prefix=onec_data_schema_prefix();
    if ($prefix==='') throw new ApiError('billing_configuration','Подключите справочники боевой 1С.',503);
    return $prefix;
}

function client_invoice_buyers(string $inn,?string $ref=null): array {
    return $inn==='' ? [] : (client_invoice_buyers_by_inn([$inn],$ref)[$inn]??[]);
}

function client_invoice_buyers_by_inn(array $inns,?string $ref=null): array {
    if (!$inns) return [];
    $buyers=[];
    $slots=implode(',',array_fill(0,count($inns),'?'));
    $byRef=$ref===null ? '' : ' AND ref_key=?';
    $params=$ref===null ? $inns : [...$inns,$ref];
    $prefix=client_invoice_onec_prefix();
    static $indexedInn=null;
    $indexedInn??=(bool)wquery("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=?
        AND TABLE_NAME='onec_data_records' AND INDEX_NAME='onec_billing_buyer_inn' LIMIT 1",[rtrim($prefix,'.') ?: runtime_config()['DB_NAME']])->fetchColumn();
    $inn="JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"ИНН\"'))";
    $indexFilter='';
    if ($indexedInn && max(array_map('strlen',$inns))<=32) {
        $indexFilter=" AND counterparty_inn IN ($slots)";
        $params=[...$inns,...$params];
    }
    foreach (wquery("SELECT ref_key,payload FROM {$prefix}onec_data_records WHERE resource='counterparties' AND source_present=1
        $indexFilter AND $inn IN ($slots)$byRef ORDER BY ref_key",$params) as $record) {
        $p=client_invoice_json($record);
        if (!empty($p['IsFolder']) || !empty($p['DeletionMark'])) continue;
        $inn=(string)$p['ИНН'];
        $buyers[$inn][$record['ref_key']]=['name'=>$p['НаименованиеПолное']??$p['Description']??'','inn'=>$inn,'kpp'=>$p['КПП']??''];
    }
    return $buyers;
}

function client_invoice_latest_history(array $buyers): array {
    $prefix=client_invoice_onec_prefix();
    if (!$buyers) return [];
    $known=array_fill_keys($buyers,true);
    $slots=implode(',',array_fill(0,count($buyers),'?'));
    $current="JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент_Key\"'))";
    $legacy="JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент\"'))";
    $latest=[];
    foreach (wquery("SELECT record_date,record_key,$current AS buyer_key,$legacy AS legacy_buyer_key
        FROM {$prefix}onec_data_records WHERE resource='outgoing' AND source_present=1
        AND ($current IN ($slots) OR $legacy IN ($slots))
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Posted'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.DeletionMark'))='false'",[...$buyers,...$buyers]) as $record) {
        foreach ([$record['buyer_key'],$record['legacy_buyer_key']] as $buyer) {
            if ($buyer===null || !isset($known[$buyer])) continue;
            $previous=$latest[$buyer]??null;
            $dateOrder=strcmp((string)$record['record_date'],(string)($previous['record_date']??''));
            if ($previous===null || $dateOrder>0 || ($dateOrder===0 && strcmp($record['record_key'],$previous['record_key'])>0)) {
                $latest[$buyer]=$record;
            }
        }
    }
    if (!$latest) return [];
    $keys=array_values(array_unique(array_column($latest,'record_key')));
    $slots=implode(',',array_fill(0,count($keys),'?'));
    $payloads=array_column(wquery("SELECT ref_key,payload,record_date,record_key,$current AS buyer_key,$legacy AS legacy_buyer_key
        FROM {$prefix}onec_data_records WHERE resource='outgoing' AND source_present=1 AND record_key IN ($slots)
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Posted'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.DeletionMark'))='false'",$keys)->fetchAll(),null,'record_key');
    $history=[];
    foreach ($latest as $buyer=>$record) {
        $row=$payloads[$record['record_key']]??null;
        if (!$row || ($row['buyer_key']!==$buyer && $row['legacy_buyer_key']!==$buyer)) continue;
        unset($row['buyer_key'],$row['legacy_buyer_key']);
        $history[$buyer]=[$row];
    }
    return $history;
}

function client_invoice_history(?string $buyer,bool $latestOnly=false): array {
    $prefix=client_invoice_onec_prefix();
    if ($buyer===null) return [];
    $where="WHERE resource='outgoing' AND source_present=1
        AND (JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент_Key\"'))=? OR JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент\"'))=?)
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Posted'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.DeletionMark'))='false'";
    $columns='ref_key,payload,record_date,record_key';
    $compare=static fn(array $left,array $right): int=>
        strcmp((string)$right['record_date'],(string)$left['record_date']) ?: strcmp($left['record_key'],$right['record_key']);
    if ($latestOnly) {
        $latest=null;
        foreach (wquery("SELECT record_date,record_key FROM {$prefix}onec_data_records $where",[$buyer,$buyer]) as $record) {
            if ($latest===null || $compare($record,$latest)<0) $latest=$record;
        }
        return $latest ? wquery("SELECT $columns FROM {$prefix}onec_data_records $where AND record_key=?",
            [$buyer,$buyer,$latest['record_key']])->fetchAll() : [];
    }
    $rows=wquery("SELECT $columns FROM {$prefix}onec_data_records $where",[$buyer,$buyer])->fetchAll();
    // Keep wide JSON documents out of the MySQL sort buffer.
    usort($rows,$compare);
    return $rows;
}

function client_invoice_references(?string $buyer): array {
    return client_invoice_references_for_contexts([compact('buyer')])[0];
}

function client_invoice_references_for_contexts(array $contexts): array {
    $prefix=client_invoice_onec_prefix();
    if (!$contexts) return [];
    $buyers=[];
    foreach ($contexts as $context) {
        if ($context['buyer']!==null) $buyers[$context['buyer']]=true;
    }
    $issuer=['organizations'=>[],'currencies'=>[]];
    foreach (array_keys($issuer) as $resource) {
        foreach (wquery("SELECT ref_key,payload FROM {$prefix}onec_data_records WHERE resource=? AND source_present=1",[$resource]) as $row) {
            $p=client_invoice_json($row);
            if (empty($p['DeletionMark']) && empty($p['IsFolder'])) {
                $issuer[$resource][$row['ref_key']]=$p['Description']??'';
            }
        }
    }
    $owned=$info=[];
    if ($buyers) {
        $defaults=workspace_contract_defaults();
        $day=date('Y-m-d');
        $keys=array_keys($buyers);
        $slots=implode(',',array_fill(0,count($keys),'?'));
        $owner="JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Owner_Key'))";
        $counterparty="JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент_Key\"'))";
        foreach (wquery("SELECT payload FROM {$prefix}onec_data_records WHERE resource='contracts' AND source_present=1
            AND ($owner IN ($slots) OR $counterparty IN ($slots)) ORDER BY record_date DESC,ref_key", [...$keys,...$keys]) as $row) {
            $p=client_invoice_json($row);
            $choice=workspace_contract_identity($p);
            if (!$choice || !isset($buyers[$choice['party']],$issuer['organizations'][$choice['org']])
                || $choice['kind']!==WORKSPACE_CONTRACT_CUSTOMER || !empty($p['IsFolder'])
                || workspace_contract_status($p,$day)!=='Действует') continue;
            $buyer=$choice['party'];
            $ref=$choice['ref'];
            $currency=onec_data_guid($p['ВалютаВзаиморасчетов_Key']??$p['Валюта_Key']??null);
            if ($currency && !isset($issuer['currencies'][$currency])) continue;
            $key=workspace_contract_key($buyer,$choice['org'],$choice['kind']);
            $owned[$buyer][$ref]=trim($p['Description']??'') ?: ($p['Номер']??'');
            $info[$buyer][$ref]=['seller'=>$choice['org'],'currency'=>$currency,'preferred'=>($defaults[$key]??null)===$ref,
                'number'=>trim((string)($p['Номер']??'')),'date'=>workspace_contract_date($p['Дата']??null)];
        }
    }
    $result=[];
    foreach ($contexts as $id=>$context) {
        $buyer=$context['buyer']??'';
        $result[$id]=['contracts'=>$owned[$buyer]??[],'contractInfo'=>$info[$buyer]??[]]+$issuer;
    }
    return $result;
}

function client_invoice_apply_contract(array $details,array $refs): array {
    $seller=$details['seller']??'';
    $currency=$details['currency']??'';
    $available=array_filter($refs['contractInfo'],static fn(array $info): bool=>
        ($seller==='' || $info['seller']===$seller) && ($currency==='' || !$info['currency'] || $info['currency']===$currency));
    $eligible=array_filter($available,static fn(array $info): bool=>$info['preferred']);
    if (count($eligible)===1 && ($seller!=='' || count(array_unique(array_column($available,'seller')))===1)) {
        $ref=array_key_first($eligible);
        $details['contract']=$ref;
        $details['seller']=$eligible[$ref]['seller'];
        if ($eligible[$ref]['currency']) $details['currency']=$eligible[$ref]['currency'];
    } elseif (!isset($available[$details['contract']??''])) {
        $details['contract']='';
    }
    return $details;
}

function client_invoice_check_contract(array $details,array $refs): void {
    if (empty($details['contract'])) return;
    $info=$refs['contractInfo'][$details['contract']]??null;
    if (!$info || $info['seller']!==$details['seller'] || ($info['currency'] && $info['currency']!==$details['currency'])) {
        throw new ApiError('invalid_invoice','Выберите действующий договор для покупателя, поставщика и валюты счёта.',422);
    }
}

function client_invoice_scope_contracts(array $refs,array $saved): array {
    $allowed=array_fill_keys([$saved['contract']??''],true);
    $refs['contracts']=array_intersect_key($refs['contracts'],$allowed);
    $refs['contractInfo']=array_intersect_key($refs['contractInfo'],$allowed);
    foreach ($refs['contractInfo'] as $ref=>$info) $refs['contractInfo'][$ref]['preferred']=false;
    return $refs;
}

function client_invoice_remember_contract(array $details,array $input): void {
    if (($input['contractChosen']??false)!==true || empty($details['contract'])) return;
    workspace_role_matrix_require('catalog.contracts');
    $row=workspace_contract_load($details['contract']);
    $choice=$row ? workspace_contract_identity($row) : null;
    $currency=onec_data_guid($row['ВалютаВзаиморасчетов_Key']??$row['Валюта_Key']??null);
    if (!$choice || $choice['kind']!==WORKSPACE_CONTRACT_CUSTOMER || $choice['party']!==$details['buyer']
        || $choice['org']!==$details['seller'] || ($currency && $currency!==$details['currency'])
        || workspace_contract_status($row,date('Y-m-d'))!=='Действует') {
        throw new ApiError('invalid_invoice','Выберите действующий договор для покупателя, поставщика и валюты счёта.',422);
    }
    workspace_contract_remember($choice);
}

function client_invoice_products(?array $ids=null,string $search=''): array {
    if ($ids===[]) return [];
    $prefix=client_invoice_onec_prefix();
    $sql="SELECT ref_key,payload FROM {$prefix}onec_data_records WHERE resource='products' AND source_present=1
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Услуга\"'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.DeletionMark'))='false'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.IsFolder'))='false'";
    $params=[];
    if ($ids!==null) {
        $sql.=' AND ref_key IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        $params=$ids;
    } else {
        $sql.=" AND (LOCATE(?,LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Code'))))>0
            OR LOCATE(?,LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description'))))>0)";
        $params=array_fill(0,2,mb_strtolower($search));
    }
    $sql.=" ORDER BY JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description')),ref_key";
    if ($ids===null) $sql.=' LIMIT 50';
    $products=[];
    foreach (wquery($sql,$params) as $record) {
        $p=client_invoice_json($record);
        $products[$record['ref_key']]=['name'=>$p['Description']??'','code'=>$p['Code']??''];
        if ($ids===null) {
            $vat=preg_replace('/^НДС/u','',(string)($p['СтавкаНДС']??''));
            if (in_array($vat,['БезНДС','НеОблагается'],true)) $vat='none';
            $products[$record['ref_key']]['vat']=workspace_expense_vat_rate($vat)??'';
        }
    }
    return $products;
}

function client_invoice_base_history_products(): array {
    $prefix=client_invoice_onec_prefix();
    $refs=[];
    foreach (wquery("SELECT DISTINCT
            JSON_UNQUOTE(JSON_EXTRACT(l.payload,'$.\"Номенклатура_Key\"')) AS product_key,
            JSON_UNQUOTE(JSON_EXTRACT(l.payload,'$.\"Номенклатура\"')) AS product_ref
        FROM {$prefix}onec_data_records i
        JOIN {$prefix}onec_data_records l ON l.resource='outgoingLines' AND l.ref_key=i.ref_key AND l.source_present=1
        WHERE i.resource='outgoing' AND i.source_present=1 AND i.record_date>=?
        AND COALESCE(TRIM(JSON_UNQUOTE(JSON_EXTRACT(l.payload,'$.\"СтавкаНДС\"'))),'') NOT IN ('НДС0','0','0%')
        AND JSON_UNQUOTE(JSON_EXTRACT(i.payload,'$.Posted'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(i.payload,'$.DeletionMark'))='false'",[CLIENT_INVOICE_BASE_HISTORY_START]) as $row) {
        $ref=onec_data_guid($row['product_key']) ?? onec_data_guid($row['product_ref']);
        if ($ref!==null) $refs[$ref]=true;
    }
    return array_keys($refs);
}

function client_invoice_grid_details(array $state): array {
    return $state['client']['id']===0 || isset($state['template']['lines']) ? $state['template'] : $state['initial'];
}

function client_invoice_service_unit(?string $unit,?string $code=null): string {
    $unit=trim($unit??'');
    if ($unit!=='' || in_array($code,['БП-00004671','БП-00004812'],true)) return $unit;
    return CLIENT_INVOICE_DEFAULT_UNIT;
}

function client_invoice_base_rows(string $search,array $lines,?array $sourceData,?array $individualLines=null): array {
    $bindingIndex=$sourceData['products']??null;
    $historyProductIds=$individualLines===null ? client_invoice_base_history_products() : [];
    $individualIndexes=[];
    foreach ($individualLines??[] as $index=>$line) $individualIndexes[$line['product']][]=$index;
    if ($individualLines!==null) {
        $lines=array_filter($lines,static fn(array $line): bool=>isset($individualIndexes[$line['product']]));
    }
    $products=client_invoice_products(array_values(array_unique([...$historyProductIds,...array_column($lines,'product')])));
    $selected=[];
    $rows=[];
    $query=mb_strtolower($search);
    foreach ($lines as $index=>$line) {
        $ref=$line['product'];
        $product=$products[$ref]??$line;
        $ownIndex=$individualLines===null ? $index : array_shift($individualIndexes[$ref]);
        $selected[$ref]=true;
        if ($query!=='' && !str_contains(mb_strtolower($product['name']."\n".$product['code']."\n".$line['text']),$query)) continue;
        $available=isset($products[$ref]);
        $rows[]=['product'=>$ref,'name'=>$product['name'],'code'=>$product['code'],'line'=>$ownIndex,'gridIndex'=>$index,
            'text'=>$line['text'],'available'=>$available,'details'=>$line,
            'sources'=>$bindingIndex===null ? null : ($bindingIndex[$ref]??[]),'sum'=>isset($sourceData['summed'][$ref])];
    }
    foreach ($products as $ref=>$product) {
        if (isset($selected[$ref])) continue;
        if ($query!=='' && !str_contains(mb_strtolower($product['name']."\n".$product['code']),$query)) continue;
        $rows[]=['product'=>$ref,...$product,'line'=>null,'gridIndex'=>null,'text'=>'','available'=>true,'details'=>[],
            'sources'=>$bindingIndex===null ? null : ($bindingIndex[$ref]??[]),'sum'=>isset($sourceData['summed'][$ref])];
    }
    return $rows;
}

function client_invoice_previous_requisites(array $latest): array {
    return ['buyer'=>onec_data_party_reference($latest)??'','contract'=>onec_data_guid($latest['ДоговорКонтрагента_Key']??null)??'',
        'seller'=>onec_data_guid($latest['Организация_Key']??null)??'',
        'currency'=>onec_data_guid($latest['ВалютаДокумента_Key']??null)??''];
}

function client_invoice_suggestion(array $history,array $baseCodes=[]): array {
    $latest=$history ? client_invoice_json($history[0]) : [];
    $lines=[];
    $invoiceLines=onec_data_lines('outgoingLines',$history,client_invoice_onec_prefix());
    foreach ($history as $invoice) {
        foreach ($invoiceLines[$invoice['ref_key']]??[] as $line) {
            $key=onec_data_guid($line['Номенклатура_Key']??null) ?? onec_data_guid($line['Номенклатура']??null);
            if ($key===null || isset($lines[$key])) continue;
            $vat=preg_replace('/^НДС/u','',(string)($line['СтавкаНДС']??''));
            if (in_array($vat,['БезНДС','НеОблагается'],true)) $vat='none';
            $lines[$key]=workspace_expense_vat_rate($vat)??'';
        }
    }
    $products=client_invoice_products(array_keys($lines));
    $result=[];
    foreach ($products as $key=>$product) {
        $result[]=['product'=>$key,'name'=>$product['name'],'code'=>$product['code'],'text'=>$product['name'],
            'included'=>in_array($product['code'],$baseCodes,true),'quantity'=>'1','unit'=>'','price'=>'','vat'=>$lines[$key]];
    }
    usort($result,static fn(array $a,array $b): int=>$b['included']<=>$a['included'] ?: strcmp($a['code'],$b['code']));
    return client_invoice_previous_requisites($latest)+['lines'=>array_slice($result,0,1000)];
}

function client_invoice_text(mixed $value,int $limit,string $label): string {
    if (!is_string($value) || mb_strlen($value)>$limit) throw new ApiError('invalid_invoice','Проверьте поле «'.$label.'».');
    return trim($value);
}

function client_invoice_quantity(mixed $value): ?string {
    if (!is_string($value) || mb_strlen($value)>10) return null;
    $quantity=str_replace(',','.',trim($value));
    return preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,3})?$/D',$quantity)
        && client_invoice_quantity_thousandths($quantity)>0 ? $quantity : null;
}

function client_invoice_lines(mixed $input,array $existing=[]): array {
    if (!is_array($input) || !array_is_list($input) || count($input)>1000) {
        throw new ApiError('invalid_invoice','В счёте допускается до 1 000 строк.');
    }
    $keys=[];
    foreach ($input as $line) {
        $ref=is_array($line) ? onec_data_guid($line['product']??null) : null;
        if ($ref===null) throw new ApiError('invalid_invoice','Выберите услугу из номенклатуры 1С.');
        $keys[]=$ref;
    }
    $products=client_invoice_products(array_values(array_unique($keys)));
    $lines=[];
    foreach ($input as $index=>$line) {
        $ref=$keys[$index];
        $product=$products[$ref]??(isset($existing[$ref]) ? array_intersect_key($existing[$ref],['name'=>true,'code'=>true]) : null);
        if (!$product) {
            throw new ApiError('invalid_invoice','Услуга в строке '.($index+1)
                .' недоступна в 1С. Уберите её или добавьте действующую услугу.',400,['line'=>$index,'field'=>'product']);
        }
        $quantity=client_invoice_quantity($line['quantity']??null);
        if ($quantity===null) {
            throw new ApiError('invalid_invoice','Введите положительное количество в строке '.($index+1).'.',400,
                ['line'=>$index,'field'=>'quantity']);
        }
        $price=client_invoice_text($line['price']??null,24,'Цена без НДС');
        $minor=$price==='' ? null : workspace_trip_amount_minor($price);
        if ($price!=='' && ($minor===null || $minor<0 || $minor>999999999)) {
            throw new ApiError('invalid_invoice','Проверьте цену без НДС в строке '.($index+1).'.',400,
                ['line'=>$index,'field'=>'price']);
        }
        $vat=$line['vat']??null;
        if ($vat!=='' && workspace_expense_vat_rate($vat)===null) {
            throw new ApiError('invalid_invoice','Выберите ставку НДС в строке '.($index+1).'.',400,
                ['line'=>$index,'field'=>'vat']);
        }
        $text=client_invoice_text($line['text']??null,1000,'Текст в счёте');
        $lines[]=['product'=>$ref,...$product,'text'=>$text!=='' ? $text : $product['name'],
            'included'=>($line['included']??false)===true,'quantity'=>$quantity,
            'unit'=>client_invoice_text($line['unit']??null,30,'Единица'),
            'price'=>$minor===null ? '' : workspace_trip_amount_label($minor),'vat'=>$vat];
    }
    return $lines;
}

function client_invoice_details(array $client,array $input,bool $allowIncompleteRequisites=false): array {
    $isBase=$client['id']===0;
    $buyers=client_invoice_buyers($client['inn']);
    $buyerInput=$input['buyer']??'';
    $buyer=onec_data_guid($buyerInput);
    if (!$isBase && !($allowIncompleteRequisites && $buyerInput==='') && ($buyer===null || !isset($buyers[$buyer]))) {
        throw new ApiError('invalid_invoice','Выберите покупателя 1С с ИНН из карточки клиента.');
    }
    if (!$isBase && !workspace_role_matrix_can('catalog.contracts')) {
        $saved=json_decode(client_invoice_template($client['id'])['details'],true,64,JSON_THROW_ON_ERROR);
        if (($input['contract']??'')!==($saved['contract']??'')) workspace_role_matrix_require('catalog.contracts');
    }
    $refs=client_invoice_references($isBase ? null : $buyer);
    $details=$isBase ? [] : ['buyer'=>$buyer??'','buyerDetails'=>$buyers[$buyer??'']??[]];
    $fields=['seller'=>'organizations','currency'=>'currencies'];
    if (!$isBase) $fields=['contract'=>'contracts',...$fields];
    foreach ($fields as $field=>$resource) {
        $selected=onec_data_guid($input[$field]??null);
        if ($selected===null || !isset($refs[$resource][$selected])) {
            $empty=$allowIncompleteRequisites ? ($input[$field]??'')==='' : ($input[$field]??null)==='';
            if (($isBase || $allowIncompleteRequisites || $field==='contract') && $empty) {
                $details+=[$field=>'',$field.'Label'=>''];
                continue;
            }
            throw new ApiError('invalid_invoice','Проверьте договор, поставщика и валюту из 1С.');
        }
        $details[$field]=$selected;
        $details[$field.'Label']=$refs[$resource][$selected];
    }
    client_invoice_check_contract($details,$refs);
    $existing=$isBase ? json_decode(client_invoice_template(0)['details'],true,64,JSON_THROW_ON_ERROR) : [];
    $details['lines']=client_invoice_lines($input['lines']??null,array_column($existing['lines']??[],null,'product'));
    return $details;
}

function client_invoice_validate_billing_requisites(array $client,array $details,array $buyers,array $refs): array {
    $prefix=client_invoice_onec_prefix();
    $buyer=$details['buyer']??'';
    if (!isset($buyers[$buyer])) {
        throw new ApiError('invalid_invoice','Выберите покупателя 1С и КПП в шаблоне счёта клиента.');
    }
    if (strlen($client['inn'])===10 && !preg_match('/^\d{9}$/D',(string)$buyers[$buyer]['kpp'])) {
        throw new ApiError('invalid_invoice','Проверьте КПП выбранного покупателя в карточке 1С.');
    }
    foreach (['seller'=>'organizations','contract'=>'contracts','currency'=>'currencies'] as $field=>$catalog) {
        if (!isset($refs[$catalog][$details[$field]??''])) {
            throw new ApiError('invalid_invoice','Проверьте договор, поставщика и валюту в шаблоне счёта клиента.');
        }
    }
    $contractRow=wquery("SELECT payload FROM {$prefix}onec_data_records WHERE resource='contracts' AND ref_key=?
        AND source_present=1 LIMIT 1",[$details['contract']])->fetch();
    $contract=$contractRow ? client_invoice_json($contractRow) : [];
    $contractBuyer=onec_data_guid($contract['Owner_Key']??null) ?? onec_data_guid($contract['Контрагент_Key']??null);
    $contractSeller=onec_data_guid($contract['Организация_Key']??null);
    $contractCurrency=onec_data_guid($contract['ВалютаВзаиморасчетов_Key']??$contract['Валюта_Key']??null);
    if ($contractBuyer!==$buyer || ($contractSeller!==null && $contractSeller!==$details['seller'])
        || ($contractCurrency!==null && $contractCurrency!==$details['currency'])) {
        throw new ApiError('invalid_invoice','Договор должен соответствовать покупателю, организации и валюте счёта.');
    }
    $currencyRow=wquery("SELECT payload FROM {$prefix}onec_data_records WHERE resource='currencies' AND ref_key=?
        AND source_present=1 LIMIT 1",[$details['currency']])->fetch();
    $currency=$currencyRow ? client_invoice_json($currencyRow) : [];
    if ((string)($currency['Code']??'')!=='643') {
        throw new ApiError('invalid_invoice','Начисления рейсов в рублях. Выберите рублёвый договор и валюту счёта.');
    }
    $details['buyerDetails']=$buyers[$buyer];
    foreach (['seller'=>'organizations','contract'=>'contracts','currency'=>'currencies'] as $field=>$catalog) {
        $details[$field.'Label']=$refs[$catalog][$details[$field]];
    }
    return $details;
}

function client_invoice_quantity_thousandths(string $quantity): int {
    [$whole,$fraction]=array_pad(explode('.',$quantity,2),2,'');
    return (int)$whole*1000+(int)str_pad($fraction,3,'0');
}

function client_invoice_totals(array $lines): ?array {
    if (!$lines) return null;
    $net=0;
    $vat=0;
    foreach ($lines as $line) {
        if ($line['price']==='' || $line['vat']==='') return null;
        $rate=(int)$line['vat'];
        $sourceGross=$line['sourceGross']??null;
        $lineNet=$sourceGross===null
            ? intdiv(workspace_trip_amount_minor($line['price'])*client_invoice_quantity_thousandths($line['quantity'])+500,1000)
            : workspace_trip_gross_to_net_minor($sourceGross,$rate);
        $net+=$lineNet;
        $vat+=$sourceGross===null ? intdiv($lineNet*$rate+50,100) : $sourceGross-$lineNet;
    }
    return ['net'=>workspace_trip_amount_label($net),'vat'=>workspace_trip_amount_label($vat),
        'gross'=>workspace_trip_amount_label($net+$vat)];
}

function client_invoice_template(int $id): array {
    return wquery('SELECT revision,details FROM client_invoice_templates WHERE client_id=?',[$id])->fetch()
        ?: ['revision'=>0,'details'=>'{}'];
}

function client_invoice_inherited_lines(array $individual,array $base): array {
    $individualProducts=array_column($individual,null,'product');
    $fallback=array_filter($base,static fn(array $line): bool=>!isset($individualProducts[$line['product']]));
    return [...$individual,...array_values($fallback)];
}

function client_invoice_ordered_lines(array $lines,array $order): array {
    if (!$order) return $lines;
    $positions=array_flip($order);
    usort($lines,static fn(array $left,array $right): int=>
        ($positions[$left['product']]??PHP_INT_MAX)<=>($positions[$right['product']]??PHP_INT_MAX));
    return $lines;
}

function client_invoice_line_order(mixed $order): array {
    if (!is_array($order) || !array_is_list($order) || count($order)>2000) {
        throw new ApiError('invalid_invoice','Проверьте порядок услуг.');
    }
    $refs=[];
    foreach ($order as $value) {
        $ref=onec_data_guid($value);
        if ($ref===null) throw new ApiError('invalid_invoice','Проверьте порядок услуг.');
        $refs[$ref]=true;
    }
    return array_keys($refs);
}

function client_invoice_saved_state(array $client): array {
    $id=$client['id'];
    $row=client_invoice_template($id);
    $template=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    $archived=$id!==0 && ($template['archived']??false)===true;
    $lines=$template['lines']??[];
    if ($id!==0) {
        $base=json_decode(client_invoice_template(0)['details'],true,64,JSON_THROW_ON_ERROR);
        $lines=client_invoice_ordered_lines(client_invoice_inherited_lines($lines,$base['lines']??[]),$template['lineOrder']??[]);
    }
    $fields=['contract'=>'contracts','seller'=>'organizations','currency'=>'currencies'];
    $missingLabels=[];
    foreach ($fields as $field=>$resource) {
        $ref=onec_data_guid($template[$field]??null);
        if ($ref!==null && empty($template[$field.'Label'])) $missingLabels[$resource]=[$ref=>true];
    }
    $labels=onec_data_catalog_labels($missingLabels,client_invoice_onec_prefix());
    $references=[];
    foreach ($fields as $field=>$resource) {
        $value=$template[$field]??'';
        $label=$template[$field.'Label']??'';
        if ($label==='') $label=$labels[$resource][$value]??'';
        $references[$resource]=(object)($value!=='' && $label!=='' ? [$value=>$label] : []);
    }
    $buyer=onec_data_guid($template['buyer']??null);
    $buyers=[];
    if ($buyer!==null) {
        $buyerDetails=$template['buyerDetails']??[];
        $buyers=empty($buyerDetails['inn']) ? client_invoice_buyers($client['inn'],$buyer) : [$buyer=>$buyerDetails];
    }
    return ['client'=>$client,'revision'=>(int)$row['revision'],'template'=>$template,'invoiceLines'=>$lines,
        'billingGroupSources'=>$id!==0 && !empty($client['canEdit']) && workspace_role_matrix_can('trip.billing.view')
            ? trip_billing_group_source_options() : [],
        'archived'=>$archived,'buyers'=>(object)$buyers,
        'references'=>$references,'initial'=>['lines'=>[]],'vatOptions'=>WORKSPACE_EXPENSE_VAT_OPTIONS];
}

function client_invoice_selected_buyer(array $buyers,array $template,mixed $requestedBuyer): ?string {
    $buyer=onec_data_guid($requestedBuyer??$template['buyer']??null);
    if ($buyer!==null && !isset($buyers[$buyer])) $buyer=null;
    return $buyer===null && $requestedBuyer===null && count($buyers)===1 ? array_key_first($buyers) : $buyer;
}

function client_invoice_queue_contexts(array $clients): array {
    if (!$clients) return [];
    $inns=array_values(array_unique(array_filter(array_column($clients,'inn'),static fn(string $inn): bool=>$inn!=='')));
    $buyersByInn=client_invoice_buyers_by_inn($inns);
    $ids=[0,...array_keys($clients)];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $templates=array_column(wquery("SELECT client_id,revision,details FROM client_invoice_templates WHERE client_id IN ($slots)",
        $ids)->fetchAll(),null,'client_id');
    $base=json_decode($templates[0]['details']??'{}',true,64,JSON_THROW_ON_ERROR);
    $contexts=$latestBuyers=[];
    foreach ($clients as $id=>$client) {
        $row=$templates[$id]??['revision'=>0,'details'=>'{}'];
        $template=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
        $buyers=$buyersByInn[$client['inn']]??[];
        $buyer=client_invoice_selected_buyer($buyers,$template,null);
        $individual=(int)$row['revision']>0 && ($template['archived']??false)!==true;
        if (!$individual && isset($base['lines']) && $buyer!==null) $latestBuyers[$buyer]=true;
        $contexts[$id]=compact('row','template','buyers','buyer','base','individual');
    }
    $history=client_invoice_latest_history(array_keys($latestBuyers));
    foreach ($contexts as &$context) {
        if (isset($base['lines'])) {
            $buyer=$context['buyer'];
            $context['history']=$buyer===null || $context['individual'] ? [] : ($history[$buyer]??[]);
        }
    }
    unset($context);
    foreach (client_invoice_references_for_contexts($contexts) as $id=>$references) {
        $contexts[$id]['references']=$references;
    }
    return $contexts;
}

function client_invoice_state(array $client,mixed $requestedBuyer=null,bool $tripBilling=false,?array $queue=null,
    bool $applyPreferred=false): array {
    $id=$client['id'];
    $row=$queue['row']??client_invoice_template($id);
    $revision=(int)$row['revision'];
    $template=$queue['template']??json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    $archived=$id!==0 && ($template['archived']??false)===true;
    $individual=$id!==0 && $revision>0 && !$archived;
    if ($id===0 && !empty($template['lines'])) {
        $available=client_invoice_products(array_values(array_unique(array_column($template['lines'],'product'))));
        foreach ($template['lines'] as &$line) $line['unavailable']=!isset($available[$line['product']]);
        unset($line);
    }
    $buyers=$queue['buyers']??client_invoice_buyers($client['inn']);
    $buyer=client_invoice_selected_buyer($buyers,$template,$requestedBuyer);
    $base=$queue['base']??($id===0 ? $template : json_decode(client_invoice_template(0)['details'],true,64,JSON_THROW_ON_ERROR));
    $configured=$tripBilling && ($individual || isset($base['lines']));
    $history=$tripBilling && $individual ? [] : ($queue['history']??client_invoice_history($buyer,$configured));
    $references=$queue['references']??client_invoice_references($buyer);
    $canChooseContract=workspace_role_matrix_can('catalog.contracts');
    if (!$canChooseContract) $references=client_invoice_scope_contracts($references,$individual ? $template : []);
    $defaults=!$history ? ['lines'=>[]] : ($configured
        ? client_invoice_previous_requisites(client_invoice_json($history[0]))+['lines'=>[]]
        : client_invoice_suggestion($history));
    $defaults['buyer']=$buyer??'';
    foreach (['seller'=>'organizations','currency'=>'currencies'] as $field=>$resource) {
        if (empty($defaults[$field]) && count($references[$resource])===1) {
            $defaults[$field]=array_key_first($references[$resource]);
        }
    }
    $initial=$defaults;
    if ($id!==0 && !$individual && isset($base['lines'])) {
        $initial['lines']=$base['lines'];
        foreach (['seller'=>'organizations','currency'=>'currencies'] as $field=>$resource) {
            if (isset($references[$resource][$base[$field]??''])) $initial[$field]=$base[$field];
        }
    }
    if ($id!==0 && $buyer!==null) {
        $defaults=client_invoice_apply_contract($defaults,$references);
        $initial=client_invoice_apply_contract($initial,$references);
        if ($applyPreferred && $individual && $buyer===($template['buyer']??null)) {
            $template=client_invoice_apply_contract($template,$references);
        }
    }
    $invoiceLines=$individual ? client_invoice_ordered_lines(
        client_invoice_inherited_lines($template['lines']??[],$base['lines']??[]),$template['lineOrder']??[])
        : ($id===0 ? ($template['lines']??[]) : $initial['lines']);
    $templateKind=$id===0 || isset($base['lines']) ? 'base' : 'history';
    if ($individual) $templateKind='individual';
    return ['client'=>$client,'revision'=>$revision,'template'=>$template,'invoiceLines'=>$invoiceLines,
        'billingGroupSources'=>!$tripBilling && $id!==0 && !empty($client['canEdit']) && workspace_role_matrix_can('trip.billing.view')
            ? trip_billing_group_source_options() : [],
        'templateKind'=>$templateKind,'archived'=>$archived,'buyers'=>(object)$buyers,'canChooseContract'=>$canChooseContract,
        'references'=>array_map(static fn(array $items): object=>(object)$items,$references),
        'initial'=>$initial,'defaults'=>$defaults,'vatOptions'=>WORKSPACE_EXPENSE_VAT_OPTIONS];
}

function client_invoice_store_template(array $client,int $revision,array $details,?array $sourceColumns=null,?array $lineOrder=null,
    ?array $billingGroups=null): int {
    $id=$client['id'];
    if ($id===0) {
        $overrides=trip_billing_source_overrides(true);
    }
    $row=client_invoice_template($id);
    if ((int)$row['revision']!==$revision) {
        throw new ApiError('stale_invoice','Шаблон уже изменён. Скопируйте свой ввод и откройте актуальную версию.',409);
    }
    $previous=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    if ($id!==0) {
        if (($details['contract']??'')!==($previous['contract']??'')) workspace_role_matrix_require('catalog.contracts');
        if (($previous['archived']??false)===true) throw new ApiError('invalid_invoice','Сначала восстановите индивидуальный шаблон.',409);
        $sourceColumns=array_intersect_key($sourceColumns??$previous['tripSourceColumns']??[],array_column($details['lines'],null,'product'));
        if ($sourceColumns) $details['tripSourceColumns']=$sourceColumns;
        $lineOrder??=$previous['lineOrder']??[];
        if ($lineOrder) $details['lineOrder']=$lineOrder;
        $billingGroups??=$previous['billingGroups']??[];
        if ($billingGroups) $details['billingGroups']=$billingGroups;
        else unset($details['billingGroups']);
    }
    if ($revision>0 && $previous==$details) return $revision;
    $next=client_invoice_write_template($id,$revision,$details);
    if ($id===0) trip_billing_clear_removed_sources($overrides,$previous['lines']??[],$details['lines']);
    workspace_audit(['row'=>$id,'label'=>$id===0 ? 'Базовый шаблон счёта' : 'Шаблон счёта','category'=>'client_invoice',
        'before'=>$revision>0 ? ['revision'=>$revision,'lines'=>count($previous['lines']??[])] : null,
        'after'=>['revision'=>$next,'lines'=>count($details['lines'])],'action'=>'save_invoice_template']);
    return $next;
}

function client_invoice_write_template(int $id,int $revision,array $details): int {
    $next=$revision+1;
    if ($revision===0 && $id!==0) {
        $last=wquery('SELECT value FROM workspace_meta WHERE `key`=?',['invoice_template_revision_'.$id])->fetchColumn();
        $next=max($next,(int)$last+1);
    }
    $write=$revision===0
        ? wquery('INSERT IGNORE INTO client_invoice_templates (client_id,revision,details,updated_at) VALUES (?,?,?,UTC_TIMESTAMP(6))',
            [$id,$next,wjson($details)])
        : wquery('UPDATE client_invoice_templates SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6)
            WHERE client_id=? AND revision=?',[wjson($details),$id,$revision]);
    if (!$write->rowCount()) {
        throw new ApiError('stale_invoice','Шаблон уже изменён. Скопируйте свой ввод и откройте актуальную версию.',409);
    }
    return $next;
}

function client_invoice_create_individual(array $client): array {
    $id=$client['id'];
    $row=client_invoice_template($id);
    $revision=(int)$row['revision'];
    $details=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    if ($revision>0 && ($details['archived']??false)!==true) {
        throw new ApiError('invalid_invoice','У компании уже есть индивидуальный шаблон.',409);
    }
    $initial=client_invoice_state($client)['initial'];
    $details=array_intersect_key($initial,array_fill_keys(['buyer','contract','seller','currency'],true))+['lines'=>[]];
    $next=client_invoice_write_template($id,$revision,$details);
    workspace_audit(['row'=>$id,'label'=>'Индивидуальный шаблон счёта','category'=>'client_invoice','action'=>'create_invoice_template',
        'after'=>['revision'=>$next,'lines'=>0]]);
    return ['revision'=>$next];
}

function client_invoice_delete_individual(array $client,int $expected): array {
    $id=$client['id'];
    $row=client_invoice_template($id);
    $revision=(int)$row['revision'];
    if ($revision===0) throw new ApiError('not_found','Индивидуальный шаблон не найден.',404);
    if ($revision!==$expected) throw new ApiError('stale_invoice','Шаблон уже изменён. Обновите список.',409);
    $deleted=wquery('DELETE FROM client_invoice_templates WHERE client_id=? AND revision=?',[$id,$revision]);
    if (!$deleted->rowCount()) throw new ApiError('stale_invoice','Шаблон уже изменён. Обновите список.',409);
    wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
        ['invoice_template_revision_'.$id,(string)$revision]);
    $details=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    workspace_audit(['row'=>$id,'label'=>'Индивидуальный шаблон счёта','category'=>'client_invoice','action'=>'delete_invoice_template',
        'before'=>['revision'=>$revision,'lines'=>count($details['lines']??[])],'after'=>null]);
    return ['deleted'=>true];
}

function client_invoice_api(string $method): never {
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $input=$method==='POST' ? wbody(4000000) : $_GET;
    $billingRead=$method==='GET' && (($input['billingRequisites']??null)==='1' || ($input['billingSource']??null)==='1');
    $action=$input['action']??null;
    $billingWrite=$method==='POST' && (in_array($action,['billingRequisites','billingService'],true)
        || ($action==='tripSource' && ($input['billingRepair']??false)===true));
    if ($billingRead || $billingWrite) workspace_role_matrix_require('trip.billing.view');
    if ($billingWrite) workspace_role_matrix_require('trip.billing.prepare');
    if ($method==='GET' && isset($input['companySearch'])) {
        json_response(['companies'=>client_invoice_companies(client_invoice_text($input['companySearch'],100,'Поиск компании'))]);
    }
    $id=filter_var($input['client']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if ($id===false) throw new ApiError('invalid_invoice','Выберите шаблон.');
    $client=client_invoice_context($id,$method==='POST');
    if (isset($input['draft']) || in_array($input['action']??null,['create','copy','draft'],true)) {
        throw new ApiError('not_found','Отдельные черновики счетов недоступны.',404);
    }
    if ($method==='GET') {
        if (!$client['canEdit']) {
            if (isset($input['search']) || isset($input['buyer'])) {
                throw new ApiError('forbidden','Доступен только просмотр сохранённого шаблона.',403);
            }
            $state=client_invoice_saved_state($client);
            if ($id!==0 && ($state['revision']===0 || $state['archived'])) {
                throw new ApiError('not_found','Индивидуальный шаблон не найден.',404);
            }
            json_response($state);
        }
        if (isset($input['search'])) {
            $search=client_invoice_text($input['search'],100,'Поиск номенклатуры');
            json_response(['products'=>(object)($search==='' && ($input['browse']??null)!=='1'
                ? [] : client_invoice_products(null,$search))]);
        }
        $state=client_invoice_state($client,$input['buyer']??null,tripBilling:$billingRead,applyPreferred:$billingRead);
        if (($input['billingSource']??null)==='1') {
            $ids=array_values(array_unique(array_column($state['invoiceLines'],'product')));
            $state['billingProducts']=(object)client_invoice_products($ids);
            $state['billingSources']=trip_billing_product_sources($id,$state['template']['tripSourceColumns']??[]);
        }
        json_response($state);
    }
    if ($action==='tripSource') {
        json_response($id===0 ? trip_billing_save_source($input) : trip_billing_save_client_source($client,$input));
    }
    $creatingTemplate=$id!==0 && $action==='createTemplate';
    $deletingTemplate=$id!==0 && $action==='deleteTemplate';
    $savingBillingRequisites=$id!==0 && $action==='billingRequisites';
    $savingBillingService=$id!==0 && $action==='billingService';
    $savingBillingGroups=$id!==0 && $action==='saveBillingGroups';
    $reorderingTemplates=$id===0 && $action==='reorderTemplates';
    $savingTemplate=($action==='template' || $savingBillingRequisites) && is_array($input['details']??null);
    if (!$creatingTemplate && !$reorderingTemplates && (!is_int($input['revision']??null)
        || !($deletingTemplate || $savingTemplate || $savingBillingService || $savingBillingGroups))) {
        throw new ApiError('invalid_invoice','Проверьте данные счёта.');
    }
    $db=workspace_db();
    $db->beginTransaction();
    try {
        if ($id!==0 && !wquery('SELECT active FROM catalog_entries WHERE id=? FOR UPDATE',[$id])->fetchColumn()) {
            throw new ApiError('not_found','Активный клиент не найден.',404);
        }
        $result=match (true) {
            $reorderingTemplates=>client_invoice_reorder_individual($input),
            $creatingTemplate=>client_invoice_create_individual($client),
            $deletingTemplate=>client_invoice_delete_individual($client,$input['revision']),
            $savingBillingRequisites=>client_invoice_save_billing_requisites($client,$input['revision'],$input['details']),
            $savingBillingService=>client_invoice_save_billing_service($client,$input),
            $savingBillingGroups=>client_invoice_save_billing_groups($client,$input['revision'],$input['billingGroups']??null),
            default=>client_invoice_save_template($client,$input['revision'],$input['details']),
        };
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    json_response($result);
}

function client_invoice_save_billing_groups(array $client,int $revision,mixed $input): array {
    workspace_role_matrix_require('trip.billing.view');
    $row=client_invoice_template($client['id']);
    if ($revision===0) throw new ApiError('invalid_invoice','Сначала создайте индивидуальный шаблон.',409);
    $groups=trip_billing_validate_groups($input);
    $sourceKeys=array_column(trip_billing_group_source_options(),'code');
    foreach ($groups as $group) {
        if (array_diff($group['services'],$sourceKeys)) {
            throw new ApiError('forbidden','У вас нет доступа к выбранному начислению.',403);
        }
    }
    $details=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    client_invoice_store_template($client,$revision,$details,billingGroups:$groups);
    return ['state'=>client_invoice_state($client)];
}

function client_invoice_save_billing_requisites(array $client,int $revision,array $input): array {
    $row=client_invoice_template($client['id']);
    $details=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    $state=client_invoice_state($client,$input['buyer']??'',tripBilling:true);
    $refs=array_map(static fn(object $items): array=>(array)$items,$state['references']);
    foreach (['buyer','contract','seller','currency'] as $field) {
        $details[$field]=onec_data_guid($input[$field]??null)??'';
    }
    $details['lines']??=$state['templateKind']==='history' ? $state['invoiceLines'] : [];
    $details=client_invoice_validate_billing_requisites($client,$details,(array)$state['buyers'],$refs);
    $next=client_invoice_store_template($client,$revision,$details);
    client_invoice_remember_contract($details,$input);
    return ['revision'=>$next];
}

function client_invoice_save_billing_service(array $client,array $input): array {
    $state=client_invoice_state($client,tripBilling:true);
    if ($state['revision']!==$input['revision']) {
        throw new ApiError('stale_invoice','Шаблон уже изменён. Откройте актуальную версию.',409);
    }
    $product=onec_data_guid($input['product']??null);
    $field=match ($input['field']??null) {'C'=>'text','I'=>'vat',default=>null};
    $line=array_column($state['invoiceLines'],null,'product')[$product]??null;
    if ($field===null || $line===null || !is_string($input['value']??null) || !client_invoice_products([$product])) {
        throw new ApiError('invalid_invoice','Выберите доступную услугу 1С и исправьте её настройку.');
    }
    $line[$field]=$input['value'];
    $line=client_invoice_lines([$line],[])[0];
    if ($field==='vat') {
        $sources=trip_billing_product_sources($client['id'],$state['template']['tripSourceColumns']??[]);
        if (isset($sources['products'][$product]['X']) && $line['vat']!=='22') {
            throw new ApiError('invalid_invoice','Выберите НДС 22% для автодоставки, связанной с графой «Доход».');
        }
        if (workspace_expense_vat_rate($line['vat'])===null) throw new ApiError('invalid_invoice','Выберите ставку НДС для услуги.');
    }
    $details=$state['revision'] ? $state['template'] : $state['initial'];
    $lines=$state['revision'] ? ($details['lines']??[]) : ($state['templateKind']==='history' ? $state['invoiceLines'] : []);
    $details['lines']=client_invoice_replace_billing_service_line($lines,$state['invoiceLines'],$line);
    return ['revision'=>client_invoice_store_template($client,$input['revision'],$details)];
}

function client_invoice_replace_billing_service_line(array $lines,array $effective,array $line): array {
    $matches=static fn(array $candidate): bool=>$candidate['product']===$line['product'];
    $index=array_key_last(array_filter($lines,$matches));
    if ($index===null) {
        $inherited=array_values(array_filter($effective,$matches));
        $index=count($lines)+count($inherited)-1;
        $lines=[...$lines,...$inherited];
    }
    $lines[$index]=$line;
    return $lines;
}

function client_invoice_save_template(array $client,int $revision,array $input): array {
    $details=client_invoice_details($client,$input,allowIncompleteRequisites:true);
    $lineOrder=$client['id']!==0 && array_key_exists('lineOrder',$input)
        ? client_invoice_line_order($input['lineOrder']) : null;
    client_invoice_store_template($client,$revision,$details,lineOrder:$lineOrder);
    if ($client['id']!==0) client_invoice_remember_contract($details,$input);
    return ['state'=>client_invoice_state($client)];
}
