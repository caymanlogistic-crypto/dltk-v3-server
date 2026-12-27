<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';

require_once __DIR__.'/WorkspaceDiadocLateInvoiceSupport.php';

const DIADOC_INVOICE_SUPPORT_PDF_BUDGET_NS=6_000_000_000;

function diadoc_invoice_support_entity(array $entity): bool {
    $info=$entity['DocumentInfo']??[];
    return ($entity['EntityType']??null)==='Attachment' && empty($entity['ParentEntityId'])
        && ($info['DocumentDirection']??null)==='Inbound' && empty($info['IsDeleted']) && empty($info['IsTest'])
        && in_array($info['RevocationStatus']??null,[null,'RevocationStatusNone'],true);
}

function diadoc_invoice_support_links(array $entity,string $field,string $message): ?array {
    $links=$entity['DocumentInfo'][$field]??[];
    return is_array($links) ? diadoc_invoice_package_document_ids($links,$message) : null;
}

function diadoc_invoice_support_relation(array $entities,string $invoice,string $support,string $message,string $box): ?string {
    $invoiceLinks=diadoc_invoice_support_document_links($entities[$invoice]['DocumentInfo']??[],$box);
    $supportLinks=diadoc_invoice_support_document_links($entities[$support]['DocumentInfo']??[],$box);
    if (isset($invoiceLinks[$message.'/'.$support]) || isset($supportLinks[$message.'/'.$invoice])) return 'direct';
    $parents=[];
    foreach ([$invoice,$support] as $entity) {
        $initial=diadoc_invoice_support_links($entities[$entity],'InitialDocumentIds',$message);
        if ($initial===null || count($initial)>1) return null;
        $parent=$initial[0]??null;
        if ($parent!==null && (!isset($entities[$parent]) || !diadoc_invoice_support_entity($entities[$parent])
            || !in_array($entity,diadoc_invoice_support_links($entities[$parent],'SubordinateDocumentIds',$message)??[],true))) return null;
        $parents[$entity]=$parent;
    }
    if ($parents[$invoice]===$support || $parents[$support]===$invoice) return 'direct';
    if ($parents[$invoice]!==null && $parents[$invoice]===$parents[$support]) return 'shared';
    if ($parents[$invoice]===null && $parents[$support]===null
        && diadoc_invoice_support_links($entities[$invoice],'SubordinateDocumentIds',$message)===[]
        && diadoc_invoice_support_links($entities[$support],'SubordinateDocumentIds',$message)===[]) return 'unlinked';
    return null;
}

function diadoc_invoice_support_root(array $row,ZipArchive $zip): ?array {
    $members=array_filter(diadoc_invoice_connection_members($row,$zip,DIADOC_PRESENTATION_WORKBOOK_BYTES),
        static fn(array $member): bool=>$member[2]);
    if (count($members)!==1) return null;
    $index=array_key_first($members);
    return [$index,$members[$index]];
}

function diadoc_invoice_support_upd(string $bytes): ?DOMElement {
    $xml=new DOMDocument();
    if ($bytes==='' || !@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype) return null;
    $xp=new DOMXPath($xml);
    $documents=$xp->query('/*[local-name()="Файл"]/*[local-name()="Документ"]'
        .'[(@Функция="СЧФДОП" or @Функция="ДОП") and *[local-name()="СвСчФакт"] and *[local-name()="ТаблСчФакт"]]');
    $document=$documents->item(0);
    return $documents->length===1 && $document instanceof DOMElement ? $document : null;
}

function diadoc_invoice_support_upd_facts(DOMElement $upd): ?array {
    $xp=new DOMXPath($upd->ownerDocument);
    $one=static function(string $path) use ($upd,$xp): ?string {
        $values=$xp->query($path,$upd);
        return $values->length===1 ? trim($values->item(0)->nodeValue) : null;
    };
    $number=$one('./*[local-name()="СвСчФакт"]/@НомерДок');
    $date=$one('./*[local-name()="СвСчФакт"]/@ДатаДок');
    $total=diadoc_invoice_register_minor($one('./*[local-name()="ТаблСчФакт"]/*[local-name()="ВсегоОпл"]/@СтТовУчНалВсего'));
    $currency=$one('.//*[local-name()="ДенИзм"]/@КодОКВ');
    $seller=$one('.//*[local-name()="СвПрод"]//@*[local-name()="ИННЮЛ" or local-name()="ИННФЛ"]');
    $buyer=$one('.//*[local-name()="СвПокуп"]//@*[local-name()="ИННЮЛ" or local-name()="ИННФЛ"]');
    if (!$number || !$date || !diadoc_transport_numeric_date($date) || $total===null || $currency!=='643'
        || !$seller || !$buyer) return null;
    $positions=$xp->query('./*[local-name()="ТаблСчФакт"]/*[local-name()="СведТов"]',$upd);
    if (!$positions->length || $positions->length>DIADOC_PRESENTATION_ROW_LIMIT) return null;
    $sum=0; $names=[];
    foreach ($positions as $position) {
        $money=diadoc_invoice_register_minor($position->getAttribute('СтТовУчНал'));
        if ($money===null) return null;
        $sum+=$money;
        $names[]=$position->getAttribute('НаимТов');
    }
    return $sum===$total ? ['number'=>$number,'date'=>diadoc_transport_numeric_date($date),'seller'=>$seller,
        'buyer'=>$buyer,'total'=>$total,'description'=>implode("\n",$names)] : null;
}

