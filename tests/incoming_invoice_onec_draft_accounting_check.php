<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceOnecDraftAccounting.php';

function draft_check(bool $pass,string $label): void {
    if (!$pass) throw new RuntimeException($label);
}

$ref='10000000-0000-4000-8000-000000000001';
$invoiceRef='10000000-0000-4000-8000-000000000002';
$lineKey='10000000-0000-4000-8000-000000000003';
$oldPayload=[
    'ВидОперации'=>'Услуги','СчетНаОплатуПоставщика_Key'=>$invoiceRef,
    'ДатаВходящегоДокумента'=>'2026-12-19T00:00:00','НомерВходящегоДокумента'=>'QA-1',
    'СуммаДокумента'=>30000,'ЭтоУниверсальныйДокумент'=>true,
    'СпособЗачетаАвансов'=>'Автоматически',
    'Услуги'=>[['LineNumber'=>'1','Номенклатура_Key'=>$lineKey,'Сумма'=>30000,
        'СуммаНДС'=>0,'СтавкаНДС'=>'БезНДС','Субконто1_Type'=>'StandardODATA.Catalog_СтатьиЗатрат']],
];
$current=$oldPayload+['Ref_Key'=>$ref,'Posted'=>false,'DeletionMark'=>false,'DataVersion'=>'AQAAAA==',
    'Комментарий'=>'','Товары'=>[],'СчетУчетаРасчетовСКомиссионером_Key'=>$lineKey];
$current['Услуги'][0]+=['ИдентификаторСтроки'=>$lineKey,'Субконто2_Type'=>'StandardODATA.Undefined'];
$profile=array_replace($oldPayload,['СпособЗачетаАвансов'=>'НеЗачитывать','Комментарий'=>'QA-1 · Согласованный УПД']);
$profile['Услуги'][0]['Субконто1_Type']='StandardODATA.Catalog_НоменклатурныеГруппы';
$profile['Услуги'][0]['Субконто2_Type']='StandardODATA.Catalog_СтатьиЗатрат';
$fingerprint=incoming_invoice_onec_draft_fingerprint($current);
$patch=incoming_invoice_onec_draft_accounting_patch($current,$oldPayload,$profile,$ref,$invoiceRef,$fingerprint);
draft_check(array_keys($patch)===['СпособЗачетаАвансов','Комментарий','Услуги'],'Only explicitly allowed fields can change');
draft_check($patch['Услуги'][0]['ИдентификаторСтроки']===$lineKey && $patch['Услуги'][0]['Сумма']===30000
    && $patch['Услуги'][0]['СуммаНДС']===0,'The tabular part preserves the full line');
$after=array_replace($current,$patch,['DataVersion'=>'AgAAAA==']);
draft_check(incoming_invoice_onec_draft_accounting_matches($current,$patch,$after),'Exact re-read confirms full expected shape');
draft_check(incoming_invoice_onec_draft_accounting_patch($after,$oldPayload,$profile,$ref,$invoiceRef,
    incoming_invoice_onec_draft_fingerprint($after))===[],'Already updated operations are a no-op');

foreach ([
    [array_replace($current,['Posted'=>true]),$profile,'onec_draft_identity'],
    [array_replace($current,['Комментарий'=>'Someone edited the draft']),$profile,'onec_draft_preimage'],
    [$current,array_replace($profile,['СуммаДокумента'=>29999]),'onec_draft_immutable'],
] as [$candidate,$changed,$reason]) {
    try {
        incoming_invoice_onec_draft_accounting_patch($candidate,$oldPayload,$changed,$ref,$invoiceRef,$fingerprint);
        throw new LogicException('Expected draft guard');
    } catch (IncomingInvoiceOnecReview $error) {
        draft_check($error->getMessage()===$reason,'Specific blocked state: '.$reason);
    }
}
$changed=$profile;
$changed['Услуги'][0]['СтавкаНДС']='НДС20';
try {
    incoming_invoice_onec_draft_accounting_patch($current,$oldPayload,$changed,$ref,$invoiceRef,$fingerprint);
    throw new LogicException('Expected immutable line guard');
} catch (IncomingInvoiceOnecReview $error) {
    draft_check($error->getMessage()==='onec_draft_immutable','No change of tax on a preserved line');
}
draft_check(!incoming_invoice_onec_draft_accounting_matches($current,$patch,array_replace($after,['Number'=>'other'])),
    'Unexpected side effects block subsequent posting');
