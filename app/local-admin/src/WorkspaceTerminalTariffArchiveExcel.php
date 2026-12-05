<?php
declare(strict_types=1);

function workspace_terminal_tariff_archive_excel(array $data,int|string $selected): array {
    $matrix=workspace_terminal_tariff_matrix($data,$selected ?: '','','');
    $structure=[1=>[1=>'Вид услуги',2=>'Ед.изм.'],3=>[1=>'Тип контейнера']];
    $columns=$services=$values=$merges=$rateRows=$prototypes=$previousHeadings=[];
    $column=3;
    foreach ($matrix['matrixTerminals'] as $terminal=>$entry) {
        $start=$column;
        $structure[1][$start]=$entry['name'];
        if (isset($data['catalog']['owners'][$terminal])) {
            $previousHeadings[$start]=preg_replace('/\s*\(д\)$/iu','',$entry['name']);
        }
        foreach ($entry['modes'] as $mode=>$sizes) {
            $modeStart=$column;
            if ($mode!=='Общий') $structure[2][$modeStart]=$mode;
            foreach ($sizes as $size) {
                $structure[3][$column]=$size.'ф';
                $columns[$column++]=compact('terminal','mode','size');
            }
            if ($mode!=='Общий' && $column>$modeStart+1) {
                $merges[]=column_letter($modeStart).'2:'.column_letter($column-1).'2';
            }
        }
        if ($column>$start+1) $merges[]=column_letter($start).'1:'.column_letter($column-1).'1';
    }
    $section=null;
    $number=4;
    foreach ($matrix['rows'] as $row) {
        $key=[$row['sheet'],$row['section']];
        if ($key!==$section && $row['sectionLabel']!=='') {
            $structure[$number++]=[1=>$row['sectionLabel']];
        }
        $section=$key;
        $structure[$number]=[1=>$row['service']];
        if ($row['unit']!=='') $structure[$number][2]=$row['unit'];
        $storage=null;
        if (preg_match('/^(?:Нормативный срок хранения|Льготные дни хранения)(?: · |$)/u',$row['service'])) {
            $heading=mb_strtolower($row['sectionLabel']);
            $stage=match (true) {
                str_contains($heading,'после окончания то')=>'after_clearance',
                str_contains($heading,'до окончания то')=>'before_clearance',
                default=>null,
            };
            $storage=['kind'=>'free_days','stage'=>$stage];
        } elseif (preg_match('/^Стоимость хранения · (до|после) окончания ТО(?: · |$)/ui',$row['sectionLabel'],$stage) &&
            preg_match('/^(\d+)\s+день(?:\s*[-–—]\s*(\d+)\s+день|\s+и далее)?$/u',trim($row['service']),$days)) {
            $storage=['kind'=>'daily_rate','stage'=>$stage[1]==='до' ? 'before_clearance' : 'after_clearance',
                'dayFrom'=>(int)$days[1],'dayTo'=>str_ends_with($row['service'],'и далее') ? null : (int)($days[2]??$days[1])];
        }
        $services[$number]=['service'=>$row['service'],'unit'=>$row['unit'],'section'=>$row['sheet'],
            'sourceSection'=>$row['sectionLabel'],'storage'=>$storage];
        $firstTerminal=reset($row['prices']);
        $prototypes[$number]=reset($firstTerminal);
        foreach ($columns as $index=>['terminal'=>$terminal,'mode'=>$mode,'size'=>$size]) {
            $rate=$row['prices'][$terminal][$mode]??$row['prices'][$terminal]['Общий']??null;
            if ($rate!==null) $rateRows[$number][$terminal][$mode]=$rate;
            $numberOfDays=($storage['kind']??null)==='free_days' ? ($rate['rawRates'][$size]??null) : null;
            $values[$number][$index]=$numberOfDays??$rate['rates'][$size]??'—';
        }
        $number++;
    }
    if (!$services && $selected) {
        $structure[1][3]=$data['options'][$selected]??$data['catalog']['labels'][$selected];
        $merges[]='C1:E1';
        foreach (TERMINAL_TARIFF_SIZES as $index=>$size) {
            $structure[3][$index+3]=$size.'ф';
            $columns[$index+3]=['terminal'=>$selected,'mode'=>'Общий','size'=>$size];
        }
    }
    ksort($structure,SORT_NUMERIC);
    return compact('structure','services','columns','values','merges','rateRows','prototypes','previousHeadings');
}

function workspace_terminal_tariff_archive_plan(array $sheet,array $archive): array {
    if (!$archive['services']) directory_xlsx_error('В этой редакции нет строк тарифов для загрузки.');
    $plan=workspace_terminal_tariff_matrix_plan($sheet,$archive,$archive['columns'],false);
    foreach ($plan as $terminal=>&$item) {
        $rows=[];
        foreach ($item['rows'] as $input) {
            $number=$input['sourceRow'];
            $previous=$archive['rateRows'][$number][$terminal][$input['mode']]??null;
            if ($previous===null && !array_filter($input['rawRates'],'is_numeric')) continue;
            $row=$previous??$archive['prototypes'][$number];
            unset($row['from'],$row['through']);
            $row['mode']=$input['mode'];
            $row['storage']=$input['storage']??$row['storage']??null;
            $row['rawRates']=array_replace($previous['rawRates']??[],$input['rawRates']);
            $row['rates']=array_replace($previous['rates']??array_fill_keys(TERMINAL_TARIFF_SIZES,null),
                array_intersect_key($input['rates'],$input['rawRates']));
            $rows[]=$row;
        }
        $item['rows']=$rows;
    }
    unset($item);
    return $plan;
}