function diadoc_invoice_support_pdf_upd_facts(string $text): ?array {
    $number=DIADOC_INVOICE_REFERENCE;
    $money='(?:\d{1,9}|\d{1,3}(?:\h\d{3}){1,2})[,.]\d{2}';
    if (substr_count($text,"\f")>1 || preg_match_all('~^\h*Всего\h+к\h+оплате\b~imu',$text)!==1
        || preg_match_all('~^\h*Универсальный\h+Сч[её]т-фактура\h+№\h*'.$number.'\h*(?:г\.)?\h*\(1\)~imu',
        $text,$headings,PREG_SET_ORDER)!==1
        || preg_match_all('~^\h*Документ\h+об\h+отгрузке\h+Универсальный\h+передаточный\h+документ,\h*№\h*'.$number.'\h*\(5а\)~imu',
            $text,$shipment,PREG_SET_ORDER)!==1
        || preg_match_all('~^\h*Статус\h*:\h*(\d+)(?=\h|$)~imu',$text,$statuses)!==1
        || $statuses[1][0]!=='2'
        || preg_match_all('~Валюта:\h*наименование,\h*код\h+Российский\h+рубль,\h*643\h*\(7\)~iu',$text)!==1
        || preg_match_all('~^\h*ИНН/КПП\h+продавца:\h*(\d{10}|\d{12})(?:/\d{9})?\h+\(2б\)\h+'
            .'ИНН/КПП\h+покупателя:\h*(\d{10}|\d{12})(?:/\d{9})?\h+\(6б\)~imu',$text,$parties,PREG_SET_ORDER)!==1
        || preg_match_all('~^\h*Всего\h+к\h+оплате\h*\(9\)\h+('.$money.')\h+[ХX]\h+--\h+('.$money.')\h*$~imu',
            $text,$totals,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)!==1) return null;
    $reference=$headings[0];
    $date=diadoc_invoice_reference_date($reference);
    if ($date===null || $date!==diadoc_invoice_reference_date($shipment[0])
        || mb_strtoupper($reference['number'])!==mb_strtoupper($shipment[0]['number'])) return null;
    $total=diadoc_invoice_register_minor($totals[0][1][0]);
    $body=substr($text,0,$totals[0][0][1]);
    if ($total===null || $total<=0 || diadoc_invoice_register_minor($totals[0][2][0])!==$total
        || preg_match_all('~^\h*[\d-]+\h{2,}\d{1,3}\h+\p{L}~mu',$body)!==1
        || preg_match_all('~^(?<prefix>\h*[\d-]+\h{2,}1\h+)(?<label>\p{L}[^\n]*?)\h{3,}--\h{2,}[^\n]*?'
            .'\h{2,}(?<price>'.$money.')\h{2,}(?<net>'.$money.')\h{2,}без\h+--\h{2,}--'
            .'\h{2,}(?<gross>'.$money.')[^\n]*$~imu',$body,$items,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)!==1) return null;
    $item=$items[0];
    foreach (['price','net','gross'] as $field) {
        if (diadoc_invoice_register_minor($item[$field][0])!==$total) return null;
    }
    $offset=mb_strlen($item['prefix'][0]);
    $width=mb_strlen($item['label'][0])+3;
    $description=[trim($item['label'][0])];
    $continuation=substr($body,$item[0][1]+strlen($item[0][0]));
    foreach (preg_split('/\R/u',ltrim($continuation,"\r\n"))?:[] as $line) {
        $piece=trim(mb_substr($line,$offset,$width));
        if ($piece==='') break;
        $description[]=$piece;
    }
    $description=implode(' ',$description);
    $lines=preg_match('~\h{3,}--\h+796\h+шт\.?\h+1(?:[.,]0{1,3})?\h{2,}'.$money.'~iu',$item[0][0])
        ? [['text'=>$description,'grossMinor'=>$total,'netMinor'=>$total,'vatMinor'=>0,'vatRate'=>'none','quantity'=>1.0]] : [];
    return ['number'=>mb_strtoupper($reference['number']),'date'=>$date,'seller'=>$parties[0][1],
        'buyer'=>$parties[0][2],'total'=>$total,'function'=>'ДОП','description'=>$description,'accountingLines'=>$lines];
}

function diadoc_invoice_support_pdf_holder(string $text,string $inn): ?array {
    $text=preg_replace('/\R/u',"\n",$text)??'';
    $facts=terminal_invoice_pdf_parties($text,$inn);
    $references=diadoc_invoice_printed_references($text);
    if ($facts===null || count($references)!==1 || diadoc_rate_currency_text($text)===false) return null;
    $reference=reset($references);
    return ['number'=>$reference['number'],'date'=>$reference['date'],'seller'=>$inn,'buyer'=>$facts['buyerInn'],
        'total'=>$facts['totalMinor'],'description'=>$text];
}

function diadoc_invoice_support_multipage_holder(string $text,string $inn): ?array {
    [$first,$continuation]=explode("\f",$text,2)+[1=>''];
    $buyer='^\h*(?:покупатель|заказчик)\b';
    if (trim($continuation)==='' || substr_count($text,"\f")>10
        || count(diadoc_invoice_printed_references($first))!==1 || diadoc_invoice_payable_total($first)!==null
        || diadoc_original_invoice_text($first)['sellers']!==[$inn]
        || preg_match_all('~'.$buyer.'~imu',$first)!==1
        || preg_match_all('~'.$buyer.'[^\r\n]*?\bИНН\h*[:№]?\h*(\d{10}|\d{12})(?!\d)~imu',$first,$buyers)!==1
        || preg_match('~(?:^|\R|\h{2,})\h*(?:'.DIADOC_ORIGINAL_NEXT_PARTY.'\b|ИНН\b'
            .'|сч[её]т\h*(?:на\h+оплату\h*)?№)~iu',$continuation)) return null;
    $holder=diadoc_invoice_support_pdf_holder($text,$inn);
    return ($holder['buyer']??null)===$buyers[1][0] ? $holder : null;
}

