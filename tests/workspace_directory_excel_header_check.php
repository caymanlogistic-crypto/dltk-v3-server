<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';
require __DIR__.'/../app/local-admin/src/WorkspaceDirectoryExcel.php';

$labels=['A'=>'Фамилия','B'=>'Имя','C'=>'Отчество','D'=>'Телефон','E'=>'Доп. телефон'];
$schema=['id'=>44,'kind'=>'fleet-drivers','labels'=>$labels,
    'displayOnlyLabels'=>array_column(workspace_driver_directory_fields(),0)];
$entries=[3=>['id'=>3,'revision'=>8,'active'=>true,'normalized'=>'учебный водитель','name'=>'Учебный Водитель',
    'values'=>['A'=>'Учебный','B'=>'Водитель','C'=>'','D'=>'','E'=>'']]];
$header=[1=>'Имя',2=>'Фамилия',3=>'Серия и номер паспорта',4=>'Телефон',5=>'Отчество',
    6=>'ID записи',7=>'Версия записи'];
$row=[1=>'Водитель',2=>'Учебный',3=>'Не импортировать',4=>'',5=>'',6=>'3',7=>'8'];

foreach ([[$header,$row],[array_diff_key($header,[3=>true]),array_diff_key($row,[3=>true])]] as [$head,$values]) {
    [$operations,$counts]=workspace_directory_excel_plan($schema,$entries,[1=>$head,2=>$values]);
    if ($operations!==[['id'=>3,'unchanged'=>true]] || $counts['unchanged']!==1) {
        throw new RuntimeException('The old and new Excel headers must both leave this driver unchanged.');
    }
}
$row[2]='Испытательный';
[$operations,$counts]=workspace_directory_excel_plan($schema,$entries,[1=>$header,2=>$row]);
$expected=['A'=>'Испытательный','B'=>'Водитель','C'=>'','D'=>'','E'=>''];
if ($counts['updated']!==1 || $operations[0]['values']!==$expected) {
    throw new RuntimeException('The document column must not enter the update payload.');
}
try {
    workspace_directory_excel_plan($schema,$entries,[1=>array_replace($header,[3=>'Неизвестный столбец']),2=>$row]);
    throw new RuntimeException('Unknown headers must still be rejected.');
} catch (ApiError $error) {
    if ($error->publicCode!=='invalid_xlsx') throw $error;
}
$details=['entries'=>[12=>[
    ['values'=>['Учебный терминал','Москва, д. 1',"7701234567/КПП770101001\n6902345678"]],
]],'officialRequisites'=>['7701234567'=>['name'=>'ООО «Первое»','kpp'=>'770101001'],
    '6902345678'=>['name'=>'АО «Второе»','kpp'=>'690201001']]];
$terminals=workspace_terminal_requisite_values($details,12);
if ($terminals!==['E'=>"Москва, д. 1\n",'F'=>"7701234567\n6902345678",
    'G'=>"770101001\n690201001",'H'=>"ООО «Первое»\nАО «Второе»"] ||
    workspace_terminal_requisite_values($details,13)!==['E'=>'','F'=>'','G'=>'','H'=>'']) {
    throw new RuntimeException('Terminal owners must follow the unique INNs without changing the address display.');
}
unset($details['officialRequisites']['7701234567']);
if (workspace_terminal_requisite_values($details,12)['H']!=="—\nАО «Второе»" ||
    workspace_terminal_requisite_values($details,12)['G']!=="\n690201001") {
    throw new RuntimeException('An unresolved INN must retain its position next to the corresponding name.');
}
if (workspace_terminal_inn_numbers("ИНН 0123456789 / КПП 012345678\nИНН 012345678901")!==['0123456789','012345678901']) {
    throw new RuntimeException('Only INNs must be extracted, with leading zeros preserved.');
}

$terminalLabels=['A'=>'Терминал','B'=>'Цвет']+WORKSPACE_TERMINAL_REQUISITE_LABELS;
foreach (['Адрес','Адрес загрузки'] as $addressHeader) {
    [$positions]=workspace_directory_excel_header($terminalLabels,
        [1=>[1=>'Терминал',2=>'Цвет',3=>$addressHeader,4=>'ИНН']],'terminals-main',[]);
    if (($positions['Адрес загрузки']??null)!==3 || isset($positions['КПП']) || isset($positions['Владелец терминала'])) {
        throw new RuntimeException('Terminal upload must accept the previous address label without the added read-only columns.');
    }
}
echo "Directory Excel import header compatibility passed.\n";
