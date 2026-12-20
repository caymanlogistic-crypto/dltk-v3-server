<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceRecognition.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceSupport.php';

require_once __DIR__.'/WorkspaceDiadocCarrierWorkbookServices.php';
require_once __DIR__.'/WorkspaceDiadocRateProof.php';

const MANUAL_INVOICE_DOC_HEADER='~^\h*[|│]?\h*(?:(?<invoice>сч[её]т(?:\h+на\h+оплату)?)'
    .'|(?<act>акт(?:\h+об\h+оказании\h+услуг)?)|(?<upd>(?:универсальный\h+)?сч[её]т[\h-]*фактура|УПД))'
    .'\h*(?:№|N(?:o\.?|e)?|[NН]е)\h*'.DIADOC_INVOICE_REFERENCE.'~imu';
const MANUAL_INVOICE_MAX_PAGES=16;

function manual_invoice_amounts(string $text): array {
    $labels=[
        '(?:всего|итого?)\h*к\h*оплате',
        'всего\h+(?:наименований|оказано)[^\r\n]{0,80}?(?:на\h+сумму)',
        'итого',
    ];
    foreach ($labels as $label) {
        preg_match_all('~'.$label.'\h*[:=]?\h*([0-9][0-9\h]*[.,]\d{2})(?!\d)~iu',$text,$matches);
        $amounts=array_values(array_unique(array_filter(array_map(
            static fn(string $amount): ?int=>diadoc_invoice_register_minor(preg_replace('~\h+~u','',$amount)),$matches[1]),
            static fn(?int $minor): bool=>$minor!==null && $minor>0)));
        if ($amounts!==[]) return $amounts;
    }
    return [];
}

function manual_invoice_party(string $text,string $labels): array {
    preg_match_all('~^\h*[|│]?\h*(?:'.$labels.')\b\h*[:.]?\h*(?<block>[^\r\n]*'
        .'(?:\R\h*(?:\([^\r\n]+\)|ИНН\b[^\r\n]+)){0,2})~miu',$text,$blocks);
    $inns=$kpps=[];
    foreach ($blocks['block'] as $block) {
        if (preg_match('~\bИНН\h*(?:/\h*КПП)?\h*[:№]?\h*(\d{12}|\d{10})(?!\d)~iu',$block,$found)
            && diadoc_original_invoice_inn_checksum($found[1])) $inns[]=$found[1];
        if (preg_match('~(?:\bКПП\h*[:№]?\h*|(?<=\d)/)(\d{9})(?!\d)~iu',$block,$found)) $kpps[]=$found[1];
    }
    return [array_values(array_unique($inns)),array_values(array_unique($kpps))];
}

function manual_invoice_evidence(string $text): array {
    $details=[];
    preg_match_all('~\bсч[её]т\h+(?:на\h+оплату\h*)?№\h*'.DIADOC_INVOICE_REFERENCE.'~iu',$text,
        $references,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL);
    $links=[];
    foreach ($references as $reference) {
        $date=diadoc_invoice_reference_date(array_map(static fn(?string $value): string=>$value??'',$reference));
        if ($date!==null) $links[]=mb_strtoupper($reference['number']).'/'.$date;
    }
    preg_match_all('~\bреестр[ау]?\h*(?:№|N(?:o\.?|e)?|[NН]е)\h*([\p{L}\d][\p{L}\d./-]{0,40})~iu',$text,$registries);
    foreach (preg_split('~\R~u',$text) ?: [] as $line) {
        if (!preg_match('~(?<![A-Z0-9])[A-Z]{4}\d{7}(?![A-Z0-9])~i',$line)
            || !preg_match('~(?<!\d)\d{1,2}\.\d{1,2}\.\d{4}(?!\d)~',$line)) continue;
        $line=mb_strtolower(trim((string)preg_replace('~[\h|│]+~u',' ',$line)));
        if ($line!=='') $details[]=$line;
    }
    $details=array_values(array_unique($details));
    sort($details,SORT_STRING);
    return ['invoiceRefs'=>array_values(array_unique($links)),
        'registryNumbers'=>array_values(array_unique(array_map('mb_strtoupper',$registries[1]))),'serviceEvidence'=>$details];
}

