<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationConnectionJournal.php';

const CRONE_ONEC_JOB='onec-sync';
const CRONE_KONTUR_JOB='kontur-logistics-sync';
const CRONE_DIADOC_JOB='diadoc-sync';
const CRONE_DIADOC_INVOICES_JOB='diadoc-invoices';
const CRONE_DATABASE_DUMP_JOB='database-dump';
const CRONE_DATABASE_DUMP_TITLE='Резервное копирование базы';
const CRONE_DIADOC_INVOICES_TITLE='Контур.Диадок — Счета';
const CRONE_ONEC_RECEIVABLES_JOB='onec-receivables';
const CRONE_TRANSPORT_STATUS_JOB='transport-document-status';
const CRONE_TRANSPORT_STATUS_TITLE='Статусы ЭЗЗ и ЭТрН';
const WORKSPACE_CRONE_JOBS=[
    1=>['key'=>CRONE_ONEC_JOB,'title'=>'Синхронизация с 1С'],
    2=>['key'=>CRONE_KONTUR_JOB,'title'=>'Синхронизация с Контур.Логистикой','journal'=>INTEGRATION_KONTUR_TITLE],
    3=>['key'=>CRONE_DIADOC_JOB,'title'=>'Синхронизация с Контур.Диадоком','journal'=>'Контур.Диадок'],
    4=>['key'=>CRONE_ONEC_RECEIVABLES_JOB,'title'=>'Дебиторская задолженность 1С','journal'=>'Дебиторская задолженность 1С'],
    5=>['key'=>CRONE_DIADOC_INVOICES_JOB,'title'=>CRONE_DIADOC_INVOICES_TITLE,'journal'=>CRONE_DIADOC_INVOICES_TITLE],
    6=>['key'=>CRONE_DATABASE_DUMP_JOB,'title'=>CRONE_DATABASE_DUMP_TITLE,'journal'=>CRONE_DATABASE_DUMP_TITLE],
    7=>['key'=>CRONE_TRANSPORT_STATUS_JOB,'title'=>CRONE_TRANSPORT_STATUS_TITLE,'journal'=>CRONE_TRANSPORT_STATUS_TITLE],
];

function crone_require_admin(): void {
    if (!in_array('superadmin',workspace_current_role_codes(),true)) {
        throw new ApiError('forbidden','Раздел доступен суперадминистратору.',403);
    }
}

