<?php
declare(strict_types=1);

// Offline only. No workspace, credentials, or external requests.
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

function runtime_config(): array {
    return $GLOBALS['billingConfig'];
}

final class ApiError extends RuntimeException {
    public function __construct(string $code,string $message,int $status) {
        parent::__construct($code,$status);
    }
}

function billing_check(bool $ok,string $failure): void {
    if (!$ok) throw new RuntimeException($failure);
}

$schema='dltk_onec_live_qa';
$url='https://billing.example.invalid/qa/odata/standard.odata/';
$billingConfig=['APP_URL'=>'https://qa.example.invalid','DB_NAME'=>'qa','TRIP_BILLING_TRANSPORT'=>'onec-live',
    'TRIP_BILLING_SERVER_DEMO'=>'1','TRIP_BILLING_DIADOC_BOX_ID'=>'00000000-0000-4000-8000-000000000001',
    'ONEC_LIVE_SCHEMA'=>$schema,'ONEC_LIVE_ALLOWED_URL'=>$url];
$_SERVER['HTTPS']='on';
billing_check(!trip_billing_transport_enabled(),'A demo flag must never enable live billing.');
$billingConfig['TRIP_BILLING_SERVER_LIVE']='1';
billing_check(trip_billing_live_enabled() && !trip_billing_demo_enabled(),'Live HTTPS profile must be exclusive.');
billing_check(client_invoice_onec_prefix()===$schema.'.','References must come from the live export.');
foreach (['ONEC_LIVE_SCHEMA','TRIP_BILLING_DIADOC_BOX_ID','APP_URL'] as $name) {
    $old=$billingConfig[$name];
    $billingConfig[$name]='';
    billing_check(!trip_billing_transport_enabled(),'Missing setting enabled billing: '.$name);
    $billingConfig[$name]=$old;
}
$_SERVER['HTTPS']='off';
billing_check(!trip_billing_transport_enabled(),'HTTP must not allow issuance.');
$_SERVER['HTTPS']='on';
foreach ([[],['apiUrl'=>''],['apiUrl'=>'  '],['apiUrl'=>INTEGRATION_ONEC_URL]] as $bad) {
    try {
        trip_billing_onec_parameters(INTEGRATION_ONEC_LIVE_PROVIDER,$bad);
        throw new RuntimeException('Issuance must not silently use the default or demo address.');
    } catch (ApiError $exception) {
        billing_check($exception->getCode()===503,'Missing or demo publication must block issuance.');
    }
}
$mode=trip_billing_onec_parameters(INTEGRATION_ONEC_LIVE_PROVIDER,['apiUrl'=>$url]);
billing_check($mode['url']===$url && $mode['transport']==='direct','Approved publication not selected.');
$source=trip_billing_onec_source('onec-live',$mode['url']);
$legacy=['demoPayload'=>[]];
$live=$legacy+['onecSource'=>$source];
billing_check(trip_billing_same_source($legacy,'onec-demo') && !trip_billing_same_source($legacy,$source),
    'Legacy demo documents cannot cross into the live publication.');
billing_check(trip_billing_same_source($live,$source) && !trip_billing_same_source($live,'onec-demo')
    && !trip_billing_same_source($live,trip_billing_onec_source('onec-live',INTEGRATION_ONEC_LIVE_URL)),
    'A published document must stay bound to the exact original publication.');
try {
    trip_billing_require_source([]);
    throw new RuntimeException('An empty submission must not reach printing or rollback.');
} catch (ApiError $exception) {
    billing_check($exception->getCode()===409,'Missing source should block the operation.');
}
try {
    trip_billing_onec_http(['mode'=>$mode,'keys'=>[]],'GET',INTEGRATION_ONEC_URL,null,null,1);
    throw new RuntimeException('Cross-publication request allowed.');
} catch (LogicException $expected) {
    billing_check(str_contains($expected->getMessage(),'publication'),'Unexpected URL check failure.');
}
$details=['seller'=>'seller','buyer'=>'buyer','contract'=>'contract','currency'=>'currency',
    'lines'=>[['product'=>'product','text'=>'Доставка','quantity'=>'1','price'=>'100,00','vat'=>'22','included'=>true]]];
$invoice=trip_billing_demo_onec_payload('qa','2026-01-01T10:00:00',$details,true);
$demo=trip_billing_demo_onec_payload('qa','2026-01-01T10:00:00',$details);
billing_check($invoice['Posted']===false && !str_contains($invoice['Комментарий'],'ТЕСТ')
    && str_contains($demo['Комментарий'],'ТЕСТ') && $invoice['Товары']===$demo['Товары'],'Incorrect live invoice payload.');
$billingConfig['TRIP_BILLING_TRANSPORT']='onec-demo';
billing_check(trip_billing_demo_enabled() && !trip_billing_live_enabled() && client_invoice_onec_prefix()==='',
    'Switching back to demo must also restore demo references.');
echo "OK: isolated client billing routes, cache, source binding and unposted payload.\n";
