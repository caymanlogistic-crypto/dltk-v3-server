<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripBillingOnecPackage.php';

const TRIP_BILLING_PACKAGE_CONTRACT='onec-diadoc-package-v1';

function trip_billing_package_selected(array $record,array $details): bool {
    if (isset($details['combined'])) return true;
    if (!trip_billing_live_connection_available() || isset($details['demoPayload']) || trip_billing_unnumbered($record)
        || !in_array($record['onec_status'],['ready','rejected'],true)) return false;
    if (!trip_billing_live_scoped()) return true;
    $profile=trip_billing_package_scoped_profile($details);
    return $profile!==null && trip_billing_package_covers_lines($profile,$details['lines']??[]);
}

function trip_billing_package_scoped_profile(array $details): ?array {
    if (!trip_billing_live_scoped() || !trip_billing_live_connection_available()) return null;
    try {
        $route=trip_billing_onec_route();
        trip_billing_package_require_write_admission($route);
        return trip_billing_package_accounting_profile($details,hash('sha256',$route['mode']['url']));
    } catch (ApiError|IntegrationServiceError $error) {
        return null;
    }
}

function trip_billing_package_route(?array $package): array {
    if (!trip_billing_live_connection_available()) {
        throw trip_billing_package_error('Для комплекта требуется исходное подключение 1С и Диадока.');
    }
    $route=trip_billing_onec_route();
    $box=strtolower(runtime_config()['TRIP_BILLING_DIADOC_BOX_ID']);
    if ($package!==null && (($package['source']??null)!==$route['source'] || ($package['box']??null)!==$box)) {
        throw trip_billing_package_error('Комплект относится к другому подключению 1С или ящику Диадока.');
    }
    return $route+['box'=>$box];
}

function trip_billing_package_check_act(array $table,array $client,array $details): void {
    $ids=array_values(array_unique(array_map('intval',array_column($details['tripSources']??[],'record'))));
    $group=$details['billingGroup']??null;
    $terminal=$group==='terminal';
    $records=$ids ? trip_billing_records($table,$client,['ids'=>$ids,'group'=>$group]) : [];
    $ready=[];
    if ($records) {
        $numbers=array_map('intval',array_column($records,'row_num'));
        $rows=vitrine_data($numbers,false,null,$table,includeViewOptions:false)['rows'];
        foreach ($rows as $data) {
            $act=(string)($data['values']['AQ']??'');
            if ($terminal ? mb_strtolower(trim($act))==='да' : trip_billing_has_act_date($act)) {
                $ready[]=(int)$data['recordId'];
            }
        }
    }
    if (!$ids || count($records)!==count($ids) || array_diff($ids,$ready)) {
        $message=$terminal ? 'Для записи в 1С подтвердите «Акт Пор = Да» во всех рейсах счёта.'
            : 'Для записи в 1С укажите действительную дату в столбце «Акт Пор» во всех рейсах счёта.';
        throw new ApiError('billing_act_required',$message,409);
    }
}

function trip_billing_package_require_write_admission(array $route): void {
    $publication=hash('sha256',$route['mode']['url']);
    if ((runtime_config()['TRIP_BILLING_PACKAGE_IF_MATCH_SHA256']??null)!==$publication
        && !trip_billing_package_readback_enabled($route)) {
        throw trip_billing_package_error('Для подключения 1С требуется подтвердить защиту изменения и удаления документов комплекта.');
    }
}

function trip_billing_package_readback_enabled(array $route): bool {
    $runtime=runtime_config();
    $publication=hash('sha256',$route['mode']['url']);
    return ($runtime['TRIP_BILLING_PACKAGE_IF_MATCH_SHA256']??null)!==$publication
        && ($runtime['TRIP_BILLING_PACKAGE_READBACK_SHA256']??null)===$publication;
}