function manual_invoice_document_linked(array $invoice,array $closing): bool {
    $ref=$invoice['number'].'/'.$invoice['date'];
    $links=$closing['invoiceRefs']??[];
    if ($links) return $links===[$ref];
    if ($invoice['date']!==$closing['date']) return false;
    $registry=$invoice['registryNumbers']??[];
    if (count($registry)===1 && $registry===($closing['registryNumbers']??[])) return true;
    $service=$invoice['serviceEvidence']??[];
    return $service!==[] && $service===($closing['serviceEvidence']??[]);
}

function manual_invoice_accounting_lines(string $text,int $expected): array {
    $amount='(?:\d{1,3}(?:\h\d{3})+|\d+)[,.]\d{2}';
    $line='~^\h*[|│]?\h*(?<number>\d{1,4})[.)]?\h+(?<service>\S.*?)\h+'
        .'(?<qty>\d{1,6}(?:[.,]\d{1,3})?)\h+(?:шт\.?|усл(?:уга|\.)?|рейс(?:а|ов)?)\h+'
        .'(?<price>'.$amount.')\h*(?:₽|руб\.?)?\h*'
        .'(?:(?:без\h*ндс)\h+(?<noVatTotal>'.$amount.')'
        .'|(?<net>'.$amount.')\h+(?<rate>\d{1,2})\h*%\h+(?<vat>'.$amount.')\h+(?<gross>'.$amount.'))'
        .'\h*(?:₽|руб\.?)?\h*[|│]?\h*\r?$~imu';
    if (!preg_match_all($line,$text,$rows,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL)) return [];
    $items=[];
    $sum=0;
    foreach ($rows as $offset=>$row) {
        $qty=str_replace(',','.',$row['qty']);
        $price=diadoc_invoice_register_minor($row['price']);
        $gross=diadoc_invoice_register_minor($row['gross']??$row['noVatTotal']);
        $net=$row['rate']===null ? $gross : diadoc_invoice_register_minor($row['net']);
        $vat=$row['rate']===null ? 0 : diadoc_invoice_register_minor($row['vat']);
        $rate=$row['rate']===null ? 'none' : $row['rate'].'%';
        if ((int)$row['number']!==$offset+1 || $price===null || $gross===null || $net===null || $vat===null
            || $gross<=0 || $net<=0 || $gross!==$net+$vat || diadoc_carrier_workbook_quantity_minor($qty,$price)!==$net) return [];
        if ($row['rate']!==null) {
            $rateValue=(int)$row['rate'];
            if ($net>intdiv(PHP_INT_MAX-50,max(1,$rateValue)) || intdiv($net*$rateValue+50,100)!==$vat) return [];
        }
        $items[]=['text'=>trim($row['service']),'quantity'=>(float)$qty,'grossMinor'=>$gross,
            'netMinor'=>$net,'vatMinor'=>$vat,'vatRate'=>$rate];
        $sum+=$gross;
    }
    return $sum===$expected ? $items : [];
}

