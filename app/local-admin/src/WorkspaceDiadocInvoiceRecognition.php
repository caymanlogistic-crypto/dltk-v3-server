<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoices.php';
require_once __DIR__.'/WorkspaceDiadocInvoicePresentation.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceRegisters.php';

const DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION=10;
const MANUAL_INVOICE_BOX='00000000000040008000000000000001';
const DIADOC_ORIGINAL_INVOICE_SUPPORTED_VERSION=5;
const DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT=24_000_000;
const DIADOC_ORIGINAL_INVOICE_HEADING='~^\h*(сч[её]т[ .:\t]*(?:на\h+оплату\b|(?:№|N(?:o\.?)?)\h*'
    .'[\p{L}\d./-]+\h*(?:от\h+\d|$))[^\r\n]{0,135})~miu';
const DIADOC_ORIGINAL_OTHER_HEADING='~^\h*(?:акт\b|универсальный передаточный документ\b|УПД\b|сч[её]т[\h-]*фактура\b'
    .'|реестр\b|накладная\b|договор\b|заявк[аи]\b|плат[её]жное поручение\b)~miu';
const DIADOC_ORIGINAL_SELLER_LABEL='(?:поставщик|продавец|исполнитель)';
const DIADOC_ORIGINAL_NEXT_PARTY='(?:покупатель|заказчик|грузополучатель|грузоотправитель|плательщик|поставщик|продавец|исполнитель)';

function diadoc_invoice_recognized_payable_sql(): string {
    return 'recognized.document_id=d.id AND recognized.archive_version=m.archive_version
        AND recognized.recognition_version BETWEEN '.DIADOC_ORIGINAL_INVOICE_SUPPORTED_VERSION.'
            AND '.DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION.'
        AND recognized.is_invoice=1';
}

function diadoc_invoice_payable_for_exclusion_sql(): string {
    $recognized=diadoc_invoice_recognized_payable_sql();
    return "(d.document_type IN ('ProformaInvoice','XmlProformaInvoice')
        OR (d.document_type='Nonformalized' AND EXISTS (
            SELECT 1 FROM diadoc_invoice_recognition recognized WHERE $recognized)))";
}

function diadoc_invoice_exclusion_source_sql(string $inn): string {
    $payable=diadoc_invoice_payable_for_exclusion_sql();
    $recognized=diadoc_invoice_recognized_payable_sql();
    $seller="(SELECT recognized.seller_inn FROM diadoc_invoice_recognition recognized
        WHERE $recognized AND recognized.seller_conflict=0)";
    return diadoc_invoice_exclusion_sql("CASE WHEN $payable THEN COALESCE($seller,$inn) END");
}

function diadoc_original_invoice_candidate_condition(): string {
    $types="'".implode("','",DIADOC_INVOICE_CONNECTION_DOCUMENT_TYPES)."'";
    return "d.document_direction='Inbound' AND (d.document_date>='".DIADOC_INVOICE_CONNECTION_FROM."'
        OR d.box_id='".MANUAL_INVOICE_BOX."')
        AND d.document_type IN ($types)
        AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
        AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')
        AND (d.document_type<>'Nonformalized' OR NOT EXISTS (
            SELECT 1 FROM diadoc_documents parent
            WHERE parent.box_id=d.box_id AND parent.message_id=d.message_id
                AND parent.entity_id=LOWER(REPLACE(d.payload->>'$.ParentEntityId','-',''))
                AND parent.document_direction='Inbound' AND parent.document_date>='".DIADOC_INVOICE_CONNECTION_FROM."'
                AND parent.document_type IN ('ProformaInvoice','XmlProformaInvoice')
                AND COALESCE(parent.payload->>'$.IsDeleted','false') NOT IN ('true','1')
                AND COALESCE(parent.payload->>'$.IsTest','false') NOT IN ('true','1')))";
}

