<?php
declare(strict_types=1);

const DIADOC_PROMTEH_SELLER_INN='7842045245';

function diadoc_pending_register_difference(array $invoice,array $reference,?int $expectedTotal): ?array {
    if (($invoice['seller_inn']??null)!==DIADOC_PROMTEH_SELLER_INN) return null;
    $zip=diadoc_invoice_connection_open_archive($invoice);
    if ($zip===null) return null;
    try { return diadoc_promteh_register_difference($invoice,$zip,$reference,$expectedTotal,hrtime(true)+3_000_000_000); }
    finally { $zip->close(); }
}

function diadoc_promteh_register_difference(array $invoice,ZipArchive $zip,array $reference,?int $expectedTotal,int $deadline): ?array {
    if (($invoice['seller_inn']??null)!==DIADOC_PROMTEH_SELLER_INN || ($invoice['document_type']??null)!=='Nonformalized'
        || !empty($invoice['revoked']) || !empty($invoice['archive_pending']) || !empty($invoice['seller_conflict'])) return null;
    $manifest=$zip->getFromName('diadoc-message.json',2_000_000);
    $data=is_string($manifest) ? json_decode($manifest,true) : null;
    $message=$invoice['message_id'];
    $partner=integration_diadoc_id($invoice['partner']??null);
    if ($partner===null || integration_diadoc_id($data['MessageId']??null)!==$message
        || integration_diadoc_id($data['FromBoxId']??null)!==$partner
        || integration_diadoc_id($data['ToBoxId']??null)!==($invoice['box_id']??null)
        || !is_array($data['Entities']??null)) return null;
    $roots=[];
    foreach ($data['Entities'] as $entry) {
        if (($entry['EntityType']??null)!=='Attachment' || !empty($entry['ParentEntityId'])) continue;
        $type=$entry['AttachmentType']??null;
        $info=$entry['DocumentInfo']??[];
        $name=(string)($entry['FileName']??'');
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if (in_array($type,['ProformaInvoice','XmlProformaInvoice'],true)) return null;
        $kind=$type==='UniversalTransferDocument' ? 'upd' : match($ext) {
            'pdf'=>'invoice', 'xlsx','xls'=>'register', default=>null,
        };
        if ($kind===null) continue;
        $sender=integration_diadoc_id(explode('@',(string)($info['CounteragentBoxId']??''),2)[0]);
        if ($sender!==$partner || ($info['DocumentDirection']??null)!=='Inbound'
            || !in_array($info['IsDeleted']??null,[null,false,0,'0','false'],true)
            || !in_array($info['IsTest']??null,[null,false,0,'0','false'],true)
            || !in_array($info['RevocationStatus']??null,[null,'RevocationStatusNone'],true)) return null;
        $id=integration_diadoc_id($entry['EntityId']??null);
        if ($id===null || isset($roots[$kind]) || ($kind==='invoice' && $id!==$invoice['entity_id'])) return null;
        $roots[$kind]=['id'=>$id,'name'=>$name];
    }
    if (!isset($roots['invoice'],$roots['register'],$roots['upd'])
        || !preg_match('~^\h*(?:копия\h+)?реестр\h*№?\h*('.DIADOC_TRANSPORT_REGISTER_NUMBER.')\.xlsx$~iuD',
            $roots['register']['name'],$filename)) return null;

    $files=[];
    $members=[];
    foreach ($roots as $kind=>$root) {
        $rootFiles=array_filter(diadoc_invoice_connection_members(['entity_id'=>$root['id']]+$invoice,$zip,DIADOC_PRESENTATION_WORKBOOK_BYTES),
            static fn(array $member): bool=>$member[2]);
        if (count($rootFiles)!==1) return null;
        $index=array_key_first($rootFiles);
        $bytes=DiadocPdfIndex::member($zip,$index);
        if ($bytes===false || $bytes==='') return null;
        $files[$kind]=$bytes;
        $members[$kind]=['index'=>$index,'member'=>$rootFiles[$index]];
    }
    if (!diadoc_invoice_is_pdf($files['invoice'])) return null;
    $pdf=diadoc_register_pdf_text($files['invoice'],'-raw',1,$deadline);
    $bills=array_values(diadoc_invoice_printed_references($pdf));
    $registry=diadoc_package_invoice_register_reference($pdf);
    if (count($bills)!==1 || $bills[0]['number']!==$reference['number'] || $bills[0]['date']!==$reference['date']
        || ($registry['number']??null)!==diadoc_transport_register_number($filename[1])
        || ($registry['year']??null)!==substr($reference['date'],0,4) || diadoc_rate_currency_text($pdf)!==true) return null;

    require_once __DIR__.'/WorkspaceTerminalInvoiceServiceRecognition.php';
    $parties=terminal_invoice_pdf_parties($pdf,DIADOC_PROMTEH_SELLER_INN);
    $upd=terminal_invoice_recognition_xml($files['upd'],DIADOC_PROMTEH_SELLER_INN);
    if ($parties===null || $upd===null || $parties['buyerInn']!==$upd['buyerInn'] || count($upd['items'])!==1) return null;
    $total=$parties['totalMinor'];
    if ($total<=0 || ($expectedTotal!==null && $expectedTotal!==$total)
        || $upd['totalMinor']!==$total || $upd['items'][0]['actualMinor']!==$total
        || diadoc_package_invoice_register_reference($upd['items'][0]['service'])!==$registry) return null;

    $truncated=false;
    $book=diadoc_invoice_presentation_xlsx($files['register'],$truncated);
    $amounts=$truncated ? null : diadoc_promteh_registry_amounts($book,$registry);
    if ($amounts===null || $amounts['declared']!==$total || $amounts['items']===$total || hrtime(true)>=$deadline) return null;
    return ['invoice'=>$total,'items'=>$amounts['items'],'difference'=>$total-$amounts['items'],
        'register'=>$members['register']+['entityId'=>$roots['register']['id'],'number'=>$registry['number']]];
}

