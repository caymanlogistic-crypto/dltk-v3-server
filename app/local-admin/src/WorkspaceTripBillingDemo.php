<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/IntegrationOnec.php';
require_once __DIR__.'/IntegrationDiadoc.php';
require_once __DIR__.'/WorkspaceTripBillingPrint.php';

// Keep one approved base URL throughout issuance, printing and rollback.
function trip_billing_onec_route(): array {
    static $route=null;
    if ($route!==null) return $route;
    if (!trip_billing_onec_enabled()) {
        throw new ApiError('billing_unavailable','Подключение для выставления счетов отключено.',503);
    }
    $provider=trip_billing_live_connection_available() ? INTEGRATION_ONEC_LIVE_PROVIDER : 'onec-demo';
    $keys=integrations_enabled_keys($provider);
    $mode=trip_billing_onec_parameters($provider,$keys);
    return $route=['keys'=>$keys,'mode'=>$mode,'source'=>trip_billing_onec_source($provider,$mode['url'])];
}

function trip_billing_onec_parameters(string $provider,array $keys): array {
    // The integration checker can use a default URL. Issuance needs the saved publication.
    if ($provider===INTEGRATION_ONEC_LIVE_PROVIDER) {
        $url=$keys['apiUrl']??null;
        if (!is_string($url) || trim($url)==='') {
            throw new ApiError('billing_configuration','В «Интеграциях» заполните «Адрес OData» для 1С ДЛТК (Боевая).',503);
        }
        if (integration_onec_live_url_normalize($url)===integration_onec_live_url_normalize(INTEGRATION_ONEC_URL)) {
            throw new ApiError('billing_configuration','В «Интеграциях» для боевой 1С указан адрес демобазы.',503);
        }
    }
    return integration_onec_parameters($provider,$keys);
}

function trip_billing_onec_source(string $provider,string $url): string {
    return $provider==='onec-demo' ? 'onec-demo' : $provider.':'.hash('sha256',$url);
}

function trip_billing_same_source(array $details,string $source): bool {
    // All snapshots made before the live switch originated in the demo database.
    return ($details['onecSource']??'onec-demo')===$source;
}

function trip_billing_require_source(array $details): void {
    if (!is_array($details['demoPayload']??null) || !trip_billing_same_source($details,trip_billing_onec_route()['source'])) {
        throw new ApiError('billing_unavailable','Счёт относится к другой базе 1С. Проверьте подключение.',409);
    }
}

// Incoming supplier invoices still use the separate demo publication.
function trip_billing_demo_onec_request(
    string $method,string $url,?array $payload=null,?string $version=null,int $responseLimit=2000000
): array {
    $route=['keys'=>integrations_enabled_keys('onec-demo'),'mode'=>integration_onec_parameters()];
    return trip_billing_onec_http($route,$method,$url,$payload,$version,$responseLimit);
}

function trip_billing_onec_request(
    string $method,string $url,?array $payload=null,?string $version=null,int $responseLimit=2000000
): array {
    return trip_billing_onec_http(trip_billing_onec_route(),$method,$url,$payload,$version,$responseLimit);
}

