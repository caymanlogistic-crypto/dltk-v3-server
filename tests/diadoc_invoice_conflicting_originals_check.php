<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocRateProof.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceMonitor.php';

const DIADOC_PRESENTATION_WORKBOOK_BYTES=1024;

function diadoc_rate_reference(array $row,bool $checkTerminalSeries=true): ?array { return $row['reference']; }
function diadoc_invoice_catalog_query(bool $point=false): string { return 'ROW_CANDIDATES'; }
function diadoc_invoice_catalog_party(array $row,array $directories,array &$boxes): array {
    return ['carriers',$row['resolvedSeller']??$row['seller_inn']];
}
function diadoc_separate_register_original(array $row,int $byteLimit): ?array {
    $GLOBALS['archiveReads'][]=$row['id'];
    return isset($row['original']) ? ['bytes'=>$row['original']] : null;
}
function carrier_inbox_partner_expr(): string { return 'partner'; }
function diadoc_original_invoice_candidate_condition(): string { return 'inbound=TRUE'; }
function workspace_carrier_register_date(?string $date): ?string { return $date; }
function wquery(string $sql,array $parameters): object {
    $GLOBALS['requests'][]=$parameters;
    if (str_starts_with($sql,'ROW_CANDIDATES')) {
        return new class {
            public function fetchAll(): array { return $GLOBALS['candidates']; }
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
$requests=$archiveReads=$unrecognizedSeries=[];
$page=[[$first,'1234567890'],[$third,'1234567890'],[$known,'1234567890']];
$conflicts=diadoc_rate_conflicting_originals($page,[]);
conflict_expect($conflicts===[10=>true,31=>true],
    'Different and unreadable copies outside the page block transfer, same bytes and unrelated invoices do not');
conflict_expect(count($requests)===1 && $archiveReads===[10,11,20,21,31,32],
    'The list has one candidate query and opens only archives of matching active originals');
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

$proof=['number'=>'201','date'=>'2026-12-08','buyer'=>'4025426990','total'=>23731000];
$xml=['digest'=>'xml-one','identity'=>['format'=>'xml','proof'=>$proof]];
$pdf=['digest'=>'pdf-one','identity'=>['format'=>'pdf','proof'=>$proof]];
$differentBuyer=array_replace($pdf,['identity'=>['format'=>'pdf','proof'=>array_replace($proof,['buyer'=>'1234567890'])]]);
$differentTotal=array_replace($pdf,['identity'=>['format'=>'pdf','proof'=>array_replace($proof,['total'=>100])]]);
conflict_expect(diadoc_rate_equivalent_xml([10=>$pdf,11=>$xml])===11,
    'The XML is primary even when the PDF was sent later');
conflict_expect(diadoc_rate_equivalent_xml([10=>$pdf,11=>$xml,12=>$xml])===11,
    'Identical XML files select one stable original');
conflict_expect(diadoc_rate_equivalent_xml([10=>$pdf,11=>$xml,12=>array_replace($xml,['digest'=>'xml-two'])])===null,
    'Distinct XML originals remain a conflict');
conflict_expect(diadoc_rate_equivalent_xml([11=>$xml,10=>$differentBuyer])===null,
    'The PDF from another buyer is not a copy');
conflict_expect(diadoc_rate_equivalent_xml([11=>$xml,10=>$differentTotal])===null,
    'The PDF with a different total is not a copy');
conflict_expect(diadoc_rate_equivalent_xml([11=>$xml,10=>['digest'=>null,'identity'=>null]])===null,
    'An incomplete PDF index is not evidence that the invoices match');

echo "Conflicting originals: page, card, monitor and XML preference checks passed.\n";
