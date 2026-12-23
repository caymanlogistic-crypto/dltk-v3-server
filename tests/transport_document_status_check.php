<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTransportStatusSync.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEzzReplacement.php';

function transport_status_check(bool $passed,string $message): void {
    if (!$passed) throw new RuntimeException($message);
}

$issue=[
    'Timestamp'=>['Ticks'=>639018720000000000],
    'DocumentId'=>['MessageId'=>'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa','EntityId'=>'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb'],
    'Document'=>[
        'DocumentInfo'=>['FullVersion'=>['TypeNamedId'=>'LogisticsOrderRequest'],'DocumentDirection'=>'Outbound',
            'MessageType'=>'Letter','Metadata'=>[['Key'=>'DocumentNumber','Value'=>'ZZZU1234567_00001'],
                ['Key'=>'DocumentDate','Value'=>'2026-12-22T00:00:00Z']]],
        'Docflow'=>['RecipientResponse'=>['ResponseStatus'=>'WithRecipientSignature']],
    ],
];
$state=transport_status_ezz_state($issue);
transport_status_check($state['state']==='accepted' && $state['container']==='ZZZU1234567'
    && $state['day']==='2026-12-22','Read a real EZZ status, container and date from the Docflow response shape.');
foreach (['RecipientSignatureRequestRejected'=>'rejected','WithRecipientPartiallySignature'=>'accepted_partial',
    'InvalidRecipientSignature'=>'signature_error'] as $provider=>$expected) {
    $event=$issue;
    $event['Document']['Docflow']['RecipientResponse']['ResponseStatus']=$provider;
    transport_status_check(transport_status_ezz_state($event)['state']===$expected,'Map distinct recipient states.');
}
$event=$issue;
$event['Document']['Docflow']['Revocation']['RevocationStatus']='RevocationAccepted';
transport_status_check(transport_status_ezz_state($event)['state']==='annulled','Revocation takes priority over a signature.');
$event=$issue;
$event['Document']['DocumentInfo']['MessageType']='Draft';
transport_status_check(transport_status_ezz_state($event)['state']==='draft','Recognize an external draft.');
$event['Document']['DocumentInfo']['DraftInfo']['IsRecycled']=true;
transport_status_check(transport_status_ezz_state($event)['state']==='removed','Do not count a recycled draft as open.');
$event['Document']['DocumentInfo']['DraftInfo']=['IsRecycled'=>false,'TransformedToLetterIds'=>['letter']];
transport_status_check(transport_status_ezz_state($event)['state']==='removed','A draft converted to a letter is closed.');
$event=$issue;
$event['Document']['Docflow']['OuterDocflowEntities']=[['DocflowNamedId'=>'KlMt','StatusEntities'=>[
    ['Status'=>['NamedId'=>'4000211050','Type'=>'Success']],
]]];
transport_status_check(!$state['replyConfirmed'] && transport_status_ezz_state($event)['replyConfirmed'],
    'Distinguish a signature from a T2 accepted by GIS EPD.');
$event['Document']['DocumentInfo']['DocumentDirection']='Inbound';
transport_status_check(transport_status_ezz_state($event)===null,'Only our outgoing EZZ belongs to the preparation column.');

$c='ZZZU1234567';
$doc=['container_number'=>$c,'document_day'=>'2026-12-22','document_number'=>$c.'_00001','state'=>'accepted',
    'box_id'=>str_repeat('c',32),'message_id'=>str_repeat('a',32),'observed_at'=>'2026-12-22 07:10:00'];
$draft=array_replace($doc,['state'=>'draft','message_id'=>str_repeat('d',32)]);
$trips=[$c=>[['id'=>656,'day'=>'2026-12-29','archived'=>false]]];
transport_status_check(transport_status_ezz_matches([$draft,$doc],$trips)[656]['status']==='accepted',
    'An issued EZZ takes priority over a parallel draft within seven days.');
transport_status_check(transport_status_ezz_matches([$draft],$trips)[656]['status']==='draft',
    'A unique draft alone is displayed.');
transport_status_check(transport_status_ezz_matches([$doc,array_replace($doc,['state'=>'annulled'])],$trips)[656]['status']==='accepted',
    'An annulled predecessor does not block a unique issued EZZ.');
