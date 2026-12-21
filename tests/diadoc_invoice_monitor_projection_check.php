<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceMonitor.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocRateAccess.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceDecision.php';

function workspace_current_role_codes(): array { return [$GLOBALS['role']]; }
function diadoc_invoice_transferable_comparison(array $comparison): bool {
    return in_array($comparison['state']??null,['matched','different'],true);
}
function monitor_expect(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$role='logist';
monitor_expect(!diadoc_invoice_monitor_enabled(true,['monitor'=>'1']),'The role must not expose registry diagnostics');
$role='superadmin';
monitor_expect(diadoc_invoice_monitor_enabled(true,['monitor'=>'1'])
    && !diadoc_invoice_monitor_enabled(false,['monitor'=>'1'])
    && !diadoc_invoice_monitor_enabled(true,[]),'Diagnostics require an explicit registry request');

$item=['archive'=>true,'sellerInn'=>'test','archiveVersion'=>'test'];
$comparison=['state'=>'review','lines'=>[
    ['old'=>true,'issue'=>'Старый период','incomingMinor'=>4400000],
    ['issue'=>'Рейс не подтверждён','incomingMinor'=>3700000],
    ['issue'=>'Нет подтверждённой ставки в ЛК','incomingMinor'=>10000],
]];
$blocked=diadoc_invoice_monitor_hub($item,$comparison,false);
monitor_expect($blocked['oldPeriodRows']===1 && $blocked['oldPeriodMinor']===4400000
    && in_array('Рейс не подтверждён',$blocked['reasons'],true)
    && in_array('Нет подтверждённой ставки в ЛК',$blocked['reasons'],true)
    && !in_array('Старый период',$blocked['reasons'],true),'Historical costs and all current blockers must be separate');

$ready=diadoc_invoice_monitor_hub($item+['transferRevision'=>'verified'],[
    'state'=>'matched','lines'=>[$comparison['lines'][0]],
],true);
monitor_expect($ready['stage']==='hub_ready' && $ready['oldPeriodMinor']===4400000 && !$ready['reasons'],
    'The monitor must not override a server-authorized mixed-period transfer');

$decision=['id'=>1,'state'=>'operation_failed','has_difference'=>true,'approved_at'=>'2026-12-10 11:00:00',
    'comparison'=>json_encode($comparison)];
$operation=['operation'=>'prepare','state'=>'failed','last_error'=>'Комплект изменился. internal-private-detail'];
$sent=diadoc_invoice_monitor_sent([],$decision,$operation);
monitor_expect($sent['stage']==='diadoc_attention' && $sent['agreed'] && $sent['oldPeriodMinor']===4400000
    && str_contains($sent['reason'],'Комплект изменился') && !str_contains($sent['reason'],'internal-private-detail'),
    'A failed signature must preserve approval and reveal no raw operation error');
monitor_expect(diadoc_invoice_monitor_sent([],
    ['state'=>'approved','has_difference'=>false,'decision_package'=>'{"primarySignaturePending":true}'],null)['stage']
    ==='waiting_primary_signature','Receipt-only waiting must not appear as a confirmed signature request');
$actionable=['stage'=>'waiting_closing','status'=>'Согласован · Ожидает УПД или акт','nextStep'=>'Дождитесь УПД или акта.'];
$withAdvice=diadoc_invoice_monitor_sent([],$decision,$operation+['payload'=>'private-payload','result'=>'private-result'],$actionable);
monitor_expect($withAdvice['stage']==='waiting_closing' && $withAdvice['status']===$actionable['status']
    && $withAdvice['reason']===$actionable['nextStep'] && $withAdvice['agreed']
    && !isset($withAdvice['payload'],$withAdvice['result']),
    'The report receives the actionable evidence but no operation payload or result');

$agreedWithoutApprovedAt=array_replace($decision,[
    'approved_at'=>null,'last_action'=>'approve','decided_by'=>7,'decided_at'=>'2026-12-10 11:00:00',
    'decision_package'=>'{"waitingForClosingAtDecision":true}',
]);
$waiting=diadoc_incoming_invoice_recovery_list_status('agreed_previous','waiting_closing');
$withSavedDecision=diadoc_invoice_monitor_sent([],$agreedWithoutApprovedAt,$operation,$waiting);
monitor_expect($withSavedDecision['agreed'] && $withSavedDecision['stage']==='waiting_closing',
    'A saved agreement must reach the monitor even when the failed operation never set approved_at');
$previous=diadoc_incoming_invoice_recovery_list_status('previous_receipt','waiting_closing');
$withoutSavedDecision=diadoc_invoice_monitor_sent([],
    array_replace($agreedWithoutApprovedAt,['decision_package'=>null]),$operation,$previous);
monitor_expect(!$withoutSavedDecision['agreed'] && $withoutSavedDecision['status']===$previous['status'],
    'An earlier request on its own does not establish a saved agreement');

echo "Invoice monitor read-only projection: OK\n";
