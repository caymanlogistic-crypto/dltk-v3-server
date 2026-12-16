<?php
declare(strict_types=1);

const DIADOC_REFERENCED_PDF_REGISTER_VERSION=1;

function diadoc_referenced_pdf_register_filename(string $filename): ?array {
    if (!preg_match('~^reestr_([0-9]{1,12})_k_schetu_([0-9]{1,12})_ot_(\d{2}\.\d{2}\.\d{4})[.]pdf$~iD',
        $filename,$match)) return null;
    $date=diadoc_transport_numeric_date($match[3]);
    return $date===null ? null : ['number'=>$match[1],'invoiceNumber'=>$match[2],'invoiceDate'=>$date];
}

function diadoc_referenced_pdf_register_party(string $text,string $role): ?string {
    $pattern='~^\h*'.preg_quote($role,'~').'\b(?:\s*\([а-яё]+\))?\s*:\s*'
        .'[^\r\n]{1,180}?,\h*ИНН\h*[:№]?\h*(\d{12}|\d{10})(?!\d)~imu';
    if (preg_match_all($pattern,$text,$matches)!==1 || !diadoc_original_invoice_inn_checksum($matches[1][0])) return null;
    return $matches[1][0];
}

function diadoc_referenced_pdf_register_words(string $bbox): array {
    // Poppler emits its fixed XHTML doctype. Never load a supplied DTD.
    $bbox=preg_replace('~^<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1[.]0 Transitional//EN" '
        .'"http://www[.]w3[.]org/TR/xhtml1/DTD/xhtml1-transitional[.]dtd">~D','',$bbox,1)??'';
    $xml=new DOMDocument();
    if ($bbox==='' || !@$xml->loadXML($bbox,LIBXML_NONET) || $xml->doctype) return [];
    $xpath=new DOMXPath($xml);
    $pages=$xpath->query('/*[local-name()="html"]/*[local-name()="body"]/*[local-name()="doc"]/*[local-name()="page"]');
    if ($pages->length!==1) return [];
    $nodes=$xpath->query('./*[local-name()="word"]',$pages->item(0));
    if (!$nodes->length || $nodes->length>12000) return [];
    $words=[];
    foreach ($nodes as $node) {
        $box=[];
        foreach (['xMin','yMin','xMax','yMax'] as $coordinate) {
            $value=$node->getAttribute($coordinate);
            if (!is_numeric($value) || !is_finite((float)$value) || (float)$value<0) return [];
            $box[]=(float)$value;
        }
        [$x,$y,$right,$bottom]=$box;
        if ($x>=$right || $y>=$bottom) return [];
        $words[]=['text'=>$node->textContent,'x'=>$x,'right'=>$right,'y'=>$y,'height'=>$bottom-$y];
    }
    return $words;
}

function diadoc_referenced_pdf_register_cell(array $words,float $from,float $to): string {
    $cell=array_values(array_filter($words,static fn(array $word): bool=>$word['x']>=$from && $word['right']<=$to));
    usort($cell,static fn(array $a,array $b): int=>$a['x']<=>$b['x']);
    return implode(' ',array_column($cell,'text'));
}

function diadoc_referenced_pdf_register_amount(array $words,float $from,float $to,bool $decimals): ?int {
    // Addresses can overlap the table. Read only whole numeric words, without slicing across columns.
    $money=array_values(array_filter($words,static fn(array $word): bool=>$word['x']>=$from && $word['right']<=$to
        && preg_match('/^[0-9]+(?:[,.][0-9]{2})?$/D',$word['text'])===1));
    usort($money,static fn(array $a,array $b): int=>$a['x']<=>$b['x']);
    for ($i=1;$i<count($money);$i++) {
        $gap=$money[$i]['x']-$money[$i-1]['right'];
        if ($gap<0 || $gap>$money[$i]['height']/2) return null;
    }
    $text=implode(' ',array_column($money,'text'));
    $valid='(?:[0-9]{1,9}|[0-9]{1,3}(?: [0-9]{3}){1,2})'.($decimals ? '[,.][0-9]{2}' : '(?:[,.][0-9]{2})?');
    return preg_match('/^'.$valid.'$/D',$text) ? diadoc_invoice_register_minor($text) : null;
}

function diadoc_referenced_pdf_register_geometry(array $words): ?array {
    $labels=['дата','вывоза','время','контейнера','тип','ставка','далее','простой','(норма','проч','сумма','итого'];
    $header=[];
    $footer=null;
    foreach ($words as $word) {
        if ($word['text']==='ИТОГО') {
            if ($footer!==null) return null;
            $footer=$word;
            continue;
        }
        $label=mb_strtolower($word['text']);
        if (!in_array($label,$labels,true)) continue;
        if (isset($header[$label])) return null;
        $header[$label]=$word;
    }
    if (count($header)!==count($labels) || $footer===null) return null;
    $y=max(array_column($header,'y'));
    $padding=$header['дата']['height']/2;
    if ($y-min(array_column($header,'y'))>5*$padding || $footer['y']<=$y+$padding) return null;
    $x=static fn(string $label): float=>$header[$label]['x'];
    $order=['дата','вывоза','время','контейнера','тип','ставка','далее','простой','(норма','проч','сумма'];
    $positions=array_map($x,$order);
    $sorted=$positions;
    sort($sorted);
    if ($positions!==$sorted || count(array_unique($positions))!==count($positions)
        || $x('итого')<$x('простой') || $x('итого')>=$x('(норма')
        || $footer['x']<$x('(норма') || $footer['right']>=$x('сумма')) return null;
    return [
        'headerY'=>$y,'footer'=>$footer,
        'date'=>[$x('дата')-2*$header['дата']['height'],$x('время')-$padding],
        'container'=>[$header['время']['right']+$padding,$x('тип')-$padding],
        'rate'=>[$x('ставка')-$padding,$x('далее')-$padding],
        'hours'=>[$header['ставка']['right']+$padding,$x('простой')-$padding],
        'idle'=>[$x('простой')-$padding,$header['простой']['right']+$padding],
        'total'=>[$x('сумма')-$padding,$header['сумма']['right']+2*$header['сумма']['height']],
    ];
}

