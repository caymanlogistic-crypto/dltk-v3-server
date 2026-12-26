<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTableRowActions.php';

$namedUser='11111111-2222-3333-4444-555555555555';
if (function_exists('diadoc_invoice_workflow_sync')
    || diadoc_incoming_invoice_signer_target(['DIADOC_INCOMING_INVOICE_SIGNER_USER_ID'=>$namedUser])!==['TargetUserId'=>$namedUser]) {
    throw new RuntimeException('The invoice catalog and notices must resolve the named signer without loading the synchronization worker');
}

$folder=sys_get_temp_dir().'/dltk-workflow-'.bin2hex(random_bytes(6));
if (!mkdir($folder,0700)) throw new RuntimeException('Cannot create workflow test directory');
$config=$folder.'/runtime.ini';
$box=str_repeat('a',32);
$message=str_repeat('b',32);
$invoiceId=str_repeat('c',32);
$registerId=str_repeat('d',32);
$signatureId=str_repeat('e',32);
$historicalDocument=['box_id'=>$box,'message_id'=>$message,'entity_id'=>$invoiceId,'document_type'=>'Nonformalized'];
$remoteDocument=diadoc_invoice_workflow_remote_document($historicalDocument);
$historicalPayload=['documents'=>[$historicalDocument],'accountingTarget'=>['TargetUserId'=>$namedUser]];
$historicalOperation=['operation'=>'prepare','state'=>'failed','result'=>wjson([
    ['outcome'=>'requested','evidence'=>['matchedDocument'=>$remoteDocument]],
])];
$saved=diadoc_incoming_invoice_saved_preparation($historicalOperation,$historicalPayload);
if (function_exists('diadoc_invoice_workflow_sync') || array_values($saved['documents']??[])!==[$historicalDocument]
    || !str_contains(diadoc_invoice_workflow_document_url($remoteDocument),'documentId='.$remoteDocument['entityId'])) {
    throw new RuntimeException('An incoming invoice card can resolve its previous Diadoc request without loading the synchronization worker');
}
$paths=$currencyMarkers=[];
try {
    file_put_contents($config,"[workspace]\nAPP_URL=\"http://127.0.0.1:53271\"\nWS_URL=\"ws://127.0.0.1:53272\"\n"
        ."DB_NAME=\"workflow_test\"\nDB_USER=\"workflow_test\"\nDB_PASSWORD=\"\"\nPRIVATE_DIR=\""
        .str_replace('\\','/',$folder)."\"\n");
    putenv('DLTK_CONFIG_FILE='.$config);
    $writeArchive=static function(string $digit,string $registerContent,bool $signed) use (
        $box,$message,$invoiceId,$registerId,$signatureId,&$paths
    ): array {
        $version=str_repeat($digit,64);
        $path=diadoc_archive_path($box,$message,$version);
        if (!is_dir(dirname($path))) mkdir(dirname($path),0700,true);
        $paths[]=$path;
        $source=[
            ['EntityId'=>$invoiceId,'EntityType'=>'Attachment'],
            ['EntityId'=>$registerId,'EntityType'=>'Attachment','ParentEntityId'=>$invoiceId],
        ];
        if ($signed) $source[]=['EntityId'=>$signatureId,'EntityType'=>'Signature','ParentEntityId'=>$invoiceId];
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::CREATE)!==true) throw new RuntimeException('Cannot create test ZIP');
        $zip->addFromString('diadoc-message.json',wjson(['Entities'=>$source]));
        $zip->addFromString('001-invoice.pdf','%PDF-original invoice');
        $zip->addFromString('002-register.xlsx',$registerContent);
        if ($signed) $zip->addFromString('003-signature.sig','test signature');
        if (!$zip->close()) throw new RuntimeException('Cannot save test ZIP');
        return ['box_id'=>$box,'message_id'=>$message,'entity_id'=>$invoiceId,'archive_version'=>$version,
            'content_entities'=>[$invoiceId,$registerId]];
    };
    $unsigned=$writeArchive('1','original register',false);
    $signed=$writeArchive('2','original register',true);
    $replaced=$writeArchive('3','replaced register',true);
    $currencyMarkers[]=diadoc_rate_currency_marker_path($unsigned);
    if (diadoc_rate_cached_currency($unsigned)!==null
        || diadoc_rate_cached_currency($unsigned+['document_metadata'=>'{"Currency":"USD"}'])!==false
        || !diadoc_rate_store_currency_marker($unsigned,true)
        || diadoc_rate_cached_currency($unsigned)!==true
        || diadoc_rate_cached_currency($signed)!==null
        || !diadoc_rate_store_currency_marker($unsigned,false)
        || diadoc_rate_cached_currency($unsigned)!==false
        || !diadoc_rate_store_currency_marker($unsigned,null)
        || diadoc_rate_cached_currency($unsigned)!==null) {
        throw new RuntimeException('List currency evidence must use only the current archive marker or explicit foreign currency');
    }
    $original=diadoc_invoice_workflow_content_hash($unsigned);
    if ($original===null || $original!==diadoc_invoice_workflow_content_hash($signed)) {
        throw new RuntimeException('A signature must preserve the identity of the source invoice and register');
    }
    if ($original===diadoc_invoice_workflow_content_hash($replaced)) {
        throw new RuntimeException('A changed register must invalidate the source package');
    }
    $actId=str_repeat('1',32);
    $updId=str_repeat('2',32);
    $unrelatedId=str_repeat('3',32);
    $partner=str_repeat('4',32);
    $exactLink=['MessageId'=>$message,'EntityId'=>$updId];
    $forwardLinks=diadoc_invoice_support_document_links(['LinkedDocumentIds'=>[
        $exactLink,$exactLink,['EntityId'=>$updId],['BoxId'=>str_repeat('f',32),'EntityId'=>$actId]+$exactLink,
    ]],$box);
    if ($forwardLinks!==[$message.'/'.$updId=>[$message,$updId]]) {
        throw new RuntimeException('An explicit reference must keep its exact pair and exclude loose or foreign links.');
    }
    $target=static fn(string $id): array=>['EntityId'=>$id,'MessageId'=>$message];
    $entity=static fn(string $id,string $type,array $links=[]): array=>['EntityId'=>$id,'EntityType'=>'Attachment',
        'AttachmentType'=>$type,'DocumentInfo'=>['DocumentDirection'=>'Inbound']+$links];
    $manifestPath=$folder.'/manifest-only.zip';
    $paths[]=$manifestPath;
    $zip=new ZipArchive();
    if ($zip->open($manifestPath,ZipArchive::CREATE)!==true) throw new RuntimeException('Cannot create source manifest');
    $zip->addFromString('diadoc-message.json',wjson(['MessageId'=>$message,'ToBoxId'=>$box,'FromBoxId'=>$partner,'Entities'=>[
        $entity($invoiceId,'ProformaInvoice',['SubordinateDocumentIds'=>[$target($actId),$target($updId)]]),
        $entity($actId,'XmlAcceptanceCertificate',['InitialDocumentIds'=>[$target($invoiceId)]]),
        ['FileName'=>'УПД (статус 2) №1.pdf']+$entity($updId,'Nonformalized',
            ['LinkedDocumentIds'=>[$target($invoiceId)]]),
        $entity($unrelatedId,'UniversalTransferDocument'),
    ]]));
    $zip->close();
    $zip->open($manifestPath);
    $expected=[];
    $readable=diadoc_invoice_support_candidates($unsigned+['partner'=>$partner],$zip,$expected);
    $zip->close();
    $act=['entity_id'=>$actId]+$unsigned;
    $upd=['entity_id'=>$updId]+$unsigned;
    if ($readable || $expected!==[diadoc_incoming_invoice_transport_key($act)=>'act',diadoc_incoming_invoice_transport_key($upd)=>'upd']) {
        throw new RuntimeException('Known closing originals survive metadata extraction without readable archive members; unlinked ones do not');
    }
    $closings=[['kind'=>'act'],['kind'=>'upd']];
    foreach (['act'=>$upd,'upd'=>$act] as $missing=>$present) {
        $reason=diadoc_incoming_invoice_signature_package_reason($expected,$closings,[$present],'current',false,null);
        if (!is_string($reason) || !str_contains($reason,$missing==='act' ? 'акт' : 'УПД')) {
            throw new RuntimeException('Either known missing original must block signature dispatch');
        }
    }
    $ambiguous=[diadoc_incoming_invoice_transport_key($upd)=>'unknown']+$expected;
    if (diadoc_incoming_invoice_signature_package_reason($ambiguous,$closings,[$act,$upd],'current',false,null)===null
        || diadoc_incoming_invoice_signature_package_reason($expected,$closings,[$act,$upd],'current',false,null)!==null
        || diadoc_incoming_invoice_signature_package_reason($expected,$closings,[$act,$upd],'current',true,null)===null
        || diadoc_incoming_invoice_signature_package_reason($expected,$closings,[$act,$upd],'unavailable',false,null)===null
        || diadoc_incoming_invoice_prepare_transport_covers([$act,$upd],[$act])
        || !diadoc_incoming_invoice_prepare_transport_covers([$act,$upd],[$act,$upd])) {
        throw new RuntimeException('Recovery requires all expected originals and refresh must fill the old partial queue');
    }
    $registerA=diadoc_incoming_invoice_transport_key(['entity_id'=>$registerId]+$unsigned);
    $registerB=diadoc_incoming_invoice_transport_key(['entity_id'=>$signatureId]+$unsigned);
    if (diadoc_incoming_invoice_signature_package_reason($expected+[$registerA=>'register',$registerB=>'register'],
        $closings,[$act,$upd],'current',true,$registerA)===null
        || diadoc_incoming_invoice_prepare_transport_covers([$act,$upd],[$act,$upd,$unsigned])) {
        throw new RuntimeException('An unrelated register must not fill a required registry slot or add the source invoice to signature dispatch');
    }
    $register=['entity_id'=>$registerId,'equivalent_register_entities'=>[$signatureId]]+$unsigned;
    $registers=[$registerA=>'register',$registerB=>'register'];
    $reviewed=['entity_id'=>$registerId,'unselected_register_entities'=>[$signatureId]]+$unsigned;
    $allOriginals=$expected+$registers;
    $manual=diadoc_incoming_invoice_equivalent_registers($allOriginals,['employee_choice'=>true]+$reviewed);
    $active=diadoc_incoming_invoice_equivalent_registers($allOriginals,['cancelled_register_entities'=>[$signatureId]]+$reviewed);
    if ($manual!==$expected+[$registerA=>'register'] || $active!==$manual
        || diadoc_incoming_invoice_equivalent_registers($allOriginals,$reviewed)!==$allOriginals
        || diadoc_incoming_invoice_equivalent_registers([$registerB=>'upd'],['employee_choice'=>true]+$reviewed)!==[$registerB=>'upd']
        || diadoc_incoming_invoice_signature_package_reason($manual,$closings,[$act,$upd],'current',true,null)===null
        || diadoc_incoming_invoice_signature_package_reason($manual,$closings,[$act,$upd],'current',true,$registerA)!==null) {
        throw new RuntimeException('Only a confirmed choice or a revoked alternative removes the second register requirement');
    }
    $equivalent=diadoc_incoming_invoice_equivalent_registers($expected+$registers,$register);
    if ($equivalent!==$expected+[$registerA=>'register']
        || diadoc_incoming_invoice_signature_package_reason($equivalent,$closings,[$act,$upd],'current',true,$registerA)!==null
        || diadoc_incoming_invoice_signature_package_reason($equivalent,$closings,[$act,$upd],'current',true,null)===null
        || diadoc_incoming_invoice_equivalent_registers([$registerB=>'unknown'],$register)!==[$registerB=>'unknown']) {
        throw new RuntimeException('A proved equivalent copy only satisfies its own register slot when the selected original is available');
    }
    $manifestRow=['approved_at'=>'2026-12-19 10:00:00.000000','approved_revision'=>str_repeat('a',64)];
    $manifestDocs=[['kind'=>'invoice','identity'=>'bill-a'],['kind'=>'upd','identity'=>'upd-a']];
    $oldManifest=diadoc_incoming_invoice_manifest_from_documents($manifestRow,false,$manifestDocs);
    $lateManifest=diadoc_incoming_invoice_manifest_from_documents($manifestRow,false,[...$manifestDocs,['kind'=>'act','identity'=>'act-a']]);
    if (diadoc_incoming_invoice_manifest_matches($oldManifest,$lateManifest)
        || diadoc_incoming_invoice_manifest_matches($oldManifest,array_replace($oldManifest,['approvalRevision'=>str_repeat('b',64)]))
        || diadoc_incoming_invoice_display_state(['state'=>'accepted','decision_package'=>wjson(['waitReason'=>'Ожидается акт'])])!=='waiting_support'
        || diadoc_incoming_invoice_display_state(['state'=>'accepted','decision_package'=>wjson(['waitReason'=>null])])!=='accepted') {
        throw new RuntimeException('A late required original blocks the old accounting snapshot and exposes waiting even after old signature confirmation');
    }
    $review=['state'=>'review','lines'=>[['key'=>'idle','supplement'=>'idle','issue'=>'Нет суммы простоя в рейсе','old'=>false]]];
    $readyLine=['trip'=>8,'baseMinor'=>2040,'issue'=>null];
    $matched=['state'=>'matched','hasDifference'=>false,'lines'=>[$readyLine]];
    $different=['state'=>'different','hasDifference'=>true,'lines'=>[$readyLine]];
    $unmatched=array_replace($different,['lines'=>[array_replace($readyLine,['issue'=>'Нет ставки для сверки'])]]);
    if (diadoc_incoming_invoice_review_actions($matched,'review',true,true,false)!==[['approve','escalate'],null]
        || diadoc_incoming_invoice_review_actions($matched,'senior_review',true,true,false)!==[[],null]
        || diadoc_incoming_invoice_review_actions($matched,'senior_review',true,false,true)!==[['approve'],null]
        || diadoc_incoming_invoice_review_actions($different,'review',true,true,false)[0]!==['escalate']
        || diadoc_incoming_invoice_review_actions($different,'senior_review',true,false,true)!==[['approve'],null]
        || diadoc_incoming_invoice_review_actions($unmatched,'senior_review',true,true,true)!==[[],'Нет ставки для сверки']
        || diadoc_incoming_invoice_review_actions($different,'review',false,true,true)[0]!==[]) {
        throw new RuntimeException('Incoming invoice review routes complete differences to senior staff and blocks incomplete evidence');
    }
    $missingProof='Не подтверждены все строки исходного счёта или реестра.';
    $totalsOnly=array_replace($unmatched,['registryTripTotals'=>[['trip'=>8,'totalOnly'=>true]],
        'lines'=>[array_replace($readyLine,['issue'=>'Не определено поле ЛК для услуги'])]]);
    $needsBreakdown='Укажите разбивку услуг в реестре по рейсам нового периода.';
    if (diadoc_invoice_approval_blocked_review($matched,false,null)!==$missingProof
        || diadoc_invoice_approval_blocked_review($totalsOnly,false,null)!==$needsBreakdown
        || diadoc_invoice_approval_blocked_review($different,true,null)!==null
        || diadoc_invoice_approval_blocked_review(['state'=>'posted'],false,null)!==null
        || diadoc_invoice_approval_blocked_review($matched,false,['state'=>'waiting_support','last_action'=>'approve'])!==null
        || diadoc_invoice_approval_blocked_review($totalsOnly,false,['state'=>'senior_review','approved_at'=>'2026-12-19'])!==null
        || !str_contains(diadoc_incoming_invoice_hub_review_status($missingProof)['nextStep'],$missingProof)) {
        throw new RuntimeException('Only a blocked invoice without a saved decision can return for hub review');
    }
    $returned=['recall_generation'=>'"revision"','approved_at'=>null,'revoked'=>false,'review_revoked'=>false];
    if (!diadoc_invoice_recalled_for_review($returned)
        || diadoc_invoice_recalled_for_review(array_replace($returned,['approved_at'=>'2026-12-19']))
        || diadoc_invoice_recalled_for_review(array_replace($returned,['revoked'=>true]))
        || diadoc_invoice_recalled_for_review(array_replace($returned,['recall_generation'=>null]))
        || (diadoc_invoice_recalled_review_status($matched,false)['nextStep']??null)!==$missingProof.' Сверьте строки по оригиналу.'
        || (diadoc_invoice_recalled_review_status($matched,false,true)['nextStep']??null)!=='Откройте карточку, чтобы проверить оригинал счёта.'
        || (diadoc_invoice_recalled_review_status($totalsOnly,false)['nextStep']??null)!==$needsBreakdown
        || diadoc_invoice_recalled_review_status($matched,true)!==null
        || diadoc_invoice_recalled_review_status($matched+['messages'=>[DIADOC_RATE_CONFLICTING_ORIGINAL]],false)!==null) {
        throw new RuntimeException('The recalled hub row exposes the current evidence gap until resolved, with conflict taking priority');
    }
    $failedApproval=['state'=>'operation_failed','last_action'=>'approve','decided_by'=>8,'decided_at'=>'2026-12-19','approved_at'=>'2026-12-19'];
    if (!diadoc_incoming_invoice_agreed_before_signature_failure($failedApproval)
        || !diadoc_incoming_invoice_agreed_before_signature_failure(array_replace($failedApproval,
            ['approved_at'=>null,'decision_package'=>wjson(['waitingForClosingAtDecision'=>false])]))
        || diadoc_incoming_invoice_agreed_before_signature_failure(array_replace($failedApproval,['last_action'=>'revoke']))
        || diadoc_incoming_invoice_agreed_before_signature_failure(array_replace($failedApproval,['approved_at'=>null]))
        || diadoc_incoming_invoice_agreed_before_signature_failure(array_replace($failedApproval,['approved_at'=>null,'decision_package'=>'null']))
        || diadoc_incoming_invoice_agreed_before_signature_failure(array_replace($failedApproval,['approved_at'=>null,'decision_package'=>'{}']))) {
        throw new RuntimeException('Only a confirmed employee decision is retained as agreed after a signature failure');
    }
    if (diadoc_invoice_workflow_block_reason($review,[$unsigned])===null
        || diadoc_invoice_workflow_block_reason($review,[$unsigned],true)!==null
        || diadoc_invoice_workflow_block_reason($review,[],true)===null
        || diadoc_invoice_workflow_block_reason($review+['registryTripTotals'=>[['needsBreakdown'=>true]]],[$unsigned],true)===null
        || !diadoc_invoice_workflow_carrier_supplements_identified($review['lines'])
        || diadoc_invoice_workflow_carrier_supplements_identified([['key'=>'idle']])
        || diadoc_invoice_workflow_carrier_supplements_identified([['key'=>'idle','supplement'=>'combined']])
        || diadoc_invoice_workflow_carrier_supplements_identified([['key'=>'idle','supplement'=>'unallocated']])) {
        throw new RuntimeException('Senior approval from the original still requires the source package and identified charges');
    }
    $item=['id'=>1,'sellerInn'=>'7712345678'];
    $comparison=['lines'=>[['trip'=>9,'incomingMinor'=>500,'baseMinor'=>400,'differenceMinor'=>100]]];
    $rates=[9=>['record'=>['id'=>90,'archived'=>0,'updated_at'=>'2026-12-15 12:00:00',
        'values_json'=>wjson(['H'=>'TSTU1234567'])]]];
    $snapshot=diadoc_invoice_workflow_snapshot($item,$comparison,$rates);
    if ($snapshot['lines'][0]['recordId']!==90 || ($snapshot['lines'][0]['container']??null)!=='TSTU1234567') {
        throw new RuntimeException('The report must receive the container from the pinned trip in the invoice snapshot');
    }
    $legacy=$snapshot;
    unset($legacy['lines'][0]['container']);
    $row=['id'=>1,'approved_at'=>'2026-12-15 12:00:00','approved_revision'=>str_repeat('f',64)];
    $record=['state'=>'accepted','comparison'=>wjson($legacy),
        'comparison_revision'=>diadoc_invoice_workflow_comparison_revision($row,$rates)];
    if (!diadoc_invoice_workflow_can_post($record,$row,$item,$comparison,$rates)) {
        throw new RuntimeException('Adding the display value must not invalidate previously accepted snapshots');
    }
    $record['comparison']=wjson($snapshot);
    $rates[9]['record']['updated_at']='2026-12-16 12:00:00';
    $rates[9]['record']['values_json']=wjson(['H'=>'TSTU1234567','G'=>'08:00']);
    if (!diadoc_invoice_workflow_can_post($record,$row,$item,$comparison,$rates)) {
        throw new RuntimeException('Unchanged financial evidence must still be usable after the trip row was edited');
    }
    $changed=$comparison;
    $changed['lines'][0]['baseMinor']=450;
    if (diadoc_invoice_workflow_can_post($record,$row,$item,$changed,$rates)) {
        throw new RuntimeException('Editing the trip amount must require a new check before posting');
    }
    $rates[9]['record']['values_json']=wjson(['H'=>'ABCU1234567']);
    if (diadoc_invoice_workflow_can_post($record,$row,$item,$comparison,$rates)) {
        throw new RuntimeException('Replacing the container must require a new check before posting');
    }
    echo "Invoice workflow package identity: unsigned, signed and replaced register passed.\n";
} finally {
    foreach ($currencyMarkers as $marker) if (is_file($marker)) unlink($marker);
    if ($currencyMarkers && is_dir(dirname($currencyMarkers[0]))) rmdir(dirname($currencyMarkers[0]));
    foreach ($paths as $path) unlink($path);
    if ($paths) {
        $leaf=dirname($paths[0]);
        rmdir($leaf);
        rmdir(dirname($leaf));
        rmdir(dirname($leaf,2));
    }
    unlink($config);
    rmdir($folder);
}
