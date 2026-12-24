<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Integrations.php';
require __DIR__.'/../app/local-admin/src/WorkspaceKonturSync.php';
require __DIR__.'/../app/local-admin/src/WorkspaceTicketMax.php';

foreach (['WorkspaceTripMargin','WorkspaceTripDates','WorkspaceTripRowOrder','WorkspaceMarginRules','WorkspaceTripExpenseMax'] as $module) {
    require_once __DIR__.'/../app/local-admin/src/'.$module.'.php';
}

function verify(bool $condition, string $test): void {
    if (!$condition) throw new RuntimeException($test);
}

function mail_commands(string $protocol, string $login, string $password, array $replies): array {
    $commands=[];
    $read=static function() use (&$replies): string {
        return array_shift($replies)??throw new RuntimeException('Unexpected mail read');
    };
    $send=static function(string $command) use (&$commands): void {
        $commands[]=$command;
    };
    integration_mail_conversation($protocol,$login,$password,$read,$send);
    verify($replies===[],'Mail conversation consumed expected replies');
    return $commands;
}

$directory=sys_get_temp_dir().'/dltk-integrations-'.bin2hex(random_bytes(6));
mkdir($directory,0700);
$config=$directory.'/runtime.ini';
$settings=[
    'APP_URL'=>'http://127.0.0.1:10080','WS_URL'=>'ws://127.0.0.1:10081',
    'DB_NAME'=>'unused','DB_USER'=>'unused','DB_PASSWORD'=>'','PRIVATE_DIR'=>str_replace('\\','/',$directory),
    'ONEC_LIVE_ALLOWED_URL'=>'https://allowed-onec.example/accforward/odata/standard.odata/',
];
file_put_contents($config,"[workspace]\n".implode("\n",array_map(
    static fn(string $name,string $value): string=>$name.'="'.$value.'"',array_keys($settings),array_values($settings))));
putenv('DLTK_CONFIG_FILE='.$config);

