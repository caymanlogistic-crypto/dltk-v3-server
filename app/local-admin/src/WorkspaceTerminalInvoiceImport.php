<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalInvoices.php';
require_once __DIR__.'/WorkspaceTerminalTariffs.php';
require_once __DIR__.'/WorkspaceCarrierRegisterDocuments.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceRecognition.php';

function terminal_invoice_import_document(int $id): array {
    $payable=diadoc_invoice_payable_for_exclusion_sql();
    $document=wquery("SELECT d.*,m.archive_version,($payable) AS exclusion_payable FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.id=? AND d.document_direction='Inbound' AND m.archive_version IS NOT NULL",[$id])->fetch();
    if (!$document) throw new ApiError('terminal_import_document','Нет исходящего из терминала входящего документа с архивом.',404);
    $payload=json_decode($document['payload'],true,128,JSON_THROW_ON_ERROR);
    if (!empty($payload['IsDeleted'])) throw new ApiError('terminal_import_document','Документ в Диадоке удалён.',409);
    $document['partner']=integration_diadoc_id($payload['CounteragentBoxId']??null);
    $document['currency']=$payload['CurrencyCode']??$payload['Metadata']['CurrencyCode']??null;
    return $document;
}

function terminal_invoice_import_inn(mixed $value): bool {
    if (!is_string($value) || !preg_match('/^(?:\d{10}|\d{12})$/D',$value)) return false;
    $check=static function(array $weights,int $digit) use ($value): bool {
        $sum=0;
        foreach ($weights as $index=>$weight) $sum+=$weight*(int)$value[$index];
        return $sum%11%10===(int)$value[$digit];
    };
    return strlen($value)===10 ? $check([2,4,10,3,5,9,4,6,8],9)
        : ($check([7,2,4,10,3,5,9,4,6,8],10) && $check([3,7,2,4,10,3,5,9,4,6,8],11));
}

function terminal_invoice_import_file(array $document,array $selection): array {
    $files=terminal_invoice_originals($document['box_id'],$document['message_id'],$document['archive_version'],$document['entity_id']);
    $entity=integration_diadoc_id($selection['entity']??null);
    if ($entity!==null) $files=array_intersect_key($files,[$entity=>true]);
    $name=$selection['name']??null;
    if (is_string($name)) $files=array_filter($files,static fn(array $file): bool=>$file['name']===$name);
    if (count($files)!==1) {
        throw new ApiError('terminal_import_source','Выберите один точный файл в подтверждённом оригинале или приложении.',409);
    }
    return reset($files);
}

function terminal_invoice_import_text(string $bytes,string $mime,?int $deadline=null): string {
    if ($mime==='application/xml') {
        $xml=new DOMDocument();
        if (!@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype) return '';
        $xp=new DOMXPath($xml);
        $text=[];
        foreach ($xp->query('//@* | //text()') as $node) $text[]=$node->nodeValue;
        return implode("\n",$text);
    }
    if ($mime!=='application/pdf') return '';
    $temp=tempnam(private_dir(),'terminal-invoice-');
    if ($temp===false) throw new ApiError('terminal_import_source','Не удалось открыть оригинал счёта.',503);
    try {
        if (file_put_contents($temp,$bytes)!==strlen($bytes)) {
            throw new ApiError('terminal_import_source','Не удалось открыть оригинал счёта.',503);
        }
        // Xpdf preserves this invoice family's price and subtotal columns in table mode.
        // Poppler does not expose that switch, so keep its normal layout as the portable fallback.
        $table=workspace_carrier_register_tool('pdftotext',['-table','-l','25','-enc','UTF-8',$temp,'-'],$deadline);
        return preg_match('/[\p{L}\d]{4}/u',$table) && !preg_match('/^\s*(?:Usage:|pdftotext version)/i',$table)
            ? $table
            : workspace_carrier_register_tool('pdftotext',['-layout','-l','25','-enc','UTF-8',$temp,'-'],$deadline);
    } finally {
        unlink($temp);
    }
}

