<?php
declare(strict_types=1);

final class IntegrationServiceError extends RuntimeException {
    public function __construct(public readonly string $kind, string $message, public readonly ?int $httpStatus=null,
        public readonly ?string $validationBody=null) {
        parent::__construct($message);
    }
}

const INTEGRATION_MAX_API='https://platform-api2.max.ru';

function integration_http_bytes(string $service,string $url,array $headers,?string $post=null,int $limit=16777216,
    int $timeout=60,bool $captureValidationBody=false): string {
    if (!function_exists('curl_init')) {
        throw new IntegrationServiceError('unavailable','На сервере недоступен HTTP-клиент интеграций.');
    }
    $body='';
    $handle=curl_init($url);
    $options=[
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>min(8,$timeout), CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body,$limit): int {
            if (strlen($body)+strlen($chunk)>$limit) return 0;
            $body.=$chunk;
            return strlen($chunk);
        },
    ];
    if ($post!==null) $options+=[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$post];
    if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
    if ($handle===false || !curl_setopt_array($handle,$options) || !curl_exec($handle)) {
        throw new IntegrationServiceError('unavailable','Не удалось получить ответ от сервиса «'.$service.'».');
    }
    $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
    if ($status!==200) {
        $kind=match ($status) {400,401,403=>'credentials',429=>'rate_limit',default=>'upstream'};
        $validationBody=$captureValidationBody && in_array($status,[400,422],true) ? mb_strcut($body,0,8192,'UTF-8') : null;
        throw new IntegrationServiceError($kind,$service.' отклонил запрос (HTTP '.$status.').',$status,$validationBody);
    }
    return $body;
}

