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
echo "Directory Excel import header compatibility passed.\n";