function terminal_invoice_import_header(array $source,string $bytes,string $mime,string $text,mixed $providerCurrency): bool {
    if ($providerCurrency!==null && !in_array(mb_strtoupper((string)$providerCurrency),['643','RUB'],true)) return false;
    if ($mime==='application/xml') {
        $metadata=workspace_carrier_register_xml_fields($bytes)??[];
        $xml=new DOMDocument();
        if (!@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype) return false;
        $xp=new DOMXPath($xml);
        if ($xp->query('//*[local-name()="СвСчФакт"]')->length!==1
            || $xp->query('//*[local-name()="ВсегоОпл"]')->length!==1) return false;
        $codes=[];
        foreach ($xp->query('//@КодОКВ | //@КодВал | //@CurrencyCode') as $node) $codes[]=$node->nodeValue;
        if ($codes ? array_diff($codes,['643','RUB'])!==[] : $providerCurrency===null) return false;
        return ($metadata['sellerInn']??null)===$source['sellerInn'] && ($metadata['buyerInn']??null)===$source['buyerInn']
            && ($metadata['invoice']??null)===$source['number'] && ($metadata['invoiceDate']??null)===$source['date']
            && workspace_trip_amount_minor($metadata['total']??null)===$source['totalMinor'];
    }
    if ($mime!=='application/pdf' || $text===''
        || preg_match('/(?<![\p{L}\d])(?:USD|EUR|CNY|доллар(?:ов|а)?|евро|юан(?:ь|ей)|[$€¥])(?![\p{L}\d])/ui',$text)) return false;
    if ($providerCurrency===null && !preg_match('/(?<!\p{L})(?:руб(?:\.|лей|ль)?|RUB)(?!\p{L})|₽/ui',$text)) return false;
    if (preg_match_all('/^\h*сч[её]т(?:[- ]фактура)?\h*(?:на\h+оплату\h*)?(?:№|N)\h*\S+/miu',$text)!==1) return false;
    $metadata=workspace_carrier_register_text_fields(['text'=>$text,'method'=>'text']);
    $header=mb_substr($text,0,5000);
    if (!preg_match('/^\h*(?:поставщик|продавец|исполнитель)\h*[:(](.+?)^\h*(?:покупатель|заказчик)\h*[:(](.+)/msui',
        $header,$sections)) return false;
    $explicit=workspace_trip_amount_minor($metadata['total']??null);
    $summaryCount=preg_match_all('/^\h*Всего\h+наименований\h+\d+\h*,\h*на\h+сумму\h+([\d\h]+[.,]\d{2})\h+руб(?:\.|лей)?\h*$/miu',
        $text,$summary);
    if ($summaryCount===false || $summaryCount>1 || ($summaryCount===0 && $explicit===null)) return false;
    $printed=$summaryCount===1 ? workspace_trip_amount_minor($summary[1][0]) : $explicit;
    if (($metadata['invoice']??null)!==$source['number'] || ($metadata['invoiceDate']??null)!==$source['date']
        || $printed!==$source['totalMinor'] || ($explicit!==null && $explicit!==$printed)) return false;
    $hasInn=static fn(string $text,string $inn): bool=>preg_match('/(?<!\d)'.$inn.'(?!\d)/',$text)===1;
    return $hasInn($sections[1],$source['sellerInn']) && $hasInn($sections[2],$source['buyerInn']);
}

