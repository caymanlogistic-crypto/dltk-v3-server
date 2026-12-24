<?php
declare(strict_types=1);
require_once __DIR__.'/IntegrationClients.php';
require_once __DIR__.'/IntegrationMail.php';
require_once __DIR__.'/IntegrationOnec.php';
require_once __DIR__.'/IntegrationKontur.php';
require_once __DIR__.'/IntegrationDiadoc.php';
require_once __DIR__.'/IntegrationIpReports.php';

const INTEGRATION_FIELDS=[
    'telegram'=>['token'],
    'dadata'=>['apiKey','secretKey'],
    'mail'=>['login','password'],
    'max'=>['token'],
    'onec-demo'=>['login','password'],
    'kontur-logistics'=>['apiKey'],
    'diadoc'=>['clientId','clientSecret','refreshToken'],
    INTEGRATION_IP_REPORTS_PROVIDER=>['apiUrl','token'],
    INTEGRATION_ONEC_LIVE_PROVIDER=>['login','password','apiUrl'],
];
const INTEGRATION_REQUIRED_FIELDS=[
    'telegram'=>['token'],
    'dadata'=>['apiKey'],
    'mail'=>['login','password'],
    'max'=>['token'],
    'onec-demo'=>['login','password'],
    'kontur-logistics'=>['apiKey'],
    'diadoc'=>['clientId','clientSecret','refreshToken'],
    INTEGRATION_IP_REPORTS_PROVIDER=>['apiUrl','token'],
    INTEGRATION_ONEC_LIVE_PROVIDER=>['login','password'],
];

function integrations_superadmin(): bool {
    return in_array('superadmin',workspace_current_role_codes(),true);
}

function integrations_storage_error(): never {
    throw new ApiError('integration_storage','Приватное хранилище интеграций недоступно.',503);
}

function integrations_write_private(string $path, string $value): void {
    $temporary=tempnam(dirname($path),'.integrations-');
    if ($temporary===false) integrations_storage_error();
    try {
        if (!@chmod($temporary,0600) || @file_put_contents($temporary,$value)!==strlen($value)
            || !@rename($temporary,$path)) {
            integrations_storage_error();
        }
    } finally {
        if (is_file($temporary)) @unlink($temporary);
    }
}

function integrations_encryption_key(bool $create): string {
    $path=private_dir().'/integrations.key';
    if ($create && !file_exists($path)) integrations_write_private($path,random_bytes(32));
    $key=@file_get_contents($path,false,null,0,33);
    if (!is_string($key) || strlen($key)!==32) integrations_storage_error();
    return $key;
}

function integrations_read_encrypted(string $path): array {
    $raw=@file_get_contents($path,false,null,0,65537);
    $envelope=is_string($raw) ? base64_decode($raw,true) : false;
    if ($envelope===false || strlen($envelope)<=28 || strlen($raw)>65536) integrations_storage_error();
    $data=@openssl_decrypt(substr($envelope,28),'aes-256-gcm',integrations_encryption_key(false),OPENSSL_RAW_DATA,
        substr($envelope,0,12),substr($envelope,12,16),'dltk-integrations-v1');
    $state=is_string($data) ? json_decode($data,true,16) : null;
    if (!is_array($state)) integrations_storage_error();
    return $state;
}

function integrations_read(bool $includeLive=false): array {
    $path=private_dir().'/integrations.enc';
    $livePath=private_dir().'/onec-live.enc';
    $empty=['version'=>0,'enabled'=>false,'keys'=>[],'lastCheck'=>null];
    $sharedFields=array_diff_key(INTEGRATION_FIELDS,[INTEGRATION_ONEC_LIVE_PROVIDER=>true]);
    $state=file_exists($path) ? integrations_read_encrypted($path) : array_fill_keys(array_keys($sharedFields),$empty);
    if (is_array($state) && array_keys($state)===['telegram','dadata']) $state['mail']=$empty;
    if (is_array($state) && array_keys($state)===['telegram','dadata','mail']) $state['max']=$empty;
    if (is_array($state) && array_keys($state)===['telegram','dadata','mail','max']) $state['onec-demo']=$empty;
    if (is_array($state) && array_keys($state)===['telegram','dadata','mail','max','onec-demo']) $state['kontur-logistics']=$empty;
    if (is_array($state) && array_keys($state)===['telegram','dadata','mail','max','onec-demo','kontur-logistics']) $state['diadoc']=$empty;
    if (is_array($state) && array_keys($state)===['telegram','dadata','mail','max','onec-demo','kontur-logistics','diadoc']) {
        $state[INTEGRATION_IP_REPORTS_PROVIDER]=$empty;
    }
    if (array_keys($state)!==array_keys($sharedFields)) integrations_storage_error();
    if ($includeLive) {
        $live=file_exists($livePath) ? integrations_read_encrypted($livePath) : $empty;
        if (array_keys($live)!==array_keys($empty)) integrations_storage_error();
        $state[INTEGRATION_ONEC_LIVE_PROVIDER]=$live;
    }
    return $state;
}