function diadoc_original_invoice_inn(mixed $value): ?string {
    if (!is_string($value) && !is_int($value)) return null;
    $inn=preg_replace('/\s+/u','',(string)$value);
    return $inn!==null && preg_match('/^(?:\d{10}|\d{12})$/D',$inn) ? $inn : null;
}

function diadoc_original_invoice_metadata_sellers(array $payload): array {
    $metadata=$payload['Metadata']??[];
    if (!is_array($metadata)) return [];
    $inners=[diadoc_original_invoice_inn($metadata['SellerInn']??null)];
    foreach ($metadata as $item) {
        if (is_array($item) && ($item['Key']??null)==='SellerInn') $inners[]=diadoc_original_invoice_inn($item['Value']??null);
    }
    return array_values(array_unique(array_filter($inners)));
}

function diadoc_original_invoice_inn_checksum(string $inn): bool {
    $verify=static function(array $weights,int $digit) use ($inn): bool {
        $sum=0;
        foreach ($weights as $index=>$weight) $sum+=$weight*(int)$inn[$index];
        return $sum%11%10===(int)$inn[$digit];
    };
    return strlen($inn)===10 ? $verify([2,4,10,3,5,9,4,6,8],9)
        : $verify([7,2,4,10,3,5,9,4,6,8],10) && $verify([3,7,2,4,10,3,5,9,4,6,8],11);
}

function diadoc_original_invoice_payee(string $text,bool $beforeSeller=false): array {
    $section=$beforeSeller ? DIADOC_ORIGINAL_SELLER_LABEL : '(?:плательщик|покупатель|заказчик)';
    if (!preg_match('/^\h*'.$section.'\b/miu',$text,$nextParty,PREG_OFFSET_CAPTURE)) return [];
    $header=substr($text,0,$nextParty[0][1]);
    if (!preg_match('/^\h*получатель\b/miu',$header) || !preg_match('/^\h*банк\h+получателя\b/miu',$header)) return [];
    preg_match_all('/\bИНН\h*[:№]?\h*(\d{12}|\d{10})(?!\d)/iu',$header,$matches);
    $inns=array_values(array_unique($matches[1]));
    if (count($inns)!==1) return [];
    $inn=$inns[0];
    return diadoc_original_invoice_inn_checksum($inn) ? [$inn] : [];
}

function diadoc_original_invoice_text(string $text): array {
    $text=mb_substr(str_replace("\u{00a0}",' ',$text),0,7500,'UTF-8');
    $text=preg_replace('/\R/u',"\n",$text)??'';
    preg_match(DIADOC_ORIGINAL_INVOICE_HEADING,$text,$invoice,PREG_OFFSET_CAPTURE);
    preg_match(DIADOC_ORIGINAL_OTHER_HEADING,$text,$other,PREG_OFFSET_CAPTURE);
    $contrary=isset($other[0]) && (!isset($invoice[0]) || $other[0][1]<$invoice[0][1]);
    $printed=diadoc_invoice_printed_references($text);
    $numbered=count($printed)===1 ? reset($printed)['title'] : null;
    $heading=isset($invoice[1]) && !$contrary ? ($numbered??trim($invoice[1][0])) : null;
    $sellers=[];
    preg_match_all('~^\h*'.DIADOC_ORIGINAL_SELLER_LABEL.'\b(?<block>.*?)'
        .'(?=(?:^\h*|\h{2,})'.DIADOC_ORIGINAL_NEXT_PARTY.'\b|\h+'.DIADOC_ORIGINAL_NEXT_PARTY.'\b\h*[:(]|\z)~msiu',$text,$blocks);
    foreach ($blocks['block'] as $block) {
        $block=mb_substr($block,0,1000);
        preg_match_all('~ИНН\h*(?:/\h*КПП)?\h*[:№]?\s*(?:\(\h*'.DIADOC_ORIGINAL_SELLER_LABEL
            .'\h*\)\h*:?\h*)?(\d{12}|\d{10})(?!\d)~iu',$block,$found);
        array_push($sellers,...array_filter($found[1],'diadoc_original_invoice_inn_checksum'));
    }
    if (!$blocks['block'] && $heading!==null) $sellers=diadoc_original_invoice_payee($text);
    $sellers=array_values(array_unique($sellers));
    $register=$heading===null && count($sellers)<=1 ? diadoc_invoice_register_reference($text) : null;
    if ($register!==null) {
        $register['seller']=count($sellers)===1 ? $sellers[0] : null;
        $register['total']=diadoc_invoice_register_total($text);
    }
    return ['heading'=>$heading,'contrary'=>$contrary,'sellers'=>$sellers,'register'=>$register,'register_requested'=>diadoc_invoice_mentions_register($text),'payable_total'=>diadoc_invoice_payable_total($text),
        'printed_references'=>$printed,'readable'=>preg_match('/[\p{L}\d]{4}/u',$text)===1];
}