transport_status_check(transport_status_ezz_matches([$doc,$doc],$trips)[656]['status']==='needs_review',
    'Ambiguous documents are never attached automatically.');
$trips[$c][]=['id'=>657,'day'=>'2026-12-15','archived'=>false];
transport_status_check(transport_status_ezz_matches([$doc],$trips)[656]['status']==='needs_review',
    'Reject a single document that fits two trips, even when the trips are fourteen days apart.');
$trips[$c][0]['day']='2026-12-30';
transport_status_check(!isset(transport_status_ezz_matches([$doc],$trips)[656]),'Reject a date beyond seven days.');
transport_status_check(transport_status_ezz_container('prefix '.$c.'-00001')===$c
    && transport_status_ezz_container($c.' / TEST7654321')===null,'Match only one full container inside the document number.');

$planned=['inn'=>'1111111111','carrierId'=>11,
    'dispatch'=>workspace_ezz_dispatch('Иванов Иван Иванович','А111АА77','АА111177')];
$signed=['assignment'=>['inn'=>'1111111111','dispatch'=>workspace_ezz_dispatch('иванов  иван иванович',
    'A 111 AA 77','AA 1111 77')],'status'=>'accepted','number'=>'MATCH'];
$previous=['assignment'=>['inn'=>'2222222222','dispatch'=>$planned['dispatch']],'status'=>'accepted','number'=>'OLD'];
$verifiedTrip=['documentId'=>17,'xmlDigest'=>str_repeat('a',64),'status'=>'accepted','carrierId'=>11,
    'shipmentDate'=>'2026-12-29','container'=>$c];
$archiveCandidate=$signed+['documentId'=>17,'shipmentDate'=>'2026-12-29','container'=>$c];
$archiveCandidate['assignment']['titleXmlDigest']=$verifiedTrip['xmlDigest'];
$archiveDuplicate=array_replace($archiveCandidate,['documentId'=>18]);
transport_status_check(workspace_ezz_verified_archive_match($planned,$verifiedTrip,[$archiveDuplicate,$archiveCandidate])===$archiveCandidate,
    'Select the saved historical title across two signed candidates only with matching integrity and assignment.');
foreach (['xmlDigest'=>str_repeat('b',64),'shipmentDate'=>'2026-12-30','container'=>'OTHER','carrierId'=>12] as $key=>$different) {
    transport_status_check(workspace_ezz_verified_archive_match($planned,array_replace($verifiedTrip,[$key=>$different]),[$archiveCandidate])===null,
        'Historical selection requires an unchanged '.$key.'.');
}
transport_status_check(workspace_ezz_verified_archive_match($planned,$verifiedTrip,[array_replace($archiveCandidate,['status'=>'annulled'])])===null,
    'A saved archival reference does not restore an annulled document.');
$bound=$signed+['issuedDispatch'=>$planned['dispatch']];
$newTractor=$planned;
$newTractor['dispatch']['tractor']='B222BB77';
transport_status_check(workspace_ezz_replacement_changed([],$newTractor,$bound),
    'A saved issue snapshot proves a local tractor replacement without an audit entry.');
$differentReply=$bound;
$differentReply['assignment']['dispatch']['tractor']='B222BB77';
transport_status_check(!workspace_ezz_replacement_changed([],$planned,$differentReply),
    'A different tractor in signed T2 does not turn an unchanged issue snapshot into a replacement.');
$unknown=['assignment'=>['inn'=>'1111111111','dispatch'=>null],'status'=>'sent','number'=>'UNCONFIRMED'];
transport_status_check(workspace_ezz_assignment_resolve($planned,['match'=>$signed,'old'=>$previous])['current']['number']==='MATCH',
    'Prefer the confirmed driver and vehicle for the current carrier over a previously attached document.');
foreach (['driver'=>'другой водитель','tractor'=>'A123BC77','trailer'=>'AB678977'] as $field=>$value) {
    $changed=$planned;
    $changed['dispatch'][$field]=$value;
    transport_status_check(count(workspace_ezz_assignment_resolve($changed,['match'=>$signed,'old'=>$previous])['replacement'])===2,
        'A changed '.$field.' makes the confirmed assignments stale.');
}
transport_status_check(!empty(workspace_ezz_assignment_resolve($planned,['match'=>$signed,'other'=>$signed])['review']),
    'Leave two confirmed documents with the same assignment for review.');
