<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTransportStatusSync.php';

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

echo "Transport status normalization and matching passed.\n";