function trip_billing_onec_http(
    array $route,string $method,string $url,?array $payload,?string $version,int $responseLimit
): array {
    $keys=$route['keys'];
    $mode=$route['mode'];
    if (!str_starts_with($url,$mode['url'])) {
        throw new LogicException('Invoice request outside the selected 1C publication.');
    }
    $proxy=$mode['proxyPort']??null;
    $direct=$mode['transport']==='direct';
    if (!$direct && ($mode['transport']!=='vpn' || $proxy===null)) {
        throw new IntegrationServiceError('configuration','Маршрут к 1С не настроен.');
    }
    $body='';
    $headers=['Accept: application/json'];
    $etag=null;
    $hasEtag=false;
    if ($method==='PATCH') $headers[]='Prefer: return=representation';
    if ($version!==null) {
        if (!preg_match('~^[A-Za-z0-9+/=]{4,128}$~D',$version)) throw new LogicException('Invalid 1C data version');
        $headers[]='If-Match: '.$version;
    }
    $options=[
        CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
        CURLOPT_USERNAME=>$keys['login'], CURLOPT_PASSWORD=>$keys['password'],
        CURLOPT_PROXY=>$direct ? '' : 'http://127.0.0.1:'.$proxy, CURLOPT_NOPROXY=>$direct ? '*' : '',
        CURLOPT_HTTPPROXYTUNNEL=>!$direct, CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>22,
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_HEADERFUNCTION=>static function($handle,string $line) use (&$etag,&$hasEtag): int {
            if (str_starts_with($line,'HTTP/')) {
                $etag=null;
                $hasEtag=false;
            }
            if (strncasecmp($line,'ETag:',5)===0) {
                $etag=preg_match('~^ETag:\s*"([A-Za-z0-9+/=]{4,128})"\s*$~iD',$line,$match) ? $match[1] : null;
                $hasEtag=true;
            }
            return strlen($line);
        },
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body,$responseLimit): int {
            if (strlen($body)+strlen($chunk)>$responseLimit) return 0;
            $body.=$chunk;
            return strlen($chunk);
        },
    ];
    if (isset($mode['caFile'])) $options[CURLOPT_CAINFO]=$mode['caFile'];
    if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
    if ($payload!==null) {
        $headers[]='Content-Type: application/json; charset=utf-8';
        $options[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    } elseif ($method==='POST') {
        $headers[]='Content-Length: 0';
        $options[CURLOPT_POSTFIELDS]='';
    }
    $options[CURLOPT_HTTPHEADER]=$headers;
    $handle=curl_init($url);
    if ($handle===false || !curl_setopt_array($handle,$options) || !curl_exec($handle)) {
        throw new IntegrationServiceError('unavailable','1С не подтвердила результат запроса.');
    }
    $data=json_decode($body,true);
    return ['http'=>curl_getinfo($handle,CURLINFO_RESPONSE_CODE),'data'=>is_array($data) ? $data : [],
        'etag'=>$etag,'hasEtag'=>$hasEtag,'emptyBody'=>$body===''];
}

function trip_billing_onec_url(?string $ref=null): string {
    return trip_billing_onec_resource_url(trip_billing_onec_route()['mode']['url'],$ref);
}

function trip_billing_onec_resource_url(string $base,?string $ref=null): string {
    $collection=$base.rawurlencode(INTEGRATION_ONEC_RESOURCES['outgoing'][0]);
    if ($ref!==null) {
        if (onec_data_guid($ref)!==$ref) throw new LogicException('Invalid 1C reference');
        $collection.="(guid'$ref')";
    }
    return $collection.'?$format=json';
}

function trip_billing_demo_onec_payload(string $ref,string $date,array $details,bool $live=false): array {
    $items=[];
    foreach ($details['lines'] as $index=>$line) {
        $totals=client_invoice_totals([$line]);
        if ($totals===null) throw new LogicException('Unpriced invoice line');
        $items[]=['LineNumber'=>(string)($index+1),'Номенклатура'=>$line['product'],
            'Номенклатура_Type'=>'StandardODATA.Catalog_Номенклатура','Содержание'=>$line['text'],
            'Количество'=>(float)$line['quantity'],'Цена'=>workspace_trip_amount_minor($line['price'])/100,
            'Сумма'=>workspace_trip_amount_minor($totals['net'])/100,
            'СуммаНДС'=>workspace_trip_amount_minor($totals['vat'])/100,
            'СтавкаНДС'=>$line['vat']==='none' ? 'БезНДС' : 'НДС'.$line['vat']];
    }
    $total=client_invoice_totals($details['lines']);
    $comment=($live ? 'ЛК ДЛТК · ' : 'ЛК ДЛТК · ТЕСТ · ').$ref;
    return ['Ref_Key'=>$ref,'Date'=>$date,'Комментарий'=>$comment,'Posted'=>false,
        'Организация_Key'=>$details['seller'],'Контрагент_Key'=>$details['buyer'],
        'ДоговорКонтрагента_Key'=>$details['contract'],'ВалютаДокумента_Key'=>$details['currency'],
        'СуммаВключаетНДС'=>false,'КурсВзаиморасчетов'=>1,'КратностьВзаиморасчетов'=>1,
        'ВидОперации'=>'ТоварыИУслуги','СуммаДокумента'=>workspace_trip_amount_minor($total['gross'])/100,
        'Товары'=>$items];
}

