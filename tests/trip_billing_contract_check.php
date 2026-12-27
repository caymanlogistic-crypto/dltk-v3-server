<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

$details=['seller'=>'seller','buyer'=>'buyer','lines'=>[['code'=>'service']]];
$agreement=['Номер'=>'TEST-A','Дата'=>'2026-01-03T00:00:00','Owner_Key'=>'buyer','Организация_Key'=>'seller'];
$profile=['layout'=>'contract-6','inn'=>'0123456789','kpp'=>'012345678','includesVat'=>true,'units'=>['service'=>'шт']];
$party=['inn'=>'0123456789','kpp'=>'012345678','address'=>'Учебный адрес'];
$input=['buyer'=>$party,'taxes'=>(object)['22'=>6600],
    'lines'=>[['quantity'=>'3','unit'=>'сут.','net'=>30000,'vat'=>6600,'price'=>10000]]];
$render=static fn(array $form,array $contract)=>trip_billing_contract_form($input,$details,$form,$contract);
$taxed=$render($profile,$agreement);
$net=$render(['includesVat'=>['service'=>false]]+$profile,$agreement);
if ($taxed['lines'][0]['unit']!=='шт' || $taxed['lines'][0]['price']!==12200
    || $net['lines'][0]['price']!==10000 || $taxed['contractDate']!=='03.01.2026'
    || $input['lines'][0]['unit']!=='сут.') throw new RuntimeException('Check printed line, mode and source.');
foreach ([[['inn'=>'other'],[]],[['kpp'=>'other'],[]],[['includesVat'=>'false'],[]],
    [['units'=>[]],[]],[[],['Owner_Key'=>'other']],[[],['Организация_Key'=>'other']],[[],['Дата'=>'2026-02-31']]] as [$form,$contract]) {
    try {
        $render($form+$profile,$contract+$agreement);
        throw new RuntimeException('Unverified document accepted');
    } catch (ApiError $e) {
        if ($e->httpStatus!==409) throw $e;
    }
}
$bad=$input;
$bad['lines'][0]=['quantity'=>'3','unit'=>'шт','net'=>8197,'vat'=>1803,'price'=>2732];
$bad['taxes']=(object)['22'=>1803];
try {
    trip_billing_contract_form($bad,$details,$profile,$agreement);
    throw new RuntimeException('100.00 cannot be printed as three items at 33.33');
} catch (ApiError $e) {
    if ($e->httpStatus!==409) throw $e;
}
echo "Contract invoice checks OK\n";
