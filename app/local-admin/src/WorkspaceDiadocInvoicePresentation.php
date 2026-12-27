<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';

require_once __DIR__.'/WorkspaceDiadocCommerceMl.php';
require_once __DIR__.'/WorkspaceDiadocInvoices.php';

const DIADOC_PRESENTATION_WORKBOOK_BYTES=12_000_000;
const DIADOC_PRESENTATION_XML_BYTES=2_000_000;
const DIADOC_PRESENTATION_ROW_LIMIT=500;
const DIADOC_PRESENTATION_COLUMN_LIMIT=64;
const DIADOC_PRESENTATION_SHEET_LIMIT=12;
const DIADOC_PRESENTATION_CELL_LIMIT=8000;
const DIADOC_PRESENTATION_TEXT_BYTES=500_000;
const DIADOC_PRESENTATION_XLSX_PART_BYTES=4_000_000;
const DIADOC_PRESENTATION_INDEX_VERSION=1;

function diadoc_invoice_presentation_xml(string $data): ?DOMElement {
    $xml=new DOMDocument();
    if (!@$xml->loadXML($data,LIBXML_NONET) || $xml->doctype) return null;
    $xpath=new DOMXPath($xml);
    $invoice=$xpath->query('/*[local-name()="Файл"]/*[local-name()="Документ"]/*[local-name()="СодСч"]'
        .' | /*[local-name()="СчетНаОплату" or local-name()="СчётНаОплату" or local-name()="ProformaInvoice" or local-name()="XmlProformaInvoice"]');
    return $invoice->length===1 && $invoice->item(0) instanceof DOMElement ? $invoice->item(0) : diadoc_commerceml_invoice($xml);
}

function diadoc_invoice_presentation_xml_title(DOMElement $invoice): string {
    if ($invoice->namespaceURI===DIADOC_COMMERCEML_NAMESPACE) {
        $number=diadoc_commerceml_invoice_reference($invoice)['number']??null;
        return $number===null ? 'Счёт на оплату' : 'Счёт на оплату №'.$number;
    }
    $xpath=new DOMXPath($invoice->ownerDocument);
    $number=trim((string)$xpath->evaluate('string((@НомерДок | @Number | ./*[local-name()="Number"])[1])',$invoice));
    return $number==='' ? 'Счёт на оплату' : 'Счёт на оплату №'.mb_substr($number,0,80);
}

function diadoc_invoice_presentation_kind(ZipArchive $zip,int $index,array $member): ?array {
    [$size,$name]=$member;
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    if (!in_array($ext,['pdf','jpg','jpeg','png','gif','webp','xml','xlsx','xls'],true)) return null;
    $prefix=DiadocPdfIndex::prefix($zip,$index,16);
    if (!is_string($prefix)) return null;
    $type=match($ext) {
        'pdf'=>str_starts_with($prefix,'%PDF-') ? 'application/pdf' : null,
        'png'=>str_starts_with($prefix,"\x89PNG\r\n\x1a\n") ? 'image/png' : null,
        'jpg','jpeg'=>str_starts_with($prefix,"\xff\xd8\xff") ? 'image/jpeg' : null,
        'gif'=>preg_match('/^GIF8[79]a/D',substr($prefix,0,6)) ? 'image/gif' : null,
        'webp'=>substr($prefix,0,4)==='RIFF' && substr($prefix,8,4)==='WEBP' ? 'image/webp' : null,
        default=>null,
    };
    if ($type!==null) return ['format'=>$ext==='pdf' ? 'PDF' : 'Изображение','mime'=>$type];
    if ($ext==='xml' && $size<=DIADOC_PRESENTATION_XML_BYTES) {
        $data=$zip->getFromIndex($index);
        $invoice=is_string($data) ? diadoc_invoice_presentation_xml($data) : null;
        if ($invoice!==null) return ['format'=>'Электронный счёт','mime'=>null,
            'title'=>diadoc_invoice_presentation_xml_title($invoice),'invoice'=>$invoice];
    }
    if ($size>DIADOC_PRESENTATION_WORKBOOK_BYTES) return null;
    if ($ext==='xlsx' && str_starts_with($prefix,"PK\x03\x04")) {
        $data=$zip->getFromIndex($index);
        $valid=is_string($data) && diadoc_invoice_presentation_xlsx_zip($data,static function(ZipArchive $book): bool {
            return (bool)diadoc_invoice_presentation_xlsx_book($book)[1];
        });
        if ($valid) return ['format'=>'XLSX','mime'=>null];
    }
    if ($ext==='xls' && str_starts_with($prefix,"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1")) {
        $data=$zip->getFromIndex($index);
        $workbook=is_string($data) ? diadoc_invoice_presentation_workbook_stream($data) : null;
        if ($workbook!==null && diadoc_invoice_presentation_biff_book_start($workbook)!==null) {
            return ['format'=>'XLS','mime'=>null,'workbook'=>$workbook];
        }
    }
    return null;
}

function diadoc_invoice_presentation_name(string $name,bool $original,int $attachment): string {
    $stem=pathinfo($name,PATHINFO_FILENAME);
    if (preg_match('/^(?:[a-f0-9]{24,}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}|[0-9]{12,}|'
        .'(?:ON|UT|DP|VO|RO|IU|RU)_[A-Z0-9]+_[A-Z0-9_{}.-]{16,}|(?:document|attachment|content|file)(?:[_. -]*[0-9]+)?)$/iuD',$stem)) {
        return $original ? 'Счёт' : 'Приложение '.$attachment;
    }
    return $name;
}