transport_status_check(!empty(workspace_ezz_assignment_resolve($planned,['match'=>$signed,'unknown'=>$unknown])['review']),
    'An issued document with uncertain assignment still blocks automatic selection or replacement.');
$direct=$signed+['own'=>true];
transport_status_check(!empty(workspace_ezz_assignment_resolve($planned,['exact'=>$direct,'other'=>$signed])['current']['own']),
    'Prefer the current own title over a signed archive title with the same assignment.');
transport_status_check(!empty(workspace_ezz_assignment_resolve($planned,['exact'=>$direct,'other'=>$unknown])['current']['own']),
    'A parallel unsigned archive title does not block the confirmed own title.');
transport_status_check(!empty(workspace_ezz_assignment_resolve($planned,['exact'=>$direct+['superseded'=>true],'other'=>$signed])['review']),
    'A superseded own title cannot resolve a conflict between two matching titles.');
transport_status_check(!empty(workspace_ezz_assignment_resolve($planned,['exact'=>$direct+['superseded'=>true],'other'=>$unknown])['review']),
    'A superseded own title cannot resolve an ambiguous archive title.');
$localSent=['assignment'=>$signed['assignment']+['fromTrip'=>true],'status'=>'sent','own'=>true];
transport_status_check(!empty(workspace_ezz_assignment_resolve($planned,['exact'=>$localSent,'other'=>$signed])['review'])
    && !empty(workspace_ezz_assignment_resolve($planned,['exact'=>$localSent,'other'=>$unknown])['review']),
    'An own title without confirmed T2 cannot override a parallel issued title.');
$withoutDriver=$planned;
$withoutDriver['dispatch']['driver']='';
$sent=['assignment'=>['inn'=>$planned['inn'],'dispatch'=>$withoutDriver['dispatch'],'fromTrip'=>true],'status'=>'sent'];
transport_status_check(workspace_ezz_assignment_resolve($withoutDriver,['sent'=>$sent,'old'=>$previous])['current']['status']==='sent',
    'A locally sent replacement is current when the trip still has no assigned driver.');
transport_status_check(count(workspace_ezz_assignment_resolve($planned,['sent'=>$sent,'old'=>$previous])['replacement'])===2,
    'Assigning a driver after sending a local draft changes the saved assignment.');
transport_status_check(!isset(transport_status_ezz_matches([$doc],[$c=>[
    ['id'=>656,'day'=>'2026-12-29'],['id'=>657,'day'=>'2026-12-15'],
]],static fn(array $candidate): array=>$signed['assignment'])[656]['candidates']),
    'Assignment evidence does not override ambiguous container-to-trip linkage.');

$tied=$doc+['entity_id'=>str_repeat('b',32),'archive_version'=>null,'reply_confirmed'=>true];
$key=implode(':',[$tied['box_id'],$tied['message_id'],$tied['entity_id']]);
$shared=[$c=>[['id'=>656,'day'=>'2026-12-29','archived'=>false],['id'=>657,'day'=>'2026-12-29','archived'=>true]]];
$exact=transport_status_ezz_matches([$tied],$shared,links:[$key=>[656=>true]]);
transport_status_check(($exact[656]['status']??null)==='accepted' && !isset($exact[657]),
    'An exact outgoing Diadoc title ID belongs only to its original trip, even when the container and dates match.');
$external=array_replace($tied,['message_id'=>str_repeat('e',32),'document_number'=>$c.'_00002']);
$mixed=transport_status_ezz_matches([$tied,$external],$shared,static fn(array $candidate): array=>$signed['assignment'],[$key=>[656=>true]]);
transport_status_check(count($mixed[656]['candidates'])===2 && $mixed[656]['candidates'][0]['number']===$tied['document_number']
    && $mixed[656]['candidates'][0]['assignment']===$signed['assignment'] && $mixed[656]['candidates'][1]['assignment']===null
    && !isset($mixed[657]['candidates']), 'Keep exact evidence and preserve ambiguous external titles without an assignment.');
