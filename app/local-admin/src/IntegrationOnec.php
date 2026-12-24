<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_ONEC_URL='https://1c.dltkmsk.ru/accforward_odata/odata/standard.odata/';
const INTEGRATION_ONEC_LIVE_PROVIDER='onec-live';
const INTEGRATION_ONEC_LIVE_TITLE='1С ДЛТК (Боевая)';
const INTEGRATION_ONEC_LIVE_URL='https://1c.dltkmsk.ru/accforward/odata/standard.odata/';
const INTEGRATION_ONEC_COUNTERPARTY_LEGAL_ADDRESS='53f3fecd-8472-11e4-9ef0-3085a93ddca2';
const INTEGRATION_ONEC_RESOURCES=[
    'organization'=>['Catalog_Организации','Вход в 1С','Ref_Key'],
    'counterparties'=>['Catalog_Контрагенты','Контрагенты','Ref_Key'],
    'statements'=>['InformationRegister_ЗагруженныеБанковскиеВыписки','Банковские выписки','Дата'],
    'receipts'=>['Document_ПоступлениеНаРасчетныйСчет','Поступления','Ref_Key'],
    'debits'=>['Document_СписаниеСРасчетногоСчета','Списания','Ref_Key'],
    'incoming'=>['Document_СчетНаОплатуПоставщика','Входящие счета','Ref_Key'],
    'outgoing'=>['Document_СчетНаОплатуПокупателю','Исходящие счета','Ref_Key'],
    'incomingLines'=>['Document_СчетНаОплатуПоставщика_Товары','Строки входящих счетов','Ref_Key'],
    'outgoingLines'=>['Document_СчетНаОплатуПокупателю_Товары','Строки исходящих счетов','Ref_Key'],
    'organizations'=>['Catalog_Организации','Организации','Ref_Key'],
    'bankAccounts'=>['Catalog_БанковскиеСчета','Банковские счета','Ref_Key'],
    'currencies'=>['Catalog_Валюты','Валюты','Ref_Key'],
    'products'=>['Catalog_Номенклатура','Номенклатура','Ref_Key'],
    'contracts'=>['Catalog_ДоговорыКонтрагентов','Договоры контрагентов','Ref_Key'],
];
const INTEGRATION_ONEC_CHECK=['organization','counterparties','statements','receipts','debits','incoming','outgoing'];
const INTEGRATION_ONEC_OUTCOMES=[
    'ok'=>'Успешно', 'configuration'=>'Не настроено', 'vpn'=>'Ошибка VPN', 'tls'=>'Ошибка TLS',
    'timeout'=>'Истекло время ожидания', 'credentials'=>'Ошибка входа', 'forbidden'=>'Нет доступа',
    'upstream'=>'Ошибка 1С', 'response'=>'Неожиданный ответ', 'unavailable'=>'Подключение недоступно',
    'running'=>'Загрузка', 'partial'=>'Частично загружено', 'storage'=>'Ошибка сохранения',
    'interrupted'=>'Загрузка прервана', 'disabled'=>'Интеграция отключена', 'size'=>'Слишком большой ответ 1С',
    'count_mismatch'=>'Число записей не совпало с 1С',
    'not_published'=>'Справочник не опубликован в 1С',
    'references_missing'=>'В 1С отсутствуют доступные записи по части ссылок',
];

function integration_onec_field_valid(string $field, string $value): bool {
    return $field==='login' ? preg_match('/^[A-Za-z0-9._@-]{1,128}$/D',$value)===1
        : strlen($value)<=256 && !preg_match('/[\x00-\x1f\x7f]/',$value);
}

