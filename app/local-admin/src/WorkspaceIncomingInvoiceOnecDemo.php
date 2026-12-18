<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceIncomingInvoiceOnecWorker.php';
require_once __DIR__.'/WorkspaceTripBillingDemo.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceSupport.php';
require_once __DIR__.'/DiadocArchive.php';

function incoming_invoice_onec_demo_metadata(): array {
    $settings=integration_onec_parameters('onec-demo');
    return integration_onec_http(['metadata'=>INTEGRATION_ONEC_URL.'$metadata'],integrations_enabled_keys('onec-demo'),
        $settings['proxyPort']??null,$settings['transport'])['metadata'];
}

function incoming_invoice_onec_demo_url(string $resource,?string $ref=null,array $query=[],bool $post=false): string {
    if (!preg_match('/^(?:Document|Catalog|InformationRegister)_[\p{L}\p{N}_]+$/uD',$resource)
        || ($ref!==null && onec_data_guid($ref)!==$ref) || ($post && $ref===null)) {
        throw new LogicException('Invalid 1C endpoint');
    }
    $url=INTEGRATION_ONEC_URL.rawurlencode($resource);
    if ($ref!==null) $url.="(guid'$ref')";
    if ($post) $url.='/Post()';
    return $url.'?'.http_build_query($query+['$format'=>'json'],'','&',PHP_QUERY_RFC3986);
}

function incoming_invoice_onec_demo_field(string $field): string {
    if (!preg_match('/^[\p{L}_][\p{L}\p{N}_]*$/uD',$field)) throw new IncomingInvoiceOnecReview('onec_mapping');
    return $field;
}

function incoming_invoice_onec_demo_filter(mixed $value,string $type='text'): string {
    if ($type==='date' && incoming_invoice_onec_date($value)!==null) return "datetime'{$value}T00:00:00'";
    if ($type==='guid' && onec_data_guid($value)!==null) return "guid'$value'";
    if ($type==='text' && is_string($value)) return "'".str_replace("'","''",$value)."'";
    throw new IncomingInvoiceOnecReview('onec_mapping');
}

function incoming_invoice_onec_demo_list(string $resource,array $query): array {
    $reply=trip_billing_demo_onec_request('GET',incoming_invoice_onec_demo_url($resource,null,$query));
    $rows=$reply['data']['value']??null;
    if ($reply['http']!==200 || !is_array($rows) || !array_is_list($rows)) throw new RuntimeException('external_query_unconfirmed');
    return $rows;
}

function incoming_invoice_onec_demo_one_ref(string $resource,string $filter): string {
    $records=incoming_invoice_onec_demo_list($resource,['$top'=>2,'$select'=>'Ref_Key,DeletionMark','$filter'=>$filter]);
    $ref=onec_data_guid($records[0]['Ref_Key']??null);
    if (count($records)!==1 || $ref===null || ($records[0]['DeletionMark']??true)!==false) {
        throw new IncomingInvoiceOnecReview('onec_reference_ambiguous');
    }
    return $ref;
}

function incoming_invoice_onec_demo_refs(array $invoice): array {
    $organization=incoming_invoice_onec_demo_one_ref('Catalog_Организации','DeletionMark eq false and ИНН eq '
        .incoming_invoice_onec_demo_filter($invoice['organizationInn'])
        .(empty($invoice['organizationKpp']) ? '' : ' and КПП eq '.incoming_invoice_onec_demo_filter($invoice['organizationKpp'])));
    $seller=incoming_invoice_onec_demo_one_ref('Catalog_Контрагенты','DeletionMark eq false and ИНН eq '
        .incoming_invoice_onec_demo_filter($invoice['sellerInn'])
        .(empty($invoice['sellerKpp']) ? '' : ' and КПП eq '.incoming_invoice_onec_demo_filter($invoice['sellerKpp'])));
    $currency=incoming_invoice_onec_demo_one_ref('Catalog_Валюты',"DeletionMark eq false and Code eq '643'");
    $contract=incoming_invoice_onec_demo_one_ref('Catalog_ДоговорыКонтрагентов',"DeletionMark eq false and Owner_Key eq guid'$seller'"
        ." and Организация_Key eq guid'$organization' and ВалютаВзаиморасчетов_Key eq guid'$currency' and ВидДоговора eq 'СПоставщиком'");
    return ['organization'=>$organization,'seller'=>$seller,'currency'=>$currency,'contract'=>$contract];
}

