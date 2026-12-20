<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceIncomingInvoiceOnecWorker.php';
require_once __DIR__.'/WorkspaceTripBillingDemo.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceSupport.php';
require_once __DIR__.'/DiadocArchive.php';

const INCOMING_ONEC_RECEIPT_ACCOUNTING_HEADER = ['СпособЗачетаАвансов','Комментарий'];
const INCOMING_ONEC_RECEIPT_ACCOUNTING_LINE = [
    'СчетЗатрат_Key','СчетЗатратНУ_Key','СчетУчетаНДС_Key','ПодразделениеЗатрат_Key','СпособУчетаНДС',
    'Субконто1','Субконто1_Type','Субконто2','Субконто2_Type',
    'СубконтоНУ1','СубконтоНУ1_Type','СубконтоНУ2','СубконтоНУ2_Type',
];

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
    $currencies=incoming_invoice_onec_demo_list('Catalog_Валюты',['$top'=>100,'$select'=>'Ref_Key,Code,DeletionMark']);
    $rubles=array_values(array_filter($currencies,static fn(array $row): bool=>($row['Code']??null)==='643'
        && ($row['DeletionMark']??true)===false));
    $currency=onec_data_guid($rubles[0]['Ref_Key']??null);
    if (count($currencies)>=100 || count($rubles)!==1 || $currency===null) throw new IncomingInvoiceOnecReview('onec_reference_ambiguous');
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

function incoming_invoice_onec_demo_operation_map(
    array $mapping,string $kind,array $common,array $lineValues,array $document
): array {
    $map=$mapping[$kind];
    if (!in_array($kind,['receipt','supplierInvoice'],true) || !isset($mapping['receiptAccountingProfiles'])) return $map;
    $profiles=$mapping['receiptAccountingProfiles'];
    if (!is_array($profiles) || !array_is_list($profiles)) throw new IncomingInvoiceOnecReview('onec_receipt_accounting_scope');
    $products=array_values(array_unique(array_column($lineValues,'product')));
    $matched=null;
    foreach ($profiles as $profile) {
        if (!is_array($profile) || !isset($profile['organizationRef'],$profile['currencyRef'],$profile['serviceProductRef'])
            || onec_data_guid($profile['organizationRef'])!==$profile['organizationRef']
            || onec_data_guid($profile['currencyRef'])!==$profile['currencyRef']
            || onec_data_guid($profile['serviceProductRef'])!==$profile['serviceProductRef']) {
            throw new IncomingInvoiceOnecReview('onec_receipt_accounting_scope');
        }
        if ($profile['organizationRef']!==$common['organization'] || $profile['currencyRef']!==$common['currency']
            || !in_array($profile['serviceProductRef'],$products,true)) continue;
        if ($matched!==null || count($products)!==1 || ($kind==='receipt' && ($map['lines']??null)!=='Услуги')) {
            throw new IncomingInvoiceOnecReview('onec_receipt_accounting_scope');
        }
        $matched=$profile;
    }
    if ($matched===null) return $map;
    if ($kind==='supplierInvoice') {
        if (isset($matched['invoiceCommentPrefix'])) {
            $map['createComment']=incoming_invoice_onec_demo_profile_comment($matched['invoiceCommentPrefix'],'Счёт',$document);
        }
        return $map;
    }
    $header=$matched['defaults']??[];
    $line=$matched['lineDefaults']??[];
    if (!is_array($header) || !is_array($line) || array_diff_key($header,['СпособЗачетаАвансов'=>true])
        || array_diff_key($line,array_fill_keys(INCOMING_ONEC_RECEIPT_ACCOUNTING_LINE,true))) {
        throw new IncomingInvoiceOnecReview('onec_receipt_accounting_fields');
    }
    foreach ($header+$line as $field=>$value) {
        if (!is_string($value) || trim($value)==='' || (str_ends_with($field,'_Key') && onec_data_guid($value)!==$value)) {
            throw new IncomingInvoiceOnecReview('onec_receipt_accounting_fields');
        }
    }
    if (isset($matched['commentPrefix'])) {
        $label=match ($document['kind']??null) {
            'upd'=>'УПД',
            'act'=>'Акт',
            default=>null,
        };
        if ($label===null) throw new IncomingInvoiceOnecReview('onec_receipt_accounting_fields');
        $header['Комментарий']=incoming_invoice_onec_demo_profile_comment($matched['commentPrefix'],$label,$document);
    }
    $map['defaults']=array_replace($map['defaults']??[],$header);
    $map['lineDefaults']=array_replace($map['lineDefaults']??[],$line);
    return $map;
}