function diadoc_original_invoice_merge_pdf_text(array $facts,string $raw,bool $bankLayout): array {
    $other=diadoc_original_invoice_text($raw);
    $facts['register']??=$other['register'];
    $facts['register_requested']=$facts['register_requested'] || $other['register_requested'];
    $facts['payable_total']??=$other['payable_total'];
    $needsFallback=!$facts['sellers'] || !$facts['heading'];
    $facts['printed_references']+=$other['printed_references'];
    if (!$facts['contrary'] && !$other['contrary']) {
        $numbered=count($facts['printed_references'])===1 ? reset($facts['printed_references'])['title'] : null;
        $facts['heading']=$numbered??$facts['heading']??$other['heading'];
    }
    if ($bankLayout && count($facts['sellers'])<=1 && !$other['contrary'] && $other['sellers']
        && $other['sellers']===diadoc_original_invoice_payee($raw,beforeSeller:true)) {
        $facts['sellers']=$other['sellers'];
    } elseif ($needsFallback) {
        $facts['sellers']=array_values(array_unique([...$facts['sellers'],...$other['sellers']]));
    }
    return $facts;
}

function diadoc_original_invoice_xml(string $bytes): array {
    $facts=diadoc_original_invoice_text('');
    $xml=new DOMDocument();
    if (!@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype) return $facts;
    if (($commerce=diadoc_commerceml_invoice($xml))!==null) {
        $reference=diadoc_commerceml_invoice_reference($commerce);
        $heading=$reference===null ? 'Счёт на оплату' : 'Счёт на оплату № '.$reference['number'].' от '
            .(new DateTimeImmutable($reference['date']))->format('d.m.Y');
        $facts=diadoc_original_invoice_text($heading);
        $facts['sellers']=diadoc_commerceml_party_inns($commerce,'Продавец');
        $facts['readable']=true;
        $facts['commerceMl']=true;
        $xpath=diadoc_commerceml_xpath($xml);
        foreach ($xpath->query('c:Товары/c:Товар/c:Наименование',$commerce) as $position) {
            if (diadoc_invoice_mentions_register($position->textContent)) $facts['register_requested']=true;
        }
        return $facts;
    }
    $xpath=new DOMXPath($xml);
    $titles=$xpath->query('//@*[local-name()="НаимДок" or local-name()="DocumentTitle" or local-name()="НазвДок"]');
    $text=[];
    foreach ($titles as $title) $text[]=$title->nodeValue;
    if ($xpath->query('//*[local-name()="СчетНаОплату" or local-name()="СчётНаОплату" or local-name()="ProformaInvoice" or local-name()="XmlProformaInvoice"]')->length) {
        array_unshift($text,'Счёт на оплату');
    }
    $facts=diadoc_original_invoice_text(implode("\n",$text));
    $facts['readable']=true;
    foreach ($xpath->query('//@*[local-name()="НаимТов" or local-name()="НазнПл" or local-name()="PaymentPurpose"]') as $description) {
        if (diadoc_invoice_mentions_register($description->nodeValue)) { $facts['register_requested']=true; break; }
    }
    $nodes=$xpath->query('//*[local-name()="СвПрод" or local-name()="СвПоставщик" or local-name()="Seller" or local-name()="Supplier" or local-name()="SellerInfo"]'
        .'//@*[local-name()="ИНН" or local-name()="ИННЮЛ" or local-name()="ИННФЛ" or local-name()="Inn" or local-name()="TaxpayerId"]'
        .' | //*[local-name()="СвПрод" or local-name()="СвПоставщик" or local-name()="Seller" or local-name()="Supplier" or local-name()="SellerInfo"]'
        .'//*[local-name()="ИНН" or local-name()="ИННЮЛ" or local-name()="ИННФЛ" or local-name()="Inn" or local-name()="TaxpayerId"]');
    foreach ($nodes as $node) {
        $inn=diadoc_original_invoice_inn($node->nodeValue);
        if ($inn!==null && !$xpath->evaluate(
            'boolean(ancestor::*[local-name()="БанкРекв" or local-name()="СвБанк" or local-name()="Bank" or local-name()="BankDetails"])',$node
        )) $facts['sellers'][]=$inn;
    }
    $facts['sellers']=array_values(array_unique($facts['sellers']));
    return $facts;
}