function incoming_invoice_onec_demo_line_values(array $line,array $mapping): array {
    $text=trim((string)($line['text']??''));
    $gross=$line['grossMinor']??null;
    $net=$line['netMinor']??null;
    $vat=$line['vatMinor']??null;
    $vatRate=$line['vatRate']??null;
    $quantityRaw=$line['quantity']??null;
    $quantity=is_numeric($quantityRaw) ? (float)$quantityRaw : 0;
    if ($text==='' || !is_int($gross) || !is_int($net) || !is_int($vat) || $gross<=0 || $net<0 || $vat<0
        || $gross!==$net+$vat || !is_finite($quantity) || $quantity<=0 || (!is_string($vatRate) && !is_int($vatRate))
        || trim((string)$vatRate)==='') {
        throw new IncomingInvoiceOnecReview('onec_primary_document_fields');
    }
    $product=onec_data_guid($mapping['products'][$text]??null);
    if ($product===null || !isset($mapping['vatRates'][$vatRate])) throw new IncomingInvoiceOnecReview('onec_service_mapping');
    return ['text'=>$text,'product'=>$product,'quantity'=>$quantity,'gross'=>$gross/100,'net'=>$net/100,
        'vat'=>$vat/100,'vatRate'=>$mapping['vatRates'][$vatRate],'price'=>$net/100/$quantity];
}

function incoming_invoice_onec_demo_map(array $fields,array $values): array {
    $data=[];
    foreach ($fields as $semantic=>$field) {
        if (!array_key_exists($semantic,$values)) throw new IncomingInvoiceOnecReview('onec_mapping');
        $data[incoming_invoice_onec_demo_field($field)]=$values[$semantic];
    }
    return $data;
}

function incoming_invoice_onec_demo_matches(array $data,array $payload): bool {
    foreach ($payload as $key=>$expected) {
        $actual=$data[$key]??null;
        if (is_float($expected) || is_int($expected)) {
            if (!is_numeric($actual) || abs((float)$actual-$expected)>0.000001) return false;
        } elseif (is_array($expected)) {
            if (!is_array($actual) || !array_is_list($actual) || count($expected)!==count($actual)) return false;
            foreach ($expected as $index=>$line) {
                if (!is_array($actual[$index]) || !incoming_invoice_onec_demo_matches($actual[$index],$line)) return false;
            }
        } elseif ($actual!==$expected) return false;
    }
    return true;
}

function incoming_invoice_onec_demo_document(array $input,array $map,array $common,array $lineValues): array {
    $fields=$map['fields'];
    $document=$input['document'];
    $payload=incoming_invoice_onec_demo_map($fields,$common+[
        'number'=>$document['number'],'date'=>$document['date'].'T00:00:00','parent'=>$input['parentRef']??null,
    ])+($map['defaults']??[]);
    if (isset($map['lines'])) {
        $lines=[];
        foreach ($lineValues as $index=>$line) $lines[]=incoming_invoice_onec_demo_map($map['lineFields'],
            $line+['index'=>(string)($index+1)])+($map['lineDefaults']??[]);
        $payload[incoming_invoice_onec_demo_field($map['lines'])]=$lines;
    }
    return $payload;
}

