<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';

const DIADOC_RATE_MGS_INN='4711006078';
const DIADOC_RATE_MGS_NUMBER='/\AМГС([0-9]{8})\z/u';
const DIADOC_RATE_CONFLICTING_ORIGINAL='Есть разные оригиналы счёта с теми же реквизитами. Проверьте покупателя.';
const DIADOC_RATE_REVOCATION_PENDING='Ожидается аннулирование';
// The counterparty box ID is normalized in carrier_inbox_partner_expr().
const DIADOC_RATE_MGS_BOX_HASH='3ad1d79dab1aef85390dab3fe3f2e4d5fd9aa10289ab449ba555131f1a9c6c7c';

function diadoc_rate_terminal_series_reference(array $row,array $printed): ?array {
    $number=mb_strtoupper(trim((string)($row['document_number']??'')));
    if (($row['document_type']??null)!=='ProformaInvoice' || ($row['seller_inn']??null)!==DIADOC_RATE_MGS_INN
        || !empty($row['seller_conflict']) || !empty($row['revoked'])
        || hash('sha256',(string)($row['partner']??''))!==DIADOC_RATE_MGS_BOX_HASH
        || count($printed)!==1 || !preg_match(DIADOC_RATE_MGS_NUMBER,$number,$parts)) return null;
    $date=workspace_carrier_register_date($row['provider_document_date']??null);
    $short=ltrim($parts[1],'0');
    $heading=reset($printed);
    $expected=diadoc_invoice_register_meta_total($row);
    if ($date===null || $short==='' || $heading['number']!==$short || $heading['date']!==$date
        || $expected===null || $expected<=0) return null;

    static $confirmed=[];
    $key=implode('|',[$row['box_id']??'',$row['message_id']??'',$row['entity_id']??'',$row['archive_version']??'',$number,$date,$expected]);
    if (isset($confirmed[$key])) return $confirmed[$key];
    $filename='Счет на оплату покупателю (Диадок) № '.$number.' от '.(new DateTimeImmutable($date))->format('d.m.Y').'.pdf';
    $original=diadoc_separate_register_original($row,DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT);
    if ($original===null || $original['name']!==$filename || !diadoc_invoice_is_pdf($original['bytes'])) return null;
    // The total can be on the final page. Zero lets pdftotext read through the end of the original.
    $text=diadoc_register_pdf_text($original['bytes'],'-layout',0,hrtime(true)+2_000_000_000);
    $facts=diadoc_original_invoice_text($text);
    $references=diadoc_invoice_printed_references($text);
    if ($facts['contrary'] || $facts['sellers']!==[DIADOC_RATE_MGS_INN] || diadoc_invoice_payable_total($text)!==$expected
        || count($references)!==1 || !isset($references[$short."\0".$date])) return null;

    return $confirmed[$key]=['number'=>$number,'date'=>$date];
}

function diadoc_rate_currency_value(mixed $value): ?bool {
    if ($value===null || $value==='') return null;
    if (!is_string($value) && !is_int($value)) return false;
    $value=mb_strtoupper(trim((string)$value));
    if ($value==='') return null;
    return preg_match('/\A(?:643|RUB|RUR|₽|РУБ\.?|РУБЛЬ|РУБЛИ|РУБЛЯ|РУБЛЕЙ|РОССИЙСКИЙ РУБЛЬ|РОССИЙСКИЕ РУБЛИ)\z/uD',$value)===1;
}

function diadoc_rate_currency_merge(?bool ...$values): ?bool {
    if (in_array(false,$values,true)) return false;
    return in_array(true,$values,true) ? true : null;
}

function diadoc_rate_currency_metadata(array $row): ?bool {
    $codes=['currency','currencycode','currencyname','currencyid','currencyiso','валюта','кодвалюты'];
    $currency=null;
    foreach (['proforma_metadata','document_metadata'] as $field) {
        $items=json_decode($row[$field]??'null',true);
        if (!is_array($items)) continue;
        foreach ($items as $key=>$value) {
            if (is_int($key) && is_array($value)) {
                $key=(string)($value['Key']??'');
                $value=$value['Value']??null;
            }
            $name=mb_strtolower(str_replace(['_',' ','-'],'',(string)$key));
            if (in_array($name,$codes,true)) $currency=diadoc_rate_currency_merge($currency,diadoc_rate_currency_value($value));
        }
    }
    return $currency;
}