function diadoc_original_invoice_biff8_cells(string $bytes,array $prefixes): array {
    $cells=[];
    foreach ($prefixes as $prefix) {
        $cases=array_unique([$prefix,mb_strtoupper($prefix),mb_strtolower($prefix)]);
        foreach ($cases as $case) {
            $encoded=mb_convert_encoding($case,'UTF-16LE','UTF-8');
            $offset=3;
            for ($n=0;$n<64 && ($at=strpos($bytes,$encoded,$offset))!==false;$n++) {
                $offset=$at+strlen($encoded);
                if ($bytes[$at-1]!=="\x01") continue;
                $length=unpack('v',substr($bytes,$at-3,2))[1];
                if ($length<mb_strlen($case) || $length>140 || $at+$length*2>strlen($bytes)) continue;
                $cells[]=trim(mb_convert_encoding(substr($bytes,$at,$length*2),'UTF-8','UTF-16LE'));
            }
        }
    }
    return $cells;
}

function diadoc_original_invoice_xls(string $bytes): array {
    $facts=diadoc_original_invoice_text('');
    if (!str_starts_with($bytes,"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1")) return $facts;
    // A standalone BIFF8 Unicode title cell with a payable total is distinct from a filename or a register reference.
    $facts['readable']=true;
    $cells=diadoc_original_invoice_biff8_cells($bytes,['Счет','Счёт','Всего к оплате','Итого к оплате']);
    $heading=null;
    $payable=false;
    foreach ($cells as $cell) {
        if (preg_match(DIADOC_ORIGINAL_INVOICE_HEADING,$cell) || preg_match('/^сч[её]т\h*№\h*$/iuD',$cell)) $heading??=$cell;
        if (preg_match('/^(?:всего|итого)\h+к\h+оплате\h*:?(?:\h*[\d\s.,]+)?$/iuD',$cell)) $payable=true;
    }
    if ($payable && $heading!==null) $facts['heading']=$heading;
    return $facts;
}

