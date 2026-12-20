<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceOnecDemo.php';

function check_onec_package(bool $pass,string $message): void {
    if (!$pass) throw new RuntimeException($message);
}

$invoice=['number'=>'QA-400','date'=>'2026-12-19','organizationInn'=>'7700000001','sellerInn'=>'7700000002',
    'amountMinor'=>15000,'currency'=>'RUB'];
$identity=incoming_invoice_onec_identity($invoice);
$base=['invoice'=>$invoice,'lines'=>[['grossMinor'=>15000,'tripId'=>123]]];
$original=['kind'=>'invoice','number'=>$invoice['number'],'date'=>$invoice['date'],'identity'=>'invoice-qa'];
$act=['kind'=>'act','number'=>'QA-A400','date'=>$invoice['date'],'identity'=>'act-qa','totalMinor'=>15000];
$upd=['kind'=>'upd','number'=>'QA-U400','date'=>$invoice['date'],'identity'=>'upd-qa','function'=>'СЧФДОП','totalMinor'=>15000];
$registry=['kind'=>'register','identity'=>'registry-qa'];
$withOriginal=static fn(array $doc): array=>$doc+['sha256'=>hash('sha256',$doc['identity']),
    'locator'=>['path'=>$doc['identity']]];
$documents=[$original,$act,$upd,$registry];
$manifest=['registerRequired'=>true,'requiredAttachments'=>array_map(
    static fn(array $doc): array=>array_intersect_key($doc,['kind'=>true,'identity'=>true]),$documents)];
$snapshot=$base+['package'=>$manifest];
$normalize=static fn(array $docs): array=>incoming_invoice_onec_documents(array_map($withOriginal,$docs));

foreach ([
    [$base,$normalize($documents),'onec_package_manifest_missing'],
    [$snapshot,$normalize([$act,$upd,$registry]),'onec_invoice_original_missing'],
    [$snapshot,$normalize([$original,$act,$registry]),'onec_closing_original_missing'],
    [$snapshot,$normalize([$original,$act,$upd]),'onec_register_original_missing'],
    [$snapshot,$normalize([$original,$act,$upd,$registry,['kind'=>'register','identity'=>'other']]),'onec_package_changed'],
] as [$approved,$available,$expected]) {
    try {
        incoming_invoice_onec_plan($approved,$available,$identity,[]);
        throw new LogicException('Incomplete package must never reach 1C');
    } catch (IncomingInvoiceOnecIncompletePackage|IncomingInvoiceOnecReview $error) {
        check_onec_package($error->getMessage()===$expected,'Incorrect classification '.$expected);
    }
}

foreach (['invoice','act','register'] as $kind) {
    try {
        incoming_invoice_onec_demo_original(['kind'=>$kind,'locator'=>[]]);
        throw new LogicException('Original without proof reached file read');
    } catch (IncomingInvoiceOnecIncompletePackage $error) {
        check_onec_package($error->getMessage()===incoming_invoice_onec_missing_original($kind),'Incorrect file classification');
    }
}

$remote=[];
$files=[];
$created=0;
$attachmentCreates=0;
$postCount=0;
$losePostReply=false;
$availableLocally=array_fill_keys(array_column($documents,'identity'),true);
$missingInOnec='upd-qa';
$refs=[];
$checkpoint=static function(array $newRefs,bool $attempted) use (&$refs): void { $refs=$newRefs; };
$transport=static function(string $action,array $input) use (&$remote,&$files,&$created,&$attachmentCreates,&$postCount,
    &$missingInOnec,&$availableLocally,&$losePostReply): mixed {
    switch ($action) {
        case 'verifyPlan':
            foreach ($input['attachments'] as $attachment) {
                if (!isset($availableLocally[$attachment['document']['identity']])) {
                    throw new IncomingInvoiceOnecIncompletePackage(incoming_invoice_onec_missing_original($attachment['document']['kind']));
                }
            }
            return null;
        case 'find': return $remote[$input['kind']]??null;
        case 'create':
            check_onec_package(!isset($remote[$input['kind']]),'Remote document creation repeated');
            $created++;
            return $remote[$input['kind']]=['ref'=>$input['ref'],'posted'=>false];
        case 'attach':
            if ($input['document']['identity']===$missingInOnec) return null;
            if (!isset($files[$input['ref']])) $attachmentCreates++;
            return $files[$input['ref']]=$input['ref'];
        case 'post':
            check_onec_package(count($files)===4,'A posting was requested without all verified files');
            check_onec_package($input['knownRef']===$remote[$input['kind']]['ref'],'Posting used another identifier');
            $postCount++;
            $remote[$input['kind']]['posted']=true;
            if ($losePostReply) {
                $losePostReply=false;
                throw new RuntimeException('demo_timeout_after_post');
            }
            return null;
        default: throw new LogicException('Unexpected transport action');
    }
};

$plan=incoming_invoice_onec_plan($snapshot,$normalize($documents),$identity,[]);
unset($availableLocally['upd-qa']);
try {
    incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
    throw new LogicException('Missing local UPD should stop before any create');
} catch (IncomingInvoiceOnecIncompletePackage $error) {
    check_onec_package($error->getMessage()==='onec_closing_original_missing' && $created===0 && $postCount===0,
        'A write took place before checking original bytes');
}
$availableLocally['upd-qa']=true;
try {
    incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
    throw new LogicException('Missing verified 1C UPD should prevent posting');
} catch (IncomingInvoiceOnecIncompletePackage $error) {
    check_onec_package($error->getMessage()==='onec_attachment_unconfirmed' && $created===3 && $postCount===0,
        'A failure during attachment upload must leave the registered documents unposted');
    check_onec_package(isset($refs['supplierInvoice'],$refs['receipt'],$refs['vatInvoice']) && count($refs['attachments']??[])===count($files),
        'Partial remote progress must be recorded before retry');
}
$oldRefs=array_intersect_key($refs,array_fill_keys(['supplierInvoice','receipt','vatInvoice'],true));
$missingInOnec=null;
$losePostReply=true;
try {
    incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
    throw new LogicException('Lost remote reply was not simulated');
} catch (RuntimeException $error) {
    check_onec_package($error->getMessage()==='demo_timeout_after_post' && $postCount===1 && count($refs['attachments'])===4,
        'A timeout after the first real post must retain all confirmed files and identifiers');
}
$refs=incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
check_onec_package($oldRefs===array_intersect_key($refs,$oldRefs) && $created===3 && $attachmentCreates===4 && $postCount===3,
    'Safe retry must verify the whole package and reuse every identifier');
$refs=incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
check_onec_package($created===3 && $attachmentCreates===4 && $postCount===3,'Completed package was recreated or posted again');

// A previously posted invoice remains posted. Missing files can be recovered without creating or reposting the same records.
$existingAttachments=$refs['attachments'];
$files=[];
$refs=incoming_invoice_onec_export($plan,$refs,$transport,$checkpoint);
check_onec_package($refs['attachments']===$existingAttachments && $created===3 && $attachmentCreates===8 && $postCount===3,
    'Retry must repair missing bytes using their existing ID without reposting existing records');

echo "Incoming 1C full package: missing file, staged posting, checkpoint recovery and repeat OK\n";