function diadoc_rate_currency_text(string $text): ?bool {
    $code='(?:[A-Z]{3}|[₽$€£¥]|(?:российский\h+рубль|российские\h+рубли|руб(?:\.|ль|ли|ля|лей)?|доллар(?:ы|ов)?(?:\h+США)?|долл\.?|евро|тенге|юан(?:ь|ей|я)|сом(?:ов)?))';
    $patterns=[
        '/(?:^|\R|\h{2,})\h*валюта(?:\h+(?:документа|сч[её]та|платежа))?\h*[:=,]?\h*('.$code.'|[0-9]{3})(?![\p{L}\d])/imu',
        '/(?:^|\R|\h{2,})(?:итого|всего(?:\h+к\h+оплате)?|к\h+оплате|цена|сумма)(?:\h+(?:с\h+НДС|без\h+НДС|к\h+оплате))?'
            .'\h*[:,]?\h*(?:[+\-]?\d[\d\h.,]*\h*)?('.$code.')(?![\p{L}\d])/imu',
        '/(?:^|\R|\h{2,})\h*всего\h+наименований\h+\d+\h*[,;]?\h*на\h+сумму\h+\d[\d\h.,]*\h*('.$code.')(?![\p{L}\d])/imu',
        '/(?:^|\R)\h*[\p{L}\h-]{3,250}\h+(рубль|рубля|рублей)\h+\d{1,2}\h+копе(?:йка|йки|ек)(?!\p{L})/imu',
        '/\d(?:[.,]\d{2})?\h*([₽$€£¥])(?:\h|$)/mu',
    ];
    $currency=null;
    foreach ($patterns as $pattern) {
        preg_match_all($pattern,$text,$found);
        foreach ($found[1]??[] as $value) $currency=diadoc_rate_currency_merge($currency,diadoc_rate_currency_value($value));
    }
    return $currency;
}

function diadoc_rate_currency_xml(DOMElement $invoice): ?bool {
    if ($invoice->namespaceURI===DIADOC_COMMERCEML_NAMESPACE) {
        return diadoc_rate_currency_value(diadoc_commerceml_value(diadoc_commerceml_xpath($invoice->ownerDocument),'c:Валюта',$invoice));
    }
    $xpath=new DOMXPath($invoice->ownerDocument);
    $nodes=$xpath->query('@Currency | @CurrencyCode | ./*[local-name()="Currency" or local-name()="CurrencyCode"]'
        .' | .//*[local-name()="ДенИзм"]/@КодОКВ | .//*[local-name()="ДенИзм"]/@НаимОКВ'
        .' | .//*[local-name()="ДенИзм"]/*[local-name()="КодОКВ"]',$invoice);
    $currency=null;
    foreach ($nodes as $node) $currency=diadoc_rate_currency_merge($currency,diadoc_rate_currency_value($node->nodeValue));
    return $currency;
}

function diadoc_rate_currency_original(array $row,?int $budgetDeadline=null): ?bool {
    return DiadocPdfIndex::reading(static function() use ($row,$budgetDeadline): ?bool {
        $currency=diadoc_rate_indexed_currency($row,$budgetDeadline);
        return DiadocPdfIndex::incomplete() ? null : $currency;
    });
}