$ambiguous=transport_status_ezz_matches([$tied],$shared,links:[$key=>[656=>true,657=>true]]);
transport_status_check(($ambiguous[656]['status']??null)==='needs_review'
    && ($ambiguous[657]['status']??null)==='needs_review','Conflicting exact bindings require review.');

$archivedTitle=$tied+['archive_id'=>17];
$verify=static fn(array $candidate): array=>$archiveCandidate['assignment'];
$repeated=transport_status_ezz_matches([$archivedTitle],$shared,$verify,historical:[656=>$verifiedTrip]);
transport_status_check($repeated[656]['status']==='needs_review' && !isset($repeated[656]['candidates'])
    && $repeated[656]['historicalCandidate']['documentId']===17 && $repeated[657]['status']==='needs_review'
    && !isset($repeated[657]['historicalCandidate']), 'Retain the verified archive title for only its own trip with a repeated container.');
transport_status_check(workspace_ezz_verified_archive_match($planned,$verifiedTrip,[$repeated[656]['historicalCandidate']])
    ===$repeated[656]['historicalCandidate']
    && workspace_ezz_verified_archive_match($newTractor,$verifiedTrip,[$repeated[656]['historicalCandidate']])===null,
    'Verify the current assignment before choosing the retained title.');
foreach ([
    'map not unique'=>[$archivedTitle,[],[656=>$verifiedTrip,657=>$verifiedTrip]],
    'signature not confirmed'=>[array_replace($archivedTitle,['reply_confirmed'=>false]),[],[656=>$verifiedTrip]],
    'title annulled'=>[array_replace($archivedTitle,['state'=>'annulled']),[],[656=>$verifiedTrip]],
    'different trip day'=>[$archivedTitle,[],[656=>array_replace($verifiedTrip,['shipmentDate'=>'2026-12-30'])]],
    'different XML digest'=>[$archivedTitle,[],[656=>array_replace($verifiedTrip,['xmlDigest'=>str_repeat('b',64)])]],
    'exact link to another trip'=>[$archivedTitle,[$key=>[657=>true]],[656=>$verifiedTrip]],
    'another exact link on the same trip'=>[$archivedTitle,['another-archive-title'=>[656=>true]],[656=>$verifiedTrip]],
] as $reason=>[$title,$localLinks,$historical]) {
    $conflict=transport_status_ezz_matches([$title],$shared,$verify,$localLinks,$historical);
    transport_status_check(!isset($conflict[656]['historicalCandidate']), 'Verify the historical link before retaining a title: '.$reason.'.');
}

$singleTrip=[$c=>[['id'=>656,'day'=>'2026-12-29','archived'=>false]]];
$changedArchive=array_replace($verifiedTrip,['documentId'=>18]);
$stale=transport_status_ezz_matches([$archivedTitle],$singleTrip,$verify,historical:[656=>$changedArchive],guarded:[656=>17]);
transport_status_check($stale[656]['status']==='needs_review' && $stale[656]['blockedHistoricalArchiveId']===17
    && !isset($stale[656]['candidates'],$stale[656]['historicalCandidate']),
    'Do not accept an obsolete title when the verified map changed and a single trip remains.');
$fresh=transport_status_ezz_matches([array_replace($archivedTitle,['archive_id'=>18])],$singleTrip,$verify,
    historical:[656=>$changedArchive],guarded:[656=>17]);
transport_status_check($fresh[656]['historicalCandidate']['documentId']===18,
    'Revalidate the new verified archive before replacing guarded evidence.');
$sharedArchive=transport_status_ezz_matches([$archivedTitle],$singleTrip,$verify,historical:[656=>$verifiedTrip,657=>$verifiedTrip]);
transport_status_check($sharedArchive[656]['status']==='needs_review' && $sharedArchive[656]['blockedHistoricalArchiveId']===17
    && !isset($sharedArchive[656]['candidates'],$sharedArchive[656]['historicalCandidate']),
    'A shared archive remains disputed even after only one trip remains in the date window.');

echo "Transport status normalization and matching passed.\n";