function diadoc_invoice_presentation_files(array $row): array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if (!$zip) return ['files'=>[],'previews'=>[]];
    try {
        $files=$originals=$previews=[];
        foreach (diadoc_invoice_connection_members($row,$zip) as $index=>$member) {
            $files[]=['index'=>$index,'name'=>$member[1],'original'=>$member[2]];
            $kind=diadoc_invoice_presentation_kind($zip,$index,$member);
            if ($kind===null) continue;
            $item=['index'=>$index,'name'=>$kind['title']??diadoc_invoice_presentation_name($member[1],$member[2],count($previews)+1),
                'original'=>$member[2],'format'=>$kind['format']];
            if ($member[2]) $originals[]=$item;
            else $previews[]=$item;
        }
        return ['files'=>$files,'previews'=>array_merge($originals,$previews)];
    } finally { $zip->close(); }
}

function diadoc_invoice_presentation_single(array $row): ?int {
    $value=diadoc_invoice_presentation_index_read(diadoc_invoice_presentation_index_path($row));
    return is_int($value) ? $value : null;
}

function diadoc_invoice_presentation_index_path(array $row): string {
    $root=implode("\0",[$row['box_id'],$row['message_id'],$row['archive_version'],$row['entity_id']]);
    return private_dir().'/diadoc-preview-v'.DIADOC_PRESENTATION_INDEX_VERSION.'/'.hash('sha256',$root);
}

function diadoc_invoice_presentation_index_read(string $path): int|false|null {
    $value=@file_get_contents($path,false,null,0,24);
    if ($value==='-') return null;
    return filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
}

function diadoc_invoice_presentation_archive_single(array $row,ZipArchive $zip): ?int {
    $single=null;
    foreach (diadoc_invoice_connection_members($row,$zip) as $index=>$member) {
        if (diadoc_invoice_presentation_kind($zip,$index,$member)===null) continue;
        if ($single!==null) return null;
        $single=$index;
    }
    return $single;
}

function diadoc_invoice_presentation_prime(array $row,?ZipArchive $zip=null,bool $refreshMissing=false): string {
    $path=diadoc_invoice_presentation_index_path($row);
    $cached=diadoc_invoice_presentation_index_read($path);
    if ($cached!==false && (!$refreshMissing || $cached!==null)) return 'cached';
    $owned=$zip===null;
    $zip??=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return 'unavailable';
    try {
        $index=diadoc_invoice_presentation_archive_single($row,$zip);
        // A missing child can change a single-file preview into a package.
        if (DiadocPdfIndex::pending($zip->filename)) return 'unavailable';
    } catch (Throwable) {
        return 'error';
    } finally { if ($owned) $zip->close(); }

    $folder=dirname($path);
    if (!is_dir($folder) && !@mkdir($folder,0700) && !is_dir($folder)) return 'error';
    $temp=@tempnam($folder,'index-');
    if ($temp===false) return 'error';
    $value=$index===null ? '-' : (string)$index;
    try {
        if (@file_put_contents($temp,$value)!==strlen($value)) return 'error';
        if (@rename($temp,$path)) return 'indexed';
        return diadoc_invoice_presentation_index_read($path)!==false ? 'cached' : 'error';
    } finally { if (is_file($temp)) @unlink($temp); }
}

function diadoc_invoice_presentation_escape(mixed $value): string {
    return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}

function diadoc_invoice_presentation_summary(array $details): string {
    $fields='';
    foreach ($details as $label=>$value) {
        if ($value==='') continue;
        $fields.='<dt>'.diadoc_invoice_presentation_escape($label).'</dt><dd>'.diadoc_invoice_presentation_escape($value).'</dd>';
    }
    return $fields==='' ? '' : '<dl>'.$fields.'</dl>';
}

function diadoc_invoice_presentation_table(array $columns,array $rows): string {
    if (!$rows) return '';
    $html='<div class="scroll"><table>';
    if ($columns) $html.='<thead><tr>'.implode('',array_map(static fn(string $column): string=>
        '<th scope="col">'.diadoc_invoice_presentation_escape($column).'</th>',$columns)).'</tr></thead>';
    $html.='<tbody>';
    foreach ($rows as $row) {
        $html.='<tr>';
        foreach ($row as $value) $html.='<td>'.diadoc_invoice_presentation_escape($value).'</td>';
        $html.='</tr>';
    }
    return $html.'</tbody></table></div>';
}