function terminal_invoice_import_position_evidence(array $file): array {
    [$bytes,$mime,$text]=$file;
    if ($mime==='application/xml') {
        $xml=new DOMDocument();
        if (!@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype) return [];
        $xp=new DOMXPath($xml);
        $positions=[];
        foreach ($xp->query('//*[local-name()="СведТов"]') as $element) {
            $values=[];
            foreach ($xp->query('.//@* | .//text()',$element) as $node) $values[]=$node->nodeValue;
            $amount=workspace_trip_amount_minor($element->getAttribute('СтТовУчНал'));
            if ($amount!==null) $positions[]=['text'=>implode("\n",$values),'amount'=>$amount];
        }
        return $positions;
    }
    if ($mime!=='application/pdf') return [];
    $item='^\h*\d{1,4}[.)]?\h+\p{L}';
    $footer='^\h*(?:Итого|В\h+том\h+числе\h+НДС|Всего\h+(?:наименований|к\h+оплате))\b';
    $blocks=preg_split('/(?='.$item.')|(?='.$footer.')/mui',$text) ?: [];
    $positions=[];
    foreach ($blocks as $block) {
        if (!preg_match('/'.$item.'/u',$block) || substr_count(trim($block),"\n")>8) continue;
        $money='/((?<![\d.,])(?:\d{1,3}(?:[ \x{00a0}\x{202f}]\d{3})+|\d+)[.,]\d{2})(?![\d.])/u';
        [$first,$continuation]=array_pad(explode("\n",$block,2),2,'');
        preg_match_all($money,$first,$amounts);
        $amount=$amounts[0] ? workspace_trip_amount_minor($amounts[0][array_key_last($amounts[0])]) : null;
        if (count($amounts[0])<2) {
            preg_match_all($money,$continuation,$extra);
            $known=array_values(array_unique(array_filter(array_map('workspace_trip_amount_minor',[...$amounts[0],...$extra[0]]),
                static fn(?int $minor): bool=>$minor!==null)));
            // A displaced footer, price or VAT cannot be distinguished safely from two different amounts.
            $amount=count($known)===1 ? $known[0] : null;
        }
        if ($amount!==null) $positions[]=['text'=>$block,'amount'=>$amount];
    }
    return $positions;
}

function terminal_invoice_import_position_matches(array $evidence,string $container,?string $date,string $service,int $amount): bool {
    if ($amount!==$evidence['amount']) return false;
    $text=$evidence['text'];
    if (!str_contains(mb_strtolower(preg_replace('/\s+/u',' ',$text)??''),mb_strtolower($service))) return false;
    if ($container!=='') {
        preg_match_all('/(?<![\p{L}\d])[A-ZА-Я]{4}[\h-]*\d{7}(?![\p{L}\d])/ui',$text,$references);
        $containers=array_unique(array_map('terminal_invoice_container',$references[0]));
        if ($containers!==[$container]) return false;
    }
    if ($date===null) return true;
    [$year,$month,$day]=explode('-',$date);
    return preg_match('/(?<!\d)(?:'.$date.'|0?'.(int)$day.'[.\/]0?'.(int)$month.'[.\/]'.$year.')(?!\d)/D',$text)===1;
}

