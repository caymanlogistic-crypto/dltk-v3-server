<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_KONTUR_PROVIDER='kontur-logistics';
const INTEGRATION_KONTUR_TITLE='Контур.Логистика';
const INTEGRATION_KONTUR_URL='https://logist-api.kontur.ru';
const INTEGRATION_KONTUR_OUTCOMES=[
    'ok'=>'Успешно', 'credentials'=>'Ошибка входа', 'rate_limit'=>'Превышен лимит запросов',
    'upstream'=>'Ошибка Контур.Логистики', 'response'=>'Неожиданный ответ',
    'unavailable'=>'Подключение недоступно', 'storage'=>'Ошибка сохранения',
    'size'=>'Архив превышает 128 МБ', 'running'=>'Загрузка', 'interrupted'=>'Загрузка прервана', 'disabled'=>'Интеграция отключена',
];

function integration_kontur_uuid(mixed $value): bool {
    return is_string($value) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$value)===1;
}

function integration_kontur_get(string $key,string $path,?callable $transport=null): array {
    if (!integration_key_valid('apiKey',$key)) {
        throw new IntegrationServiceError('credentials','Проверьте API-ключ Контур.Логистики.');
    }
    return ($transport??'integration_http_json')(INTEGRATION_KONTUR_TITLE,INTEGRATION_KONTUR_URL.$path,
        null,['x-kontur-apikey: '.$key]);
}

function integration_kontur_organization(string $key,?callable $transport=null): array {
    $data=integration_kontur_get($key,'/v1/organizations/my',$transport);
    if (!integration_kontur_uuid($data['diadocBoxId']??null) || !is_string($data['inn']??null)
        || preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$data['inn'])!==1) {
        throw new IntegrationServiceError('response','Контур.Логистика не подтвердила данные организации.',200);
    }
    return $data;
}

function integration_kontur_elapsed(int $started): int {
    return (int)round((hrtime(true)-$started)/1000000);
}

function integration_kontur_outcome(Throwable $error): string {
    if ($error instanceof IntegrationServiceError && isset(INTEGRATION_KONTUR_OUTCOMES[$error->kind])) {
        return $error->kind;
    }
    return $error instanceof PDOException ? 'storage' : 'unavailable';
}

function integration_kontur_journal_parameters(string $operation): array {
    return ['provider'=>INTEGRATION_KONTUR_PROVIDER,'method'=>'GET','url'=>INTEGRATION_KONTUR_URL,
        'transport'=>'direct','operation'=>$operation];
}

function integration_kontur_diagnostics(string $resource,int $start,?Throwable $error,int $count): array {
    $http=$error instanceof IntegrationServiceError ? $error->httpStatus : ($error===null ? 200 : null);
    return ['resource'=>$resource,'outcome'=>$error===null ? 'ok' : integration_kontur_outcome($error),
        'http'=>$http,'tls'=>$http!==null,'rowCount'=>$count,'durationMs'=>integration_kontur_elapsed($start)];
}

function integration_kontur_check(string $key,?callable $transport=null): array {
    $started=hrtime(true);
    $failure=null;
    try {
        integration_kontur_organization($key,$transport);
    } catch (Throwable $error) {
        $failure=$error;
    }
    $check=integration_kontur_diagnostics('Организация',$started,$failure,$failure===null ? 1 : 0);
    $actor=workspace_current_user();
    require_once __DIR__.'/IntegrationConnectionJournal.php';
    integration_connection_journal_add((int)$actor['id'],$actor['name'],'Интеграции · Контур.Логистика',
        $check['outcome'],$check['durationMs'],integration_kontur_journal_parameters('check'),[$check]);
    return ['outcome'=>$check['outcome'],'message'=>$failure===null
        ? 'Контур.Логистика подтвердила данные организации.'
        : 'Контур.Логистика · '.INTEGRATION_KONTUR_OUTCOMES[$check['outcome']].'.'];
}

function integration_kontur_archive_path(string $box,string $id,string $modified): string {
    return private_dir().'/kontur-etrn/'.hash('sha256',$box.'|'.$id.'|'.$modified).'.zip';
}

function integration_kontur_download_archive(string $key,string $id,string $path): bool {
    if (!integration_kontur_uuid($id) || !integration_key_valid('apiKey',$key)) {
        throw new IntegrationServiceError('credentials','Проверьте реквизиты Контур.Логистики.');
    }
    $folder=dirname($path);
    if (!is_dir($folder) && !@mkdir($folder,0700,true) && !is_dir($folder)) {
        throw new IntegrationServiceError('storage','Не удалось подготовить хранилище ЭТрН.');
    }
    $temp=tempnam($folder,'.etrn-');
    if ($temp===false) throw new IntegrationServiceError('storage','Не удалось подготовить файл ЭТрН.');
    $file=null;
    try {
        $file=fopen($temp,'w+b');
        if ($file===false) throw new IntegrationServiceError('storage','Не удалось открыть файл ЭТрН.');
        $size=0;
        $url=INTEGRATION_KONTUR_URL.'/v1/transportations/'.$id
            .'/full-docflow?includeAttachments=true&includePowersOfAttorney=true';
        $curl=curl_init($url);
        $options=[
            CURLOPT_HTTPHEADER=>['x-kontur-apikey: '.$key,'Accept: application/zip'],
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>90,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function($connection,string $chunk) use ($file,&$size): int {
                $size+=strlen($chunk);
                if ($size>134217728) return 0;
                return fwrite($file,$chunk) ?: 0;
            },
        ];
        if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
        }
        if ($curl===false || !curl_setopt_array($curl,$options)) {
            throw new IntegrationServiceError('unavailable','Не удалось запустить загрузку архива ЭТрН.');
        }
        $result=curl_exec($curl);
        $http=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        if ($http===404) return false;
        if ($result===false || $http!==200) {
            $outcome=match (true) {
                in_array($http,[401,403],true)=>'credentials',
                $http===429=>'rate_limit',
                $size>134217728=>'size',
                $result===false=>'unavailable',
                default=>'upstream',
            };
            throw new IntegrationServiceError($outcome,'Не удалось загрузить архив ЭТрН.',$http ?: null);
        }
        rewind($file);
        if (!in_array(fread($file,4),["PK\x03\x04","PK\x05\x06"],true)) {
            throw new IntegrationServiceError('response','Вместо архива ЭТрН получен неожиданный ответ.',200);
        }
        fclose($file);
        $file=null;
        if (!chmod($temp,0600) || !rename($temp,$path)) {
            throw new IntegrationServiceError('storage','Не удалось сохранить архив ЭТрН.');
        }
        return true;
    } finally {
        if (is_resource($file)) fclose($file);
        if (is_file($temp)) unlink($temp);
    }
}