function diadoc_invoice_support_holder(array $row,ZipArchive $zip,int $deadline): ?array {
    $inn=$row['seller_inn']??null;
    if ($inn===null || !empty($row['seller_conflict'])) return null;
    $root=diadoc_invoice_support_root($row,$zip);
    if ($root===null || $root[1][0]>DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT) return null;
    $bytes=DiadocPdfIndex::member($zip,$root[0]);
    if ($bytes===false) return null;
    require_once __DIR__.'/WorkspaceTerminalInvoiceServiceRecognition.php';
    if (diadoc_invoice_is_pdf($bytes)) {
        $source=diadoc_register_pdf_text($bytes,'-raw',1,$deadline);
        $holder=diadoc_invoice_support_pdf_holder($source,$inn);
        if ($holder!==null) return $holder;
        // Parties and the invoice reference must be present on the first page. A long
        // item table can move the printed payable total to a following page.
        if (count(diadoc_invoice_printed_references($source))!==1
            || diadoc_rate_currency_text($source)===false || diadoc_invoice_payable_total($source)!==null
            || hrtime(true)>=$deadline) return null;
        $source=diadoc_register_pdf_text($bytes,'-raw',11,$deadline);
        return diadoc_invoice_support_multipage_holder($source,$inn);
    } elseif (is_string($bytes) && strtolower(pathinfo($root[1][1],PATHINFO_EXTENSION))==='xml') {
        $facts=terminal_invoice_recognition_xml($bytes,$inn);
        $reference=diadoc_invoice_document_reference($row);
        if ($facts===null || $reference===null) return null;
        $source=implode("\n",array_column($facts['items'],'service'));
    } else return null;
    return ['number'=>$reference['number'],'date'=>$reference['date'],'seller'=>$inn,'buyer'=>$facts['buyerInn'],
        'total'=>$facts['totalMinor'],'description'=>$source];
}

function diadoc_invoice_support_act_facts(string|DiadocPdfReading $bytes,string $extension,int $deadline): ?array {
    if ($extension==='pdf' && diadoc_invoice_is_pdf($bytes)) {
        $text=diadoc_register_pdf_text($bytes,'-raw',1,$deadline);
    } elseif (is_string($bytes) && ($extension==='xlsx' || $extension==='xls')) {
        $trimmed=false;
        $book=$extension==='xlsx' ? diadoc_invoice_presentation_xlsx($bytes,$trimmed)
            : (($workbook=diadoc_invoice_presentation_workbook_stream($bytes))===null
                ? [] : diadoc_invoice_presentation_xls($workbook,$trimmed));
        $book=array_values(array_filter($book,static fn(array $sheet): bool=>!empty($sheet['rows'])));
        if ($trimmed || count($book)!==1) return null;
        $text=implode("\n",array_map(static fn(array $row): string=>implode(' ',array_filter($row,
            static fn(string $cell): bool=>trim($cell)!=='')),$book[0]['rows']));
    } else return null;
    return diadoc_invoice_support_act_text_facts($text);
}

function diadoc_invoice_support_act_text_facts(string $text): ?array {
    if (diadoc_rate_currency_text($text)===false) return null;
    $heading='~^\h*акт(?:\h+(?:об\h+оказании\h+услуг|выполненных\h+работ))?\h*№\h*'.DIADOC_INVOICE_REFERENCE.'~imu';
    if (preg_match_all($heading,$text,$headings,PREG_SET_ORDER)!==1) return null;
    $parties=[];
    foreach (['seller'=>'исполнитель','buyer'=>'заказчик'] as $side=>$label) {
        if (preg_match('~^\h*'.$label.'\h*:\s*[^\r\n]{1,250}?\bИНН\h*[:№]?\h*(\d{10}|\d{12})(?!\d)~imu',$text,$party)!==1) return null;
        $parties[$side]=$party[1];
    }
    if (preg_match_all('~^\h*(?:итого|всего\h+к\h+оплате)\h*:\h*([\d\h]+[.,]\d{2})\h*(?:руб\.?)?\h*\r?$~imu',$text,$totals)<1) return null;
    $amounts=array_unique(array_map('diadoc_invoice_register_minor',$totals[1]));
    return count($amounts)===1 && ($total=reset($amounts))!==null
        ? $parties+['number'=>mb_strtoupper($headings[0]['number']),'date'=>diadoc_invoice_reference_date($headings[0]),'total'=>$total] : null;
}

function diadoc_invoice_support_formal_act(string $bytes,array $info,array $holder): ?array {
    if ($bytes==='' || strlen($bytes)>DIADOC_PRESENTATION_XML_BYTES) return null;
    $xml=new DOMDocument();
    if (!@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype || !$xml->documentElement
        || diadoc_rate_currency_xml($xml->documentElement)===false) return null;
    $number=trim((string)($info['DocumentNumber']??''));
    $date=diadoc_transport_numeric_date((string)($info['DocumentDate']??''));
    if ($number==='' || $date===null || !in_array($holder['seller'],diadoc_original_invoice_metadata_sellers($info),true)
        || diadoc_invoice_metadata_total($info)!==$holder['total']) return null;
    $xp=new DOMXPath($xml);
    $ids=array_map(static fn(DOMNode $node): string=>$node->nodeValue,
        iterator_to_array($xp->query('//@*[local-name()="ИННЮЛ" or local-name()="ИННФЛ" or local-name()="ИНН"]')));
    if (!in_array($holder['seller'],$ids,true) || !in_array($holder['buyer'],$ids,true)) return null;
    return ['number'=>mb_strtoupper($number),'date'=>$date,'seller'=>$holder['seller'],'buyer'=>$holder['buyer'],'total'=>$holder['total']];
}

function diadoc_invoice_support_register_copy_name(string $name): bool {
    return preg_match('~^копия\h+реестр\b.*\.xlsx?$~iuD',$name)===1;
}

function diadoc_invoice_support_single_bill(array $entities,string $invoice,array $support): bool {
    foreach ($entities as $id=>$entity) {
        if ($id===$invoice || isset($support[$id]) || !diadoc_invoice_support_entity($entity)) continue;
        $type=$entity['AttachmentType']??null;
        if (in_array($type,['ProformaInvoice','XmlProformaInvoice'],true)) return false;
        if ($type!=='Nonformalized') continue;
        $name=(string)($entity['FileName']??'');
        if (mb_strtolower($name)==='card.xml' || diadoc_invoice_register_attachment_name($name)
            || diadoc_invoice_support_register_copy_name($name)) continue;
        return false;
    }
    return true;
}