function diadoc_invoice_presentation_xml_html(DOMElement $invoice,bool &$truncated=false,bool $upd=false): string {
    if ($invoice->namespaceURI===DIADOC_COMMERCEML_NAMESPACE) {
        $xpath=diadoc_commerceml_xpath($invoice->ownerDocument);
        $reference=diadoc_commerceml_invoice_reference($invoice);
        $summary=diadoc_invoice_presentation_summary([
            'Номер счёта'=>$reference['number']??'','Дата счёта'=>$reference['date']??'',
            'Валюта'=>diadoc_commerceml_value($xpath,'c:Валюта',$invoice),
            'Всего к оплате'=>diadoc_commerceml_value($xpath,'c:Сумма',$invoice),
        ]);
        $rows=array_map(static fn(array $item): array=>[$item['label'],$item['quantity'],$item['unitPrice'],
            sprintf('%d.%02d',intdiv($item['amountMinor'],100),$item['amountMinor']%100)],diadoc_commerceml_invoice_items($invoice));
        return $summary.diadoc_invoice_presentation_table(['Наименование','Количество','Цена','Сумма'],$rows);
    }
    $xpath=new DOMXPath($invoice->ownerDocument);
    $text=static fn(string $path,DOMNode $element): string=>trim((string)$xpath->evaluate('string('.$path.')',$element));
    $html=diadoc_invoice_presentation_summary([
        ($upd?'Номер УПД':'Номер счёта')=>$text($upd ? '(*[local-name()="СвСчФакт"]/@НомерДок)[1]'
            : '(@НомерДок | @Number | ./*[local-name()="Number"])[1]',$invoice),
        ($upd?'Дата УПД':'Дата счёта')=>$text($upd ? '(*[local-name()="СвСчФакт"]/@ДатаДок)[1]'
            : '(@ДатаДок | @Date | ./*[local-name()="Date"])[1]',$invoice),
        'Валюта'=>$text('(.//*[local-name()="ДенИзм"]/@НаимОКВ | @Currency | ./*[local-name()="Currency"])[1]',$invoice),
        'Назначение платежа'=>$text('(.//*[local-name()="ДопСв"]/@НазнПл | ./*[local-name()="PaymentPurpose"])[1]',$invoice),
    ]);
    foreach (['Продавец'=>['СвПрод','СвПоставщик','Seller','Supplier','SellerInfo'],
        'Покупатель'=>['СвПокуп','Buyer','Customer'], 'Получатель средств'=>['ПолучДнСр'],'Плательщик'=>['СвПлат']] as $label=>$names) {
        $where=implode(' or ',array_map(static fn(string $name): string=>'local-name()="'.$name.'"',$names));
        $party=$xpath->query('.//*['.$where.']',$invoice)->item(0);
        if (!$party) continue;
        $details=diadoc_invoice_presentation_summary([
            'Наименование'=>$text('(@НаимОрг | .//@НаимОрг | @Name | ./*[local-name()="Name"])[1]',$party),
            'ИНН'=>$text('(@ИНН | .//@ИННЮЛ | .//@ИННФЛ | @Inn | ./*[local-name()="Inn"])[1]',$party),
            'КПП'=>$text('(@КПП | .//@КПП | @Kpp)[1]',$party),
            'Адрес'=>$text('(.//@АдрТекст | @Address | ./*[local-name()="Address"])[1]',$party),
            'Банк'=>$text('(.//@НаимБанк)[1]',$party),'БИК'=>$text('(.//@БИК)[1]',$party),
            'Счёт'=>$text('(.//@НомерСчета)[1]',$party),'Корр. счёт'=>$text('(.//@КорСчет)[1]',$party),
        ]);
        if ($details!=='') $html.='<section><h2>'.diadoc_invoice_presentation_escape($label).'</h2>'.$details.'</section>';
    }
    $services=$xpath->query($upd ? './*[local-name()="ТаблСчФакт"]/*[local-name()="СведТов"]'
        : './/*[local-name()="СведТовЦенПок" or local-name()="LineItem"]',$invoice);
    $rows=[];
    foreach ($services as $service) {
        if (count($rows)>=DIADOC_PRESENTATION_ROW_LIMIT) {
            $truncated=true;
            break;
        }
        $rows[]=[
            $text('(@НомСтр | @LineNumber)[1]',$service),
            $text('(@НаимТов | @Name | ./*[local-name()="Name"])[1]',$service),
            $text('(@КолТов | @Quantity)[1]',$service),$text('(@НаимЕдИзм | @Unit)[1]',$service),
            $text('(@ЦенаТов | @Price)[1]',$service),$text('(@СтТовБезНДС | @Net)[1]',$service),
            $text('(.//*[local-name()="СумНал"] | @Tax)[1]',$service),$text('(@СтТовУчНал | @Total)[1]',$service),
        ];
    }
    $html.=diadoc_invoice_presentation_table(['№','Наименование','Количество','Ед.','Цена','Без НДС','НДС','Сумма'],$rows);
    $html.=diadoc_invoice_presentation_summary([
        'Итого без НДС'=>$text('(.//*[local-name()="ВсегоОпл"]/@СтТовБезНДСВсего)[1]',$invoice),
        'К оплате'=>$text('(.//*[local-name()="ВсегоОпл"]/@СтТовУчНалВсего | @Total | ./*[local-name()="Total"])[1]',$invoice),
    ]);
    return $html;
}

function diadoc_invoice_presentation_number(float $value,int $format=0,string $pattern='',bool $base1904=false): string {
    if (!is_finite($value)) return '';
    $pattern=preg_replace('/"[^"]*"|\\\\.|\[[^]]*\]/u','',strtolower($pattern))??'';
    $date=in_array($format,[14,15,16,17,22,27,28,29,30,31,34,35,36,50,51,52,53,54,57,58],true)
        || preg_match('/[dy]/',$pattern)===1;
    $time=in_array($format,[18,19,20,21,22,32,33,45,46,47,55,56],true) || preg_match('/[hs]/',$pattern)===1;
    if (($date || $time) && $value>=0 && $value<2_958_000) {
        $base=$base1904?'1904-01-01':'1899-12-30';
        $seconds=(int)round($value*86400);
        $stamp=(new DateTimeImmutable($base,new DateTimeZone('UTC')))->getTimestamp()+$seconds;
        return gmdate($date ? ($time?'d.m.Y H:i:s':'d.m.Y') : 'H:i:s',$stamp);
    }
    if (in_array($format,[9,10],true) || str_contains($pattern,'%')) return sprintf('%.15g',$value*100).' %';
    return sprintf('%.15g',$value);
}

