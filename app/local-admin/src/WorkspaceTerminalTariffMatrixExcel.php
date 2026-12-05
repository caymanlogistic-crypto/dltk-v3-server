<?php
declare(strict_types=1);

function workspace_terminal_tariff_matrix_omitted_rows(array $matrix): array {
    $rows=[];
    if (isset($matrix['structure'][2]) && !isset($matrix['services'][2])) $rows[]=2;
    if (str_starts_with($matrix['structure'][63][1]??'','*') && !isset($matrix['services'][63])) $rows[]=63;
    return $rows;
}

function workspace_terminal_tariff_matrix_excel_row(int $sourceRow,array $omitted): int {
    $offset=0;
    foreach ($omitted as $row) {
        if ($row<$sourceRow) $offset++;
    }
    return $sourceRow-$offset;
}

function workspace_terminal_tariff_matrix_columns(array $offer,array $catalog,int|string $selected): array {
    $terminals=[];
    foreach ($offer['groups'] as $group) {
        $terminals[$group['label']]=workspace_terminal_tariff_offer_terminal($group,$catalog);
    }
    $columns=[];
    foreach ($offer['matrix']['columns'] as $number=>$column) {
        $terminal=$terminals[$column['label']];
        if (!$selected || $selected===$terminal) {
            $column['mode']=workspace_terminal_tariff_offer_mode($column['label'])??$column['mode'];
            $columns[$number]=$column+['terminal'=>$terminal];
        }
    }
    return $columns;
}

function workspace_terminal_tariff_excel_layout(array $data,int|string $selected,bool $splitNew=false): array {
    $offer=$data['complete'];
    if (!isset($offer['matrix'])) return [$offer,[]];
    $catalog=$data['catalog'];
    $source=workspace_terminal_tariff_matrix_columns($offer,$catalog,0);
    $columns=$selected ? array_filter($source,static fn(array $column): bool=>$column['terminal']===$selected) : $source;
    foreach (array_intersect_key($offer['matrix']['structure'][1]??[],$columns) as $index=>$label) {
        $owner=$catalog['owners'][$columns[$index]['terminal']]??null;
        if ($owner===null) continue;
        $mode=workspace_terminal_tariff_offer_mode($label);
        $offer['matrix']['previousHeadings'][$index]=$label;
        $offer['matrix']['structure'][1][$index]=$owner.($mode ? ' ('.$mode.')' : '');
    }
    $modeOptions=[];
    if ($selected && !$columns && (isset($catalog['options'][$selected]) || isset($data['terminals'][$selected]))) {
        $terminal=$data['terminals'][$selected]??[];
        $modeOptions[$selected]=$terminal['modeOrder']??($splitNew ? ['ГТД','ВТТ'] : ['Общий']);
    } elseif (!$selected) {
        $sourceTerminals=array_fill_keys(array_column($source,'terminal'),true);
        foreach (array_diff_key($data['terminals'],$sourceTerminals) as $id=>$terminal) {
            if (!empty($terminal['revised'])) $modeOptions[$id]=$terminal['modeOrder']??['Общий'];
        }
        ksort($modeOptions);
    }
    if (!$modeOptions) return [$offer,$columns];

    $firstFree=max(array_keys($source))+1;
    foreach ($modeOptions as $id=>$modes) {
        $start=$firstFree;
        $offer['matrix']['structure'][1][$start]=$catalog['labels'][$id]??$data['options'][$id];
        foreach ($modes as $mode) {
            if ($mode!=='Общий') {
                $offer['matrix']['structure'][3][$firstFree]=$mode;
                $offer['matrix']['addedMerges'][]=column_letter($firstFree).'3:'.column_letter($firstFree+2).'3';
            }
            foreach (TERMINAL_TARIFF_SIZES as $size) {
                $columns[$firstFree]=['terminal'=>$id,'mode'=>$mode,'size'=>$size];
                $offer['matrix']['structure'][4][$firstFree++]=$size.'ф';
            }
        }
        $offer['matrix']['addedMerges'][]=column_letter($start).'1:'.column_letter($firstFree-1).'1';
    }
    if ($firstFree-1>TERMINAL_TARIFF_EXCEL_MAX_COLUMNS) {
        throw new ApiError('xlsx_columns','Скачайте тарифы отдельно из карточки терминала.');
    }
    return [$offer,$columns];
}