function trip_billing_package_rollback_available(array $package,array $route): void {
    trip_billing_package_require_write_admission($route);
    foreach ($package['docs'] as $doc) {
        if (!empty($doc['createAttempt']) && (empty($doc['owned']) || empty($doc['proof']))) {
            throw trip_billing_package_error('Для полного отката нужна подтверждённая версия каждого документа 1С.');
        }
        if (!isset($package['rollbackConsent']) && isset($doc['transition'])) {
            throw trip_billing_package_error('Сначала подтвердите результат предыдущей операции в 1С.');
        }
    }
}

function trip_billing_package_print(array $print,string $number): string {
    // Both files follow the existing print convention for 1C invoice numbers.
    $print['number']=trip_billing_package_display_number($number);
    unset($print['unnumbered']);
    return trip_billing_print_render($print,true);
}

function trip_billing_package_init(array $record,array $details,string $date,array $route): array {
    $details['invoiceDate']=$date;
    $accounting=trip_billing_package_accounting($details,hash('sha256',$route['mode']['url']));
    $request=$record['request_key'];
    $invoice=trip_billing_demo_onec_payload($request,$date.'T00:00:00',$details,true);
    $sale=trip_billing_package_sale($invoice,trip_billing_package_ref($request,'sale'),$accounting);
    $print=trip_billing_unnumbered_print_data($details);
    $account=trip_billing_offline_party('bankAccounts',$sale['БанковскийСчетОрганизации_Key']);
    if (($account['Owner']??null)!==$details['seller'] || ($account['НомерСчета']??null)!==$print['bank']['account']) {
        throw trip_billing_package_error('Банковский счёт в 1С отличается от реквизитов печатной формы.');
    }
    $recipient=trip_billing_resolve_draft_recipient($details,$route['box']);
    $print['exchange']['sender']=$recipient['sender'];
    $print['exchange']['recipient']=$recipient['recipient'];
    // Validate the print data before creating any external document.
    trip_billing_pair_contents(json_decode(trip_billing_package_print($print,'1'),true,12,JSON_THROW_ON_ERROR));
    return ['source'=>$route['source'],'box'=>$route['box'],'recipient'=>$recipient['box'],'print'=>$print,
        'docs'=>['invoice'=>['payload'=>$invoice],'sale'=>['payload'=>$sale]]];
}

function trip_billing_package_prepare(array $client,int $id,array $input,bool $rollback,?array $initial,?array $table): array {
    return workspace_transaction(static function() use ($client,$id,$input,$rollback,$initial,$table): array {
        $locked=trip_billing_draft($id,$client['id'],true);
        $details=trip_billing_details($locked);
        $package=$details['combined']??null;
        trip_billing_revision($locked,$input);
        if ($locked['busy'] || !empty($details['discarded']) || (!$rollback && isset($details['rollback']))) {
            throw trip_billing_package_error('Комплект изменился. Откройте актуальную карточку.');
        }
        if (($rollback && ($details['rollback']??null)==='done') || (!$rollback && $locked['diadoc_status']==='saved')) {
            return [$locked,null,$details];
        }
        if ($rollback) {
            if ($package===null || $locked['diadoc_status']==='pending') {
                throw trip_billing_package_error('Сначала подтвердите результат сохранения черновика Диадока.');
            }
        } elseif ($package===null) {
            if ($initial===null || $table===null || !trip_billing_package_selected($locked,$details)) {
                throw trip_billing_package_error('Комплект изменился. Откройте актуальную карточку.');
            }
            $changed=trip_billing_validate_to_issue($table,$client,$locked);
            if ($changed!==null) return [$changed,null,trip_billing_details($changed)];
            trip_billing_reserve($locked);
            $details['invoiceDate']=$initial['print']['date'];
            $details['combined']=$initial;
            wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[wjson($details),$id]);
            wquery("UPDATE trip_client_billing SET onec_status='pending' WHERE draft_id=?",[$id]);
        }
        $token=bin2hex(random_bytes(16));
        wquery('UPDATE trip_client_billing SET lease_token=?,lease_until=UTC_TIMESTAMP(6)+INTERVAL 90 SECOND
            WHERE draft_id=?',[$token,$id]);
        return [$locked,$token,$details];
    },true);
}

