<?php
declare(strict_types=1);
require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_MAIL_HOST='mail.dltkmsk.ru';
const INTEGRATION_MAIL_PORTS=['IMAP'=>993,'SMTP'=>465];

function integration_mail_field_valid(string $field, string $value): bool {
    if ($value==='' || strlen($value)>256 || preg_match('/[\x00-\x1f\x7f]/',$value)) return false;
    return $field==='password' || ($field==='login' && preg_match('/^\S+$/uD',$value)===1);
}

function integration_mail_check(string $login, string $password, ?callable $authenticate=null): array {
    $authenticate??='integration_mail_authenticate';
    $results=$checks=[];
    $outcome='ok';
    foreach (INTEGRATION_MAIL_PORTS as $protocol=>$port) {
        $started=hrtime(true);
        $kind='ok';
        try {
            $authenticate($protocol,INTEGRATION_MAIL_HOST,$login,$password);
        } catch (IntegrationServiceError $error) {
            $kind=$error->kind==='credentials' ? 'credentials' : 'unavailable';
        } catch (Throwable) {
            $kind='unavailable';
        }
        if ($kind==='unavailable' || $outcome==='ok') $outcome=$kind;
        $results[]=$protocol.': '.match ($kind) {
            'ok'=>'вход подтверждён.',
            'credentials'=>'не приняты учётные данные.',
            default=>'не удалось проверить подключение.',
        };
        $checks[]=['label'=>"$protocol $port",'outcome'=>$kind,'durationMs'=>(int)round((hrtime(true)-$started)/1000000)];
    }
    return [
        'outcome'=>$outcome,
        'message'=>$outcome==='ok' ? 'Почта подтвердила вход по IMAP и SMTP.' : implode(' ',$results),
        'parameters'=>['Сервер'=>INTEGRATION_MAIL_HOST,'Подключение'=>'IMAP и SMTP по TLS'],
        'checks'=>$checks,
    ];
}

function integration_mail_unavailable(): never {
    throw new IntegrationServiceError('unavailable','Почтовый сервер недоступен.');
}

function integration_mail_authenticate(string $protocol, string $host, string $login, string $password): void {
    if ($host!==INTEGRATION_MAIL_HOST) integration_mail_unavailable();
    $port=INTEGRATION_MAIL_PORTS[$protocol]??throw new LogicException('Unsupported mail protocol.');
    $context=stream_context_create(['ssl'=>[
        'verify_peer'=>true,
        'verify_peer_name'=>true,
        'peer_name'=>$host,
        'allow_self_signed'=>false,
    ]]);
    $deadline=hrtime(true)+8000000000;
    $stream=@stream_socket_client("tls://$host:$port",$errno,$error,4,STREAM_CLIENT_CONNECT,$context);
    if ($stream===false) integration_mail_unavailable();
    $setTimeout=static function() use ($stream,$deadline): void {
        $left=$deadline-hrtime(true);
        if ($left<1000 || !stream_set_timeout($stream,intdiv($left,1000000000),intdiv($left%1000000000,1000))) {
            integration_mail_unavailable();
        }
    };
    $read=static function() use ($stream,$setTimeout): string {
        $setTimeout();
        $line=@fgets($stream,4097);
        if ($line===false || !str_ends_with($line,"\n")) integration_mail_unavailable();
        return rtrim($line,"\r\n");
    };
    $send=static function(string $command) use ($stream,$setTimeout): void {
        $setTimeout();
        $line=$command."\r\n";
        if (@fwrite($stream,$line)!==strlen($line)) integration_mail_unavailable();
    };
    try {
        integration_mail_conversation($protocol,$login,$password,$read,$send);
    } finally {
        fclose($stream);
    }
}

function integration_mail_conversation(string $protocol, string $login, string $password, callable $read, callable $send): void {
    if (!integration_mail_field_valid('login',$login) || !integration_mail_field_valid('password',$password)) {
        throw new IntegrationServiceError('credentials','Проверьте учётные данные почты.');
    }
    if ($protocol==='IMAP') {
        if (!preg_match('/^\* OK(?: |$)/i',$read())) integration_mail_unavailable();
        $quote=static fn(string $value): string=>'"'.strtr($value,['\\'=>'\\\\','"'=>'\\"']).'"';
        $send('A001 LOGIN '.$quote($login).' '.$quote($password));
        for ($count=0;$count<30;$count++) {
            if (!preg_match('/^A001 (OK|NO|BAD)(?: |$)/i',$read(),$match)) continue;
            if (strtoupper($match[1])==='OK') return;
            throw new IntegrationServiceError('credentials','Проверьте учётные данные почты.');
        }
        integration_mail_unavailable();
    }
    if ($protocol!=='SMTP') integration_mail_unavailable();
    [$greeting]=integration_mail_smtp_response($read);
    if ($greeting!==220) integration_mail_unavailable();
    $send('EHLO dltk.local');
    [$hello,$capabilities]=integration_mail_smtp_response($read);
    if ($hello!==250) integration_mail_unavailable();
    $mechanisms=[];
    foreach ($capabilities as $capability) {
        if (preg_match('/^AUTH[ =](.+)$/i',$capability,$match)) {
            $mechanisms=array_merge($mechanisms,preg_split('/ +/',strtoupper(trim($match[1]))));
        }
    }
    if (in_array('PLAIN',$mechanisms,true)) {
        $credentials=base64_encode("\0".$login."\0".$password);
        $send('AUTH PLAIN '.$credentials);
        [$status]=integration_mail_smtp_response($read);
        if ($status===334) {
            $send($credentials);
            [$status]=integration_mail_smtp_response($read);
        }
    } elseif (in_array('LOGIN',$mechanisms,true)) {
        $send('AUTH LOGIN');
        [$status]=integration_mail_smtp_response($read);
        foreach ([$login,$password] as $answer) {
            integration_mail_smtp_require($status,334);
            $send(base64_encode($answer));
            [$status]=integration_mail_smtp_response($read);
        }
    } else {
        integration_mail_unavailable();
    }
    integration_mail_smtp_require($status,235);
}

function integration_mail_smtp_require(int $status, int $expected): void {
    if ($status===$expected) return;
    if (in_array($status,[534,535],true)) {
        throw new IntegrationServiceError('credentials','Проверьте учётные данные почты.');
    }
    integration_mail_unavailable();
}

function integration_mail_smtp_response(callable $read): array {
    $status=null;
    $lines=[];
    for ($count=0;$count<30;$count++) {
        if (!preg_match('/^(\d{3})(?:([- ])(.*))?$/D',$read(),$match)) integration_mail_unavailable();
        $code=(int)$match[1];
        $status??=$code;
        if ($status!==$code) integration_mail_unavailable();
        $lines[]=$match[3]??'';
        if (($match[2]??'')!=='-') return [$status,$lines];
    }
    integration_mail_unavailable();
}