function incoming_invoice_onec_demo_profile_comment(mixed $prefix,string $label,array $document): string {
    if (!is_string($prefix) || trim($prefix)==='' || !is_string($document['number']??null)
        || incoming_invoice_onec_date($document['date']??null)===null) {
        throw new IncomingInvoiceOnecReview('onec_receipt_accounting_fields');
    }
    $comment=trim($prefix).' · '.$label.' №'.$document['number'].' от '.$document['date'];
    if (mb_strlen($comment,'UTF-8')>250) throw new IncomingInvoiceOnecReview('onec_receipt_accounting_fields');
    return $comment;
}

function incoming_invoice_onec_demo_document(array $input,array $map,array $common,array $lineValues): array {
    $fields=$map['fields'];
    $document=$input['document'];
    $payload=incoming_invoice_onec_demo_map($fields,$common+[
        'number'=>$document['number'],'date'=>$document['date'].'T00:00:00','parent'=>$input['parentRef']??null,
        'upd'=>($document['kind']??null)==='upd','vatTotal'=>array_sum(array_column($lineValues,'vat')),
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
    $missing=incoming_invoice_onec_missing_original($document['kind']);
    $locator=$document['locator']??[];
    $relative=$locator['path']??null;
    $member=$locator['member']??null;
    $hash=$document['sha256']??null;
    if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)) {
        throw new IncomingInvoiceOnecIncompletePackage($missing);
    }
    if (isset($locator['box_id'],$locator['message_id'],$locator['archive_version'],$locator['member'])) {
        try {
            $path=diadoc_archive_path($locator['box_id'],$locator['message_id'],$locator['archive_version']);
        } catch (RuntimeException) {
            throw new IncomingInvoiceOnecIncompletePackage($missing);
        }
    } else {
        $root=realpath(private_dir());
        $path=is_string($relative) ? realpath(private_dir().DIRECTORY_SEPARATOR.$relative) : false;
        if ($root===false || $path===false || !str_starts_with($path,$root.DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new IncomingInvoiceOnecIncompletePackage($missing);
        }
    }
    if (is_string($member) && $member!=='') {
        $zip=new ZipArchive();
        if (@$zip->open($path,ZipArchive::RDONLY)!==true) throw new IncomingInvoiceOnecIncompletePackage($missing);
        try {
            $bytes=$zip->getFromName($member,15728641,ZipArchive::FL_UNCHANGED);
        } finally {
            $zip->close();
        }
    } else {
        $bytes=@file_get_contents($path,false,null,0,15728641);
    }
    if ($bytes===false || $bytes==='') throw new IncomingInvoiceOnecIncompletePackage($missing);
    if (strlen($bytes)>15728640 || !hash_equals($hash,hash('sha256',$bytes))) {
        throw new IncomingInvoiceOnecIncompletePackage('onec_original_bytes_changed');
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

function incoming_invoice_onec_demo_attachment_map(array $mapping,string $owner,array $published): array {
    $resources=['supplierInvoice'=>'Catalog_СчетНаОплатуПоставщикаПрисоединенныеФайлы',
        'receipt'=>'Catalog_ПоступлениеТоваровУслугПрисоединенныеФайлы'];
    $map=$mapping['attachments'][$owner]??[];
    if (!isset($resources[$owner]) || ($map['resource']??null)!==$resources[$owner] || !isset($published[$resources[$owner]])
        || !is_array($map['fields']??null) || ($map['fields']['owner']??null)!=='ВладелецФайла_Key'
        || ($map['fields']['content']??null)!=='ФайлХранилище_Base64Data' || !isset($map['fields']['name'])) {
        throw new IncomingInvoiceOnecReview('onec_attachment_mapping');
    }
    foreach ($map['fields'] as $field) incoming_invoice_onec_demo_field($field);
    return $map;
}

function incoming_invoice_onec_demo_attachment_matches(array $data,array $payload,string $contentField,string $sha): bool {
    $content=$data[$contentField]??null;
    if (!is_string($content)) return false;
    $bytes=base64_decode($content,true);
    if ($bytes===false || !hash_equals($sha,hash('sha256',$bytes))) return false;
    unset($payload[$contentField]);
    return incoming_invoice_onec_demo_matches($data,$payload);
}

function incoming_invoice_onec_demo_attachment(array $input,array $map,bool $readOnly=false): string {
    [$name,$bytes]=incoming_invoice_onec_demo_original($input['document']);
    $payload=incoming_invoice_onec_demo_map($map['fields'],['name'=>$name,'owner'=>$input['ownerRef'],
        'sha256'=>$input['document']['sha256'],'size'=>strlen($bytes),'extension'=>pathinfo($name,PATHINFO_EXTENSION),
        'content'=>base64_encode($bytes)])+($map['defaults']??[]);
    $url=incoming_invoice_onec_demo_url($map['resource'],$input['ref'],['$select'=>implode(',', ['Ref_Key',...array_keys($payload)])]);
    $responseLimit=23000000;
    $reply=trip_billing_demo_onec_request('GET',$url,null,null,$responseLimit);
    if ($reply['http']===404 && !$readOnly) {
        trip_billing_demo_onec_request('POST',incoming_invoice_onec_demo_url($map['resource']),['Ref_Key'=>$input['ref']]+$payload,null,$responseLimit);
        $reply=trip_billing_demo_onec_request('GET',$url,null,null,$responseLimit);
    }
    if ($reply['http']!==200 || ($reply['data']['Ref_Key']??null)!==$input['ref']
        || !incoming_invoice_onec_demo_attachment_matches($reply['data'],$payload,$map['fields']['content'],$input['document']['sha256'])) {
        throw new IncomingInvoiceOnecIncompletePackage('onec_attachment_unconfirmed');
    }
    return $input['ref'];
}

function incoming_invoice_onec_demo_payment_line(array $line,string $invoiceRef): array {
    $number=filter_var($line['LineNumber']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $amount=workspace_trip_amount_minor($line['СуммаПлатежа']??null);
    if ($number===false || $amount===null || $amount<=0 || ($line['СчетНаОплату_Key']??null)!==$invoiceRef) {
        throw new IncomingInvoiceOnecReview('payment_reference');
    }
    return [$number,$amount];
}

function incoming_invoice_onec_demo_match_payments(string $invoiceRef,array $rows,callable $readParent): array {
    $groups=[];
    foreach ($rows as $line) {
        $ref=onec_data_guid($line['Ref_Key']??null);
        [$number,$amount]=incoming_invoice_onec_demo_payment_line($line,$invoiceRef);
        if ($ref===null || isset($groups[$ref][$number])) throw new IncomingInvoiceOnecReview('payment_reference');
        $groups[$ref][$number]=$amount;
    }
    $payments=[];
    foreach ($groups as $ref=>$lines) {
        $parent=$readParent($ref);
        if (!is_array($parent) || ($parent['Ref_Key']??null)!==$ref || !is_bool($parent['Posted']??null)
            || !is_bool($parent['DeletionMark']??null) || !is_bool($parent['НеПодтвержденоВыпискойБанка']??null)) {
            throw new RuntimeException('external_payments_unconfirmed');
        }
        if (!$parent['Posted'] || $parent['DeletionMark'] || $parent['НеПодтвержденоВыпискойБанка']) continue;
        $details=$parent['РасшифровкаПлатежа']??null;
        if (!is_array($details) || !array_is_list($details)) throw new RuntimeException('external_payments_unconfirmed');
        $actual=[];
        foreach ($details as $line) {
            if (($line['СчетНаОплату_Key']??null)!==$invoiceRef) continue;
            [$number,$amount]=incoming_invoice_onec_demo_payment_line($line,$invoiceRef);
            if (isset($actual[$number])) throw new IncomingInvoiceOnecReview('payment_reference');
            $actual[$number]=$amount;
        }
        if ($lines!=$actual) throw new RuntimeException('external_payments_unconfirmed');
        $payments[]=['ref'=>$ref,'invoiceRef'=>$invoiceRef,'amountMinor'=>array_sum($actual)];
    }
    return $payments;
}

function incoming_invoice_onec_demo_payments(string $invoiceRef): array {
    $resource='Document_СписаниеСРасчетногоСчета_РасшифровкаПлатежа';
    $header='Document_СписаниеСРасчетногоСчета';
    $matched=[];
    for ($skip=0;$skip<10000;$skip+=100) {
        $url=incoming_invoice_onec_demo_url($resource,null,['$top'=>100,'$skip'=>$skip,'$orderby'=>'Ref_Key,LineNumber',
            '$filter'=>"СчетНаОплату_Key eq guid'$invoiceRef'",'$select'=>'Ref_Key,LineNumber,СчетНаОплату_Key,СуммаПлатежа']);
        $reply=trip_billing_demo_onec_request('GET',$url);
        $page=$reply['data'];
        $rows=$page['value']??null;
        if ($reply['http']!==200 || !is_array($rows) || !array_is_list($rows) || count($rows)>100
            || (count($rows)<100 && !empty($page['@odata.nextLink']??$page['odata.nextLink']??null))) {
            throw new IncomingInvoiceOnecReview('onec_payment_source');
        }
        array_push($matched,...$rows);
        if (count($rows)<100) {
            return incoming_invoice_onec_demo_match_payments($invoiceRef,$matched,static function(string $ref) use ($header): ?array {
                $url=incoming_invoice_onec_demo_url($header,$ref,
                    ['$select'=>'Ref_Key,Posted,DeletionMark,НеПодтвержденоВыпискойБанка,РасшифровкаПлатежа']);
                $read=trip_billing_demo_onec_request('GET',$url);
                return $read['http']===200 ? $read['data'] : null;
            });
        }
    }
    throw new RuntimeException('external_payments_unconfirmed');
}

function incoming_invoice_onec_demo_transport(array $mapping,array $metadata,bool $readOnly=false): Closure {
    $published=array_column($metadata,'keys','resource');
    $common=$lineValues=[];
    return static function(string $action,array $input) use ($mapping,$published,$readOnly,&$common,&$lineValues): mixed {
        if ($readOnly && in_array($action,['create','post'],true)) {
            throw new IncomingInvoiceOnecIncompletePackage('onec_external_post_pending');
        }
        if ($action==='verifyPlan') {
            foreach (array_keys($input['operations']) as $kind) {
                $map=$mapping[$kind]??[];
                $resource=$map['resource']??'';
                if (!isset($published[$resource]) || !is_array($map['fields']??null)) throw new IncomingInvoiceOnecReview('onec_mapping');
                foreach ($map['fields'] as $field) incoming_invoice_onec_demo_field($field);
                $required=['number','date','organization','seller','amount','contract','currency'];
                if (array_diff($required,array_keys($map['fields']))) throw new IncomingInvoiceOnecReview('onec_mapping');
                if ($kind!=='supplierInvoice' && !isset($map['fields']['parent'])) {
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
                incoming_invoice_onec_demo_attachment_map($mapping,$attachment['owner'],$published);
                incoming_invoice_onec_demo_original($attachment['document']);
            }
            $common=incoming_invoice_onec_demo_refs($invoice)+['amount'=>$invoice['amountMinor']/100];
            foreach ($input['operations'] as $kind=>$operation) {
                $map=incoming_invoice_onec_demo_operation_map($mapping,$kind,$common,$lineValues,$operation['document']);
                incoming_invoice_onec_demo_document($operation,$map,$common,$lineValues);
            }
            return null;
        }
        if ($action==='payments') {
            if (!isset($published['Document_СписаниеСРасчетногоСчета'], $published['Document_СписаниеСРасчетногоСчета_РасшифровкаПлатежа'])) {
                throw new IncomingInvoiceOnecReview('onec_payment_source');
            }
            return incoming_invoice_onec_demo_payments($input['invoiceRef']);
        }
        if ($action==='attach') {
            return incoming_invoice_onec_demo_attachment($input,
                incoming_invoice_onec_demo_attachment_map($mapping,$input['owner'],$published),$readOnly);
        }
        $map=incoming_invoice_onec_demo_operation_map($mapping,$input['kind'],$common,$lineValues,$input['document']);
        $payload=incoming_invoice_onec_demo_document($input,$map,$common,$lineValues);
        return match ($action) {
            'find'=>incoming_invoice_onec_demo_find($input,$map,$payload),
            'create'=>trip_billing_demo_onec_request('POST',incoming_invoice_onec_demo_url($map['resource']),
                ['Ref_Key'=>$input['ref'],'Posted'=>false]+$payload
                    +(isset($map['createComment']) ? ['Комментарий'=>$map['createComment']] : [])),
            'post'=>trip_billing_demo_onec_request('POST',incoming_invoice_onec_demo_url($map['resource'],$input['knownRef'],[],true)),
            default=>throw new LogicException('Unknown 1C operation'),
        };
    };
}