function diadoc_invoice_support_entities(array $row,ZipArchive $zip): array {
    $json=$zip->getFromName('diadoc-message.json',2_000_000);
    $manifest=is_string($json) ? json_decode($json,true) : null;
    $message=$row['message_id']; $invoice=$row['entity_id'];
    $partner=integration_diadoc_id($row['partner']??null);
    if (!empty($row['revoked']) || !empty($row['archive_pending']) || !is_array($manifest)
        || $partner===null
        || integration_diadoc_id($manifest['MessageId']??null)!==$message
        || integration_diadoc_id($manifest['ToBoxId']??null)!==$row['box_id']
        || integration_diadoc_id($manifest['FromBoxId']??null)!==$partner) return [];
    $entities=[];
    foreach ($manifest['Entities']??[] as $entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        if ($id===null || isset($entities[$id])) return [];
        $entities[$id]=$entity;
    }
    return isset($entities[$invoice]) && diadoc_invoice_support_entity($entities[$invoice]) ? $entities : [];
}

function diadoc_invoice_support_kind_from_metadata(mixed $type,mixed $title): ?string {
    if ($type==='UniversalTransferDocument' || ($type==='Nonformalized'
        && preg_match('~^\\h*УПД\\h*(?:\\(статус\\h*2\\)\\h*)?№~iu',(string)$title))) return 'upd';
    if (in_array($type,['AcceptanceCertificate','XmlAcceptanceCertificate'],true) || ($type==='Nonformalized'
        && preg_match('~^\\h*акт\\h+(?:№|об\\h+оказании\\h+услуг\\b|выполненных\\h+работ\\b)~iu',(string)$title))) return 'act';
    return null;
}

function diadoc_invoice_support_metadata_kind(mixed $type,mixed $title,mixed $filename): ?string {
    $titleKind=diadoc_invoice_support_kind_from_metadata($type,$title);
    $fileKind=diadoc_invoice_support_kind_from_metadata($type,$filename);
    if ($type==='Nonformalized') {
        if ($titleKind===null && diadoc_invoice_register_attachment_name((string)$title)) $titleKind='register';
        if ($fileKind===null && diadoc_invoice_register_attachment_name((string)$filename)) $fileKind='register';
    }
    return $titleKind!==null && $fileKind!==null && $titleKind!==$fileKind ? 'unknown' : ($titleKind??$fileKind);
}

function diadoc_invoice_support_known_nonclosing(mixed $type,mixed $title,mixed $filename): bool {
    if ($type!=='Nonformalized') {
        return in_array($type,['ProformaInvoice','XmlProformaInvoice','PowerOfAttorney','TransportWaybill',
            'XmlTransportWaybill','Receipt','InvoiceReceipt'],true);
    }
    foreach ([$title,$filename] as $hint) {
        if (is_string($hint) && preg_match('~^\h*(?:сч[её]т\h+на\h+оплату|доверенность|машиночитаемая\h+доверенность'
            .'|транспортная\h+накладная|товарно-транспортная\h+накладная|плат[её]жное\h+поручение'
            .'|акт\h+сверки|уведомление\h+о\h+получении|извещение\h+о\h+получении)(?=[.\h_№-]|$)~iu',$hint)) return true;
    }
    return false;
}

function diadoc_invoice_support_kind(array $entity): ?string {
    if (!diadoc_invoice_support_entity($entity)) return null;
    return diadoc_invoice_support_metadata_kind($entity['AttachmentType']??null,
        $entity['DocumentInfo']['Title']??null,$entity['FileName']??null);
}

function diadoc_invoice_support_verified_file(array $holder,array $child,array $entity,string $kind,
    string $relation,ZipArchive $zip,int $deadline): ?array {
    $root=diadoc_invoice_support_root($child,$zip);
    if ($root===null) return null;
    [$index,$member]=$root;
    $bytes=DiadocPdfIndex::member($zip,$index);
    if ($bytes===false) return null;
    if ($kind==='upd') {
        $pdf=$entity['AttachmentType']==='Nonformalized';
        if ($pdf) {
            if (!diadoc_invoice_is_pdf($bytes) || $member[0]>DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT) return null;
            $facts=diadoc_invoice_support_pdf_upd_facts(diadoc_register_pdf_text($bytes,'-layout',2,$deadline));
            $preview=['format'=>'PDF','mime'=>'application/pdf'];
        } else {
            if (!is_string($bytes) || $member[0]>DIADOC_PRESENTATION_XML_BYTES) return null;
            $upd=diadoc_invoice_support_upd($bytes);
            $facts=$upd===null ? null : diadoc_invoice_support_upd_facts($upd);
            $preview=['format'=>'XML','mime'=>null,'upd'=>$upd];
        }
        if ($facts===null) return null;
        if ($relation==='unlinked' || $pdf) {
            $register=diadoc_package_invoice_register_reference($holder['description']);
            $supportRegister=diadoc_package_invoice_register_reference($facts['description']);
            $sameRegister=isset($register['number']) && $register===$supportRegister;
            $containers=diadoc_carrier_invoice_position_containers($holder['description']);
            $supportContainers=diadoc_carrier_invoice_position_containers($facts['description']);
            sort($containers,SORT_STRING);
            sort($supportContainers,SORT_STRING);
            $sameScope=($register!==null && $register===$supportRegister) || ($containers && $containers===$supportContainers);
            if ($holder['date']!==$facts['date'] || (!$sameRegister
                && (!$sameScope || mb_strtoupper($facts['number'])!==mb_strtoupper($holder['number'])))) return null;
            if ($pdf && $register!==null && $register!==$supportRegister) return null;
        }
    } else {
        $preview=diadoc_invoice_presentation_kind($zip,$index,$member);
        if ($preview!==null && in_array($preview['format'],['PDF','XLSX','XLS'],true)) {
            $facts=diadoc_invoice_support_act_facts($bytes,strtolower(pathinfo($member[1],PATHINFO_EXTENSION)),$deadline);
            if ($facts===null || $holder['number']!==$facts['number'] || $holder['date']!==$facts['date']) return null;
        } elseif (is_string($bytes) && $relation==='direct' && in_array($entity['AttachmentType'],['AcceptanceCertificate','XmlAcceptanceCertificate'],true)
            && ($facts=diadoc_invoice_support_formal_act($bytes,$entity['DocumentInfo'],$holder))!==null) {
            $preview=['format'=>'XML','mime'=>null,'supportSummary'=>['Дата акта'=>$facts['date'],
                'ИНН исполнителя'=>$facts['seller'],'ИНН заказчика'=>$facts['buyer']]];
        } else return null;
    }
    if ($holder['seller']!==$facts['seller'] || $holder['buyer']!==$facts['buyer'] || $holder['total']!==$facts['total']) return null;
    $name=($kind==='upd' ? 'УПД' : 'Акт').' №'.mb_substr($facts['number'],0,80);
    return ['index'=>$index,'name'=>$name,'kind'=>$kind,'row'=>$child,'member'=>$member,'preview'=>['title'=>$name]+$preview,
        'closing'=>['kind'=>$kind,'function'=>$facts['function']??($preview['upd']??null)?->getAttribute('Функция'),
            'identity'=>diadoc_invoice_content_digest($bytes),
            'locator'=>['member'=>$zip->getNameIndex($index),'name'=>$member[1]]
                +array_intersect_key($child,array_fill_keys(['box_id','message_id','archive_version'],true)),
            'transport'=>['document_type'=>(string)$entity['AttachmentType']]
                +array_intersect_key($child,array_fill_keys(['box_id','message_id','entity_id','archive_version'],true))]+$facts];
}