function integrations_edit(callable $change, string $provider=''): array {
    $path=private_dir().'/integrations.lock';
    $mutex=@fopen($path,'c+b');
    if ($mutex===false) integrations_storage_error();
    try {
        if (!@chmod($path,0600) || !flock($mutex,LOCK_EX)) integrations_storage_error();
        $live=$provider===INTEGRATION_ONEC_LIVE_PROVIDER;
        $state=integrations_read($live);
        $next=$change($state);
        if ($next===$state) return $state;
        $payload=$live ? $next[$provider] : $next;
        $iv=random_bytes(12);
        $cipher=@openssl_encrypt(json_encode($payload,JSON_THROW_ON_ERROR),'aes-256-gcm',integrations_encryption_key(true),
            OPENSSL_RAW_DATA,$iv,$tag,'dltk-integrations-v1',16);
        if ($cipher===false) integrations_storage_error();
        integrations_write_private(private_dir().($live ? '/onec-live.enc' : '/integrations.enc'),base64_encode($iv.$tag.$cipher));
        return $next;
    } finally {
        fclose($mutex);
    }
}

function integrations_status(string $provider, array $settings): array {
    $saved=[];
    foreach (INTEGRATION_FIELDS[$provider] as $field) $saved[$field]=isset($settings['keys'][$field]);
    $check=$settings['lastCheck'];
    $checkText=$check ? $check['message'].' '
        .(new DateTimeImmutable($check['checkedAt']))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i').' МСК'
        : 'Проверка ещё не проводилась.';
    return [
        'version'=>$settings['version'],'enabled'=>$settings['enabled'],
        'saved'=>$saved,'canCheck'=>integrations_has_keys($provider,$settings['keys']),
        'lastCheck'=>$check,'checkText'=>$checkText,
    ];
}

function integrations_has_keys(string $provider, array $keys): bool {
    foreach (INTEGRATION_REQUIRED_FIELDS[$provider] as $required) {
        if (!isset($keys[$required])) return false;
    }
    return true;
}

function integrations_version(array $settings, int $version): void {
    if ($settings['version']!==$version) {
        throw new ApiError('integration_conflict','Настройки изменились. Обновите страницу и повторите действие.',409);
    }
}

function integrations_save(string $provider, int $version, bool $enabled, array $keys): array {
    if (array_diff(array_keys($keys),INTEGRATION_FIELDS[$provider])) {
        throw new ApiError('integration_input','Неизвестный параметр интеграции.',422);
    }
    $trimmed=[];
    foreach ($keys as $field=>$value) {
        if (!is_string($value)) throw new ApiError('integration_input','Проверьте формат ключей.',422);
        if ($field!=='password') $value=trim($value);
        if ($value==='') continue;
        $valid=match ($provider) {
            'mail'=>integration_mail_field_valid($field,$value),
            'onec-demo'=>integration_onec_field_valid($field,$value),
            INTEGRATION_ONEC_LIVE_PROVIDER=>$field==='apiUrl'
                ? integration_onec_live_url_allowed($value) : integration_onec_field_valid($field,$value),
            INTEGRATION_IP_REPORTS_PROVIDER=>integration_ip_reports_field_valid($field,$value),
            default=>integration_key_valid($field,$value,$provider),
        };
        if (!$valid) {
            if ($provider===INTEGRATION_ONEC_LIVE_PROVIDER && $field==='apiUrl') {
                throw new ApiError('integration_input','Укажите адрес OData боевой 1С, разрешённый в настройках сервера.',422);
            }
            throw new ApiError('integration_input','Проверьте формат ключей.',422);
        }
        if ($provider===INTEGRATION_ONEC_LIVE_PROVIDER && $field==='apiUrl') $value=integration_onec_live_url_normalize($value);
        $trimmed[$field]=$value;
    }
    return integrations_edit(static function(array $state) use ($provider,$version,$enabled,$trimmed): array {
        $old=$state[$provider];
        integrations_version($old,$version);
        $keys=$trimmed+$old['keys'];
        if ($enabled && !integrations_has_keys($provider,$keys)) {
            throw new ApiError('integration_credentials','Сначала сохраните учётные данные интеграции.',422);
        }
        $changed=$keys!=$old['keys'];
        if ($old['enabled']!==$enabled || $changed) {
            $state[$provider]=[
                'version'=>$version+1,'enabled'=>$enabled,'keys'=>$keys,
                'lastCheck'=>$changed ? null : $old['lastCheck'],
            ];
            if (!$changed && isset($old['oidc'])) $state[$provider]['oidc']=$old['oidc'];
        }
        return $state;
    },$provider)[$provider];
}

