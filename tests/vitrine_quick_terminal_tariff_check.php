<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalTariffExcel.php';

function quick_tariff_check(bool $result,string $case): void {
    if (!$result) throw new RuntimeException($case);
}

$request=$_GET;
$_GET=[];
$directory=['catalog'=>'entries','id'=>12];
quick_tariff_check(workspace_terminal_tariff_directory_query(12)===$directory,
    'Standalone terminal links have the normal catalog address');
$_GET=['quickCatalog'=>'E'];
quick_tariff_check(workspace_terminal_tariff_directory_query(12)===$directory+['table'=>'vyvoz','quickCatalog'=>'E'],
    'Terminal links in row chunks, tariff forms and back navigation retain the linked iframe context');
$_GET=$request;

quick_tariff_check(workspace_catalog_display_title('trip-customs-modes','╨а╨╡╨╢╨╕╨╝')==='Режим',
    'Customs mode uses the standard title even if the stored display title is malformed');
quick_tariff_check(workspace_catalog_display_title('container-types','Типы контейнеров')==='Типы контейнеров',
    'The title of an ordinary catalog comes from its stored name');

$date='2026-12-01';
$service='Крановые операции на терминале';
$unit='₽';
$section='Дополнительные услуги';
$legacyRows=[];
foreach ([20=>['C5',90.0],40=>['D5',145.50]] as $size=>[$address,$amount]) {
    $legacyRows[]=['service'=>$service,'unit'=>$unit,'size'=>$size,'amount'=>$amount,'cell'=>$address,
        'sourceSection'=>$section,'mode'=>'Общий','kind'=>'rate','status'=>'price','stage'=>'',
        'containerType'=>'','section'=>$section,'cargo'=>'','shipment'=>'','condition'=>'','note'=>''];
}
$group=['key'=>'qa-common','label'=>'QA Terminal','terminalId'=>42,'sheet'=>'Терминалы',
    'effectiveFrom'=>$date,'rows'=>$legacyRows];
$columns=[3=>['size'=>20,'mode'=>'Общий','label'=>'QA Terminal'],4=>['size'=>40,'mode'=>'Общий','label'=>'QA Terminal'],
    5=>['size'=>45,'mode'=>'Общий','label'=>'QA Terminal']];
$structure=[4=>[1=>'Вид услуги',2=>'Ед.',3=>'20ф',4=>'40ф',5=>'45ф'],5=>[1=>$service,2=>$unit]];
$matrix=['structure'=>$structure,'columns'=>$columns,'services'=>[5=>['service'=>$service,'unit'=>$unit,
    'sourceSection'=>$section,'storage'=>null]]];
$xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
  <row r="4"><c r="A4" t="inlineStr"><is><t>Вид услуги</t></is></c><c r="B4" t="inlineStr"><is><t>Ед.</t></is></c>
  <c r="C4" t="inlineStr"><is><t>20ф</t></is></c><c r="D4" t="inlineStr"><is><t>40ф</t></is></c>
  <c r="E4" t="inlineStr"><is><t>45ф</t></is></c></row>
  <row r="5"><c r="A5" t="inlineStr"><is><t>'.$service.'</t></is></c><c r="B5" t="inlineStr"><is><t>'.$unit.'</t></is></c>
  <c r="C5"><v>90</v></c><c r="D5"><v>145.5</v></c></row></sheetData></worksheet>';