function integration_onec_live_url_normalize(string $value): ?string {
    $value=trim($value);
    if (strlen($value)>256 || !preg_match('~\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::443)?/(?:[a-z0-9_-]+/)+odata/standard\.odata/?\z~i',$value)) {
        return null;
    }
    $parts=parse_url($value);
    if (!filter_var($parts['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)) return null;
    return 'https://'.strtolower($parts['host']).rtrim($parts['path'],'/').'/';
}

function integration_onec_live_url_allowed(string $value): bool {
    $url=integration_onec_live_url_normalize($value);
    $approved=integration_onec_live_url_normalize(runtime_config()['ONEC_LIVE_ALLOWED_URL']??'');
    return $url!==null && ($url===INTEGRATION_ONEC_LIVE_URL || $url===$approved);
}

function integration_onec_parameters(string $provider='onec-demo', ?array $keys=null): array {
    if ($provider===INTEGRATION_ONEC_LIVE_PROVIDER) {
        $keys??=integrations_read(true)[$provider]['keys'];
        $stored=$keys['apiUrl']??INTEGRATION_ONEC_LIVE_URL;
        if (!is_string($stored) || !integration_onec_live_url_allowed($stored)) {
            throw new IntegrationServiceError('configuration','Проверьте разрешённый адрес OData боевой 1С.');
        }
        return ['url'=>integration_onec_live_url_normalize($stored),'transport'=>'direct','provider'=>$provider];
    }
    $config=runtime_config();
    $mode=$config['ONEC_DEMO_TRANSPORT']??'vpn';
    $port=filter_var($config['ONEC_DEMO_PROXY_PORT']??'',FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1024,'max_range'=>65535]]);
    $parameters=['url'=>INTEGRATION_ONEC_URL,'transport'=>in_array($mode,['vpn','direct'],true) ? $mode : 'invalid'];
    if ($mode!=='vpn') return $parameters;
    return $parameters+[
        'profile'=>$config['ONEC_DEMO_VPN_PROFILE']??'',
        'remote'=>$config['ONEC_DEMO_VPN_REMOTE']??'',
        'vpnLogin'=>$config['ONEC_DEMO_VPN_LOGIN']??'',
        'proxyPort'=>$port===false ? null : $port,
    ];
}

function integration_onec_sync_route(string $provider): array {
    try {
        return array_intersect_key(integration_onec_parameters($provider),array_flip(['url','transport','proxyPort','provider']));
    } catch (IntegrationServiceError $error) {
        if ($error->kind!=='configuration') throw $error;
        return ['transport'=>'direct','provider'=>$provider];
    }
}

function integration_onec_resource_url(string $resource, array $query): string {
    return INTEGRATION_ONEC_URL.integration_onec_resource_path($resource,$query);
}

function integration_onec_resource_path(string $resource, array $query): string {
    if (!isset(INTEGRATION_ONEC_RESOURCES[$resource])) {
        throw new IntegrationServiceError('input','Неизвестный раздел 1С.');
    }
    foreach ($query as $field=>$value) {
        if (!in_array($field,['$select','$filter','$orderby','$skip','$top','allowedOnly'],true)
            || (!is_string($value) && !is_int($value)) || strlen((string)$value)>2048) {
            throw new IntegrationServiceError('input','Проверьте параметры запроса к 1С.');
        }
    }
    $top=filter_var($query['$top']??100,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>200]]);
    $skip=filter_var($query['$skip']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if ($top===false || $skip===false) {
        throw new IntegrationServiceError('input','Проверьте размер страницы запроса к 1С.');
    }
    $query['$top']=$top;
    $query['$format']='json';
    return rawurlencode(INTEGRATION_ONEC_RESOURCES[$resource][0])
        .'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
}