function diadoc_invoice_presentation_add_cell(array &$rows,int $row,int $column,string $value,array &$budget,bool &$truncated): void {
    if ($value==='') return;
    if ($row>DIADOC_PRESENTATION_ROW_LIMIT || $column>=DIADOC_PRESENTATION_COLUMN_LIMIT
        || $budget[0]<=0 || $budget[1]<=0) {
        $truncated=true;
        return;
    }
    $bounded=mb_strcut($value,0,min(4000,$budget[1]),'UTF-8');
    if ($bounded!==$value) $truncated=true;
    if ($bounded==='') return;
    $budget[0]--;
    $budget[1]-=strlen($bounded);
    $rows[$row][$column]=$bounded;
}

function diadoc_invoice_presentation_xlsx_sheet(ZipArchive $zip,string $path,array $shared,array $formats,array $patterns,
    bool $base1904,array &$budget,bool &$truncated): array {
    $data=diadoc_invoice_presentation_xlsx_xml($zip,$path);
    if ($data->documentElement?->localName!=='worksheet') directory_xlsx_error();
    $rows=[];
    foreach ($data->getElementsByTagNameNS('*','row') as $row) {
        $number=(int)$row->getAttribute('r');
        if ($number<1) continue;
        foreach ($row->getElementsByTagNameNS('*','c') as $cell) {
            if (!preg_match('/^([A-Z]{1,3})[1-9][0-9]*$/D',$cell->getAttribute('r'),$ref)) continue;
            $column=0;
            foreach (str_split($ref[1]) as $letter) $column=$column*26+ord($letter)-64;
            $type=$cell->getAttribute('t');
            $value=$cell->getElementsByTagNameNS('*','v')->item(0)?->textContent??'';
            $inline=$type==='inlineStr' ? $cell->getElementsByTagNameNS('*','is')->item(0) : null;
            $format=$formats[(int)$cell->getAttribute('s')]??0;
            $value=match ($type) {
                's'=>ctype_digit($value) ? ($shared[(int)$value]??'') : '',
                'inlineStr'=>$inline!==null ? directory_xlsx_text($inline) : '',
                'b'=>$value==='1' ? 'Да' : ($value==='0' ? 'Нет' : ''),
                '', 'n'=>is_numeric($value) ? diadoc_invoice_presentation_number((float)$value,$format,$patterns[$format]??'',$base1904) : $value,
                default=>$value,
            };
            diadoc_invoice_presentation_add_cell($rows,$number,$column-1,$value,$budget,$truncated);
            if ($budget[0]<=0 || $budget[1]<=0) {
                $truncated=true;
                break 2;
            }
        }
    }
    return $rows;
}

function diadoc_invoice_presentation_xlsx_zip(string $data,callable $read): mixed {
    $path=tempnam(private_dir(),'diadoc-preview-');
    if ($path===false) return null;
    $zip=new ZipArchive();
    $opened=false;
    try {
        if (file_put_contents($path,$data)!==strlen($data)) return null;
        $opened=$zip->open($path,ZipArchive::RDONLY)===true;
        return $opened ? $read($zip) : null;
    } catch (ApiError) { return null; }
    finally {
        if ($opened) $zip->close();
        @unlink($path);
    }
}

function diadoc_invoice_presentation_xlsx_xml(ZipArchive $zip,string $path): DOMDocument {
    $entry=$zip->statName($path);
    if (!$entry || $entry['size']>DIADOC_PRESENTATION_XLSX_PART_BYTES) directory_xlsx_error();
    return directory_xlsx_xml($zip,$path);
}

function diadoc_invoice_presentation_xlsx_book(ZipArchive $zip): array {
    $book=diadoc_invoice_presentation_xlsx_xml($zip,'xl/workbook.xml');
    if ($book->documentElement?->localName!=='workbook') return [$book,[]];
    $relationships=[];
    foreach (diadoc_invoice_presentation_xlsx_xml($zip,'xl/_rels/workbook.xml.rels')->getElementsByTagNameNS('*','Relationship') as $link) {
        if ($link->getAttribute('TargetMode')==='External' || !str_ends_with($link->getAttribute('Type'),'/worksheet')) continue;
        $part=preg_replace('~^(?:/xl/)?~','xl/',$link->getAttribute('Target'),1);
        if (!preg_match('~^xl/worksheets/[a-zA-Z0-9_-]+\.xml$~D',$part)) continue;
        $entry=$zip->statName($part);
        if ($entry && $entry['size']>0 && $entry['size']<=DIADOC_PRESENTATION_XLSX_PART_BYTES) $relationships[$link->getAttribute('Id')]=$part;
    }
    $sheets=[];
    foreach ($book->getElementsByTagNameNS('*','sheet') as $sheet) {
        if (in_array($sheet->getAttribute('state'),['hidden','veryHidden'],true)) continue;
        $id=$sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','id');
        if (isset($relationships[$id])) $sheets[]=['name'=>$sheet->getAttribute('name'),'part'=>$relationships[$id]];
        if (count($sheets)>DIADOC_PRESENTATION_SHEET_LIMIT) break;
    }
    return [$book,$sheets];
}

