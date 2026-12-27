<?php
declare(strict_types=1);

// Only scripted OData replies. The transport below has no network fallback.
require_once __DIR__.'/trip_billing_live_check.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceOnecSync.php';

$ref='00000000-0000-4000-8000-000000000033';
$payload=trip_billing_demo_onec_payload($ref,'2026-01-01T10:00:00',$details,true);
$record=['request_key'=>$ref,'onec_id'=>$ref,'onec_number'=>'QA-33','onec_status'=>'saved',
    'details'=>json_encode(['demoPayload'=>$payload,'rollback'=>'onec'],JSON_THROW_ON_ERROR)];
$base='https://billing.example.invalid/qa/odata/standard.odata/';
$itemUrl=trip_billing_onec_resource_url($base,$ref);
$invoice=$payload+['Number'=>'QA-33','DeletionMark'=>false,'DataVersion'=>'AQAAAA=='];
$marked=array_replace($invoice,['DeletionMark'=>true,'DataVersion'=>'AgAAAA==']);
$read=['GET',200,$invoice];
$patch=['PATCH',200,$marked,'AQAAAA=='];
$created=['http'=>201,'data'=>$invoice];
$proof=trip_billing_onec_issue_proof($created,$invoice,$payload);
billing_check($proof!==null,'creation proof');
$proof['publication']=hash('sha256',$base);
$legacy=$record;
$record['details']=json_encode(trip_billing_details($record)+['rollbackConsent'=>TRIP_BILLING_PHYSICAL_DELETE],JSON_THROW_ON_ERROR);
$record['details']=json_encode(trip_billing_details($record)+['onecIssueProof'=>$proof],JSON_THROW_ON_ERROR);
foreach (['diadoc','onec'] as $step) {
    $old=['confirmed'=>true,'step'=>$step,'id'=>33,'revision'=>7];
    $new=$old+['rollbackContract'=>'physical-delete-v1'];
    foreach ([$old,$old+['rollbackContract'=>'fixture-v1'],['confirmed'=>false]+$new] as $input) {
        try {
            trip_billing_require_physical_confirmation($input,$step);
            throw new RuntimeException('Unsafe confirmation accepted: '.$step);
        } catch (ApiError $e) {
            billing_check($e->getCode()===409 && $e->getMessage()==='billing_confirmation','refresh the old tab');
        }
    }
    trip_billing_require_physical_confirmation($new,$step);
}
echo "OK: explicit physical confirmation on both steps.\n";
$verify=['GET',200,$marked];
$delete=['DELETE',204,[],'AgAAAA=='];
$gone=['GET',404,[]];
$count=0;
function check_delete(string $test,array $row,array $steps,bool $success=false): void {
    global $base,$itemUrl,$ref,$count;
    $version=null;
    $remember=static function(string $value,string $checkpoint) use (&$version): void {
        if ($checkpoint==='onecDeleteVersion') $version=$value;
    };
    $fake=static function(string $method,string $uri,?array $body=null,?string $match=null)
        use (&$steps,&$version,$itemUrl,$ref,$test): array {
        $step=array_shift($steps);
        billing_check($step!==null && $step[0]===$method && ($step[3]??null)===$match,$test.' unexpected method or If-Match');
        if ($uri!==$itemUrl) {
            billing_check($method==='GET' && str_contains(rawurldecode($uri),"\$filter=Ref_Key eq guid'$ref'"),$test.' wrong query');
        }
        billing_check($body===($method==='PATCH' ? ['DeletionMark'=>true] : null),$test.' unexpected body');
        if ($method==='DELETE') billing_check($version===$match && $version!==null,$test.' missing checkpoint');
        return ['http'=>$step[1],'data'=>$step[2],'etag'=>$step[4]??null];
    };
    try {
        trip_billing_delete_onec_invoice($row,$base,$remember,$fake);
        billing_check($success,$test.' false success');
    } catch (ApiError $e) {
        billing_check(!$success && $e->getMessage()==='billing_rollback' && $e->getCode()===409,$test.' wrong refusal');
    }
    billing_check(!$steps,$test.' missing steps');
    $count++;
}

