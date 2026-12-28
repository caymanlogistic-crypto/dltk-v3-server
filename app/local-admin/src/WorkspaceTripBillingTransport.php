<?php
declare(strict_types=1);

function trip_billing_transport_enabled(): bool {
    return trip_billing_fixture_enabled() || trip_billing_onec_enabled() || trip_billing_diadoc_only();
}

// The scoped live transport keeps standalone drafts available outside its accounting profile.
function trip_billing_diadoc_only(): bool {
    $config=runtime_config();
    $standalone=($config['TRIP_BILLING_TRANSPORT']??'')==='diadoc-only'
        && ($config['TRIP_BILLING_SERVER_LIVE']??'')!=='1';
    return ($standalone || trip_billing_live_scoped())
        && ($config['TRIP_BILLING_SERVER_DEMO']??'')!=='1'
        && parse_url($config['APP_URL'],PHP_URL_SCHEME)==='https' && ($_SERVER['HTTPS']??null)==='on'
        && trip_billing_box_configured($config);
}

function trip_billing_fixture_enabled(): bool {
    $runtime=runtime_config();
    return ($runtime['TRIP_BILLING_TRANSPORT']??'')==='fixture'
        && in_array(parse_url($runtime['APP_URL'],PHP_URL_HOST),['localhost','127.0.0.1'],true)
        && str_starts_with($runtime['APP_SESSION_COOKIE'],'dltk_v3_qa_');
}

function trip_billing_server_demo_enabled(): bool {
    $runtime=runtime_config();
    return ($runtime['TRIP_BILLING_TRANSPORT']??'')==='onec-demo'
        && parse_url($runtime['APP_URL'],PHP_URL_SCHEME)==='https' && ($_SERVER['HTTPS']??null)==='on'
        && ($runtime['TRIP_BILLING_SERVER_DEMO']??'')==='1';
}

function trip_billing_live_configured(): bool {
    return (runtime_config()['TRIP_BILLING_TRANSPORT']??'')===INTEGRATION_ONEC_LIVE_PROVIDER || trip_billing_live_scoped();
}

function trip_billing_live_scoped(): bool {
    return (runtime_config()['TRIP_BILLING_TRANSPORT']??'')==='onec-live-scoped';
}

function trip_billing_live_enabled(): bool {
    // Queue filters for full 1C mode must not affect standalone drafts in scoped mode.
    return !trip_billing_live_scoped() && trip_billing_live_connection_available();
}

function trip_billing_live_connection_available(): bool {
    if (!trip_billing_live_configured()) return false;
    $runtime=runtime_config();
    return ($runtime['TRIP_BILLING_SERVER_LIVE']??'')==='1'
        && (!trip_billing_live_scoped() || ($runtime['TRIP_BILLING_SERVER_DEMO']??'')!=='1')
        && parse_url($runtime['APP_URL'],PHP_URL_SCHEME)==='https' && ($_SERVER['HTTPS']??null)==='on'
        && onec_data_schema_prefix()!==''
        && trip_billing_box_configured($runtime);
}

function trip_billing_box_configured(array $runtime): bool {
    return preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/Di',$runtime['TRIP_BILLING_DIADOC_BOX_ID']??'')===1;
}

function trip_billing_onec_enabled(): bool {
    return trip_billing_live_connection_available() || trip_billing_demo_enabled();
}

function trip_billing_server_onec_enabled(): bool {
    return trip_billing_server_demo_enabled() || trip_billing_live_enabled();
}

function trip_billing_demo_enabled(): bool {
    $runtime=runtime_config();
    $app=parse_url($runtime['APP_URL']);
    $local=in_array($app['host']??null,['localhost','127.0.0.1'],true);
    $server=trip_billing_server_demo_enabled();
    return ($runtime['TRIP_BILLING_TRANSPORT']??'')==='onec-demo'
        && ($local || $server)
        && trip_billing_box_configured($runtime);
}