function diadoc_invoice_presentation_xlsx(string $data,bool &$truncated=false): array {
    return diadoc_invoice_presentation_xlsx_zip($data,static function(ZipArchive $zip) use (&$truncated): array {
        [$book,$parts]=diadoc_invoice_presentation_xlsx_book($zip);
        $props=$book->getElementsByTagNameNS('*','workbookPr')->item(0);
        $base1904=$props instanceof DOMElement && in_array($props->getAttribute('date1904'),['1','true'],true);
        $shared=$formats=$patterns=[];
        if ($zip->locateName('xl/sharedStrings.xml')!==false) {
            foreach (diadoc_invoice_presentation_xlsx_xml($zip,'xl/sharedStrings.xml')->getElementsByTagNameNS('*','si') as $i=>$item) {
                if ($i>=32_000) break;
                $shared[]=mb_substr(directory_xlsx_text($item),0,2000);
            }
        }
        if ($zip->locateName('xl/styles.xml')!==false) {
            $styles=diadoc_invoice_presentation_xlsx_xml($zip,'xl/styles.xml');
            foreach ($styles->getElementsByTagNameNS('*','numFmt') as $format) {
                $patterns[(int)$format->getAttribute('numFmtId')]=$format->getAttribute('formatCode');
            }
            $xfs=$styles->getElementsByTagNameNS('*','cellXfs')->item(0);
            if ($xfs instanceof DOMElement) {
                foreach ($xfs->getElementsByTagNameNS('*','xf') as $format) $formats[]=(int)$format->getAttribute('numFmtId');
            }
        }
        $sheets=[];
        $budget=[DIADOC_PRESENTATION_CELL_LIMIT,DIADOC_PRESENTATION_TEXT_BYTES];
        foreach ($parts as $sheet) {
            if (count($sheets)>=DIADOC_PRESENTATION_SHEET_LIMIT || $budget[0]<=0 || $budget[1]<=0) {
                $truncated=true;
                break;
            }
            $rows=diadoc_invoice_presentation_xlsx_sheet($zip,$sheet['part'],$shared,$formats,$patterns,$base1904,$budget,$truncated);
            $sheets[]=['name'=>$sheet['name'],'rows'=>$rows];
        }
        return $sheets;
    })??[];
}

function diadoc_invoice_presentation_uint16(string $bytes,int $offset): int {
    return unpack('v',$bytes,$offset)[1];
}

function diadoc_invoice_presentation_uint32(string $bytes,int $offset): int {
    return unpack('V',$bytes,$offset)[1];
}

function diadoc_invoice_presentation_compound_chain(string $bytes,array $fat,int $first,int $sector,int $base,int $limit): string {
    $result='';
    $seen=[];
    while (isset($fat[$first]) && !isset($seen[$first]) && strlen($result)<$limit) {
        $at=$base+$first*$sector;
        if ($at+$sector>strlen($bytes)) break;
        $seen[$first]=true;
        $result.=substr($bytes,$at,$sector);
        $first=$fat[$first];
    }
    return substr($result,0,$limit);
}

// Read the OLE sector chains for the Workbook stream; all other streams are ignored.
function diadoc_invoice_presentation_workbook_stream(string $bytes): ?string {
    if (strlen($bytes)<512 || !str_starts_with($bytes,"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1")) return null;
    $shift=diadoc_invoice_presentation_uint16($bytes,30);
    if (!in_array($shift,[9,12],true) || diadoc_invoice_presentation_uint16($bytes,32)!==6) return null;
    $sector=1<<$shift;
    $maxSector=intdiv(strlen($bytes),$sector)-1;
    $fatCount=diadoc_invoice_presentation_uint32($bytes,44);
    if ($fatCount<1 || $fatCount>2*(int)ceil(4*$maxSector/$sector)) return null;
    $fatSectors=array_values(unpack('V109',$bytes,76));
    $difat=diadoc_invoice_presentation_uint32($bytes,68);
    $left=min(diadoc_invoice_presentation_uint32($bytes,72),$maxSector);
    $seen=[];
    while ($left>0 && $difat<$maxSector && !isset($seen[$difat]) && count($fatSectors)<$fatCount) {
        $seen[$difat]=true;
        $next=array_values(unpack('V*',substr($bytes,($difat+1)*$sector,$sector)));
        $difat=array_pop($next);
        array_push($fatSectors,...$next);
        $left--;
    }
    $fat=[];
    $activeFatSectors=array_slice($fatSectors,0,$fatCount);
    if (count($activeFatSectors)!==$fatCount || count(array_unique($activeFatSectors))!==$fatCount) return null;
    foreach ($activeFatSectors as $id) {
        if ($id>=$maxSector) return null;
        array_push($fat,...array_values(unpack('V*',substr($bytes,($id+1)*$sector,$sector))));
    }
    $directory=diadoc_invoice_presentation_compound_chain($bytes,$fat,diadoc_invoice_presentation_uint32($bytes,48),
        $sector,$sector,min(strlen($bytes),512_000));
    $book=$root=null;
    for ($at=0;$at+128<=strlen($directory);$at+=128) {
        $length=diadoc_invoice_presentation_uint16($directory,$at+64);
        if ($length<2 || $length>64) continue;
        $name=mb_convert_encoding(substr($directory,$at,$length-2),'UTF-8','UTF-16LE');
        $type=ord($directory[$at+66]);
        $stream=[diadoc_invoice_presentation_uint32($directory,$at+116),diadoc_invoice_presentation_uint32($directory,$at+120)];
        if ($type===5) $root=$stream;
        if ($type===2 && in_array($name,['Workbook','Book'],true)) $book=$stream;
    }
    if ($book===null || $book[1]<4 || $book[1]>strlen($bytes)) return null;
    if ($book[1]>=4096) {
        $stream=diadoc_invoice_presentation_compound_chain($bytes,$fat,$book[0],$sector,$sector,$book[1]);
    } else {
        if ($root===null || $root[1]>strlen($bytes)) return null;
        $miniStream=diadoc_invoice_presentation_compound_chain($bytes,$fat,$root[0],$sector,$sector,$root[1]);
        $miniLength=min(diadoc_invoice_presentation_uint32($bytes,64),$maxSector)*$sector;
        $miniTable=diadoc_invoice_presentation_compound_chain($bytes,$fat,diadoc_invoice_presentation_uint32($bytes,60),$sector,$sector,$miniLength);
        $miniFat=$miniTable==='' ? [] : array_values(unpack('V*',$miniTable));
        $stream=diadoc_invoice_presentation_compound_chain($miniStream,$miniFat,$book[0],64,0,$book[1]);
    }
    return strlen($stream)===$book[1] ? $stream : null;
}