function diadoc_invoice_support_candidates(
    array $row,ZipArchive $zip,?array &$expected=null,bool $onlyExpected=false,?array &$holder=null,array $previous=[],
    ?int $deadline=null
): array {
    $entities=diadoc_invoice_support_entities($row,$zip);
    $message=$row['message_id']; $invoice=$row['entity_id'];
    $support=[];
    $kinds=[];
    foreach ($entities as $id=>$entity) {
        if ($invoice===$id) continue;
        $kind=diadoc_invoice_support_kind($entity);
        if ($kind!==null) $kinds[$id]=$kind;
        if (in_array($kind,['act','upd'],true)) $support[$id]=$kind;
    }
    if ($expected!==null) foreach ($entities as $id=>$entity) {
        if ($id===$invoice) continue;
        $type=$entity['AttachmentType']??null;
        $register=$type==='Nonformalized' && (diadoc_invoice_register_attachment_name((string)($entity['FileName']??''))
            || diadoc_invoice_register_attachment_name((string)($entity['DocumentInfo']['Title']??'')));
        if ($register && integration_diadoc_id($entity['ParentEntityId']??null)===$invoice) {
            $expected[$row['box_id'].'/'.$message.'/'.$id]='register';
            continue;
        }
        if (!diadoc_invoice_support_entity($entity)) continue;
        $kind=$kinds[$id]??null;
        $relation=diadoc_invoice_support_relation($entities,$invoice,$id,$message,$row['box_id']);
        if ($relation==='direct' && $kind===null && $type==='Nonformalized'
            && !diadoc_invoice_support_known_nonclosing($type,$entity['DocumentInfo']['Title']??null,$entity['FileName']??null)) {
            $kind='unknown';
        }
        if ($kind!==null && ($relation==='direct'
            || ($relation==='shared' && diadoc_invoice_support_single_bill($entities,$invoice,$support+[$id=>true])))) {
            $expected[$row['box_id'].'/'.$message.'/'.$id]=$kind;
        }
    }
    if ($onlyExpected) return [];
    $deadline??=hrtime(true)+DIADOC_INVOICE_SUPPORT_PDF_BUDGET_NS;
    if (hrtime(true)>=$deadline) return [];
    $holder=diadoc_invoice_support_holder($row,$zip,$deadline);
    if ($holder===null || count($support)>DIADOC_INCOMING_INVOICE_RELATION_LIMIT) return [];
    $counts=array_count_values($support);
    $files=[];
    foreach ($support as $id=>$kind) {
        if (hrtime(true)>=$deadline) break;
        if (isset($previous[$row['box_id'].'/'.$message.'/'.$id])) continue;
        $relation=diadoc_invoice_support_relation($entities,$invoice,$id,$message,$row['box_id']);
        if ($relation===null || (($relation==='unlinked' || ($relation==='shared' && $kind==='upd')) && ($counts[$kind]!==1
            || !diadoc_invoice_support_single_bill($entities,$invoice,$support)))) continue;
        $file=diadoc_invoice_support_verified_file($holder,['entity_id'=>$id]+$row,$entities[$id],$kind,$relation,$zip,$deadline);
        if ($file!==null) $files[$file['index']]=$file;
    }
    return $files;
}

function diadoc_invoice_support_query(array $row,string $bucket,int $index): array {
    return ['tab'=>$bucket,($bucket==='terminals'?'id':'document')=>(int)$row['id'],
        'support'=>$index,'version'=>$row['archive_version']];
}

function diadoc_invoice_support_pending_register_name(array $register): string {
    return 'Реестр №'.$register['number'].' (требует уточнения)';
}

function diadoc_invoice_support_preview(array $row,string $bucket,int $index,string $name,string $format): array {
    return ['name'=>$name,'original'=>false,'format'=>$format,
        'previewUrl'=>app_url_path('/api/diadoc-invoices?'.http_build_query(diadoc_invoice_support_query($row,$bucket,$index)))];
}

function diadoc_invoice_support_previews(array $row,string $bucket): array {
    $previews=[];
    foreach (diadoc_invoice_support_files($row) as $file) {
        $preview=diadoc_invoice_support_preview($row,$bucket,$file['index'],$file['name'],$file['preview']['format']);
        $preview['kind']=$file['kind'];
        if (isset($file['decisionDocument'])) {
            $query=diadoc_invoice_late_support_query($row,$bucket,$file['decisionDocument']);
            $preview['previewUrl']=app_url_path('/api/diadoc-invoices?'.http_build_query($query));
        } elseif (isset($file['relatedDocument'])) {
            $query=diadoc_invoice_support_query($row,$bucket,$file['index'])+[
                'supportDocument'=>$file['relatedDocument'],'supportVersion'=>$file['row']['archive_version']];
            $preview['previewUrl']=app_url_path('/api/diadoc-invoices?'.http_build_query($query));
        }
        $preview['relatedVersion']=diadoc_invoice_support_file_version($file);
        $previews[]=$preview;
    }
    return $previews;
}

