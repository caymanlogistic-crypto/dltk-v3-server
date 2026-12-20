<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceOnecDemo.php';

function check_incoming_onec(bool $passed,string $message): void {
    if (!$passed) throw new RuntimeException($message);
}

$invoice=['number'=>'QA-001','date'=>'2026-12-19','sellerInn'=>'7700000001','organizationInn'=>'7700000002',
    'amountMinor'=>10001,'currency'=>'RUB'];
$lines=[['tripId'=>10,'grossMinor'=>3000],['tripId'=>12,'grossMinor'=>7001]];
$snapshot=['invoice'=>$invoice,'lines'=>$lines];
$original=['kind'=>'invoice','number'=>'QA-001','date'=>'2026-12-19','identity'=>'sample:invoice'];
$makePackage=static fn(array $docs): array=>['registerRequired'=>false,'requiredAttachments'=>array_map(
    static fn(array $doc): array=>array_intersect_key($doc,['kind'=>true,'identity'=>true]),$docs)];
$describeOriginal=static fn(array $doc): array=>$doc+['sha256'=>hash('sha256',$doc['identity']),'locator'=>['path'=>$doc['identity']]];
$initial=['kind'=>'act','number'=>'QA-A1','date'=>'2026-12-19','identity'=>'sample:act1','totalMinor'=>10001];
$later=['kind'=>'upd','number'=>'QA-U1','date'=>'2026-12-19','identity'=>'sample:upd1','function'=>'СЧФДОП',
    'totalMinor'=>10001];
$alt=['kind'=>'upd','number'=>'QA-U2','date'=>'2026-12-19','identity'=>'sample:upd2','function'=>'ДОП',
    'totalMinor'=>10001];
$identity=incoming_invoice_onec_identity($invoice);
check_incoming_onec(is_string($identity),'Stable identity missing');
check_incoming_onec($identity===incoming_invoice_onec_identity(array_replace($invoice,['amountMinor'=>990])),'Total must not define identity');
check_incoming_onec(count(incoming_invoice_onec_documents([$initial,$initial]))===1,'Attachment deduplication');
$docs=[$original,$initial];
$documents=incoming_invoice_onec_documents(array_map($describeOriginal,$docs));
$plan=incoming_invoice_onec_plan($snapshot+['package'=>$makePackage($docs)],$documents,$identity,[]);
check_incoming_onec(array_keys($plan['operations'])===['supplierInvoice','receipt'],'Act-only export');
$updatedDocs=[$original,$initial,$later];
$next=incoming_invoice_onec_documents(array_map($describeOriginal,$updatedDocs));
$existing=['basisKey'=>incoming_invoice_onec_document_key('act',$initial['identity'])];
$nextPlan=incoming_invoice_onec_plan($snapshot+['package'=>$makePackage($updatedDocs)],$next,$identity,$existing);
check_incoming_onec($nextPlan['operations']['receipt']===$plan['operations']['receipt'],'Late UPD must preserve the receipt');
check_incoming_onec(isset($nextPlan['operations']['vatInvoice']),'VAT document missing');
try {
    $ambiguous=[...$updatedDocs,$alt];
    incoming_invoice_onec_plan($snapshot+['package'=>$makePackage($ambiguous)],
        incoming_invoice_onec_documents(array_map($describeOriginal,$ambiguous)),$identity,[]);
    throw new RuntimeException('Ambiguous UPDs must stop before export');
} catch (IncomingInvoiceOnecReview $error) {
    check_incoming_onec($error->getMessage()==='ambiguous_closing_document','Unexpected review reason');
}