// For future workflows that have been explicitly enabled.
function integrations_enabled_keys(string $provider): array {
    $settings=integrations_read($provider===INTEGRATION_ONEC_LIVE_PROVIDER)[$provider];
    if (!$settings['enabled']) throw new IntegrationServiceError('disabled','Интеграция отключена.');
    return $settings['keys'];
}

function integrations_reveal(string $provider, string $field, int $version): string {
    if (!in_array($field,INTEGRATION_FIELDS[$provider]??[],true)) {
        throw new ApiError('integration_input','Выберите поле интеграции.',422);
    }
    $settings=integrations_read($provider===INTEGRATION_ONEC_LIVE_PROVIDER)[$provider];
    integrations_version($settings,$version);
    if (!isset($settings['keys'][$field])) {
        throw new ApiError('integration_credentials','Значение ещё не сохранено.',404);
    }
    return $settings['keys'][$field];
}

function integrations_check(string $provider, int $version, ?callable $transport=null, ?callable $mailAuthenticate=null): array {
    $settings=integrations_read($provider===INTEGRATION_ONEC_LIVE_PROVIDER)[$provider];
    integrations_version($settings,$version);
    $keys=$settings['keys'];
    if (!integrations_has_keys($provider,$keys)) {
        throw new ApiError('integration_credentials','Сначала сохраните учётные данные интеграции.',422);
    }
    if (in_array($provider,['onec-demo',INTEGRATION_ONEC_LIVE_PROVIDER],true)) {
        $check=integration_onec_check($keys,$transport,$provider)+['checkedAt'=>gmdate('c')];
        return integrations_store_check($provider,$version,$check);
    }
    if ($provider==='kontur-logistics') {
        $check=integration_kontur_check($keys['apiKey'],$transport);
        return integrations_store_check($provider,$version,$check+['checkedAt'=>gmdate('c')]);
    }
    if ($provider===INTEGRATION_DIADOC_PROVIDER) {
        return integrations_store_check($provider,$version,integration_diadoc_check($version)+['checkedAt'=>gmdate('c')]);
    }
    if ($provider===INTEGRATION_IP_REPORTS_PROVIDER) {
        return integrations_store_check($provider,$version,integration_ip_reports_check($keys,$transport)+['checkedAt'=>gmdate('c')]);
    }
    $outcome='ok';
    $message=match($provider) {
        'telegram'=>'Telegram подтвердил данные бота.',
        'dadata'=>'DaData нашла организацию по проверочному ИНН.',
        'mail'=>'Почта подтвердила вход по IMAP и SMTP.',
        'max'=>'MAX подтвердил данные бота.',
    };
    try {
        if ($provider==='telegram') {
            integration_telegram_get_me($keys['token'],$transport);
        } elseif ($provider==='max') {
            integration_max_get_me($keys['token'],$transport);
        } elseif ($provider==='mail') {
            integration_mail_check($keys['login'],$keys['password'],$mailAuthenticate);
        } elseif (!integration_dadata_find_company($keys['apiKey'],'7721581040',null,$transport)) {
            throw new IntegrationServiceError('response','DaData не нашла организацию по проверочному ИНН.');
        }
    } catch (IntegrationServiceError $error) {
        $outcome=$error->kind;
        $message=$error->getMessage();
    } catch (Throwable) {
        $outcome='unavailable';
        $message='Не удалось проверить подключение.';
    }
    return integrations_store_check($provider,$version,['outcome'=>$outcome,'message'=>$message,'checkedAt'=>gmdate('c')]);
}

