<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripEtrnTrial.php';

const WORKSPACE_ETRN_SIGNING_TITLES=[
    'Т1'=>[['loader','consignor'],['new'],'r-consignor-signed',[]],
    'Т2'=>[['carrier'],['r-wait-carrier-sign'],'r-carrier-signed',['Т1']],
    'Т3'=>[['consignee'],['on-the-way','d-wait-consignee-sign'],'d-consingee-singed',['Т1','Т2']],
    'Т4'=>[['carrier'],['d-wait-carrier-sign'],'d-carrier-signed',['Т1','Т2','Т3']],
];

function workspace_trip_etrn_signing_action(array $response,array $identity,bool $incomingOnly,string $phase): ?array {
    $action=$response['signing']??null;
    $title=$action['title']??null;
    $rule=WORKSPACE_ETRN_SIGNING_TITLES[$title??'']??null;
    $snapshot=$response['snapshot']??[];
    $externalIncoming=$phase==='external' && ($action['direction']??null)==='incoming';
    if (!$rule || ($action['available']??false)!==true || ($action['box']??null)!==$identity['box']
        || ($action['organizationInn']??null)!==$identity['inn'] || $identity['inn']===''
        || ($action['document']??null)!==($response['document']??null)
        || !workspace_trip_etrn_uuid($action['entity']??null)
        || !is_string($action['content']??null) || $action['content']===''
        || !in_array($action['role']??null,$rule[0],true)
        || !in_array($snapshot['state']??null,$rule[1],true) || !empty($snapshot['unconfirmed'])
        || $title==='Т1' && (($incomingOnly && !$externalIncoming) || ($action['loadsGoods']??false)!==true)) return null;
    $sent=[];
    $matchedDraft=$title==='Т1' && $action['entity']===($response['title']??null);
    foreach ($snapshot['titles']??[] as $event) {
        if (($event['status']??null)==='sent') {
            if (($event['entity']??null)===$action['entity']) return null;
            $sent[$event['title']??'']=true;
        }
        if ($title!=='Т1' && ($event['title']??null)===$title && ($event['status']??null)==='draft'
            && ($event['entity']??null)===$action['entity']) $matchedDraft=true;
    }
    return !$matchedDraft || isset($sent[$title]) || array_diff($rule[3],array_keys($sent)) ? null : $action;
}

function workspace_trip_etrn_signing_profile(array $action,array $profile,array $evidence,int $now): string {
    $title=$action['title'];
    $role=$action['role'];
    $authority=$evidence['authority']??[];
    $grants=$authority['grants']??[];
    $permitted=false;
    foreach ($grants as $grant) {
        if (($grant['code']??null)==='KLASS_2.0_SIGN_ELECTRONIC_DOCUMENTS'
            && ($grant['documentType']??null)==='LogisticsWaybill'
            && ($grant['role']??null)===$role && in_array($title,$grant['titles']??[],true)
            && ($grant['conditionsResolved']??false)===true) $permitted=true;
    }
    $fullId=$profile['fullId']??[];
    if (!$permitted || ($authority['fullId']??[])!=$fullId || ($authority['actual']??false)!==true
        || ($authority['revoked']??null)!==false || ($fullId['IssuerInn']??null)!==$action['organizationInn']
        || !workspace_ezz_diadoc_mchd_valid($evidence['prevalidation']??[])) {
        throw new ApiError('etrn_authority','МЧД для этого титула и роли не подтверждена.',422);
    }
    try {
        return workspace_ezz_diadoc_mchd_certificate($evidence['certificates']??[],$profile,$now);
    } catch (IntegrationServiceError $error) {
        throw new ApiError('etrn_certificate','Сертификат физлица не соответствует подтверждённой МЧД.',422);
    }
}

function workspace_trip_etrn_signing_trial_enabled(): bool {
    return workspace_trip_etrn_identity()['demo'] && (runtime_config()['TRIP_ETRN_SIGNING_TRIAL']??null)==='1';
}

function workspace_trip_etrn_signing_trial_response(?array $doc,bool $lock=false): ?array {
    if (!workspace_trip_etrn_signing_trial_enabled() || !$doc || !in_array($doc['phase'],['linked','external'],true)
        || $doc['box_id']!==workspace_trip_etrn_identity()['box']) return null;
    $result=workspace_trip_etrn_trial_find($doc['operation_id'],$doc['box_id'],$lock);
    if (($result['fixture']??false)!==true || ($result['operation']??null)!==$doc['operation_id']
        || ($result['box']??null)!==$doc['box_id'] || ($result['document']??null)!==$doc['document_id']
        || ($result['title']??null)!==$doc['title_id'] || ($result['transportation']??null)!==$doc['transportation_id']
        || ($result['uid']??null)!==$doc['etrn_uid']) return null;
    return $result;
}