function manual_invoice_page_document(string $text): ?array {
    $text=preg_replace('~[\x{00a0}\x{202f}]~u',' ',$text)??'';
    $headers=preg_match_all(MANUAL_INVOICE_DOC_HEADER,$text,$found,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL);
    if (!$headers) {
        if (preg_match('~^\h*[|│]?\h*реестр\b|контейнер\h+тип\h+[кk][тt][кk]\h+ставка~imu',$text)===1) return ['kind'=>'register'];
        return null;
    }
    $kinds=[];
    foreach ($found as $heading) {
        $kind=$heading['invoice']!==null ? 'invoice' : ($heading['act']!==null ? 'act' : 'upd');
        $kinds[$kind]=$heading;
    }
    if (count($kinds)!==1 || $headers!==1) return null;
    $kind=array_key_first($kinds);
    $heading=$kinds[$kind];
    $function=null;
    if ($kind==='upd') {
        if (!preg_match('~универсальн\p{L}*\h+передаточн\p{L}*\h+документ|\bУПД\b|^\h*универсальный\h+сч[её]т[\h-]*фактура~imu',$text)) return null;
        if (preg_match('~\bстатус\h*[:=]?\h*[\[\(]?\h*([12])\b~iu',$text,$status)) {
            $function=$status[1]==='1' ? 'СЧФДОП' : 'ДОП';
        }
    }
    $date=diadoc_invoice_reference_date(array_map(static fn(?string $value): string=>$value??'',$heading));
    if ($date===null) return null;
    [$sellers,$sellerKpps]=manual_invoice_party($text,'поставщик|продавец|исполнитель|получатель');
    [$buyers,$buyerKpps]=manual_invoice_party($text,'покупатель|заказчик|плательщик');
    if ($kind==='upd') {
        $parties=[];
        foreach (['продавца','покупателя'] as $label) {
            preg_match_all('~^\h*ИНН\h*/\h*КПП\h+'.$label.'\h*[:№]?\h*(\d{12}|\d{10})(?!\d)(?:\h*/\h*(\d{9})(?!\d))?~imu',
                $text,$values);
            $parties[]=[array_values(array_unique(array_filter($values[1],'diadoc_original_invoice_inn_checksum'))),
                array_values(array_unique(array_filter($values[2])))];
        }
        [[$sellers,$sellerKpps],[$buyers,$buyerKpps]]=array_map(static fn(array $prior,array $alias): array=>
            [$prior[0] ?: $alias[0],$prior[1] ?: $alias[1]],[[$sellers,$sellerKpps],[$buyers,$buyerKpps]],$parties);
    }
    if ($sellers===[] && $kind==='invoice') $sellers=diadoc_original_invoice_text($text)['sellers'];
    if (($sellers===[] || $buyers===[]) && $kind!=='invoice') {
        $inns=[];
        preg_match_all('~\bИНН\h*(?:/\h*КПП)?\h*[:№]?\h*(\d{12}|\d{10})(?!\d)~iu',$text,$foundInns);
        $inns=array_values(array_unique(array_filter($foundInns[1],'diadoc_original_invoice_inn_checksum')));
        if (count($inns)===2) {
            if ($sellers!==[]) $buyers=array_values(array_diff($inns,$sellers));
            elseif ($buyers!==[]) $sellers=array_values(array_diff($inns,$buyers));
            elseif ($kind==='act') [$sellers,$buyers]=[[$inns[0]],[$inns[1]]];
        }
    }
    $amounts=manual_invoice_amounts($text);
    $total=count($amounts)===1 ? $amounts[0] : null;
    $lines=$total===null ? [] : manual_invoice_accounting_lines($text,$total);
    return ['kind'=>$kind,'number'=>mb_strtoupper($heading['number']),'date'=>$date,
        'sellerInn'=>count($sellers)===1 ? $sellers[0] : null,
        'buyerInn'=>count($buyers)===1 ? $buyers[0] : null,
        'sellerKpp'=>count($sellerKpps)===1 ? $sellerKpps[0] : null,
        'buyerKpp'=>count($buyerKpps)===1 ? $buyerKpps[0] : null,
        'totalMinor'=>$total,'function'=>$function,'accountingLines'=>$lines,'currencyRubles'=>diadoc_rate_currency_text($text),
        'needsRegister'=>diadoc_invoice_mentions_register($text)
            || preg_match('~\b(?:согласно|по)\h+реестр[ау]\h*(?:№|No|Ne|Nе)\h*\d~iu',$text)===1]
        +manual_invoice_evidence($text);
}

function manual_invoice_document_ocr_complete(array $document): bool {
    return isset($document['sellerInn'],$document['buyerInn'],$document['totalMinor'])
        && ($document['registryNumbers'] || $document['serviceEvidence']
            || ($document['kind']!=='invoice' && $document['invoiceRefs']));
}

function manual_invoice_ocr_page(string $image,int $deadline,string $prior='',array $modes=['6','3','1']): string {
    $text=$prior;
    if ($text==='' && ($modes[0]??null)==='6') {
        $text=workspace_carrier_register_tool('tesseract',[$image,'stdout','-l','rus+eng','--psm','6'],$deadline);
        array_shift($modes);
    }
    $first=manual_invoice_page_document($text);
    if ($first!==null && ($first['kind']==='register' || manual_invoice_document_ocr_complete($first))) return $text;
    foreach ($modes as $mode) {
        $alternative=workspace_carrier_register_tool('tesseract',[$image,'stdout','-l','rus+eng','--psm',$mode],$deadline);
        $second=manual_invoice_page_document($alternative);
        if ($second===null) continue;
        if ($first===null && ($second['kind']==='register' || !empty($second['totalMinor']))) return $alternative;
        if ($first!==null && manual_invoice_document_ocr_complete($second)) {
            foreach (['kind','number','date','sellerInn','buyerInn','totalMinor'] as $field) {
                if (isset($first[$field]) && $first[$field]!==($second[$field]??null)) continue 2;
            }
            return $alternative;
        }
    }
    return $text;
}

