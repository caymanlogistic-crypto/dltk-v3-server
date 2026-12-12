<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const WORKSPACE_IP_REPORTS=[
    'vacant-areas'=>'Свободные площади',
    'variable-expenses-part-one'=>'Переменные расходы · часть 1',
];

function workspace_ip_reports_request(string $suffix=''): array {
    $config=runtime_config();
    $base=rtrim($config['IP_REPORTS_API_URL']??'','/');
    $token=$config['IP_REPORTS_API_TOKEN']??'';
    if ($base==='' || $token==='') {
        throw new ApiError('ip_reports_unconfigured','Подключение к отчётам ИП ещё не настроено.',503);
    }

    $url=parse_url($base);
    $localHosts=['127.0.0.1','[::1]'];
    $allowLocal=in_array(parse_url($config['APP_URL'],PHP_URL_HOST),$localHosts,true)
        && in_array($url['host']??null,$localHosts,true);
    if (empty($url['host']) || ($url['path']??null)!=='/api/v1/reports'
        || array_intersect(['user','pass','query','fragment'],array_keys($url))
        || (($url['scheme']??null)!=='https' && !($allowLocal && ($url['scheme']??null)==='http'))
        || !preg_match('/^[a-f0-9]{64}$/D',$token)) {
        throw new ApiError('ip_reports_unconfigured','Проверьте серверное подключение к отчётам ИП.',503);
    }
    return integration_http_json('Источник отчётов ИП',$base.$suffix,null,['Authorization: Bearer '.$token],$allowLocal);
}

function workspace_ip_reports_page(array $query,?callable $read=null): array {
    $read??='workspace_ip_reports_request';
    $report=$query['report']??array_key_first(WORKSPACE_IP_REPORTS);
    $month=$query['month']??null;
    if (!is_string($report) || !isset(WORKSPACE_IP_REPORTS[$report])) {
        throw new ApiError('ip_report_not_found','Отчёт не найден.',404);
    }
    if ($month!==null && ($report!=='variable-expenses-part-one' || !is_string($month)
        || !preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D',$month))) {
        throw new ApiError('ip_report_month','Выберите доступный месяц.',422);
    }

    try {
        $catalog=$read();
        if (($catalog['api_version']??null)!==1 || !is_array($catalog['reports']??null)
            || !array_is_list($catalog['reports'])) throw new IntegrationServiceError('response','Некорректный каталог отчётов.');
        foreach ($catalog['reports'] as $entry) {
            if (!is_array($entry) || !is_string($entry['id']??null)) {
                throw new IntegrationServiceError('response','Некорректная запись каталога отчётов.');
            }
        }
        $reports=array_column($catalog['reports'],null,'id');
        if (!isset($reports[$report])) {
            throw new ApiError('ip_report_unavailable','Источник пока не предоставил этот отчёт.',503);
        }
        if (($reports[$report]['schema_version']??null)!==1) {
            throw new IntegrationServiceError('response','Неподдерживаемая версия отчёта.');
        }
        $months=[];
        if ($report==='variable-expenses-part-one') {
            $rule=$reports[$report]['parameters']['month']??[];
            $months=$rule['values']??[];
            if (!is_array($months) || !array_is_list($months) || !$months) {
                throw new IntegrationServiceError('response','Источник не предоставил расчётные месяцы.');
            }
            foreach ($months as $availableMonth) {
                if (!is_string($availableMonth) || !preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D',$availableMonth)) {
                    throw new IntegrationServiceError('response','Некорректный расчётный месяц.');
                }
            }
            $month??=$rule['default']??null;
            if (!in_array($month,$months,true)) {
                throw new ApiError('ip_report_month','Отчёт за этот месяц пока недоступен.',422);
            }
        }

        $response=$read('/'.$report.($month===null ? '' : '?month='.$month));
        $data=$response['data']??null;
        if (($response['api_version']??null)!==1 || ($response['schema_version']??null)!==1
            || ($response['report_id']??null)!==$report || ($response['parameters']['month']??null)!==$month
            || !is_array($data) || ($data['currency']??null)!=='RUB' || workspace_ip_report_date($data['as_of']??null)==='—'
            || !is_array($data['rows']??null) || !array_is_list($data['rows']) || !is_array($data['totals']??null)
            || count(array_filter($data['rows'],'is_array'))!==count($data['rows'])) {
            throw new IntegrationServiceError('response','Некорректный ответ отчёта.');
        }
    } catch (IntegrationServiceError $error) {
        $message=$error->kind==='credentials' ? 'Источник отклонил доступ к отчёту ИП.'
            : 'Источник отчётов ИП временно недоступен. Обновите страницу позднее.';
        throw new ApiError('ip_report_unavailable',$message,503);
    }

    return compact('report','month','months','data');
}

function workspace_ip_report_decimal(mixed $value,string $unit): string {
    if (!is_string($value) || !preg_match('/^(-?[0-9]+)(?:\.([0-9]+))?$/D',$value,$parts)) return '—';
    $whole=preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/',' ',$parts[1]);
    $fraction=rtrim($parts[2]??'','0');
    if ($unit==='₽' && $fraction!=='') $fraction=str_pad($fraction,2,'0');
    return $whole.($fraction==='' ? '' : ','.$fraction).' '.$unit;
}

function workspace_ip_report_date(mixed $value): string {
    return is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$value)
        ? implode('.',array_reverse(explode('-',$value))) : '—';
}
