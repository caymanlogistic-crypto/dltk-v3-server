<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_DIADOC_PROVIDER='diadoc';
const INTEGRATION_DIADOC_TITLE='Контур.Диадок';
const INTEGRATION_DIADOC_API='https://diadoc-api.kontur.ru';

function diadoc_sync_start(): DateTimeImmutable {
    $value=runtime_config()['DIADOC_DOCUMENT_START']??'2026-10-01';
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('Europe/Moscow'));
    if (!$date || $date->format('Y-m-d')!==$value) throw new RuntimeException('Invalid DIADOC_DOCUMENT_START');
    return $date;
}

function integration_diadoc_http(string $url, array $headers, ?string $post=null, int $limit=16777216): string {
    if (!function_exists('curl_init')) {
        throw new IntegrationServiceError('unavailable','На сервере недоступен HTTP-клиент интеграций.');
    }
    $body='';
    $handle=curl_init($url);
    $options=[
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>60,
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
        throw new IntegrationServiceError('unavailable','Не удалось получить ответ от Контур.Диадока.');
    }
    $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
    if ($status!==200) {
        $kind=match ($status) {400,401,403=>'credentials',429=>'rate_limit',default=>'upstream'};
        throw new IntegrationServiceError($kind,'Контур.Диадок отклонил запрос (HTTP '.$status.').',$status);
    }
    return $body;
}

function integration_diadoc_json(string $body): array {
    $result=json_decode($body,true,128);
    if (!is_array($result)) throw new IntegrationServiceError('response','Контур.Диадок вернул некорректный ответ.',200);
    return $result;
}

function integration_diadoc_access(bool $enabled, ?int $version=null, bool $refresh=false): string {
    $provider=INTEGRATION_DIADOC_PROVIDER;
    $read=static function(array $entry) use ($provider,$enabled,$version): void {
        if ($version!==null) integrations_version($entry,$version);
        if ($enabled && !$entry['enabled']) throw new IntegrationServiceError('disabled','Интеграция отключена.');
        if (!integrations_has_keys($provider,$entry['keys'])) {
            throw new IntegrationServiceError('credentials','Сначала сохраните учётные данные Контур.Диадока.');
        }
    };
    $current=integrations_read()[$provider];
    $read($current);
    $currentAccess=integration_diadoc_cached_access($current);
    if (!$refresh && $currentAccess!==null) return $currentAccess;
    $state=integrations_edit(static function(array $state) use ($provider,$read,$refresh,$currentAccess): array {
        $entry=$state[$provider];
        $read($entry);
        $access=integration_diadoc_cached_access($entry);
        if ($access!==null && (!$refresh || $access!==$currentAccess)) return $state;
        $keys=$entry['keys'];
        $response=integration_diadoc_json(integration_diadoc_http('https://identity.kontur.ru/connect/token',
            ['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type'=>'refresh_token','client_id'=>$keys['clientId'],
                'client_secret'=>$keys['clientSecret'],'refresh_token'=>$keys['refreshToken']])));
        $access=$response['access_token']??null;
        $lifetime=$response['expires_in']??null;
        if (!is_string($access) || !preg_match('/^[A-Za-z0-9._~+\/=\-]{8,8192}$/D',$access)
            || !is_numeric($lifetime) || (int)$lifetime<=0) {
            throw new IntegrationServiceError('response','Контур не вернул токен доступа.',200);
        }
        $entry['oidc']=['access'=>$access,'expires'=>time()+(int)$lifetime];
        $newRefresh=$response['refresh_token']??null;
        if (is_string($newRefresh) && $newRefresh!=='') $entry['keys']['refreshToken']=$newRefresh;
        $state[$provider]=$entry;
        return $state;
    });
    return $state[$provider]['oidc']['access'];
}

function integration_diadoc_cached_access(array $entry): ?string {
    $access=$entry['oidc']['access']??null;
    return ($entry['oidc']['expires']??0)>time()+120 && is_string($access)
        && preg_match('/^[A-Za-z0-9._~+\/=\-]{8,8192}$/D',$access) ? $access : null;
}

function integration_diadoc_request(string $access,string $path,array $params=[],?array $post=null,bool $binary=false): array|string {
    $url=INTEGRATION_DIADOC_API.$path.($params ? '?'.http_build_query($params,'','&',PHP_QUERY_RFC3986) : '');
    $headers=['Authorization: Bearer '.$access,'Accept: '.($binary ? 'application/octet-stream' : 'application/json')];
    if ($post!==null) $headers[]='Content-Type: application/json';
    $body=integration_diadoc_http($url,$headers,$post===null ? null : json_encode($post,JSON_THROW_ON_ERROR),
        $binary ? 134217728 : 67108864);
    return $binary ? $body : integration_diadoc_json($body);
}

function integration_diadoc_id(mixed $value): ?string {
    if (!is_string($value)) return null;
    $id=strtolower(str_replace('-','',explode('@',$value,2)[0]));
    return preg_match('/^[0-9a-f]{32}$/D',$id) ? $id : null;
}

function integration_diadoc_boxes(string $access): array {
    $boxes=[];
    $organizations=integration_diadoc_request($access,'/GetMyOrganizations')['Organizations']??[];
    $inn=runtime_config()['DIADOC_INN']??null;
    if ($inn===null && count($organizations)>1) {
        throw new IntegrationServiceError('configuration','Укажите ИНН организации для Диадока.');
    }
    foreach ($organizations as $organization) {
        if ($inn!==null && (string)($organization['Inn']??'')!==$inn) continue;
        foreach ($organization['Boxes']??[] as $box) {
            $id=integration_diadoc_id($box['BoxId']??null);
            if ($id!==null) $boxes[$id]=true;
        }
    }
    if (!$boxes) throw new IntegrationServiceError('response','Контур.Диадок не вернул ни одного доступного ящика.',200);
    return array_keys($boxes);
}

function integration_diadoc_check(int $version): array {
    try {
        $token=integration_diadoc_access(false,$version);
        try {
            $boxes=integration_diadoc_boxes($token);
        } catch (IntegrationServiceError $error) {
            if ($error->httpStatus!==401) throw $error;
            $boxes=integration_diadoc_boxes(integration_diadoc_access(false,$version,true));
        }
        return ['outcome'=>'ok','message'=>'Контур.Диадок подтвердил доступ. Ящиков: '.count($boxes).'.'];
    } catch (IntegrationServiceError $error) {
        return ['outcome'=>$error->kind,'message'=>$error->getMessage()];
    }
}