function workspace_terminal_tariff_matrix_plan(array $sheet,array $matrix,array $columns,bool $trimOriginal=true): array {
    $omitted=$trimOriginal ? workspace_terminal_tariff_matrix_omitted_rows($matrix) : [];
    // The old workbook has its container-size caption in A4.
    if (trim($sheet[4][1]??'')===($matrix['structure'][4][1]??null)) $omitted=[];
    $sourceNumbers=[];
    $structure=[];
    foreach ($sheet as $number=>$cells) {
        $sourceNumber=$number;
        foreach ($omitted as $row) {
            if ($row<=$sourceNumber) $sourceNumber++;
        }
        $sourceNumbers[$sourceNumber]=$cells;
        foreach ($cells as $column=>$value) {
            if (isset($matrix['services'][$sourceNumber],$columns[$column])) continue;
            $value=trim(preg_replace('/\s+/u',' ',$value));
            if ($sourceNumber===1 && isset($matrix['previousHeadings'][$column])
                && $value===trim(preg_replace('/\s+/u',' ',$matrix['previousHeadings'][$column]))) {
                $value=trim(preg_replace('/\s+/u',' ',$matrix['structure'][1][$column]));
            }
            if ($value!=='') $structure[$sourceNumber][$column]=$value;
        }
    }
    foreach ($matrix['structure'] as $number=>$cells) {
        if (in_array($number,$omitted,true)) continue;
        $expected=array_map(static fn(string $value): string=>trim(preg_replace('/\s+/u',' ',$value)),
            array_intersect_key($cells,[1=>true,2=>true]+$columns));
        if ($expected!=($structure[$number]??[])) directory_xlsx_error(
            'Строка '.workspace_terminal_tariff_matrix_excel_row($number,$omitted).
                '. Сохраните заголовки, услуги и единицы скачанного шаблона.');
        unset($structure[$number]);
    }
    if ($structure) directory_xlsx_error('В книге появились данные за пределами шаблона.');

    $plan=[];
    foreach ($columns as $column) {
        $plan[$column['terminal']]['modeOrder'][$column['mode']]=$column['mode'];
    }
    foreach ($plan as &$terminal) {
        $terminal['modeOrder']=array_values($terminal['modeOrder']);
        $terminal['scheme']=$terminal['modeOrder']===['Общий'] ? 'Единый' : 'Раздельный';
        $terminal['rows']=[];
    }
    unset($terminal);
    foreach ($matrix['services'] as $number=>$service) {
        $normalized=[];
        $excelRow=workspace_terminal_tariff_matrix_excel_row($number,$omitted);
        foreach ($columns as $index=>$column) {
            $raw=trim($sourceNumbers[$number][$index]??'');
            $address=column_letter($index).$excelRow;
            [$value,$rate]=workspace_terminal_tariff_matrix_value($raw,$address,$service['storage']);
            $row=&$normalized[$column['terminal']][$column['mode']];
            $row??=$service+['section'=>'Терминалы','condition'=>'','mode'=>$column['mode'],
                'sourceRow'=>$number,'rawRates'=>[],'rates'=>array_fill_keys(TERMINAL_TARIFF_SIZES,null)];
            $row['rawRates'][$column['size']]=$value;
            $row['rates'][$column['size']]=$rate;
            unset($row);
        }
        foreach ($normalized as $terminal=>$modes) {
            array_push($plan[$terminal]['rows'],...array_values($modes));
        }
    }
    return $plan;
}

function workspace_terminal_tariff_matrix_value(string $raw,string $address,?array $storage): array {
    if ($raw==='') return [null,null];
    if (in_array(mb_strtolower($raw),['—','–','-','по согласованию','запрос'],true)) return [$raw,null];
    if (($storage['kind']??null)==='free_days') {
        if (is_numeric($raw) && (float)$raw>=0 && (float)$raw<=TERMINAL_TARIFF_MAX_FREE_DAYS && floor((float)$raw)===(float)$raw) {
            return [(int)$raw,(float)$raw>0 ? (float)$raw : null];
        }
        directory_xlsx_error('Ячейка '.$address.'. Укажите целое число суток от 0 до 9999 или прочерк.');
    }
    $rate=workspace_terminal_tariff_excel_amount($raw,$address);
    return [$rate,$rate];
}