function diadoc_rate_indexed_currency(array $row,?int $budgetDeadline): ?bool {
    $structured=diadoc_rate_currency_metadata($row);
    if ($structured===false) return false;
    $file=diadoc_separate_register_original($row,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    if ($file===null) return $structured;
    $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
    $bytes=$file['bytes'];
    $printed=null;
    if ($ext==='pdf' && diadoc_invoice_is_pdf($bytes)) {
        $deadline=min($budgetDeadline??PHP_INT_MAX,hrtime(true)+2_000_000_000);
        $printed=diadoc_rate_currency_text(diadoc_register_pdf_text($bytes,'-raw',10,$deadline));
        if ($printed!==false && hrtime(true)<$deadline) {
            $printed=diadoc_rate_currency_merge($printed,
                diadoc_rate_currency_text(diadoc_register_pdf_text($bytes,'-layout',10,$deadline)));
        }
    } elseif ($ext==='xml' && strlen($bytes)<=DIADOC_PRESENTATION_XML_BYTES) {
        $invoice=diadoc_invoice_presentation_xml($bytes);
        if ($invoice!==null) $printed=diadoc_rate_currency_xml($invoice);
    } elseif (in_array($ext,['xls','xlsx'],true)) {
        $truncated=false;
        try {
            $book=$ext==='xlsx' ? diadoc_invoice_presentation_xlsx($bytes,$truncated)
                : (($workbook=diadoc_invoice_presentation_workbook_stream($bytes))===null ? []
                    : diadoc_invoice_presentation_xls($workbook,$truncated));
        } catch (ApiError) {
            return $structured;
        }
        foreach ($book as $sheet) {
            foreach ($sheet['rows']??[] as $rowCells) {
                $text=implode(' ',$rowCells);
                $printed=diadoc_rate_currency_merge($printed,diadoc_rate_currency_text($text));
            }
        }
        if ($truncated && $printed!==false) $printed=null;
    }
    return diadoc_rate_currency_merge($structured,$printed);
}

function diadoc_rate_currency_marker_path(array $row): string {
    $metadata=diadoc_rate_currency_metadata($row);
    $version=($row['document_type']??null)==='XmlProformaInvoice' ? 'v3' : 'v2';
    return diadoc_invoice_presentation_index_path($row).'.rate-currency-'.$version.'-'.($metadata===null ? 'unknown' : (int)$metadata);
}

function diadoc_rate_currency_marker(array $row): string|false {
    return @file_get_contents(diadoc_rate_currency_marker_path($row),false,null,0,1);
}

function diadoc_rate_cached_currency(array $row): ?bool {
    return match (diadoc_rate_currency_marker($row)) {
        '1'=>true,
        '0'=>false,
        default=>diadoc_rate_currency_metadata($row)===false ? false : null,
    };
}

function diadoc_rate_store_currency_marker(array $row,?bool $currency): bool {
    // The marker is derived from the archive and current currency metadata. The posting path still checks the original.
    $path=diadoc_rate_currency_marker_path($row);
    $folder=dirname($path);
    return !empty($row['archive_version']) && (is_dir($folder) || @mkdir($folder,0700,true) || is_dir($folder))
        && @file_put_contents($path,$currency===null ? '?' : (string)(int)$currency,LOCK_EX)===1;
}

function diadoc_rate_preview_currency(array $row,bool $checkOriginal): ?bool {
    if (!$checkOriginal) return diadoc_rate_currency_marker($row)==='1' ? true : null;
    $currency=diadoc_rate_currency_original($row);
    diadoc_rate_store_currency_marker($row,$currency);
    return $currency;
}

function diadoc_rate_conflicting_original(array $row,?string $inn,array $directories): bool {
    return isset(diadoc_rate_conflicting_originals([[$row,$inn]],$directories)[$row['id']]);
}

function diadoc_rate_original_identity(array $row,array $original,string $inn): ?array {
    if (diadoc_rate_currency_metadata($row)===false) return null;
    $reference=diadoc_rate_reference($row,false);
    if ($reference===null) return null;
    $format=strtolower(pathinfo($original['name']??'',PATHINFO_EXTENSION));
    $bytes=$original['bytes'];
    if ($format==='xml' && is_string($bytes)) {
        return diadoc_rate_xml_original_identity($bytes,$reference,$inn);
    }
    if ($format!=='pdf' || !$bytes instanceof DiadocPdfReading || !$bytes->valid()) return null;

    // Lists and approval checks use the index built during sync. A missing PDF
    // proof keeps the conflict open instead of reading or OCRing the original here.
    require_once __DIR__.'/WorkspaceTerminalInvoiceServiceRecognition.php';
    require_once __DIR__.'/WorkspaceDiadocInvoiceSupport.php';
    $identity=null;
    $buyers=[];
    $buyerPattern='/(?:^|\h+)\h*(?:покупатель|заказчик)\b'
        .'(?:(?!(?:^|\h+)\h*(?:покупатель|заказчик|поставщик|продавец|основание|№\h+товары)\b).)*?'
        .'\bИНН\h*[:№]?\h*(\d{10}|\d{12})(?!\d)/msiu';
    foreach (['-layout','-raw','-ocr'] as $mode) {
        $text=preg_replace('/\R/u',"\n",$bytes->text($mode,1))??'';
        preg_match_all($buyerPattern,mb_substr($text,0,5000),$labels);
        foreach ($labels[1]??[] as $buyer) $buyers[$buyer]=true;
        if (count($buyers)>1) return null;
        $holder=diadoc_invoice_support_pdf_holder($text,$inn);
        if ($holder===null) continue;
        if ($holder['number']!==$reference['number'] || $holder['date']!==$reference['date'] || $holder['total']<=0
            || !isset($buyers[$holder['buyer']])) return null;
        $proof=$reference+['buyer'=>$holder['buyer'],'total'=>$holder['total']];
        if ($identity!==null && $identity!==$proof) return null;
        $identity=$proof;
    }
    return $identity===null ? null : ['format'=>'pdf','proof'=>$identity];
}

function diadoc_rate_xml_original_identity(string $bytes,array $reference,string $inn): ?array {
    if (strlen($bytes)>DIADOC_PRESENTATION_XML_BYTES) return null;
    $invoice=diadoc_invoice_presentation_xml($bytes);
    if ($invoice===null || diadoc_rate_currency_xml($invoice)!==true) return null;
    if ($invoice->namespaceURI===DIADOC_COMMERCEML_NAMESPACE) {
        if (diadoc_commerceml_invoice_reference($invoice)!==$reference
            || diadoc_commerceml_party_inns($invoice,'Продавец')!==[$inn]) return null;
        $buyers=diadoc_commerceml_party_inns($invoice,'Покупатель');
        $buyer=count($buyers)===1 ? $buyers[0] : null;
        $total=diadoc_invoice_register_minor(diadoc_commerceml_value(diadoc_commerceml_xpath($invoice->ownerDocument),'c:Сумма',$invoice));
    } else {
        $xpath=new DOMXPath($invoice->ownerDocument);
        $formal=$xpath->query('/*[local-name()="Файл"]/*[local-name()="Документ" and @*[local-name()="КНД"]="1110379"]/*[local-name()="СодСч"]');
        if ($invoice->namespaceURI!==null || $formal->length!==1 || !$formal->item(0)->isSameNode($invoice)
            || mb_strtoupper(trim($invoice->getAttribute('НомерДок')))!==$reference['number']
            || workspace_carrier_register_date($invoice->getAttribute('ДатаДок'))!==$reference['date']) return null;
        $partyInn=static function(string $role) use ($xpath,$invoice): ?string {
            $nodes=$xpath->query('./*[local-name()="'.$role.'"]/*[local-name()="ИдСв"]/*'
                .'/@*[local-name()="ИННЮЛ" or local-name()="ИННФЛ"]',$invoice);
            return $nodes->length===1 ? diadoc_original_invoice_inn($nodes->item(0)->nodeValue) : null;
        };
        if ($partyInn('СвПрод')!==$inn) return null;
        $buyer=$partyInn('СвПокуп');
        $amounts=$xpath->query('./*[local-name()="ВсегоОпл"]/@*[local-name()="СтТовУчНалВсего"]',$invoice);
        $total=$amounts->length===1 ? diadoc_invoice_register_minor($amounts->item(0)->nodeValue) : null;
    }
    return $buyer!==null && $total!==null && $total>0
        ? ['format'=>'xml','proof'=>$reference+['buyer'=>$buyer,'total'=>$total]] : null;
}

function diadoc_rate_original_received_ticks(array $row): ?int {
    $ticks=filter_var($row['delivery_ticks']??null,FILTER_VALIDATE_INT);
    return $ticks!==false && $ticks>621355968000000000 ? $ticks : null;
}

function diadoc_rate_original_version_order(array $originals): array {
    $identity=null;
    $ranks=[];
    $untimed=[];
    foreach ($originals as $id=>$item) {
        $proof=$item['identity']['proof']??null;
        if ($proof===null) return [];
        unset($proof['total']);
        if ($identity!==null && $identity!==$proof) return [];
        $identity=$proof;
        if ($item['received']===null) $untimed[]=$id;
        else $ranks[$id]=[$item['received'],$item['member']??-1,-$id];
    }
    arsort($ranks);
    $order=array_keys($ranks);
    if (count($originals)<2) return [];
    $latest=$order[0]??null;
    foreach (array_slice($order,1) as $id) {
        if ($ranks[$id][0]!==$ranks[$latest][0]) break;
        $candidate=$originals[$id];
        $current=$originals[$latest];
        // A message delivers all its attachments at once. Only use the archive
        // order for copies with the same total in that exact message.
        if (($current['member']??-1)<=($candidate['member']??-1) || ($candidate['member']??-1)<0
            || $candidate['identity']['proof']['total']!==$current['identity']['proof']['total']) return [];
        foreach (['box_id','message_id','archive_version'] as $field) {
            if (empty($current['row'][$field]) || $current['row'][$field]!==($candidate['row'][$field]??null)) return [];
        }
    }
    if (!$untimed) return $order;

    // Insert untimed records by local import order while keeping verified deliveries in their order.
    rsort($untimed,SORT_NUMERIC);
    $merged=[];
    $known=0;
    foreach ($untimed as $id) {
        while (isset($order[$known]) && $order[$known]>$id) {
            $merged[]=$order[$known++];
        }
        $merged[]=$id;
    }
    return array_merge($merged,array_slice($order,$known));
}

function diadoc_rate_original_version_note(array $originals,array $order): array {
    $latest=$originals[$order[0]];
    $previous=$originals[$order[1]];
    $earlier=[$previous];
    if ($previous['received']!==null) {
        foreach (array_slice($order,2) as $id) {
            $candidate=$originals[$id];
            if ($candidate['received']===null) continue;
            if ($candidate['received']!==$previous['received']) break;
            $earlier[]=$candidate;
        }
    }
    $received=$latest['received']===null ? null
        : (new DateTimeImmutable('@'.(intdiv($latest['received'],10000000)-62135596800)))
            ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
    $totals=array_unique(array_map(static fn(array $item): int=>$item['identity']['proof']['total'],$earlier));
    $digests=array_unique(array_column($earlier,'digest'));
    return [
        'received'=>$received,
        'previousMinor'=>count($totals)===1 ? reset($totals) : null,
        'currentMinor'=>$latest['identity']['proof']['total'],
        'sameFile'=>$digests===[$latest['digest']],
        'sameArrival'=>$latest['received']!==null && $previous['received']===$latest['received']
            && $previous['row']['message_id']===$latest['row']['message_id'],
    ];
}

function diadoc_rate_original_work_history(array $ids): array {
    if (!$ids) return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $tables=['diadoc_invoice_approvals'=>0];
    if (diadoc_invoice_workflow_storage_ready()) $tables['diadoc_invoice_workflow']=1;
    if (diadoc_rate_storage_ready()) $tables['diadoc_invoice_rate_postings']=1;
    $queries=[];
    foreach ($tables as $table=>$protectsVersion) {
        $queries[]="SELECT document_id, $protectsVersion AS protects_version FROM $table WHERE document_id IN ($slots)";
    }
    $history=[];
    $parameters=array_merge(...array_fill(0,count($tables),$ids));
    foreach (wquery(implode(' UNION ', $queries),$parameters)->fetchAll() as $row) {
        $id=$row['document_id'];
        $history[$id]=!empty($history[$id]) || (bool)$row['protects_version'];
    }
    return $history;
}

function diadoc_rate_original_selection(array $documents,array $directories,bool $explainConflicts=false): array {
    return DiadocPdfIndex::reading(static fn(): array=>diadoc_rate_original_groups($documents,$directories,$explainConflicts));
}

function diadoc_rate_conflicting_originals(array $documents,array $directories): array {
    return diadoc_rate_original_selection($documents,$directories)['conflicts'];
}

function diadoc_rate_original_groups(array $documents,array $directories,bool $explainConflicts=false): array {
    $targets=$references=$inns=$series=$copies=[];
    foreach ($documents as [$row,$inn]) {
        if ($inn===null || ($reference=diadoc_rate_reference($row))===null) continue;
        $referenceKey=$reference['number']."\0".$reference['date'];
        $targets[$inn."\0".$referenceKey][$row['id']]=$row;
        $references[$referenceKey]=true;
        $inns[$inn]=$inn;
        if ($inn===DIADOC_RATE_MGS_INN && preg_match(DIADOC_RATE_MGS_NUMBER,$reference['number'])===1) {
            $series[$reference['number']]=$reference['number'];
        }
    }
    $result=['conflicts'=>[],'revocationPending'=>[],'aliases'=>[],'previews'=>[],'versions'=>[]];
    if (!$targets) return $result;

    if ($series) {
        // A newly mirrored copy may have no current recognition row yet.
        $partner=carrier_inbox_partner_expr();
        $slots=implode(',',array_fill(0,count($series),'?'));
        $sameSeries=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_number,m.archive_version,
                d.payload->>'$.DocumentDate' AS provider_document_date
            FROM diadoc_documents d LEFT JOIN diadoc_messages m USING (box_id,message_id)
            WHERE d.document_type='ProformaInvoice' AND d.document_number IN ($slots) AND SHA2($partner,256)=?
            AND COALESCE(d.payload->>'$.RevocationStatus','')<>'RevocationAccepted' AND ".diadoc_original_invoice_candidate_condition(),
            [...array_values($series),DIADOC_RATE_MGS_BOX_HASH]);
        foreach ($sameSeries as $candidate) {
            $key=DIADOC_RATE_MGS_INN."\0".mb_strtoupper(trim($candidate['document_number']))."\0"
                .workspace_carrier_register_date($candidate['provider_document_date']);
            if (isset($targets[$key])) $copies[$key][$candidate['id']]=$candidate;
        }
    }
    $boxes=$parties=[];
    $slots=implode(',',array_fill(0,count($inns),'?'));
    // Load recognized supplier candidates once, independently of list search, page or category.
    foreach (wquery(diadoc_invoice_catalog_query(point:true)." AND (r.seller_inn IN ($slots) OR r.seller_inn IS NULL)",
        array_values($inns))->fetchAll() as $candidate) {
        if (!empty($candidate['revoked']) || !empty($candidate['seller_conflict'])) continue;
        // A conflicting copy must not escape the duplicate check by failing the original proof.
        $number=mb_strtoupper(trim($candidate['document_number']??''));
        $seriesKey=isset($series[$number]) && $candidate['document_type']==='ProformaInvoice'
            ? DIADOC_RATE_MGS_INN."\0".$number."\0".workspace_carrier_register_date($candidate['provider_document_date']??null)
            : '';
        $reference=diadoc_rate_reference($candidate,isset($series[$number]));
        $referenceKey=$reference===null ? '' : $reference['number']."\0".$reference['date'];
        if (!isset($references[$referenceKey]) && !isset($targets[$seriesKey])) continue;
        [$party,$seller]=diadoc_invoice_catalog_party($candidate,$directories,$boxes);
        if ($seller===null || !isset($inns[$seller])) continue;
        $parties[$candidate['id']]=$party;
        if ($seller===DIADOC_RATE_MGS_INN && isset($targets[$seriesKey])) $copies[$seriesKey][$candidate['id']]??=$candidate;
        if ($referenceKey!=='') {
            $key=$seller."\0".$referenceKey;
            if (isset($targets[$key])) $copies[$key][$candidate['id']]??=$candidate;
        }
    }

    $resolved=$groupIds=$preferredGroups=[];
    foreach ($targets as $key=>$rows) {
        $versions=$rows+($copies[$key]??[]);
        if (count($versions)<2) continue;
        $groupIds+=array_fill_keys(array_keys($versions),true);
        $inn=strstr($key,"\0",true);
        $originals=[];
        foreach ($versions as $id=>$row) {
            $original=diadoc_separate_register_original($row,DIADOC_PRESENTATION_WORKBOOK_BYTES);
            $originals[$id]=[
                'digest'=>$original===null ? null : diadoc_invoice_content_digest($original['bytes']),
                'identity'=>$original===null ? null : diadoc_rate_original_identity($row,$original,$inn),
                'member'=>$original['member']??null,
                'received'=>diadoc_rate_original_received_ticks($row),
                'row'=>$row,
            ];
        }
        $categories=array_intersect_key($parties,$versions);
        $order=count($categories)===count($versions) && count(array_unique($categories))===1
            && in_array(reset($categories),['carriers','terminals'],true)
            ? diadoc_rate_original_version_order($originals) : [];
        $preferred=$order[0]??null;
        if ($preferred!==null) {
            foreach (array_keys($versions) as $id) {
                $preferredGroups[$id]=$id;
            }
        }
        $resolved[]=[$rows,$originals,$order];
    }

    $history=diadoc_rate_original_work_history(array_keys($groupIds));
    $protected=array_filter($history);
    $approvalsToCheck=array_diff_key($history,$protected);
    $decisionIds=array_keys($preferredGroups+$approvalsToCheck);
    $active=[];
    if ($decisionIds) {
        $slots=implode(',',array_fill(0,count($decisionIds),'?'));
        $exclusions=diadoc_invoice_exclusions();
        foreach (wquery(diadoc_invoice_catalog_query(point:true,approval:true,visibility:true,manualAssignment:true)
            ." AND d.id IN ($slots)",$decisionIds)->fetchAll() as $row) {
            [$party,$seller]=diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions);
            $id=$row['id'];
            // Only a current decision can exempt an ambiguous version from the conflict.
            if (isset($approvalsToCheck[$id]) && diadoc_invoice_approval_current($row,$party,$seller)) {
                $protected[$id]=true;
            }
            if (isset($preferredGroups[$id]) && in_array($party,['carriers','terminals'],true)
                && empty($row['archive_pending']) && !$row['revoked'] && !$row['review_revoked']
                && !diadoc_invoice_catalog_matches_archive_version($row)) {
                $active[$id]=$party;
            }
        }
    }

    $pendingRevocations=$explainConflicts ? array_filter(
        diadoc_invoice_workflow_records(array_keys(array_intersect_key($protected,$preferredGroups))),
        static fn(array $workflow): bool=>$workflow['state']==='revoke_pending') : [];
    foreach ($resolved as [$rows,$originals,$order]) {
        $preferred=$order[0]??null;
        $categories=array_intersect_key($active,$originals);
        if ($preferred!==null && count($categories)===count($originals) && count(array_unique($categories))===1) {
            $blockedBy=array_intersect_key(array_diff_key($originals,[$preferred=>true]),$protected);
            if (!$blockedBy) {
                $result['versions'][$preferred]=diadoc_rate_original_version_note($originals,$order);
                foreach (array_slice($order,1) as $id) {
                    $result['aliases'][$id]=$preferred;
                    $result['previews'][$preferred][]=$originals[$id];
                }
                continue;
            }
            if (isset($rows[$preferred]) && !isset($protected[$preferred]) && !array_diff_key($blockedBy,$pendingRevocations)) {
                $result['revocationPending'][$preferred]=true;
            }
        }
        // A group without a proven current version must not create another
        // transfer. Any earlier transfer keeps its existing workflow.
        foreach (array_keys($rows) as $id) {
            if (!isset($protected[$id])) $result['conflicts'][$id]=true;
        }
    }
    return $result;
}