// Deny even a perfect snapshot before GET, PATCH or DELETE on an unverified endpoint.
unset($billingConfig['TRIP_BILLING_IF_MATCH_SHA256']);
check_delete('no verified conditional writes',$record,[]);
try {
    trip_billing_check_issued_invoice($record,$base,static function() {
        throw new RuntimeException('Unexpected call before Diadoc');
    });
    throw new RuntimeException('Missing endpoint admission');
} catch (ApiError $error) {
    billing_check($error->getMessage()==='billing_rollback' && $error->getCode()===409,'wrong publication refusal');
}
$billingConfig['TRIP_BILLING_IF_MATCH_SHA256']=hash('sha256',$base.'other/');
check_delete('other publication',$record,[]);
$billingConfig['TRIP_BILLING_IF_MATCH_SHA256']=$proof['publication'];
$switched=$record;
$switched['details']=json_encode(array_replace_recursive(trip_billing_details($record),
    ['onecIssueProof'=>['publication'=>hash('sha256',$base.'foreign/')]]),JSON_THROW_ON_ERROR);
check_delete('proof for different endpoint',$switched,[]);
check_delete('full rollback',$record,[$read,$patch,$verify,$delete,$gone],true);
check_delete('concurrent writer before PATCH',$record,[$read,['PATCH',412,[],'AQAAAA==']]);
check_delete('concurrent writer before DELETE',$record,[$read,$patch,$verify,['DELETE',412,[],'AgAAAA==']]);
check_delete('previously marked by someone else',$record,[$verify]);
check_delete('legacy draft',$legacy,[]);
$noStep=$record;
$noStep['details']=json_encode(['demoPayload'=>$payload,'onecIssueProof'=>$proof],JSON_THROW_ON_ERROR);
check_delete('skip Diadoc',$noStep,[]);
check_delete('missing 1C data version',$record,[['GET',200,array_diff_key($invoice,['DataVersion'=>true])]]);
$oldStep=$legacy;
$oldStep['details']=json_encode(trip_billing_details($legacy)+['onecIssueProof'=>$proof],JSON_THROW_ON_ERROR);
check_delete('legacy incomplete rollback cannot authorize a physical write',$oldStep,[]);
check_delete('legacy partial after matching 404',$oldStep,[]);
check_delete('no PATCH receipt',$record,[$read,['PATCH',204,[],'AQAAAA==']]);
check_delete('stale PATCH response',$record,[$read,['PATCH',200,$invoice,'AQAAAA==']]);
check_delete('foreign mark version',$record,[$read,$patch,['GET',200,array_replace($marked,['DataVersion'=>'AwAAAA=='])]]);
check_delete('new version before mark',$record,[['GET',200,array_replace($invoice,['DataVersion'=>'AwAAAA=='])]]);
check_delete('different bank before mark',$record,[['GET',200,$invoice+['СчетОрганизации_Key'=>'other']]]);
check_delete('different bank after mark',$record,[$read,$patch,['GET',200,$marked+['СчетОрганизации_Key'=>'other']]]);
$oldAttempt=$legacy;
$oldAttempt['details']=json_encode(trip_billing_details($legacy)+['onecDeleteVersion'=>'AgAAAA=='],JSON_THROW_ON_ERROR);
check_delete('legacy checkpoint',$oldAttempt,[]);
billing_check(trip_billing_onec_issue_proof(null,$invoice,$payload)===null,'timeout lookup trusted');
billing_check(trip_billing_onec_issue_proof($created,$marked,$payload)===null,'marked creation trusted');
billing_check(trip_billing_onec_issue_proof($created,array_replace($invoice,['DataVersion'=>'AwAAAA==']),$payload)===null,
    'foreign GET after creation trusted');
$bank=$invoice+['СчетОрганизации_Key'=>'original'];
$bankRecord=$record;
$bankRecord['details']=json_encode(array_replace(trip_billing_details($record),['onecIssueProof'=>trip_billing_onec_issue_proof(
    ['http'=>201,'data'=>$bank],$bank,$payload)+['publication'=>$proof['publication']]]),JSON_THROW_ON_ERROR);