function diadoc_invoice_presentation_biff_record(string $bytes,int &$offset): ?array {
    if ($offset+4>strlen($bytes)) return null;
    $kind=diadoc_invoice_presentation_uint16($bytes,$offset);
    $length=diadoc_invoice_presentation_uint16($bytes,$offset+2);
    $offset+=4;
    if ($offset+$length>strlen($bytes)) return null;
    $record=substr($bytes,$offset,$length);
    $offset+=$length;
    return [$kind,$record];
}

function diadoc_invoice_presentation_sst_read(array $parts,array &$cursor,int $length): ?string {
    $result='';
    while ($length>0 && isset($parts[$cursor[0]])) {
        $part=$parts[$cursor[0]];
        $take=min($length,strlen($part)-$cursor[1]);
        $result.=substr($part,$cursor[1],$take);
        $cursor[1]+=$take;
        $length-=$take;
        if ($length>0) $cursor=[$cursor[0]+1,0];
    }
    return $length===0 ? $result : null;
}

function diadoc_invoice_presentation_biff_string(array $parts,array &$cursor): ?string {
    $fields=diadoc_invoice_presentation_sst_read($parts,$cursor,3);
    if ($fields===null) return null;
    $characters=diadoc_invoice_presentation_uint16($fields,0);
    $flags=ord($fields[2]);
    $rich=($flags&8) ? diadoc_invoice_presentation_sst_read($parts,$cursor,2) : "\0\0";
    $extra=($flags&4) ? diadoc_invoice_presentation_sst_read($parts,$cursor,4) : "\0\0\0\0";
    if ($rich===null || $extra===null) return null;
    $skip=4*diadoc_invoice_presentation_uint16($rich,0)+diadoc_invoice_presentation_uint32($extra,0);
    if ($skip>DIADOC_PRESENTATION_WORKBOOK_BYTES) return null;
    $result='';
    while ($characters>0) {
        $part=$parts[$cursor[0]]??null;
        if ($part===null) return null;
        $width=($flags&1) ? 2 : 1;
        $take=min($characters,intdiv(strlen($part)-$cursor[1],$width));
        if ($take>0) {
            $size=$take*$width;
            if (mb_strlen($result)<2000) {
                $result.=mb_convert_encoding(substr($part,$cursor[1],$size),'UTF-8',$width===2?'UTF-16LE':'ISO-8859-1');
            }
            $cursor[1]+=$size;
            $characters-=$take;
        }
        if ($characters>0) {
            // CONTINUE can switch character width mid-string; its first byte gives the new encoding.
            $cursor=[$cursor[0]+1,0];
            $encoding=diadoc_invoice_presentation_sst_read($parts,$cursor,1);
            if ($encoding===null) return null;
            $flags=ord($encoding);
        }
    }
    if ($skip>0 && diadoc_invoice_presentation_sst_read($parts,$cursor,$skip)===null) return null;
    return mb_substr($result,0,2000);
}

function diadoc_invoice_presentation_biff_shared(array $parts): array {
    if (strlen($parts[0])<8) return [];
    $count=min(32_000,diadoc_invoice_presentation_uint32($parts[0],4));
    $cursor=[0,8];
    $result=[];
    for ($index=0;$index<$count;$index++) {
        $string=diadoc_invoice_presentation_biff_string($parts,$cursor);
        if ($string===null) break;
        $result[]=$string;
    }
    return $result;
}

function diadoc_invoice_presentation_biff_rk(int $raw): float {
    if ($raw&2) {
        $value=($raw>=0x80000000 ? $raw-0x100000000 : $raw)>>2;
    } else {
        $value=unpack('e',pack('V2',0,$raw&0xfffffffc))[1];
    }
    return ($raw&1) ? $value/100 : $value;
}