function workspace_terminal_tariff_excel_visible_columns(array $columns,array $matrixTerminals): array {
    return array_filter($columns,static fn(array $column): bool=>in_array($column['size'],
        $matrixTerminals[$column['terminal']]['modes'][$column['mode']]??[],true));
}

function workspace_terminal_tariff_matrix_workbook(array $offer,array $columns,array $terminals,?array $visibleColumns=null): string {
    $template=base64_decode($offer['matrix']['workbook'],true);
    $originalColumns=$offer['matrix']['columns'];
    $scoped=(bool)array_diff_key($originalColumns,$columns);
    $additional=array_diff_key($columns,$originalColumns);
    $updates=[];
    if (!empty($offer['matrix']['previousHeadings'])) {
        $updates[1]=array_intersect_key($offer['matrix']['structure'][1],$offer['matrix']['previousHeadings']);
    }
    if ($additional) {
        foreach ($offer['matrix']['structure'] as $number=>$labels) {
            if ($headers=array_intersect_key($labels,$additional)) $updates[$number]=($updates[$number]??[])+$headers;
        }
        $blank=array_fill_keys(array_keys($additional),'—');
        foreach ($offer['matrix']['services'] as $number=>$_service) $updates[$number]=$blank;
    }
    foreach ($columns as $index=>$column) {
        $terminal=$terminals[$column['terminal']]??[];
        foreach ($terminal['rows']??[] as $row) {
            if (!isset($offer['matrix']['services'][$row['sourceRow']??0]) || $row['mode']!==$column['mode']
                || (empty($terminal['revised']) && empty($row['patchedRates'][$column['size']]))) continue;
            $updates[$row['sourceRow']][$index]=$row['rawRates'][$column['size']]??null;
        }
    }
    $path=tempnam(sys_get_temp_dir(),'terminal-tariffs-');
    if ($path===false) throw new RuntimeException('Cannot create temporary tariff workbook');
    $zip=new ZipArchive();
    $open=false;
    try {
        if (file_put_contents($path,$template)!==strlen($template) || $zip->open($path)!==true) {
            throw new RuntimeException('Cannot open tariff workbook template');
        }
        $open=true;
        $sheet=directory_xlsx_xml($zip,'xl/worksheets/sheet1.xml');
        $ns=$sheet->documentElement->namespaceURI;
        foreach ($sheet->getElementsByTagNameNS($ns,'row') as $row) {
            $number=(int)$row->getAttribute('r');
            $remaining=$updates[$number]??[];
            $cells=iterator_to_array($row->getElementsByTagNameNS($ns,'c'));
            $rateStyle='';
            foreach ($cells as $cell) {
                $index=column_number(rtrim($cell->getAttribute('r'),'0123456789'));
                if ($index>=3 && $rateStyle==='') $rateStyle=$cell->getAttribute('s');
                if ($index>2 && $scoped && !isset($columns[$index])) {
                    $cell->remove();
                } elseif (array_key_exists($index,$remaining)) {
                    workspace_terminal_tariff_matrix_write_cell($cell,$remaining[$index]);
                    unset($remaining[$index]);
                }
            }
            foreach ($remaining as $index=>$value) {
                if ($value===null) continue;
                $cell=$sheet->createElementNS($ns,'c');
                $cell->setAttribute('r',column_letter($index).$number);
                if ($rateStyle!=='') $cell->setAttribute('s',$rateStyle);
                workspace_terminal_tariff_matrix_write_cell($cell,$value);
                $next=null;
                foreach ($row->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName==='c' &&
                        column_number(rtrim($child->getAttribute('r'),'0123456789'))>$index) {
                        $next=$child;
                        break;
                    }
                }
                $row->insertBefore($cell,$next);
            }
        }
        if ($additional) workspace_terminal_tariff_matrix_add_columns($sheet,$additional,$offer['matrix']['addedMerges']);
        if ($scoped || $visibleColumns!==null) {
            workspace_terminal_tariff_matrix_hide_columns($sheet,$columns,$visibleColumns);
        }
        workspace_terminal_tariff_matrix_remove_rows($sheet,workspace_terminal_tariff_matrix_omitted_rows($offer['matrix']));
        $sheet->getElementsByTagNameNS($ns,'legacyDrawing')->item(0)?->remove();
        workspace_terminal_tariff_matrix_remove_parts($zip,'xl/worksheets/_rels/sheet1.xml.rels',['comments','vmlDrawing']);
        workspace_terminal_tariff_matrix_clean_strings($zip,$sheet);
        $zip->addFromString('xl/worksheets/sheet1.xml',$sheet->saveXML());
        workspace_terminal_tariff_matrix_remove_parts($zip,'xl/_rels/workbook.xml.rels',['calcChain']);
        if (!$zip->close()) throw new RuntimeException('Cannot save tariff workbook');
        $open=false;
        $bytes=file_get_contents($path);
        if ($bytes===false) throw new RuntimeException('Cannot read tariff workbook');
        return $bytes;
    } finally {
        if ($open) $zip->close();
        unlink($path);
    }
}

