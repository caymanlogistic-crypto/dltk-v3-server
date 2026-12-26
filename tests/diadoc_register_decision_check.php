<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceRegisters.php';

function check_register(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS ',$label,PHP_EOL;
}

$invoice=['id'=>1,'entity_id'=>'bill','archive_version'=>'a'];
$active=['active'=>true,'pending'=>false,'archive_version'=>'a'];
$closing=['document_type'=>'UniversalTransferDocument']+$active;
$originals=['bill'=>$active,'upd'=>$closing];
check_register(diadoc_register_package_safe($invoice,$originals),'active envelope');
check_register(!diadoc_register_package_safe($invoice,['bill'=>['active'=>false]+$active]+$originals),'revoked bill');
check_register(!diadoc_register_package_safe($invoice,['upd'=>['active'=>false]+$closing]+$originals),'revoked closing');
check_register(!diadoc_register_package_safe($invoice,['bill'=>['pending'=>true]+$active]+$originals),'pending archive');
check_register(!diadoc_register_package_safe(['archive_version'=>'b']+$invoice,$originals),'stale bill');
$file=['id'=>2,'entity_id'=>'reg','archive_version'=>'a','archive_member'=>3,'verified_total'=>12000];
$other=['id'=>3,'entity_id'=>'alternative']+$file;
$inn='0000000000';
check_register(diadoc_register_link_result($invoice,[],$inn)===[null,false],'no live register');
check_register(diadoc_register_link_result($invoice,[$other],$inn)===[$other,false],'one surviving register');
$version=diadoc_register_candidate_revision($invoice,[$file,$other],$inn);
foreach (['id'=>5,'archive_version'=>'b','archive_member'=>6,'verified_total'=>12001,'fingerprint'=>'other'] as $key=>$change) {
    check_register($version!==diadoc_register_candidate_revision($invoice,[$file,[$key=>$change]+$other],$inn),'changed '.$key);
}
check_register($version!==diadoc_register_candidate_revision($invoice,[$file],$inn),'removed alternative');
check_register($version!==diadoc_register_candidate_revision($invoice,[$file,$other],'1234567890'),'changed sender');
$sheet=['rows'=>[[],['Реестр № 12 2026 г.'],[],[],['Дата','','','','','Ставка, руб'],
    ['12.12.2026','','','ABC',null,'120,00'],[4=>'Итого',5=>'120,00']]];
$ref=['number'=>'12','year'=>'2026'];
check_register(diadoc_register_copy_workbook([$sheet],$ref,12000),'copy header, year, charges and footer');
check_register(!diadoc_register_copy_workbook([$sheet],['number'=>'13']+$ref,12000),'wrong reference');
check_register(!diadoc_register_copy_workbook([$sheet],$ref,12001),'wrong bill total');
$sheet['rows'][5][5]='119,99';
check_register(!diadoc_register_copy_workbook([$sheet],$ref,12000),'charges differ by one kopeck');