function diadoc_original_invoice_file(string $name,string $bytes,int $depth=0,?int $deadline=null): array {
    $empty=diadoc_original_invoice_text('');
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    if (str_starts_with(ltrim(substr($bytes,0,40)),'<?xml') || $ext==='xml') return diadoc_original_invoice_xml($bytes);
    if ($ext==='xls') return diadoc_original_invoice_xls($bytes);
    $isPdf=str_starts_with($bytes,'%PDF');
    $images=['png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp','tif'=>'image/tiff','tiff'=>'image/tiff'];
    if (!$isPdf && $ext!=='xlsx' && $ext!=='zip' && !isset($images[$ext])) return $empty;
    if ($ext==='zip' && !$isPdf && $depth>=1) return $empty;
    if ($deadline!==null && hrtime(true)>=$deadline) return $empty;
    $path=tempnam(private_dir(),'diadoc-invoice-original-');
    if ($path===false) return $empty;
    try {
        if (file_put_contents($path,$bytes)!==strlen($bytes)) return $empty;
        if ($isPdf) {
            $layout=workspace_carrier_register_tool('pdftotext',['-layout','-l','1','-enc','UTF-8',$path,'-'],$deadline);
            $facts=diadoc_original_invoice_text($layout);
            $bankLayout=preg_match('/^\h*банк\h+получателя\b/miu',$layout)===1;
            $splitTotal=$facts['payable_total']===null && preg_match('/^\h*(?:всего|итого)\h+к\h+оплате\b/miu',$layout);
            if ($facts['readable'] && ($bankLayout || $splitTotal || !$facts['sellers'] || !$facts['heading'])
                && ($deadline===null || hrtime(true)<$deadline)) {
                $raw=workspace_carrier_register_tool('pdftotext',['-raw','-l','1','-enc','UTF-8',$path,'-'],$deadline);
                $facts=diadoc_original_invoice_merge_pdf_text($facts,$raw,$bankLayout);
            } elseif (!$facts['readable'] && ($deadline===null || hrtime(true)<$deadline)) {
                $facts=diadoc_original_invoice_text(workspace_carrier_register_pdf_ocr($path,1,$deadline)??'');
            }
            if ($facts['register']!==null && $facts['register']['total']===null && $layout!=='') {
                // Xpdf can place the total and its caption on different lines in wide transport registers.
                $table=workspace_carrier_register_tool('pdftotext',['-table','-l','1','-enc','UTF-8',$path,'-'],$deadline);
                $facts['register']['total']=diadoc_invoice_register_total($table);
            }
            return $facts;
        }
        if ($ext==='xlsx') {
            try {
                $rows=directory_xlsx_read(['tmp_name'=>$path,'name'=>$name,'size'=>strlen($bytes),'error'=>UPLOAD_ERR_OK],[],35);
                $text=implode("\n",array_map(static fn(array $row): string=>implode(' ',array_filter($row,static fn($cell): bool=>trim((string)$cell)!=='')),
                    array_slice($rows,0,35)));
                return diadoc_original_invoice_text($text);
            } catch (ApiError) { return $empty; }
        }
        if ($ext==='zip') return diadoc_original_invoice_nested($path,$depth,$deadline);
        return diadoc_original_invoice_text(workspace_carrier_register_tool('tesseract',
            [$path,'stdout','-l','rus+eng','--psm','6'],$deadline));
    } finally { @unlink($path); }
}

function diadoc_original_invoice_nested(string $path,int $depth,?int $deadline): array {
    $result=diadoc_original_invoice_text('');
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) return $result;
    $total=0;
    try {
        for ($i=0;$i<min($zip->numFiles,50);$i++) {
            if ($deadline!==null && hrtime(true)>=$deadline) break;
            $entry=$zip->statIndex($i);
            if (!$entry || $entry['size']<=0 || !preg_match('/\.(?:pdf|xml|xlsx?|jpe?g|png|tiff?|webp)$/iD',$entry['name'])) continue;
            $total+=$entry['size'];
            if ($total>DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT) break;
            $bytes=$zip->getFromIndex($i);
            if (!is_string($bytes)) continue;
            $facts=diadoc_original_invoice_file($entry['name'],$bytes,$depth+1,$deadline);
            $result['readable']=$result['readable'] || $facts['readable'];
            if ($facts['heading']===null) continue;
            $result['heading']??=$facts['heading'];
            $result['register_requested']=$result['register_requested'] || $facts['register_requested'];
            $result['sellers']=array_values(array_unique([...$result['sellers'],...$facts['sellers']]));
        }
    } finally { $zip->close(); }
    return $result;
}

