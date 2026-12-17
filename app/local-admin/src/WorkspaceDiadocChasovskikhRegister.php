<?php
declare(strict_types=1);

const DIADOC_CHASOVSKIKH_REGISTER_INN='222204363283';
const DIADOC_CHASOVSKIKH_REGISTER_VERSION=1;

function diadoc_chasovskikh_register_link(array $invoice,array $register): bool {
    $zip=diadoc_invoice_connection_open_archive($invoice);
    if ($zip===null) return false;
    try {
        $raw=$zip->getFromName('diadoc-message.json',2_000_000);
        $manifest=is_string($raw) ? json_decode($raw,true) : null;
        return is_array($manifest) && diadoc_chasovskikh_register_manifest($invoice,$register,$manifest);
    } finally { $zip->close(); }
}

function diadoc_chasovskikh_register_manifest(array $invoice,array $register,array $manifest): bool {
    $message=$invoice['message_id'];
    if ($register['message_id']!==$message || integration_diadoc_id($manifest['MessageId']??null)!==$message) return false;
    $invoiceId=$invoice['entity_id'];
    $registerId=$register['entity_id'];
    if ($invoiceId===$registerId) return false;
    $documents=[];
    foreach ($manifest['Entities']??[] as $entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        $info=$entity['DocumentInfo']??null;
        if ($id===null || !is_array($info) || ($entity['EntityType']??'')!=='Attachment'
            || ($entity['AttachmentType']??'')!=='Nonformalized' || !empty($entity['ParentEntityId'])) continue;
        if (isset($documents[$id])) return false;
        $documents[$id]=['info'=>$info,'name'=>(string)($entity['FileName']??'')];
    }
    $invoiceRoot=diadoc_chasovskikh_package_ids($documents[$invoiceId]['info']??null,'InitialDocumentIds',$message);
    $registerRoot=diadoc_chasovskikh_package_ids($documents[$registerId]['info']??null,'InitialDocumentIds',$message);
    if ($invoiceRoot===null || $registerRoot===null || count($invoiceRoot)>1 || count($registerRoot)>1) return false;
    $root=$invoiceRoot[0]??$invoiceId;
    if (($registerRoot[0]??$registerId)!==$root) return false;
    if (!in_array($root,[$invoiceId,$registerId],true)
        && preg_match('/^акт(?:\h|№)/iu',$documents[$root]['name']??'')!==1) return false;
    $forward=diadoc_chasovskikh_package_ids($documents[$root]['info']??null,'SubordinateDocumentIds',$message);
    return $forward!==null && in_array($invoiceId,[$root,...$forward],true) && in_array($registerId,[$root,...$forward],true);
}

function diadoc_chasovskikh_package_ids(?array $info,string $field,string $message): ?array {
    if ($info===null || !empty($info['IsDeleted']) || !empty($info['IsTest'])
        || !in_array($info['RevocationStatus']??'',['','RevocationStatusNone'],true)) return null;
    $links=$info[$field]??[];
    return is_array($links) ? diadoc_invoice_package_document_ids($links,$message) : null;
}

function diadoc_chasovskikh_workbook_facts(array $book,int $expected): ?array {
    $usable=array_values(array_filter($book,static fn(array $sheet): bool=>!empty($sheet['rows'])));
    if (count($usable)!==1 || $expected<=0) return null;
    $rows=$usable[0]['rows'];
    $caption=(string)($rows[1][0]??'');
    if (!preg_match('/^Реестр\h+№\h*(\d{1,12})\h+от\h+(\d{2}\.\d{2}\.\d{4})\.?$/iuD',trim($caption),$reference)
        || ($date=diadoc_transport_numeric_date($reference[2]))===null) return null;
    $labels=[1=>'дата',4=>'контейнер',10=>'ставка',11=>'перегруз,т',12=>'перегруз руб/тонн',13=>'руб.',
        14=>'простой на погр/выгр',15=>'стоимость руб/час',16=>'руб.',17=>'км за мкад',18=>'стоимость руб. км',
        19=>'руб.',20=>'итого к выставлению'];
    if (array_diff_assoc($labels,diadoc_carrier_workbook_header($rows[3]??[]))) return null;

    $items=[];
    $footer=false;
    $sum=0;
    foreach ($rows as $index=>$cells) {
        if ($index<=3) continue;
        $container=workspace_carrier_register_container($cells[4]??'');
        $total=diadoc_carrier_workbook_money($cells[20]??null);
        if ($container==='') {
            if ($total!==0) {
                if ($footer || !$items || $total!==$expected || array_diff_key($cells,[20=>true])) return null;
                $footer=true;
                continue;
            }
            if (isset($cells[0]) || (workspace_trip_amount_minor($cells[10]??null)??0)!==0
                || array_intersect_key($cells,[11=>true,12=>true,13=>true,14=>true,15=>true,16=>true,
                17=>true,18=>true,19=>true,20=>true])) return null;
            if ($items) $footer=true;
            continue;
        }
        $day=diadoc_numbered_workbook_date($cells[1]??null);
        $base=diadoc_carrier_workbook_money($cells[10]??null);
        // A nonzero charge outside the rate needs its own reconciliation rule, even if the workbook omits it from the total.
        if ($footer || !preg_match('/^[A-Z]{4}\d{7}$/D',$container) || $day===null || $day>$date
            || $base===null || $base<=0 || $total!==$base || $base>$expected-$sum || isset($items[$container.'|'.$day])) return null;
        foreach ([13,16,19] as $charge) if (diadoc_carrier_workbook_money($cells[$charge]??null)!==0) return null;
        $items[$container.'|'.$day]=diadoc_carrier_service_item('Ставка за рейс',$base,$container,$day,'register');
        $sum+=$base;
    }
    if (!$items || $sum!==$expected) return null;
    $services=array_values($items);
    return ['number'=>$reference[1],'date'=>$date,'totalMinor'=>$sum,'rows'=>count($services),
        'containers'=>array_values(array_unique(array_column($services,'container'))),'services'=>$services];
}