$file=tempnam(sys_get_temp_dir(),'qa-quick-tariff-');
try {
    $zip=new ZipArchive();
    quick_tariff_check($zip->open($file,ZipArchive::OVERWRITE)===true,'Create synthetic source workbook');
    $zip->addFromString('xl/worksheets/sheet1.xml',$xml);
    $zip->close();
    $matrix['workbook']=base64_encode(file_get_contents($file));
    $offer=['complete'=>true,'hash'=>'qa-original','effectiveFrom'=>$date,'sequence'=>1,'auditVersion'=>1,
        'groups'=>[$group],'matrix'=>$matrix];
    $catalog=['labels'=>[42=>'QA Terminal'],'ids'=>[42=>42],'options'=>[42=>'QA Terminal']];
    $source=['catalog'=>$catalog,'offers'=>[$offer],'savedRevisions'=>[]];

    $initial=workspace_terminal_tariff_data(12,$date,'42',$source,true)['terminals'][42]['rows'][0];
    quick_tariff_check($initial['sourceRow']===5,'Legacy row preserves original workbook address');
    $quick=workspace_trip_quick_tariff_services([$initial],['BG'=>true],40,workspace_trip_tariff_mode(''));
    quick_tariff_check(reset($quick)['mode']==='Общий','Empty AZ retains the common source rate');
    quick_tariff_check(reset($quick)['source']==='Строка 5 в тарифах','Editor can identify the source of duplicate rates');
    $split=workspace_trip_quick_tariff_services([
        array_replace($initial,['mode'=>'ВТТ','rateKey'=>'vtt']),
        array_replace($initial,['mode'=>'ГТД','rateKey'=>'gtd']),
    ],['BG'=>true],40,workspace_trip_tariff_mode(''));
    quick_tariff_check(array_keys($split)===['vtt'] && $split['vtt']['mode']==='ВТТ','Split source uses the existing ВТТ fallback');

    $storageCases=[
        'free'=>['before_clearance','free_days',null,null,5.0,'СВХ · Бесплатные дни','5'],
        'first'=>['after_clearance','daily_rate',1,1,145.5,'После выпуска · 1-й день','145,50'],
        'second'=>['after_clearance','daily_rate',2,2,145.5,'После выпуска · 2-й день','145,50'],
        'range'=>['before_clearance','daily_rate',15,20,145.5,'СВХ · с 15-го по 20-й день','145,50'],
        'open'=>['after_clearance','daily_rate',30,null,145.5,'После выпуска · с 30-го дня','145,50'],
    ];
    $storageRates=[];
    foreach ($storageCases as $key=>[$stage,$kind,$dayFrom,$dayTo,$amount]) {
        $storageRates[]=['section'=>'Терминалы','mode'=>'Общий','rateKey'=>$key,'from'=>$date,
            'storage'=>compact('stage','kind','dayFrom','dayTo'),'rates'=>[40=>$amount]];
    }
    $storage=workspace_trip_quick_tariff_storage($storageRates,['before_clearance'=>'СВХ',
        'after_clearance'=>'После выпуска'],40,'Общий');
    foreach ($storageCases as $key=>[,,,,,$label,$value]) {
        quick_tariff_check($storage[$key]['label']===$label && $storage[$key]['value']===$value,
            'Readable storage interval and original rate for '.$key);
    }

    $source['savedRevisions'][]=['terminalId'=>42,'from'=>$date,'sequence'=>2,
        'patches'=>[$initial['rateKey']=>[40=>175.25]]];
    $data=workspace_terminal_tariff_data(12,$date,'42',$source);
    $updated=$data['terminals'][42]['rows'][0];
    quick_tariff_check($updated['rates'][40]===175.25 && $updated['rates'][20]===90.0 &&
        empty($data['terminals'][42]['revised']),'Patch replaces only chosen size of the original tariff');

    [$template,$selected]=workspace_terminal_tariff_excel_layout($data,42);
    $matrixView=workspace_terminal_tariff_matrix($data,42,'','')['matrixTerminals'];
    $visible=workspace_terminal_tariff_excel_visible_columns($selected,$matrixView);
    quick_tariff_check(array_keys($visible)===[3,4],'The visible workbook omits an unused 45-foot size');
    $export=workspace_terminal_tariff_matrix_workbook($template,$selected,$data['terminals'],$visible);
    file_put_contents($file,$export);
    quick_tariff_check($zip->open($file)===true,'Open the generated Excel workbook');
    $sheet=directory_xlsx_xml($zip,'xl/worksheets/sheet1.xml');
    $zip->close();
    $columnsByIndex=[];
    foreach ($sheet->getElementsByTagName('col') as $column) {
        $columnsByIndex[(int)$column->getAttribute('min')]=$column->getAttribute('hidden');
    }
    quick_tariff_check($columnsByIndex===[1=>'',2=>'',3=>'',4=>'',5=>'1'],
        'The downloadable sheet keeps the original address of each rate and hides only the absent size');
    $values=[];
    foreach ($sheet->getElementsByTagNameNS($sheet->documentElement->namespaceURI,'row') as $row) {
        $number=(int)$row->getAttribute('r');
        foreach ($row->getElementsByTagNameNS($sheet->documentElement->namespaceURI,'c') as $cell) {
            $letter=rtrim($cell->getAttribute('r'),'0123456789');
            $values[$number][column_number($letter)]=directory_xlsx_cell($cell,[],$number);
        }
    }
    $plan=workspace_terminal_tariff_matrix_plan($values,$matrix,$selected);
    quick_tariff_check($plan[42]['rows'][0]['rawRates']===[20=>90.0,40=>175.25,45=>null],
        'The workbook with hidden sizes can still be imported at its original cell addresses');
    $data['terminals'][42]['rows'][0]['rates'][45]=220.0;
    $matrixView=workspace_terminal_tariff_matrix($data,42,'','')['matrixTerminals'];
    quick_tariff_check(workspace_terminal_tariff_excel_visible_columns($selected,$matrixView)===$selected,
        'A 45-foot size with a price remains visible');
    $later=$offer;
    $later['hash']='qa-newer';
    $later['auditVersion']=3;
    $later['effectiveFrom']='2026-12-10';
    $later['groups'][0]['effectiveFrom']=$later['effectiveFrom'];
    $later['groups'][0]['rows'][1]['amount']=180.0;
    $source['offers'][]=$later;
    $future=workspace_terminal_tariff_data(12,$later['effectiveFrom'],'42',$source);
    quick_tariff_check($future['terminals'][42]['rows'][0]['rates'][40]===180.0,'A correction cannot leak to a future offer');
    quick_tariff_check(workspace_terminal_tariff_matrix_value('9999','D5',['kind'=>'free_days'])[0]===9999,
        'Excel accepts the free-day upper limit');
    try {
        workspace_terminal_tariff_matrix_value('10000','D5',['kind'=>'free_days']);
        throw new RuntimeException('10000 free days must be rejected');
    } catch (ApiError) {}
} finally {
    unlink($file);
}

fwrite(STDOUT,"Quick tariff mode and legacy Excel roundtrip passed.\n");