function workspace_terminal_tariff_archive_workbook(array $archive,?array $visibleColumns=null): string {
    $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $types='http://schemas.openxmlformats.org/package/2006/content-types';
    $office='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $rels='http://schemas.openxmlformats.org/package/2006/relationships';
    $doc=new DOMDocument('1.0','UTF-8');
    $sheet=$doc->appendChild($doc->createElementNS($ns,'worksheet'));
    $views=$sheet->appendChild($doc->createElementNS($ns,'sheetViews'));
    $view=$views->appendChild($doc->createElementNS($ns,'sheetView'));
    $view->setAttribute('workbookViewId','0');
    $pane=$view->appendChild($doc->createElementNS($ns,'pane'));
    foreach (['xSplit'=>'2','ySplit'=>'3','topLeftCell'=>'C4','activePane'=>'bottomRight','state'=>'frozen'] as $attribute=>$value) {
        $pane->setAttribute($attribute,$value);
    }
    $cols=$sheet->appendChild($doc->createElementNS($ns,'cols'));
    foreach ([[1,1,65],[2,2,13],[3,count($archive['columns'])+2,15]] as [$from,$to,$width]) {
        if ($to<$from) continue;
        $col=$cols->appendChild($doc->createElementNS($ns,'col'));
        foreach (['min'=>$from,'max'=>$to,'width'=>$width,'customWidth'=>1] as $attribute=>$value) {
            $col->setAttribute($attribute,(string)$value);
        }
    }
    $rows=$sheet->appendChild($doc->createElementNS($ns,'sheetData'));
    foreach ($archive['structure'] as $number=>$labels) {
        $row=$rows->appendChild($doc->createElementNS($ns,'row'));
        $row->setAttribute('r',(string)$number);
        $style=$number<=3 || !isset($archive['services'][$number]) ? 1 : 2;
        if ($style===1) {
            $row->setAttribute('s','1');
            $row->setAttribute('customFormat','1');
        }
        $values=$labels+($archive['values'][$number]??[]);
        ksort($values,SORT_NUMERIC);
        foreach ($values as $index=>$value) {
            $cell=$row->appendChild($doc->createElementNS($ns,'c'));
            $cell->setAttribute('r',column_letter($index).$number);
            $cell->setAttribute('s',(string)($style===2 && $index>2 ? 3 : $style));
            workspace_terminal_tariff_matrix_write_cell($cell,$value);
        }
    }
    if ($archive['merges']) {
        $merged=$sheet->appendChild($doc->createElementNS($ns,'mergeCells'));
        foreach ($archive['merges'] as $range) {
            $merged->appendChild($doc->createElementNS($ns,'mergeCell'))->setAttribute('ref',$range);
        }
    }
    if ($visibleColumns!==null) {
        workspace_terminal_tariff_matrix_hide_columns($doc,$archive['columns'],$visibleColumns);
    }
    $styles=<<<XML
    <styleSheet xmlns="$ns">
      <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>
      <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE3DED3"/></patternFill></fill></fills>
      <borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFD0CAC0"/></left><right style="thin"><color rgb="FFD0CAC0"/></right><top style="thin"><color rgb="FFD0CAC0"/></top><bottom style="thin"><color rgb="FFD0CAC0"/></bottom><diagonal/></border></borders>
      <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
      <cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="center"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="center"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf></cellXfs>
      <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
    </styleSheet>
    XML;
    $parts=[
        '[Content_Types].xml'=>"<Types xmlns=\"$types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml\"/><Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml\"/></Types>",
        '_rels/.rels'=>"<Relationships xmlns=\"$rels\"><Relationship Id=\"rId1\" Type=\"$office/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
        'xl/workbook.xml'=>"<workbook xmlns=\"$ns\" xmlns:r=\"$office\"><bookViews><workbookView/></bookViews><sheets><sheet name=\"Терминалы\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>",
        'xl/_rels/workbook.xml.rels'=>"<Relationships xmlns=\"$rels\"><Relationship Id=\"rId1\" Type=\"$office/worksheet\" Target=\"worksheets/sheet1.xml\"/><Relationship Id=\"rId2\" Type=\"$office/styles\" Target=\"styles.xml\"/></Relationships>",
        'xl/worksheets/sheet1.xml'=>$doc->saveXML(),
        'xl/styles.xml'=>$styles,
    ];
    $path=tempnam(sys_get_temp_dir(),'tariffs-archive-');
    if ($path===false) throw new RuntimeException('Cannot create archive workbook');
    try {
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Cannot open archive workbook');
        foreach ($parts as $name=>$xml) $zip->addFromString($name,$xml);
        if (!$zip->close()) throw new RuntimeException('Cannot save archive workbook');
        $result=file_get_contents($path);
        if ($result===false) throw new RuntimeException('Cannot load archive workbook');
        return $result;
    } finally {
        unlink($path);
    }
}