function diadoc_referenced_pdf_register_positions(string $bbox,string $invoiceDate): array {
    $words=diadoc_referenced_pdf_register_words($bbox);
    $geometry=diadoc_referenced_pdf_register_geometry($words);
    if ($geometry===null) return [];
    [$dateLeft,$dateRight]=$geometry['date'];
    $footer=$geometry['footer'];
    $positions=$pairs=[];
    $sum=0;
    $lastY=null;
    $anchored=array_values(array_filter($words,static fn(array $word): bool=>$word['x']>=$dateLeft
        && $word['right']<=$dateRight && $word['y']>$geometry['headerY'] && $word['y']<$footer['y']));
    usort($anchored,static fn(array $a,array $b): int=>$a['y']<=>$b['y']);
    foreach ($anchored as $label) {
        $date=diadoc_transport_numeric_date($label['text']);
        $tolerance=$label['height']/3;
        if ($date===null || $date>$invoiceDate || ($lastY!==null && $label['y']-$lastY<=2*$tolerance)) return [];
        $row=array_values(array_filter($words,static fn(array $word): bool=>abs($word['y']-$label['y'])<=$tolerance));
        $container=str_replace(' ','',diadoc_referenced_pdf_register_cell($row,...$geometry['container']));
        $key=$container.'|'.$date;
        if (!preg_match('/^[A-Z]{4}\d{7}$/D',$container) || isset($pairs[$key])) return [];
        $base=diadoc_referenced_pdf_register_amount($row,...[...$geometry['rate'],true]);
        $total=diadoc_referenced_pdf_register_amount($row,...[...$geometry['total'],true]);
        $idle=diadoc_referenced_pdf_register_amount($row,...[...$geometry['idle'],false]);
        $hours=mb_strtolower(diadoc_referenced_pdf_register_cell(array_filter($row,static fn(array $word): bool=>
            preg_match('/^(?:нет|[0-9]+(?:[,.][0-9]{2})?)$/iuD',$word['text'])===1),...$geometry['hours']));
        if ($base===null || $base<=0 || $total===null || $base+($idle??0)!==$total
            || ($idle===null && !in_array($hours,['нет','0','0,00','0.00'],true))
            || ($idle!==null && ($idle<=0 || !preg_match('/^[0-9]+[,.][0-9]{2}$/D',$hours)
                || diadoc_invoice_register_minor($hours)<=0))) return [];
        $positions[]=diadoc_carrier_service_item('Ставка за рейс',$base,$container,$date,'register')
            +['registerTripTotalMinor'=>$total];
        if ($idle!==null) $positions[]=diadoc_carrier_service_item('Простой',$idle,$container,$date,'register');
        $pairs[$key]=true;
        $lastY=$label['y'];
        $sum+=$total;
    }
    $line=array_values(array_filter($words,static fn(array $word): bool=>abs($word['y']-$footer['y'])<=$footer['height']/3));
    $printed=diadoc_referenced_pdf_register_amount($line,...[...$geometry['total'],true]);
    return $positions && $printed===$sum ? $positions : [];
}

function diadoc_referenced_pdf_register_facts(string $filename,string $text,string $bbox): ?array {
    $file=diadoc_referenced_pdf_register_filename($filename);
    $pattern='~^\h*реестр\h+№\h*(\d{1,12})\h+от\h+(\d{2}\.\d{2}\.\d{4})'
        .'\h+к\h+сч[её]ту\h+№\h*(\d{1,12})\h+от\h+(\d{2}\.\d{2}\.\d{4})\h*$~imu';
    if ($file===null || preg_match_all($pattern,$text,$headings,PREG_SET_ORDER)!==1) return null;
    $heading=$headings[0];
    $date=diadoc_transport_numeric_date($heading[2]);
    $invoiceDate=diadoc_transport_numeric_date($heading[4]);
    if ($date===null || $invoiceDate===null || $file!==['number'=>$heading[1],'invoiceNumber'=>$heading[3],'invoiceDate'=>$invoiceDate]) {
        return null;
    }
    $seller=diadoc_referenced_pdf_register_party($text,'исполнитель');
    $buyer=diadoc_referenced_pdf_register_party($text,'заказчик');
    if ($seller===null || $buyer===null || $seller===$buyer) return null;
    $services=diadoc_referenced_pdf_register_positions($bbox,$invoiceDate);
    if (!$services) return null;
    $pairs=diadoc_invoice_trip_pairs($services);
    return $file+['date'=>$date,'sellerInn'=>$seller,'buyerInn'=>$buyer,'totalMinor'=>array_sum(array_column($services,'amountMinor')),
        'rows'=>count($pairs),'containers'=>array_values(array_unique(array_column($pairs,'container'))),'services'=>$services];
}

function diadoc_referenced_pdf_register_matches(array $facts,array $reference,array $expected): bool {
    return $facts['invoiceNumber']===$reference['number'] && $facts['invoiceDate']===$reference['date']
        && $facts['number']===($expected['number']??null) && $facts['date']===($expected['date']??null);
}