function workspace_terminal_tariff_matrix_add_columns(DOMDocument $sheet,array $additional,array $ranges): void {
    $ns=$sheet->documentElement->namespaceURI;
    $cols=$sheet->getElementsByTagNameNS($ns,'cols')->item(0);
    $col=$cols->appendChild($sheet->createElementNS($ns,'col'));
    $col->setAttribute('min',(string)min(array_keys($additional)));
    $col->setAttribute('max',(string)max(array_keys($additional)));
    $col->setAttribute('width','12');
    $col->setAttribute('customWidth','1');
    $merges=$sheet->getElementsByTagNameNS($ns,'mergeCells')->item(0);
    foreach ($ranges as $range) $merges->appendChild($sheet->createElementNS($ns,'mergeCell'))->setAttribute('ref',$range);
    $merges->setAttribute('count',(string)$merges->childElementCount);
    $dimension=$sheet->getElementsByTagNameNS($ns,'dimension')->item(0);
    if ($dimension && preg_match('/\d+$/D',$dimension->getAttribute('ref'),$rows)) {
        $dimension->setAttribute('ref','A1:'.column_letter(max(array_keys($additional))).$rows[0]);
    }
}

function workspace_terminal_tariff_matrix_write_cell(DOMElement $cell,string|float|int|null $value): void {
    while ($cell->firstChild) $cell->firstChild->remove();
    $cell->removeAttribute('t');
    if ($value===null) return;
    $doc=$cell->ownerDocument;
    $ns=$cell->namespaceURI;
    if (is_string($value)) {
        $cell->setAttribute('t','inlineStr');
        $inline=$doc->createElementNS($ns,'is');
        $text=$doc->createElementNS($ns,'t');
        $text->appendChild($doc->createTextNode($value));
        $inline->appendChild($text);
        $cell->appendChild($inline);
    } else {
        $cell->appendChild($doc->createElementNS($ns,'v',(string)$value));
    }
}