function diadoc_invoice_register_review_link_snapshot(?string $payload,array $entity,string $box): bool {
    $current=json_decode($payload??'',true);
    if (!is_array($current)) return false;
    foreach (DIADOC_INCOMING_INVOICE_RELATION_FIELDS as $field=>$_index) {
        $links=$current[$field]??[];
        $archived=$entity['DocumentInfo'][$field]??[];
        if (!is_array($links) || !is_array($archived)) return false;
        $currentIds=diadoc_invoice_support_document_links([$field=>$links],$box);
        $archivedIds=diadoc_invoice_support_document_links([$field=>$archived],$box);
        if (count($currentIds)!==count($links) || count($archivedIds)!==count($archived)
            || array_diff_key($currentIds,$archivedIds) || array_diff_key($archivedIds,$currentIds)) return false;
    }
    return true;
}

function diadoc_invoice_register_review_files(array $row,ZipArchive $zip): array {
    if (!empty($row['review_revoked'])) return [];
    $entities=diadoc_invoice_support_entities($row,$zip);
    if (!$entities) return [];
    $package=diadoc_package_register_candidates($row,forReview:true);
    if ($package['bills']!==1 || $package['pending']
        || !diadoc_invoice_register_review_link_snapshot($package['invoicePayload']??null,$entities[$row['entity_id']],$row['box_id'])) return [];
    $files=[];
    foreach ($package['registers'] as $candidate) {
        $id=$candidate['entity_id'];
        $entity=$entities[$id]??null;
        if ($candidate['partner']!==$row['partner'] || $entity===null || !diadoc_invoice_support_entity($entity)
            || ($entity['AttachmentType']??null)!=='Nonformalized'
            || !diadoc_invoice_register_review_link_snapshot($candidate['payload'],$entity,$row['box_id'])) continue;
        $relation=diadoc_invoice_support_relation($entities,$row['entity_id'],$id,$row['message_id'],$row['box_id']);
        if ($relation===null || ($relation==='unlinked' && ($entity['DocumentInfo']['LinkedDocumentIds']??[])!==[])) continue;
        $root=diadoc_invoice_support_root($candidate,$zip);
        if ($root===null) continue;
        [$index,$member]=$root;
        $preview=diadoc_invoice_presentation_kind($zip,$index,$member);
        if ($preview===null || !in_array($preview['format'],['PDF','XLS','XLSX'],true)) continue;
        $files[$index]=['row'=>$candidate,'name'=>'Реестр на проверке · '.$member[1],'preview'=>$preview,'member'=>$member];
    }
    return $files;
}

function diadoc_invoice_register_review(array $row,string $bucket): ?array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return null;
    try { $files=diadoc_invoice_register_review_files($row,$zip); }
    finally { $zip->close(); }
    if (!$files) return null;
    $message=count($files)>1
        ? 'Найдено несколько реестров. Сверьте номер, даты и итог каждого файла.'
        : (diadoc_invoice_support_register_copy_name(reset($files)['member'][1])
            ? 'В сообщении есть копия реестра. Сверьте её с действующей версией поставщика.'
            : 'Связь реестра со счётом ждёт подтверждения. Сверьте номер, даты и итог.');
    $previews=[];
    foreach ($files as $index=>$file) {
        $preview=diadoc_invoice_support_preview($row,$bucket,$index,$file['name'],$file['preview']['format']);
        $preview['previewUrl'].='&registerReview=1';
        $previews[]=$preview;
    }
    return ['message'=>$message,'previews'=>$previews];
}

function diadoc_invoice_support_files(array $row,?int $deadline=null): array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return [];
    try {
        $expected=[];
        $holder=null;
        $files=diadoc_invoice_support_candidates($row,$zip,holder:$holder,deadline:$deadline);
        $invoiceInfo=diadoc_invoice_support_entities($row,$zip)[$row['entity_id']]['DocumentInfo']??[];
        $files+=diadoc_invoice_late_support_candidates($row,$invoiceInfo,$holder,$expected,
            $deadline??(hrtime(true)+DIADOC_INVOICE_SUPPORT_PDF_BUDGET_NS),findByRegister:!$files);
    } finally { $zip->close(); }
    return $deadline===null && diadoc_incoming_invoice_updated_rules()
        ? $files+diadoc_invoice_decision_support_files($row,$files) : $files;
}

function diadoc_invoice_support_file_version(array $file): ?string {
    if (isset($file['decisionDocument'])) {
        $transport=$file['decisionDocument']['transport'];
        return $transport['message_id'].':'.$transport['entity_id'].':'.$transport['archive_version'];
    }
    return isset($file['relatedDocument']) ? $file['relatedDocument'].':'.$file['row']['archive_version'] : null;
}

function diadoc_invoice_decision_support_files(array $row,array $existing): array {
    $known=[];
    foreach ($existing as $file) {
        $transport=$file['row'];
        $known[$transport['message_id'].':'.$transport['entity_id']]=true;
    }
    $files=[];
    foreach (diadoc_invoice_late_support_documents($row) as $entity=>$document) {
        $transport=$document['transport'];
        $key=$transport['message_id'].':'.$entity;
        if (isset($known[$key])) continue;
        $version=diadoc_invoice_late_support_current_version($transport);
        if ($version===null) continue;
        try {
            [$closing,$index,$preview]=diadoc_invoice_late_support_file($row,$entity,$row['archive_version'],$version,$document);
        } catch (ApiError) { continue; }
        $files['decision:'.$key]=['index'=>$index,'name'=>diadoc_invoice_late_support_title($closing),
            'kind'=>$closing['kind'],'row'=>$closing['transport'],'preview'=>$preview,'decisionDocument'=>$closing];
    }
    return $files;
}

function diadoc_invoice_support_revision(array $versions): ?string {
    $versions=array_values(array_filter($versions,'is_string'));
    sort($versions,SORT_STRING);
    return $versions ? hash('sha256',implode("\n",$versions)) : null;
}