// Adapted from the isolated DLTK API Tests/check-all.php HTTP transport.
function integration_http_json(string $service, string $url, ?array $payload, array $headers,
    bool $allowLoopbackHttp=false, bool $multipart=false, int $timeout=10): array {
    if (!function_exists('curl_init')) {
        throw new IntegrationServiceError('unavailable','На сервере недоступен HTTP-клиент интеграций.');
    }
    $body = '';
    $loopbackHttp=$allowLoopbackHttp && parse_url($url,PHP_URL_SCHEME)==='http'
        && in_array(parse_url($url,PHP_URL_HOST),['127.0.0.1','[::1]'],true);
    $options = [
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>$loopbackHttp ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>min(5,$timeout),
        CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function ($connection, string $chunk) use (&$body): int {
            if (strlen($body)+strlen($chunk)>1048576) return 0;
            $body.=$chunk;
            return strlen($chunk);
        },
    ];
    if ($loopbackHttp) $options[CURLOPT_PROXY]='';
    if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
    }
    if ($service==='Telegram' && !getenv('HTTPS_PROXY') && !getenv('https_proxy')) {
        $proxy=getenv('http_proxy') ?: getenv('HTTP_PROXY');
        if ($proxy) $options[CURLOPT_PROXY]=$proxy;
    }
    $headers[]='Accept: application/json';
    if ($payload!==null) {
        if (!$multipart) $headers[]='Content-Type: application/json; charset=utf-8';
        $options[CURLOPT_POST]=true;
        $options[CURLOPT_POSTFIELDS]=$multipart ? $payload : json_encode($payload,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER]=$headers;
    $connection=curl_init($url);
    if ($connection===false || !curl_setopt_array($connection,$options) || curl_exec($connection)===false) {
        throw new IntegrationServiceError('unavailable',"Не удалось подключиться к $service.");
    }
    $status=curl_getinfo($connection,CURLINFO_RESPONSE_CODE);
    if ($status===403 && $service==='MAX' && $payload!==null) {
        throw new IntegrationServiceError('forbidden','MAX не разрешил боту отправить сообщение в этот чат.');
    }
    if (in_array($status,[401,403],true)) {
        throw new IntegrationServiceError('credentials',"$service отклонил учётные данные.",$status);
    }
    if ($status===429) throw new IntegrationServiceError('rate_limit',"$service ограничил частоту запросов. Повторите позже.",$status);
    if ($status!==200) throw new IntegrationServiceError('upstream',"$service не выполнил запрос.",$status);
    try {
        $data=json_decode($body,true,64,JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        $data=null;
    }
    if (!is_array($data)) throw new IntegrationServiceError('response',"$service вернул неожиданный ответ.",$status);
    return $data;
}

function integration_key_valid(string $field, string $value, string $provider=''): bool {
    $pattern=$field==='token' && $provider!=='max' ? '/^[0-9]{6,16}:[A-Za-z0-9_-]{20,128}$/D' : '/^[A-Za-z0-9_-]{8,256}$/D';
    return preg_match($pattern,$value)===1;
}

function integration_telegram_request(string $token, string $method, ?array $payload, ?callable $transport): array {
    if (!in_array($method,['getMe','sendMessage'],true)) throw new LogicException('Unsupported Telegram operation.');
    if (!integration_key_valid('token',$token)) throw new IntegrationServiceError('credentials','Проверьте токен Telegram.');
    $transport??='integration_http_json';
    $data=$transport('Telegram','https://api.telegram.org/bot'.$token.'/'.$method,$payload,[]);
    if (($data['ok']??null)!==true || !is_array($data['result']??null)) {
        throw new IntegrationServiceError('response','Telegram не подтвердил запрос.');
    }
    return $data['result'];
}

function integration_telegram_get_me(string $token, ?callable $transport=null): array {
    $bot=integration_telegram_request($token,'getMe',null,$transport);
    if (!is_int($bot['id']??null) || $bot['id']<=0 || ($bot['is_bot']??null)!==true
        || !is_string($bot['username']??null) || $bot['username']==='') {
        throw new IntegrationServiceError('response','Telegram не подтвердил данные бота.');
    }
    return ['id'=>$bot['id'],'username'=>$bot['username']];
}

function integration_telegram_send_message(string $token, int $chatId, string $text, ?callable $transport=null): int {
    if ($chatId===0 || trim($text)==='' || mb_strlen($text,'UTF-8')>4096) {
        throw new IntegrationServiceError('input','Укажите чат и текст сообщения Telegram.');
    }
    $message=integration_telegram_request($token,'sendMessage',['chat_id'=>$chatId,'text'=>$text],$transport);
    if (!is_int($message['message_id']??null)) {
        throw new IntegrationServiceError('response','Telegram не подтвердил отправку сообщения.');
    }
    return $message['message_id'];
}

function integration_max_request(string $token, string $path, ?array $payload, ?callable $transport): array {
    if (!integration_key_valid('token',$token,'max')) throw new IntegrationServiceError('credentials','Проверьте токен MAX.');
    $transport??='integration_http_json';
    return $transport('MAX',INTEGRATION_MAX_API.$path,$payload,['Authorization: '.$token]);
}

function integration_max_get_me(string $token, ?callable $transport=null): array {
    $bot=integration_max_request($token,'/me',null,$transport);
    $username=$bot['username']??null;
    if (!is_int($bot['user_id']??null) || $bot['user_id']<=0 || ($bot['is_bot']??null)!==true
        || ($username!==null && !is_string($username))) {
        throw new IntegrationServiceError('response','MAX не подтвердил данные бота.');
    }
    return ['id'=>$bot['user_id'],'username'=>$username];
}

function integration_max_send_message(string $token, int $chatId, string $text, bool $notify=true, ?callable $transport=null, array $attachments=[], ?string $format=null): string {
    if ($chatId===0 || trim($text)==='' || mb_strlen($text,'UTF-8')>4000) {
        throw new IntegrationServiceError('input','Укажите чат MAX и текст до 4000 символов.');
    }
    $payload=['text'=>$text,'notify'=>$notify];
    if ($attachments) $payload['attachments']=$attachments;
    if ($format!==null) $payload['format']=$format;
    $result=integration_max_request($token,'/messages?chat_id='.$chatId,$payload,$transport);
    $id=$result['message']['body']['mid']??null;
    if (($result['message']['recipient']['chat_id']??null)!==$chatId || !is_string($id) || $id==='') {
        throw new IntegrationServiceError('response','MAX не подтвердил отправку сообщения в указанный чат.');
    }
    return $id;
}

function integration_dadata_suggestions(string $apiKey, string $method, array $query, ?callable $transport): array {
    if (!in_array($method,['findById/party','findById/address','suggest/address'],true)) throw new LogicException('Unsupported DaData operation.');
    if (!integration_key_valid('apiKey',$apiKey)) throw new IntegrationServiceError('credentials','Проверьте API-ключ DaData.');
    $transport??='integration_http_json';
    $payload=$transport('DaData','https://suggestions.dadata.ru/suggestions/api/4_1/rs/'.$method,$query,
        ['Authorization: Token '.$apiKey]);
    $suggestions=$payload['suggestions']??null;
    if (!is_array($suggestions) || !array_is_list($suggestions)) {
        throw new IntegrationServiceError('response','DaData не вернула список результатов.');
    }
    return $suggestions;
}

function integration_dadata_find_company(string $apiKey, string $inn, ?string $kpp=null, ?callable $transport=null,
    ?int $completeWithin=null): array {
    if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)
        || ($kpp!==null && !preg_match('/^[0-9]{9}$/D',$kpp))
        || ($completeWithin!==null && ($completeWithin<1 || $completeWithin>300))) {
        throw new IntegrationServiceError('input','Проверьте формат ИНН и КПП.');
    }
    $query=['query'=>$inn]+($kpp===null ? [] : ['kpp'=>$kpp])+($completeWithin===null ? [] : ['count'=>$completeWithin]);
    $suggestions=integration_dadata_suggestions($apiKey,'findById/party',$query,$transport);
    if ($completeWithin!==null && count($suggestions)>=$completeWithin) return [];
    $companies=[];
    foreach ($suggestions as $entry) {
        $data=$entry['data']??null;
        if (!is_array($data) || !is_string($data['inn']??null)) {
            if ($completeWithin!==null) return [];
            continue;
        }
        if ($data['inn']!==$inn || ($kpp!==null && ($data['kpp']??null)!==$kpp)) continue;
        if ($completeWithin!==null && !empty($data['invalid'])) return [];
        $companies[]=[
            'name'=>$entry['value']??null,
            'fullName'=>$data['name']['full_with_opf']??null,
            'inn'=>$data['inn'],
            'kpp'=>$data['kpp']??null,
            'ogrn'=>$data['ogrn']??null,
            'status'=>$data['state']['status']??null,
            'branch_type'=>$data['branch_type']??null,
            'address'=>$data['address']['unrestricted_value']??null,
        ];
    }
    return $companies;
}