function incoming_invoice_onec_demo_find(array $input,array $map,array $payload): ?array {
    $reply=trip_billing_demo_onec_request('GET',incoming_invoice_onec_demo_url($map['resource'],$input['knownRef']??$input['ref']));
    if ($reply['http']===200) {
        $rows=[$reply['data']];
    } elseif ($reply['http']===404 && ($input['knownRef']??null)===null) {
        $fields=$map['fields'];
        $filter=[];
        foreach (['number'=>'text','date'=>'date','organization'=>'guid','seller'=>'guid'] as $label=>$type) {
            $field=incoming_invoice_onec_demo_field($fields[$label]);
            $value=$type==='date' ? $input['document']['date'] : $payload[$field];
            $filter[]=$field.' eq '.incoming_invoice_onec_demo_filter($value,$type);
        }
        $rows=incoming_invoice_onec_demo_list($map['resource'],['$top'=>2,'$filter'=>implode(' and ',$filter)]);
        if (!$rows) return null;
    } else throw new RuntimeException('external_query_unconfirmed');
    $row=$rows[0];
    $actualRef=onec_data_guid($row['Ref_Key']??null);
    if (count($rows)!==1 || $actualRef===null || ($row['DeletionMark']??true)!==false
        || !incoming_invoice_onec_demo_matches($row,$payload) || !is_bool($row['Posted']??null)) {
        throw new IncomingInvoiceOnecReview('onec_conflicting_document');
    }
    return ['ref'=>$actualRef,'posted'=>$row['Posted']];
}

function incoming_invoice_onec_demo_original(array $document): array {
    $locator=$document['locator']??[];
    $relative=$locator['path']??null;
    $member=$locator['member']??null;
    $hash=$document['sha256']??null;
    if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)) {
        throw new IncomingInvoiceOnecReview('onec_attachment_source');
    }
    if (isset($locator['box_id'],$locator['message_id'],$locator['archive_version'],$locator['member'])) {
        $path=diadoc_archive_path($locator['box_id'],$locator['message_id'],$locator['archive_version']);
    } else {
        $root=realpath(private_dir());
        $path=is_string($relative) ? realpath(private_dir().DIRECTORY_SEPARATOR.$relative) : false;
        if ($root===false || $path===false || !str_starts_with($path,$root.DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new IncomingInvoiceOnecReview('onec_attachment_source');
        }
    }
    if (is_string($member) && $member!=='') {
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new IncomingInvoiceOnecReview('onec_attachment_source');
        try {
            $bytes=$zip->getFromName($member,15728641,ZipArchive::FL_UNCHANGED);
        } finally {
            $zip->close();
        }
    } else {
        $bytes=@file_get_contents($path,false,null,0,15728641);
    }
    if ($bytes===false || strlen($bytes)>15728640 || !hash_equals($hash,hash('sha256',$bytes))) {
        throw new IncomingInvoiceOnecReview('onec_attachment_source');
    }
    return [basename((string)($locator['name']??$member??$path)),$bytes];
}