function trip_billing_demo_record_scope(): ?array {
    if (!trip_billing_demo_enabled()) return null;
    $configured=runtime_config()['TRIP_BILLING_DEMO_RECORD_IDS']??null;
    if ($configured===null) return null;
    if (!is_string($configured) || !preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*){0,31}$/D',$configured)) {
        throw new ApiError('billing_configuration','Проверьте список учебных рейсов.',503);
    }
    $ids=array_map(static fn(string $id)=>filter_var($id,FILTER_VALIDATE_INT),explode(',',$configured));
    if (in_array(false,$ids,true)) throw new ApiError('billing_configuration','Проверьте список учебных рейсов.',503);
    return array_values(array_unique($ids));
}

function trip_billing_fixture(string $provider,int $draftId,string $operation,array $details,bool $lookup,string $token): array {
    if (!trip_billing_fixture_enabled() || !workspace_db()->inTransaction()) {
        throw new LogicException('Billing fixture requires an isolated workspace transaction.');
    }
    $payloadHash=hash('sha256',wjson($details));
    $entry=wquery('SELECT payload_hash,result FROM trip_client_billing_fixture_results WHERE draft_id=? AND provider=?',
        [$draftId,$provider])->fetch();
    $stored=$entry ? json_decode($entry['result'],true,64,JSON_THROW_ON_ERROR) : null;
    if (($stored['status']??null)==='saved') {
        return $entry['payload_hash']===$payloadHash ? $stored : ['status'=>'pending'];
    }
    if ($lookup) return ['status'=>'pending'];
    $config=private_dir().'/trip-client-billing-test.json';
    $fixtures=is_file($config) ? json_decode(file_get_contents($config),true,64,JSON_THROW_ON_ERROR) : [];
    $firstSource=$details['tripSources'][0];
    $behavior=$fixtures[$firstSource['record']][$provider]??'success';
    if ($behavior==='no-result') return ['status'=>'pending'];
    $reference=hash('sha256',$provider.':'.$draftId.':'.$operation);
    $result=$behavior==='reject-once' && $stored===null
        ? ['status'=>'rejected']
        : ['status'=>'saved','id'=>'QA-'.strtoupper($provider).'-'.substr($reference,0,24),
            'number'=>'QA-'.strtoupper(substr($reference,0,10))];
    $json=wjson($result);
    $written=wquery('INSERT INTO trip_client_billing_fixture_results (draft_id,provider,payload_hash,result)
        SELECT draft_id,?,?,? FROM trip_client_billing WHERE draft_id=? AND lease_token=? AND lease_until>UTC_TIMESTAMP(6)
        ON DUPLICATE KEY UPDATE payload_hash=?,result=?',
        [$provider,$payloadHash,$json,$draftId,$token,$payloadHash,$json])->rowCount();
    if ($written===0) throw new ApiError('billing_pending','Допуск к запросу истёк. Откройте актуальный черновик.',409);
    return $behavior==='lost-once' ? ['status'=>'pending'] : $result;
}

function trip_billing_fixture_remove(int $draftId,string $provider,?string $expectedId): void {
    if (!trip_billing_fixture_enabled() || !workspace_db()->inTransaction()) {
        throw new LogicException('Billing fixture requires an isolated workspace transaction.');
    }
    $stored=wquery('SELECT result FROM trip_client_billing_fixture_results WHERE draft_id=? AND provider=? FOR UPDATE',
        [$draftId,$provider])->fetchColumn();
    $document=$stored===false ? [] : json_decode($stored,true,64,JSON_THROW_ON_ERROR);
    $observed=($document['status']??null)==='saved' ? ($document['id']??null) : null;
    if ($observed!==$expectedId || ($provider==='onec' && $observed===null)) {
        throw new ApiError('billing_rollback','Сначала подтвердите состояние документа в '.($provider==='onec'?'1С.':'Диадоке.'),409);
    }
    if ($observed!==null) wquery('DELETE FROM trip_client_billing_fixture_results WHERE draft_id=? AND provider=?',[$draftId,$provider]);
}