function integration_dadata_suggest_addresses(string $apiKey, string $address, int $count=5, ?callable $transport=null): array {
    if (trim($address)==='' || mb_strlen($address,'UTF-8')>300 || $count<1 || $count>20) {
        throw new IntegrationServiceError('input','Проверьте адрес и количество подсказок.');
    }
    $addresses=[];
    foreach (integration_dadata_suggestions($apiKey,'suggest/address',['query'=>$address,'count'=>$count],$transport) as $entry) {
        $formatted=$entry['unrestricted_value']??null;
        $data=$entry['data']??null;
        if (!is_string($formatted) || $formatted==='' || !is_array($data)) {
            throw new IntegrationServiceError('response','DaData вернула неожиданный формат адреса.');
        }
        $result=['address'=>$formatted];
        foreach ([
            'postal_code'=>'postal_code','country'=>'country','country_iso_code'=>'country_iso_code',
            'region'=>'region_with_type','city'=>'city_with_type',
            'area'=>'area_with_type','city_area'=>'city_area','city_district'=>'city_district_with_type',
            'settlement'=>'settlement_with_type','street'=>'street_with_type',
            'house'=>'house','house_type'=>'house_type','block'=>'block','block_type'=>'block_type','flat'=>'flat',
            'stead'=>'stead','stead_type'=>'stead_type','stead_fias_id'=>'stead_fias_id',
            'house_fias_id'=>'house_fias_id','fias_id'=>'fias_id','fias_level'=>'fias_level',
            'fias_actuality_state'=>'fias_actuality_state',
            'region_kladr_id'=>'region_kladr_id','settlement_area'=>'planning_structure_with_type',
            'latitude'=>'geo_lat','longitude'=>'geo_lon',
        ] as $key=>$field) {
            $result[$key]=$data[$field]??null;
        }
        $addresses[]=$result;
    }
    return $addresses;
}

function integration_dadata_find_address_by_fias(string $apiKey,string $code,?callable $transport=null): array {
    if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD',$code)) {
        throw new IntegrationServiceError('input','Проверьте код ФИАС.');
    }
    return array_values(array_filter(array_column(
        integration_dadata_suggestions($apiKey,'findById/address',['query'=>$code],$transport),'data'),'is_array'));
}

function integration_yandex_geocoder_houses(string $apiKey,string $address,?callable $transport=null): array {
    if (!integration_key_valid('apiKey',$apiKey)) {
        throw new IntegrationServiceError('credentials','Проверьте ключ Геокодера Яндекса.');
    }
    // The postcode from the directory is checked against GAR, not used to steer the geocoder.
    $query=preg_replace('/^\s*\d{6}(?=[\s,])[\s,]+/u','',$address);
    if ($query==='' || mb_strlen($query)>300) return [];
    $url='https://geocode-maps.yandex.ru/v1/?'.http_build_query([
        'apikey'=>$apiKey,'geocode'=>$query,'lang'=>'ru_RU','format'=>'json','results'=>3,
    ],'','&',PHP_QUERY_RFC3986);
    $response=$transport ? $transport($url) : integration_http_json('Геокодер Яндекса',$url,null,[],timeout:5);
    $found=$response['response']['GeoObjectCollection']['featureMember']??null;
    if (!is_array($found)) throw new IntegrationServiceError('response','Геокодер Яндекса вернул неожиданный ответ.');
    $houses=[];
    foreach (array_slice($found,0,3) as $result) {
        $object=$result['GeoObject']['metaDataProperty']['GeocoderMetaData']??[];
        $parts=$object['Address']??[];
        if (($object['kind']??'')!=='house' || ($object['precision']??'')!=='exact'
            || ($parts['country_code']??'')!=='RU' || !is_string($parts['formatted']??null)) continue;
        $formatted=preg_replace('/^Россия,\h*/u','',trim($parts['formatted']));
        if ($formatted==='') continue;
        $zip=$parts['postal_code']??'';
        $houses[$formatted]=is_string($zip) && preg_match('/^[0-9]{6}$/D',$zip)
            ? $zip.', '.$formatted : $formatted;
    }
    return array_values($houses);
}