$sendCount=0;
$readCount=0;
$proof=incoming_invoice_onec_draft_accounting_apply($current,$patch,
    static function(array $values,string $version) use (&$sendCount): never {
        $sendCount++;
        draft_check($version==='AQAAAA==' && isset($values['Услуги']),'Guarded optimistic concurrency');
        throw new IntegrationServiceError('unavailable','timeout');
    },
    static function() use (&$readCount,$after): array { $readCount++; return $after; }
);
draft_check($proof['confirmed'] && !$proof['writeAccepted'] && $proof['patchHttp']===null && $sendCount===1 && $readCount===1,
    'A lost response uses a single exact re-read and cannot advance to posting');
foreach ([204,403,412] as $http) {
    $proof=incoming_invoice_onec_draft_accounting_apply($current,$patch,static fn()=>$http,static fn()=>$after);
    draft_check($proof['confirmed'] && $proof['writeAccepted']===($http===204),
        'The identical GET cannot replace an explicit acceptance of PATCH');
}
$configured=['receipt'=>['lines'=>'Услуги','defaults'=>['СуммаВключаетНДС'=>false]],'supplierInvoice'=>[],
    'receiptAccountingProfiles'=>[['organizationRef'=>$ref,'currencyRef'=>$invoiceRef,'serviceProductRef'=>$lineKey,
        'defaults'=>['СпособЗачетаАвансов'=>'НеЗачитывать'],'commentPrefix'=>'ЛК',
        'lineDefaults'=>['ПодразделениеЗатрат_Key'=>$ref]]]];
$scope=['organization'=>$ref,'currency'=>$invoiceRef];
$document=['kind'=>'upd','number'=>'QA-1','date'=>'2026-12-19'];
$scopedLines=[['product'=>$lineKey]];
$scopedMap=incoming_invoice_onec_demo_operation_map($configured,'receipt',$scope,$scopedLines,$document);
draft_check($scopedMap['defaults']===['СуммаВключаетНДС'=>false,'СпособЗачетаАвансов'=>'НеЗачитывать',
    'Комментарий'=>'ЛК · УПД №QA-1 от 2026-12-19']
    && $scopedMap['lineDefaults']===['ПодразделениеЗатрат_Key'=>$ref],'Explicit receipt service profile');
draft_check(incoming_invoice_onec_demo_operation_map($configured,'supplierInvoice',$scope,$scopedLines,$document)===[],
    'A supplier invoice ignores a receipt-only profile');
$configured['receiptAccountingProfiles'][0]['invoiceCommentPrefix']='ЛК';
$invoiceMap=incoming_invoice_onec_demo_operation_map($configured,'supplierInvoice',$scope,$scopedLines,$document);
draft_check($invoiceMap===['createComment'=>'ЛК · Счёт №QA-1 от 2026-12-19'],
    'A new supplier invoice can have a comment derived only from its own original');
draft_check(incoming_invoice_onec_demo_operation_map($configured,'receipt',$scope,[['product'=>$ref]],$document)===$configured['receipt'],
    'An unrelated service keeps its own mapping');
try {
    incoming_invoice_onec_demo_operation_map($configured,'receipt',$scope,[...$scopedLines,['product'=>$ref]],$document);
    throw new LogicException('Expected receipt accounting scope guard');
} catch (IncomingInvoiceOnecReview $error) {
    draft_check($error->getMessage()==='onec_receipt_accounting_scope','One selected profile cannot overwrite another service');
}
$readOnly=incoming_invoice_onec_demo_transport([],[],readOnly:true);
foreach (['create','post'] as $action) {
    try {
        $readOnly($action,[]);
        throw new LogicException('A read-only reconciliation cannot call this action');
    } catch (IncomingInvoiceOnecIncompletePackage $error) {
        draft_check($error->getMessage()==='onec_external_post_pending','An outstanding external action remains pending');
    }
}
echo "incoming_invoice_onec_draft_accounting_check ok\n";
