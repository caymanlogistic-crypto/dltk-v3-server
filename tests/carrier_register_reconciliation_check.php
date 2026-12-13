<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCarrierRegisters.php';

$snapshot=[
    'columns'=>[['field'=>'number']],
    'trips'=>[['id'=>1,'date'=>'2026-12-01','rate'=>1_500_000,'idle'=>30_000,'overweight'=>15_000,
        'values'=>['H'=>'MSCU1234567']]],
];
$input=['invoice'=>'00042-А','invoiceDate'=>'2026-12-10','total'=>'15450.00','registerNumber'=>'РП-000004',
    'lines'=>[['ordinal'=>'1','container'=>'МSСU 1234567','date'=>'2026-12-15','rate'=>'15000','idle'=>'450']]];

function assert_carrier_register(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$compare=static fn(array $source): array=>workspace_carrier_register_comparison($snapshot,$source,'РП-000004');
$result=$compare($input);
assert_carrier_register($result['matched'] && $result['lines'][0]['expectedIdle']===45_000,'F +14 and summed surcharges must match');
assert_carrier_register($result['invoice']==='00042-А','Leading zeroes in invoice numbers must survive');

$outside=$input;
$outside['lines'][0]['date']='2026-12-16';
$result=$compare($outside);
assert_carrier_register(!$result['matched'] && $result['lines'][0]['state']==='missing','F +15 may not match');

$wrongTotal=array_replace($input,['total'=>'15450.01']);
assert_carrier_register(!$compare($wrongTotal)['matched'],'A difference of one kopeck must prevent posting');

$duplicate=$input;
$duplicate['lines'][]=$duplicate['lines'][0];
$result=$compare($duplicate);
assert_carrier_register(!$result['matched'] && array_column($result['lines'],'state')===['duplicate','duplicate'],
    'Duplicate report lines must both be highlighted');

$differentRegister=array_replace($input,['registerNumber'=>'РП-000009']);
assert_carrier_register($compare($differentRegister)['numberConflict'],'A different register number must be shown as a conflict');

$ambiguous=$snapshot;
$ambiguous['trips'][]=array_replace($ambiguous['trips'][0],['id'=>2]);
$input['registerNumber']='';
$result=workspace_carrier_register_comparison($ambiguous,$input,'РП-000004');
assert_carrier_register(!$result['matched'] && $result['lines'][0]['state']==='ambiguous','An ambiguous container must not match');

$preview=workspace_carrier_invoice_register_preview($snapshot,1_545_000);
assert_carrier_register($preview['rowsTotal']===1_545_000 && $preview['lines'][0]['rate']===1_500_000
    && !isset($preview['matched']),'A matching header should yield a proposal from the sent statement only');
$preview=workspace_carrier_invoice_register_preview($snapshot,1_545_001);
assert_carrier_register($preview['rowsTotal']===null && $preview['lines'][0]['rate']===null
    && $preview['lines'][0]['expectedRate']===1_500_000,'A conflicting total should show the expected row without inventing invoice amounts');

$input['lines'][0]['rate']='';
$result=$compare($input);
assert_carrier_register(!$result['complete'] && $result['lines'][0]['recordId']===1 && $result['lines'][0]['state']==='invalid',
    'Known trip identifiers keep their proposal when invoice amounts need input');

$serviceText=<<<TEXT
    Счет на оплату № 00071 от 3   января    2026 г.
    №      Товары (работы, услуги)          Кол-во   Ед.        Цена       Сумма
      1       Транспортные услуги               1     шт.     18 234,56     18 234,56
           Маршрут указан в заявке
           02.01.2026, контейнер TGHU 1234567
                                            Итого:      18 234,56
                           В том числе НДС 20%:          3 039,09
                                     Всего к оплате:     18 234,56
    TEXT;
$parseText=static fn(string $text): array=>workspace_carrier_register_text_fields(['text'=>$text,'method'=>'text']);
$textFields=$parseText(str_replace("\n","\r\n",$serviceText));
assert_carrier_register($textFields['invoice']==='00071' && $textFields['invoiceDate']==='2026-01-03'
    && $textFields['total']==='18 234,56' && $textFields['lines']===[['ordinal'=>'1','container'=>'TGHU1234567',
        'date'=>'2026-01-02','rate'=>'18 234,56','idle'=>'']],'A single service joins its continuation and agrees with both totals');
$twoServices=str_replace('Итого:',"2 Транспортные услуги   07.01.2026   контейнер MSKU1234567   500,00    500,00\nИтого:",$serviceText);
assert_carrier_register($parseText($twoServices)['lines']===[],'A second service must not produce guessed amounts or fall back to individual rows');
$independentServices=<<<TEXT
    Счет на оплату № 72 от 03.01.2026
    №  Товары (работы, услуги)                          Цена          Сумма
    1  Перевозка 02.01.2026 контейнер TGHU1234567                       12 000,00
    2  Перевозка 03.01.2026 контейнер MSKU1234567                         8 000,00
                         Итого:   20 000,00
                         Всего к оплате:   20 000,00
    TEXT;
$independent=$parseText($independentServices)['lines'];
assert_carrier_register(array_column($independent,'container')===['TGHU1234567','MSKU1234567']
    && array_column($independent,'rate')===['12 000,00','8 000,00'],'Self-contained services retain both recognized lines');
$pricesOnly=<<<TEXT
    Счет на оплату № 72 от 03.01.2026
    №  Товары (работы, услуги)                             Кол-во   Цена          Сумма
    1  Перевозка 02.01.2026 контейнер TGHU1234567              0,5    100,00
    2  Перевозка 03.01.2026 контейнер MSKU1234567              2       50,00
                         Итого:   150,00
                         Всего к оплате:   150,00
    TEXT;
assert_carrier_register($parseText($pricesOnly)['lines']===[],
    'A coincidentally matching total does not turn prices into missing line amounts');
assert_carrier_register($parseText(str_replace('8 000,00','8 000,01',$independentServices))['lines']===[],
    'Independent services must sum to the confirmed invoice total');
assert_carrier_register($parseText(str_replace('Перевозка 03.01.2026 контейнер MSKU1234567',
    "Перевозка                                               8 000,00\n    03.01.2026 контейнер MSKU1234567",$independentServices))['lines']===[],
    'Multiple services do not take a container or date from a continuation');
$differentSummary=str_replace('Итого:      18 234,56','Итого:      18 234,57',$serviceText);
assert_carrier_register($parseText($differentSummary)['lines']===[],'A one-kopeck disagreement between totals must leave the line unfilled');
$differentPrice=str_replace('18 234,56     18 234,56','18 234,55     18 234,56',$serviceText);
assert_carrier_register($parseText($differentPrice)['lines']===[],'An inconsistent service price must leave the line unfilled');
$existingText="Счет № 72 от 03.01.2026\nВсего к оплате:\n12 000,00\n02.01.2026   TGHU1234567   12 000,00";
$textFields=$parseText($existingText);
assert_carrier_register($textFields['invoiceDate']==='2026-01-03' && $textFields['total']==='12 000,00'
    && count($textFields['lines'])===1,'Existing date and single-line PDF parsing stay available');

$archivePath=tempnam(sys_get_temp_dir(),'carrier-diadoc-');
$archive=new ZipArchive();
try {
    assert_carrier_register($archive->open($archivePath,ZipArchive::OVERWRITE)===true,'Create the synthetic signature archive');
    $ids=array_map(static fn(string $digit): string=>str_repeat($digit,32),str_split('abcdef012'));
    $signature=static fn(string $id,string $parent,int $size): array=>[
        'EntityId'=>$id,'EntityType'=>'Signature','ParentEntityId'=>$parent,'Content'=>['Size'=>$size]];
    $archive->addFromString('diadoc-message.json',wjson(['Entities'=>[
        ['EntityId'=>$ids[0]],['EntityId'=>$ids[1]],['EntityId'=>$ids[2]],['EntityId'=>$ids[3]],
        $signature($ids[4],$ids[0],-1),$signature($ids[5],$ids[1],1),$signature($ids[6],$ids[2],1),
        $signature($ids[7],$ids[3],-1),['EntityId'=>$ids[8],'ParentEntityId'=>$ids[1]],
    ]]));
    $archive->addFromString('005-attached.sig',"\0signature");
    $archive->addFromString('006-empty.sig','');
    $archive->addFromString('008-attached.dat','signature');
    $archive->addFromString('009-not-a-signature.sig','document');
    $archive->close();
    assert_carrier_register($archive->open($archivePath,ZipArchive::RDONLY)===true,'Read the synthetic signature archive');
    [,,$signed]=workspace_carrier_register_diadoc_members($archive);
    assert_carrier_register($signed===[$ids[0]=>true,$ids[3]=>true],
        'Only the exact parent of an actual nonempty signature entity is marked, regardless of the filename');
    $archive->close();
} finally {
    unlink($archivePath);
}

echo "Carrier register comparison passed.\n";