function workspace_terminal_tariff_matrix_remove_rows(DOMDocument $sheet,array $omitted): void {
    $ns=$sheet->documentElement->namespaceURI;
    foreach (iterator_to_array($sheet->getElementsByTagNameNS($ns,'row')) as $row) {
        $number=(int)$row->getAttribute('r');
        if (in_array($number,$omitted,true)) {
            $row->remove();
            continue;
        }
        $excelRow=workspace_terminal_tariff_matrix_excel_row($number,$omitted);
        if ($number===$excelRow) continue;
        $row->setAttribute('r',(string)$excelRow);
        foreach ($row->getElementsByTagNameNS($ns,'c') as $cell) {
            $cell->setAttribute('r',rtrim($cell->getAttribute('r'),'0123456789').$excelRow);
        }
    }
    $merges=$sheet->getElementsByTagNameNS($ns,'mergeCells')->item(0);
    if ($merges) {
        foreach (iterator_to_array($merges->getElementsByTagNameNS($ns,'mergeCell')) as $merge) {
            [$first,$last]=explode(':',$merge->getAttribute('ref'));
            $firstRow=(int)ltrim($first,'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
            $lastRow=(int)ltrim($last,'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
            if ($firstRow===$lastRow && in_array($firstRow,$omitted,true)) $merge->remove();
        }
        $merges->setAttribute('count',(string)$merges->childElementCount);
        if (!$merges->childElementCount) $merges->remove();
    }
    $xpath=new DOMXPath($sheet);
    foreach ($xpath->query('//@ref | //@sqref | //@activeCell | //@topLeftCell') as $attribute) {
        $attribute->value=preg_replace_callback('/([A-Z]{1,3})([1-9][0-9]*)/',
            static fn(array $match): string=>$match[1].workspace_terminal_tariff_matrix_excel_row((int)$match[2],$omitted),
            $attribute->value);
    }
}

function workspace_terminal_tariff_matrix_clean_strings(ZipArchive $zip,DOMDocument $sheet): void {
    if ($zip->locateName('xl/sharedStrings.xml')===false) return;
    $strings=directory_xlsx_xml($zip,'xl/sharedStrings.xml');
    $ns=$strings->documentElement->namespaceURI;
    $cells=(new DOMXPath($sheet))->query('//*[local-name()="c" and @t="s"]/*[local-name()="v"]');
    $used=[];
    foreach ($cells as $value) $used[(int)$value->textContent]=true;
    $indices=[];
    foreach (iterator_to_array($strings->getElementsByTagNameNS($ns,'si')) as $index=>$item) {
        if (isset($used[$index])) $indices[$index]=count($indices);
        else $item->remove();
    }
    foreach ($cells as $value) $value->textContent=(string)$indices[(int)$value->textContent];
    $strings->documentElement->setAttribute('count',(string)$cells->length);
    $strings->documentElement->setAttribute('uniqueCount',(string)count($indices));
    $zip->addFromString('xl/sharedStrings.xml',$strings->saveXML());
}

function workspace_terminal_tariff_matrix_hide_columns(DOMDocument $sheet,array $columns,?array $visibleColumns=null): void {
    $ns=$sheet->documentElement->namespaceURI;
    $container=$sheet->getElementsByTagNameNS($ns,'cols')->item(0);
    if ($container===null) {
        $container=$sheet->documentElement->insertBefore($sheet->createElementNS($ns,'cols'),
            $sheet->getElementsByTagNameNS($ns,'sheetData')->item(0));
    }
    $columnStyles=[];
    foreach (iterator_to_array($container->getElementsByTagNameNS($ns,'col')) as $col) {
        for ($num=(int)$col->getAttribute('min');$num<=(int)$col->getAttribute('max') && $num<=TERMINAL_TARIFF_EXCEL_MAX_COLUMNS;$num++) {
            $columnStyles[$num]=$col;
        }
        $col->remove();
    }
    $lastColumn=max([2,...array_keys($columnStyles),...array_keys($columns)]);
    for ($num=1;$num<=$lastColumn;$num++) {
        $col=isset($columnStyles[$num]) ? $columnStyles[$num]->cloneNode() : $sheet->createElementNS($ns,'col');
        $col->setAttribute('min',(string)$num);
        $col->setAttribute('max',(string)$num);
        if ($num>2 && !isset(($visibleColumns??$columns)[$num])) $col->setAttribute('hidden','1');
        elseif ($num>2 && $visibleColumns!==null) $col->removeAttribute('hidden');
        $container->appendChild($col);
    }
    $merges=$sheet->getElementsByTagNameNS($ns,'mergeCells')->item(0);
    if ($merges) {
        foreach (iterator_to_array($merges->getElementsByTagNameNS($ns,'mergeCell')) as $merge) {
            $start=explode(':',$merge->getAttribute('ref'),2)[0];
            $index=column_number(rtrim($start,'0123456789'));
            if ($index>2 && !isset($columns[$index])) $merge->remove();
        }
        $merges->setAttribute('count',(string)$merges->childElementCount);
        if (!$merges->childElementCount) $merges->remove();
    }
}

function workspace_terminal_tariff_matrix_remove_parts(ZipArchive $zip,string $relationsPath,array $types): void {
    if ($zip->locateName($relationsPath)===false) return;
    $relations=directory_xlsx_xml($zip,$relationsPath);
    $contentTypes=directory_xlsx_xml($zip,'[Content_Types].xml');
    $base=dirname(dirname($relationsPath)).'/';
    foreach (iterator_to_array($relations->getElementsByTagNameNS('*','Relationship')) as $relation) {
        if (!in_array(basename($relation->getAttribute('Type')),$types,true)) continue;
        $part=$base.$relation->getAttribute('Target');
        $part=preg_replace('~[^/]+/\.\./~','',$part);
        $zip->deleteName($part);
        $relation->remove();
        foreach (iterator_to_array($contentTypes->getElementsByTagNameNS('*','Override')) as $override) {
            if ($override->getAttribute('PartName')==='/'.$part) $override->remove();
        }
    }
    $zip->addFromString($relationsPath,$relations->saveXML());
    $zip->addFromString('[Content_Types].xml',$contentTypes->saveXML());
}
