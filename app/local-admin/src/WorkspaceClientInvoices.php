<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecPages.php';

function client_invoice_catalog(bool $write=false): int {
    crone_require_admin();
    workspace_role_matrix_require('catalog.clients');
    $directory=workspace_client_grid_catalog();
    if (!$directory) throw new ApiError('forbidden','Справочник «Клиенты» недоступен.',403);
    $catalog=(int)$directory['id'];
    if ($write) workspace_role_matrix_require('catalog.edit');
    workspace_require('catalog',(string)$catalog,$write?'edit':'view');
    return $catalog;
}

function client_invoice_can_edit(int $catalog): bool {
    return workspace_role_matrix_can('catalog.edit') && workspace_can('catalog',(string)$catalog,'edit');
}

function client_invoice_context(int $clientId,bool $write=false): array {
    $catalog=client_invoice_catalog($write);
    $canEdit=client_invoice_can_edit($catalog);
    if ($clientId===0) return ['id'=>0,'name'=>'Базовый шаблон счёта','inn'=>'','legalName'=>'','canEdit'=>$canEdit];
    $client=wquery('SELECT id,name,active FROM catalog_entries WHERE catalog_id=? AND id=?',[$catalog,$clientId])->fetch();
    if (!$client || !$client['active']) throw new ApiError('not_found','Активный клиент не найден.',404);
    $requisites=workspace_client_requisites($catalog,[$clientId])[$clientId]??[];
    return ['id'=>$clientId,'name'=>$client['name'],'inn'=>$requisites['D']??'',
        'legalName'=>$requisites['E']??'', 'canEdit'=>$canEdit];
}

function client_invoice_page(array $query): array {
    $catalog=client_invoice_catalog();
    $view=match ($query['tab']??null) {
        'base'=>'base',
        'drafts'=>'drafts',
        default=>'individual',
    };
    $search=is_string($query['q']??null) ? mb_substr(trim($query['q']),0,100) : '';
    $compose=$view==='individual' && ($query['compose']??null)==='1' && client_invoice_can_edit($catalog);
    $clients=[];
    $drafts=[];
    $before=filter_var($query['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: null;
    $older=null;
    if ($view==='individual') {
        $clients=wquery("SELECT e.id,e.name,t.revision,JSON_LENGTH(t.details,'$.lines') AS line_count,
            JSON_UNQUOTE(JSON_EXTRACT(r.value,'$.D')) AS inn
            FROM catalog_entries e LEFT JOIN client_invoice_templates t ON t.client_id=e.id
            LEFT JOIN workspace_meta r ON r.key=CONCAT('client_requisites_',e.id)
            WHERE e.catalog_id=? AND e.active=1
            AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))
            AND ".($search==='' ? 't.revision IS NOT NULL' :
                "(LOCATE(?,LOWER(e.name))>0 OR LOCATE(?,JSON_UNQUOTE(JSON_EXTRACT(r.value,'$.D')))>0)")
            .' ORDER BY t.revision IS NULL,e.name,e.id',
            $search==='' ? [$catalog] : [$catalog,mb_strtolower($search),$search])->fetchAll();
    } elseif ($view==='drafts') {
        $args=[$catalog];
        $where='';
        if ($search!=='') {
            $number=preg_replace('/^[№#]\s*/u','',$search)??'';
            if (ctype_digit($number) && strlen($number)<=19) {
                $where.=' AND d.id=?';
                $args[]=$number;
            } else {
                $where.=' AND LOCATE(?,LOWER(e.name))>0';
                $args[]=mb_strtolower($search);
            }
        }
        if ($before!==null) {
            $where.=' AND d.id<?';
            $args[]=$before;
        }
        [$drafts,$older]=client_invoice_draft_list($where,$args);
    }
    return compact('view','search','clients','drafts','compose','before','older')+['canEdit'=>client_invoice_can_edit($catalog)];
}