function integration_onec_result(int $proxy, bool $tls, int $http, int $error, string $body, int $duration, bool $viaVpn=true, string $format='rows'): array {
    $rows=$sourceCount=null;
    $outcome=match (true) {
        $error===CURLE_OPERATION_TIMEDOUT=>'timeout',
        $error===CURLE_WRITE_ERROR=>'size',
        $viaVpn && $proxy!==200=>'vpn',
        !$tls && in_array($error,[CURLE_COULDNT_RESOLVE_HOST,CURLE_COULDNT_CONNECT],true)=>'unavailable',
        !$tls=>'tls',
        $error!==CURLE_OK=>'unavailable',
        $http===401=>'credentials',
        $http===403=>'forbidden',
        $http!==200=>'upstream',
        default=>'ok',
    };
    if ($outcome==='ok') {
        if ($format==='count') {
            $value=filter_var(trim($body),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if ($value===false) $outcome='response';
            else $sourceCount=$value;
        } elseif ($format==='metadata') {
            $rows=integration_onec_metadata_keys($body);
        } else {
            $data=json_decode($body,true,64);
            $rows=is_array($data) ? ($data['value']??$data['d']['results']??null) : null;
            if ($format==='page') {
                $count=$data['odata.count']??$data['@odata.count']??$data['d']['__count']??null;
                $count=filter_var($count,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
                if ($count===false) $outcome='response';
                else $sourceCount=$count;
            }
        }
        if ($format!=='count' && (!is_array($rows) || !array_is_list($rows))) {
            $rows=null;
            $outcome='response';
        }
    }
    return ['proxy'=>$proxy?:null,'tls'=>$tls,'http'=>$http?:null,'outcome'=>$outcome,
        'durationMs'=>$duration,'rowCount'=>$rows===null ? null : count($rows),'rows'=>$rows,
        'sourceCount'=>$sourceCount];
}

function integration_onec_metadata_keys(string $body): ?array {
    if (!class_exists(DOMDocument::class) || $body==='' || stripos($body,'<!DOCTYPE')!==false) return null;
    $xml=new DOMDocument();
    if (!@$xml->loadXML($body,LIBXML_NONET)) return null;

    $types=[];
    foreach ($xml->getElementsByTagNameNS('*','EntityType') as $type) {
        $namespace=$type->parentNode->getAttribute('Namespace');
        $keys=[];
        foreach ($type->getElementsByTagNameNS('*','PropertyRef') as $key) {
            $name=$key->getAttribute('Name');
            if (!preg_match('/^[\p{L}_][\p{L}\d_]*$/uD',$name)) return null;
            $keys[]=$name;
        }
        $types[$namespace.'.'.$type->getAttribute('Name')]=$keys;
    }
    $sets=[];
    foreach ($xml->getElementsByTagNameNS('*','EntitySet') as $set) {
        $keys=$types[$set->getAttribute('EntityType')]??[];
        if ($keys) $sets[]=['resource'=>$set->getAttribute('Name'),'keys'=>$keys];
    }
    return $sets ?: null;
}

function integration_onec_http(array $urls, array $keys, ?int $port, string $transport='vpn'): array {
    $viaVpn=$transport==='vpn';
    $invalid=!in_array($transport,['vpn','direct'],true) || ($viaVpn && $port===null);
    if ($invalid || !function_exists('curl_multi_init')) {
        return array_fill_keys(array_keys($urls),[
            'proxy'=>null,'tls'=>false,'http'=>null,'outcome'=>$invalid ? 'configuration' : 'unavailable',
            'durationMs'=>0,'rowCount'=>null,'rows'=>null,
        ]);
    }

    $multi=curl_multi_init();
    $requests=$bodies=[];
    try {
        foreach ($urls as $resource=>$url) {
            $bodies[$resource]='';
            $connection=curl_init($url);
            $options=[
                CURLOPT_HTTPGET=>true,
                CURLOPT_PROXY=>$viaVpn ? 'http://127.0.0.1:'.$port : '',
                CURLOPT_NOPROXY=>$viaVpn ? '' : '*',
                CURLOPT_HTTPPROXYTUNNEL=>$viaVpn,
                CURLOPT_FRESH_CONNECT=>true,
                CURLOPT_FORBID_REUSE=>true,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
                CURLOPT_USERNAME=>$keys['login'],
                CURLOPT_PASSWORD=>$keys['password'],
                CURLOPT_CONNECTTIMEOUT=>12,
                CURLOPT_TIMEOUT=>80,
                CURLOPT_HTTPHEADER=>[match (true) {
                    $resource==='metadata'=>'Accept: application/xml',
                    default=>'Accept: application/json',
                }],
                CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$bodies,$resource): int {
                    $limit=$resource==='metadata' ? 33554432 : 4194304;
                    if (strlen($bodies[$resource])+strlen($chunk)>$limit) return 0;
                    $bodies[$resource].=$chunk;
                    return strlen($chunk);
                },
            ];
            if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
                $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
            }
            curl_setopt_array($connection,$options);
            if (curl_multi_add_handle($multi,$connection)!==CURLM_OK) {
                throw new IntegrationServiceError('unavailable','Не удалось запустить проверку 1С.');
            }
            $requests[$resource]=$connection;
        }

        do {
            $status=curl_multi_exec($multi,$active);
            if ($active && $status===CURLM_OK && curl_multi_select($multi,1.0)===-1) usleep(10000);
        } while ($active && $status===CURLM_OK);

        $errors=[];
        while ($finished=curl_multi_info_read($multi)) {
            $errors[spl_object_id($finished['handle'])]=$finished['result'];
        }
        $results=[];
        foreach ($requests as $resource=>$connection) {
            $format=match (true) {
                $resource==='metadata'=>'metadata',
                str_ends_with($resource,':count')=>'count',
                str_ends_with($resource,':page')=>'page',
                default=>'rows',
            };
            $results[$resource]=integration_onec_result(
                (int)curl_getinfo($connection,CURLINFO_HTTP_CONNECTCODE),
                (float)curl_getinfo($connection,CURLINFO_APPCONNECT_TIME)>0,
                (int)curl_getinfo($connection,CURLINFO_RESPONSE_CODE),
                $errors[spl_object_id($connection)]??CURLE_FAILED_INIT,$bodies[$resource],
                (int)round(1000*curl_getinfo($connection,CURLINFO_TOTAL_TIME)),$viaVpn,$format,
            );
        }
        return $results;
    } finally {
        foreach ($requests as $connection) curl_multi_remove_handle($multi,$connection);
    }
}