$remote=[];$files=[];$events=[];$refs=[];$existingRef='5729924d-a5a2-42e5-8439-73a38413d0e7';
$remote['supplierInvoice']=['ref'=>$existingRef,'posted'=>true];
$transport=static function(string $call,array $input) use (&$remote,&$files,&$events,$existingRef): mixed {
    $events[]=$call;
    switch ($call) {
        case 'verifyPlan': return null;
        case 'find': return $remote[$input['kind']]??null;
        case 'create':
            check_incoming_onec(!isset($remote[$input['kind']]),'Repeated creation');
            if ($input['kind']==='receipt') check_incoming_onec($input['parentRef']===$existingRef,'Receipt must reference actual 1C account');
            return $remote[$input['kind']]=['ref'=>$input['ref'],'posted'=>false];
        case 'post': return $remote[$input['kind']]['posted']=true;
        case 'attach': return $files[$input['ref']]=$input['ref'];
        default: throw new RuntimeException('Unexpected transport action');
    }
};
$checkpoint=static function(array $newRefs,bool $attempted) use (&$refs): void { $refs=$newRefs; };
$refs=incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
check_incoming_onec(count($remote)===2 && count($files)===2,'Act setup count');
$attempts=count(array_keys($events,'create',true));
$refs=incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
check_incoming_onec(count(array_keys($events,'create',true))===$attempts && count($files)===2,'Retry duplicated results');
$nextPlan=incoming_invoice_onec_plan($snapshot+['package'=>$makePackage($updatedDocs)],$next,$identity,$refs);
$refs=incoming_invoice_onec_export($nextPlan,$refs,$transport,$checkpoint);
check_incoming_onec(count($remote)===3 && count($files)===3,'Late UPD duplicated a receipt or missed an attachment');
check_incoming_onec($remote['vatInvoice']['posted'] && $remote['receipt']['posted'],'Missing post verification');

$part=incoming_invoice_onec_payment_totals($invoice,3333);
$proportional=incoming_invoice_onec_trip_allocation($invoice,$lines,[['amountMinor'=>3333]]);
check_incoming_onec($part['paymentStatus']==='partial' && $part['balanceMinor']===6668
    && array_sum(array_column($proportional,'paidMinor'))===3333,'Cent conservation');
$full=incoming_invoice_onec_payment_totals($invoice,10001);
check_incoming_onec($full['paymentStatus']==='paid' && $full['balanceMinor']===0,'Full payment');
$exact=incoming_invoice_onec_trip_allocation($invoice,$lines,[['amountMinor'=>3333,'tripAmounts'=>[12=>3333]]]);
check_incoming_onec(array_column($exact,'paidMinor')===[0,3333],'Explicit trip allocation must prevail');
$mixed=incoming_invoice_onec_trip_allocation($invoice,$lines,
    [['amountMinor'=>3333,'tripAmounts'=>[12=>3333]],['amountMinor'=>6668]]);
check_incoming_onec(array_column($mixed,'paidMinor')===[3000,7001],'The other payment uses residual trip debt');
try {
    incoming_invoice_onec_trip_allocation($invoice,$lines,[['amountMinor'=>3333,'tripAmounts'=>[33=>3333]]]);
    throw new RuntimeException('Unexpected 1C trip must prevent projection');
} catch (IncomingInvoiceOnecReview $error) {
    check_incoming_onec($error->getMessage()==='payment_trip_split','Unexpected trip problem');
}
$corrected=incoming_invoice_onec_payment_totals($invoice,0);
$correctedTrips=incoming_invoice_onec_trip_allocation($invoice,$lines,[]);
check_incoming_onec($corrected['paymentStatus']==='unpaid' && $corrected['balanceMinor']===10001
    && array_column($correctedTrips,'paidMinor')===[0,0],'Payment correction');
$unknown=incoming_invoice_onec_trip_allocation($invoice,[['tripId'=>10,'grossMinor'=>900]],[['amountMinor'=>500]]);
check_incoming_onec($unknown===[],'Incomplete trip split must only update the invoice');
try {
    incoming_invoice_onec_demo_line_values(['text'=>'Хранение','grossMinor'=>10001],[]);
    throw new RuntimeException('Scanned act with missing tax detail must stop');
} catch (IncomingInvoiceOnecReview $error) {
    check_incoming_onec($error->getMessage()==='onec_primary_document_fields','Unverified source amount must be shown as its own problem');
}
try {
    incoming_invoice_onec_demo_line_values(['text'=>'Хранение','grossMinor'=>10001,'netMinor'=>10001,
        'vatMinor'=>0,'vatRate'=>'none','quantity'=>1],[]);
    throw new RuntimeException('Missing 1C service mapping must stop');
} catch (IncomingInvoiceOnecReview $error) {
    check_incoming_onec($error->getMessage()==='onec_service_mapping','Complete source needs a different mapping problem');
}
$paymentRef='8e5100fb-cfec-43bd-853c-4c080952f50a';
$paymentFilter="СчетНаОплату_Key eq guid'$existingRef'";
$paymentUrl=incoming_invoice_onec_demo_url('Document_СписаниеСРасчетногоСчета_РасшифровкаПлатежа',null,
    ['$filter'=>$paymentFilter,'$orderby'=>'Ref_Key,LineNumber','$top'=>100,'$skip'=>0]);