function trip_billing_demo_onec_matches(array $data,array $payload): bool {
    foreach (['Ref_Key','Date','Комментарий','Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key',
        'ВалютаДокумента_Key','СуммаВключаетНДС'] as $key) {
        if (($data[$key]??null)!==$payload[$key]) return false;
    }
    if (workspace_trip_amount_minor($data['СуммаДокумента']??null)!==workspace_trip_amount_minor($payload['СуммаДокумента'])) {
        return false;
    }
    $items=$data['Товары']??[];
    if (!is_array($items) || !array_is_list($items) || count($items)!==count($payload['Товары'])) return false;
    foreach ($payload['Товары'] as $index=>$line) {
        $actual=$items[$index];
        if (!is_array($actual)) return false;
        foreach (['Содержание','СтавкаНДС','Номенклатура'] as $field) {
            if (($actual[$field]??null)!==$line[$field]) return false;
        }
        foreach (['Количество','Цена','Сумма','СуммаНДС'] as $field) {
            if ((float)($actual[$field]??NAN)!==(float)$line[$field]) return false;
        }
    }
    return true;
}

function trip_billing_demo_onec(array $payload,bool $lookup,?callable $beforeCreate=null): array {
    $ref=$payload['Ref_Key'];
    $url=trip_billing_onec_url($ref);
    $read=trip_billing_onec_request('GET',$url);
    $created=null;
    if ($read['http']===404) {
        // After a timeout, a live retry can only look up the original Ref_Key.
        if ($lookup && trip_billing_live_enabled()) return ['status'=>'pending'];
        if ($beforeCreate!==null) $beforeCreate();
        $created=trip_billing_onec_request('POST',trip_billing_onec_url(),$payload);
        $read=trip_billing_onec_request('GET',$url);
        if (!$lookup && $read['http']===404 && in_array($created['http'],[400,401,403,405,415,422],true)) {
            return ['status'=>'rejected'];
        }
    }
    $invoice=$read['data']??[];
    if ($read['http']!==200 || !trip_billing_demo_onec_matches($invoice,$payload)
        || ($invoice['Posted']??null)!==false || ($invoice['DeletionMark']??null)!==false
        || !is_string($invoice['Number']??null) || $invoice['Number']==='') {
        return ['status'=>'pending'];
    }
    $result=['status'=>'saved','id'=>$ref,'number'=>$invoice['Number']];
    // A lookup after a timeout proves existence, but cannot prove who last edited the document.
    $proof=trip_billing_onec_issue_proof($created,$invoice,$payload);
    if ($proof!==null) {
        $proof['publication']=hash('sha256',trip_billing_onec_route()['mode']['url']);
        $result['issueProof']=$proof;
    }
    return $result;
}

function trip_billing_demo_pdf(array $record): string {
    $ref=$record['onec_id'];
    if (onec_data_guid($ref)!==$ref) throw new LogicException('Invalid printable reference');
    $file=private_dir().'/trip-billing-demo-'.$ref.'.pdf';
    $lock=fopen($file.'.lock','c+b');
    if ($lock===false || !flock($lock,LOCK_EX)) throw new RuntimeException('Cannot lock invoice PDF');
    try {
        $exists=is_file($file);
        if (!$exists && isset(trip_billing_details($record)['demoDraft'])) {
            throw new ApiError('billing_pdf','Для повтора нужен исходный PDF этого счёта.',409);
        }
        $pdf=$exists ? file_get_contents($file,false,null,0,8000001) : trip_billing_print_render(trip_billing_print_data($record));
        if (!is_string($pdf) || !str_starts_with($pdf,'%PDF-') || strlen($pdf)>8000000
            || !str_contains(substr($pdf,-1024),'%%EOF')) {
            throw new ApiError('billing_pdf','Не удалось получить PDF этого счёта.',409);
        }
        if (!$exists) integrations_write_private($file,$pdf);
        return $pdf;
    } finally { fclose($lock); }
}