function terminal_invoice_import_lines(array $source,array $files): array {
    $lines=$source['lines']??null;
    if (!is_array($lines) || !array_is_list($lines) || count($lines)>TERMINAL_INVOICE_LINE_LIMIT) {
        throw new ApiError('terminal_import_line','Укажите до 500 проверенных позиций счёта.');
    }
    $out=[];
    $positions=array_map('terminal_invoice_import_position_evidence',$files);
    foreach ($lines as $offset=>$line) {
        if (!is_array($line)) throw new ApiError('terminal_import_line','Некорректная позиция '.($offset+1).'.');
        $service=is_string($line['service']??null) ? trim($line['service']) : '';
        $amount=$line['actualMinor']??null;
        $serviceKey=$line['serviceKey']??null;
        $date=$line['serviceDate']??null;
        $container=$line['container']??'';
        $file=$line['file']??1;
        if ($service==='' || mb_strlen($service)>250 || !is_int($amount) || $amount<0 || $amount>100_000_000_000
            || ($date!==null && (!is_string($date) || terminal_invoice_date($date)!==$date))
            || ($container!=='' && terminal_invoice_container($container)==='')
            || ($serviceKey!==null && !in_array($serviceKey,['BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true))
            || !is_int($file) || !isset($positions[$file-1])) {
            throw new ApiError('terminal_import_line','Проверьте реквизиты позиции '.($offset+1).'.');
        }
        $key=terminal_invoice_container($container);
        $confirmed=false;
        foreach ($positions[$file-1] as $position=>$evidence) {
            if (!terminal_invoice_import_position_matches($evidence,$key,$date,$service,$amount)) continue;
            unset($positions[$file-1][$position]);
            $confirmed=true;
            break;
        }
        if (!$confirmed) {
            throw new ApiError('terminal_import_line','Позиция '.($offset+1).' не подтверждается в указанном файле.',409);
        }
        // The reviewer owns the mapping to the calculation column; the original row owns its amount and identifiers.
        $out[]=['service'=>$service,'container'=>$key,'serviceDate'=>$date,'serviceKey'=>$serviceKey,
            'actualMinor'=>$amount,'fileId'=>$file];
    }
    return $out;
}

function terminal_invoice_prepare_import(array $source): array {
    $id=terminal_invoice_id($source['document']??null);
    $terminal=terminal_invoice_id($source['terminal']??null);
    $date=$source['date']??null;
    $number=$source['number']??null;
    $amount=$source['totalMinor']??null;
    if (!$id || !$terminal || !is_string($date) || terminal_invoice_date($date)!==$date
        || !is_string($number) || $number==='' || mb_strlen($number)>160 || trim($number)!==$number || preg_match('/[\x00-\x1f]/',$number)
        || !terminal_invoice_import_inn($source['sellerInn']??null) || !terminal_invoice_import_inn($source['buyerInn']??null)
        || $source['sellerInn']===$source['buyerInn'] || !is_int($amount) || $amount<0 || $amount>100_000_000_000) {
        throw new ApiError('terminal_import_header','Некорректные реквизиты входящего счёта.');
    }
    $catalog=(int)wquery("SELECT c.id FROM catalog_bindings b JOIN catalogs c ON c.id=b.catalog_id
        JOIN table_definitions t ON t.id=b.table_id WHERE t.slug='vyvoz' AND b.field_key='E' AND c.kind='terminals-main'
        ORDER BY c.id LIMIT 1")->fetchColumn();
    $existing=wquery('SELECT id FROM terminal_invoice_documents WHERE document_id=? AND terminal_id=? AND seller_inn=?',
        [$id,$terminal,$source['sellerInn']])->fetchColumn();
    $locations=$catalog ? terminal_invoice_locations($catalog,$terminal,$source['sellerInn'],$existing ? (int)$existing : null) : [];
    if (!$locations) {
        throw new ApiError('terminal_import_seller','ИНН поставщика не подтверждён справочником выбранного терминала.',409);
    }
    $main=terminal_invoice_import_document($id);
    $exclusion=diadoc_invoice_exclusion_state(diadoc_invoice_exclusions(),$id,$source['sellerInn']);
    if ($exclusion['document'] || (!empty($main['exclusion_payable']) && $exclusion['inn'])) {
        throw new ApiError('invoice_excluded','Счёт исключён из обработки в разделе «Контур.Диадок — Счета».',409);
    }
    if (!in_array($main['document_type'],TERMINAL_INVOICE_TYPES,true)
        || ($main['document_number']!=='' && $main['document_number']!==$number)) {
        throw new ApiError('terminal_import_header','Реквизиты счёта противоречат архивному документу.',409);
    }
    $selections=$source['files']??null;
    if (!is_array($selections) || !array_is_list($selections) || !$selections || count($selections)>10
        || terminal_invoice_id($selections[0]['document']??null)!==$id) {
        throw new ApiError('terminal_import_source','Первым укажите основной файл счёта и до девяти приложений.');
    }
    $files=[];
    $contents=[];
    $seen=[];
    foreach ($selections as $index=>$selection) {
        if (!is_array($selection)) throw new ApiError('terminal_import_source','Укажите источник каждого файла.');
        $documentId=terminal_invoice_id($selection['document']??null);
        $document=$documentId===$id ? $main : terminal_invoice_import_document($documentId);
        if ($document['box_id']!==$main['box_id'] || ($document['message_id']!==$main['message_id']
                && ($main['partner']===null || $document['partner']!==$main['partner']))) {
            throw new ApiError('terminal_import_source','Приложение не относится к ящикам основного счёта.',409);
        }
        $file=terminal_invoice_import_file($document,$selection);
        $unique=$file['box'].$file['message'].$file['entity'];
        if (isset($seen[$unique])) throw new ApiError('terminal_import_source','Файл указан дважды.');
        $seen[$unique]=true;
        $bytes=terminal_invoice_read_archive($file);
        $text=terminal_invoice_import_text($bytes,$file['mime']);
        if ($index===0 && !terminal_invoice_import_header($source,$bytes,$file['mime'],$text,$main['currency'])) {
            throw new ApiError('terminal_import_source','ИНН, номер, дата, валюта или итог счёта не подтверждены оригиналом.',409);
        }
        if ($document['message_id']!==$main['message_id'] && (!preg_match('/(?<!\p{L})'.preg_quote($number,'/').'(?![\p{L}\d])/ui',$text)
                || !preg_match('/(?<!\d)'.$source['sellerInn'].'(?!\d)/',$text))) {
            throw new ApiError('terminal_import_source','Отдельное приложение не подтверждает номер счёта и ИНН поставщика.',409);
        }
        $files[]=$file+['sha256'=>hash('sha256',$bytes)];
        $contents[]=[$bytes,$file['mime'],$text];
    }
    $lines=terminal_invoice_import_lines($source,$contents);
    $identity=hash('sha256',wjson([$source['sellerInn'],$source['buyerInn'],mb_strtoupper($number),$date]));
    return ['document'=>$id,'terminal'=>$terminal,'number'=>$number,'date'=>$date,'amount'=>$amount,'identity'=>$identity,
        'sellerInn'=>$source['sellerInn'],'buyerInn'=>$source['buyerInn'],'files'=>$files,'lines'=>$lines,
        'locations'=>$locations,'contents'=>array_column($contents,0)];
}

function terminal_invoice_save_import(array $invoice,bool $check): array {
    $existing=wquery('SELECT * FROM terminal_invoice_documents WHERE document_id=? OR identity_hash=?',
        [$invoice['document'],$invoice['identity']])->fetchAll();
    if ($existing) {
        $row=$existing[0];
        $lines=terminal_invoice_lines($row);
        $stored=json_decode($row['source_files'],true,16,JSON_THROW_ON_ERROR);
        if (count($existing)!==1 || $row['identity_hash']!==$invoice['identity']
            || (int)$row['terminal_id']!==$invoice['terminal'] || (int)$row['total_minor']!==$invoice['amount']
            || array_column($stored,'sha256')!==array_column($invoice['files'],'sha256')
            || wjson(array_map(static function(array $line): array { ksort($line); return $line; },$lines))
                !==wjson(array_map(static function(array $line): array { ksort($line); return $line; },$invoice['lines']))) {
            throw new ApiError('terminal_import_conflict','Такой счёт уже есть с другими данными. Сохранённая сверка не изменена.',409);
        }
        if (!$check) foreach ($invoice['files'] as $index=>$file) terminal_invoice_store_original($file['sha256'],$invoice['contents'][$index]);
        return ['document'=>$invoice['document'],'id'=>(int)$row['id'],'result'=>'existing'];
    }
    if ($check) return ['document'=>$invoice['document'],'result'=>'valid'];
    wquery("INSERT INTO terminal_invoice_documents (document_id,identity_hash,terminal_id,seller_inn,buyer_inn,invoice_number,
        invoice_date,total_minor,source_files,source_lines,linked_trips) VALUES(?,?,?,?,?,?,?,?,?,?,'{}')",
        [$invoice['document'],$invoice['identity'],$invoice['terminal'],$invoice['sellerInn'],$invoice['buyerInn'],
            $invoice['number'],$invoice['date'],$invoice['amount'],wjson($invoice['files']),wjson($invoice['lines'])]);
    $id=(int)workspace_db()->lastInsertId();
    wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?)',['terminal_invoice_locations_'.$id,wjson($invoice['locations'])]);
    foreach ($invoice['files'] as $index=>$file) terminal_invoice_store_original($file['sha256'],$invoice['contents'][$index]);
    return ['document'=>$invoice['document'],'id'=>$id,'result'=>'inserted'];
}