function trip_billing_package_checkpoint(array $client,int $id,string $token,array $details,?array $outcome=null): void {
    workspace_transaction(static function() use ($client,$id,$token,$details,$outcome): void {
        trip_billing_lease_record($client,$id,$token);
        wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[wjson($details),$id]);
        wquery('UPDATE trip_client_billing SET lease_until=UTC_TIMESTAMP(6)+INTERVAL 90 SECOND WHERE draft_id=?',[$id]);
        if ($outcome===null) return;
        $kind=$outcome['kind'];
        $status=$outcome['status'];
        if ($kind==='onec') {
            wquery('UPDATE trip_client_billing SET onec_status=?,onec_id=?,onec_number=? WHERE draft_id=?',
                [$status,$outcome['id'],$outcome['number'],$id]);
        } elseif ($kind==='diadoc') {
            wquery('UPDATE trip_client_billing SET diadoc_status=?,diadoc_id=? WHERE draft_id=?',
                [$status,$outcome['id']??null,$id]);
        } else {
            wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
            wquery('UPDATE client_invoice_drafts SET revision=revision+1,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[$id]);
        }
        workspace_audit(['row'=>$client['id'],'label'=>'Черновик счёта №'.$id,'category'=>'client_invoice',
            'action'=>'trip_invoice_package_'.$kind,'after'=>['result'=>$status]]);
    },true);
}

function trip_billing_package_heartbeat(array $client,int $id,string $token): Closure {
    return static function() use ($client,$id,$token): void {
        workspace_transaction(static function() use ($client,$id,$token): void {
            trip_billing_lease_record($client,$id,$token);
            wquery('UPDATE trip_client_billing SET lease_until=UTC_TIMESTAMP(6)+INTERVAL 90 SECOND WHERE draft_id=?',[$id]);
        },true);
    };
}

function trip_billing_package_request(callable $heartbeat,array $route): Closure {
    return static function(string $method,string $url,?array $payload=null,?string $version=null) use ($heartbeat,$route): array {
        if ($method!=='GET') trip_billing_package_require_write_admission($route);
        $heartbeat();
        return trip_billing_onec_request($method,$url,$payload,$version);
    };
}

function trip_billing_package_save_pair(array $print,string $number,string $box,string $recipient): array {
    $snapshot=trip_billing_package_print($print,$number);
    $documents=json_decode($snapshot,true,12,JSON_THROW_ON_ERROR);
    [$xml,$pdf]=trip_billing_pair_contents($documents);
    $grounds=trip_billing_diadoc_grounds($documents[1]['Metadata']??null);
    $file=trip_billing_pair_filename($documents);
    if ($grounds===null || strlen($snapshot)>12000000) {
        throw trip_billing_package_error('В комплекте не подтверждено основание из договора.');
    }
    $digest=hash('sha256',$snapshot);
    integrations_write_private(private_dir().'/trip-diadoc-only-'.$digest.'.json',$snapshot);
    return trip_billing_addressed_snapshot($box,$recipient,$grounds,$digest,$xml,$pdf)+['filename'=>$file];
}

function trip_billing_package_load_pair(array $snapshot): array {
    $digest=$snapshot['pairHash']??'';
    if (!preg_match('/^[a-f0-9]{64}$/D',$digest)) throw trip_billing_package_error('Исходные файлы комплекта недоступны.');
    $path=private_dir().'/trip-diadoc-only-'.$digest.'.json';
    $data=is_readable($path) ? file_get_contents($path,false,null,0,12000001) : false;
    if (!is_string($data) || strlen($data)>12000000 || !hash_equals($digest,hash('sha256',$data))) {
        throw trip_billing_package_error('Исходные файлы комплекта недоступны.');
    }
    $documents=json_decode($data,true,12,JSON_THROW_ON_ERROR);
    [$xml,$pdf]=trip_billing_pair_contents($documents);
    if (!hash_equals($snapshot['xmlHash'],hash('sha256',$xml)) || !hash_equals($snapshot['sha256'],hash('sha256',$pdf))
        || trip_billing_pair_filename($documents)!==$snapshot['filename']
        || trip_billing_diadoc_grounds($documents[1]['Metadata']??null)!==$snapshot['grounds']) {
        throw trip_billing_package_error('Исходный комплект отличается от сохранённой заявки.');
    }
    return $documents;
}