check_delete('bank removed',$bankRecord,[$read]);
check_delete('previously assigned account changed',$bankRecord,[['GET',200,array_replace($bank,['СчетОрганизации_Key'=>'other'])]]);
check_delete('mark only',$record,[$read,$patch,$verify,$delete,$verify]);
check_delete('early 404',$record,[$gone]);
check_delete('missing id',array_replace($record,['onec_id'=>null]),[]);
check_delete('foreign request',array_replace($record,['request_key'=>'wrong']),[]);
foreach (['Posted'=>true,'Number'=>'other','Комментарий'=>'changed','DataVersion'=>'','Ref_Key'=>'other',
    'ВидОперации'=>'other','КурсВзаиморасчетов'=>2,'КратностьВзаиморасчетов'=>2,
    'СуммаДокумента'=>99,'Контрагент_Key'=>'foreign','Товары'=>[],'DeletionMark'=>null] as $field=>$bad) {
    $changed=['GET',200,array_replace($invoice,[$field=>$bad])];
    check_delete('before '.$field,$record,[$changed]);
    check_delete('after '.$field,$record,[$read,$patch,$changed]);
}
$foreign=$record;
$foreign['details']=json_encode(['demoPayload'=>array_replace($payload,['Комментарий'=>'foreign'])],JSON_THROW_ON_ERROR);
check_delete('foreign local snapshot',$foreign,[]);
check_delete('unavailable at start',$record,[['GET',403,[]]]);
foreach (['Номенклатура_Type'=>'foreign','LineNumber'=>2,'Количество'=>true,'Цена'=>null] as $field=>$bad) {
    $items=$payload['Товары'];
    $items[0][$field]=$bad;
    check_delete('before item '.$field,$record,[['GET',200,array_replace($invoice,['Товары'=>$items])]]);
    check_delete('after item '.$field,$record,[$read,$patch,['GET',200,array_replace($marked,['Товары'=>$items])]]);
}
$odata=$marked;
$odata['Товары'][0]['LineNumber']=1;
$odata['Товары'][0]['Цена']=(string)$odata['Товары'][0]['Цена'];
check_delete('valid OData numbers',$record,[$read,$patch,['GET',200,$odata],$delete,$gone],true);
check_delete('204 and tag',$record,[$read,['PATCH',204,[],'AQAAAA==','AgAAAA=='],$verify,$delete,$gone],true);
check_delete('receipt mismatch',$record,[$read,['PATCH',200,$marked,'AQAAAA==','BAAAAA==']]);
check_delete('GET etag mismatch',$record,[['GET',200,$invoice,null,'BAAAAA==']]);
check_delete('mark denied',$record,[$read,['PATCH',403,[],'AQAAAA==']]);
check_delete('mark missing',$record,[$read,$patch,$read]);
foreach ([403,405,409,412,500] as $status) {
    check_delete('delete '.$status,$record,[$read,$patch,$verify,['DELETE',$status,[],'AgAAAA==']]);
}
check_delete('readback unavailable',$record,[$read,$patch,$verify,$delete,['GET',503,[]]]);
$prepared=$record;
$prepared['details']=json_encode(trip_billing_details($record)+['onecMarkVersion'=>'AgAAAA=='],JSON_THROW_ON_ERROR);
check_delete('own mark after lost GET',$prepared,[$verify,$delete,$gone],true);
check_delete('own mark cannot prove deletion',$prepared,[$gone]);
check_delete('lost PATCH response',$record,[$verify]);
check_delete('foreign change on mark retry',$prepared,[['GET',200,array_replace($marked,['DataVersion'=>'AwAAAA=='])]]);
$retry=$prepared;
$retry['details']=json_encode(trip_billing_details($prepared)+['onecDeleteVersion'=>'AgAAAA=='],JSON_THROW_ON_ERROR);
unset($billingConfig['TRIP_BILLING_IF_MATCH_SHA256']);
check_delete('scope revoked on retry',$retry,[]);
$billingConfig['TRIP_BILLING_IF_MATCH_SHA256']=$proof['publication'];
check_delete('lost response',$retry,[$gone,['GET',200,['value'=>[]]]],true);
check_delete('publication missing',$retry,[$gone,$gone]);
check_delete('entity still exists',$retry,[$gone,['GET',200,['value'=>[['Ref_Key'=>$ref]]]]]);
check_delete('incomplete lookup',$retry,[$gone,['GET',200,[]]]);
check_delete('different version',$retry,[['GET',200,array_replace($marked,['DataVersion'=>'AwAAAA=='])]]);
check_delete('changed after failure',$retry,[$read]);
check_delete('changed bank on retry',$retry,[['GET',200,$marked+['СчетОрганизации_Key'=>'other']]]);
check_delete('retry same version',$retry,[$verify,$delete,$gone],true);
echo "OK: $count physical rollback cases, offline only.\n";

foreach ([
    ['saved',null,'saved'],['saved','diadoc','saved'],['saved','onec','recycled'],
    ['ready','onec','ready'],['rejected','onec','rejected'],['pending',null,'pending'],
] as [$status,$step,$expected]) {
    billing_check(trip_billing_diadoc_grid_status($status,$step)===$expected,'Incorrect draft status during rollback.');
}
echo "OK: 6 Diadoc grid states, including interrupted rollback.\n";
