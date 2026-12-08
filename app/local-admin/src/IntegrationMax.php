<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_MAX_API='https://platform-api2.max.ru';

function integration_max_request(string $token, string $path, ?array $payload, ?callable $transport): array {
    if (!integration_key_valid($token)) throw new IntegrationServiceError('credentials','Проверьте токен MAX.');
    $transport??='integration_http_json';
    try {
        return $transport('MAX',INTEGRATION_MAX_API.$path,$payload,['Authorization: '.$token]);
    } catch (IntegrationServiceError $error) {
        if ($payload!==null && $error->httpStatus===403) {
            throw new IntegrationServiceError('forbidden','MAX не разрешил боту отправить сообщение в этот чат.',403);
        }
        throw $error;
    }
}

function integration_max_get_me(string $token, ?callable $transport=null): array {
    $bot=integration_max_request($token,'/me',null,$transport);
    $username=$bot['username']??null;
    if (!is_int($bot['user_id']??null) || $bot['user_id']<=0 || ($bot['is_bot']??null)!==true
        || ($username!==null && !is_string($username))) {
        throw new IntegrationServiceError('response','MAX не подтвердил данные бота.',200);
    }
    return ['id'=>$bot['user_id'],'username'=>$username];
}

function integration_max_send_message(string $token, int $chatId, string $text, bool $notify=true, ?callable $transport=null, array $attachments=[]): string {
    if ($chatId===0 || trim($text)==='' || mb_strlen($text,'UTF-8')>4000) {
        throw new IntegrationServiceError('input','Укажите чат MAX и текст до 4000 символов.');
    }
    $payload=['text'=>$text,'notify'=>$notify];
    if ($attachments) $payload['attachments']=$attachments;
    $result=integration_max_request($token,'/messages?chat_id='.$chatId,$payload,$transport);
    $id=$result['message']['body']['mid']??null;
    if (($result['message']['recipient']['chat_id']??null)!==$chatId || !is_string($id) || $id==='') {
        throw new IntegrationServiceError('response','MAX не подтвердил отправку сообщения в указанный чат.');
    }
    return $id;
}
