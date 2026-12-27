<?php
declare(strict_types=1);

const DIADOC_HISTORICAL_UPD_READING_VERSION=14;
const DIADOC_HISTORICAL_UPD_ARCHIVE_LIMIT=120;
const DIADOC_HISTORICAL_UPD_ARCHIVE_BYTES=4_000_000;
const DIADOC_HISTORICAL_UPD_XML_LIMIT=150_000;
const DIADOC_HISTORICAL_UPD_PDF_LIMIT=1_000_000;

function diadoc_historical_upd_candidate(array $invoice,string $source): bool {
    if ($source!=='invoice' || ($invoice['document_type']??null)!=='Nonformalized'
        || !empty($invoice['revoked']) || !empty($invoice['seller_conflict'])
        || !preg_match('/\.pdf$/iuD',$invoice['provider_title']??'')) return false;
    $reference=diadoc_invoice_document_reference($invoice);
    return $reference!==null && $reference['date']<CARRIER_INBOX_CUTOFF;
}

function diadoc_historical_upd_transport_containers(string $label): array {
    $label=trim(preg_replace('/\h+/u',' ',$label)??'');
    if (!preg_match('/\Aавтоперевозка ([A-Z]{4}\d{7}(?:, [A-Z]{4}\d{7}){1,9})\z/uiD',$label,$parts)) return [];
    $containers=explode(', ',strtoupper($parts[1]));
    if (count($containers)!==count(array_unique($containers))) return [];
    sort($containers);
    return $containers;
}

function diadoc_historical_upd_pdf_facts(string $text): ?array {
    $text=str_replace(["\r\n","\r"],"\n",$text);
    if (substr_count($text,"\f")>1 || diadoc_rate_currency_text($text)!==true) return null;
    $references=array_values(diadoc_invoice_printed_references($text));
    if (count($references)!==1 || preg_match_all('/^\h*сч[её]т\h+на\h+оплату\h*№/imu',$text)!==1) return null;
    $parties=[];
    foreach (['seller'=>'поставщик','buyer'=>'покупатель'] as $side=>$role) {
        if (preg_match_all('/^\h*'.$role.'\h*:?[^\r\n,]{1,140},\h*ИНН\h+(\d{10}),\h*КПП\h+(\d{9})(?=,|\h*$)/imu',
            str_replace(['"','«','»'],'',$text),$found)!==1 || !diadoc_original_invoice_inn_checksum($found[1][0])) return null;
        $parties[$side]=[$found[1][0],$found[2][0]];
    }
    $money='(?:\d{1,9}|\d{1,3}(?:\h\d{3}){1,2})[,.]\d{2}';
    if (preg_match_all('/^\h*№\h+Товар\h+\(Услуга\)\h+Код\h+Кол-во\h+Ед\.\h+Цена\h+Сумма\h*\R'
        .'\h*1\h+2\h+3\h+4\h+5\h+6\h+7\h*\R'
        .'\h*1\h+(?<label>Автоперевозка\h+[A-Z\d, \t]+?)\h+(?<code>\d{6,15})\h+(?<quantity>[1-9]\d?)\h+шт\.?\h+'
        .'(?<price>'.$money.')\h+(?<gross>'.$money.')\h*\R'
        .'(?:\h*(?<repeatedQuantity>[1-9]\d?)\h+(?<repeat>\d{1,3}(?:\h\d{3}){1,2})\h*\R)?'
        .'(?:\h*\R)?\h*Итого:\h+(?<total>'.$money.')\h*$/imu',$text,$matches,PREG_SET_ORDER)!==1) return null;
    $line=$matches[0];
    $containers=diadoc_historical_upd_transport_containers($line['label']);
    $quantity=(int)$line['quantity'];
    $price=diadoc_invoice_register_minor($line['price']);
    $gross=diadoc_invoice_register_minor($line['gross']);
    $total=diadoc_invoice_register_minor($line['total']);
    if (preg_match_all('/^\h*В\h+том\h+числе\h+НДС\h+(\d{1,2})%:\h+('.$money.')\h*$/imu',$text,$tax)!==1
        || preg_match_all('/^\h*Всего\h+наименований\h+1,\h+на\h+сумму\h+('.$money.')\h+руб\.\h*$/imu',$text,$items)!==1
        || count($containers)!==$quantity || $price===null || $gross===null || $gross<=0
        || $price*$quantity!==$gross || $gross!==$total || diadoc_invoice_payable_total($text)!==$gross
        || diadoc_invoice_register_minor($items[1][0])!==$gross) return null;
    if (isset($line['repeat']) && $line['repeat']!==''
        && ((int)$line['repeatedQuantity']!==$quantity || diadoc_invoice_register_minor($line['repeat'])!==$gross)) return null;
    $vat=diadoc_invoice_register_minor($tax[2][0]);
    $rate=(int)$tax[1][0];
    if ($vat===null || $rate<1 || intdiv($gross*$rate+intdiv(100+$rate,2),100+$rate)!==$vat) return null;
    return ['reference'=>array_intersect_key($references[0],['number'=>true,'date'=>true]),'containers'=>$containers,
        'quantity'=>$quantity,'code'=>$line['code'],'gross'=>$gross,'vat'=>$vat,'rate'=>$rate]+$parties;
}

