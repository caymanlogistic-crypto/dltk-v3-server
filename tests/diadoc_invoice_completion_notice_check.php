<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceDecision.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceOnecWorker.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCompletionNotices.php';

function check_invoice_completion(bool $pass,string $message): void {
    if (!$pass) throw new RuntimeException($message);
}

$tabs=['carriers','terminals'];
foreach (['logist'=>['carriers'],'directory_senior_logist'=>['carriers'],'manager'=>['terminals'],
    'directory_senior_manager'=>['terminals'],'directory_analyst'=>[]] as $role=>$expected) {
    check_invoice_completion(diadoc_invoice_completion_notice_buckets($tabs,[$role])===$expected,'Wrong buckets for '.$role);
}
check_invoice_completion(diadoc_invoice_completion_notice_buckets(['terminals'],['logist'])===[],'Existing permission boundary lost');

$row=['id'=>1001,'box_id'=>str_repeat('a',32),'approved_at'=>'2026-12-19 10:00:00.000000','approved_revision'=>str_repeat('b',64)];
$invoice=['number'=>'QA-1001','date'=>'2026-12-19','organizationInn'=>'7700000001','sellerInn'=>'7700000002',
    'amountMinor'=>15000,'currency'=>'RUB'];
$source=[['kind'=>'invoice','number'=>$invoice['number'],'date'=>$invoice['date'],'identity'=>'invoice-complete'],
    ['kind'=>'upd','number'=>'QA-UPD-1001','date'=>$invoice['date'],'identity'=>'upd-complete','function'=>'СЧФДОП']];
$describe=static fn(array $document): array=>$document+['sha256'=>hash('sha256',$document['identity']),
    'locator'=>['path'=>$document['identity']]];
$docs=incoming_invoice_onec_documents(array_map($describe,$source));
$manifest=['approvalAt'=>$row['approved_at'],'approvalRevision'=>$row['approved_revision'],'registerRequired'=>false,
    'requiredAttachments'=>array_map(static fn(array $doc): array=>array_intersect_key($doc,['kind'=>true,'identity'=>true]),$source)];
$snapshot=['invoice'=>$invoice,'lines'=>[['grossMinor'=>15000,'tripId'=>21]],'package'=>$manifest];
$identity=incoming_invoice_onec_identity($invoice);
$plan=incoming_invoice_onec_plan($snapshot,$docs,$identity,[]);
$remote=[];
$transport=static function(string $action,array $input) use (&$remote): mixed {
    return match ($action) {
        'verifyPlan'=>null,
        'find'=>$remote[$input['kind']]??null,
        'create'=>$remote[$input['kind']]=['ref'=>$input['ref'],'posted'=>false],
        'attach'=>$input['ref'],
        'post'=>$remote[$input['kind']]['posted']=true,
    };
};
$refs=incoming_invoice_onec_export($plan,[],$transport,static fn()=>null);
check_invoice_completion($refs['completion']===$plan['packageKey'],'Worker must record the proof and expected package version');

$confirmedDiadoc=static fn()=>true;
$pendingDiadoc=static fn()=>false;
$candidate=['export_state'=>'exported','workflow_state'=>'approved','operation_state'=>'confirmed',
    'decision_package'=>'{}','payload'=>'{}','result'=>'[]','snapshot'=>wjson($snapshot),'documents'=>wjson($docs),'remote_refs'=>wjson($refs)];
$evidence=diadoc_invoice_completion_notice_evidence($row,$candidate,$confirmedDiadoc);
check_invoice_completion($evidence!==null && $evidence['key']===$refs['completion'],'Both independent proofs are required and enough');
check_invoice_completion($evidence['closingKinds']===['upd'],'An UPD-only package reports the UPD');
check_invoice_completion(diadoc_invoice_completion_notice_evidence($row,$candidate,$pendingDiadoc)===null,'1C-first must wait');
check_invoice_completion(diadoc_invoice_completion_notice_evidence($row,array_replace($candidate,['export_state'=>'retry']),
    $confirmedDiadoc)===null,'Diadoc-first must wait');
check_invoice_completion(diadoc_invoice_completion_notice_evidence($row,array_replace($candidate,['operation_state'=>'processing']),
    $confirmedDiadoc)===null,'Unconfirmed transmission must wait');
check_invoice_completion(diadoc_invoice_completion_notice_evidence($row,array_replace($candidate,['workflow_state'=>'revoked']),
    $confirmedDiadoc)===null,'Revoked workflow cannot announce');
check_invoice_completion(diadoc_invoice_completion_notice_evidence($row+['review_revoked'=>true],$candidate,
    $confirmedDiadoc)===null,'Archived revocation cannot announce');
check_invoice_completion(diadoc_invoice_completion_notice_evidence(array_replace($row,['box_id'=>'00000000000040008000000000000001']),
    $candidate,$confirmedDiadoc)===null,'Manual upload cannot masquerade as Diadoc delivery');
check_invoice_completion(diadoc_invoice_completion_notice_evidence(array_replace($row,['approved_revision'=>str_repeat('c',64)]),
    $candidate,$confirmedDiadoc)===null,'Current revision must match both sources');
$partial=$refs;
$partial['attachments']=[];
check_invoice_completion(diadoc_invoice_completion_notice_onec($row,array_replace($candidate,['remote_refs'=>wjson($partial)]))===null,
    'Partial attachment evidence is insufficient');
$legacy=$refs;
unset($legacy['completion']);
check_invoice_completion(diadoc_invoice_completion_notice_onec($row,array_replace($candidate,['remote_refs'=>wjson($legacy)]))===null,
    'Legacy state alone is insufficient');
$lateManifest=$manifest;
$additional=$describe(['kind'=>'act','number'=>'QA-ACT-1001','date'=>$invoice['date'],'identity'=>'act-late']);
$lateManifest['requiredAttachments'][]=array_intersect_key($additional,['kind'=>true,'identity'=>true]);
$lateDocs=$docs+incoming_invoice_onec_documents([$additional]);
check_invoice_completion(incoming_invoice_onec_completion_key($lateManifest,$lateDocs)!==$refs['completion'],
    'A late document requires a new durable notification revision');

$register=['kind'=>'register','number'=>'QA-REG-1001','date'=>$invoice['date'],'identity'=>'register-complete'];
foreach ([[['act'],[$source[0],$additional,$register]],
    [['upd','act'],[...$source,$source[1],$additional,$register]]] as [$expected,$files]) {
    $currentDocs=incoming_invoice_onec_documents(array_map($describe,$files));
    $currentManifest=array_replace($manifest,['registerRequired'=>true,'requiredAttachments'=>array_values(array_map(
        static fn(array $doc): array=>array_intersect_key($doc,['kind'=>true,'identity'=>true]),$currentDocs))]);
    $currentSnapshot=array_replace($snapshot,['package'=>$currentManifest]);
    $remote=[];
    $currentPlan=incoming_invoice_onec_plan($currentSnapshot,$currentDocs,$identity,[]);
    $currentRefs=incoming_invoice_onec_export($currentPlan,[],$transport,static fn()=>null);
    $currentCandidate=array_replace($candidate,['snapshot'=>wjson($currentSnapshot),'documents'=>wjson($currentDocs),'remote_refs'=>wjson($currentRefs)]);
    $currentEvidence=diadoc_invoice_completion_notice_evidence($row,$currentCandidate,$confirmedDiadoc);
    check_invoice_completion($currentEvidence!==null && $currentEvidence['closingKinds']===$expected,
        'Show only each distinct verified closing kind');
}

echo "Invoice completion notice: both systems, roles, revocation, package revision, closing kinds and legacy guard OK\n";
