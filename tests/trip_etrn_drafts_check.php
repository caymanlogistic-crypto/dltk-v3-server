<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripEtrn.php';

function expect_etrn(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$date='2026-12-15';
$destination='г. Новосибирск, ул. Учебная, д. 2';
foreach ([
    ['г. Москва, ул. Учебная',20,'2026-12-15T00:00'],
    ['г. Химки, Московская область',70,'2026-12-15T00:00'],
    [$destination,1000,'2026-12-14T00:00'],
    [$destination,1001,'2026-12-13T00:00'],
    [$destination,2000,'2026-12-13T00:00'],
    [$destination,2001,'2026-12-12T00:00'],
    [$destination,3000,'2026-12-12T00:00'],
    [$destination,3001,''],
    [$destination,'',''],
] as [$address,$distance,$expected]) {
    expect_etrn(workspace_trip_etrn_plan($date,$distance,$address)===$expected,'Incorrect loading date at '.$distance);
}
expect_etrn(workspace_trip_etrn_weights('5 589 / 4580.4')===['4580.4','5589'],'Legacy pair order');
expect_etrn(workspace_trip_etrn_weights('4580,400 / 5589')===['4580.4','5589'],'Typed pair order');
expect_etrn(workspace_trip_etrn_weights('4500')===['4500',''],'Standalone net');
expect_etrn(workspace_trip_etrn_weights('— / 5000')===['','5000'],'Standalone gross');
expect_etrn(workspace_trip_etrn_validate_field('loadingPlan','2026-12-14T00:00')!=='','Valid loading datetime');
try {
    workspace_trip_etrn_validate_field('loadingPlan','2026-12-14T99:00');
    throw new RuntimeException('Invalid loading datetime accepted');
} catch (ApiError $error) {
    expect_etrn($error->details['field']==='loadingPlan','Missing field context');
}

$sources=['carrier'=>'Исходный перевозчик','carrierInn'=>'7700000001','carrierEdo'=>'directory-edo'];
$fingerprints=['carrier'=>'original-source','carrierInn'=>'original-source','carrierEdo'=>'original-source'];
$saved=['carrierEdo'=>'existing-edo','cargoPlaces'=>'3'];
$input=['manualSources'=>$fingerprints,'partyIdentities'=>['carrierEdo'=>hash('sha256',wjson(['Исходный перевозчик','7700000001']))]];
[$effective,$previous]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,['carrierInn'=>'7700000002']);
expect_etrn($effective['carrierEdo']==='' && $previous['carrierEdo']==='existing-edo'
    && $effective['cargoPlaces']==='3','Party replacement must invalidate old credentials but keep cargo');
[$effective]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,
    ['carrierInn'=>'7700000002','carrierEdo'=>'verified-new-edo']);
expect_etrn($effective['carrierEdo']==='verified-new-edo','Explicit credentials must bind to the new party');
[$effective,,,$confirmation]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,
    ['carrier'=>'Новый перевозчик','carrierEdo'=>'different-edo']);
expect_etrn($effective['carrierInn']==='' && isset($confirmation['carrierInn']),
    'A new party name and EDI ID require an explicitly confirmed taxpayer ID');
[$effective]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,
    ['carrier'=>'Уточнённое наименование','carrierInn'=>'7700000001','carrierEdo'=>'verified-edo']);
expect_etrn($effective['carrierInn']==='7700000001','A corrected name can use the same explicitly confirmed taxpayer ID');
[$effective,,,$confirmation]=workspace_trip_etrn_effective_fields($sources,$fingerprints,
    $saved,$input,['carrierInn'=>'7700000002','carrierEdo'=>'different-edo']);
expect_etrn($effective['carrier']==='' && isset($confirmation['carrier']),
    'A new taxpayer ID and EDI ID require an explicitly confirmed party name');
$customerSources=['customer'=>'Исходный заказчик','customerInn'=>'7700000003'];
$customerContext=['customer'=>'current-source','customerInn'=>'current-source'];
[, , , $confirmation]=workspace_trip_etrn_effective_fields($customerSources,$customerContext,[],[],
    ['customer'=>'Новый заказчик','customerInn'=>'']);
expect_etrn(isset($confirmation['customerInn']),'Empty taxpayer ID cannot confirm a partially supplied optional party');
[, , , $confirmation]=workspace_trip_etrn_effective_fields($customerSources,$customerContext,[],[],
    ['customer'=>'','customerInn'=>'']);
expect_etrn($confirmation===[],'The optional party can be cleared as a whole');

foreach ([
    'new'=>'Черновик ДЛТК · Т1','r-consignor-signed'=>'На проверке · Т1',
    'r-wait-driver-approve'=>'Ждём водителя · Т2','r-wait-carrier-sign'=>'Ждём перевозчика · Т2',
    'd-wait-storekeeper'=>'Ждём получателя · Т3','d-wait-carrier-sign'=>'Ждём перевозчика · Т4',
    'completed'=>'Завершена','pd-wait-carrier-readdress-sign'=>'Переадресовка · Т7',
] as $state=>$label) expect_etrn(workspace_trip_etrn_status(['state'=>$state])['label']===$label,'Unexpected stage '.$state);
$initial=['title'=>'Т1','actor'=>'ДЛТК','at'=>'2026-12-12T12:00:00Z','status'=>'sent','label'=>'Отправлен'];
$recipient=['title'=>'Т3','actor'=>'Грузополучатель','at'=>'2026-12-12T15:00:00Z','status'=>'draft','label'=>'Черновик'];
$history=workspace_trip_etrn_status(['state'=>'d-wait-storekeeper','titles'=>[$initial,$recipient]]);
expect_etrn($history['label']==='Ждём получателя · Т3' && $history['history'][0]===$initial && !$history['draft'],'T3 draft erased T1');
expect_etrn(workspace_trip_etrn_status(['state'=>'new','titles'=>[$initial]])['label']==='На проверке · Т1','A stale tag erased a submitted T1');
expect_etrn(workspace_trip_etrn_status(['state'=>'pd-carrier-signed','acceptance'=>'rejected'])['label']==='Отказ в приёмке · Т3','Refusal');
expect_etrn(workspace_trip_etrn_status(['state'=>'pd-carrier-signed','acceptance'=>'partial'])['label']==='Частичная приёмка · Т3','Partial acceptance');
expect_etrn(workspace_trip_etrn_status(['state'=>'pd-carrier-signed'])['label']==='На проверке · Т4','Cannot infer partial acceptance from a tag');
$rejected=['title'=>'Т2','actor'=>'Перевозчик','status'=>'signature-error'];
expect_etrn(workspace_trip_etrn_status(['state'=>'completed','titles'=>[$initial,$rejected]])['label']==='Ошибка подписи · Т2','Signature failure');
echo "ЭТрН · календарь, массы, валидация и состояния Т1–Т7 проверены.\n";