function trip_billing_package_submit(array $table,array $client,int $id,array $input,bool $diadocAction,array $record): array {
    if ($diadocAction || ($input['issueContract']??null)!==TRIP_BILLING_PACKAGE_CONTRACT || !empty($input['onecOnly'])) {
        throw trip_billing_package_error('Обновите страницу и подтвердите выставление комплекта.');
    }
    trip_billing_revision($record,$input);
    $details=trip_billing_details($record);
    $package=$details['combined']??null;
    $route=trip_billing_package_route($package);
    // Keep an old single-invoice card on its original path.
    if (!trip_billing_package_selected($record,$details)) {
        throw trip_billing_package_error('Для этого счёта требуется исходный способ выставления.');
    }
    if (isset($details['rollback']) || !empty($details['discarded'])) {
        throw trip_billing_package_error('Комплект изменился. Откройте актуальную карточку.');
    }
    if ($record['diadoc_status']==='saved') return trip_billing_present($record);
    trip_billing_package_require_write_admission($route);
    $initial=null;
    if ($package===null) {
        if (($input['confirmed']??null)!==true || ($input['liveConfirmed']??null)!==true) {
            throw trip_billing_package_error('Подтвердите выставление счёта и УПД в 1С и сохранение в Диадоке.');
        }
        trip_billing_verify_confirmed_totals($record,$input['confirmedTotals']??null);
        $date=trip_billing_invoice_date($input['invoiceDate']??null);
        if ($date===null) throw trip_billing_package_error('Укажите дату счёта.');
        trip_billing_package_check_act($table,$client,$details);
        $initial=trip_billing_package_init($record,$details,$date,$route);
    }
    [$record,$token,$details]=trip_billing_package_prepare($client,$id,$input,false,$initial,$table);
    if ($token===null) {
        if ($record['diadoc_status']==='saved') return trip_billing_present($record);
        throw new ApiError('billing_requisites_changed','Реквизиты изменились. Проверьте комплект ещё раз.',409,
            ['draft'=>trip_billing_present($record)]);
    }
    $package=&$details['combined'];
    $keep=static function(?array $result=null) use ($client,$id,$token,&$details): void {
        trip_billing_package_checkpoint($client,$id,$token,$details,$result);
    };
    $heartbeat=trip_billing_package_heartbeat($client,$id,$token);
    try {
        trip_billing_package_route($package);
        $beforeWrite=static fn()=>trip_billing_package_check_act($table,$client,$details);
        $number=trip_billing_package_issue_onec($package['docs'],$route['mode']['url'],
            trip_billing_package_ref($record['request_key'],'upd'),client_invoice_totals($details['lines']),
            trip_billing_package_request($heartbeat,$route),$keep,trip_billing_package_readback_enabled($route),$beforeWrite);
        if ($record['onec_status']!=='saved') {
            $keep(['kind'=>'onec','status'=>'saved','number'=>$number,'id'=>$package['docs']['invoice']['payload']['Ref_Key']]);
        }
        if (!isset($details['demoDraft'])) {
            $details['demoDraft']=trip_billing_package_save_pair($package['print'],$number,$package['box'],$package['recipient']);
            $keep();
        }
        $snapshot=$details['demoDraft'];
        $lookup=$record['diadoc_status']==='pending';
        if ($lookup && time()-(int)$snapshot['created']>3600) {
            throw trip_billing_package_error('Время безопасного повтора истекло. Сверьте черновик в Диадоке.');
        }
        $docs=trip_billing_package_load_pair($snapshot);
        trip_billing_package_require_write_admission($route);
        $keep(['kind'=>'diadoc','status'=>'pending']);
        $result=trip_billing_post_pair($docs[0]['CustomDocumentId'],$docs,$lookup,$package['box'],$package['recipient'],$heartbeat);
        $keep(['kind'=>'diadoc']+$result);
        if ($result['status']!=='saved') {
            throw trip_billing_package_error('Диадок не подтвердил черновик. Продолжите операцию из карточки комплекта.');
        }
    } catch (ApiError|IntegrationServiceError $error) {
        throw trip_billing_package_provider_error($client,$id,$token,$error);
    } finally {
        trip_billing_package_release($id,$token);
    }
    return trip_billing_present(trip_billing_draft($id,$client['id']));
}