function manual_invoice_pdf_pages(string $path,int $deadline): array {
    $info=workspace_carrier_register_tool('pdfinfo',[$path],$deadline);
    if (!preg_match('~^Pages:\h*(\d+)\h*\r?$~m',$info,$found)
        || (int)$found[1]<1 || (int)$found[1]>MANUAL_INVOICE_MAX_PAGES) {
        throw new ApiError('manual_pdf_pages','PDF не удалось открыть или число страниц превышает 16.',422);
    }
    $count=(int)$found[1];
    $pdfText=workspace_carrier_register_tool('pdftotext',['-layout','-l',(string)$count,'-enc','UTF-8',$path,'-'],$deadline);
    $pages=explode("\f",$pdfText);
    $root=tempnam(private_dir(),'manual-invoice-');
    if ($root===false) throw new RuntimeException('Manual invoice OCR directory');
    $image=$root.'.png';
    try {
        $result=[];
        for ($i=1;$i<=$count;$i++) {
            if (hrtime(true)>=$deadline) throw new ApiError('manual_recognition_timeout','Распознавание заняло слишком много времени.',422);
            $text=$pages[$i-1]??'';
            if (!preg_match('~[\p{L}\d]{4}~u',$text)) {
                if (is_file($image)) unlink($image);
                workspace_carrier_register_tool('pdftoppm',['-f',(string)$i,'-l',(string)$i,'-singlefile',
                    '-scale-to','1800','-png',$path,$root],$deadline);
                if (is_file($image)) $text=manual_invoice_ocr_page($image,$deadline);
                $first=manual_invoice_page_document($text);
                if ($first!==null && $first['kind']!=='register' && !manual_invoice_document_ocr_complete($first)
                    && hrtime(true)<$deadline) {
                    if (is_file($image)) unlink($image);
                    workspace_carrier_register_tool('pdftoppm',['-f',(string)$i,'-l',(string)$i,'-singlefile',
                        '-scale-to','2200','-png',$path,$root],$deadline);
                    if (is_file($image)) $text=manual_invoice_ocr_page($image,$deadline,$text,['3']);
                }
            }
            $result[$i]=$text;
        }
        return $result;
    } finally {
        if (is_file($image)) unlink($image);
        unlink($root);
    }
}

function manual_invoice_xml_document(string $bytes): ?array {
    $upd=diadoc_invoice_support_upd($bytes);
    if ($upd===null) return null;
    $facts=diadoc_invoice_support_upd_facts($upd);
    if ($facts===null) return null;
    $links=[];
    $xp=new DOMXPath($upd->ownerDocument);
    foreach ($xp->query('.//*[local-name()="ОснПер"]',$upd) as $basis) {
        if (!$basis instanceof DOMElement) continue;
        $links[]=$basis->getAttribute('НаимОсн').' № '.$basis->getAttribute('НомОсн').' от '.$basis->getAttribute('ДатаОсн');
    }
    return ['kind'=>'upd','number'=>$facts['number'],'date'=>$facts['date'],'sellerInn'=>$facts['seller'],
        'buyerInn'=>$facts['buyer'],'totalMinor'=>$facts['total'],'function'=>$upd->getAttribute('Функция')]
        +manual_invoice_evidence(implode("\n",$links));
}

