<?php
declare(strict_types=1);
const APP_MARKER = 'dltk-v3-server-v1';
const WORKSPACE_ENFORCE_DATE_RESTRICTIONS = false;
const VYVOZ_DOCUMENT_BOT_LOOKUP = '/api/integrations/vyvoz-documents/lookup';
const VYVOZ_DOCUMENT_BOT_MARKS = '/api/integrations/vyvoz-documents/marks';
function project_root(): string { return dirname(__DIR__,3); }
final class ApiError extends RuntimeException {
    public function __construct(public string $publicCode,public string $publicMessage,public int $httpStatus=400,public array $details=[]) { parent::__construct($publicCode); }
}
function runtime_config(): array {
    static $config;
    if(is_array($config))return $config;
    $file=getenv('DLTK_CONFIG_FILE') ?: project_root().'/config/runtime.ini';
    if(!is_file($file)||!is_readable($file))throw new ApiError('configuration_unavailable','Серверная конфигурация недоступна.',503);
    $parsed=@parse_ini_file($file,true,INI_SCANNER_RAW);
    if(!is_array($parsed)||!is_array($parsed['workspace']??null))throw new ApiError('configuration_invalid','Серверная конфигурация некорректна.',503);
    $config=$parsed['workspace'];
    $config['APP_BASE_PATH']=$config['APP_BASE_PATH']??'';
    if(!is_string($config['APP_BASE_PATH'])||($config['APP_BASE_PATH']!==''&&!preg_match('~^/(?:[A-Za-z0-9_-]+)(?:/[A-Za-z0-9_-]+)*$~D',$config['APP_BASE_PATH'])))throw new ApiError('configuration_invalid','Некорректный путь приложения.',503);
    $config['APP_SESSION_COOKIE']=$config['APP_SESSION_COOKIE']??'dltk_v3_server';
    if(!is_string($config['APP_SESSION_COOKIE'])||!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D',$config['APP_SESSION_COOKIE']))throw new ApiError('configuration_invalid','Некорректное имя cookie сессии.',503);
    foreach(['APP_URL','WS_URL','DB_NAME','DB_USER','DB_PASSWORD','PRIVATE_DIR'] as $key)if(!array_key_exists($key,$config)||!is_string($config[$key])||($key!=='DB_PASSWORD'&&$config[$key]===''))throw new ApiError('configuration_invalid','Не все параметры сервера настроены.',503);
    $config['DB_SOCKET']=$config['DB_SOCKET']??'';
    if(!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D',$config['DB_NAME'])||!is_string($config['DB_SOCKET']))throw new ApiError('configuration_invalid','Некорректные параметры рабочей БД.',503);
    if($config['DB_SOCKET']!==''){
        if(!str_starts_with($config['DB_SOCKET'],'/')||preg_match('/[;\x00-\x1F\x7F]/',$config['DB_SOCKET']))throw new ApiError('configuration_invalid','DB_SOCKET должен быть абсолютным путём Unix-сокета.',503);
    }else{
        $config['DB_HOST']=$config['DB_HOST']??'127.0.0.1';$config['DB_PORT']=$config['DB_PORT']??'3306';
        if(!is_string($config['DB_HOST'])||$config['DB_HOST']===''||!is_string($config['DB_PORT'])||!ctype_digit($config['DB_PORT'])||(int)$config['DB_PORT']<1||(int)$config['DB_PORT']>65535||preg_match('/[;\x00-\x20]/',$config['DB_HOST']))throw new ApiError('configuration_invalid','Некорректные TCP-параметры рабочей БД.',503);
    }
    $app=parse_url($config['APP_URL']);$ws=parse_url($config['WS_URL']);
    if(!is_array($app)||!in_array($app['scheme']??'',['http','https'],true)||empty($app['host'])||isset($app['user'])||isset($app['pass'])||isset($app['query'])||isset($app['fragment'])||!in_array($app['path']??'',['','/'],true))throw new ApiError('configuration_invalid','APP_URL должен содержать только адрес отдельного сайта.',503);
    if(!is_array($ws)||!in_array($ws['scheme']??'',['ws','wss'],true)||empty($ws['host'])||isset($ws['user'])||isset($ws['pass'])||isset($ws['fragment'])||isset($ws['query'])||($app['scheme']==='https'&&$ws['scheme']!=='wss'))throw new ApiError('configuration_invalid','Некорректный адрес WebSocket.',503);
    return $config;
}
function configured_origin(string $url): string {
    $parts=parse_url($url);$scheme=strtolower($parts['scheme']);$host=strtolower($parts['host']);$port=(int)($parts['port']??0);
    $default=in_array($scheme,['https','wss'],true)?443:80;
    return $scheme.'://'.$host.($port&&$port!==$default?':'.$port:'');
}
function private_dir(): string { return runtime_config()['PRIVATE_DIR']; }
function vitrine_tab_lock_secret(): string {
    $path = private_dir().'/vitrine-tab-lock.key';
    $secret = @file_get_contents($path, false, null, 0, 65);
    if ($secret === false || strlen($secret) !== 64 || !ctype_xdigit($secret)) {
        $file = @fopen($path, 'c+b');
        if ($file === false) return '';
        try {
            if (!@flock($file, LOCK_EX)) return '';
            $secret = stream_get_contents($file, 65);
            if ($secret === '') {
                $secret = bin2hex(random_bytes(32));
                @chmod($path, 0600);
                if (@fwrite($file, $secret) !== 64 || !@fflush($file)) {
                    @ftruncate($file, 0);
                    return '';
                }
            }
        } finally {
            fclose($file);
        }
    }
    if (!is_string($secret) || strlen($secret) !== 64 || !ctype_xdigit($secret)) return '';
    return $secret;
}
function vitrine_tab_account_key(int $userId): string {
    $secret=vitrine_tab_lock_secret();
    return $secret==='' ? '' : hash_hmac('sha256', "dltk-vitrine-tab\0".app_url_path('/')."\0".$userId, $secret);
}

function app_url_path(string $path='/'): string {
    if(!str_starts_with($path,'/')||str_starts_with($path,'//'))throw new InvalidArgumentException('Expected application-relative absolute path');
    return runtime_config()['APP_BASE_PATH'].$path;
}
function app_route_path(string $path): string {
    $base=runtime_config()['APP_BASE_PATH'];
    if($base==='')return $path;
    if($path===$base)return '/';
    if(!str_starts_with($path,$base.'/'))throw new ApiError('not_found','Страница не найдена.',404);
    return substr($path,strlen($base));
}
function app_is_html_navigation(): bool {
    return ($_SERVER['REQUEST_METHOD']??'')==='GET'
        && ($_SERVER['HTTP_SEC_FETCH_MODE']??'navigate')==='navigate'
        && str_contains($_SERVER['HTTP_ACCEPT']??'','text/html');
}
function json_response(array $body,int $status=200): never {
    http_response_code($status);header('Content-Type: application/json; charset=utf-8');
    $diagnostics = class_exists(DiagnosticsRequest::class, false) ? DiagnosticsRequest::$active : null;
    if ($status>=400) $diagnostics?->classifyFailure($status,$body['error']['code']??null);
    $encodingStart = $diagnostics ? hrtime(true) : null;
    $output = json_encode($body,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    $diagnostics?->add('encode', $encodingStart);
    echo $output;exit;
}
function log_workspace_failure(Throwable $error): void {
    try {
        $request=class_exists(DiagnosticsRequest::class,false) ? DiagnosticsRequest::$active : null;
        $id=$request?->id() ?? bin2hex(random_bytes(12));
        $kind=match (true) {
            $error instanceof PDOException=>'database',
            $error instanceof TypeError || $error instanceof LogicException=>'application',
            default=>'unexpected',
        };
        error_log(sprintf('DLTK request=%s status=503 category=%s at=%s:%d',
            $id,$kind,basename($error->getFile()),$error->getLine()));
    } catch (Throwable) {
        // Failure handling must still return the stable client response.
    }
}
function app_frame_headers(bool $embeddedCatalog=false): void {
    $ancestors=$embeddedCatalog ? "'self'" : "'none'";
    $scriptSources="'self'";
    if (!$embeddedCatalog && (runtime_config()['EZZ_DIADOC_SEND_ENABLED']??null)==='1'
        && parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)===app_url_path('/vitrine')) {
        $scriptSources.=' chrome-extension://pfhgbfnnjiafkhfdkmpiflachepdcjod/nmcades_plugin_api.js'
            .' chrome-extension://iifchhfnnmpdbibifmljnfjhpififfog/nmcades_plugin_api.js'
            .' chrome-extension://epebfcehmdedogndhlcacafjaacknbcm/nmcades_plugin_api.js';
    }
    header('X-Frame-Options: '.($embeddedCatalog ? 'SAMEORIGIN' : 'DENY'));
    header("Content-Security-Policy: default-src 'self'; script-src $scriptSources; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self' ".configured_origin(runtime_config()['WS_URL'])."; frame-ancestors $ancestors; base-uri 'none'; form-action 'self'");
}

function secure_request(bool $documentBot=false): void {
    $config=runtime_config();$origin=configured_origin($config['APP_URL']);$authority=substr($origin,strpos($origin,'://')+3);
    if(strtolower($_SERVER['HTTP_HOST']??'')!==$authority)throw new ApiError('invalid_host','Неизвестный адрес сервера.',403);
    header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');app_frame_headers();
    if ($documentBot) return; // These exact routes authenticate with a dedicated header and never open a session.
    ini_set('display_errors','0');ini_set('log_errors','0');ini_set('session.use_strict_mode','1');
    session_name($config['APP_SESSION_COOKIE']);
    session_set_cookie_params(['httponly'=>true,'secure'=>str_starts_with($origin,'https://'),'samesite'=>'Strict','path'=>app_url_path('/')]);
    session_start();
    if(!isset($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
    if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD','OPTIONS'],true)){
        if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??'')){
            session_write_close();throw new ApiError('csrf','Обновите страницу и повторите действие.',403);
        }
    }
    session_write_close();
}
function csrf_token(): string { return (string)$_SESSION['csrf']; }
function blob_json(?string $blob): array {
    if($blob===null||$blob==='')return [];
    $decoded=@gzuncompress($blob);if($decoded===false)throw new ApiError('invalid_snapshot','Не удалось прочитать сохранённые данные.',500);
    return json_decode($decoded,true,512,JSON_THROW_ON_ERROR);
}
function utc_iso(?string $value): ?string { return $value?str_replace(' ','T',$value).'Z':null; }
function column_letter(int $n): string { $out='';while($n>0){$n--;$out=chr(65+$n%26).$out;$n=intdiv($n,26);}return $out; }
function column_number(string $letter): int {
    if(!preg_match('/^[A-Z]{1,3}$/D',$letter))throw new ApiError('invalid_column','Укажите букву столбца.');
    $out=0;foreach(str_split($letter) as $c)$out=$out*26+ord($c)-64;return $out;
}
function cell_value(array $cell): mixed {
    $value=$cell['effectiveValue']??$cell['userEnteredValue']??[];
    foreach(['stringValue','numberValue','boolValue','errorValue','formulaValue'] as $key)if(array_key_exists($key,$value))return $value[$key];
    return null;
}
function visible_value(mixed $value): mixed { return is_array($value)?($value['message']??$value['type']??json_encode($value,JSON_UNESCAPED_UNICODE)):$value; }