function diadoc_original_invoice_facts(string $type,array $payload,array $original): array {
    $title=is_string($payload['Title']??null) ? trim($payload['Title']) : '';
    $typed=in_array($type,['ProformaInvoice','XmlProformaInvoice'],true);
    $byTitle=preg_match('~'.DIADOC_INVOICE_CONNECTION_TITLE.'~iu',$title)===1;
    $byHeading=$original['heading']!==null;
    $bill=$typed || ($type==='Nonformalized' && ($byHeading || ($byTitle && !$original['contrary'])));
    $sellers=$bill ? array_values(array_unique([
        ...diadoc_original_invoice_metadata_sellers($payload),...($original['contrary'] ? [] : $original['sellers']),
    ])) : [];
    return ['is_invoice'=>$bill,'seller_inn'=>count($sellers)===1 ? $sellers[0] : null,
        'seller_conflict'=>count($sellers)>1,'invoice_title'=>$bill ? ($original['heading']??($byTitle ? mb_substr($title,0,255) : null)) : null,
        'retry'=>!$original['readable'] && (!$bill || !$sellers)];
}

function diadoc_original_invoice_extract(array $row,?int $deadline=null): ?array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if (!$zip) return null;
    try {
        $original=diadoc_original_invoice_text('');
        $register=null;
        foreach (diadoc_invoice_connection_members($row,$zip,DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT) as $index=>[$size,$name,$root]) {
            if (!$root) continue;
            $bytes=DiadocPdfIndex::member($zip,$index);
            if ($bytes instanceof DiadocPdfReading) {
                $original=$bytes->invoice();
            } elseif (is_string($bytes)) {
                $original=diadoc_original_invoice_file($name,$bytes,deadline:$deadline);
            }
            if ($bytes!==false) {
                if ($row['document_type']==='Nonformalized' && $original['register']!==null
                    && preg_match('/\.(?:pdf|xlsx?|jpe?g|png|webp)$/iD',$name)) {
                    $register=$original['register']+['index'=>$index];
                }
                if ($row['document_type']==='Nonformalized' && preg_match('/\.xls$/iD',$name)) {
                    $register=diadoc_invoice_workbook_register($zip,$name,$bytes,$index,$deadline);
                    if ($register!==null) {
                        $original['heading']=null;
                        $original['contrary']=true;
                    }
                }
            }
            break;
        }
        if ($deadline!==null && hrtime(true)>=$deadline) return null;
        $payload=json_decode($row['payload'],true,128,JSON_THROW_ON_ERROR);
        if ($register!==null) {
            $sellers=diadoc_invoice_register_sellers($zip,$row,$payload,$register);
            if (count($sellers)>1) $register=null;
            else $register['seller']=$sellers[0]??null;
        }
        $facts=diadoc_original_invoice_facts($row['document_type'],$payload,$original);
        $flags=0;
        if ($facts['is_invoice']) {
            diadoc_invoice_presentation_prime($row,$zip,!empty($original['commerceMl']));
            if ($original['register_requested']) $flags|=DIADOC_REGISTER_REQUESTED;
            if ($facts['seller_inn']!==null) {
                $source=$row+['initial_documents'=>json_encode($payload['InitialDocumentIds']??[]),'invoice_title'=>$facts['invoice_title']];
                [$checked,$related,$ambiguous]=diadoc_invoice_package_register($source,$facts['seller_inn'],
                    diadoc_invoice_metadata_total($payload),$zip,$deadline);
                if ($checked) $flags|=DIADOC_REGISTER_PACKAGE_CHECKED;
                if ($related) $flags|=DIADOC_REGISTER_IN_PACKAGE;
                if ($ambiguous) $flags|=DIADOC_REGISTER_AMBIGUOUS;
            }
        }
        if ($deadline!==null && hrtime(true)>=$deadline) return null;
        if (DiadocPdfIndex::incomplete()) return null;
        return $facts+['register'=>$register,'register_flags'=>$flags];
    } finally { $zip->close(); }
}