function diadoc_invoice_presentation_xls_sheet(string $data,int $offset,array $shared,array $formats,array $patterns,
    bool $base1904,array &$budget,bool &$truncated): array {
    $rows=[];
    $pending=null;
    $add=static function(int $row,int $column,int $xf,mixed $value) use (&$rows,$formats,$patterns,$base1904,&$budget,&$truncated): void {
        $format=$formats[$xf]??0;
        $value=is_float($value) ? diadoc_invoice_presentation_number($value,$format,$patterns[$format]??'',$base1904) : (string)$value;
        diadoc_invoice_presentation_add_cell($rows,$row+1,$column,$value,$budget,$truncated);
    };
    while ($entry=diadoc_invoice_presentation_biff_record($data,$offset)) {
        [$kind,$bytes]=$entry;
        $length=strlen($bytes);
        if ($kind===0x000a) break;
        if ($budget[0]<=0 || $budget[1]<=0) {
            $truncated=true;
            break;
        }
        if ($kind===0x0207 && $pending!==null) {
            $cursor=[0,0];
            $value=diadoc_invoice_presentation_biff_string([$bytes],$cursor);
            $add($pending[0],$pending[1],$pending[2],$value??'');
        }
        $pending=null;
        if ($length<6 || !in_array($kind,[0x00fd,0x0203,0x027e,0x00bd,0x0006,0x0204,0x0205],true)) continue;
        $row=diadoc_invoice_presentation_uint16($bytes,0);
        $column=diadoc_invoice_presentation_uint16($bytes,2);
        $xf=diadoc_invoice_presentation_uint16($bytes,4);
        if ($kind===0x00bd) {
            for ($n=4;$n+6<=$length-2;$n+=6,$column++) {
                $add($row,$column,diadoc_invoice_presentation_uint16($bytes,$n),
                    diadoc_invoice_presentation_biff_rk(diadoc_invoice_presentation_uint32($bytes,$n+2)));
            }
            continue;
        }
        $cursor=[0,6];
        // FORMULA contributes only its stored result. BIFF formula instructions are never interpreted.
        $value=match ($kind) {
            0x00fd=>$length>=10 ? ($shared[diadoc_invoice_presentation_uint32($bytes,6)]??'') : '',
            0x0203=>$length>=14 ? unpack('e',$bytes,6)[1] : '',
            0x027e=>$length>=10 ? diadoc_invoice_presentation_biff_rk(diadoc_invoice_presentation_uint32($bytes,6)) : '',
            0x0204=>diadoc_invoice_presentation_biff_string([$bytes],$cursor)??'',
            0x0205=>$length>=8 ? ($bytes[7]==="\0" ? ($bytes[6]==="\0"?'Нет':'Да') : '#Ошибка') : '',
            0x0006=>$length>=14 && substr($bytes,12,2)!=="\xff\xff" ? unpack('e',$bytes,6)[1] : '',
        };
        if ($kind===0x0006 && $length>=14 && substr($bytes,12,2)==="\xff\xff") {
            if ($bytes[6]==="\0") $pending=[$row,$column,$xf];
            if ($bytes[6]==="\x01") $value=$bytes[8]==="\0"?'Нет':'Да';
            if ($bytes[6]==="\x02") $value='#Ошибка';
        }
        $add($row,$column,$xf,$value);
    }
    ksort($rows);
    return $rows;
}

function diadoc_invoice_presentation_biff_book_start(string $data): ?int {
    $offset=0;
    $first=diadoc_invoice_presentation_biff_record($data,$offset);
    return $first!==null && $first[0]===0x0809 && strlen($first[1])>=4
        && diadoc_invoice_presentation_uint16($first[1],0)===0x0600
        && diadoc_invoice_presentation_uint16($first[1],2)===0x0005 ? $offset : null;
}

function diadoc_invoice_presentation_xls(string $data,bool &$truncated=false): array {
    $offset=diadoc_invoice_presentation_biff_book_start($data);
    if ($offset===null) return [];
    $sheets=$shared=$formats=$patterns=[];
    $base1904=false;
    while ($entry=diadoc_invoice_presentation_biff_record($data,$offset)) {
        [$kind,$record]=$entry;
        $length=strlen($record);
        if ($kind===0x000a) break;
        if ($kind===0x0085 && $length>=8 && $record[4]==="\0" && $record[5]==="\0") {
            if (count($sheets)<DIADOC_PRESENTATION_SHEET_LIMIT) {
                $width=(ord($record[7])&1) ? 2 : 1;
                $name=mb_convert_encoding(substr($record,8,ord($record[6])*$width),'UTF-8',$width===2?'UTF-16LE':'ISO-8859-1');
                $sheets[]=['name'=>$name,'offset'=>diadoc_invoice_presentation_uint32($record,0)];
            } else $truncated=true;
        }
        if ($kind===0x0022 && $length>=2) $base1904=diadoc_invoice_presentation_uint16($record,0)===1;
        if ($kind===0x00e0 && $length>=4) $formats[]=diadoc_invoice_presentation_uint16($record,2);
        if ($kind===0x041e && $length>=5) {
            $cursor=[0,2];
            $patterns[diadoc_invoice_presentation_uint16($record,0)]=diadoc_invoice_presentation_biff_string([$record],$cursor)??'';
        }
        if ($kind===0x00fc) {
            $parts=[$record];
            while (($saved=$offset) && ($continuation=diadoc_invoice_presentation_biff_record($data,$offset)) && $continuation[0]===0x003c) {
                $parts[]=$continuation[1];
            }
            $offset=$saved;
            $shared=diadoc_invoice_presentation_biff_shared($parts);
        }
    }
    $preview=[];
    $budget=[DIADOC_PRESENTATION_CELL_LIMIT,DIADOC_PRESENTATION_TEXT_BYTES];
    foreach ($sheets as $sheet) {
        if ($budget[0]<=0 || $budget[1]<=0) {
            $truncated=true;
            break;
        }
        $preview[]=['name'=>$sheet['name'],'rows'=>diadoc_invoice_presentation_xls_sheet(
            $data,$sheet['offset'],$shared,$formats,$patterns,$base1904,$budget,$truncated)];
    }
    return $preview;
}

