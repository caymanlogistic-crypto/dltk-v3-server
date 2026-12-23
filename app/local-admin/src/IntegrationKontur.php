<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_KONTUR_PROVIDER='kontur-logistics';
const INTEGRATION_KONTUR_TITLE='Контур.Логистика';
const INTEGRATION_KONTUR_URL='https://logist-api.kontur.ru';
const INTEGRATION_KONTUR_OUTCOMES=[
    'ok'=>'Успешно', 'credentials'=>'Ошибка входа', 'rate_limit'=>'Превышен лимит запросов',
    'upstream'=>'Ошибка Контур.Логистики', 'response'=>'Неожиданный ответ',
    'unavailable'=>'Подключение недоступно', 'storage'=>'Ошибка сохранения', 'configuration'=>'Не настроено',
    'size'=>'Архив превышает 128 МБ', 'partial'=>'Частично загружено', 'running'=>'Загрузка', 'interrupted'=>'Загрузка прервана', 'disabled'=>'Интеграция отключена',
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

function integration_kontur_save_waybill_draft(string $key,string $xml,string $filename): array {
    if (!integration_key_valid('apiKey',$key)) {
        throw new IntegrationServiceError('credentials','Проверьте API-ключ Контур.Логистики.');
    }
    if (!class_exists(CURLStringFile::class)) {
        throw new IntegrationServiceError('configuration','На сервере недоступна загрузка черновика Контур.Логистики.');
    }
    return integration_http_json(INTEGRATION_KONTUR_TITLE,INTEGRATION_KONTUR_URL.'/v1/transportations/documents/draft?draftAction=SavedDraft',
        ['draft'=>new CURLStringFile($xml,$filename,'application/xml')],['x-kontur-apikey: '.$key],multipart:true);
}

function integration_kontur_send_waybill(string $key,string $transportation,string $filename,string $xml,string $signature): array {
    if (!integration_key_valid('apiKey',$key) || !integration_kontur_uuid($transportation)
        || !preg_match('/^ON_TRNACLGROT_[A-Za-z0-9._@-]+\.xml$/D',$filename)) {
        throw new IntegrationServiceError('configuration','Не удалось подготовить отправку Т1 в Контур.Логистику.');
    }
    // Both files belong to the same repeated multipart field.
    $boundary='dltk-'.bin2hex(random_bytes(24));
    $body='';
    foreach ([[$filename,'application/xml',$xml],[$filename.'.sig','application/octet-stream',$signature]] as [$name,$type,$data]) {
        $body.="--$boundary\r\nContent-Disposition: form-data; name=\"formFiles\"; filename=\"$name\"\r\n"
            ."Content-Type: $type\r\n\r\n".$data."\r\n";
    }
    $response=integration_http_bytes(INTEGRATION_KONTUR_TITLE,INTEGRATION_KONTUR_URL
        .'/v1/transportations/documents?transportationId='.rawurlencode($transportation),
        ['x-kontur-apikey: '.$key,'Accept: application/json','Content-Type: multipart/form-data; boundary='.$boundary],
        $body."--$boundary--\r\n",limit:262144,timeout:25,captureValidationBody:true);
    $result=json_decode($response,true);
    if (!is_array($result) || !integration_kontur_uuid($result['transportationId']??null)
        || strcasecmp($result['transportationId'],$transportation)!==0
        || !integration_kontur_uuid($result['titleId']??null)) {
        throw new IntegrationServiceError('response','Контур.Логистика не подтвердила приём подписанного Т1.');
    }
    return $result;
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
    return ['provider'=>INTEGRATION_KONTUR_PROVIDER,'method'=>$operation==='sync' ? 'GET, POST' : 'GET','url'=>INTEGRATION_KONTUR_URL,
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

function integration_kontur_epl_archive_path(string $box,string $id,string $modified): string {
    return private_dir().'/kontur-epl/'.hash('sha256',$box.'|'.$id.'|'.$modified).'.zip';
}

const INTEGRATION_KONTUR_ARCHIVE_MAX_BYTES=134217728;

function integration_kontur_archive_transfer(string $key,string $id,string $path,bool $epl): object {
    if (!integration_kontur_uuid($id) || !integration_key_valid('apiKey',$key)) {
        throw new IntegrationServiceError('credentials','Проверьте реквизиты Контур.Логистики.');
    }
    $folder=dirname($path);
    if (!is_dir($folder) && !@mkdir($folder,0700,true) && !is_dir($folder)) {
        throw new IntegrationServiceError('storage','Не удалось подготовить хранилище Контур.Логистики.');
    }
    $temp=tempnam($folder,'.etrn-');
    if ($temp===false) throw new IntegrationServiceError('storage','Не удалось подготовить файл ЭТрН.');
    $file=fopen($temp,'w+b');
    if ($file===false) {
        unlink($temp);
        throw new IntegrationServiceError('storage','Не удалось открыть файл архива Контур.Логистики.');
    }
    $transfer=(object)['file'=>$file,'temp'=>$temp,'path'=>$path,'size'=>0];
    $url=$epl ? INTEGRATION_KONTUR_URL.'/v1/epls/'.$id.'/full-docflow'
        : INTEGRATION_KONTUR_URL.'/v1/transportations/'.$id.'/full-docflow?includeAttachments=true&includePowersOfAttorney=true';
    $curl=curl_init($url);
    $options=[
        CURLOPT_HTTPHEADER=>['x-kontur-apikey: '.$key,'Accept: application/zip'],
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>90,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function($connection,string $chunk) use ($transfer): int {
            $transfer->size+=strlen($chunk);
            if ($transfer->size>INTEGRATION_KONTUR_ARCHIVE_MAX_BYTES) return 0;
            return fwrite($transfer->file,$chunk) ?: 0;
        },
    ];
    if ($epl) {
        $options[CURLOPT_HTTPHEADER][]='Content-Type: application/json';
        $options[CURLOPT_POST]=true;
        $options[CURLOPT_POSTFIELDS]=wjson(['includeTitles'=>['includeSignatures'=>true],'includePrintForm'=>(object)[]]);
    }
    if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
    }
    if ($curl===false || !curl_setopt_array($curl,$options)) {
        fclose($file);
        unlink($temp);
        throw new IntegrationServiceError('unavailable','Не удалось запустить загрузку архива ЭТрН.');
    }
    $transfer->curl=$curl;
    return $transfer;
}

function integration_kontur_save_archive(object $transfer,int $result): bool {
    $http=curl_getinfo($transfer->curl,CURLINFO_RESPONSE_CODE);
    if ($http===404) return false;
    if ($result!==CURLE_OK || $http!==200) {
        $outcome=match (true) {
            in_array($http,[401,403],true)=>'credentials',
            $http===429=>'rate_limit',
            $transfer->size>INTEGRATION_KONTUR_ARCHIVE_MAX_BYTES=>'size',
            $result!==CURLE_OK=>'unavailable',
            default=>'upstream',
        };
        throw new IntegrationServiceError($outcome,'Не удалось загрузить архив ЭТрН.',$http ?: null);
    }
    rewind($transfer->file);
    if (!in_array(fread($transfer->file,4),["PK\x03\x04","PK\x05\x06"],true)) {
        throw new IntegrationServiceError('response','Вместо архива ЭТрН получен неожиданный ответ.',200);
    }
    fclose($transfer->file);
    if (!chmod($transfer->temp,0600) || !rename($transfer->temp,$transfer->path)) {
        throw new IntegrationServiceError('storage','Не удалось сохранить архив ЭТрН.');
    }
    return true;
}

/** @return array<string,bool|IntegrationServiceError> */
function integration_kontur_download_archives(string $key,array $requests,bool $epl=false): array {
    static $multi;
    $multi??=curl_multi_init();
    $transfers=$ids=$outcomes=[];
    try {
        foreach ($requests as $id=>$path) {
            $transfer=integration_kontur_archive_transfer($key,$id,$path,$epl);
            $transfers[$id]=$transfer;
            $ids[spl_object_id($transfer->curl)]=$id;
            if (curl_multi_add_handle($multi,$transfer->curl)!==CURLM_OK) {
                throw new IntegrationServiceError('unavailable','Не удалось начать запрос архива ЭТрН.');
            }
        }
        do {
            $state=curl_multi_exec($multi,$active);
            if ($state!==CURLM_OK) {
                throw new IntegrationServiceError('unavailable','Прервана загрузка архивов ЭТрН.');
            }
            while ($finished=curl_multi_info_read($multi)) {
                $id=$ids[spl_object_id($finished['handle'])];
                try {
                    $outcomes[$id]=integration_kontur_save_archive($transfers[$id],$finished['result']);
                } catch (IntegrationServiceError $error) {
                    $outcomes[$id]=$error;
                }
            }
            if ($active && curl_multi_select($multi,1.0)===-1) usleep(10000);
        } while ($active);
        if (count($outcomes)!==count($transfers)) {
            throw new IntegrationServiceError('unavailable','Не все запросы архивов ЭТрН завершились.');
        }
        return $outcomes;
    } finally {
        foreach ($transfers as $transfer) {
            curl_multi_remove_handle($multi,$transfer->curl);
            if (is_resource($transfer->file)) fclose($transfer->file);
            if (is_file($transfer->temp)) unlink($transfer->temp);
        }
    }
}