function integration_onec_run(array $requests, array $keys, string $source, ?callable $transport=null,
    string $provider='onec-demo'): array {
    $actor=workspace_current_user();
    $started=hrtime(true);
    $state='ok';
    $details=[];
    $parameters=['method'=>'GET','provider'=>$provider];
    $results=[];
    try {
        $parameters+=integration_onec_parameters($provider,$keys);
        $parameters['odataLogin']=$provider===INTEGRATION_ONEC_LIVE_PROVIDER ? '' : ($keys['login']??'');
        $urls=[];
        foreach ($requests as $resource=>$query) {
            $urls[$resource]=$parameters['url'].integration_onec_resource_path($resource,$query);
        }
        $results=($transport??'integration_onec_http')($urls,$keys,$parameters['proxyPort']??null,$parameters['transport']);
        foreach ($requests as $resource=>$query) {
            $result=$results[$resource];
            if ($state==='ok') $state=$result['outcome'];
            $details[]=['resource'=>$resource,'proxy'=>$result['proxy'],'tls'=>$result['tls'],
                'http'=>$result['http'],'outcome'=>$result['outcome'],'durationMs'=>$result['durationMs'],
                'rowCount'=>$result['rowCount']];
        }
    } catch (IntegrationServiceError $error) {
        $results=[];
        $state=isset(INTEGRATION_ONEC_OUTCOMES[$error->kind]) ? $error->kind : 'configuration';
    } catch (Throwable) {
        $results=[];
        $state='unavailable';
    }
    require_once __DIR__.'/IntegrationConnectionJournal.php';
    integration_connection_journal_add((int)$actor['id'],$actor['name'],mb_substr($source,0,180),$state,
        (int)round((hrtime(true)-$started)/1000000),$parameters,$details);
    return ['outcome'=>$state,'results'=>$results];
}

function integration_onec_check(array $keys, ?callable $transport=null, string $provider='onec-demo'): array {
    $requests=[];
    foreach (INTEGRATION_ONEC_CHECK as $resource) {
        $requests[$resource]=['$top'=>1,'$select'=>INTEGRATION_ONEC_RESOURCES[$resource][2]];
    }
    $source=$provider===INTEGRATION_ONEC_LIVE_PROVIDER ? INTEGRATION_ONEC_LIVE_TITLE.' · Проверить' : 'Интеграции · Проверить';
    $run=integration_onec_run($requests,$keys,$source,$transport,$provider);
    $ok=count(array_filter($run['results'],static fn(array $item): bool=>$item['outcome']==='ok'));
    $message=$run['outcome']==='ok'
        ? '1С подтвердила вход и чтение всех разделов.'
        : '1С · '.INTEGRATION_ONEC_OUTCOMES[$run['outcome']].'. Проверено '.$ok.' из '.count($requests).'.';
    return ['outcome'=>$run['outcome'],'message'=>$message];
}

// Used by authorized server-side page handlers. The source label is defined by the caller.
function integration_onec_read(string $resource, array $query, string $source): array {
    require_once __DIR__.'/Integrations.php';
    $run=integration_onec_run([$resource=>$query],integrations_enabled_keys('onec-demo'),$source);
    if ($run['outcome']!=='ok') {
        throw new IntegrationServiceError($run['outcome'],INTEGRATION_ONEC_OUTCOMES[$run['outcome']]);
    }
    return $run['results'][$resource]['rows'];
}
