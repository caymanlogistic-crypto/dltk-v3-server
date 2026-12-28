<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripBillingDraftRecipient.php';

// A standalone draft keeps the actual 1C state ready, with both 1C identifiers NULL.
function trip_billing_unnumbered(array $record): bool {
    return ($record['onec_status']??null)==='ready'
        && in_array($record['diadoc_status']??null,['pending','saved','rejected'],true);
}

function trip_billing_existing_unnumbered_live(array $record,array $details): bool {
    return trip_billing_live_connection_available() && trip_billing_unnumbered($record) && $record['diadoc_status']==='saved'
        && onec_data_guid($record['diadoc_id']??null)!==null
        && ($record['onec_id']??null)===null && ($record['onec_number']??null)===null
        && !isset($details['combined']) && !isset($details['demoPayload'])
        && trip_billing_diadoc_snapshot_box($details['demoDraft']??[])===strtolower(runtime_config()['TRIP_BILLING_DIADOC_BOX_ID']);
}

function trip_billing_offline_party(string $resource,string $key): array {
    $prefix=client_invoice_onec_prefix();
    $row=wquery("SELECT payload FROM {$prefix}onec_data_records
        WHERE resource=? AND ref_key=? AND source_present=1 LIMIT 1",[$resource,$key])->fetch();
    $data=$row ? client_invoice_json($row) : [];
    if (($data['Ref_Key']??null)!==$key || !empty($data['DeletionMark']) || !empty($data['IsFolder'])) {
        throw new ApiError('billing_pdf','Проверьте реквизиты сторон в справочниках ЛК.',409);
    }
    return $data;
}

function trip_billing_unnumbered_print_data(array $details): array {
    $org=trip_billing_offline_party('organizations',$details['seller']);
    $seller=trip_billing_print_party($org,true);
    $buyer=trip_billing_print_party(trip_billing_offline_party('counterparties',$details['buyer']),false);
    foreach (['inn','kpp'] as $field) {
        if ($buyer[$field]!==($details['buyerDetails'][$field]??'')) {
            throw new ApiError('billing_pdf','Сверьте ИНН и КПП покупателя с карточкой счёта.',409);
        }
    }
    // Banks and signatories are absent from the LK reference export. Only use
    // approved local requisites tied to this particular seller and bank account.
    $path=private_dir().'/trip-client-billing-print.json';
    $profiles=is_readable($path) ? json_decode((string)file_get_contents($path),true,12) : [];
    $profile=$profiles[$seller['inn'].'-'.$seller['kpp']]??[];
    $form=$profile['forms'][$details['buyer']][$details['contract']??'']??null;
    $bank=$profile['bank']??[];
    if (!preg_match('/^\d{10}$/D',$seller['inn']) || !preg_match('/^\d{9}$/D',$seller['kpp'])
        || ($profile['inn']??null)!==$seller['inn'] || ($profile['kpp']??null)!==$seller['kpp']
        || !preg_match('/^\d{9}$/D',$bank['bik']??'') || !preg_match('/^\d{20}$/D',$bank['account']??'')
        || !preg_match('/^\d{20}$/D',$bank['correspondent']??'') || trim($bank['name']??'')===''
        || trim($profile['director']??'')==='' || trim($profile['accountant']??'')==='') {
        throw new ApiError('billing_pdf','Для поставщика нужно проверить банковские реквизиты и подписи в ЛК.',409);
    }
    $accountKey=onec_data_guid($org['ОсновнойБанковскийСчет_Key']??null);
    if ($accountKey!==null) {
        $account=trip_billing_offline_party('bankAccounts',$accountKey);
        if (($account['Owner']??null)!==$details['seller'] || ($account['НомерСчета']??null)!==$bank['account']) {
            throw new ApiError('billing_pdf','Проверьте основной счёт поставщика в ЛК.',409);
        }
    }
    $bank['recipient']=trim($org['НаименованиеПолное']??'') ?: $seller['name'];
    $data=['number'=>'','unnumbered'=>true,'date'=>$details['invoiceDate'],'bank'=>$bank,
        'seller'=>$seller,'buyer'=>$buyer,'director'=>$profile['director'],'accountant'=>$profile['accountant']]
        +trip_billing_local_print_lines($details);
    if ($form===null) throw new ApiError('billing_pdf','Для договора требуется проверенная форма счёта и УПД.',409);
    if (!is_array($form)) throw new ApiError('billing_pdf','Проверьте форму счёта по договору.',409);
    $agreement=trip_billing_offline_party('contracts',$details['contract']);
    $data=trip_billing_contract_form($data,$details,$form,$agreement);
    $exchange=$form['exchange']??[];
    $box=strtolower(runtime_config()['TRIP_BILLING_DIADOC_BOX_ID']);
    if (($form['box']??null)!==$box || !is_array($exchange) || trim($seller['phone'])===''
        || ($exchange['seller']??null)!==[$seller['inn'],$seller['kpp']]
        || ($exchange['buyer']??null)!==[$buyer['inn'],$buyer['kpp']]) {
        throw new ApiError('billing_pdf','Сверьте ящик и участников ЭДО по договору.',409);
    }
    if (!is_array($exchange['signatory']??null) || count($exchange['signatory'])!==3
        || !is_array($exchange['buyerBank']??null) || trim($exchange['position']??'')===''
        || trim($exchange['email']??'')==='' || trim($exchange['okpo']??'')==='') {
        throw new ApiError('billing_pdf','Проверьте реквизиты УПД по договору.',409);
    }
    $data['exchange']=$exchange;
    return $data;
}

/**
 * Enable the six-column print form only for an approved buyer and agreement.
 * The bank and signatories go through the same checks as the default form.
 */
function trip_billing_contract_form(array $data,array $details,array $form,array $agreement): array {
    $party=$data['buyer'];
    $date=workspace_contract_date($agreement['Дата']??null);
    if (($form['layout']??null)!=='contract-6' || !$date || !empty($agreement['DeletionMark'])
        || ($form['inn']??null)!==$party['inn'] || ($form['kpp']??null)!==$party['kpp']
        || ($agreement['Owner_Key']??null)!==$details['buyer']
        || ($agreement['Организация_Key']??null)!==$details['seller']
        || trim($agreement['Номер']??'')==='' || !$data['lines']
        || count($details['lines'])!==count($data['lines'])
        || trim($party['address'])==='' || !preg_match('/^\d{10}$/D',$party['inn'])
        || !preg_match('/^\d{9}$/D',$party['kpp']) || !is_array($form['units']??null)
        || count((array)$data['taxes'])!==1) {
        throw new ApiError('billing_pdf','Проверьте договор и реквизиты формы счёта.',409);
    }
    $data['layout']='contract-6';
    $data['contractNumber']=trim($agreement['Номер']);
    $data['contractDate']=(new DateTimeImmutable($date))->format('d.m.Y');
    $data['includesVat']=null;
    foreach ($data['lines'] as $i=>$line) {
        $code=$details['lines'][$i]['code']??'';
        $mode=$form['includesVat']??null;
        $includes=is_array($mode) ? ($mode[$code]??null) : $mode;
        if (!is_bool($includes) || ($data['includesVat']!==null && $includes!==$data['includesVat'])) {
            throw new ApiError('billing_pdf','Разделите услуги с разным порядком расчёта НДС и сверьте форму договора.',409);
        }
        $data['includesVat']=$includes;
        $quantity=client_invoice_quantity_thousandths((string)$line['quantity']);
        if ($code==='' || $quantity<=0 || ($form['units'][$code]??null)!=='шт') {
            throw new ApiError('billing_pdf','Сверьте единицу услуги в форме договора.',409);
        }
        $amount=$line['net']+($includes ? $line['vat'] : 0);
        $data['lines'][$i]['code']=$code;
        $data['lines'][$i]['unit']=$form['units'][$code];
        $price=intdiv($amount*1000+intdiv($quantity,2),$quantity);
        // Only a verified trip total may define a finer unit price for an unnumbered draft.
        $sourceTotal=$details['lines'][$i]['sourceGross']??null;
        $fromTrip=($data['unnumbered']??false)===true && $sourceTotal===$line['net']+$line['vat'];
        if (!$fromTrip && intdiv($price*$quantity+500,1000)!==$amount) {
            throw new ApiError('billing_pdf','Строка '.($i+1).'. Цена за единицу не даёт сумму услуги. Сверьте цену и количество.',
                409,['line'=>$i,'field'=>'price']);
        }
        $data['lines'][$i]['price']=$price;
        if ($fromTrip) $data['lines'][$i]['sourceGross']=$sourceTotal;
    }
    return $data;
}

// Persist the exact pair before talking to Diadoc. A retry must reuse file IDs, timestamps and both byte streams.
function trip_billing_pair_contents(array $documents): array {
    $items=[];
    foreach (['UniversalTransferDocument','ProformaInvoice'] as $i=>$type) {
        $attachment=$documents[$i]??[];
        $content=base64_decode($attachment['SignedContent']['Content']??'',true);
        if (($attachment['TypeNamedId']??null)!==$type || !is_string($content) || $content===''
            || ($attachment['WorkflowId']??null)!==[18,6][$i] || ($attachment['Function']??null)!==['СЧФДОП','default'][$i]
            || ($attachment['Version']??null)!==['utd970_05_03_01','v1'][$i]
            || array_keys($attachment['SignedContent']??[])!==['Content']
            || onec_data_guid($attachment['CustomDocumentId']??null)===null) {
            throw new ApiError('billing_pdf','Не удалось проверить состав черновика.',409);
        }
        $items[]=$content;
    }
    if (count($documents)!==2 || !array_is_list($documents) || !str_starts_with($items[0],'<?xml') || strlen($items[0])>1000000
        || !str_starts_with($items[1],'%PDF-') || strlen($items[1])>8000000 || !str_contains(substr($items[1],-1024),'%%EOF')
        || $documents[0]['CustomDocumentId']===$documents[1]['CustomDocumentId']
        || ($documents[1]['InitialDocumentIds']??null)!==[['MessageId'=>'','EntityId'=>$documents[0]['CustomDocumentId']]]) {
        throw new ApiError('billing_pdf','Проверьте счёт и УПД для Диадока.',409);
    }
    return $items;
}

function trip_billing_diadoc_grounds(mixed $metadata): ?string {
    if (!is_array($metadata)) return null;
    $grounds=null;
    foreach ($metadata as $field) {
        if (($field['Key']??null)!=='Grounds') continue;
        $value=$field['Value']??null;
        if ($grounds!==null || !is_string($value) || trim($value)==='') return null;
        $grounds=$value;
    }
    return $grounds;
}

function trip_billing_diadoc_addressed_details_match(array $draft,string $pdfId,mixed $grounds): bool {
    $bill=null;
    $titleId=null;
    foreach ($draft['Entities'] as $entry) {
        if (($entry['EntityId']??null)===$pdfId) {
            $bill=$entry['DocumentInfo']??null;
        } else {
            $titleId=$entry['EntityId']??null;
        }
    }
    if (!is_string($grounds) || !is_array($bill) || !is_string($titleId) || $titleId===$pdfId
        || ($bill['TypeNamedId']??null)!=='ProformaInvoice' || !empty($bill['IsDeleted'])
        || trip_billing_diadoc_grounds($bill['Metadata']??null)!==$grounds) return false;
    $links=$bill['InitialDocumentIds']??null;
    return is_array($links) && count($links)===1 && ($links[0]['EntityId']??null)===$titleId
        && in_array($links[0]['MessageId']??'', ['', $draft['MessageId']],true);
}

// A draft may have been edited in the web interface. Check its address and contents.
function trip_billing_check_pair(string $access,array $query,array $draft,array $hashes,?callable $readContent=null): bool {
    // Older single-PDF drafts have neither of the new digests. Never downgrade a partial pair.
    $legacy=!array_key_exists('pairHash',$hashes) && !array_key_exists('xmlHash',$hashes);
    $filename=$hashes['filename']??trip_billing_demo_diadoc_filename('');
    $pdfId=trip_billing_demo_diadoc_attachment($draft,$filename);
    $recipient=$hashes['recipientBox']??null;
    if (integration_diadoc_id($query['boxId'])===null || !trip_billing_demo_diadoc_clean_draft($draft,$query['boxId'],$recipient)
        || !empty($draft['DraftIsRecycled']) || ($draft['MessageId']??null)!==$query['messageId']
        || count($draft['Entities']??[])!==($legacy ? 1 : 2) || $pdfId===null
        || ($recipient!==null && !trip_billing_diadoc_addressed_details_match($draft,$pdfId,$hashes['grounds']??null))) return false;
    $readContent??=static fn(array $params): string=>integration_diadoc_request($access,'/V4/GetEntityContent',$params,null,true);
    $seen=[];
    foreach ($draft['Entities'] as $entry) {
        $id=$entry['EntityId']??null;
        if (($entry['EntityType']??'')!=='Attachment' || !is_string($id) || $id==='' || isset($seen[$id])) return false;
        $seen[$id]=true;
        $isBill=($entry['FileName']??'')===$filename;
        $type=$isBill ? 'ProformaInvoice' : 'UniversalTransferDocument';
        if ($legacy) $type='Nonformalized';
        if (isset($entry['TypeNamedId']) && $entry['TypeNamedId']!==$type) return false;
        $expected=$hashes[$isBill ? 'sha256' : 'xmlHash']??null;
        if (!is_string($expected)) return false;
        $bytes=$readContent($query+['entityId'=>$id]);
        if (!is_string($bytes) || !hash_equals($expected,hash('sha256',$bytes))) return false;
    }
    return true;
}

function trip_billing_pair_filename(array $documents): string {
    $fields=array_values(array_filter($documents[1]['Metadata']??[],
        static fn(array $field): bool=>($field['Key']??null)==='FileName'));
    $value=$fields[0]['Value']??null;
    if (count($fields)!==1 || !is_string($value) || !preg_match('/^[\pL\d .№_-]{1,120}\.pdf$/Du',$value)) {
        throw new ApiError('billing_pdf','Проверьте имя файла счёта в комплекте Диадока.',409);
    }
    return $value;
}

function trip_billing_draft_pair_payload(string $box,array $documents,?string $recipient): array {
    $payload=['FromBoxId'=>$box,'IsDraft'=>true,'StrictDraftValidation'=>true,'DocumentAttachments'=>$documents];
    if ($recipient!==null) {
        if (integration_diadoc_id($recipient)!==$recipient || $recipient===integration_diadoc_id($box)) {
            throw new ApiError('billing_pdf','Для сохранения нужен исходный ящик получателя.',409);
        }
        $payload['ToBoxId']=$recipient;
    }
    return $payload;
}

function trip_billing_post_pair(string $operation,array $documents,bool $lookup,string $box,?string $recipient,?callable $heartbeat=null): array {
    [$xml,$pdf]=trip_billing_pair_contents($documents);
    $payload=trip_billing_draft_pair_payload($box,$documents,$recipient);
    $grounds=trip_billing_diadoc_grounds($documents[1]['Metadata']??null);
    if ($recipient!==null && $grounds===null) {
        throw new ApiError('billing_pdf','Для сохранения нужно основание из договора.',409);
    }
    $access=integration_diadoc_access(true);
    if ($heartbeat!==null) $heartbeat();
    try {
        $answer=integration_diadoc_request($access,'/V3/PostMessage',['operationId'=>$operation],$payload);
    } catch (IntegrationServiceError $error) {
        if (!$lookup && in_array($error->httpStatus,[400,401,403,405,415,422],true)) {
            return ['status'=>'rejected'];
        }
        throw $error;
    }
    $id=onec_data_guid($answer['MessageId']??null);
    if ($id===null) return ['status'=>'pending'];
    $query=['boxId'=>$box,'messageId'=>$id];
    if ($heartbeat!==null) $heartbeat();
    $stored=integration_diadoc_request($access,'/V6/GetMessage',$query);
    $expected=['sha256'=>hash('sha256',$pdf),'xmlHash'=>hash('sha256',$xml),'recipientBox'=>$recipient,'grounds'=>$grounds,
        'filename'=>trip_billing_pair_filename($documents)];
    if (!trip_billing_check_pair($access,$query,$stored,$expected,trip_billing_pair_reader($access,$heartbeat))) {
        return ['status'=>'pending'];
    }
    return ['status'=>'saved','id'=>$id];
}

function trip_billing_pair_reader(string $access,?callable $heartbeat): ?Closure {
    return $heartbeat===null ? null : static function(array $params) use ($access,$heartbeat): string {
        $heartbeat();
        return integration_diadoc_request($access,'/V4/GetEntityContent',$params,null,true);
    };
}

function trip_billing_check_unnumbered_state(array $record,array $details): void {
    if (trip_billing_live_scoped() && trip_billing_package_selected($record,$details)) {
        throw new ApiError('billing_confirmation','Подключение изменилось. Откройте счёт заново.',409);
    }
    if ((!trip_billing_diadoc_only() && !trip_billing_existing_unnumbered_live($record,$details))
        || $record['onec_status']!=='ready' || $record['onec_id']!==null
        || $record['onec_number']!==null || isset($details['demoPayload']) || isset($details['onecSource'])
        || isset($details['onecIssueProof']) || !empty($details['discarded']) || isset($details['rollback'])) {
        throw new ApiError('billing_unavailable','Для счёта требуется исходное подключение.',409);
    }
    if ($record['diadoc_status']==='saved') return;
    if (!in_array($record['diadoc_status'],['ready','pending','rejected'],true) || $record['diadoc_id']!==null) {
        throw new ApiError('billing_pending','Сверьте состояние черновика в Диадоке.',409);
    }
    if ($record['busy']) throw new ApiError('billing_pending','Сохранение уже выполняется.',409);
}

function trip_billing_unnumbered_confirmation(array $record,array $input): string {
    if (($input['confirmed']??false)!==true || !is_array($input['confirmedTotals']??null)) {
        throw new ApiError('billing_confirmation','Подтвердите дату и сумму черновика Диадока.',409);
    }
    trip_billing_verify_confirmed_totals($record,$input['confirmedTotals']);
    $date=trip_billing_invoice_date($input['invoiceDate']??null);
    if (!$date) throw new ApiError('invalid_billing_date','Укажите дату счёта.',400,['field'=>'invoiceDate']);
    return $date;
}

function trip_billing_addressed_snapshot(string $box,string $recipient,string $grounds,string $digest,string $xml,string $pdf): array {
    // The old release requires the legacy 'box' field before retry, PDF reads or removal.
    // Keep it absent so a rollback of the application cannot replay this addressless.
    return ['fromBox'=>$box,'recipientBox'=>$recipient,'grounds'=>$grounds,'pairHash'=>$digest,
        'sha256'=>hash('sha256',$pdf),'xmlHash'=>hash('sha256',$xml),'created'=>time()];
}

function trip_billing_save_unnumbered(array $table,array $client,int $id,array $input): array {
    $initial=trip_billing_draft($id,$client['id']);
    trip_billing_revision($initial,$input);
    $details=trip_billing_details($initial);
    trip_billing_check_unnumbered_state($initial,$details);
    if ($initial['diadoc_status']==='saved') return trip_billing_present($initial);

    $box=strtolower(runtime_config()['TRIP_BILLING_DIADOC_BOX_ID']);
    $route=null;
    $date=null;
    if ($initial['diadoc_status']==='ready') {
        $date=trip_billing_unnumbered_confirmation($initial,$input);
        // Keep external reads outside the transaction that reserves the services.
        $route=trip_billing_resolve_draft_recipient($details,$box);
    }
    [$record,$token,$documents,$recipient]=workspace_transaction(static function() use ($table,$client,$id,$input,$box,$route,$date): array {
        wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$client['id']]);
        $record=trip_billing_draft($id,$client['id'],true);
        trip_billing_revision($record,$input);
        $details=trip_billing_details($record);
        trip_billing_check_unnumbered_state($record,$details);
        if ($record['diadoc_status']==='saved') return [$record,null,null,null];
        if (trip_billing_unnumbered($record)) {
            $attachment=$details['demoDraft']??[];
            $recipient=$attachment['recipientBox']??null;
            if (trip_billing_diadoc_snapshot_box($attachment)!==$box || !preg_match('/^[a-f0-9]{64}$/D',$attachment['sha256']??'')) {
                throw new ApiError('billing_pdf','Для повтора нужен исходный ящик Диадока.',409);
            }
            $digest=$attachment['pairHash']??'';
            if (!preg_match('/^[a-f0-9]{64}$/D',$digest)) {
                throw new ApiError('billing_pdf','Исходный комплект счёта и УПД отсутствует. Сверьте черновик.',409);
            }
            if ($record['diadoc_status']==='pending' && time()-(int)($attachment['created']??0)>3600) {
                throw new ApiError('billing_pending','Сверьте результат в Диадоке. Время безопасного повтора истекло.',409);
            }
            $path=private_dir().'/trip-diadoc-only-'.$digest.'.json';
            $snapshot=is_file($path) ? file_get_contents($path,false,null,0,12000001) : false;
            if (!is_string($snapshot) || !hash_equals($digest,hash('sha256',$snapshot))) {
                throw new ApiError('billing_pdf','Для повтора нужен исходный комплект черновика.',409);
            }
            $documents=json_decode($snapshot,true,12,JSON_THROW_ON_ERROR);
            [$xml,$pdf]=trip_billing_pair_contents($documents);
            if (!hash_equals($attachment['sha256'],hash('sha256',$pdf)) || !hash_equals($attachment['xmlHash'],hash('sha256',$xml))
                || ($recipient!==null && ($attachment['grounds']??'')!==trip_billing_diadoc_grounds($documents[1]['Metadata']??null))) {
                throw new ApiError('billing_pdf','Сверьте исходные файлы черновика.',409);
            }
        } else {
            if ($route===null || $date===null) {
                throw new ApiError('stale_invoice','Черновик изменился. Откройте актуальную версию.',409);
            }
            if (trip_billing_validate_to_issue($table,$client,$record)!==null) {
                return [trip_billing_draft($id,$client['id']),null,null,null];
            }
            trip_billing_reserve($record);
            $details['invoiceDate']=$date;
            $data=trip_billing_unnumbered_print_data($details);
            $data['exchange']['sender']=$route['sender'];
            $data['exchange']['recipient']=$route['recipient'];
            $recipient=$route['box'];
            $snapshot=trip_billing_print_render($data,true);
            $documents=json_decode($snapshot,true,12);
            if (!is_array($documents) || strlen($snapshot)>12000000) {
                throw new ApiError('billing_pdf','Проверьте данные счёта и УПД.',409);
            }
            [$xml,$pdf]=trip_billing_pair_contents($documents);
            $grounds=trip_billing_diadoc_grounds($documents[1]['Metadata']??null);
            if ($grounds===null) throw new ApiError('billing_pdf','Проверьте основание из договора.',409);
            $digest=hash('sha256',$snapshot);
            integrations_write_private(private_dir().'/trip-diadoc-only-'.$digest.'.json',$snapshot);
            $details['demoDraft']=trip_billing_addressed_snapshot($box,$recipient,$grounds,$digest,$xml,$pdf);
            wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[wjson($details),$id]);
        }
        $token=bin2hex(random_bytes(16));
        wquery("UPDATE trip_client_billing SET diadoc_status='pending',lease_token=?,lease_until=UTC_TIMESTAMP(6)+INTERVAL 90 SECOND
            WHERE draft_id=?",[$token,$id]);
        return [$record,$token,$documents,$recipient];
    },true);
    if ($token===null) {
        if ($record['diadoc_status']==='saved') return trip_billing_present($record);
        throw new ApiError('billing_requisites_changed','Реквизиты изменились. Проверьте их ещё раз.',409,
            ['draft'=>trip_billing_present($record)]);
    }
    try {
        // Use the immutable local request, never a document number or a client-supplied filename.
        $operation=$documents[0]['CustomDocumentId'];
        $result=trip_billing_post_pair($operation,$documents,$record['diadoc_status']==='pending',$box,$recipient);
        $current=workspace_transaction(static function() use ($client,$id,$token,$result): array {
            $locked=trip_billing_lease_record($client,$id,$token);
            if ($result['status']==='rejected') {
                // Only a definitive rejection on the first attempt is editable. Lost replies keep their reservation.
                $details=trip_billing_details($locked);
                unset($details['demoDraft']);
                wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
                wquery('UPDATE client_invoice_drafts SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
                    [wjson($details),$id]);
                workspace_audit(['row'=>$client['id'],'label'=>'Черновик счёта №'.$id,'category'=>'client_invoice',
                    'action'=>'trip_invoice_diadoc','after'=>['status'=>'rejected','standalone'=>true]]);
                wquery("UPDATE trip_client_billing SET diadoc_status='ready',lease_token=NULL,lease_until=NULL WHERE draft_id=?",[$id]);
                return trip_billing_draft($id,$client['id']);
            }
            return trip_billing_record_result($client,$id,'diadoc',$result,false);
        },true);
        if ($result['status']==='rejected') {
            throw new ApiError('billing_provider','Диадок отклонил комплект. Исправьте или удалите черновик в ЛК.',409,
                ['draft'=>trip_billing_present($current)]);
        }
        return trip_billing_present($current);
    } catch (IntegrationServiceError $error) {
        wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=? AND lease_token=?',[$id,$token]);
        throw new ApiError('billing_provider','Диадок не подтвердил сохранение. Проверьте черновик ещё раз.',503,
            ['draft'=>trip_billing_present(trip_billing_draft($id,$client['id']))]);
    } catch (Throwable $error) {
        wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=? AND lease_token=?',[$id,$token]);
        throw $error;
    }
}
