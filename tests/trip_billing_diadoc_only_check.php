<?php
declare(strict_types=1);

// Offline contract: only Diadoc may receive this saved invoice, never 1C.
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

function runtime_config(): array { return $GLOBALS['draftConfig']; }
function check_draft(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

$draftConfig=['APP_URL'=>'https://example.invalid','TRIP_BILLING_TRANSPORT'=>'diadoc-only',
    'TRIP_BILLING_DIADOC_BOX_ID'=>'00000000-0000-4000-8000-000000000001'];
$_SERVER['HTTPS']='on';
check_draft(trip_billing_transport_enabled() && !trip_billing_onec_enabled() && !trip_billing_fixture_enabled(),
    'Only Diadoc is available');
foreach (['TRIP_BILLING_SERVER_DEMO'=>'1','TRIP_BILLING_SERVER_LIVE'=>'1','APP_URL'=>'http://example.invalid',
    'TRIP_BILLING_DIADOC_BOX_ID'=>'','TRIP_BILLING_TRANSPORT'=>''] as $name=>$value) {
    $old=$draftConfig;
    $draftConfig[$name]=$value;
    check_draft(!trip_billing_transport_enabled(),'Unexpected access: '.$name);
    $draftConfig=$old;
}
$_SERVER['HTTPS']='off';
check_draft(!trip_billing_transport_enabled(),'Insecure request');
$_SERVER['HTTPS']='on';
check_draft(!trip_billing_unnumbered(['onec_status'=>'ready','diadoc_status'=>'ready']),'Ordinary editable draft');
check_draft(trip_billing_unnumbered(['onec_status'=>'ready','diadoc_status'=>'pending']),'Uncertain result must be locked');
check_draft(trip_billing_unnumbered(['onec_status'=>'ready','diadoc_status'=>'rejected']),'Retry must reuse the snapshot');
$draft=['onec_status'=>'ready','onec_id'=>null,'onec_number'=>null,'diadoc_status'=>'saved',
    'diadoc_id'=>'00000000-0000-4000-8000-000000000002'];
$details=['demoDraft'=>['box'=>$draftConfig['TRIP_BILLING_DIADOC_BOX_ID'],'sha256'=>str_repeat('a',64)]];
check_draft(trip_billing_demo_diadoc_pdf_ready($draft,$details),'PDF must be available without a 1C number');
check_draft(!trip_billing_demo_diadoc_pdf_ready(['onec_status'=>'saved']+$draft,$details),'Do not relax ordinary invoice validation');
check_draft(!trip_billing_demo_diadoc_pdf_ready($draft,$details+['rollback'=>'done']),'Removed PDF must be inaccessible');
check_draft(trip_billing_demo_diadoc_filename('')==='Счёт.pdf','The local key is not an invoice number');
check_draft(trip_billing_demo_diadoc_filename('123')==='Счёт 123.pdf','Original naming');
check_draft(!trip_billing_unnumbered(['onec_status'=>'saved','diadoc_status'=>'saved']),'A numbered invoice is not a standalone draft');
check_draft(!trip_billing_unnumbered(['onec_status'=>'pending','diadoc_status'=>'ready']),'Do not change transport after an ambiguous response');
echo "Diadoc-only contract OK\n";

final class ApiError extends RuntimeException {
    public function __construct(string $code,string $message,public int $httpStatus) {parent::__construct($message);}
}

// Scope this transport to one unsigned pair. No network or 1C requests.
$operation='00000000-0000-4000-8000-000000000003';
$contents=['title'=>'<?xml version="1.0"?><title/>','invoice'=>"%PDF-1.4\n%%EOF"];
$sent=[
    ['TypeNamedId'=>'UniversalTransferDocument','CustomDocumentId'=>$operation,'WorkflowId'=>18,'Function'=>'СЧФДОП',
        'Version'=>'utd970_05_03_01','SignedContent'=>['Content'=>base64_encode($contents['title'])]],
    ['TypeNamedId'=>'ProformaInvoice','CustomDocumentId'=>'00000000-0000-4000-8000-000000000005','WorkflowId'=>6,'Function'=>'default',
        'Version'=>'v1','SignedContent'=>['Content'=>base64_encode($contents['invoice'])],
        'InitialDocumentIds'=>[['MessageId'=>'','EntityId'=>$operation]]],
];
check_draft(trip_billing_pair_contents($sent)===array_values($contents),'Both unsigned files verified');
foreach (['SignedContent'=>['Content'=>'bad'],'TypeNamedId'=>'Nonformalized','CustomDocumentId'=>'','Function'=>'bad'] as $name=>$value) {
    $changed=$sent;
    $changed[0][$name]=$value;
    try {
        trip_billing_pair_contents($changed);
        throw new RuntimeException('Unexpected pair member accepted');
    } catch (ApiError $e) {check_draft($e->httpStatus===409,'Bad attachment');}
}
echo "Offline unsigned pair tests OK\n";