try {
    $fakeToken='1000000000:'.str_repeat('t',30);
    $fakeMaxToken=str_repeat('m',34);
    $fakeApiKey=str_repeat('a',32);
    $fakeSecret=str_repeat('s',32);
    $collection=integration_onec_resource_url('incoming',['$top'=>1,'$filter'=>"Number eq 'A/B'"]);
    verify(str_starts_with($collection,INTEGRATION_ONEC_URL.'Document_')
        && str_contains($collection,'%24filter=Number%20eq%20%27A%2FB%27'),'1C URL encodes filters and keeps the configured origin');
    try { integration_onec_resource_url('https://elsewhere.invalid',[]); throw new RuntimeException('Unexpected 1C resource'); }
    catch (IntegrationServiceError $error) { verify($error->kind==='input','1C rejects arbitrary URLs'); }
    $connection=integration_onec_result(200,true,200,CURLE_OK,'{"value":[{"Ref_Key":"test-row"}]}',12);
    verify($connection['rowCount']===1 && $connection['outcome']==='ok','1C recognizes a valid collection');
    verify(integration_onec_result(200,true,401,CURLE_OK,'upstream-secret',12)['outcome']==='credentials',
        '1C distinguishes invalid credentials after VPN and TLS succeed');
    verify(integration_onec_result(503,false,0,CURLE_RECV_ERROR,'',12)['outcome']==='vpn',
        '1C distinguishes an unavailable VPN route');
    verify(integration_onec_result(0,true,200,CURLE_OK,'{"value":[]}',12,false)['outcome']==='ok',
        '1C accepts direct HTTPS without an HTTP CONNECT response');
    verify(integration_onec_result(0,false,0,CURLE_COULDNT_CONNECT,'',12,false)['outcome']==='unavailable',
        'Direct reachability errors are distinct from VPN and certificate failures');
    verify(integration_onec_http(['incoming'=>$collection],[],null,'invalid')['incoming']['outcome']==='configuration',
        'An invalid transport does not send an OData request');
    verify(integration_onec_result(200,true,200,CURLE_OK,'<html>',12)['outcome']==='response',
        '1C rejects HTML even with status 200');
    verify(integrations_status('telegram',integrations_read()['telegram'])['saved']['token']===false,'Fresh configuration exposes no credential');
    $tg=integrations_save('telegram',0,true,['token'=>$fakeToken]);
    $dd=integrations_save('dadata',0,true,['apiKey'=>$fakeApiKey,'secretKey'=>$fakeSecret]);
    verify($tg['version']===1 && $dd['version']===1,'Independent provider revisions');
    $legacy=integrations_read();
    unset($legacy['mail'],$legacy['max'],$legacy['onec-demo'],$legacy['kontur-logistics'],$legacy['diadoc'],$legacy['ip-reports'],$legacy[INTEGRATION_ONEC_LIVE_PROVIDER]);
    $iv=random_bytes(12);
    $cipher=openssl_encrypt(json_encode($legacy,JSON_THROW_ON_ERROR),'aes-256-gcm',integrations_encryption_key(false),
        OPENSSL_RAW_DATA,$iv,$tag,'dltk-integrations-v1',16);
    $legacyEnvelope=base64_encode($iv.$tag.$cipher);
    file_put_contents($directory.'/integrations.enc',$legacyEnvelope);
    verify(integrations_status('mail',integrations_read()['mail'])['canCheck']===false,'Legacy store adds empty mail on read');
    verify(integrations_status('max',integrations_read()['max'])['saved']['token']===false,'Legacy store adds empty MAX on read');
    verify(integrations_status('diadoc',integrations_read()['diadoc'])['canCheck']===false,'Legacy store adds empty Diadoc on read');
    verify(integrations_status('ip-reports',integrations_read()['ip-reports'])['canCheck']===false,'Legacy store adds empty IP on read');
    verify(file_get_contents($directory.'/integrations.enc')===$legacyEnvelope,'Legacy envelope is unmodified by read');
    $stored=file_get_contents($directory.'/integrations.enc');
    foreach ([$fakeToken,$fakeApiKey,$fakeSecret] as $credential) {
        verify(!str_contains($stored,$credential),'Stored configuration is encrypted');
        verify(!str_contains(json_encode(integrations_status('dadata',$dd)),$credential),'Public DaData settings are redacted');
        verify(!str_contains(json_encode(integrations_status('telegram',$tg)),$credential),'Public Telegram settings are redacted');
    }
    verify(integrations_reveal('dadata','apiKey',1)===$fakeApiKey,'Only explicitly selected field is returned');
    foreach ([['telegram','apiKey',1,422],['dadata','apiKey',0,409],['mail','password',0,404]] as [$provider,$field,$version,$http]) {
        try { integrations_reveal($provider,$field,$version); throw new RuntimeException('Unexpected reveal'); }
        catch(ApiError $error) { verify($error->httpStatus===$http,'Reveal rejects wrong provider field, stale revision, or missing key'); }
    }

    $fakeMailLogin='mailbox.qa@example.test';
    $fakeMailPassword=' QA mock "value" ';
    $mailLoginOnly=integrations_save('mail',0,false,['login'=>$fakeMailLogin]);
    verify(!integrations_status('mail',$mailLoginOnly)['canCheck'],'Mail check requires both credentials');
    try { integrations_save('mail',1,true,[]); throw new RuntimeException('Mail enabled while missing password'); }
    catch(ApiError $error) { verify($error->httpStatus===422,'Enabling incomplete mail is rejected'); }
    $mail=integrations_save('mail',1,true,['password'=>$fakeMailPassword]);
    verify(integrations_status('mail',$mail)['canCheck'],'Saved login and password enable mail check');
    verify(integrations_reveal('mail','password',2)===$fakeMailPassword,'Mail password whitespace is preserved');
    verify(!str_contains(json_encode(integrations_status('mail',$mail)),$fakeMailLogin),'Mail login is also hidden in settings');
    $mailProtocols=[];
    $mailProbe=static function(string $protocol,string $host,string $login,string $password)
        use (&$mailProtocols,$fakeMailLogin,$fakeMailPassword): void {
        verify($host===INTEGRATION_MAIL_HOST && $login===$fakeMailLogin && $password===$fakeMailPassword,
            'Mail uses the approved host and saved AUTH credentials');
        $mailProtocols[]=$protocol;
    };
    verify(integrations_check('mail',2,null,$mailProbe)['lastCheck']['outcome']==='ok','Mock mail authorization succeeds');
    verify($mailProtocols===['IMAP','SMTP'],'Mail check authenticates to both protocols');
    $partial=integrations_check('mail',2,null,static function(string $protocol): void {
        if ($protocol==='SMTP') throw new IntegrationServiceError('credentials','upstream-secret-placeholder');
    });
    verify($partial['lastCheck']['outcome']==='credentials'
        && str_contains($partial['lastCheck']['message'],'IMAP: вход подтверждён.')
        && str_contains($partial['lastCheck']['message'],'SMTP: не приняты учётные данные.')
        && !str_contains($partial['lastCheck']['message'],'upstream-secret-placeholder'),'Partial mail failure is sanitized');
    $mailDisabled=integrations_save('mail',2,false,[]);
    verify($mailDisabled['keys']===$mail['keys'] && $mailDisabled['lastCheck']===$partial['lastCheck'],
        'Turning mail off keeps credentials and status');

    $previous=integrations_read();
    $legacy=$previous;
    unset($legacy['max'],$legacy['onec-demo'],$legacy['kontur-logistics'],$legacy['diadoc'],$legacy['ip-reports'],$legacy[INTEGRATION_ONEC_LIVE_PROVIDER]);
    $iv=random_bytes(12);
    $cipher=openssl_encrypt(json_encode($legacy,JSON_THROW_ON_ERROR),'aes-256-gcm',integrations_encryption_key(false),
        OPENSSL_RAW_DATA,$iv,$tag,'dltk-integrations-v1',16);
    $legacyEnvelope=base64_encode($iv.$tag.$cipher);
    file_put_contents($directory.'/integrations.enc',$legacyEnvelope);
    verify(integrations_read()===$previous && file_get_contents($directory.'/integrations.enc')===$legacyEnvelope,
        'Three-provider store loads with empty MAX without rewriting existing settings');
    foreach ([$fakeToken, $fakeMaxToken."\r\nX-Test: value"] as $invalidToken) {
        try { integrations_save('max',0,false,['token'=>$invalidToken]); throw new RuntimeException('Invalid MAX token accepted'); }
        catch (ApiError $error) { verify($error->httpStatus===422,'MAX rejects a Telegram token or header injection'); }
    }
    $max=integrations_save('max',0,false,['token'=>' '.$fakeMaxToken.' ']);
    $maxStatus=integrations_status('max',$max);
    verify(!$maxStatus['enabled'] && $maxStatus['saved']['token'] && $maxStatus['canCheck']
        && !str_contains(json_encode($maxStatus),$fakeMaxToken), 'MAX settings redact its token and allow a check while paused');
    verify(integrations_reveal('max','token',1)===$fakeMaxToken
        && !str_contains(file_get_contents($directory.'/integrations.enc'),$fakeMaxToken),'MAX token uses encrypted storage');
    $maxCalls=0;
    $maxCheck=integrations_check('max',1,static function($service,$url,$payload,$headers) use ($fakeMaxToken,&$maxCalls): array {
        $maxCalls++;
        verify($service==='MAX' && $url==='https://platform-api2.max.ru/me' && $payload===null
            && $headers===['Authorization: '.$fakeMaxToken],'MAX uses only GET /me with header authorization');
        return ['user_id'=>12345678901,'is_bot'=>true,'username'=>null];
    });
    verify($maxCalls===1 && $maxCheck['lastCheck']['outcome']==='ok','MAX accepts a bot with a nullable username');
    $notBot=integrations_check('max',1,static fn()=>['user_id'=>1,'is_bot'=>false,'username'=>'example']);
    verify($notBot['lastCheck']['outcome']==='response','MAX must confirm a bot identity');
    $maxGroup=-12345678901234;
    $maxSend=static function($service,$url,$payload,$headers) use ($fakeMaxToken,$maxGroup): array {
        verify($service==='MAX' && $url==='https://platform-api2.max.ru/messages?chat_id='.$maxGroup
            && $payload===['text'=>'Проверка MAX','notify'=>false] && $headers===['Authorization: '.$fakeMaxToken],
            'MAX sends text only to the explicit group');
        return ['message'=>['body'=>['mid'=>'qa-max-mid'],'recipient'=>['chat_id'=>$maxGroup]]];
    };
    verify(integration_max_send_message($fakeMaxToken,$maxGroup,'Проверка MAX',false,$maxSend)==='qa-max-mid',
        'MAX returns the message ID for the requested group');
    $ticketUrl='https://example.test/dltk-v3/workspace?section=tickets&ticket=17';
    $tripValues=['F'=>'2026-12-17','tripClipboardDay'=>'2026-12-18','B'=>'А & Б','S'=>'<Перевозчик>',
        'X'=>'52000','Y'=>'47500','tripExpenseVatRate'=>'22'];
    $marginText=workspace_trip_expense_max_text('Сотрудник <смена>',$tripValues,500000);
    $expectedMarginText=implode("\n",[
        '<b>Исключение по минимальной марже (без НДС)</b>',
        'День загрузки · 18.12.2026',
        'Клиент · <b>А &amp; Б</b>',
        'Перевозчик · <b>&lt;Перевозчик&gt;</b>',
        'Расчетная ММ С · 5 000 ₽',
        'Факт · <b>3 688,52 ₽ (8,7 %)</b>',
        'Доход/Расход · 42 622,95 ₽ / 38 934,43 ₽',
        'Сотрудник · Сотрудник &lt;смена&gt;',
    ]);
    verify($marginText===$expectedMarginText,'MAX margin message uses the display group, HTML and net amounts');
    $tripValues['tripExpenseVatRate']='none';
    verify(str_contains(workspace_trip_expense_max_text('Логист',$tripValues,500000),
        'Доход/Расход · 42 622,95 ₽ / 47 500 ₽'),'MAX keeps the expense in full without VAT');
    $tripValues['tripExpenseVatRate']=null;
    $legacyMargin=workspace_trip_expense_max_text('Логист',$tripValues,null);
    verify(str_contains($legacyMargin,'Расчетная ММ С · —') && str_contains($legacyMargin,'Факт · <b>—</b>'),
        'MAX shows unavailable historical amounts without guessing');
    $maxSendMargin=static function(string $source,string $url,?array $payload) use ($maxGroup,$expectedMarginText): array {
        verify($payload===['text'=>$expectedMarginText,'notify'=>true,'format'=>'html'],'MAX receives the HTML format');
        return ['message'=>['body'=>['mid'=>'qa-max-margin'],'recipient'=>['chat_id'=>$maxGroup]]];
    };
    verify(integration_max_send_message($fakeMaxToken,$maxGroup,$marginText,true,$maxSendMargin,format:'html')==='qa-max-margin',
        'MAX returns the receipt for the formatted margin notification');

    $shortTicket=workspace_ticket_max_message(17,"Строка 1\nСтрока 2",$ticketUrl);
    verify($shortTicket===['text'=>"Новый тикет ЛК ДЛТК №17\n\nСтрока 1\nСтрока 2\n\n{$ticketUrl}",'attachments'=>[]],
        'MAX ticket message includes its unchanged description and link');
    $emptyTicket=workspace_ticket_max_message(17,'',$ticketUrl);
    verify(str_contains($emptyTicket['text'],'Файлы к тикету') && str_contains($emptyTicket['text'],$ticketUrl),
        'Attachment-only tickets keep a meaningful message and link');
    $longDescription=str_repeat('Я',4000);
    $longTicket=workspace_ticket_max_message(17,$longDescription,$ticketUrl);
    $maxSendLong=static function($service,$url,$payload,$headers) use ($maxGroup,$longDescription,$ticketUrl): array {
        verify($payload['text']===$longDescription && $payload['attachments']===[[
            'type'=>'inline_keyboard',
            'payload'=>['buttons'=>[[['type'=>'link','text'=>'Тикет ЛК №17','url'=>$ticketUrl]]]],
        ]],'Full-length MAX tickets carry the original text and a link button in one message');
        return ['message'=>['body'=>['mid'=>'qa-max-long'],'recipient'=>['chat_id'=>$maxGroup]]];
    };
    verify(integration_max_send_message($fakeMaxToken,$maxGroup,$longTicket['text'],true,$maxSendLong,$longTicket['attachments'])==='qa-max-long',
        'MAX sends a full-length ticket to the explicit group');
    try { integration_max_send_message($fakeMaxToken,$maxGroup,'Проверка MAX',false,
        static fn()=>['message'=>['body'=>['mid'=>'qa-max-mid'],'recipient'=>['chat_id'=>-1]]]);
        throw new RuntimeException('Unexpected MAX group accepted'); }
    catch (IntegrationServiceError $error) { verify($error->kind==='response','MAX must confirm the requested group'); }
    verify(integrations_save('max',1,true,['token'=>str_repeat('n',34)])['lastCheck']===null,
        'Replacing the MAX token resets its check');
    verify(array_intersect_key(integrations_read(),$legacy)===$legacy,'MAX changes leave existing providers intact');

    $commands=mail_commands('IMAP',$fakeMailLogin,$fakeMailPassword,['* OK greeting','* CAPABILITY IMAP4rev1','A001 OK authenticated']);
    verify(count($commands)===1 && preg_match('/^A001 LOGIN "/',$commands[0])===1,'IMAP authenticates without selecting a mailbox');
    $commands=mail_commands('SMTP',$fakeMailLogin,$fakeMailPassword,
        ['220 greeting','250-mail.example.test','250 AUTH PLAIN LOGIN','235 accepted']);
    verify($commands===['EHLO dltk.local','AUTH PLAIN '.base64_encode("\0".$fakeMailLogin."\0".$fakeMailPassword)],
        'SMTP PLAIN sends no mail commands');
    $commands=mail_commands('SMTP',$fakeMailLogin,$fakeMailPassword,
        ['220 greeting','250 AUTH LOGIN','334 login','334 password','235 accepted']);
    verify($commands===['EHLO dltk.local','AUTH LOGIN',base64_encode($fakeMailLogin),base64_encode($fakeMailPassword)],
        'SMTP LOGIN supports explicit challenge responses only');
    foreach ([[],['334 login']] as $challenges) {
        try {
            mail_commands('SMTP',$fakeMailLogin,$fakeMailPassword,
                array_merge(['220 greeting','250 AUTH LOGIN'],$challenges,['235 premature']));
            throw new RuntimeException('Unexpected acceptance of premature SMTP success');
        } catch (IntegrationServiceError $error) {
            verify($error->kind==='unavailable','SMTP LOGIN requires both challenges before accepting success');
        }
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
    $legal=integration_dadata_find_company($fakeApiKey,'7707083893',transport:static fn ()=>['suggestions'=>[
        ['value'=>'ООО «Пример»','data'=>['inn'=>'7707083893','name'=>['full_with_opf'=>'Общество с ограниченной ответственностью «Пример»']]],
    ]]);
    verify($legal[0]['fullName']==='Общество с ограниченной ответственностью «Пример»',
        'DaData result preserves the full legal name including the legal form.');
    $bounded=integration_dadata_find_company($fakeApiKey,'7707083893',transport:static function ($service,$url,$payload) {
        verify($payload===['query'=>'7707083893','count'=>2],'DaData branch limit is explicit');
        return ['suggestions'=>[
            ['value'=>'QA company','data'=>['inn'=>'7707083893','kpp'=>'240101001']],
            ['value'=>'Partial branch','data'=>[]],
        ]];
    },completeWithin:2);
    verify($bounded===[],'Reject the full raw page before filtering invalid records');
    $address=integration_dadata_suggest_addresses($fakeApiKey,'Synthetic address',3,$mock);
    verify(count($address)===1 && $address[0]['fias_id']==='qa','Addresses use normalized fields');
    $houseId='00000000-0000-4000-8000-000000000001';
    $officialAddress=integration_dadata_find_address_by_fias($fakeApiKey,$houseId,static function($service,$url,$payload) use($houseId) {
        verify(str_ends_with($url,'/findById/address') && $payload===['query'=>$houseId],
            'An official address lookup submits only the building FIAS ID');
        return ['suggestions'=>[['data'=>['fias_id'=>$houseId,'fias_level'=>'8','divisions'=>['municipal'=>[]]]]]];
    });
    verify(($officialAddress[0]['fias_id']??null)===$houseId && isset($officialAddress[0]['divisions']),
        'The address lookup preserves structured administrative and municipal components');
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
    $current=integrations_read();
    $legacy=$current;
    unset($legacy['onec-demo'],$legacy['kontur-logistics'],$legacy['diadoc'],$legacy['ip-reports'],$legacy[INTEGRATION_ONEC_LIVE_PROVIDER]);
    $iv=random_bytes(12);
    $cipher=openssl_encrypt(json_encode($legacy,JSON_THROW_ON_ERROR),'aes-256-gcm',integrations_encryption_key(false),
        OPENSSL_RAW_DATA,$iv,$tag,'dltk-integrations-v1',16);
    $legacyEnvelope=base64_encode($iv.$tag.$cipher);
    file_put_contents($directory.'/integrations.enc',$legacyEnvelope);
    verify(integrations_read()===$current && file_get_contents($directory.'/integrations.enc')===$legacyEnvelope,
        'Four-provider store loads with empty 1C without rewriting existing settings');
    $onec=integrations_save('onec-demo',0,false,['login'=>'demo.odata','password'=>'1234']);
    $onecStatus=integrations_status('onec-demo',$onec);
    verify($onecStatus['canCheck'] && !str_contains(json_encode($onecStatus),'demo.odata'),
        '1C check is available with short credentials and hides the login');
    verify(integrations_reveal('onec-demo','password',1)==='1234','1C stores a short password');
    $sharedBefore=file_get_contents($directory.'/integrations.enc');
    $live=integrations_save(INTEGRATION_ONEC_LIVE_PROVIDER,0,true,['login'=>'separate.odata','password'=>'fixture-password']);
    verify($live['enabled'] && integrations_enabled_keys(INTEGRATION_ONEC_LIVE_PROVIDER)['login']==='separate.odata'
        && integrations_reveal('onec-demo','password',1)==='1234','Live 1C has independent credentials');
    verify($sharedBefore===file_get_contents($directory.'/integrations.enc')
        && is_file($directory.'/onec-live.enc'),'Saving live 1C leaves the legacy encrypted store readable on rollback');
    $liveStore=file_get_contents($directory.'/onec-live.enc');
    file_put_contents($directory.'/onec-live.enc','corrupt live store');
    verify(integrations_read()['onec-demo']['keys']['password']==='1234',
        'The shared settings remain usable when the separate live 1C store is damaged');
    file_put_contents($directory.'/onec-live.enc',$liveStore);
    $liveEndpoint=integration_onec_parameters(INTEGRATION_ONEC_LIVE_PROVIDER);
    verify($liveEndpoint['transport']==='direct' && $liveEndpoint['url']!==INTEGRATION_ONEC_URL
        && str_starts_with($liveEndpoint['url'],'https://'),'Live 1C uses its own HTTPS publication independently of demo VPN');
    $liveUrl=$settings['ONEC_LIVE_ALLOWED_URL'];
    $savedAddress=integrations_save(INTEGRATION_ONEC_LIVE_PROVIDER,$live['version'],true,['apiUrl'=>rtrim($liveUrl,'/')]);
    verify(integrations_status(INTEGRATION_ONEC_LIVE_PROVIDER,$savedAddress)['saved']['apiUrl']
        && integrations_reveal(INTEGRATION_ONEC_LIVE_PROVIDER,'apiUrl',$savedAddress['version'])===$liveUrl
        && integration_onec_parameters(INTEGRATION_ONEC_LIVE_PROVIDER)['url']===$liveUrl
        && integration_onec_parameters('onec-demo')['url']===INTEGRATION_ONEC_URL,
        'Live 1C saves the normalized approved URL and demo retains its route');
    foreach (['http://allowed-onec.example/accforward/odata/standard.odata/',
        'https://other.invalid/accforward/odata/standard.odata/',
        'https://allowed-onec.example:444/accforward/odata/standard.odata/',
        $liveUrl.'?x=1',str_replace('/accforward/','/../',$liveUrl)] as $rejectedUrl) {
        try {
            integrations_save(INTEGRATION_ONEC_LIVE_PROVIDER,$savedAddress['version'],true,['apiUrl'=>$rejectedUrl]);
            throw new RuntimeException('An unapproved live OData URL was saved');
        } catch (ApiError $error) { verify($error->httpStatus===422,'An unapproved endpoint returns validation error'); }
    }
    verify(integrations_reveal(INTEGRATION_ONEC_LIVE_PROVIDER,'apiUrl',$savedAddress['version'])===$liveUrl,
        'Rejected edits preserve the stored live publication');
    $kontur=integrations_save(INTEGRATION_KONTUR_PROVIDER,0,false,['apiKey'=>$fakeApiKey]);
    $konturStatus=integrations_status(INTEGRATION_KONTUR_PROVIDER,$kontur);
    verify($konturStatus['saved']['apiKey'] && !$konturStatus['enabled']
        && !str_contains(json_encode($konturStatus),$fakeApiKey),'Kontur API key remains hidden');
    $organization=integration_kontur_organization($fakeApiKey,static function($service,$url,$payload,$headers) use ($fakeApiKey): array {
        verify($service===INTEGRATION_KONTUR_TITLE && $url===INTEGRATION_KONTUR_URL.'/v1/organizations/my'
            && $payload===null && $headers===['x-kontur-apikey: '.$fakeApiKey],'Kontur reads organization with the API key header');
        return ['diadocBoxId'=>'11111111-2222-4333-8444-555555555555','inn'=>'7700000000'];
    });
    verify($organization['inn']==='7700000000','Kontur validates the organization response');
    try {
        integration_kontur_organization($fakeApiKey,static fn()=>['error'=>'test response']);
        throw new RuntimeException('An error object was accepted as an organization');
    } catch (IntegrationServiceError $error) {
        verify($error->kind==='response' && $error->httpStatus===200,'Malformed Kontur response retains its HTTP status');
    }
    $moscow=new DateTimeZone('Europe/Moscow');
    $begin=new DateTimeImmutable('2026-10-01',$moscow);
    verify(kontur_sync_in_document_period(['created'=>'2026-09-30T21:00:00Z'],$begin),
        'A draft at midnight Moscow time is included');
    verify(!kontur_sync_in_document_period([
        'waybillDocument'=>['date'=>'2026-09-30T20:59:59Z'],'created'=>'2026-10-01T10:00:00Z',
    ],$begin),'The waybill date takes precedence over the time of creation');
    $first=['id'=>'11111111-2222-4333-8444-555555555555'];
    $second=['id'=>'99999999-2222-4333-8444-555555555555'];
    $deletion=['transportationId'=>$first['id'],'eventType'=>'DraftAction','newStatus'=>'DraftDeleted',
        'dateTimeUtc'=>'2026-10-02T00:01:00Z','occurredAtUtc'=>'2026-10-02T00:00:00Z',
        'details'=>['detailsExtended'=>['draftId'=>$second['id'],'draftActionType'=>'Deleted']]];
    verify(kontur_sync_draft_deletion($deletion)===['id'=>$first['id'],'draftId'=>$second['id'],
        'status'=>'DraftDeleted','lastModified'=>$deletion['occurredAtUtc']],
        'A deletion event identifies the transportation and its draft and uses the occurrence time');
    verify(kontur_sync_draft_deletion(['newStatus'=>'OnTheWay']+$deletion)===null
        && kontur_sync_draft_deletion(['details'=>['detailsExtended'=>['draftActionType'=>'Deleted']]]+$deletion)===null,
        'An ongoing transportation or an event without a draft ID is not a confirmed deletion');
    $skips=[];
    $pageTransport=static function(string $service,string $url) use ($first,$second,&$skips): array {
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        verify($query['TimeKind']==='Modified' && $query['Statuses']==='Archived','Archived list uses the source filter');
        verify($query['From']==='2026-10-01T00:00:00+03:00','The query uses the Moscow cutoff instant');
        $skips[]=(int)$query['Skip'];
        return ['items'=>[$query['Skip']==='0' ? $first : $second],'totalCount'=>2,'hasMoreResults'=>false];
    };
    $rows=iterator_to_array(kontur_sync_transportations($fakeApiKey,$begin,$begin->modify('+1 day'),
        $pageTransport,'Archived'),false);
    verify($rows===[$first,$second] && $skips===[0,1],'False cap flag does not terminate pagination');
    foreach ([true,false] as $capped) {
        $limit=$begin->modify('+2 hours');
        $splitTransport=static function(string $service,string $url)
            use ($begin,$limit,$first,$second,$capped): array {
            parse_str(parse_url($url,PHP_URL_QUERY),$query);
            if ($query['From']===$begin->format(DATE_ATOM) && $query['To']===$limit->format(DATE_ATOM)) {
                return $capped
                    ? ['items'=>[$first],'totalCount'=>1000,'hasMoreResults'=>true]
                    : ($query['Skip']==='0' ? ['items'=>[$second],'totalCount'=>2,'hasMoreResults'=>false]
                        : ['items'=>[],'totalCount'=>1,'hasMoreResults'=>false]);
            }
            return ['items'=>[$query['From']===$begin->format(DATE_ATOM) ? $first : $second],
                'totalCount'=>1,'hasMoreResults'=>false];
        };
        $rows=iterator_to_array(kontur_sync_transportations($fakeApiKey,$begin,$limit,$splitTransport),false);
        verify($rows===[$first,$second],'Capped and changing windows are both split without yielding partial pages');
    }
    $ipUrl=INTEGRATION_IP_REPORTS_URL;
    $ipToken=str_repeat('a',64);
    foreach (['https://other.invalid/api/v1/reports',$ipUrl.'?token=secret','http://ui.89.208.213.14.sslip.io/api/v1/reports'] as $url) {
        verify(!integration_ip_reports_field_valid('apiUrl',$url),'IP rejects unapproved origins, query and non-local HTTP');
    }
    verify(integration_ip_reports_field_valid('apiUrl','http://127.0.0.1:40971/api/v1/reports'),'IP test allows loopback API');
    $ip=integrations_save('ip-reports',0,true,['apiUrl'=>$ipUrl,'token'=>$ipToken]);
    $status=integrations_status('ip-reports',$ip);
    verify($status['canCheck'] && !str_contains(json_encode($status),$ipToken),'IP connection status redacts credentials');
    $calls=[];
    $rentEnd=max('2026-10',(new DateTimeImmutable('first day of next month',new DateTimeZone('Europe/Moscow')))->format('Y-m'));
    $transport=static function(string $service,string $url,?array $payload,array $headers) use (&$calls,$ipToken,$ipUrl): array {
        verify($service===INTEGRATION_IP_REPORTS_TITLE && $payload===null && $headers===['Authorization: Bearer '.$ipToken],
            'IP checking only uses GET with scoped bearer credentials');
        $calls[]=$url;
        if ($url===$ipUrl) return ['api_version'=>1,'reports'=>[
            ['id'=>'vacant-areas','schema_version'=>1],
            ['id'=>'variable-expenses','schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-11']]]],
            ['id'=>'variable-expenses-part-one','schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-11']]]],
            ['id'=>'variable-expenses-part-two','schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-11']]]],
            ['id'=>'monthly-rent-invoices','schema_version'=>1,'parameters'=>[
                'from'=>['default'=>'2026-09'],'to'=>['default'=>'2027-01'],
            ]],
        ]];
        if (str_contains($url,'monthly-rent-invoices')) {
            parse_str(parse_url($url,PHP_URL_QUERY),$parameters);
            return ['api_version'=>1,'schema_version'=>1,'report_id'=>'monthly-rent-invoices',
                'parameters'=>$parameters,'data'=>[
                    'currency'=>'RUB','amount_basis'=>'net','source_basis'=>'onec','missing_sources'=>[],'invoices_complete'=>true,
                    'as_of'=>'2026-12-13','rows'=>[],'months'=>[],'issues'=>[],
                    'coverage'=>['invoices'=>null,'bank'=>null,'payments'=>null],
                    'totals'=>['distinct_invoice_count'=>0,'issued_amount'=>'0.00','paid_amount'=>'0.00',
                        'balance'=>'0.00','waiting_amount'=>'0.00','overdue_amount'=>'0.00',
                        'review_amount'=>'0.00','difference'=>'0.00'],
                ]];
        }
        $report=basename(parse_url($url,PHP_URL_PATH));
        if ($report==='vacant-areas') return ['api_version'=>1,'schema_version'=>1,'report_id'=>'vacant-areas',
            'parameters'=>['source_basis'=>'legacy'],
            'data'=>['currency'=>'RUB','as_of'=>'2026-12-13','rows'=>[],'totals'=>['count'=>0]]];
        $summary=['invoice_count'=>0,'totals'=>[],'collections'=>['paid'=>[],'waiting'=>[],'overdue'=>[]],
            'closing_documents'=>array_fill_keys(['confirmed_count','realization_only_count','not_found_count','unknown_count','realizations_count','issued_invoices_count'],0)];
        return ['api_version'=>1,'schema_version'=>1,'report_id'=>$report,
            'parameters'=>['month'=>'2026-11','amount_basis'=>'net','source_basis'=>'erp'],
            'data'=>['currency'=>'RUB','source_basis'=>'erp','missing_sources'=>[],'amount_basis'=>'net',
                'as_of'=>'2026-12-13','rows'=>[],'coverage'=>['payments'=>null],'invoices_complete'=>true,
                'parts'=>array_fill_keys(WORKSPACE_IP_EXPENSE_REPORTS,$summary)]+$summary];
    };
    $ipCheck=integrations_check('ip-reports',1,$transport)['lastCheck'];
    verify($ipCheck['outcome']==='ok' && count($ipCheck['checks'])===3
        && array_slice($calls,0,3)===[$ipUrl,$ipUrl.'/vacant-areas?source_basis=legacy',
            $ipUrl.'/variable-expenses?month=2026-11&amount_basis=net&source_basis=erp']
        && str_starts_with($calls[3],$ipUrl.'/monthly-rent-invoices?from=2026-10&to=')
        && str_ends_with($calls[array_key_last($calls)],'&to='.$rentEnd.'&amount_basis=net&source_basis=onec'),
        'IP checks the catalogue once and all report scopes');
    $singleScope=static function(string $service,string $url,?array $payload,array $headers) use ($transport,$ipUrl): array {
        $result=$transport($service,$url,$payload,$headers);
        if ($url===$ipUrl) $result['reports']=array_slice($result['reports'],1);
        return $result;
    };
    $partialIpCheck=integrations_check('ip-reports',1,$singleScope)['lastCheck'];
    verify($partialIpCheck['outcome']==='forbidden'
        && array_column($partialIpCheck['checks'],'outcome')===['forbidden','ok','ok'],
        'IP checks an available report even if the token lacks another report scope');
    $rejected=integrations_check('ip-reports',1,static function() use ($ipToken): never {
        throw new IntegrationServiceError('credentials',$ipToken,403);
    })['lastCheck'];
    verify($rejected['outcome']==='credentials' && $rejected['checks'][0]['http']===403 &&
        !str_contains(json_encode($rejected),$ipToken),'IP connection failure keeps HTTP code without revealing tokens');
    integrations_save('ip-reports',1,false,[]);
    try { workspace_ip_reports_request(); throw new RuntimeException('Unexpected access while paused'); }
    catch (ApiError $error) { verify($error->publicCode==='ip_reports_disabled','Pausing a managed IP connection blocks report requests'); }
    echo "Integration checks passed.\n";
} finally {
    foreach (['runtime.ini','integrations.enc','onec-live.enc','integrations.key','integrations.lock'] as $name) {
        if(is_file($directory.'/'.$name)) unlink($directory.'/'.$name);
    }
    rmdir($directory);
}
