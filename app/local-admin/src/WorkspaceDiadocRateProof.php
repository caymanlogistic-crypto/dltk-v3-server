<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';

const DIADOC_RATE_MGS_INN='4711006078';
const DIADOC_RATE_MGS_NUMBER='/\AМГС([0-9]{8})\z/u';
const DIADOC_RATE_CONFLICTING_ORIGINAL='Есть разные оригиналы счёта с теми же реквизитами. Проверьте покупателя.';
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

function diadoc_rate_conflicting_originals(array $documents,array $directories): array {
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
    if (!$targets) return [];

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
    $boxes=[];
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
        [, $seller]=diadoc_invoice_catalog_party($candidate,$directories,$boxes);
        if ($seller===null || !isset($inns[$seller])) continue;
        if ($seller===DIADOC_RATE_MGS_INN && isset($targets[$seriesKey])) $copies[$seriesKey][$candidate['id']]??=$candidate;
        if ($referenceKey!=='') {
            $key=$seller."\0".$referenceKey;
            if (isset($targets[$key])) $copies[$key][$candidate['id']]??=$candidate;
        }
    }

    $conflicts=$digests=[];
    $digest=static function(array $row) use (&$digests): ?string {
        $id=$row['id'];
        if (!array_key_exists($id,$digests)) {
            $original=diadoc_separate_register_original($row,DIADOC_PRESENTATION_WORKBOOK_BYTES);
            $digests[$id]=$original===null ? null : diadoc_invoice_content_digest($original['bytes']);
        }
        return $digests[$id];
    };
    foreach ($targets as $key=>$rows) {
        foreach ($rows as $id=>$row) {
            foreach ($copies[$key]??[] as $copyId=>$candidate) {
                if ($id===$copyId) continue;
                $original=$digest($row);
                if ($original===null || $original!==$digest($candidate)) {
                    $conflicts[$id]=true;
                    break;
                }
            }
        }
    }
    return $conflicts;
}