function diadoc_invoice_presentation_sheets(array $sheets,bool &$truncated=false): string {
    $links='';
    $parts='';
    $remaining=DIADOC_PRESENTATION_CELL_LIMIT;
    foreach ($sheets as $i=>$sheet) {
        $number=$i+1;
        $name=diadoc_invoice_presentation_escape($sheet['name'] ?: 'Лист '.$number);
        $links.='<a href="#sheet-'.$number.'">'.$name.'</a>';
        $parts.='<section id="sheet-'.$number.'"><h2>'.$name.'</h2>';
        $rows=[];
        $lastColumn=0;
        foreach ($sheet['rows'] as $row) $lastColumn=max($lastColumn,max(array_keys($row)));
        foreach ($sheet['rows'] as $rowNumber=>$source) {
            if ($remaining<$lastColumn+2) {
                $truncated=true;
                break;
            }
            $row=[(string)$rowNumber];
            for ($col=0;$col<=$lastColumn;$col++) $row[]=$source[$col]??'';
            $rows[]=$row;
            $remaining-=count($row);
        }
        $parts.=($rows ? diadoc_invoice_presentation_table([],$rows) : '<p>На листе нет данных для просмотра.</p>').'</section>';
        if ($truncated && $remaining<$lastColumn+2) break;
    }
    if ($links==='') return '';
    return '<nav aria-label="Листы книги">'.$links.'</nav>'.$parts;
}

function diadoc_invoice_presentation_html(string $name,string $html): string {
    $safeName=diadoc_invoice_presentation_escape($name);
    return '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>'.$safeName.'</title><style>:root{color-scheme:light dark}body{font:15px system-ui,sans-serif;line-height:1.45;color:CanvasText;background:Canvas;margin:2rem auto;max-width:76rem;padding:0 1rem}'
        .'h1{font-size:1.4rem;overflow-wrap:anywhere}h2{font-size:1.1rem}a{color:inherit}dl{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.25rem .75rem}'
        .'dt{font-weight:600}dd{margin:0;overflow-wrap:anywhere}.scroll{overflow:auto}table{border-collapse:collapse;min-width:100%;margin:1rem 0}'
        .'td,th{border:1px solid ButtonBorder;padding:.35rem .5rem;vertical-align:top;white-space:pre-wrap;min-width:2ch}th{background:ButtonFace;text-align:left}'
        .'td:empty{min-width:2rem}nav{display:flex;flex-wrap:wrap;gap:.5rem 1rem}</style></head><body><main><h1>'.$safeName.'</h1>'
        .$html.'</main></body></html>';
}

function diadoc_invoice_presentation_send(array $row,string $bucket,int $index,?string $version,?string $downloadUrl=null,
    ?array $supportKind=null): never {
    if (!is_string($row['archive_version']) || $version===null || !hash_equals($row['archive_version'],$version)) {
        throw new ApiError('archive_changed','Архив обновился. Откройте карточку заново.',409);
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    if (!$zip) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    try {
        $member=diadoc_invoice_connection_members($row,$zip)[$index]??null;
        $kind=$member ? ($supportKind??diadoc_invoice_presentation_kind($zip,$index,$member)) : null;
        if ($kind===null) throw new ApiError('not_found','Файл для просмотра не найден.',404);
        $name=$kind['title']??$member[1];
        $html='';
        if ($kind['mime']===null) {
            $truncated=false;
            if (isset($kind['invoice'])) $html=diadoc_invoice_presentation_xml_html($kind['invoice'],$truncated);
            elseif (isset($kind['upd'])) $html=diadoc_invoice_presentation_xml_html($kind['upd'],$truncated,true);
            elseif (isset($kind['supportSummary'])) $html=diadoc_invoice_presentation_summary($kind['supportSummary']);
            else {
                if ($kind['format']==='XLSX') {
                    $data=$zip->getFromIndex($index);
                    $sheets=is_string($data) ? diadoc_invoice_presentation_xlsx($data,$truncated) : [];
                } else $sheets=diadoc_invoice_presentation_xls($kind['workbook'],$truncated);
                $html=diadoc_invoice_presentation_sheets($sheets,$truncated);
            }
            $download=$downloadUrl??'?'.http_build_query(['tab'=>$bucket,($bucket==='terminals'?'id':'document')=>(int)$row['id'],
                'file'=>$index,'version'=>$version],'','&',PHP_QUERY_RFC3986);
            $link='<a href="'.diadoc_invoice_presentation_escape($download).'">Скачать оригинал</a>';
            if ($html==='') $html='<p>Содержимое файла не удалось показать.</p>';
            elseif ($truncated) $html='<p>Показана часть документа. Для полного просмотра скачайте оригинал.</p>'.$html;
            $html='<p>'.$link.'</p>'.$html;
        }
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        header("Content-Disposition: inline; filename=\"document\"; filename*=UTF-8''".rawurlencode($name));
        if ($kind['mime']!==null) {
            $stream=$zip->getStreamIndex($index);
            if (!is_resource($stream)) throw new ApiError('not_found','Файл для просмотра не найден.',404);
            header('Content-Type: '.$kind['mime']);
            header('Content-Length: '.$member[0]);
            header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
            try { fpassthru($stream); } finally { fclose($stream); }
        } else {
            header('Content-Type: text/html; charset=utf-8');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
            echo diadoc_invoice_presentation_html($name,$html);
        }
    } finally { $zip->close(); }
    exit;
}