function incoming_invoice_onec_demo_source_lines(array $snapshot,array $attachments): array {
    foreach ($attachments as $attachment) {
        $document=$attachment['document'];
        if ($document['kind']!=='upd') continue;
        [, $bytes]=incoming_invoice_onec_demo_original($document);
        $upd=diadoc_invoice_support_upd($bytes);
        if ($upd===null) continue;
        $facts=diadoc_invoice_support_upd_facts($upd);
        $invoice=$snapshot['invoice'];
        if ($facts===null || $facts['seller']!==$invoice['sellerInn'] || $facts['buyer']!==$invoice['organizationInn']
            || $facts['total']!==$invoice['amountMinor'] || $facts['number']!==$document['number'] || $facts['date']!==$document['date']
            || $upd->getAttribute('Функция')!==$document['function']) {
            throw new IncomingInvoiceOnecReview('closing_document_identity');
        }
        $xp=new DOMXPath($upd->ownerDocument);
        $lines=[];
        foreach ($xp->query('./*[local-name()="ТаблСчФакт"]/*[local-name()="СведТов"]',$upd) as $position) {
            $gross=workspace_trip_amount_minor($position->getAttribute('СтТовУчНал'));
            $net=workspace_trip_amount_minor($position->getAttribute('СтТовБезНДС'));
            $rate=trim($position->getAttribute('НалСт'));
            $tax=$xp->query('./*[local-name()="СумНал"]',$position);
            $vat=$tax->length===1 ? trim($tax->item(0)->textContent) : null;
            $noVat=$rate==='без НДС' && $vat==='без НДС';
            if ($noVat && $net===null) $net=$gross;
            if (!is_numeric($position->getAttribute('КолТов'))) throw new IncomingInvoiceOnecReview('onec_primary_document_fields');
            $lines[]=['text'=>$position->getAttribute('НаимТов'),'grossMinor'=>$gross,'netMinor'=>$net,
                'vatMinor'=>$noVat ? 0 : workspace_trip_amount_minor($vat),
                'vatRate'=>$noVat ? 'none' : $rate,'quantity'=>(float)$position->getAttribute('КолТов')];
        }
        return $lines;
    }
    return $snapshot['lines'];
}

function incoming_invoice_onec_demo_attachment(array $input,array $map): string {
    [$name,$bytes]=incoming_invoice_onec_demo_original($input['document']);
    $hash=$input['document']['sha256'];
    $payload=incoming_invoice_onec_demo_map($map['fields'],['name'=>$name,
        'owner'=>$input['ownerRef'],'sha256'=>$hash,'content'=>base64_encode($bytes)])+($map['defaults']??[]);
    $fields=array_values(array_diff_key($map['fields'],['content'=>true]));
    $url=incoming_invoice_onec_demo_url($map['resource'],$input['ref'],['$select'=>implode(',',['Ref_Key',...$fields])]);
    $reply=trip_billing_demo_onec_request('GET',$url);
    if ($reply['http']===404) {
        trip_billing_demo_onec_request('POST',incoming_invoice_onec_demo_url($map['resource']),['Ref_Key'=>$input['ref']]+$payload);
        $reply=trip_billing_demo_onec_request('GET',$url);
    }
    unset($payload[$map['fields']['content']]);
    if ($reply['http']!==200 || ($reply['data']['Ref_Key']??null)!==$input['ref']
        || !incoming_invoice_onec_demo_matches($reply['data'],$payload)) throw new RuntimeException('external_attachment_unconfirmed');
    return $input['ref'];
}

