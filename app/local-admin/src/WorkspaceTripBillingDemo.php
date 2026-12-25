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
    $provider=trip_billing_live_enabled() ? INTEGRATION_ONEC_LIVE_PROVIDER : 'onec-demo';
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
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body,$responseLimit): int {
            if (strlen($body)+strlen($chunk)>$responseLimit) return 0;
            $body.=$chunk;
            return strlen($chunk);
        },
    ];
    if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
    if ($payload!==null) {
        $headers[]='Content-Type: application/json; charset=utf-8';
        $options[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER]=$headers;
    $handle=curl_init($url);
    if ($handle===false || !curl_setopt_array($handle,$options) || !curl_exec($handle)) {
        throw new IntegrationServiceError('unavailable','1С не подтвердила результат запроса.');
    }
    $data=json_decode($body,true);
    return ['http'=>curl_getinfo($handle,CURLINFO_RESPONSE_CODE),'data'=>is_array($data) ? $data : []];
}

function trip_billing_onec_url(?string $ref=null): string {
    $collection=trip_billing_onec_route()['mode']['url'].rawurlencode(INTEGRATION_ONEC_RESOURCES['outgoing'][0]);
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
    return ['status'=>'saved','id'=>$ref,'number'=>$invoice['Number']];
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
    return 'Счёт '.preg_replace('/[^\p{L}\d.-]+/u','-',trim($number)).'.pdf';
}

function trip_billing_demo_diadoc_attachment(array $draft,string $filename): ?string {
    $entities=array_values(array_filter($draft['Entities']??[],static fn(array $entity): bool=>
        ($entity['EntityType']??'')==='Attachment' && ($entity['FileName']??'')===$filename));
    $id=$entities[0]['EntityId']??null;
    return count($entities)===1 && is_string($id) && $id!=='' ? $id : null;
}

function trip_billing_demo_diadoc_pdf_ready(array $record,array $details): bool {
    return $record['onec_status']==='saved' && $record['diadoc_status']==='saved'
        && empty($details['rollback']) && !empty($record['onec_number'])
        && onec_data_guid($record['diadoc_id'])!==null
        && onec_data_guid($details['demoDraft']['box']??null)!==null
        && preg_match('/^[a-f0-9]{64}$/D',(string)($details['demoDraft']['sha256']??''))===1;
}

function trip_billing_demo_diadoc_pdf(array $record): array {
    $details=trip_billing_details($record);
    $unavailable='В Диадоке нет сохранённого черновика этого счёта.';
    if (!trip_billing_demo_diadoc_pdf_ready($record,$details)) {
        throw new ApiError('not_found',$unavailable,404);
    }
    $box=$details['demoDraft']['box'];
    $query=['boxId'=>$box,'messageId'=>$record['diadoc_id']];
    $name=trip_billing_demo_diadoc_filename($record['onec_number']);
    try {
        $access=integration_diadoc_access(true);
        $draft=integration_diadoc_request($access,'/V6/GetMessage',$query);
        if (!trip_billing_demo_diadoc_clean_draft($draft,$box) || !empty($draft['DraftIsRecycled'])) {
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

function trip_billing_demo_diadoc_clean_draft(array $draft,string $box): bool {
    return ($draft['IsDraft']??false)===true && empty($draft['DraftIsTransformedToMessageIdList'])
        && empty($draft['DraftIsTransformedToMessageId']) && empty($draft['ToBoxId'])
        && integration_diadoc_id($draft['FromBoxId']??null)===integration_diadoc_id($box);
}

function trip_billing_demo_remove(string $provider,?string $ref,array $payload,?string $box=null): void {
    if ($provider==='diadoc') {
        if ($ref===null) return;
        if ($box===null) throw new LogicException('Missing saved draft box');
        $access=integration_diadoc_access(true);
        $query=['boxId'=>$box,'messageId'=>$ref];
        $draft=integration_diadoc_request($access,'/V6/GetMessage',$query);
        if (trip_billing_demo_diadoc_clean_draft($draft,$box)) {
            if (empty($draft['DraftIsRecycled'])) {
                $url=INTEGRATION_DIADOC_API.'/RecycleDraft?'.http_build_query(['boxId'=>$box,'draftId'=>$ref]);
                integration_diadoc_http($url,['Authorization: Bearer '.$access,'Accept: application/json'],'');
                $draft=integration_diadoc_request($access,'/V6/GetMessage',$query);
            }
            if (trip_billing_demo_diadoc_clean_draft($draft,$box) && ($draft['DraftIsRecycled']??false)===true) return;
        }
        throw new ApiError('billing_rollback','Диадок не подтвердил удаление исходного неотправленного черновика.',409);
    }
    if ($ref===null || $ref!==$payload['Ref_Key']) throw new LogicException('Unexpected rollback reference');
    $url=trip_billing_onec_url($ref);
    $first=trip_billing_onec_request('GET',$url);
    if ($first['http']===200 && ($first['data']['Posted']??null)===false
        && trip_billing_demo_onec_matches($first['data']??[],$payload)) {
        if (empty($first['data']['DeletionMark'])) {
            $version=$first['data']['DataVersion']??null;
            if (!is_string($version) || $version==='') {
                throw new ApiError('billing_rollback','1С не выдала версию счёта для отмены.',409);
            }
            trip_billing_onec_request('PATCH',$url,['DeletionMark'=>true],$version);
            $first=trip_billing_onec_request('GET',$url);
        }
        if ($first['http']===200 && ($first['data']['Ref_Key']??null)===$ref
            && ($first['data']['Комментарий']??null)===$payload['Комментарий']
            && ($first['data']['DeletionMark']??false)===true && ($first['data']['Posted']??null)===false) return;
    }
    throw new ApiError('billing_rollback','1С не подтвердила отмену именно этого счёта.',409);
}