function crone_schedule(string $jobKey,bool $lock=false): array {
    $row=wquery('SELECT *, next_run_at<=UTC_TIMESTAMP(6) AS due
        FROM crone_job_schedules WHERE job_key=?'.($lock ? ' FOR UPDATE' : ''),[$jobKey])->fetch();
    if (!$row) throw new ApiError('crone_setup','Подготовьте таблицу расписаний CRONE.',503);
    return $row;
}

function crone_save_schedule(string $jobKey,array $settings): void {
    $enabled=$settings['enabled']??null;
    $minutes=$settings['minutes']??null;
    $version=$settings['version']??null;
    if (($enabled!==null && !is_bool($enabled)) || !is_int($minutes)
        || $minutes<1 || $minutes>1440 || !is_int($version)) {
        throw new ApiError('crone_schedule','Укажите целый интервал от 1 до 1440 минут.',422);
    }
    $enabled=$enabled===null ? null : (int)$enabled;
    crone_require_updated(wquery('UPDATE crone_job_schedules
        SET next_run_at=IF(enabled=0 AND ?=1,UTC_TIMESTAMP(6),
            TIMESTAMPADD(MINUTE,?,UTC_TIMESTAMP() - INTERVAL SECOND(UTC_TIMESTAMP()) SECOND)),
            enabled=COALESCE(?,enabled), interval_minutes=?, version=version+1
        WHERE job_key=? AND version=?',[$enabled,$minutes,$enabled,$minutes,$jobKey,$version]));
}

function crone_set_enabled(string $jobKey,array $settings): void {
    $enabled=$settings['enabled']??null;
    $version=$settings['version']??null;
    if (!is_bool($enabled) || !is_int($version)) {
        throw new ApiError('crone_schedule','Обновите расписание и повторите действие.',422);
    }
    crone_require_updated(wquery('UPDATE crone_job_schedules
        SET next_run_at=IF(enabled=0 AND ?=1,UTC_TIMESTAMP(6),next_run_at),
            enabled=?, version=version+1
        WHERE job_key=? AND version=?',[(int)$enabled,(int)$enabled,$jobKey,$version]));
}

function crone_require_updated(PDOStatement $update): void {
    if ($update->rowCount()!==1) {
        throw new ApiError('crone_schedule_conflict','Расписание уже изменилось. Сверьте настройки задания и повторите действие.',409);
    }
}

function crone_request_run(string $jobKey,array $user): void {
    wquery('UPDATE crone_job_schedules SET requested_by=?, requested_name=? WHERE job_key=? AND requested_by IS NULL',
        [(int)$user['id'],$user['name'],$jobKey]);
}

function crone_moscow_time(?string $value): string {
    return $value===null ? '—' : (new DateTimeImmutable($value,new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i:s');
}

function crone_outcome_label(string $jobKey,string $outcome): string {
    if ($jobKey===CRONE_DATABASE_DUMP_JOB) return integration_connection_dump_outcome($outcome);
    return integration_connection_outcome($outcome,in_array($jobKey,[CRONE_KONTUR_JOB,CRONE_DIADOC_JOB],true));
}

function crone_diadoc_automatic_posting_enabled(): bool {
    require_once __DIR__.'/WorkspaceDiadocRateAccess.php';
    if (!diadoc_incoming_invoice_updated_rules() || !class_exists(ZipArchive::class)) return false;

    require_once __DIR__.'/WorkspaceDiadocInvoiceWorkflow.php';
    require_once __DIR__.'/WorkspaceDiadocRatePosting.php';
    require_once __DIR__.'/WorkspaceDiadocLateInvoiceSupport.php';
    return function_exists('diadoc_incoming_invoice_refresh_packages')
        && function_exists('diadoc_incoming_invoice_post_snapshot')
        && diadoc_invoice_workflow_storage_ready() && diadoc_rate_storage_ready() && diadoc_incoming_invoice_links_ready()
        && (int)wquery("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND (
            (table_name='diadoc_invoice_workflow' AND (column_name IN ('decision_package','ready_at','next_package_check')
                OR (column_name='state' AND column_type LIKE '%''waiting_support''%' AND column_type LIKE '%''recheck_required''%')))
            OR (table_name='diadoc_invoice_rate_postings' AND column_name='reversed_at'))")->fetchColumn()===5;
}

function crone_status(string $jobKey): array {
    $schedule=crone_schedule($jobKey);
    $entry=$schedule['last_run_id']!==null ? wquery(
        'SELECT outcome, created_at FROM integration_connection_journal WHERE id=?',[(int)$schedule['last_run_id']]
    )->fetch() : false;
    $status=[
        'job'=>$jobKey,'enabled'=>(bool)$schedule['enabled'],'minutes'=>(int)$schedule['interval_minutes'],
        'version'=>(int)$schedule['version'],
        'next'=>$schedule['enabled'] ? crone_moscow_time($schedule['next_run_at']) : '—',
        'last'=>crone_moscow_time($entry ? $entry['created_at'] : null),
        'success'=>crone_moscow_time($schedule['last_success_at']),
        'outcome'=>$entry ? crone_outcome_label($jobKey,$entry['outcome']) : '—',
        'queued'=>$schedule['requested_by']!==null,'running'=>$entry && $entry['outcome']==='running',
    ];
    if ($jobKey===CRONE_DIADOC_INVOICES_JOB) {
        $status['automaticPostingEnabled']=crone_diadoc_automatic_posting_enabled();
    }
    return $status;
}

function crone_api(string $method): never {
    crone_require_admin();
    $jobKey=$_GET['job']??CRONE_ONEC_JOB;
    if (!in_array($jobKey,array_column(WORKSPACE_CRONE_JOBS,'key'),true)) {
        throw new ApiError('crone_job','Задание CRONE не найдено.',404);
    }
    if ($method==='POST') {
        $body=wbody();
        match ($body['action']??null) {
            'schedule'=>crone_save_schedule($jobKey,$body),
            'toggle'=>crone_set_enabled($jobKey,$body),
            'run'=>crone_request_run($jobKey,workspace_current_user()),
            default=>throw new ApiError('crone_action','Выберите действие задания CRONE.',422),
        };
    } elseif ($method!=='GET') {
        throw new ApiError('method','Метод не поддерживается.',405);
    }
    json_response(crone_status($jobKey));
}

function crone_grid_model(): array {
    crone_require_admin();
    return [
        'id'=>0,'directoryKey'=>'crone','slug'=>'catalog-crone','title'=>'CRONE',
        'personalLayoutForAdmin'=>true,'defaultHiddenColumns'=>['G','H'],
        'columns'=>[
            ['letter'=>'A','label'=>'Задание'],
            ['letter'=>'B','label'=>'Интервал, минут','filter'=>false,'copy'=>false],
            ['letter'=>'C','label'=>'Следующий запуск, МСК','filter'=>false],
            ['letter'=>'D','label'=>'Результат запуска'],
            ['letter'=>'E','label'=>'Запуск','filter'=>false,'copy'=>false,'export'=>false],
            ['letter'=>'F','label'=>'Изменения','filter'=>false,'copy'=>false,'export'=>false],
            ['letter'=>'G','label'=>'Последний запуск, МСК','filter'=>false],
            ['letter'=>'H','label'=>'Успешная загрузка, МСК','filter'=>false],
        ],
    ];
}

function crone_grid_data(?array $requestedRows,bool $complete,bool $ignoreToolbar): array {
    $model=crone_grid_model();
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $rowIds=$rows=[];
    foreach (WORKSPACE_CRONE_JOBS as $id=>$job) {
        try {
            $state=crone_status($job['key']);
        } catch (ApiError $error) {
            if ($job['key']!==CRONE_TRANSPORT_STATUS_JOB || $error->publicCode!=='crone_setup') throw $error;
            continue;
        }
        $outcome=$state['queued'] ? 'В очереди' : $state['outcome'];
        if ($search!=='' && mb_stripos($job['title'].' '.$outcome,$search)===false) continue;
        $rowIds[]=$id;
        if (!$complete && $requestedRows!==null && !in_array($id,$requestedRows,true)) continue;
        $rows[]=[
            'rowIndex'=>$id,'rowLabel'=>count($rowIds),'crone'=>$job+$state,'rowActions'=>true,
            'relatedUrl'=>'/workspace?section=connections&'.http_build_query(['q'=>$job['journal']??'CRONE']),
            'values'=>['A'=>$job['title'],'B'=>(string)$state['minutes'],'C'=>$state['next'],
                'D'=>$outcome,'G'=>$state['last'],'H'=>$state['success']],
        ];
    }
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>$rows,'rowIds'=>$rowIds,'palette'=>[],
        'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>$search,
            'relatedLabel'=>'Журнал подключений']];
}
