<?php
declare(strict_types=1);
require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_IP_REPORTS_PROVIDER='ip-reports';
const INTEGRATION_IP_REPORTS_TITLE='ИП Яковлев';
const INTEGRATION_IP_REPORTS_URL='https://ui.89.208.213.14.sslip.io/api/v1/reports';

function integration_ip_reports_local_host(?string $host): bool {
    return in_array($host,['127.0.0.1','[::1]'],true);
}

function integration_ip_reports_url_valid(string $value,bool $managed): bool {
    $url=parse_url($value);
    if (empty($url['host']) || ($url['path']??null)!=='/api/v1/reports'
        || array_intersect(['user','pass','query','fragment'],array_keys($url))) return false;
    $config=runtime_config();
    $local=integration_ip_reports_local_host($url['host'])
        && integration_ip_reports_local_host(parse_url($config['APP_URL'],PHP_URL_HOST));
    if (($url['scheme']??null)==='http') return $local;
    if (($url['scheme']??null)!=='https') return false;
    if (!$managed || $local || $value===INTEGRATION_IP_REPORTS_URL) return true;
    return $value===rtrim($config['IP_REPORTS_API_URL']??'','/');
}

function integration_ip_reports_field_valid(string $field,string $value): bool {
    return match ($field) {
        'apiUrl'=>integration_ip_reports_url_valid($value,true),
        'token'=>preg_match('/^[a-f0-9]{64}$/D',$value)===1,
        default=>false,
    };
}

function integration_ip_reports_get(array $keys,string $suffix,bool $managed,?callable $transport=null): array {
    [$url,$token]=integration_ip_reports_credentials($keys,$managed);
    return ($transport??'integration_http_json')(INTEGRATION_IP_REPORTS_TITLE,$url.$suffix,null,
        ['Authorization: Bearer '.$token],integration_ip_reports_local_host(parse_url($url,PHP_URL_HOST)));
}

function integration_ip_reports_credentials(array $keys,bool $managed): array {
    $url=$keys['apiUrl']??'';
    $token=$keys['token']??'';
    if (!integration_ip_reports_url_valid($url,$managed) || !integration_ip_reports_field_valid('token',$token)) {
        throw new IntegrationServiceError('configuration','Проверьте адрес API и токен ИП Яковлева.');
    }
    return [$url,$token];
}

function integration_ip_reports_check(array $keys,?callable $transport): array {
    require_once __DIR__.'/WorkspaceIpReports.php';
    $catalog=null;
    $failure=null;
    $read=static function(string $suffix='') use ($keys,$transport,&$catalog,&$failure): array {
        try {
            return $suffix==='' ? ($catalog??=integration_ip_reports_get($keys,'',true,$transport))
                : integration_ip_reports_get($keys,$suffix,true,$transport);
        } catch (IntegrationServiceError $error) {
            $failure=$error;
            throw $error;
        }
    };
    $checks=[];
    $outcome='ok';
    foreach (WORKSPACE_IP_REPORTS as $report=>$title) {
        $started=hrtime(true);
        $failure=null;
        try {
            $result=workspace_ip_reports_page(['report'=>$report],$read,verifyCatalog:true);
            $checks[]=['resource'=>$title,'outcome'=>'ok','http'=>200,'rowCount'=>count($result['data']['rows']),
                'tls'=>parse_url($keys['apiUrl'],PHP_URL_SCHEME)==='https','durationMs'=>(int)((hrtime(true)-$started)/1000000)];
        } catch (ApiError $error) {
            $stepOutcome=$error->publicCode==='ip_report_unlisted' ? 'forbidden' : match ($failure?->kind) {
                'credentials'=>'credentials',
                'configuration'=>'configuration',
                'response',null=>'response',
                default=>'unavailable',
            };
            $checks[]=['resource'=>$title,'outcome'=>$stepOutcome,'http'=>$failure?->httpStatus,
                'durationMs'=>(int)((hrtime(true)-$started)/1000000)];
            if ($outcome==='ok') $outcome=$stepOutcome;
            if ($catalog===null) break;
        }
    }
    $message=match ($outcome) {
        'ok'=>'API ИП подтвердил доступ ко всем отчётам.',
        'credentials','forbidden'=>'API ИП отклонил токен или не открыл один из отчётов.',
        'configuration'=>'Проверьте адрес API и токен ИП Яковлева.',
        'response'=>'API ИП вернул неполные или некорректные данные отчётов.',
        default=>'API ИП временно недоступен.',
    };
    return compact('outcome','message','checks');
}
