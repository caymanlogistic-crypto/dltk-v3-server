<?php
declare(strict_types=1);

require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';
require __DIR__.'/../app/local-admin/src/WorkspaceTripCellHistory.php';

function check_history(bool $valid,string $message): void {
    if (!$valid) throw new RuntimeException($message);
}

$columns=['M'=>['label'=>'Сдача'],'BL'=>['label'=>'Итог ТО'],
    'BK'=>['label'=>'Обработка'],'X'=>['label'=>'Доход'],'Y'=>['label'=>'Расход'],
    'Z'=>['label'=>'Маржа'],'R'=>['label'=>'Документы водителя'],'U'=>['label'=>'ЭТрН']];

$dropoff=['column'=>'M','columnLabel'=>'Данные сдачи по рейсу','category'=>'cell',
    'beforeValue'=>['stock'=>'СКЛ','release'=>'','comment'=>'Прежняя пометка'],
    'afterValue'=>['stock'=>'0','release'=>'REL109','comment'=>'Новая пометка','legacy'=>'Сырые данные']];
check_history(workspace_trip_cell_history_values($dropoff,'M',$columns)===[
    ['Сток сдачи','СКЛ','0'],['Релиз сдачи','','REL109'],
],'History uses only the visible drop-off summary fields and keeps zero.');

$services=['column'=>'BL','columnLabel'=>'Услуги терминала','category'=>'terminal-services',
    'beforeValue'=>['train'=>['base'=>'30000','factor'=>'1']],
    'afterValue'=>['train'=>['base'=>'35000','factor'=>'2','from'=>'private-id'],
        'cargo-forwarding'=>['base'=>'900','factor'=>'1']]];
check_history(workspace_trip_cell_history_values($services,'BL',$columns)===[
    ['Контейнерный поезд · Ставка','30 000','35 000'],
    ['Контейнерный поезд · Количество','1','2'],
],'The BL history projects only allowed service fields and public values.');
check_history(workspace_trip_cell_history_values($services,'CP',$columns)===[],
    'An operation cell excludes unrelated service history.');

$commission=['column'=>'BK','columnLabel'=>'Комиссия ТО','category'=>'terminal-service-commission',
    'beforeValue'=>['train'=>125050,'train:2'=>170000],
    'afterValue'=>['train'=>150000,'train:2'=>170000,'wagon'=>0]];
check_history(workspace_trip_cell_history_values($commission,'BL',$columns)===[
    ['Комиссия ТО · Контейнерный поезд',workspace_trip_amount_label(125050),workspace_trip_amount_label(150000)],
    ['Комиссия ТО · Повагонная отправка',null,'0'],
],'Commission history formats both minor-unit amounts and skips unchanged components.');
$price=['column'=>'BK','columnLabel'=>'Сумма обработки для клиента','category'=>'terminal-service-client-price',
    'beforeValue'=>['train'=>'24 500','wagon'=>'55 000'],
    'afterValue'=>['train'=>'24 500,50','wagon'=>'55 000']];
check_history(workspace_trip_cell_history_values($price,'BL',$columns)===[
    ['Сумма обработки для клиента · Контейнерный поезд','24 500','24 500,50'],
],'Client prices already in rubles must not be divided by 100.');

$margin=['column'=>'Z','columnLabel'=>'Маржа','category'=>'cell','beforeValue'=>'30000','afterValue'=>'35000'];
check_history(workspace_trip_cell_history_values($margin,'Z',array_diff_key($columns,['X'=>true]))===[],
    'History must not disclose a computed margin paired with a protected source.');

check_history(workspace_trip_cell_history_values($margin,'Z',$columns)===[
    ['Маржа','30 000','35 000'],
],'The margin history uses the shared monetary display format.');
$income=['column'=>'X','columnLabel'=>'Доход','beforeValue'=>'-10000.23','afterValue'=>'0']+$margin;
$cost=['column'=>'Y','columnLabel'=>'Расход','beforeValue'=>'110000','afterValue'=>'']+$margin;
$expenseFormula=['column'=>'Y','columnLabel'=>'Расход · Формула','beforeValue'=>'=10000','afterValue'=>'=12000']+$margin;
$etrn=['column'=>'U','columnLabel'=>'ЭТрН','beforeValue'=>'00120000','afterValue'=>'00110000']+$margin;
check_history(workspace_trip_cell_history_values($income,'Z',$columns)===[['Доход','-10 000,23','0']],
    'History keeps the sign and fractional precision and distinguishes zero.');
check_history(workspace_trip_cell_history_values($cost,'Z',$columns)===[['Расход','110 000','']],
    'History leaves a cleared monetary value empty.');
check_history(workspace_trip_cell_history_values($expenseFormula,'Y',$columns+['W'=>['label'=>'КМ']])===[
    ['Расход · Формула','=10000','=12000'],
],'History does not normalize a formula as a monetary value.');
check_history(workspace_trip_cell_history_values($etrn,'U',$columns)===[['ЭТрН','00120000','00110000']],
    'Number-shaped ETRN statuses retain their literal text.');

$documents=['column'=>'R','columnLabel'=>'Документы водителя','category'=>'cell',
    'beforeValue'=>'legacy passport details','afterValue'=>['hasDocuments'=>false]];
check_history(workspace_trip_cell_history_values($documents,'R',$columns)===[
    ['Документы водителя',true,false],
],'History reports document presence without returning the document text.');

echo "Trip cell history projection passed\n";