function trip_billing_demo_diadoc(string $ref,string $number,string $pdf,bool $lookup,string $box): array {
    $access=integration_diadoc_access(true);
    $file=trip_billing_demo_diadoc_filename($number);
    $payload=['FromBoxId'=>$box,'IsDraft'=>true,'DocumentAttachments'=>[[
        'TypeNamedId'=>'Nonformalized','SignedContent'=>['Content'=>base64_encode($pdf)],
        'Metadata'=>[['Key'=>'FileName','Value'=>$file]],
    ]]];
    try {
        $draft=integration_diadoc_request($access,'/V3/PostMessage',['operationId'=>'dltk-billing-demo-'.$ref],$payload);
    } catch (IntegrationServiceError $error) {
        if (!$lookup && in_array($error->httpStatus,[400,401,403,405,415,422],true)) {
            return ['status'=>'rejected'];
        }
        throw $error;
    }
    $id=onec_data_guid($draft['MessageId']??null);
    if ($id===null) return ['status'=>'pending'];
    $query=['boxId'=>$box,'messageId'=>$id];
    $stored=integration_diadoc_request($access,'/V6/GetMessage',$query);
    if (!trip_billing_demo_diadoc_clean_draft($stored,$box) || !empty($stored['DraftIsRecycled'])) {
        return ['status'=>'pending'];
    }
    $entityId=trip_billing_demo_diadoc_attachment($stored,$file);
    if ($entityId===null) return ['status'=>'pending'];
    $content=integration_diadoc_request($access,'/V4/GetEntityContent',$query+['entityId'=>$entityId],null,true);
    if ($content!==$pdf) return ['status'=>'pending'];
    return ['status'=>'saved','id'=>$id];
}

function trip_billing_demo_diadoc_filename(string $number): string {
    if ($number==='') return 'Счёт.pdf';
    return 'Счёт '.preg_replace('/[^\p{L}\d.-]+/u','-',trim($number)).'.pdf';
}

function trip_billing_demo_diadoc_attachment(array $draft,string $filename): ?string {
    $entities=array_values(array_filter($draft['Entities']??[],static fn(array $entity): bool=>
        ($entity['EntityType']??'')==='Attachment' && ($entity['FileName']??'')===$filename));
    $id=$entities[0]['EntityId']??null;
    return count($entities)===1 && is_string($id) && $id!=='' ? $id : null;
}

function trip_billing_diadoc_snapshot_box(array $snapshot): ?string {
    if (!array_intersect_key($snapshot,['fromBox'=>true,'recipientBox'=>true,'grounds'=>true])) {
        return onec_data_guid($snapshot['box']??null);
    }
    if (array_key_exists('box',$snapshot)) return null;
    $box=onec_data_guid($snapshot['fromBox']??null);
    $recipient=$snapshot['recipientBox']??null;
    return $box!==null && is_string($recipient) && integration_diadoc_id($recipient)===$recipient
        && integration_diadoc_id($box)!==$recipient ? $box : null;
}

function trip_billing_demo_diadoc_pdf_ready(array $record,array $details): bool {
    $source=trip_billing_unnumbered($record)
        ? $record['onec_number']===null && $record['onec_id']===null
        : $record['onec_status']==='saved' && !empty($record['onec_number']);
    return $source && $record['diadoc_status']==='saved' && empty($details['rollback'])
        && onec_data_guid($record['diadoc_id'])!==null
        && trip_billing_diadoc_snapshot_box($details['demoDraft']??[])!==null
        && preg_match('/^[a-f0-9]{64}$/D',(string)($details['demoDraft']['sha256']??''))===1;
}

function trip_billing_demo_diadoc_pdf(array $record): array {
    $details=trip_billing_details($record);
    $unavailable='В Диадоке нет сохранённого черновика этого счёта.';
    if (!trip_billing_demo_diadoc_pdf_ready($record,$details)) {
        throw new ApiError('not_found',$unavailable,404);
    }
    $box=trip_billing_diadoc_snapshot_box($details['demoDraft']);
    $query=['boxId'=>$box,'messageId'=>$record['diadoc_id']];
    $name=$details['demoDraft']['filename']??trip_billing_demo_diadoc_filename($record['onec_number']??'');
    try {
        $access=integration_diadoc_access(true);
        $draft=integration_diadoc_request($access,'/V6/GetMessage',$query);
        if (!trip_billing_demo_diadoc_clean_draft($draft,$box,$details['demoDraft']['recipientBox']??null) || !empty($draft['DraftIsRecycled'])) {
            throw new ApiError('not_found',$unavailable,404);
        }
        $entityId=trip_billing_demo_diadoc_attachment($draft,$name);
        if ($entityId===null) throw new ApiError('not_found','PDF счёта отсутствует в черновике Диадока.',404);
        $pdf=integration_diadoc_request($access,'/V4/GetEntityContent',$query+['entityId'=>$entityId],null,true);
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus===404) throw new ApiError('not_found',$unavailable,404);
        throw new ApiError('billing_pdf','Диадок не открыл счёт. Попробуйте ещё раз.',503);
    }
    if (strlen($pdf)>8000000 || !str_starts_with($pdf,'%PDF-')
        || !hash_equals($details['demoDraft']['sha256'],hash('sha256',$pdf))) {
        throw new ApiError('billing_pdf','PDF в черновике Диадока отличается от сохранённого счёта.',409);
    }
    return [$name,$pdf];
}