function diadoc_historical_upd_xml(string $data): ?DOMXPath {
    $xml=new DOMDocument();
    return @$xml->loadXML($data,LIBXML_NONET) && $xml->doctype===null
        && $xml->documentElement?->namespaceURI===null && $xml->documentElement?->tagName==='Файл'
        && $xml->documentElement->getAttribute('ВерсФорм')==='5.03' ? new DOMXPath($xml) : null;
}

function diadoc_historical_upd_nodes(DOMXPath $xml,string $path): DOMNodeList {
    $query=preg_replace_callback('~/(@?)([\p{L}\d_]+)~u',
        static fn(array $step): string=>'/'.$step[1].'*[local-name()="'.$step[2].'"]',$path);
    return $xml->query($query);
}
function diadoc_historical_upd_value(DOMXPath $xml,string $path): ?string {
    $nodes=diadoc_historical_upd_nodes($xml,$path);
    return $nodes->length===1 && $nodes->item(0)->nodeValue!=='' ? $nodes->item(0)->nodeValue : null;
}

function diadoc_historical_upd_xml_date(DOMXPath $xml,string $path): ?string {
    $date=diadoc_historical_upd_value($xml,$path);
    return $date===null ? null : diadoc_transport_numeric_date($date);
}

function diadoc_historical_upd_xml_money(DOMXPath $xml,string $path): ?int {
    $amount=diadoc_historical_upd_value($xml,$path);
    return is_string($amount) && preg_match('/^\d{1,11}\.\d{2}$/D',$amount)
        ? diadoc_invoice_register_minor($amount) : null;
}

function diadoc_historical_upd_signed_title(array $info,int $index,string $entity,string $box): bool {
    $titles=$info['TitleDocflows']??[];
    if (!is_array($titles)) return false;
    $matches=array_values(array_filter($titles,static fn(array $title): bool=>($title['TitleIndex']??null)===$index));
    return count($matches)===1 && integration_diadoc_id($matches[0]['TitleEntityId']??null)===$entity
        && integration_diadoc_id($matches[0]['Author']['BoxId']??null)===$box
        && ($matches[0]['AuthorSignatureStatus']??null)==='SenderSignatureCheckedAndValid';
}

function diadoc_historical_upd_attachment(array $entity,string $kind,array $invoice): bool {
    $info=$entity['DocumentInfo']??[];
    return ($entity['EntityType']??null)==='Attachment' && ($entity['AttachmentType']??null)===$kind
        && ($info['DocumentType']??null)===$kind && ($info['DocumentDirection']??null)==='Inbound'
        && integration_diadoc_id($info['EntityId']??null)===integration_diadoc_id($entity['EntityId']??null)
        && integration_diadoc_id($info['MessageId']??null)===$invoice['message_id']
        && integration_diadoc_id($info['CounteragentBoxId']??null)===$invoice['partner']
        && ($info['InitialDocumentIds']??null)===[] && ($info['SubordinateDocumentIds']??null)===[]
        && ($info['IsDeleted']??null)===false && ($info['IsTest']??null)===false
        && ($info['RevocationStatus']??null)==='RevocationStatusNone'
        && ($info['SenderSignatureStatus']??null)==='SenderSignatureCheckedAndValid'
        && empty($entity['IsEncryptedContent']) && empty($info['IsEncryptedContent']);
}