function trip_billing_package_release(int $id,string $token): void {
    wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=? AND lease_token=?',[$id,$token]);
}

function trip_billing_package_provider_error(array $client,int $id,string $token,Throwable $error): ApiError {
    trip_billing_package_release($id,$token);
    $message=$error instanceof ApiError ? $error->publicMessage
        : 'Внешний сервис не подтвердил результат. Продолжите операцию из карточки комплекта.';
    return new ApiError('billing_provider',$message,$error instanceof ApiError ? $error->httpStatus : 503,
        ['draft'=>trip_billing_present(trip_billing_draft($id,$client['id']))]);
}

function trip_billing_package_rollback(array $client,int $id,array $input,array $record): array {
    if (($input['confirmed']??null)!==true || ($input['rollbackContract']??null)!==TRIP_BILLING_PACKAGE_CONTRACT) {
        throw trip_billing_package_error('Обновите страницу и подтвердите полный откат комплекта в 1С и Диадоке.');
    }
    $details=trip_billing_details($record);
    if (($details['rollback']??null)==='done') return trip_billing_present($record);
    $route=trip_billing_package_route($details['combined']);
    trip_billing_package_rollback_available($details['combined'],$route);
    [$record,$token,$details]=trip_billing_package_prepare($client,$id,$input,true,null,null);
    if ($token===null) return trip_billing_present($record);
    $package=&$details['combined'];
    $keep=static function(?array $result=null) use ($client,$id,$token,&$details): void {
        trip_billing_package_checkpoint($client,$id,$token,$details,$result);
    };
    $heartbeat=trip_billing_package_heartbeat($client,$id,$token);
    try {
        trip_billing_package_route($package);
        trip_billing_package_rollback_available($package,$route);
        $request=trip_billing_package_request($heartbeat,$route);
        trip_billing_package_check_rollback_onec($package['docs'],$route['mode']['url'],$request);
        if (($details['rollback']??null)!=='onec') {
            $snapshot=$details['demoDraft']??[];
            if ($record['diadoc_status']==='saved' && (onec_data_guid($record['diadoc_id'])===null
                || trip_billing_diadoc_snapshot_box($snapshot)!==$package['box']
                || ($snapshot['recipientBox']??null)!==$package['recipient']
                || !isset($snapshot['filename'],$snapshot['sha256'],$snapshot['xmlHash'],$snapshot['grounds']))) {
                throw trip_billing_package_error('Не удалось подтвердить исходный черновик Диадока.');
            }
            $package['rollbackConsent']=TRIP_BILLING_PACKAGE_CONTRACT;
            $details['rollback']='diadoc';
            $keep();
            trip_billing_remove_diadoc_draft($record['diadoc_id'],$package['box'],$snapshot,$heartbeat);
            $details['rollback']='onec';
            $keep();
        }
        trip_billing_package_rollback_onec($package['docs'],$route['mode']['url'],$request,$keep,
            trip_billing_package_readback_enabled($route));
        $details['rollback']='done';
        $keep(['kind'=>'rollback','status'=>'done']);
    } catch (ApiError|IntegrationServiceError $error) {
        throw trip_billing_package_provider_error($client,$id,$token,$error);
    } finally {
        trip_billing_package_release($id,$token);
    }
    return trip_billing_present(trip_billing_draft($id,$client['id']));
}