function trip_billing_demo_diadoc_clean_draft(array $draft,string $box,mixed $recipient=null): bool {
    $sender=integration_diadoc_id($box);
    $expected=integration_diadoc_id($recipient);
    $to=$draft['ToBoxId']??'';
    $sameRecipient=$recipient===null ? $to===''
        : $expected!==null && $expected!==$sender && integration_diadoc_id($to)===$expected;
    return $sender!==null && $sameRecipient && ($draft['IsDraft']??false)===true
        && empty($draft['DraftIsTransformedToMessageIdList']) && empty($draft['DraftIsTransformedToMessageId'])
        && integration_diadoc_id($draft['FromBoxId']??null)===$sender;
}

function trip_billing_remove_diadoc_draft(?string $ref,?string $box,?array $pair=null,?callable $heartbeat=null): void {
    if ($ref===null) return;
    if ($box===null) throw new LogicException('Missing saved draft box');
    $access=integration_diadoc_access(true);
    $query=['boxId'=>$box,'messageId'=>$ref];
    if ($heartbeat!==null) $heartbeat();
    $draft=integration_diadoc_request($access,'/V6/GetMessage',$query);
    $recipient=$pair['recipientBox']??null;
    if (trip_billing_demo_diadoc_clean_draft($draft,$box,$recipient)) {
        if (empty($draft['DraftIsRecycled'])) {
            if ($pair!==null && !trip_billing_check_pair($access,$query,$draft,$pair,trip_billing_pair_reader($access,$heartbeat))) {
                throw new ApiError('billing_rollback','Счёт или УПД изменились в Диадоке. Сверьте черновик.',409);
            }
            $url=INTEGRATION_DIADOC_API.'/RecycleDraft?'.http_build_query(['boxId'=>$box,'draftId'=>$ref]);
            if ($heartbeat!==null) $heartbeat();
            integration_diadoc_http($url,['Authorization: Bearer '.$access,'Accept: application/json'],'');
            if ($heartbeat!==null) $heartbeat();
            $draft=integration_diadoc_request($access,'/V6/GetMessage',$query);
        }
        if (trip_billing_demo_diadoc_clean_draft($draft,$box,$recipient) && ($draft['DraftIsRecycled']??false)===true) return;
    }
    throw new ApiError('billing_rollback','Диадок не подтвердил удаление исходного неотправленного черновика.',409);
}

// OData adds fields to the document. Compare every field *sent* by the LK, including
// the line order, before either mutation. 1C can return decimal numbers as strings.
function trip_billing_onec_snapshot_matches(array $invoice,array $snapshot): bool {
    if (array_is_list($snapshot) && (!array_is_list($invoice) || count($invoice)!==count($snapshot))) return false;
    foreach ($snapshot as $field=>$expected) {
        $actual=$invoice[$field]??null;
        if (is_array($expected)) {
            if (!is_array($actual) || !trip_billing_onec_snapshot_matches($actual,$expected)) return false;
        } elseif (is_int($expected) || is_float($expected)) {
            if (!is_numeric($actual) || (float)$actual!==(float)$expected) return false;
        } elseif ($field==='LineNumber' && is_int($actual)) {
            if ((string)$actual!==$expected) return false;
        } elseif ($actual!==$expected) {
            return false;
        }
    }
    return true;
}