function integrations_store_check(string $provider, int $version, array $check): array {
    return integrations_edit(static function(array $state) use ($provider,$version,$check): array {
        integrations_version($state[$provider],$version);
        $state[$provider]['lastCheck']=$check;
        return $state;
    },$provider)[$provider];
}

function integrations_route(string $path, ?callable $transport=null, ?callable $mailAuthenticate=null): void {
    workspace_role_matrix_require('integrations.view');
    $method=$_SERVER['REQUEST_METHOD'];
    if ($path==='/system/integrations' && $method==='GET') {
        $tabIssue=$_GET['tabIssue']??null;
        if (in_array($tabIssue,['session-changed','startup-failed'],true)) {
            $query=$_GET;
            unset($query['tabIssue']);
            $tabRetryUrl=app_url_path($path).($query ? '?'.http_build_query($query) : '');
            $tabMessageEmbedded=false;
        } else {
            $_GET['catalog']='integrations';
            require_once __DIR__.'/Vitrine.php';
            render_vitrine();
            return;
        }
        require __DIR__.'/../views/vitrine.php';
        return;
    }
    if ($method!=='POST' || !in_array($path,['/api/system/integrations','/api/system/integrations/reveal'],true)) {
        throw new ApiError('method_not_allowed','Метод не поддерживается.',405);
    }
    workspace_role_matrix_require('integrations.edit');
    $body=wbody();
    $provider=$body['provider']??null;
    $version=$body['version']??null;
    if (!is_string($provider) || !isset(INTEGRATION_FIELDS[$provider]) || !is_int($version) || $version<0) {
        throw new ApiError('integration_input','Выберите сервис и обновите его настройки.',422);
    }
    if ($path==='/api/system/integrations/reveal') {
        if (!integrations_superadmin()) throw new ApiError('forbidden','Показ секретов доступен суперадмину.',403);
        $field=$body['field']??null;
        if (($_SERVER['QUERY_STRING']??'')!=='' || count($body)!==3 || !is_string($field)) {
            throw new ApiError('integration_input','Выберите одно поле интеграции.',422);
        }
        header('Cache-Control: no-store');
        json_response(['value'=>integrations_reveal($provider,$field,$version)]);
    }
    $action=$body['action']??null;
    if ($action==='save' && is_bool($body['enabled']??null) && is_array($body['keys']??null)) {
        $settings=integrations_save($provider,$version,$body['enabled'],$body['keys']);
    } elseif ($action==='toggle' && is_bool($body['enabled']??null)) {
        $settings=integrations_save($provider,$version,$body['enabled'],[]);
    } elseif ($action==='check') {
        $checkStarted=hrtime(true);
        $settings=integrations_check($provider,$version,$transport,$mailAuthenticate);
        if ($provider===INTEGRATION_DIADOC_PROVIDER) {
            require_once __DIR__.'/IntegrationConnectionJournal.php';
            $actor=workspace_current_user();
            $check=$settings['lastCheck'];
            $duration=(int)((hrtime(true)-$checkStarted)/1000000);
            integration_connection_journal_add((int)$actor['id'],$actor['name'],'Интеграции · '.INTEGRATION_DIADOC_TITLE,
                $check['outcome'],$duration,['provider'=>$provider,'operation'=>'check','url'=>INTEGRATION_DIADOC_API],[
                    ['resource'=>'Ящики организации','outcome'=>$check['outcome'],'tls'=>$check['outcome']==='ok','durationMs'=>$duration],
                ]);
        }
        if ($provider===INTEGRATION_IP_REPORTS_PROVIDER) {
            require_once __DIR__.'/IntegrationConnectionJournal.php';
            $actor=workspace_current_user();
            $check=$settings['lastCheck'];
            integration_connection_journal_add((int)$actor['id'],$actor['name'],'Интеграции · '.INTEGRATION_IP_REPORTS_TITLE,
                $check['outcome'],(int)((hrtime(true)-$checkStarted)/1000000),['provider'=>$provider,'operation'=>'check'],$check['checks']);
        }
    } else {
        throw new ApiError('integration_input','Укажите действие интеграции.',422);
    }
    json_response(['settings'=>integrations_status($provider,$settings)]);
}
