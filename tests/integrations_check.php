<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Integrations.php';

function verify(bool $condition, string $test): void {
    if (!$condition) throw new RuntimeException($test);
}

$directory=sys_get_temp_dir().'/dltk-integrations-'.bin2hex(random_bytes(6));
mkdir($directory,0700);
$config=$directory.'/runtime.ini';
$settings=[
    'APP_URL'=>'http://127.0.0.1:10080','WS_URL'=>'ws://127.0.0.1:10081',
    'DB_NAME'=>'unused','DB_USER'=>'unused','DB_PASSWORD'=>'','PRIVATE_DIR'=>str_replace('\\','/',$directory),
];
file_put_contents($config,"[workspace]\n".implode("\n",array_map(
    static fn(string $name,string $value): string=>$name.'="'.$value.'"',array_keys($settings),array_values($settings))));
putenv('DLTK_CONFIG_FILE='.$config);

try {
    $fakeToken='1000000000:'.str_repeat('t',30);
    $fakeApiKey=str_repeat('a',32);
    $fakeSecret=str_repeat('s',32);
    verify(integrations_status('telegram',integrations_read()['telegram'])['saved']['token']===false,'Fresh configuration exposes no credential');
    $tg=integrations_save('telegram',0,true,['token'=>$fakeToken]);
    $dd=integrations_save('dadata',0,true,['apiKey'=>$fakeApiKey,'secretKey'=>$fakeSecret]);
    verify($tg['version']===1 && $dd['version']===1,'Independent provider revisions');
    $stored=file_get_contents($directory.'/integrations.enc');
    foreach ([$fakeToken,$fakeApiKey,$fakeSecret] as $credential) {
        verify(!str_contains($stored,$credential),'Stored configuration is encrypted');
        verify(!str_contains(json_encode(integrations_status('dadata',$dd)),$credential),'Public DaData settings are redacted');
        verify(!str_contains(json_encode(integrations_status('telegram',$tg)),$credential),'Public Telegram settings are redacted');
    }

    $calls=[];
    $mock=static function(string $service,string $url,?array $payload,array $headers)
        use (&$calls,$fakeToken,$fakeApiKey): array {
        if ($service==='Telegram') {
            verify($headers===[],'Telegram sends no provider authorization header');
            if ($url==='https://api.telegram.org/bot'.$fakeToken.'/getMe') {
                verify($payload===null,'getMe has no message payload');
                $calls[]='getMe';
                return ['ok'=>true,'result'=>['id'=>100,'is_bot'=>true,'username'=>'qa_bot']];
            }
            verify($url==='https://api.telegram.org/bot'.$fakeToken.'/sendMessage','Unexpected Telegram path');
            verify($payload===['chat_id'=>-123,'text'=>'QA payload'],'Only an explicit test chat receives the payload');
            $calls[]='sendMessage';
            return ['ok'=>true,'result'=>['message_id'=>10]];
        }
        verify($headers===['Authorization: Token '.$fakeApiKey],'Suggest uses only the API key');
        if (str_ends_with($url,'/findById/party')) {
            $calls[]='find';
            return ['suggestions'=>[
                ['value'=>'Another branch','data'=>['inn'=>$payload['query'],'kpp'=>'240153001']],
                ['value'=>'QA company','data'=>['inn'=>$payload['query'],'kpp'=>'240101001']],
            ]];
        }
        verify(str_ends_with($url,'/suggest/address') && $payload===['query'=>'Synthetic address','count'=>3],
            'Address route and bounded query');
        $calls[]='suggest';
        return ['suggestions'=>[['unrestricted_value'=>'QA address','data'=>['postal_code'=>'123456','fias_id'=>'qa']]]];
    };
    verify(integrations_check('telegram',1,$mock)['lastCheck']['outcome']==='ok','Telegram probe succeeds by repeating getMe only');
    verify(integrations_check('dadata',1,$mock)['lastCheck']['outcome']==='ok','DaData probe succeeds');
    verify($calls===['getMe','find'],'Settings probes never send or query Telegram updates');
    verify(integration_telegram_send_message(integrations_enabled_keys('telegram')['token'],-123,'QA payload',$mock)===10,
        'Mock transport confirms sendMessage without network');
    $companies=integration_dadata_find_company($fakeApiKey,'7707083893','240101001',$mock);
    verify(count($companies)===1 && $companies[0]['name']==='QA company','Optional KPP narrows normalized results');
    $address=integration_dadata_suggest_addresses($fakeApiKey,'Synthetic address',3,$mock);
    verify(count($address)===1 && $address[0]['fias_id']==='qa','Addresses use normalized fields');
    $disabled=integrations_save('telegram',1,false,['token'=>'  ']);
    verify($disabled['keys']['token']===$fakeToken && $disabled['lastCheck']['outcome']==='ok','Blank save preserves keys and check result');
    try { integrations_enabled_keys('telegram'); throw new RuntimeException('Disabled integration was returned'); }
    catch(IntegrationServiceError $error) { verify($error->kind==='disabled','Disabled service yields explicit status'); }
    try { integrations_save('telegram',1,true,[]); throw new RuntimeException('Stale save accepted'); }
    catch(ApiError $error) { verify($error->httpStatus===409,'Stale save is rejected'); }
    $errorProbe=integrations_check('dadata',1,static fn()=>throw new IntegrationServiceError('rate_limit','DaData занята.'));
    verify(integrations_status('dadata',$errorProbe)['lastCheck']['outcome']==='rate_limit','Provider failure remains distinct from saved key');
    $changed=integrations_save('dadata',1,true,['apiKey'=>str_repeat('b',32)]);
    verify($changed['lastCheck']===null && $changed['keys']['secretKey']===$fakeSecret,'Rotating one key clears status and preserves the other');
    echo "Integration checks passed.\n";
} finally {
    foreach (['runtime.ini','integrations.enc','integrations.key','integrations.lock'] as $name) {
        if(is_file($directory.'/'.$name)) unlink($directory.'/'.$name);
    }
    rmdir($directory);
}