function incoming_invoice_onec_demo_payments(string $invoiceRef,array $map): array {
    $result=[];
    $unallocated=[];
    $fields=$map['fields'];
    $ref=incoming_invoice_onec_demo_field($fields['invoice']);
    $posted=incoming_invoice_onec_demo_field($fields['posted']);
    $key=incoming_invoice_onec_demo_field($fields['payment']);
    $tripField=isset($fields['trip']) ? incoming_invoice_onec_demo_field($fields['trip']) : null;
    for ($skip=0;$skip<10000;$skip+=100) {
        $rows=incoming_invoice_onec_demo_list($map['resource'],['$top'=>100,'$skip'=>$skip,'$orderby'=>incoming_invoice_onec_demo_field($map['order']),
            '$filter'=>"$ref eq guid'$invoiceRef' and $posted eq true",'$select'=>implode(',',array_values($fields))]);
        foreach ($rows as $row) {
            $payment=onec_data_guid($row[$key]??null);
            $amount=workspace_trip_amount_minor($row[$fields['amount']]??null);
            if ($payment===null || $amount===null || $amount<=0 || ($row[$ref]??null)!==$invoiceRef || ($row[$posted]??null)!==true) {
                throw new IncomingInvoiceOnecReview('payment_reference');
            }
            $result[$payment]??=['ref'=>$payment,'invoiceRef'=>$invoiceRef,'amountMinor'=>0,'tripAmounts'=>[]];
            $result[$payment]['amountMinor']+=$amount;
            $trip=$tripField===null ? null : ($row[$tripField]??null);
            if ($trip===null || $trip==='') {
                $unallocated[$payment]=true;
                continue;
            }
            $trip=filter_var($trip,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($trip===false) throw new IncomingInvoiceOnecReview('payment_trip_split');
            $result[$payment]['tripAmounts'][$trip]=($result[$payment]['tripAmounts'][$trip]??0)+$amount;
        }
        if (count($rows)<100) {
            foreach ($unallocated as $payment=>$_) {
                if ($result[$payment]['tripAmounts']) throw new IncomingInvoiceOnecReview('payment_trip_split');
            }
            return array_values($result);
        }
    }
    throw new RuntimeException('external_payments_unconfirmed');
}

function incoming_invoice_onec_demo_transport(array $mapping,array $metadata): Closure {
    $published=array_column($metadata,'keys','resource');
    $common=$lineValues=[];
    return static function(string $action,array $input) use ($mapping,$published,&$common,&$lineValues): mixed {
        if ($action==='verifyPlan') {
            foreach (array_keys($input['operations']+['attachment'=>null,'payments'=>null]) as $kind) {
                $map=$mapping[$kind]??[];
                $resource=$map['resource']??'';
                if (!isset($published[$resource]) || !is_array($map['fields']??null)) throw new IncomingInvoiceOnecReview('onec_mapping');
                foreach ($map['fields'] as $field) incoming_invoice_onec_demo_field($field);
                $required=match ($kind) {
                    'attachment'=>['name','owner','sha256','content'], 'payments'=>['invoice','posted','payment','amount'],
                    default=>['number','date','organization','seller','amount','contract','currency'],
                };
                if (array_diff($required,array_keys($map['fields']))) throw new IncomingInvoiceOnecReview('onec_mapping');
                if (!in_array($kind,['attachment','payments','supplierInvoice'],true) && !isset($map['fields']['parent'])) {
                    throw new IncomingInvoiceOnecReview('onec_mapping');
                }
            }
            $snapshot=$input['snapshot'];
            $invoice=$snapshot['invoice'];
            $sourceLines=incoming_invoice_onec_demo_source_lines($snapshot,$input['attachments']);
            $lineValues=array_map(static fn(array $line): array=>incoming_invoice_onec_demo_line_values($line,$mapping),$sourceLines);
            if (!$lineValues || array_sum(array_column($sourceLines,'grossMinor'))!==$invoice['amountMinor']) {
                throw new IncomingInvoiceOnecReview('onec_service_totals');
            }
            foreach ($input['attachments'] as $attachment) {
                incoming_invoice_onec_demo_original($attachment['document']);
            }
            $common=incoming_invoice_onec_demo_refs($invoice)+['amount'=>$invoice['amountMinor']/100];
            foreach ($input['operations'] as $kind=>$operation) {
                incoming_invoice_onec_demo_document($operation,$mapping[$kind],$common,$lineValues);
            }
            return null;
        }
        if ($action==='payments') return incoming_invoice_onec_demo_payments($input['invoiceRef'],$mapping['payments']);
        if ($action==='attach') return incoming_invoice_onec_demo_attachment($input,$mapping['attachment']);
        $map=$mapping[$input['kind']];
        $payload=incoming_invoice_onec_demo_document($input,$map,$common,$lineValues);
        return match ($action) {
            'find'=>incoming_invoice_onec_demo_find($input,$map,$payload),
            'create'=>trip_billing_demo_onec_request('POST',incoming_invoice_onec_demo_url($map['resource']),
                ['Ref_Key'=>$input['ref'],'Posted'=>false]+$payload),
            'post'=>trip_billing_demo_onec_request('POST',incoming_invoice_onec_demo_url($map['resource'],$input['knownRef'],[],true)),
            default=>throw new LogicException('Unknown 1C operation'),
        };
    };
}