$paymentQuery=parse_url($paymentUrl,PHP_URL_QUERY);
parse_str($paymentQuery,$paymentOptions);
check_incoming_onec(str_contains($paymentQuery,'%20eq%20') && !str_contains($paymentQuery,'+')
    && $paymentOptions['$filter']===$paymentFilter && $paymentOptions['$orderby']==='Ref_Key,LineNumber',
    '1C payment filters require RFC 3986 encoding and stable pagination order');
$paymentLines=[['Ref_Key'=>$paymentRef,'LineNumber'=>'1','СчетНаОплату_Key'=>$existingRef,'СуммаПлатежа'=>'0.25'],
    ['Ref_Key'=>$paymentRef,'LineNumber'=>'2','СчетНаОплату_Key'=>$existingRef,'СуммаПлатежа'=>'0.25']];
$paymentParent=['Ref_Key'=>$paymentRef,'Posted'=>true,'DeletionMark'=>false,'НеПодтвержденоВыпискойБанка'=>false,
    'РасшифровкаПлатежа'=>[...$paymentLines,['LineNumber'=>'3','СчетНаОплату_Key'=>$identity,'СуммаПлатежа'=>'30.00']]];
$verified=incoming_invoice_onec_demo_match_payments($existingRef,$paymentLines,static fn()=> $paymentParent);
check_incoming_onec(count($verified)===1 && $verified[0]['amountMinor']===50,'Equal price lines must not be deduplicated');
$pendingPayment=incoming_invoice_onec_demo_match_payments($existingRef,$paymentLines,
    static fn()=>array_replace($paymentParent,['НеПодтвержденоВыпискойБанка'=>true]));
check_incoming_onec($pendingPayment===[],'Unconfirmed bank statement must not count');
try {
    incoming_invoice_onec_demo_match_payments($existingRef,[$paymentLines[0]],static fn()=> $paymentParent);
    throw new RuntimeException('Partial payment response must stop');
} catch (RuntimeException $error) {
    check_incoming_onec($error->getMessage()==='external_payments_unconfirmed','Incomplete payment should preserve prior amounts');
}
try {
    incoming_invoice_onec_demo_match_payments($existingRef,[$paymentLines[0],$paymentLines[0]],static fn()=> $paymentParent);
    throw new RuntimeException('Repeating an exact line should stop');
} catch (IncomingInvoiceOnecReview $error) {
    check_incoming_onec($error->getMessage()==='payment_reference','Duplicate line must be rejected');
}
$fileBytes='synthetic DLTK 1C test';
$fileMeta=['Description'=>'test.txt','ВладелецФайла_Key'=>$existingRef,'ФайлХранилище_Base64Data'=>base64_encode($fileBytes)];
check_incoming_onec(incoming_invoice_onec_demo_attachment_matches($fileMeta,$fileMeta,'ФайлХранилище_Base64Data',hash('sha256',$fileBytes)),
    'Verified attachment bytes');
check_incoming_onec(!incoming_invoice_onec_demo_attachment_matches(array_diff_key($fileMeta,['ФайлХранилище_Base64Data'=>true]),
    $fileMeta,'ФайлХранилище_Base64Data',hash('sha256',$fileBytes)),'File reservation without content must not count');
check_incoming_onec(!incoming_invoice_onec_demo_attachment_matches(array_replace($fileMeta,['ФайлХранилище_Base64Data'=>base64_encode('corrupt')]),
    $fileMeta,'ФайлХранилище_Base64Data',hash('sha256',$fileBytes)),'Corrupt bytes must not count');
echo "Incoming 1C: plan, matched invoice, idempotency, late UPD, exact and proportional allocations, correction OK\n";