function diadoc_historical_upd_manifest(array $manifest,array $invoice): ?array {
    if (integration_diadoc_id($manifest['MessageId']??null)!==$invoice['message_id']
        || integration_diadoc_id($manifest['FromBoxId']??null)!==$invoice['partner']
        || integration_diadoc_id($manifest['ToBoxId']??null)!==$invoice['box_id']
        || $invoice['partner']===$invoice['box_id'] || !empty($manifest['IsInternal']) || !empty($manifest['IsProxified'])
        || ($manifest['IsDeleted']??null)!==false || ($manifest['IsTest']??null)!==false || ($manifest['IsDraft']??null)!==false
        || !is_array($manifest['Entities']??null) || count($manifest['Entities'])>DIADOC_HISTORICAL_UPD_ARCHIVE_LIMIT) return null;
    $byId=$roots=$signatures=$buyerTitles=[];
    foreach ($manifest['Entities'] as $ordinal=>$entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        $parent=integration_diadoc_id($entity['ParentEntityId']??null);
        if (!is_int($ordinal) || $id===null || isset($byId[$id])) return null;
        $byId[$id]=$ordinal+1;
        if (($entity['EntityType']??null)==='Signature') {
            $signer=integration_diadoc_id($entity['SignerBoxId']??null);
            if ($parent!==null && $signer!==null) $signatures[$parent][$signer][]=$ordinal+1;
        } elseif (($entity['AttachmentType']??null)==='UniversalTransferDocumentBuyerTitle') {
            if ($parent===null || ($entity['EntityType']??null)!=='Attachment' || !empty($entity['IsEncryptedContent'])) return null;
            $buyerTitles[$id]=$parent;
        } elseif (($entity['EntityType']??null)==='Attachment' && $parent===null) {
            $roots[$id]=$entity;
        }
    }
    $paper=$roots[$invoice['entity_id']]??null;
    $updId=array_key_first(array_diff_key($roots,[$invoice['entity_id']=>true]));
    if (count($roots)!==2 || $paper===null || $updId===null || count($buyerTitles)!==1
        || !diadoc_historical_upd_attachment($paper,'Nonformalized',$invoice)
        || !diadoc_historical_upd_attachment($roots[$updId],'UniversalTransferDocument',$invoice)) return null;
    $buyerId=array_key_first($buyerTitles);
    $paperInfo=$paper['DocumentInfo'];
    $updInfo=$roots[$updId]['DocumentInfo'];
    $metadata=$updInfo['UniversalTransferDocumentMetadata']??[];
    if ($buyerTitles[$buyerId]!==$updId
        || ($metadata['DocumentStatus']??null)!=='InboundWithRecipientSignature'
        || ($metadata['InvoiceAmendmentFlags']??null)!==0 || ($metadata['DocumentFunction']??null)!=='СЧФДОП'
        || ($updInfo['RecipientResponseStatus']??null)!=='WithRecipientSignature'
        || !diadoc_historical_upd_signed_title($paperInfo,0,$invoice['entity_id'],$invoice['partner'])
        || !diadoc_historical_upd_signed_title($updInfo,0,$updId,$invoice['partner'])
        || !diadoc_historical_upd_signed_title($updInfo,1,$buyerId,$invoice['box_id'])) return null;
    $documents=['paper'=>[$invoice['entity_id'],$invoice['partner']],
        'seller'=>[$updId,$invoice['partner']],'buyer'=>[$buyerId,$invoice['box_id']]];
    $members=[];
    foreach ($documents as $name=>[$id,$box]) {
        $candidates=$signatures[$id][$box]??[];
        if (count($candidates)!==1) return null;
        $members[$name]=[$byId[$id],$candidates[0]];
    }
    return ['members'=>$members,'sellerId'=>$updId,'buyerId'=>$buyerId,'updInfo'=>$updInfo];
}

function diadoc_historical_upd_current_archive(ZipArchive $zip,array $manifest,string $version,int $deadline): bool {
    $digests=[];
    $bytesLeft=DIADOC_HISTORICAL_UPD_ARCHIVE_BYTES;
    $manifestFound=false;
    for ($i=0;$i<$zip->numFiles;$i++) {
        $entry=$zip->statIndex($i);
        if (!$entry || $entry['size']>$bytesLeft) return false;
        $bytesLeft-=$entry['size'];
        $name=$entry['name'];
        if ($name==='diadoc-message.json') {
            if ($manifestFound) return false;
            $manifestFound=true;
            continue;
        }
        if (!preg_match('/^\d{3}-.+$/D',$name) || isset($digests[$name])) return false;
        if (hrtime(true)>=$deadline) throw new RuntimeException('Cannot verify current Diadoc archive within the time budget');
        $file=DiadocPdfIndex::member($zip,$i);
        if ($file instanceof DiadocPdfReading) {
            $digests[$name]=$file->digest;
            continue;
        }
        if (!is_string($file) || strlen($file)!==$entry['size']) return false;
        $digests[$name]=hash('sha256',$file);
    }
    return $manifestFound && hash_equals($version,diadoc_archive_content_version($manifest,$digests));
}

