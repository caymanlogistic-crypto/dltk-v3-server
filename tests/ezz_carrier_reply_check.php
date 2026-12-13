<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEzzCarrierReply.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEzzDiadoc.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripExpenseVat.php';

function check_ezz_reply(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$title='ON_ZAKZVGO_TRAINING';
$xml=<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Файл ИдФайл="ON_ZAKZVPER_TRAINING">
  <Документ КНД="1110362">
    <ИдИнфГО ИдФайлИнфГО="ON_ZAKZVGO_TRAINING"/>
    <СодИнфПрв СодОпер="1">
      <СвВодит СерВУ="7700" НомВУ="187500">
        <Тлф>+79000001875</Тлф>
        <ФИО Фамилия="Учебный" Имя="Рейс" Отчество="Испытатель"/>
      </СвВодит>
      <СвТС><ТС РегНомер="А187АА77"/><Прицеп РегНомер="АА187577"/></СвТС>
      <РазмПлатРасчет КодОКВ="643" СтТовБезНДС="50000.00" НалСт="20/120" СтТовУчНал="60000.00"/>
    </СодИнфПрв>
  </Документ>
</Файл>
XML;
$reply=workspace_ezz_reply_parse($xml,$title);
check_ezz_reply($reply['state']==='accepted' && $reply['name']==='Учебный Рейс Испытатель','Expected one driver.');
check_ezz_reply($reply['license']==='7700187500' && $reply['phones']===['+79000001875'],'Expected driver identifiers.');
check_ezz_reply(workspace_ezz_driver_license('аб 123456')==='АБ123456'
    && workspace_ezz_driver_license('АБ-123456')!==workspace_ezz_driver_license('ВГ 123456'),
    'Preserve the letters of the driver-license series.');
check_ezz_reply($reply['tractor']==='А187АА77' && $reply['trailer']==='АА187577','Expected vehicle and trailer.');
check_ezz_reply($reply['gross']===6_000_000 && $reply['rate']==='20','Expected inclusive amount and VAT.');
$secondDriver=str_replace('</СвВодит>','</СвВодит><СвВодит><ФИО Фамилия="Тест" Имя="Водитель"/></СвВодит>',$xml);
check_ezz_reply(workspace_ezz_reply_parse($secondDriver,$title)['name']==='','Do not choose one driver from several.');
$inconsistent=str_replace('60000.00','62000.00',$xml);
check_ezz_reply(workspace_ezz_reply_parse($inconsistent,$title)['gross']===null,'Reject inconsistent inclusive VAT.');
foreach (['-50000.00','50000000','50000.005'] as $invalidNet) {
    $invalid=str_replace('50000.00',$invalidNet,$xml);
    check_ezz_reply(workspace_ezz_reply_parse($invalid,$title)['gross']===null,'An invalid supplied net amount blocks the reply.');
}
$noNet=str_replace(' СтТовБезНДС="50000.00"','',$xml);
check_ezz_reply(workspace_ezz_reply_parse($noNet,$title)['gross']===6_000_000,'Net amount can be omitted.');
$refused=str_replace('СодОпер="1"','СодОпер="2" ПричОтк="Учебный отказ"',$xml);
check_ezz_reply(workspace_ezz_reply_parse($refused,$title)===['state'=>'rejected','reason'=>'Учебный отказ'],'Expected refusal.');
try {
    workspace_ezz_reply_parse($xml,'ON_ZAKZVGO_DIFFERENT');
    throw new RuntimeException('An unrelated reply was accepted.');
} catch (ApiError $error) {
    check_ezz_reply($error->publicCode==='ezz_reply_link','Expected an unrelated-title error.');
}

$carrier='a0000000-0000-4000-8000-000000000075';
$sender='b0000000-0000-4000-8000-000000000075';
$message=['Entities'=>[
    ['EntityType'=>'Attachment','ParentEntityId'=>'t1','EntityId'=>'t2','FileName'=>'ON_ZAKZVPER_TRAINING.xml'],
    ['EntityType'=>'Signature','ParentEntityId'=>'t2','SignerBoxId'=>$sender],
]];
check_ezz_reply(workspace_ezz_diadoc_reply_entity($message,'t1',$carrier)===null,'Ignore a reply signed from a different box.');
$message['Entities'][1]['SignerBoxId']=$carrier;
check_ezz_reply(workspace_ezz_diadoc_reply_entity($message,'t1',$carrier)['EntityId']==='t2','Read the signed carrier title.');
$epd=workspace_ezz_diadoc_epd_status(['LastOuterDocflows'=>[
    ['OuterDocflow'=>['DocflowNamedId'=>'AnotherFlow','Status'=>['Type'=>'Error']]],
    ['OuterDocflow'=>['DocflowNamedId'=>'KlMt','Status'=>['Type'=>'Success','NamedId'=>'4000211050']]],
]]);
check_ezz_reply($epd['NamedId']==='4000211050','Use the order request aggregation status.');
$draft=workspace_ezz_diadoc_post_body(['shipperBox'=>$sender,'carrierBox'=>$carrier],'<Test/>','v1');
check_ezz_reply($draft['IsDraft']===true && $draft['FromDraftId']==='v1' && $draft['ToBoxId']===$carrier,'Create a draft version.');
$content=$draft['DocumentAttachments'][0]['SignedContent'];
check_ezz_reply(base64_decode($content['Content'],true)==='<Test/>' && !isset($content['Signature']),'Draft is unsigned.');
echo "EZZ carrier reply checks passed\n";