function client_invoice_draft_list(string $where,array $args): array {
    $db=workspace_db();
    $buffering=defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')
        ? Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    $buffered=$db->getAttribute($buffering);
    $db->setAttribute($buffering,false);
    $drafts=[];
    $older=null;
    try {
        $rows=wquery("SELECT d.id,d.client_id,d.revision,d.details,d.created_at,e.name
            FROM client_invoice_drafts d JOIN catalog_entries e ON e.id=d.client_id
            WHERE e.catalog_id=? AND e.active=1
            AND JSON_CONTAINS_PATH(d.details,'one','$.tripSources')=0
            AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))
            $where ORDER BY d.id DESC LIMIT 51",$args);
        foreach ($rows as $row) {
            if (count($drafts)===50) {
                $older=$drafts[array_key_last($drafts)]['id'];
                break;
            }
            $draft=client_invoice_draft_projection($row);
            $currency=$draft['details']['currencyLabel'];
            unset($draft['details']);
            $drafts[]=$draft+['clientId'=>(int)$row['client_id'],'name'=>$row['name'],'currency'=>$currency];
        }
    } finally {
        if (isset($rows)) $rows->closeCursor();
        $db->setAttribute($buffering,$buffered);
    }
    return [$drafts,$older];
}

function client_invoice_json(array $row): array {
    return json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
}

function client_invoice_buyers(string $inn): array {
    if ($inn==='') return [];
    $buyers=[];
    foreach (wquery("SELECT ref_key,payload FROM onec_data_records WHERE resource='counterparties' AND source_present=1
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"ИНН\"'))=? ORDER BY ref_key",[$inn]) as $record) {
        $p=client_invoice_json($record);
        if (!empty($p['IsFolder']) || !empty($p['DeletionMark'])) continue;
        $buyers[$record['ref_key']]=['name'=>$p['НаименованиеПолное']??$p['Description']??'','inn'=>$inn,'kpp'=>$p['КПП']??''];
    }
    return $buyers;
}

function client_invoice_history(?string $buyer): array {
    if ($buyer===null) return [];
    return wquery("SELECT ref_key,payload FROM onec_data_records WHERE resource='outgoing' AND source_present=1
        AND (JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент_Key\"'))=? OR JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент\"'))=?)
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Posted'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.DeletionMark'))='false'
        ORDER BY record_date DESC,record_key",[$buyer,$buyer])->fetchAll();
}

function client_invoice_references(?string $buyer,array $history): array {
    $contractRefs=[];
    foreach ($history as $record) {
        $ref=onec_data_guid(client_invoice_json($record)['ДоговорКонтрагента_Key']??null);
        if ($ref!==null) $contractRefs[$ref]=true;
    }
    $contracts=onec_data_catalog_labels(['contracts'=>$contractRefs])['contracts']??[];
    $issuerFields=['organizations'=>'Организация_Key','currencies'=>'ВалютаДокумента_Key'];
    $result=['contracts'=>$contracts,'organizations'=>[],'currencies'=>[]];
    foreach ($issuerFields as $resource=>$field) {
        foreach (wquery('SELECT ref_key,payload FROM onec_data_records WHERE resource=? AND source_present=1',[$resource]) as $row) {
            $p=client_invoice_json($row);
            if (empty($p['DeletionMark']) && empty($p['IsFolder'])) {
                $result[$resource][$row['ref_key']]=$p['Description']??'';
            }
        }
    }
    if ($buyer!==null) {
        foreach (wquery("SELECT ref_key,payload FROM onec_data_records WHERE resource='contracts' AND source_present=1
            AND (JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Owner_Key'))=? OR JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Контрагент_Key\"'))=?)",
            [$buyer,$buyer]) as $row) {
            $p=client_invoice_json($row);
            if (empty($p['DeletionMark']) && empty($p['IsFolder'])) $result['contracts'][$row['ref_key']]=$p['Description']??'';
        }
    }
    return $result;
}

