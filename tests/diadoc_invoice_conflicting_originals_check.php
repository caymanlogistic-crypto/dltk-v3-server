<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocRateProof.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceMonitor.php';

const DIADOC_PRESENTATION_WORKBOOK_BYTES=1024;

function diadoc_rate_reference(array $row,bool $checkTerminalSeries=true): ?array { return $row['reference']; }
function diadoc_invoice_catalog_query(bool $point=false,bool $approval=false,bool $visibility=false,
    bool $manualAssignment=false): string {
    return $approval ? 'ROW_DECISIONS' : 'ROW_CANDIDATES';
}
function diadoc_invoice_exclusions(): array { return []; }
function diadoc_invoice_catalog_decision(array $row,array $directories,array &$boxes,array $exclusions): array {
    return diadoc_invoice_catalog_party($row,$directories,$boxes);
}
function diadoc_invoice_approval_current(array $row,string $bucket,?string $inn): bool {
    return in_array($row['id'],$GLOBALS['currentApprovals'],true);
}
function diadoc_invoice_catalog_party(array $row,array $directories,array &$boxes): array {
    return ['carriers',$row['resolvedSeller']??$row['seller_inn']];
}
function diadoc_separate_register_original(array $row,int $byteLimit): ?array {
    $GLOBALS['archiveReads'][]=$row['id'];
    return isset($row['original']) ? ['bytes'=>$row['original']] : null;
}
function carrier_inbox_partner_expr(): string { return 'partner'; }
function diadoc_invoice_workflow_storage_ready(): bool { return false; }
function diadoc_rate_storage_ready(): bool { return false; }
function diadoc_original_invoice_candidate_condition(): string { return 'inbound=TRUE'; }
function workspace_carrier_register_date(?string $date): ?string { return $date; }
function wquery(string $sql,array $parameters): object {
    $GLOBALS['requests'][]=$parameters;
    if (str_starts_with($sql,'ROW_CANDIDATES')) {
        return new class {
            public function fetchAll(): array { return $GLOBALS['candidates']; }
        };
    }
    if (str_starts_with($sql,'ROW_DECISIONS')) {
        return new class($parameters) {
            public function __construct(private array $ids) {}
            public function fetchAll(): array {
                return array_filter($GLOBALS['candidates'],fn(array $row): bool=>in_array($row['id'],$this->ids,true));
            }
        };
    }
    if (str_starts_with($sql,'SELECT document_id, 0 AS protects_version FROM diadoc_invoice_approvals')) {
        return new class {
            public function fetchAll(): array {
                return array_map(static fn(int $id): array=>['document_id'=>$id,'protects_version'=>0],$GLOBALS['usedOriginals']);
            }
        };
    }
    return new ArrayIterator($GLOBALS['unrecognizedSeries']);
}
function conflict_expect(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function original_invoice(int $id,string $number,?string $bytes,?string $seller='1234567890'): array {
    return ['id'=>$id,'reference'=>['number'=>$number,'date'=>'2026-12-13'],'document_type'=>'ProformaInvoice',
        'document_number'=>$number,'provider_document_date'=>'2026-12-13','seller_inn'=>$seller,'original'=>$bytes];
}

$first=original_invoice(10,'QA-1','original A');
$second=original_invoice(11,'QA-1','original B',null)+['resolvedSeller'=>'1234567890'];
$third=original_invoice(20,'QA-2','same');
$sameBytes=original_invoice(21,'QA-2','same');
$anotherSeller=original_invoice(22,'QA-2','other supplier','0000000000');
$voided=original_invoice(23,'QA-2','voided')+['revoked'=>1];
$differentDate=array_replace(original_invoice(24,'QA-2','other date'),['reference'=>['number'=>'QA-2','date'=>'2026-12-14']]);
$unrelated=original_invoice(30,'QA-unrelated','outside query');
$unreadable=original_invoice(32,'QA-3',null);
$known=original_invoice(31,'QA-3','original');
$candidates=[$first,$second,$third,$sameBytes,$anotherSeller,$voided,$differentDate,$unrelated,$unreadable,$known];
$requests=$archiveReads=$unrecognizedSeries=$usedOriginals=$currentApprovals=[];
$page=[[$first,'1234567890'],[$third,'1234567890'],[$known,'1234567890']];
$conflicts=diadoc_rate_conflicting_originals($page,[]);
conflict_expect($conflicts===[10=>true,20=>true,31=>true],
    'Without the delivery order, matching bytes cannot be transferred as another invoice');
conflict_expect(count($requests)===2 && $archiveReads===[10,11,20,21,31,32],
    'The list reads candidate and history batches and opens only matching archives');
$usedOriginals=$currentApprovals=[20];
$unordered=[[$third,'1234567890'],[$sameBytes,'1234567890']];
conflict_expect(diadoc_rate_conflicting_originals($unordered,[])===[21=>true],
    'A current approval stays valid while the unverified copy cannot transfer again');
$currentApprovals=[];
conflict_expect(diadoc_rate_conflicting_originals($unordered,[])===[20=>true,21=>true],
    'A superseded approval must not exempt either unordered original from the transfer conflict');
conflict_expect(diadoc_rate_conflicting_original($third,'1234567890',[]),
    'A direct action on the stale approval also sees the transfer conflict');
$usedOriginals=[];
conflict_expect(diadoc_rate_conflicting_original($second,'1234567890',[]),
    'The card and submission block the other version with the same rule');

$special=original_invoice(40,'МГС00000001','recognized',DIADOC_RATE_MGS_INN);
$unrecognizedSeries=[original_invoice(41,'МГС00000001','new mirror',null)];
$conflicts=diadoc_rate_conflicting_originals([[$special,DIADOC_RATE_MGS_INN]],[]);
conflict_expect($conflicts===[40=>true],'The terminal series still detects an unrecognized mirror copy');

$reason=DIADOC_RATE_CONFLICTING_ORIGINAL;
$monitor=diadoc_invoice_monitor_hub(['archive'=>true,'sellerInn'=>'1234567890'],
    ['state'=>'review','lines'=>[['issue'=>null]],'messages'=>[$reason]],false);
conflict_expect($monitor['stage']==='hub_review' && !$monitor['ready'] && in_array($reason,$monitor['reasons'],true),
    'The monitor keeps the invoice in review and records the conflict reason');

$proof=['number'=>'1472','date'=>'2026-12-12','buyer'=>'4025426990','total'=>5445000];
$firstPdf=['digest'=>'first','identity'=>['format'=>'pdf','proof'=>$proof],'received'=>639328448991898119];
$lastPdf=['digest'=>'last','identity'=>['format'=>'pdf','proof'=>array_replace($proof,['total'=>4695000])],
    'received'=>639334357029782443];
$earlierXml=array_replace($firstPdf,['identity'=>['format'=>'xml','proof'=>$proof]]);
conflict_expect(diadoc_rate_original_version_order([10=>$firstPdf,11=>$lastPdf])===[11,10],
    'Select the latest verified PDF even when its total is lower');
conflict_expect(diadoc_rate_original_version_order([10=>$earlierXml,11=>$lastPdf])===[11,10],
    'Arrival time takes precedence over XML format');
conflict_expect(diadoc_rate_original_version_order([10=>$firstPdf,11=>array_replace($firstPdf,['received'=>$lastPdf['received']])])===[11,10],
    'The last arrival wins when the file is unchanged');
$differentBuyer=array_replace($lastPdf,['identity'=>['format'=>'pdf','proof'=>array_replace($proof,['buyer'=>'1234567890'])]]);
conflict_expect(diadoc_rate_original_version_order([10=>$firstPdf,11=>$differentBuyer])===[],
    'Do not merge versions with different buyers');
conflict_expect(diadoc_rate_original_version_order([10=>$firstPdf,11=>array_replace($lastPdf,['received'=>$firstPdf['received']])])===[],
    'Do not pick between different files with the same arrival time');
$withoutDelivery=[10=>$firstPdf,11=>array_replace($lastPdf,['received'=>null])];
$importOrder=diadoc_rate_original_version_order($withoutDelivery);
conflict_expect($importOrder===[11,10],'A version missing delivery time can be selected by local insertion order');
$importNote=diadoc_rate_original_version_note($withoutDelivery,$importOrder);
conflict_expect($importNote['received']===null && !$importNote['sameArrival']
    && $importNote['previousMinor']===5445000 && $importNote['currentMinor']===4695000,
    'The fallback note compares the two newest local versions without presenting a provider delivery time');
$bothWithoutDelivery=array_map(static fn(array $item): array=>array_replace($item,['received'=>null]),$withoutDelivery);
conflict_expect(diadoc_rate_original_version_order($bothWithoutDelivery)===[11,10],
    'Matching originals with no provider delivery times still have one current local version');
$conflictingKnown=[10=>$firstPdf,11=>array_replace($lastPdf,['received'=>$firstPdf['received']])];
conflict_expect(diadoc_rate_original_version_order($conflictingKnown+[9=>$bothWithoutDelivery[10]])===[],
    'An undated copy cannot clear a simultaneous-arrival conflict in the known deliveries');
$earlierTie=[11=>$firstPdf,12=>array_replace($lastPdf,['received'=>$firstPdf['received']])];
$mixedOrder=$earlierTie+[9=>$bothWithoutDelivery[10],10=>$lastPdf];
$mixedRanks=diadoc_rate_original_version_order($mixedOrder);
$mixedNote=diadoc_rate_original_version_note($mixedOrder,$mixedRanks);
conflict_expect($mixedRanks[0]===10 && $mixedNote['received']!==null,
    'An undated copy does not promote an older known delivery that has a larger local ID');
conflict_expect($mixedNote['previousMinor']===null,
    'An undated copy does not invent a single amount for equally timed earlier versions');
conflict_expect(diadoc_rate_original_version_order([10=>$firstPdf,11=>array_replace($lastPdf,['identity'=>null])])===[],
    'A missing PDF index is not evidence that the invoices have the same buyer');
$message=['box_id'=>'box','message_id'=>'message','archive_version'=>'version'];
$attachment=array_replace($firstPdf,['member'=>7,'row'=>$message]);
$laterAttachment=array_replace($attachment,['member'=>25,'digest'=>'different-print']);
conflict_expect(diadoc_rate_original_version_order([10=>$attachment,11=>$laterAttachment])===[11,10],
    'Copies received in one message with equal totals follow archive attachment order');
$withOlderUndatedCopy=[10=>$attachment,11=>$laterAttachment,9=>$bothWithoutDelivery[10]];
$withOlderUndatedOrder=diadoc_rate_original_version_order($withOlderUndatedCopy);
conflict_expect(diadoc_rate_original_version_note($withOlderUndatedCopy,$withOlderUndatedOrder)['sameArrival'],
    'An undated earlier copy does not change the note for two known attachments in the same delivery');
conflict_expect(diadoc_rate_original_version_order([10=>$attachment,11=>array_replace($laterAttachment,['identity'=>$lastPdf['identity']])])===[],
    'Equal arrival time does not select an arbitrary changed amount');
conflict_expect(diadoc_rate_original_version_order([10=>$attachment,11=>array_replace($laterAttachment,['row'=>array_replace($message,['message_id'=>'other'])])])===[],
    'Archive position cannot order documents from different messages');
$repeatedInOtherMessage=array_replace($attachment,['member'=>25,'row'=>array_replace($message,['message_id'=>'other'])]);
conflict_expect(diadoc_rate_original_version_order([10=>$attachment,11=>$repeatedInOtherMessage])===[],
    'Matching invoice bytes cannot order different messages or their attached registers');
$priorOne=array_replace($firstPdf,['member'=>7,'row'=>$message]);
$priorTwo=array_replace($lastPdf,['received'=>$firstPdf['received'],'member'=>25,'row'=>array_replace($message,['message_id'=>'other'])]);
$group=[10=>$priorOne,11=>$priorTwo,12=>$lastPdf];
$order=diadoc_rate_original_version_order($group);
conflict_expect($order[0]===12 && diadoc_rate_original_version_note($group,$order)['previousMinor']===null,
    'Select the latest delivery without inventing a prior amount when earlier versions arrived simultaneously');
conflict_expect(diadoc_rate_original_received_ticks(['delivery_ticks'=>'639334357029782443',
    'send_ticks'=>'639328448991898119'])===639334357029782443,'Use the delivery time before the send time');
conflict_expect(diadoc_rate_original_received_ticks(['delivery_ticks'=>'null',
    'send_ticks'=>'639328448991898119'])===null,'The send time cannot establish the latest delivery');

echo "Conflicting originals: page, card, monitor and latest-version checks passed.\n";
