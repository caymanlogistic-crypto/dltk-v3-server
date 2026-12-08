<?php
declare(strict_types=1);

final class IntegrationServiceError extends RuntimeException {
    public function __construct(public readonly string $kind, string $message, public readonly ?int $httpStatus=null) {
        parent::__construct($message);
    }
}

// Adapted from the isolated DLTK API Tests/check-all.php HTTP transport.
function integration_http_json(string $service, string $url, ?array $payload, array $headers, ?string $proxy=null): array {
    if (!function_exists('curl_init')) {
        throw new IntegrationServiceError('unavailable','На сервере недоступен HTTP-клиент интеграций.');
    }
    $body = '';
    $options = [
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>10,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function ($connection, string $chunk) use (&$body): int {
            if (strlen($body)+strlen($chunk)>1048576) return 0;
            $body.=$chunk;
            return strlen($chunk);
        },
    ];
    if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        $options[CURLOPT_SSL_OPTIONS]=CURLSSLOPT_NATIVE_CA;
    }
    if ($proxy!==null) $options[CURLOPT_PROXY]=$proxy;
    $headers[]='Accept: application/json';
    if ($payload!==null) {
        $headers[]='Content-Type: application/json; charset=utf-8';
        $options[CURLOPT_POST]=true;
        $options[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER]=$headers;
    $connection=curl_init($url);
    if ($connection===false || !curl_setopt_array($connection,$options) || curl_exec($connection)===false) {
        throw new IntegrationServiceError('unavailable',"Не удалось подключиться к $service.");
    }
    $status=curl_getinfo($connection,CURLINFO_RESPONSE_CODE);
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

function integration_key_valid(string $value): bool {
    return preg_match('/^[A-Za-z0-9_-]{8,256}$/D',$value)===1;
}
