<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function check_referenced_pdf_register(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$header=[];
foreach ([['дата',55,64],['вывоза',65,80],['время',95,108],['контейнера',115,140],['тип',152,160],
    ['ставка',442,457],['далее',474,485],['простой',493,511],['итого',495,509],['(норма',525,544],
    ['проч',610,620],['сумма',643,657]] as [$text,$from,$to]) $header[]=[$text,$from,$to,125];
$rows=[];
foreach ([['ABCD',1234567,153,'10000,00','нет',null,'10000,00'],['EFGH',2345678,160,'20000,00','2,00','3000','23000,00'],
    ['IJKL',3456789,167,'30000,00','нет',null,'30000,00']] as [$prefix,$number,$y,$rate,$hours,$idle,$total]) {
    $rows[]= [
        ['08.12.2026',54,78,$y],[$prefix,112,123,$y],[(string)$number,125,144,$y],
        [$rate,444,464,$y],[$hours,478,488,$y],[$total,641,661,$y],
    ];
    if ($idle!==null) $rows[array_key_last($rows)][]=[$idle,496,507,$y];
}
$footer=[['ИТОГО',615,633,174],['63',641,646,174],['000,00',647,662,174]];
$bbox=static function(array $words,int $pages=1): string {
    $content='';
    foreach ($words as [$text,$from,$to,$y]) {
        $content.=sprintf('<word xMin="%f" xMax="%f" yMin="%f" yMax="%f">%s</word>',
            $from,$to,$y,$y+5,htmlspecialchars($text,ENT_XML1));
    }
    return '<html><body><doc><page>'.$content.'</page>'.str_repeat('<page/>',$pages-1).'</doc></body></html>';
};
$name='reestr_3_k_schetu_34_ot_14.12.2026.pdf';
$text="Реестр № 3 от 14.12.2026 к счету № 34 от 14.12.2026\n"
    ."Исполнитель: ООО Тест, ИНН 7707083893\nЗаказчик: ООО Пример, ИНН 7702070139\n";
$xml=$bbox(array_merge($header,...[...$rows,$footer]));
$facts=diadoc_referenced_pdf_register_facts($name,$text,$xml);
check_referenced_pdf_register($facts!==null && $facts['rows']===3 && $facts['totalMinor']===6300000
    && array_column($facts['services'],'amountMinor')===[1000000,2000000,300000,3000000]
    && array_column($facts['services'],'type')===['transport','transport','idle','transport']
    && $facts['services'][1]['registerTripTotalMinor']===2300000,
    'Complete rows preserve the separately invoiced idle charge and the printed full trip total');
$reference=['number'=>'34','date'=>'2026-12-14'];
$expected=['number'=>'3','date'=>'2026-12-14'];
check_referenced_pdf_register(diadoc_referenced_pdf_register_matches($facts,$reference,$expected)
    && !diadoc_referenced_pdf_register_matches($facts,['number'=>'35']+$reference,$expected)
    && !diadoc_referenced_pdf_register_matches($facts,['date'=>'2026-12-15']+$reference,$expected)
    && !diadoc_referenced_pdf_register_matches($facts,$reference,['number'=>'4']+$expected)
    && !diadoc_referenced_pdf_register_matches($facts,$reference,['date'=>'2026-12-13']+$expected),
    'Both printed references must match their corresponding number and date');
check_referenced_pdf_register(diadoc_referenced_pdf_register_facts(str_replace('schetu_34','schetu_35',$name),$text,$xml)===null
    && diadoc_referenced_pdf_register_facts(str_replace('14.12','15.12',$name),$text,$xml)===null
    && diadoc_referenced_pdf_register_facts($name,$text."Заказчик: ООО Другой, ИНН 7707083893\n",$xml)===null,
    'A conflicting filename or secondary buyer cannot prove the binding');
$wrongFooter=$footer;
$wrongFooter[2][0]='000,01';
$wrongRates=$rows;
$wrongRates[1][3][0]='20000,01';
$glued=$rows;
$glued[1][3]=['20000,002,00',444,488,160];
unset($glued[1][4]);
$duplicate=$rows;
$duplicate[1][1][0]='ABCD';
$duplicate[1][2][0]='1234567';
foreach ([$bbox(array_merge($header,...[...$rows,$wrongFooter])), $bbox(array_merge($header,...[...$wrongRates,$footer])),
    $bbox(array_merge($header,...[...$glued,$footer])), $bbox(array_merge($header,...[...$duplicate,$footer])),
    $bbox(array_merge($header,...[...$rows,$footer]),2)] as $invalid) {
    check_referenced_pdf_register(diadoc_referenced_pdf_register_facts($name,$text,$invalid)===null,
        'The parser rejects conflicting totals, mixed numeric columns, duplicate trip/date and multiple pages');
}
check_referenced_pdf_register(diadoc_package_register_evaluate([],['bills'=>1,'pending'=>false,'registers'=>[['id'=>1],['id'=>2]]],hrtime(true))
    ===['reason'=>'ambiguous_package'],'Two candidate registers leave the package unresolved');
$checked=diadoc_invoice_trip_evidence(['pairs'=>diadoc_invoice_trip_pairs($facts['services']),'services'=>$facts['services']],false,[]);
check_referenced_pdf_register(array_map(static fn(array $line): string=>$line['tripResult']['state'],$checked['services'])
    ===array_fill(0,4,'old_period'),'Old transport and idle lines do not become current trips');

$invoice=['id'=>1,'box_id'=>'box','message_id'=>'invoice','archive_version'=>'invoice-v1'];
$register=['id'=>2,'box_id'=>'box','message_id'=>'registry','archive_version'=>'registry-v1','archive_member'=>3,'register_scope'=>'verified_pdf'];
$label='Реестр 63.pdf, с. 1, строка 1';
$service=['container'=>'ABCD1234567','date'=>'2026-12-10','label'=>'Ставка за рейс',
    'fields'=>['Y','CW','CX'],'amountMinor'=>13445500,'source'=>$label];
$review=['invoice_archive_version'=>'invoice-v1','register_source'=>diadoc_invoice_service_register_source($register),
    'evidence'=>wjson(['registerDocumentId'=>2,'lines'=>[$service],'status'=>'ready','note'=>null,'totalMinor'=>13445500])];
$verified=diadoc_invoice_service_display($invoice,[$register],[],$review);
check_referenced_pdf_register(diadoc_invoice_trip_complete_register_positions($verified)
    && $verified['services'][0]['source']===$label && $verified['services'][0]['sourceKind']==='register',
    'A reviewed PDF keeps the source label and supplies the machine source only after registry identity checks');
foreach ([array_replace($register,['archive_version'=>'registry-v2']),array_replace($register,['id'=>7])] as $changed) {
    $different=diadoc_invoice_service_display($invoice,[$changed],[],$review);
    check_referenced_pdf_register(empty($different['services'][0]['sourceKind'])
        && !diadoc_invoice_trip_complete_register_positions($different),
        'An updated registry or incorrect registry identity does not inherit trusted PDF source');
}

echo "diadoc referenced PDF register: OK\n";