function workspace_trip_etrn_trial_signing_info(?array $doc,bool $incomingOnly): ?array {
    if (!workspace_role_matrix_can('trip.etrn.prepare')) return null;
    $response=workspace_trip_etrn_signing_trial_response($doc);
    $action=$response ? workspace_trip_etrn_signing_action($response,workspace_trip_etrn_identity(),$incomingOnly,$doc['phase']) : null;
    return $action ? ['title'=>$action['title']] : null;
}

// The only installed transport for this route is the isolated fixture explicitly selected by the runtime.
function workspace_trip_etrn_trial_sign(array $table,array $record,array $input,?callable $transport=null): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    if (!workspace_trip_etrn_signing_trial_enabled()) throw new ApiError('etrn_sign_disabled','Учебная подпись недоступна.',403);
    if (($input['confirmed']??false)!==true || !is_int($input['revision']??null) || !is_string($input['title']??null)) {
        throw new ApiError('etrn_confirmation','Подтвердите учебную операцию.',422);
    }
    $record=workspace_transaction(static function() use($table,$record,$input,$transport): array {
        $fresh=wquery('SELECT * FROM records WHERE table_id=? AND id=? AND archived=0 FOR UPDATE',[$table['id'],$record['id']])->fetch();
        $trip=$fresh ? json_decode($fresh['values_json'],true,512,JSON_THROW_ON_ERROR) : [];
        $doc=$fresh && !workspace_trip_cancelled_name(workspace_string($trip['A']??''))
            ? workspace_trip_etrn_document((int)$fresh['id']) : null;
        $response=workspace_trip_etrn_signing_trial_response($doc,true);
        $action=$response ? workspace_trip_etrn_signing_action($response,workspace_trip_etrn_identity(),
            workspace_trip_etrn_incoming_only($table,$fresh),$doc['phase']) : null;
        if (!$action || $action['title']!==$input['title'] || (int)$doc['revision']!==$input['revision']) {
            throw new ApiError('etrn_title_changed','Откройте актуальный титул для подписи.',409);
        }
        $now=(time()+62135596800)*10000000;
        $profile=$response['representative']??[];
        $certificate=workspace_trip_etrn_signing_profile($action,$profile,$response['evidence']??[],$now);
        $transport??=workspace_trip_etrn_fixture_signature(...);
        $receipt=$transport($action,$certificate);
        if (($receipt['accepted']??false)!==true || ($receipt['entity']??null)!==$action['entity']
            || ($receipt['document']??null)!==$action['document']) {
            throw new ApiError('etrn_sign_failed','Учебный транспорт не подтвердил подпись титула.',422);
        }
        $title=$action['title'];
        $at=gmdate(DATE_ATOM);
        $response['snapshot']['state']=WORKSPACE_ETRN_SIGNING_TITLES[$title][2];
        $response['snapshot']['updatedAt']=$at;
        $response['snapshot']['titles']=array_values(array_filter($response['snapshot']['titles']??[],
            static fn(array $event): bool=>($event['status']??null)!=='draft' || ($event['entity']??null)!==$action['entity']));
        $response['snapshot']['titles'][]=['title'=>$title,'actor'=>'ДЛТК','at'=>$at,'status'=>'sent',
            'entity'=>$action['entity'],'label'=>'Учебная подпись подтверждена','reason'=>''];
        wquery('UPDATE trip_etrn_trial_responses SET response=? WHERE operation_id=? AND box_id=?',
            [wjson($response),$doc['operation_id'],$doc['box_id']]);
        wquery('UPDATE trip_etrn_drafts SET revision=revision+1,provider_snapshot=? WHERE record_id=?',
            [wjson($response['snapshot']),$doc['record_id']]);
        workspace_audit(['tableId'=>$table['id'],'recordId'=>$doc['record_id'],'row'=>$fresh['row_num'],'column'=>'DY',
            'label'=>'Учебная подпись ЭТрН','category'=>'trip_etrn','action'=>'trial_sign','after'=>$title]);
        return $fresh;
    },stableAccess:true);
    return workspace_trip_etrn_view($table,$record);
}

function workspace_trip_etrn_fixture_signature(array $action,string $certificate): array {
    $base=private_dir().'/etrn-signing-fixture';
    if (!is_file($base.'-cert.pem') || !is_file($base.'-key.pem')) return ['accepted'=>false];
    $public=openssl_x509_read((string)file_get_contents($base.'-cert.pem'));
    $fingerprint=$public ? openssl_x509_fingerprint($public,'sha1') : false;
    if (!$fingerprint || !hash_equals($certificate,strtoupper($fingerprint))) return ['accepted'=>false];
    $key=openssl_pkey_get_private((string)file_get_contents($base.'-key.pem'));
    $content=wjson([$action['document'],$action['entity'],$action['content'],$certificate]);
    if (!$key || !openssl_x509_check_private_key($public,$key)
        || !openssl_sign($content,$signature,$key,OPENSSL_ALGO_SHA256)) return ['accepted'=>false];
    $accepted=openssl_verify($content,$signature,$public,OPENSSL_ALGO_SHA256)===1;
    return ['accepted'=>$accepted,'entity'=>$action['entity'],'document'=>$action['document']];
}