// The GET includes 1C defaults absent from the LK payload (including the bank account).
// Object key order and OData transport annotations are immaterial. Line order is significant.
function trip_billing_onec_document_hash(array $invoice,array $payload): string {
    unset($invoice['DataVersion'],$invoice['DeletionMark']);
    $normalize=static function(array $fields,array $schema) use (&$normalize): array {
        if (!array_is_list($fields)) ksort($fields,SORT_STRING);
        foreach ($fields as $name=>$value) {
            if (is_string($name) && (str_starts_with($name,'odata.') || str_starts_with($name,'@odata.'))) {
                unset($fields[$name]);
            } elseif (is_array($value)) {
                $fields[$name]=$normalize($value,$schema[$name]??[]);
            } elseif (isset($schema[$name]) && (is_int($schema[$name]) || is_float($schema[$name]) || $name==='LineNumber')) {
                // Already validated against the original numeric value, including 1C numeric strings.
                $fields[$name]=$schema[$name];
            }
        }
        return $fields;
    };
    return hash('sha256',json_encode($normalize($invoice,$payload),JSON_THROW_ON_ERROR));
}

function trip_billing_onec_write_version(array $response): ?string {
    $version=$response['data']['DataVersion']??$response['etag']??null;
    if (!is_string($version) || !preg_match('~^[A-Za-z0-9+/=]{4,128}$~D',$version)
        || ($response['etag']??$version)!==$version) return null;
    return $version;
}

function trip_billing_onec_issue_proof(?array $created,array $invoice,array $payload): ?array {
    if (($created['http']??null)!==201) return null;
    $version=trip_billing_onec_write_version($created);
    if ($version===null || $version!==($invoice['DataVersion']??null)
        || ($created['data']['Ref_Key']??null)!==$payload['Ref_Key']
        || ($invoice['Posted']??null)!==false || ($invoice['DeletionMark']??null)!==false
        || !trip_billing_onec_snapshot_matches($invoice,$payload)
        || !trip_billing_onec_snapshot_matches($invoice,$created['data'])) return null;
    return ['version'=>$version,'hash'=>trip_billing_onec_document_hash($invoice,$payload)];
}

function trip_billing_onec_rollback_origin(array $record): array {
    $details=trip_billing_details($record);
    $payload=$details['demoPayload']??[];
    $ref=$record['onec_id'];
    if (!$ref || onec_data_guid($ref)!==$ref || $ref!==$record['request_key'] || $ref!==($payload['Ref_Key']??null)
        || !in_array($payload['Комментарий']??null,['ЛК ДЛТК · '.$ref,'ЛК ДЛТК · ТЕСТ · '.$ref],true)
        || !is_string($record['onec_number']) || trim($record['onec_number'])==='') {
        throw new ApiError('billing_rollback','Не удалось сверить исходный счёт 1С с заявкой ЛК.',409);
    }
    if (isset($details['rollback']) && ($details['rollbackConsent']??null)!==TRIP_BILLING_PHYSICAL_DELETE) {
        throw new ApiError('billing_rollback','Откат начат в старой версии. Сверьте счёт вручную в 1С.',409);
    }
    $proof=$details['onecIssueProof']??null;
    $original=$proof['version']??null;
    $attempt=$details['onecDeleteVersion']??null;
    $markReceipt=$details['onecMarkVersion']??null;
    if (!is_string($original) || !preg_match('~^[A-Za-z0-9+/=]{4,128}$~D',$original)
        || !is_string($proof['hash']??null) || !preg_match('~^[a-f0-9]{64}$~D',$proof['hash'])
        || ($markReceipt!==null && (!is_string($markReceipt) || $markReceipt===$original
            || !preg_match('~^[A-Za-z0-9+/=]{4,128}$~D',$markReceipt)))
        || (($markReceipt!==null || $attempt!==null) && ($details['rollback']??null)!=='onec')
        || ($attempt!==null && $attempt!==$markReceipt)) {
        throw new ApiError('billing_rollback','Нет подтверждённой версии счёта при создании. Автоматическое удаление заблокировано.',409);
    }
    return [$payload,$proof,$attempt,$markReceipt];
}

// GET followed by PATCH/DELETE cannot enforce concurrency on a publication which ignores If-Match.
// An operator must attest BOTH verbs for this exact OData publication outside the billing flow.
function trip_billing_require_conditional_rollback(array $record,string $base): void {
    [, $proof]=trip_billing_onec_rollback_origin($record);
    $publication=hash('sha256',$base);
    $approved=runtime_config()['TRIP_BILLING_IF_MATCH_SHA256']??null;
    if (($proof['publication']??null)!==$publication || $approved!==$publication) {
        throw new ApiError('billing_rollback','Для этой базы 1С не подтверждена защита от одновременных изменений. Откат недоступен.',409);
    }
}