function diadoc_historical_upd_file(ZipArchive $zip,int $ordinal,int $maxBytes): string|DiadocPdfReading|null {
    $index=null;
    $prefix=sprintf('%03d-',$ordinal);
    for ($i=0;$i<$zip->numFiles;$i++) {
        $name=$zip->getNameIndex($i);
        if (!is_string($name) || !str_starts_with($name,$prefix)) continue;
        if ($index!==null) return null;
        $index=$i;
    }
    if ($index===null) return null;
    $size=$zip->statIndex($index)['size']??0;
    if ($size<1 || $size>$maxBytes) return null;
    $bytes=DiadocPdfIndex::member($zip,$index);
    if ($bytes instanceof DiadocPdfReading) return $bytes;
    return is_string($bytes) && strlen($bytes)===$size ? $bytes : null;
}

function diadoc_historical_upd_confirm(array $proof,array $pdf,DOMXPath $seller,DOMXPath $buyer,string $sellerSignature): ?string {
    $sale='/Файл/Документ';
    $header=$sale.'/СвСчФакт';
    $table=$sale.'/ТаблСчФакт';
    $line=$table.'/СведТов';
    $sum=$table.'/ВсегоОпл';
    $info=$proof['updInfo'];
    $meta=$info['UniversalTransferDocumentMetadata'];
    $reference=['number'=>diadoc_historical_upd_value($seller,$header.'/@НомерДок'),
        'date'=>diadoc_historical_upd_xml_date($seller,$header.'/@ДатаДок')];
    $acceptance='/Файл/Документ/СодФХЖ4';
    $buyerRef='/Файл/Документ/ИдИнфПрод';
    $transfer=diadoc_historical_upd_xml_date($seller,$sale.'/СвПродПер/СвПер/@ДатаПер');
    $fileId=diadoc_historical_upd_value($seller,'/Файл/@ИдФайл');
    $embedded=diadoc_historical_upd_value($buyer,$buyerRef.'/ЭП');
    if (diadoc_historical_upd_nodes($seller,$sale)->length!==1
        || diadoc_historical_upd_nodes($seller,$header)->length!==1 || diadoc_historical_upd_nodes($seller,$table)->length!==1
        || diadoc_historical_upd_nodes($seller,$sum)->length!==1
        || diadoc_historical_upd_nodes($buyer,'/Файл/Документ')->length!==1
        || diadoc_historical_upd_nodes($buyer,$buyerRef)->length!==1 || diadoc_historical_upd_nodes($buyer,$acceptance)->length!==1
        || $reference!==$pdf['reference'] || ($info['DocumentNumber']??null)!==$reference['number']
        || diadoc_transport_numeric_date($info['DocumentDate']??'')!==$reference['date']
        || diadoc_historical_upd_value($seller,$sale.'/@Функция')!=='СЧФДОП'
        || diadoc_historical_upd_value($seller,$sale.'/@КНД')!=='1115131'
        || diadoc_historical_upd_nodes($seller,$header.'/СвИспрСчФ | '.$header.'/СвИспрСчФакт')->length!==0
        || diadoc_historical_upd_value($buyer,'/Файл/Документ/@КНД')!=='1115132'
        || diadoc_historical_upd_value($buyer,$acceptance.'/@Функция')!=='СЧФДОП'
        || diadoc_historical_upd_xml_date($buyer,$acceptance.'/@ДатаДокИнфПр')!==$reference['date']
        || diadoc_historical_upd_value($buyer,$acceptance.'/СвПрин/КодСодОпер/@КодИтога')!=='1'
        || $transfer===null || $transfer>$reference['date'] || $transfer>=CARRIER_INBOX_CUTOFF
        || diadoc_historical_upd_xml_date($buyer,$acceptance.'/СвПрин/@ДатаПрин')!==$transfer
        || $fileId===null || $fileId!==diadoc_historical_upd_value($buyer,$buyerRef.'/@ИдФайлИнфПр')
        || $embedded===null || base64_decode($embedded,true)!==$sellerSignature
        || diadoc_historical_upd_value($buyer,$buyerRef.'/@ДатаФайлИнфПр')!==diadoc_historical_upd_value($seller,$sale.'/@ДатаИнфПр')
        || diadoc_historical_upd_value($buyer,$buyerRef.'/@ВремФайлИнфПр')!==diadoc_historical_upd_value($seller,$sale.'/@ВремИнфПр')
        || ($meta['Currency']??null)!==643 || diadoc_historical_upd_value($seller,$header.'/ДенИзм/@КодОКВ')!=='643'
        || diadoc_rate_currency_value(diadoc_historical_upd_value($seller,$header.'/ДенИзм/@НаимОКВ'))!==true
        || diadoc_historical_upd_xml_money($seller,$header.'/ДенИзм/@КурсВал')!==100
        || diadoc_invoice_register_minor($meta['Total']??null)!==$pdf['gross']
        || diadoc_invoice_register_minor($meta['Vat']??null)!==$pdf['vat']) return null;
    foreach (['seller'=>'СвПрод','buyer'=>'СвПокуп'] as $side=>$role) {
        $party=$header.'/'.$role.'/ИдСв/СвЮЛУч';
        if ([diadoc_historical_upd_value($seller,$party.'/@ИННЮЛ'),
            diadoc_historical_upd_value($seller,$party.'/@КПП')]!==$pdf[$side]) return null;
    }
    $label=diadoc_historical_upd_value($seller,$line.'/@НаимТов')??'';
    $net=diadoc_historical_upd_xml_money($seller,$line.'/@СтТовБезНДС');
    $price=diadoc_historical_upd_xml_money($seller,$line.'/@ЦенаТов');
    if (diadoc_historical_upd_nodes($seller,$line)->length!==1
        || diadoc_historical_upd_transport_containers($label)!==$pdf['containers']
        || diadoc_historical_upd_value($seller,$line.'/@КолТов')!==(string)$pdf['quantity']
        || diadoc_historical_upd_value($seller,$line.'/@ОКЕИ_Тов')!=='796'
        || diadoc_historical_upd_value($seller,$line.'/ДопСведТов/@КодТов')!==$pdf['code']
        || diadoc_historical_upd_value($seller,$line.'/@НалСт')!==$pdf['rate'].'%'
        || $net===null || $price===null || $price*$pdf['quantity']!==$net || $net+$pdf['vat']!==$pdf['gross']
        || diadoc_historical_upd_xml_money($seller,$line.'/СумНал/СумНал')!==$pdf['vat']
        || diadoc_historical_upd_xml_money($seller,$line.'/@СтТовУчНал')!==$pdf['gross']
        || diadoc_historical_upd_xml_money($seller,$sum.'/@СтТовБезНДСВсего')!==$net
        || diadoc_historical_upd_xml_money($seller,$sum.'/СумНалВсего/СумНал')!==$pdf['vat']
        || diadoc_historical_upd_xml_money($seller,$sum.'/@СтТовУчНалВсего')!==$pdf['gross']) return null;
    return $transfer;
}