function client_invoice_products(?array $ids=null,string $search=''): array {
    if ($ids===[]) return [];
    $sql="SELECT ref_key,payload FROM onec_data_records WHERE resource='products' AND source_present=1
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"Услуга\"'))='true'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.DeletionMark'))='false'
        AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.IsFolder'))='false'";
    $params=[];
    if ($ids!==null) {
        $sql.=' AND ref_key IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        $params=$ids;
    } else {
        $sql.=" AND (LOCATE(?,LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Code'))))>0
            OR LOCATE(?,LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description'))))>0)
            ORDER BY JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description')),ref_key LIMIT 50";
        $params=array_fill(0,2,mb_strtolower($search));
    }
    $products=[];
    foreach (wquery($sql,$params) as $record) {
        $p=client_invoice_json($record);
        $products[$record['ref_key']]=['name'=>$p['Description']??'','code'=>$p['Code']??''];
    }
    return $products;
}

function client_invoice_suggestion(array $history,array $baseCodes=[]): array {
    $latest=$history ? client_invoice_json($history[0]) : [];
    $lines=[];
    $invoiceLines=onec_data_lines('outgoingLines',$history);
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
    return ['buyer'=>onec_data_party_reference($latest)??'','contract'=>onec_data_guid($latest['ДоговорКонтрагента_Key']??null)??'',
        'seller'=>onec_data_guid($latest['Организация_Key']??null)??'',
        'currency'=>onec_data_guid($latest['ВалютаДокумента_Key']??null)??'','lines'=>array_slice($result,0,1000)];
}

function client_invoice_text(mixed $value,int $limit,string $label): string {
    if (!is_string($value) || mb_strlen($value)>$limit) throw new ApiError('invalid_invoice','Проверьте поле «'.$label.'».');
    return trim($value);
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
        if (!$product) throw new ApiError('invalid_invoice','Услуга в строке '.($index+1).' недоступна в 1С.');
        $quantity=str_replace(',','.',client_invoice_text($line['quantity']??null,10,'Количество'));
        if (!preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,3})?$/D',$quantity) || (float)$quantity<=0) {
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

function client_invoice_details(array $client,array $input): array {
    $isBase=$client['id']===0;
    $buyers=client_invoice_buyers($client['inn']);
    $buyer=onec_data_guid($input['buyer']??null);
    if (!$isBase && ($buyer===null || !isset($buyers[$buyer]))) {
        throw new ApiError('invalid_invoice','Выберите покупателя 1С с ИНН из карточки клиента.');
    }
    $refs=client_invoice_references($isBase ? null : $buyer,$isBase ? [] : client_invoice_history($buyer));
    $details=$isBase ? [] : ['buyer'=>$buyer,'buyerDetails'=>$buyers[$buyer]];
    $fields=['seller'=>'organizations','currency'=>'currencies'];
    if (!$isBase) $fields=['contract'=>'contracts',...$fields];
    foreach ($fields as $field=>$resource) {
        $selected=onec_data_guid($input[$field]??null);
        if ($selected===null || !isset($refs[$resource][$selected])) {
            if (($isBase || $field==='contract') && ($input[$field]??null)==='') {
                $details+=[$field=>'',$field.'Label'=>''];
                continue;
            }
            throw new ApiError('invalid_invoice','Проверьте договор, поставщика и валюту из 1С.');
        }
        $details[$field]=$selected;
        $details[$field.'Label']=$refs[$resource][$selected];
    }
    $details['lines']=client_invoice_lines($input['lines']??null);
    return $details;
}

function client_invoice_totals(array $lines): ?array {
    if (!$lines) return null;
    $net=0;
    $vat=0;
    foreach ($lines as $line) {
        if ($line['price']==='' || $line['vat']==='') return null;
        [$whole,$fraction]=array_pad(explode('.',$line['quantity'],2),2,'');
        $thousandths=(int)$whole*1000+(int)str_pad($fraction,3,'0');
        $lineNet=intdiv(workspace_trip_amount_minor($line['price'])*$thousandths+500,1000);
        $rate=(int)$line['vat'];
        $net+=$lineNet;
        $vat+=intdiv($lineNet*$rate+50,100);
    }
    return ['net'=>workspace_trip_amount_label($net),'vat'=>workspace_trip_amount_label($vat),
        'gross'=>workspace_trip_amount_label($net+$vat)];
}

function client_invoice_template(int $id): array {
    return wquery('SELECT revision,details FROM client_invoice_templates WHERE client_id=?',[$id])->fetch()
        ?: ['revision'=>0,'details'=>'{}'];
}

function client_invoice_state(array $client,mixed $requestedBuyer=null): array {
    $id=$client['id'];
    $row=client_invoice_template($id);
    $template=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    $buyers=client_invoice_buyers($client['inn']);
    $buyer=onec_data_guid($requestedBuyer??$template['buyer']??null);
    if ($buyer!==null && !isset($buyers[$buyer])) $buyer=null;
    if ($buyer===null && $requestedBuyer===null && count($buyers)===1) $buyer=array_key_first($buyers);
    $history=client_invoice_history($buyer);
    $references=client_invoice_references($buyer,$history);
    $defaults=$history ? client_invoice_suggestion($history) : ['lines'=>[]];
    $defaults['buyer']=$buyer??'';
    foreach (['seller'=>'organizations','currency'=>'currencies'] as $field=>$resource) {
        if (empty($defaults[$field]) && count($references[$resource])===1) {
            $defaults[$field]=array_key_first($references[$resource]);
        }
    }
    $initial=$defaults;
    if ($id!==0 && (int)$row['revision']===0) {
        $base=json_decode(client_invoice_template(0)['details'],true,64,JSON_THROW_ON_ERROR);
        if (isset($base['lines'])) {
            $initial['lines']=$base['lines'];
            foreach (['seller'=>'organizations','currency'=>'currencies'] as $field=>$resource) {
                if (isset($references[$resource][$base[$field]??''])) $initial[$field]=$base[$field];
            }
        }
    }
    $drafts=$id===0 ? [] : wquery("SELECT id,created_at FROM client_invoice_drafts WHERE client_id=?
        AND JSON_CONTAINS_PATH(details,'one','$.tripSources')=0 ORDER BY id DESC",[$id])->fetchAll();
    return ['client'=>$client,'revision'=>(int)$row['revision'],'template'=>$template,'buyers'=>(object)$buyers,
        'references'=>array_map(static fn(array $items): object=>(object)$items,$references),
        'initial'=>$initial,'defaults'=>$defaults,'drafts'=>$drafts,'vatOptions'=>WORKSPACE_EXPENSE_VAT_OPTIONS];
}

function client_invoice_draft(int $clientId,int $draftId): array {
    $row=wquery("SELECT id,revision,details,created_at FROM client_invoice_drafts WHERE client_id=? AND id=?
        AND JSON_CONTAINS_PATH(details,'one','$.tripSources')=0",
        [$clientId,$draftId])->fetch();
    if (!$row) throw new ApiError('not_found','Черновик этого клиента не найден.',404);
    return client_invoice_draft_projection($row);
}

function client_invoice_draft_projection(array $row): array {
    $draft=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    $missing=[];
    foreach (['buyer'=>'Покупатель','seller'=>'Поставщик','currency'=>'Валюта'] as $field=>$label) {
        if (empty($draft[$field])) $missing[]=$label;
    }
    if (!$draft['lines']) $missing[]='Услуги';
    foreach (['price'=>'Цена','vat'=>'НДС'] as $field=>$label) {
        $indexes=[];
        foreach ($draft['lines'] as $index=>$line) {
            if (($line[$field]??'')==='') $indexes[]=$index+1;
        }
        if ($indexes) {
            $missing[]=$label.' в '.(count($indexes)===1 ? 'строке ' : 'строках ').implode(', ',array_slice($indexes,0,8))
                .(count($indexes)>8 ? ' и ещё '.(count($indexes)-8) : '');
        }
    }
    return ['id'=>(int)$row['id'],'revision'=>(int)$row['revision'],'date'=>utc_iso($row['created_at']),
        'details'=>$draft,'totals'=>client_invoice_totals($draft['lines']),'missing'=>$missing];
}

function client_invoice_store_template(array $client,int $revision,array $details): int {
    $id=$client['id'];
    $row=client_invoice_template($id);
    if ((int)$row['revision']!==$revision) {
        throw new ApiError('stale_invoice','Шаблон уже изменён. Скопируйте свой ввод и откройте актуальную версию.',409);
    }
    $previous=json_decode($row['details'],true,64,JSON_THROW_ON_ERROR);
    if ($revision>0 && $previous==$details) return $revision;
    $write=$revision===0
        ? wquery('INSERT IGNORE INTO client_invoice_templates (client_id,revision,details,updated_at) VALUES (?,1,?,UTC_TIMESTAMP(6))',
            [$id,wjson($details)])
        : wquery('UPDATE client_invoice_templates SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6)
            WHERE client_id=? AND revision=?',[wjson($details),$id,$revision]);
    if (!$write->rowCount()) {
        throw new ApiError('stale_invoice','Шаблон уже изменён. Скопируйте свой ввод и откройте актуальную версию.',409);
    }
    workspace_audit(['row'=>$id,'label'=>$id===0 ? 'Базовый шаблон счёта' : 'Шаблон счёта','category'=>'client_invoice',
        'before'=>$revision>0 ? ['revision'=>$revision,'lines'=>count($previous['lines'])] : null,
        'after'=>['revision'=>$revision+1,'lines'=>count($details['lines'])],'action'=>'save_invoice_template']);
    return $revision+1;
}

function client_invoice_api(string $method): never {
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $input=$method==='POST' ? wbody(4000000) : $_GET;
    $id=filter_var($input['client']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if ($id===false) throw new ApiError('invalid_invoice','Выберите шаблон.');
    $client=client_invoice_context($id,$method==='POST');
    $draftId=filter_var($input['draft']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($method==='GET') {
        if (isset($input['search'])) {
            $search=client_invoice_text($input['search'],100,'Поиск номенклатуры');
            json_response(['products'=>(object)($search==='' ? [] : client_invoice_products(null,$search))]);
        }
        if ($draftId && $id!==0) json_response(['draft'=>client_invoice_draft($id,$draftId)]);
        json_response(client_invoice_state($client,$input['buyer']??null));
    }
    $action=$input['action']??null;
    if (!in_array($action,$id===0 ? ['template'] : ['template','create','copy','draft'],true) || !is_int($input['revision']??null)
        || !is_array($input['details']??null)) throw new ApiError('invalid_invoice','Проверьте данные счёта.');
    $db=workspace_db();
    $db->beginTransaction();
    try {
        if ($id!==0 && !wquery('SELECT active FROM catalog_entries WHERE id=? FOR UPDATE',[$id])->fetchColumn()) {
            throw new ApiError('not_found','Активный клиент не найден.',404);
        }
        $result=client_invoice_mutate($client,$input,$draftId?:null);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    json_response($result);
}

function client_invoice_mutate(array $client,array $input,?int $draftId): array {
    $id=$client['id'];
    $revision=$input['revision'];
    if ($input['action']==='draft') {
        $draft=client_invoice_draft($id,$draftId??0);
        if ($draft['revision']!==$revision) {
            throw new ApiError('stale_invoice','Черновик уже изменён. Скопируйте свой ввод и откройте актуальную версию.',409);
        }
        $details=$draft['details'];
        $details['lines']=client_invoice_lines($input['details']['lines']??null,array_column($details['lines'],null,'product'));
        wquery('UPDATE client_invoice_drafts SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
            [wjson($details),$draftId]);
        workspace_audit(['row'=>$id,'label'=>'Черновик счёта №'.$draftId,'category'=>'client_invoice',
            'before'=>['revision'=>$revision,'lines'=>count($draft['details']['lines'])],
            'after'=>['revision'=>$revision+1,'lines'=>count($details['lines'])],'action'=>'save_invoice_draft']);
        return ['draft'=>client_invoice_draft($id,$draftId)];
    }
    $createsDraft=in_array($input['action'],['create','copy'],true);
    $request=$createsDraft ? onec_data_guid($input['request']??null) : null;
    if ($createsDraft) {
        if ($request===null) throw new ApiError('invalid_invoice','Обновите страницу для создания черновика.');
        $existing=wquery('SELECT id FROM client_invoice_drafts WHERE client_id=? AND request_key=?',[$id,$request])->fetchColumn();
        if ($existing!==false) {
            return ['draft'=>client_invoice_draft($id,(int)$existing),'state'=>client_invoice_state($client)];
        }
    }
    $details=client_invoice_details($client,$input['details']);
    if ($input['action']==='copy') {
        $savedRevision=(int)client_invoice_template($id)['revision'];
        if ($savedRevision!==$revision) {
            throw new ApiError('stale_invoice','Шаблон уже изменён. Откройте актуальную версию перед созданием черновика.',409);
        }
    } else {
        $savedRevision=client_invoice_store_template($client,$revision,$details);
    }
    if ($request===null) return ['state'=>client_invoice_state($client)];
    $details['lines']=array_values(array_filter($details['lines'],static fn(array $line): bool=>$line['included']));
    if (!$details['lines']) throw new ApiError('invalid_invoice','Отметьте хотя бы одну услугу для черновика.');
    wquery('INSERT INTO client_invoice_drafts (client_id,template_revision,request_key,details,created_at,updated_at)
        VALUES (?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',[$id,$savedRevision,$request,wjson($details)]);
    $newId=(int)workspace_db()->lastInsertId();
    workspace_audit(['row'=>$id,'label'=>'Черновик счёта №'.$newId,'category'=>'client_invoice',
        'after'=>['revision'=>1,'lines'=>count($details['lines'])],'action'=>'create_invoice_draft']);
    return ['draft'=>client_invoice_draft($id,$newId),'state'=>client_invoice_state($client)];
}