function diadoc_original_invoice_store(array $row,array $facts): bool {
    return workspace_transaction(static function() use ($row,$facts): bool {
        $current=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? FOR UPDATE',
            [$row['box_id'],$row['message_id']])->fetchColumn();
        if ($current!==$row['archive_version']) return false;
        $retry=$facts['retry'] ? gmdate('Y-m-d H:i:s',time()+21600) : null;
        wquery('INSERT INTO diadoc_invoice_recognition (document_id,archive_version,recognition_version,is_invoice,seller_inn,
            seller_conflict,invoice_title,recognized_at,retry_at,register_flags) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(6),?,?) AS incoming
            ON DUPLICATE KEY UPDATE archive_version=incoming.archive_version,recognition_version=incoming.recognition_version,
            is_invoice=incoming.is_invoice,seller_inn=incoming.seller_inn,seller_conflict=incoming.seller_conflict,
            invoice_title=incoming.invoice_title,recognized_at=incoming.recognized_at,retry_at=incoming.retry_at,register_flags=incoming.register_flags',
            [(int)$row['id'],$row['archive_version'],DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION,(int)$facts['is_invoice'],
                $facts['seller_inn'],(int)$facts['seller_conflict'],$facts['invoice_title'],$retry,(int)($facts['register_flags']??0)]);
        diadoc_invoice_register_store($row,$facts['register']??null);
        return true;
    });
}

function diadoc_original_invoice_batch(int $limit=40,int $timeBudget=25): array {
    $scan=max(1,min(500,$limit*3));
    $rows=wquery('SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_type,d.document_number,d.document_date,d.payload,'.carrier_inbox_partner_expr().' AS partner,candidates.archive_version
        FROM (SELECT d.id,m.archive_version
        FROM diadoc_documents d FORCE INDEX (diadoc_document_type_date)
        STRAIGHT_JOIN diadoc_messages m USING (box_id,message_id)
        LEFT JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=m.archive_version AND r.recognition_version=?
        WHERE (r.document_id IS NULL OR r.retry_at<=UTC_TIMESTAMP()) AND m.archive_version IS NOT NULL AND '
        .diadoc_original_invoice_candidate_condition()." ORDER BY d.document_type DESC,d.document_date DESC,d.id DESC LIMIT $scan) candidates
        JOIN diadoc_documents d ON d.id=candidates.id",
        [DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION]);
    $deadline=hrtime(true)+$timeBudget*1_000_000_000;
    $result=['processed'=>0,'invoices'=>0,'conflicts'=>0];
    foreach ($rows->fetchAll() as $row) {
        if ($result['processed']>=$limit || hrtime(true)>=$deadline) break;
        DiadocPdfIndex::checkpoint();
        $facts=diadoc_original_invoice_extract($row,$deadline);
        if ($facts===null || !diadoc_original_invoice_store($row,$facts)) continue;
        $result['processed']++;
        if ($facts['is_invoice']) $result['invoices']++;
        if ($facts['seller_conflict']) $result['conflicts']++;
    }
    return $result;
}

function diadoc_original_invoice_preview_backfill(): array {
    $result=['indexed'=>0,'cached'=>0,'unavailable'=>0,'error'=>0];
    $before=PHP_INT_MAX;
    do {
        $rows=wquery('SELECT d.id,d.box_id,d.message_id,d.entity_id,m.archive_version
            FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
            JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=m.archive_version
                AND r.recognition_version=? AND r.is_invoice=1
            WHERE d.id<? AND '.diadoc_original_invoice_candidate_condition().' ORDER BY d.id DESC LIMIT 100',
            [DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION,$before])->fetchAll();
        foreach ($rows as $row) {
            $before=(int)$row['id'];
            $result[diadoc_invoice_presentation_prime($row)]++;
        }
    } while (count($rows)===100);
    return $result;
}