function diadoc_historical_upd_checkpoint(array $reading): array {
    $line=count($reading['services']??[])===1 ? $reading['services'][0] : [];
    if (($reading['source']??null)!=='invoice' || !empty($reading['pairs']) || !empty($reading['missing'])
        || ($line['type']??null)!=='review' || !empty($line['fields']) || !empty($line['container'])
        || !empty($line['date']) || !empty($line['transportReference'])
        || !is_int($reading['serviceInvoiceTotal']??null) || $line['amountMinor']!==$reading['serviceInvoiceTotal']) return [];
    $containers=diadoc_carrier_invoice_position_containers($line['label']??'');
    sort($containers);
    $undated=$reading['undated']??[];
    sort($undated);
    return count($containers)>1 && $undated===$containers ? $containers : [];
}

function diadoc_historical_upd_read(array $invoice,array $reading,?string $inn,int $deadline): ?array {
    $containers=diadoc_historical_upd_checkpoint($reading);
    if (!$containers || $inn===null || $inn!==$invoice['seller_inn'] || diadoc_rate_currency_metadata($invoice)===false) return null;
    $zip=diadoc_invoice_connection_open_archive($invoice);
    if ($zip===null) throw new RuntimeException('Cannot open current Diadoc archive for historical proof');
    try {
        $payload=$zip->getFromName('diadoc-message.json',2_000_000);
        $manifest=is_string($payload) ? json_decode($payload,true) : null;
        $proof=is_array($manifest) && $zip->numFiles<=DIADOC_HISTORICAL_UPD_ARCHIVE_LIMIT
            ? diadoc_historical_upd_manifest($manifest,$invoice) : null;
        if ($proof===null || !diadoc_historical_upd_current_archive($zip,$manifest,$invoice['archive_version'],$deadline)) return null;
        [$pdfIndex,$pdfSignatureIndex]=$proof['members']['paper'];
        [$sellerIndex,$sellerSignatureIndex]=$proof['members']['seller'];
        [$buyerIndex,$buyerSignatureIndex]=$proof['members']['buyer'];
        $pdfBytes=diadoc_historical_upd_file($zip,$pdfIndex,DIADOC_HISTORICAL_UPD_PDF_LIMIT);
        $sellerBytes=diadoc_historical_upd_file($zip,$sellerIndex,DIADOC_HISTORICAL_UPD_XML_LIMIT);
        $buyerBytes=diadoc_historical_upd_file($zip,$buyerIndex,DIADOC_HISTORICAL_UPD_XML_LIMIT);
        $sellerSignature=diadoc_historical_upd_file($zip,$sellerSignatureIndex,DIADOC_HISTORICAL_UPD_XML_LIMIT);
        if ($pdfBytes===null || !diadoc_invoice_is_pdf($pdfBytes) || !is_string($sellerBytes) || !is_string($buyerBytes)
            || !is_string($sellerSignature) || !is_string(diadoc_historical_upd_file($zip,$pdfSignatureIndex,DIADOC_HISTORICAL_UPD_XML_LIMIT))
            || !is_string(diadoc_historical_upd_file($zip,$buyerSignatureIndex,DIADOC_HISTORICAL_UPD_XML_LIMIT))) return null;
    } finally { $zip->close(); }
    $seller=diadoc_historical_upd_xml($sellerBytes);
    $buyer=diadoc_historical_upd_xml($buyerBytes);
    if ($seller===null || $buyer===null) return null;
    $text=diadoc_register_pdf_text($pdfBytes,'-layout',2,$deadline);
    if (hrtime(true)>=$deadline || $text==='') throw new RuntimeException('Cannot read original PDF for historical proof');
    $pdf=diadoc_historical_upd_pdf_facts($text);
    if ($pdf===null || $pdf['seller'][0]!==$inn || $pdf['seller'][0]===$pdf['buyer'][0]
        || $pdf['reference']!==diadoc_invoice_document_reference($invoice)
        || $pdf['containers']!==$containers || $pdf['gross']!==$reading['serviceInvoiceTotal']) return null;
    $date=diadoc_historical_upd_confirm($proof,$pdf,$seller,$buyer,$sellerSignature);
    return $date===null ? null : ['date'=>$date,'containers'=>$containers,'sellerInn'=>$inn,'reference'=>$pdf['reference'],
        'invoiceEntity'=>$invoice['entity_id'],'sellerEntity'=>$proof['sellerId'],'buyerEntity'=>$proof['buyerId']];
}

function diadoc_historical_upd_display(array $invoice,array $reading): array {
    $proof=$reading['historicalUpd']??null;
    unset($reading['historicalUpd']);
    if (!is_array($proof) || !isset($invoice['archive_pending']) || $invoice['archive_pending']
        || !diadoc_historical_upd_candidate($invoice,$reading['source']??'')
        || ($proof['invoiceEntity']??null)!==($invoice['entity_id']??null)
        || ($proof['sellerInn']??null)!==($invoice['seller_inn']??null)) return $reading;
    $reference=diadoc_invoice_document_reference($invoice);
    if ($reference===null || ($proof['reference']['number']??null)!==$reference['number']
        || ($proof['reference']['date']??null)!==$reference['date']) return $reading;
    $date=$proof['date']??null;
    $containers=diadoc_historical_upd_checkpoint($reading);
    if (!$containers || $containers!==($proof['containers']??null) || !is_string($date) || $date>=CARRIER_INBOX_CUTOFF
        || workspace_carrier_register_date($date)!==$date) return $reading;
    $reading['services'][0]['date']=$date;
    $reading['undated']=[];
    $reading['state']='ready';
    return $reading;
}
