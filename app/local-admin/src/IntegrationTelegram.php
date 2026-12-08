<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_TELEGRAM_API='https://api.telegram.org';

function integration_telegram_token_valid(string $token): bool {
    return preg_match('/^[0-9]{6,16}:[A-Za-z0-9_-]{20,128}$/D',$token)===1;
}

function integration_telegram_http(string $service, string $url, ?array $payload, array $headers): array {
    $proxy=null;
    if (!getenv('HTTPS_PROXY') && !getenv('https_proxy')) {
        $proxy=getenv('http_proxy') ?: getenv('HTTP_PROXY') ?: null;
    }
    return integration_http_json($service,$url,$payload,$headers,$proxy);
}

function integration_telegram_request(string $token, string $method, ?array $payload, ?callable $transport): array {
    if (!in_array($method,['getMe','sendMessage'],true)) throw new LogicException('Unsupported Telegram operation.');
    if (!integration_telegram_token_valid($token)) throw new IntegrationServiceError('credentials','Проверьте токен Telegram.');
    $transport??='integration_telegram_http';
    $data=$transport('Telegram',INTEGRATION_TELEGRAM_API.'/bot'.$token.'/'.$method,$payload,[]);
    if (($data['ok']??null)!==true || !is_array($data['result']??null)) {
        throw new IntegrationServiceError('response','Telegram не подтвердил запрос.',200);
    }
    return $data['result'];
}

function integration_telegram_get_me(string $token, ?callable $transport=null): array {
    $bot=integration_telegram_request($token,'getMe',null,$transport);
    if (!is_int($bot['id']??null) || $bot['id']<=0 || ($bot['is_bot']??null)!==true
        || !is_string($bot['username']??null) || $bot['username']==='') {
        throw new IntegrationServiceError('response','Telegram не подтвердил данные бота.',200);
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