function diadoc_promteh_registry_amounts(array $book,array $reference): ?array {
    $sheets=array_values(array_filter($book,static fn(array $sheet): bool=>!empty($sheet['rows'])));
    if (count($sheets)!==1) return null;
    $rows=array_values($sheets[0]['rows']);
    $heading=null;
    $header=null;
    foreach ($rows as $offset=>$cells) {
        if (preg_match('~^\h*реестр\h*№\h*('.DIADOC_TRANSPORT_REGISTER_NUMBER.')\h+(20\d{2})\h*г\.?\h*$~iuD',
            (string)($cells[0]??''),$match)===1) {
            if ($heading!==null || diadoc_transport_register_number($match[1])!==$reference['number'] || $match[2]!==$reference['year']) return null;
            $heading=$offset;
        }
        $labels=array_filter(diadoc_carrier_workbook_header($cells),static fn(string $label): bool=>$label!=='');
        if (count($labels)!==6) continue;
        $columns=diadoc_carrier_workbook_columns($labels,[
            'date'=>['дата'],'vehicle'=>['а/м'],'route'=>['адрес выгрузки'],
            'container'=>['контейнер'],'containerType'=>['тип ктк'],'amount'=>['ставка, руб'],
        ]);
        if (count($columns)!==6) continue;
        if ($header!==null) return null;
        $header=[$offset,$columns];
    }
    if ($header===null || $heading===null || $heading>=$header[0]) return null;
    [$offset,$columns]=$header;
    $sum=0;
    $total=null;
    $allowed=array_flip($columns);
    foreach (array_slice($rows,$offset+1) as $row) {
        $text=array_filter(diadoc_carrier_workbook_header($row),static fn(string $cell): bool=>$cell!=='');
        if (!$text) continue;
        if ($total!==null || array_diff_key($text,$allowed)) return null;
        $amount=diadoc_invoice_register_minor($row[$columns['amount']]??null);
        if ($amount===null || $amount<=0) return null;
        if (count($text)===2 && in_array('итого',$text,true)) {
            $total=$amount;
            continue;
        }
        $container=workspace_carrier_register_container($row[$columns['container']]??'');
        if (!preg_match('/^[A-Z]{4}\d{7}$/D',$container) || diadoc_numbered_workbook_date($row[$columns['date']]??null)===null
            || $sum>PHP_INT_MAX-$amount) return null;
        $sum+=$amount;
    }
    return $total!==null && $sum>0 ? ['declared'=>$total,'items'=>$sum] : null;
}