function manual_invoice_xlsx_reading(array $sheets): ?array {
    if (count($sheets)!==1) return null;
    $rows=array_values($sheets[0]['rows']??[]);
    foreach ($rows as $offset=>$row) {
        $columns=diadoc_carrier_workbook_columns(diadoc_carrier_workbook_header($row),
            ['date'=>['дата'],'container'=>['№ контейнера'],'total'=>['сумма по б/н']]);
        if (count($columns)!==3) continue;
        $pairs=$services=[];
        $sum=0;
        $footer=null;
        foreach (array_slice($rows,$offset+1) as $line) {
            $container=workspace_carrier_register_container($line[$columns['container']]??'');
            $when=diadoc_numbered_workbook_date($line[$columns['date']]??null);
            $total=diadoc_invoice_register_minor($line[$columns['total']]??null);
            if ($container==='' && $when===null) {
                if ($total!==null) {
                    if ($footer!==null || !$pairs) return null;
                    $footer=$total;
                }
                continue;
            }
            if ($footer!==null || $when===null || $total===null || $total<=0 || !preg_match('/^[A-Z]{4}\d{7}$/D',$container)) return null;
            $pairs[]=['container'=>$container,'date'=>$when];
            $services[]=diadoc_carrier_service_item('Итого за рейс по реестру',$total,$container,$when,'register')
                +['registerTripTotalMinor'=>$total,'note'=>'В реестре есть только общая сумма за рейс'];
            $sum+=$total;
        }
        if (!$pairs || $footer!==$sum) return null;
        return ['state'=>'ready','source'=>'register','pairs'=>array_values(array_unique($pairs,SORT_REGULAR)),
            'undated'=>[],'missing'=>0,'dateField'=>'Дата','services'=>$services,
            'serviceInvoiceTotal'=>$sum,'registerTotalChecked'=>true];
    }
    return null;
}

function manual_invoice_package_evidence(array $documents): array {
    $invoices=$closing=$registers=[];
    foreach ($documents as $doc) {
        if ($doc['kind']==='register') {
            $registers[]=$doc;
            continue;
        }
        if (($doc['currencyRubles']??null)===false) {
            throw new ApiError('manual_invoice_currency','В счёте, акте и УПД суммы должны быть указаны в рублях.',422);
        }
        $key=wjson([$doc['kind'],$doc['sellerInn'],$doc['buyerInn'],$doc['number'],$doc['date'],$doc['totalMinor'],$doc['function']]);
        if ($doc['kind']==='invoice') $invoices[$key]??=$doc;
        else $closing[$key]??=$doc;
    }
    if (count($invoices)!==1) {
        throw new ApiError('manual_invoice_required','В комплекте должен быть один распознанный счёт на оплату.',422);
    }
    $invoice=reset($invoices);
    if (!$invoice['sellerInn'] || !$invoice['buyerInn'] || !$invoice['totalMinor']) {
        throw new ApiError('manual_invoice_facts','Проверьте читаемость ИНН поставщика, ИНН покупателя и суммы счёта.',422);
    }
    if (!$closing) throw new ApiError('manual_closing_required','Добавьте УПД или акт к счёту.',422);
    foreach ($closing as $doc) {
        foreach (['sellerInn','buyerInn','totalMinor'] as $fact) {
            if ($doc[$fact]!==$invoice[$fact]) {
                throw new ApiError('manual_closing_mismatch','Не удалось подтвердить совпадение сторон и суммы счёта с УПД или актом.',422);
            }
        }
        foreach (['sellerKpp','buyerKpp'] as $fact) {
            if (!empty($doc[$fact]) && !empty($invoice[$fact]) && $doc[$fact]!==$invoice[$fact]) {
                throw new ApiError('manual_closing_mismatch','КПП в счёте и закрывающем документе различаются.',422);
            }
        }
        if (!manual_invoice_document_linked($invoice,$doc)) {
            throw new ApiError('manual_closing_unlinked','Не удалось подтвердить связь УПД или акта со счётом. Проверьте номер основания, реестр или строки услуг.',422);
        }
    }
    if (count($registers)>1) throw new ApiError('manual_register_ambiguous','Приложите один реестр к счёту.',422);
    if (isset($registers[0]['reading']) && $registers[0]['reading']['serviceInvoiceTotal']!==$invoice['totalMinor']) {
        throw new ApiError('manual_register_total','Итог реестра отличается от суммы счёта.',422);
    }
    if ($invoice['needsRegister'] && !$registers) throw new ApiError('manual_register_required','В счёте указан реестр. Приложите его к комплекту.',422);
    return ['invoice'=>$invoice,'closing'=>array_values($closing),'register'=>$registers[0]??null];
}