function trip_billing_check_issued_invoice(array $record,string $base,callable $request): void {
    trip_billing_require_conditional_rollback($record,$base);
    $url=trip_billing_onec_resource_url($base,$record['onec_id']);
    trip_billing_onec_delete_version($request('GET',$url),$record,null);
}

function trip_billing_onec_delete_version(array $read,array $record,?string $markedVersion): string {
    [$payload,$proof]=trip_billing_onec_rollback_origin($record);
    $invoice=$read['data']??[];
    $version=trip_billing_onec_write_version($read);
    if ($read['http']!==200 || $version===null || $version!==($markedVersion??$proof['version'])
        || ($invoice['DataVersion']??null)!==$version || ($invoice['Posted']??null)!==false
        || ($invoice['DeletionMark']??null)!==($markedVersion!==null)
        || ($invoice['Number']??null)!==$record['onec_number']
        || !trip_billing_onec_snapshot_matches($invoice,$payload)
        || trip_billing_onec_document_hash($invoice,$payload)!==$proof['hash']) {
        throw new ApiError('billing_rollback','Проверьте счёт в 1С. Он недоступен, изменён или проведён.',409);
    }
    return $version;
}

function trip_billing_delete_onec_invoice(array $record,string $base,callable $remember,callable $request): void {
    if ((trip_billing_details($record)['rollback']??null)!=='onec') {
        throw new ApiError('billing_rollback','Сначала подтвердите шаг Диадока.',409);
    }
    trip_billing_require_conditional_rollback($record,$base);
    [,,$attempt,$markReceipt]=trip_billing_onec_rollback_origin($record);
    $ref=$record['onec_id'];
    $url=trip_billing_onec_resource_url($base,$ref);
    $read=$request('GET',$url);
    // A lost response or a failed local commit may require a read-only retry.
    if ($read['http']===404 && $attempt!==null) {
        $filter=rawurlencode("Ref_Key eq guid'$ref'");
        $lookup=$request('GET',trip_billing_onec_resource_url($base).'&$select=Ref_Key&$top=1&$filter='.$filter);
        if ($lookup['http']===200 && ($lookup['data']['value']??null)===[]) return;
        throw new ApiError('billing_rollback','1С не подтвердила отсутствие счёта. Повторите проверку.',409);
    }
    $version=trip_billing_onec_delete_version($read,$record,$markReceipt);
    if ($markReceipt===null) {
        $mark=$request('PATCH',$url,['DeletionMark'=>true],$version);
        if (!in_array($mark['http'],[200,204],true)) {
            throw new ApiError('billing_rollback','1С отклонила подготовку счёта к удалению. Проверьте права и версию счёта.',409);
        }
        // Never learn the version for DELETE from an arbitrary subsequent GET.
        $next=trip_billing_onec_write_version($mark);
        if ($next===null || $next===$version || ($mark['data']['Ref_Key']??$ref)!==$ref
            || ($mark['data']['DeletionMark']??true)!==true) {
            throw new ApiError('billing_rollback','1С не вернула новую версию в ответ на пометку. Удаление остановлено.',409);
        }
        // Checkpoint the response even if the next read times out. This does not yet prove DELETE.
        $remember($next,'onecMarkVersion');
        $version=trip_billing_onec_delete_version($request('GET',$url),$record,$next);
    }
    $remember($version,'onecDeleteVersion');
    $deleted=$request('DELETE',$url,null,$version);
    if (!in_array($deleted['http'],[200,204],true)) {
        $message=match ($deleted['http']) {
            401,403,405=>'1С запретила полное удаление счёта. Проверьте права на удаление.',
            412=>'Версия счёта изменилась. Проверьте счёт в 1С.',
            default=>'1С отклонила удаление счёта. Проверьте права и связанные документы.',
        };
        throw new ApiError('billing_rollback',$message,409);
    }
    if ($request('GET',$url)['http']!==404) {
        throw new ApiError('billing_rollback','1С не подтвердила полное удаление счёта. Повторите откат.',409);
    }
}
