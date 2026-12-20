<?php
declare(strict_types=1);

const DIADOC_RATE_MGS_INN='4711006078';
const DIADOC_RATE_MGS_NUMBER='/\AМГС([0-9]{8})\z/u';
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
    if ($original===null || $original['name']!==$filename || !str_starts_with($original['bytes'],'%PDF-')) return null;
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
    $structured=diadoc_rate_currency_metadata($row);
    if ($structured===false) return false;
    $file=diadoc_separate_register_original($row,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    if ($file===null) return $structured;
    $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
    $bytes=$file['bytes'];
    $printed=null;
    if ($ext==='pdf' && str_starts_with($bytes,'%PDF-')) {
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
    $reference=diadoc_rate_reference($row);
    if ($inn===null || $reference===null) return false;
    $mgsSeries=$inn===DIADOC_RATE_MGS_INN && preg_match(DIADOC_RATE_MGS_NUMBER,$reference['number'])===1;
    $copies=[];
    if ($mgsSeries) {
        // A newly mirrored copy may have no current recognition row yet.
        $partner=carrier_inbox_partner_expr();
        $sameSeries=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_number,m.archive_version,
                d.payload->>'$.DocumentDate' AS provider_document_date
            FROM diadoc_documents d LEFT JOIN diadoc_messages m USING (box_id,message_id)
            WHERE d.id<>? AND d.document_type='ProformaInvoice' AND d.document_number=? AND SHA2($partner,256)=?
            AND COALESCE(d.payload->>'$.RevocationStatus','')<>'RevocationAccepted' AND ".diadoc_original_invoice_candidate_condition(),
            [$row['id'],$reference['number'],DIADOC_RATE_MGS_BOX_HASH]);
        foreach ($sameSeries as $candidate) {
            if (mb_strtoupper(trim($candidate['document_number']))===$reference['number']
                && workspace_carrier_register_date($candidate['provider_document_date'])===$reference['date']) {
                $copies[$candidate['id']]=$candidate;
            }
        }
    }
    $boxes=[];
    // Let MySQL join recognized supplier candidates to their documents by primary key.
    foreach (wquery(diadoc_invoice_catalog_query(point:true).' AND d.id<>? AND (r.seller_inn=? OR r.seller_inn IS NULL)',
        [$row['id'],$inn])->fetchAll() as $candidate) {
        // A conflicting copy must not escape the duplicate check by failing the original proof.
        $claimsSameNumber=$mgsSeries && ($candidate['document_type']??null)==='ProformaInvoice'
            && mb_strtoupper(trim($candidate['document_number']??''))===$reference['number']
            && workspace_carrier_register_date($candidate['provider_document_date']??null)===$reference['date'];
        if (isset($copies[$candidate['id']]) || !empty($candidate['revoked']) || !empty($candidate['seller_conflict'])
            || (!$claimsSameNumber && diadoc_rate_reference($candidate)!==$reference)) continue;
        [, $seller]=diadoc_invoice_catalog_party($candidate,$directories,$boxes);
        if ($seller===$inn) $copies[$candidate['id']]=$candidate;
    }
    if (!$copies) return false;
    $original=diadoc_separate_register_original($row,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    if ($original===null) return true;
    $digest=hash('sha256',$original['bytes']);
    foreach ($copies as $copy) {
        $file=diadoc_separate_register_original($copy,DIADOC_PRESENTATION_WORKBOOK_BYTES);
        if ($file===null || hash('sha256',$file['bytes'])!==$digest) return true;
    }
    return false;
}