function diadoc_invoice_support_send(array $row,string $bucket,int $index,?string $version,bool $download,
    ?int $supportDocument=null,?string $supportVersion=null,bool $registerReview=false): never {
    if (!is_string($row['archive_version']) || $version===null || !hash_equals($row['archive_version'],$version)) {
        throw new ApiError('archive_changed','Архив обновился. Откройте карточку заново.',409);
    }
    $query=diadoc_invoice_support_query($row,$bucket,$index);
    if ($supportDocument!==null) {
        $file=diadoc_invoice_support_files($row)['late:'.$supportDocument]??null;
        if ($file===null) throw new ApiError('not_found','Документ в комплекте счёта не найден.',404);
        if ($supportVersion!==$file['row']['archive_version'] || $index!==$file['index']) {
            throw new ApiError('archive_changed','Архив приложения обновился. Откройте карточку заново.',409);
        }
        $query+=['supportDocument'=>$supportDocument,'supportVersion'=>$supportVersion];
        $url=app_url_path('/api/diadoc-invoices?'.http_build_query($query+['download'=>1]));
        if (!$download) diadoc_invoice_presentation_send($file['row'],$bucket,$index,$supportVersion,$url,$file['preview']);
        $childZip=diadoc_invoice_connection_open_archive($file['row']);
        if ($childZip===null) throw new ApiError('not_found','Архив приложения недоступен.',404);
        try {
            $stream=$childZip->getStreamIndex($index);
            if (!is_resource($stream)) throw new ApiError('not_found','Файл для скачивания не найден.',404);
            [$size,$filename]=$file['member'];
            if ($file['preview']['format']==='XML') $filename=$file['name'].'.xml';
            diadoc_invoice_connection_attachment($stream,$filename,$size);
        } finally { $childZip->close(); }
        exit;
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    try {
        if ($registerReview) {
            $query['registerReview']=1;
            $file=diadoc_invoice_register_review_files($row,$zip)[$index]??null;
        } else {
            $file=diadoc_invoice_support_candidates($row,$zip)[$index]??null;
        }
        if (!$registerReview && $file===null && $bucket==='carriers' && ($row['seller_inn']??null)===DIADOC_PROMTEH_SELLER_INN
            && ($reference=diadoc_rate_reference($row))!==null) {
            $difference=diadoc_promteh_register_difference($row,$zip,$reference,diadoc_invoice_register_meta_total($row),
                hrtime(true)+3_000_000_000);
            $register=$difference['register']??null;
            if (($register['index']??null)===$index) {
                $name=diadoc_invoice_support_pending_register_name($register);
                $file=['name'=>$name,'row'=>['entity_id'=>$register['entityId']]+$row,'member'=>$register['member'],
                    'preview'=>['title'=>$name,'format'=>'XLSX','mime'=>null]];
            }
        }
        if ($file===null) throw new ApiError('not_found','Документ в комплекте счёта не найден.',404);
        if ($download) {
            $stream=$zip->getStreamIndex($index);
            if (!is_resource($stream)) throw new ApiError('not_found','Файл для скачивания не найден.',404);
            [$size,$filename]=$file['member'];
            if ($file['preview']['format']==='XML') $filename=$file['name'].'.xml';
            diadoc_invoice_connection_attachment($stream,$filename,$size);
        }
    } finally { $zip->close(); }
    if ($download) exit;
    $url=app_url_path('/api/diadoc-invoices?'.http_build_query($query+['download'=>1]));
    diadoc_invoice_presentation_send($file['row'],$bucket,$index,$version,$url,$file['preview']);
}

function diadoc_incoming_invoice_signature_label(string $source,string $state,?array $package=null): ?string {
    return $source==='diadoc' ? match ($state) {
        'prepare_pending'=>'Ожидает отправки на подписание',
        'approved'=>!empty($package['primarySignaturePending']) ? 'Ожидает основной подписи УПД в Диадоке' : 'На подписании',
        'accepted'=>'Подписан',
        default=>null,
    } : null;
}

function diadoc_invoice_late_support_documents(array $row): array {
    $record=diadoc_invoice_workflow_record($row);
    $package=json_decode($record['decision_package']??'null',true);
    $closings=[];
    foreach ($package['closings']??[] as $closing) {
        // Reference-based matches are served through fresh support discovery.
        if (!empty($closing['registerReferenceProof'])) continue;
        $transport=$closing['transport']??null;
        $locator=$closing['locator']??null;
        if (!is_array($transport) || !is_array($locator) || $transport['box_id']!==$row['box_id']
            || $transport['message_id']===$row['message_id']) continue;
        $closings[$transport['entity_id']]=$closing;
    }
    return $closings;
}

function diadoc_invoice_late_support_query(array $row,string $bucket,array $document): array {
    $transport=$document['transport'];
    return ['tab'=>$bucket,($bucket==='terminals' ? 'id' : 'document')=>(int)$row['id'],'closing'=>$transport['entity_id'],
        'version'=>$row['archive_version'],'closingVersion'=>$transport['archive_version']];
}

function diadoc_invoice_late_support_title(array $document): string {
    return ($document['kind']==='upd' ? 'УПД' : 'Акт').' №'.mb_substr($document['number'],0,80);
}

function diadoc_invoice_late_support_previews(array $row,string $bucket): array {
    $previews=[];
    foreach (diadoc_invoice_late_support_documents($row) as $document) {
        $current=diadoc_invoice_late_support_current_version($document['transport']);
        if ($current===null) continue;
        $document['transport']['archive_version']=$current;
        $format=strtoupper(pathinfo($document['locator']['name'],PATHINFO_EXTENSION));
        if (!in_array($format,['PDF','XML','XLS','XLSX'],true)) continue;
        $previews[]=['name'=>diadoc_invoice_late_support_title($document),'original'=>false,'format'=>$format,
            'previewUrl'=>app_url_path('/api/diadoc-invoices?'.http_build_query(diadoc_invoice_late_support_query($row,$bucket,$document)))];
    }
    return $previews;
}

function diadoc_invoice_late_support_current_version(array $transport): ?string {
    $version=wquery("SELECT m.archive_version FROM diadoc_messages m JOIN diadoc_documents d USING (box_id,message_id)
        WHERE d.box_id=? AND d.message_id=? AND d.entity_id=? AND m.pending=FALSE
            AND d.document_direction='Inbound' AND d.document_type=?
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')",
        [$transport['box_id'],$transport['message_id'],$transport['entity_id'],$transport['document_type']])->fetchColumn();
    return is_string($version) && preg_match('/^[a-f0-9]{64}$/D',$version) ? $version : null;
}

function diadoc_invoice_late_support_file(
    array $row,string $entity,string $invoiceVersion,string $closingVersion,?array $closing=null
): array {
    if (!is_string($row['archive_version']) || !hash_equals($row['archive_version'],$invoiceVersion)) {
        throw new ApiError('archive_changed','Архив счёта обновился. Откройте карточку заново.',409);
    }
    $closing??=diadoc_invoice_late_support_documents($row)[$entity]??null;
    if ($closing===null) throw new ApiError('not_found','Закрывающий документ не найден в этом счёте.',404);
    $transport=$closing['transport'];
    $current=diadoc_invoice_late_support_current_version($transport);
    if ($current===null || !hash_equals($current,$closingVersion)) {
        throw new ApiError('archive_changed','Архив закрывающего документа обновился. Откройте карточку заново.',409);
    }
    $pinnedVersion=$transport['archive_version'];
    $transport['archive_version']=$current;
    $closing['transport']=$transport;
    $zip=diadoc_invoice_connection_open_archive($transport);
    if ($zip===null) throw new ApiError('not_found','Архив закрывающего документа недоступен.',404);
    try {
        $root=diadoc_invoice_support_root($transport,$zip);
        $index=$root[0]??null;
        if ($index===null || $root[1][0]>DIADOC_PRESENTATION_WORKBOOK_BYTES
            || ($current===$pinnedVersion && $zip->getNameIndex($index)!==$closing['locator']['member'])) {
            throw new ApiError('not_found','Оригинал закрывающего документа недоступен.',404);
        }
        $bytes=$zip->getFromIndex($index);
        if (!is_string($bytes) || !hash_equals($closing['identity'],hash('sha256',$bytes))) {
            throw new ApiError('archive_changed','Оригинал закрывающего документа изменился.',409);
        }
        $name=diadoc_invoice_late_support_title($closing);
        $format=strtoupper(pathinfo($root[1][1],PATHINFO_EXTENSION));
        if ($format==='XML' && $closing['kind']==='upd' && ($upd=diadoc_invoice_support_upd($bytes))!==null) {
            $kind=['title'=>$name,'format'=>'XML','mime'=>null,'upd'=>$upd];
        } elseif ($format==='XML' && $closing['kind']==='act') {
            $kind=['title'=>$name,'format'=>'XML','mime'=>null,'supportSummary'=>['Дата акта'=>$closing['date'],
                'ИНН исполнителя'=>$closing['seller'],'ИНН заказчика'=>$closing['buyer']]];
        } else {
            $kind=diadoc_invoice_presentation_kind($zip,$index,$root[1]);
            if ($kind===null) throw new ApiError('not_found','Формат закрывающего документа недоступен для просмотра.',404);
        }
        return [$closing,$index,$kind];
    } finally { $zip->close(); }
}

function diadoc_invoice_late_support_send(
    array $row,string $bucket,string $entity,string $invoiceVersion,string $closingVersion,bool $download
): never {
    [$closing,$index,$kind]=diadoc_invoice_late_support_file($row,$entity,$invoiceVersion,$closingVersion);
    if ($download) diadoc_invoice_connection_download($closing['transport'],$index,$closingVersion);
    $query=diadoc_invoice_late_support_query($row,$bucket,$closing)+['download'=>1];
    diadoc_invoice_presentation_send($closing['transport'],$bucket,$index,$closingVersion,
        app_url_path('/api/diadoc-invoices?'.http_build_query($query)),$kind);
}

function diadoc_invoice_support_accounting_lines(array $closing,int $deadline): array {
    $locator=$closing['locator']??null;
    $transport=$closing['transport']??null;
    if (!is_array($locator) || !is_array($transport) || empty($locator['name']) || empty($locator['member'])
        || strtolower(pathinfo($locator['name'],PATHINFO_EXTENSION))!=='pdf'
        || !is_string($closing['identity']??null) || hrtime(true)>=$deadline) return [];
    $zip=diadoc_invoice_connection_open_archive($transport);
    if ($zip===null) return [];
    try {
        $root=diadoc_invoice_support_root($transport,$zip);
        $index=$root[0]??null;
        if ($index===null || $root[1][0]>DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT
            || $zip->getNameIndex($index)!==$locator['member']) return [];
        $bytes=DiadocPdfIndex::member($zip,$index);
    } finally { $zip->close(); }
    if ($bytes===false || !diadoc_invoice_is_pdf($bytes)
        || !hash_equals($closing['identity'],diadoc_invoice_content_digest($bytes))) return [];
    if ($bytes instanceof DiadocPdfReading) {
        $text=$bytes->text('-layout',0);
        if (!str_ends_with($text,"\f") || substr_count($text,"\f")>4) return [];
    } else {
        $path=tempnam(private_dir(),'onec-original-');
        if ($path===false) return [];
        try {
            if (file_put_contents($path,$bytes)!==strlen($bytes)) return [];
            $info=workspace_carrier_register_tool('pdfinfo',[$path],$deadline);
            if (!preg_match('/^Pages:\h+([1-4])\h*\r?$/mi',$info,$found)) return [];
            $text=workspace_carrier_register_tool('pdftotext',['-layout','-l',$found[1],'-enc','UTF-8',$path,'-'],$deadline);
        } finally { unlink($path); }
    }
    if ($text==='' || diadoc_rate_currency_text($text)===false) return [];
    require_once __DIR__.'/WorkspaceManualInvoiceRecognition.php';
    $recognized=[];
    foreach (explode("\f",$text) as $page) {
        $document=manual_invoice_page_document($page);
        if ($document!==null && in_array($document['kind'],['act','upd','invoice'],true)) $recognized[]=$document;
    }
    if (count($recognized)!==1) return [];
    $source=$recognized[0];
    foreach (['kind'=>'kind','number'=>'number','date'=>'date','sellerInn'=>'seller','buyerInn'=>'buyer','totalMinor'=>'total'] as $parsed=>$expected) {
        if ($source[$parsed]!==($closing[$expected]??null)) return [];
    }
    return $source['accountingLines'];
}
