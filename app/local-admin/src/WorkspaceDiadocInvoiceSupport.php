<?php
declare(strict_types=1);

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

function diadoc_invoice_support_relation(array $entities,string $invoice,string $support,string $message): ?string {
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

function diadoc_invoice_support_holder(array $row,ZipArchive $zip,int $deadline): ?array {
    $inn=$row['seller_inn']??null;
    if ($inn===null || !empty($row['seller_conflict'])) return null;
    $root=diadoc_invoice_support_root($row,$zip);
    if ($root===null || $root[1][0]>DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT) return null;
    $bytes=$zip->getFromIndex($root[0]);
    if (!is_string($bytes)) return null;
    require_once __DIR__.'/WorkspaceTerminalInvoiceServiceRecognition.php';
    if (str_starts_with($bytes,'%PDF-')) {
        $source=diadoc_register_pdf_text($bytes,'-raw',1,$deadline);
        $facts=terminal_invoice_pdf_parties($source,$inn);
        $refs=diadoc_invoice_printed_references($source);
        $reference=count($refs)===1 ? reset($refs) : null;
        if ($facts===null || $reference===null || diadoc_rate_currency_text($source)===false) return null;
    } elseif (strtolower(pathinfo($root[1][1],PATHINFO_EXTENSION))==='xml') {
        $facts=terminal_invoice_recognition_xml($bytes,$inn);
        $reference=diadoc_invoice_document_reference($row);
        if ($facts===null || $reference===null) return null;
        $source=implode("\n",array_column($facts['items'],'service'));
    } else return null;
    return ['number'=>$reference['number'],'date'=>$reference['date'],'seller'=>$inn,'buyer'=>$facts['buyerInn'],
        'total'=>$facts['totalMinor'],'description'=>$source];
}

function diadoc_invoice_support_act_facts(string $bytes,string $extension,int $deadline): ?array {
    if ($extension==='pdf' && str_starts_with($bytes,'%PDF-')) {
        $text=diadoc_register_pdf_text($bytes,'-raw',1,$deadline);
    } elseif ($extension==='xlsx' || $extension==='xls') {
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

function diadoc_invoice_support_single_bill(array $entities,string $invoice,array $support): bool {
    foreach ($entities as $id=>$entity) {
        if ($id===$invoice || isset($support[$id]) || !diadoc_invoice_support_entity($entity)) continue;
        $type=$entity['AttachmentType']??null;
        if (in_array($type,['ProformaInvoice','XmlProformaInvoice'],true)) return false;
        if ($type!=='Nonformalized') continue;
        $name=(string)($entity['FileName']??'');
        if (mb_strtolower($name)==='card.xml' || diadoc_invoice_register_attachment_name($name)
            || preg_match('~^копия\h+реестр\b.*\.xlsx?$~iuD',$name)) continue;
        return false;
    }
    return true;
}

function diadoc_invoice_support_kind(mixed $type,mixed $title): ?string {
    if ($type==='UniversalTransferDocument') return 'upd';
    if (in_array($type,['AcceptanceCertificate','XmlAcceptanceCertificate'],true) || ($type==='Nonformalized'
        && preg_match('~^\h*акт\h+(?:№|об\h+оказании\h+услуг\b|выполненных\h+работ\b)~iu',(string)$title))) return 'act';
    return null;
}

function diadoc_invoice_support_candidates(
    array $row,ZipArchive $zip,?array &$expected=null,bool $onlyExpected=false,?array &$holder=null
): array {
    $json=$zip->getFromName('diadoc-message.json',2_000_000);
    $manifest=is_string($json) ? json_decode($json,true) : null;
    $message=$row['message_id']; $invoice=$row['entity_id'];
    $partner=integration_diadoc_id($row['partner']??null);
    if (!empty($row['revoked']) || !empty($row['archive_pending']) || !is_array($manifest)
        || $partner===null
        || integration_diadoc_id($manifest['MessageId']??null)!==$message
        || integration_diadoc_id($manifest['ToBoxId']??null)!==$row['box_id']
        || integration_diadoc_id($manifest['FromBoxId']??null)!==$partner) return [];
    $entities=[]; $support=[];
    foreach ($manifest['Entities']??[] as $entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        if ($id===null || isset($entities[$id])) return [];
        $entities[$id]=$entity;
        if ($invoice===$id || !diadoc_invoice_support_entity($entity)) continue;
        $title=$entity['DocumentInfo']['Title']??$entity['FileName']??'';
        if (($kind=diadoc_invoice_support_kind($entity['AttachmentType']??null,$title))!==null) $support[$id]=$kind;
    }
    if (!isset($entities[$invoice]) || !diadoc_invoice_support_entity($entities[$invoice])) return [];
    if ($expected!==null) foreach ($entities as $id=>$entity) {
        if ($id===$invoice) continue;
        $type=$entity['AttachmentType']??null;
        $register=$type==='Nonformalized' && (diadoc_invoice_register_attachment_name((string)($entity['FileName']??''))
            || diadoc_invoice_register_attachment_name((string)($entity['DocumentInfo']['Title']??'')));
        if ($register && integration_diadoc_id($entity['ParentEntityId']??null)===$invoice) {
            $expected[$row['box_id'].'/'.$message.'/'.$id]='register';
            continue;
        }
        if ((!$register && !isset($support[$id])) || !diadoc_invoice_support_entity($entity)) continue;
        $relation=diadoc_invoice_support_relation($entities,$invoice,$id,$message);
        if ($relation==='direct' || ($relation==='shared' && diadoc_invoice_support_single_bill($entities,$invoice,$support+[$id=>true]))) {
            $expected[$row['box_id'].'/'.$message.'/'.$id]=$register ? 'register' : $support[$id];
        }
    }
    if ($onlyExpected || !$support || count($support)>12) return [];
    $deadline=hrtime(true)+3_000_000_000;
    $holder=diadoc_invoice_support_holder($row,$zip,$deadline);
    if ($holder===null) return [];
    $counts=array_count_values($support);
    $register=diadoc_package_invoice_register_reference($holder['description']);
    $files=[];
    foreach ($support as $id=>$kind) {
        if (hrtime(true)>=$deadline) break;
        $child=['entity_id'=>$id]+$row;
        $root=diadoc_invoice_support_root($child,$zip);
        if ($root===null) continue;
        [$index,$member]=$root;
        $relation=diadoc_invoice_support_relation($entities,$invoice,$id,$message);
        if ($relation===null || ($relation==='unlinked' && ($counts[$kind]!==1
            || !diadoc_invoice_support_single_bill($entities,$invoice,$support)))) continue;
        $bytes=$zip->getFromIndex($index);
        if (!is_string($bytes)) continue;
        if ($kind==='upd') {
            if ($member[0]>DIADOC_PRESENTATION_XML_BYTES) continue;
            $upd=diadoc_invoice_support_upd($bytes);
            $facts=$upd===null ? null : diadoc_invoice_support_upd_facts($upd);
            if ($facts===null) continue;
            if ($relation==='shared' && ($counts[$kind]!==1 || !diadoc_invoice_support_single_bill($entities,$invoice,$support))) continue;
            if ($relation==='unlinked' && ($register===null || !isset($register['number'])
                || $register!==diadoc_package_invoice_register_reference($facts['description'])
                || $holder['date']!==$facts['date'])) continue;
            $preview=['format'=>'XML','mime'=>null,'upd'=>$upd];
        } else {
            $preview=diadoc_invoice_presentation_kind($zip,$index,$member);
            if ($preview!==null && in_array($preview['format'],['PDF','XLSX','XLS'],true)) {
                $facts=diadoc_invoice_support_act_facts($bytes,strtolower(pathinfo($member[1],PATHINFO_EXTENSION)),$deadline);
                if ($facts===null || $holder['number']!==$facts['number'] || $holder['date']!==$facts['date']) continue;
            } elseif ($relation==='direct' && in_array($entities[$id]['AttachmentType'],['AcceptanceCertificate','XmlAcceptanceCertificate'],true)
                && ($facts=diadoc_invoice_support_formal_act($bytes,$entities[$id]['DocumentInfo'],$holder))!==null) {
                $preview=['format'=>'XML','mime'=>null,'supportSummary'=>['Дата акта'=>$facts['date'],
                    'ИНН исполнителя'=>$facts['seller'],'ИНН заказчика'=>$facts['buyer']]];
            } else continue;
        }
        if ($holder['seller']!==$facts['seller'] || $holder['buyer']!==$facts['buyer'] || $holder['total']!==$facts['total']) continue;
        $name=($kind==='upd' ? 'УПД' : 'Акт').' №'.mb_substr($facts['number'],0,80);
        $files[$index]=['name'=>$name,'row'=>$child,'member'=>$member,'preview'=>['title'=>$name]+$preview,
            'closing'=>['kind'=>$kind,
                'function'=>$kind==='upd' ? $upd->getAttribute('Функция') : null,
                'identity'=>hash('sha256',$bytes),
                'locator'=>['member'=>$zip->getNameIndex($index),'name'=>$member[1]]
                    +array_intersect_key($child,array_fill_keys(['box_id','message_id','archive_version'],true)),
                'transport'=>['document_type'=>(string)$entities[$id]['AttachmentType']]+$child]+$facts];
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
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return [];
    try {
        $previews=[];
        foreach (diadoc_invoice_support_candidates($row,$zip) as $index=>$file) {
            $previews[]=diadoc_invoice_support_preview($row,$bucket,$index,$file['name'],$file['preview']['format']);
        }
        return $previews;
    } finally { $zip->close(); }
}

function diadoc_invoice_support_send(array $row,string $bucket,int $index,?string $version,bool $download): never {
    if (!is_string($row['archive_version']) || $version===null || !hash_equals($row['archive_version'],$version)) {
        throw new ApiError('archive_changed','Архив обновился. Откройте карточку заново.',409);
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    try {
        $file=diadoc_invoice_support_candidates($row,$zip)[$index]??null;
        if ($file===null && $bucket==='carriers' && ($row['seller_inn']??null)===DIADOC_PROMTEH_SELLER_INN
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
    $url=app_url_path('/api/diadoc-invoices?'.http_build_query(diadoc_invoice_support_query($row,$bucket,$index)+['download'=>1]));
    diadoc_invoice_presentation_send($file['row'],$bucket,$index,$version,$url,$file['preview']);
}

function diadoc_incoming_invoice_signature_label(string $source,string $state): ?string {
    return $source==='diadoc' ? match ($state) {
        'prepare_pending'=>'Ожидает отправки на подписание',
        'approved'=>'На подписании',
        'accepted'=>'Подписан',
        default=>null,
    } : null;
}

function diadoc_invoice_late_support_documents(array $row): array {
    $record=diadoc_invoice_workflow_record($row);
    $package=json_decode($record['decision_package']??'null',true);
    $closings=[];
    foreach ($package['closings']??[] as $closing) {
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

function diadoc_invoice_late_support_file(array $row,string $entity,string $invoiceVersion,string $closingVersion): array {
    if (!is_string($row['archive_version']) || !hash_equals($row['archive_version'],$invoiceVersion)) {
        throw new ApiError('archive_changed','Архив счёта обновился. Откройте карточку заново.',409);
    }
    $closing=diadoc_invoice_late_support_documents($row)[$entity]??null;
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
        $bytes=$zip->getFromIndex($index);
    } finally { $zip->close(); }
    if (!is_string($bytes) || !str_starts_with($bytes,'%PDF-')
        || !hash_equals($closing['identity'],hash('sha256',$bytes))) return [];
    $path=tempnam(private_dir(),'onec-original-');
    if ($path===false) return [];
    try {
        if (file_put_contents($path,$bytes)!==strlen($bytes)) return [];
        $info=workspace_carrier_register_tool('pdfinfo',[$path],$deadline);
        if (!preg_match('/^Pages:\h+([1-4])\h*\r?$/mi',$info,$found)) return [];
        $text=workspace_carrier_register_tool('pdftotext',['-layout','-l',$found[1],'-enc','UTF-8',$path,'-'],$deadline);
    } finally { unlink($path); }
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
