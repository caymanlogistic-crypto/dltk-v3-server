<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

const ONEC_RECEIVABLES_TAB='receivables';
const ONEC_RECEIVABLES_LATEST='latest';
const ONEC_RECEIVABLES_TITLE='Дебиторская задолженность';

function onec_receivables_date(mixed $value): string {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) {
        throw new ApiError('onec_receivables_date','Укажите дату отчёта.',422);
    }
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('Europe/Moscow'));
    if (!$date || $date->format('Y-m-d')!==$value || $value<'1000-01-01' ||
        $value>(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d')) {
        throw new ApiError('onec_receivables_date','Укажите прошедшую или сегодняшнюю дату.',422);
    }
    return $value;
}

function onec_receivables_status(string $report): array {
    $prefix=onec_data_schema_prefix();
    $entry=wquery("SELECT r.balance_at,r.updated_at,r.requested_at,j.outcome FROM {$prefix}onec_receivable_reports r
        LEFT JOIN {$prefix}integration_connection_journal j ON j.id=r.last_run_id WHERE r.report_key=?",[$report])->fetch();
    return [
        'queued'=>$entry && $entry['requested_at']!==null,
        'running'=>$entry && $entry['outcome']==='running',
        'outcome'=>$entry ? $entry['outcome'] : null,
        'balanceAt'=>$entry && $entry['balance_at']!==null
            ? (new DateTimeImmutable($entry['balance_at']))->format('d.m.Y H:i') : null,
        'updatedAt'=>$entry && $entry['updated_at']!==null ? crone_moscow_time($entry['updated_at']) : null,
    ];
}

function onec_receivables_api(string $method): never {
    crone_require_admin();
    if ($method==='POST') {
        $date=onec_receivables_date(wbody()['date']??null);
        $user=workspace_current_user();
        $prefix=onec_data_schema_prefix();
        wquery("INSERT IGNORE INTO {$prefix}onec_receivable_reports (report_key) VALUES (?)",[$date]);
        wquery("UPDATE {$prefix}onec_receivable_reports r
            LEFT JOIN {$prefix}integration_connection_journal j ON j.id=r.last_run_id
            SET r.requested_at=UTC_TIMESTAMP(6),r.requested_by=?,r.requested_name=?
            WHERE r.report_key=? AND r.requested_at IS NULL AND (j.outcome IS NULL OR j.outcome<>'running')",
            [(int)$user['id'],$user['name'],$date]);
    } elseif ($method==='GET') {
        $date=onec_receivables_date($_GET['date']??null);
    } else {
        throw new ApiError('method','Метод не поддерживается.',405);
    }
    header('Cache-Control: no-store');
    json_response(['date'=>$date,'reportUrl'=>app_url_path(onec_data_path(ONEC_RECEIVABLES_TAB,['date'=>$date]))]
        +onec_receivables_status($date));
}

function onec_receivables_grid_model(): array {
    $columns=[];
    foreach (['A'=>'Организация','B'=>'Контрагент','C'=>'Договор','D'=>'Счёт','E'=>'Дебетовое сальдо'] as $letter=>$label) {
        $columns[]=['letter'=>$letter,'label'=>$label,'alignRight'=>$letter==='E','filter'=>false,
            'readOnly'=>'Данные 1С доступны для просмотра.'];
    }
    return ['id'=>0,'directoryKey'=>'onec-data-receivables','slug'=>'catalog-onec-data-receivables',
        'title'=>onec_data_title(),'columns'=>$columns];
}

function onec_receivables_grid_data(array $query,?array $requestedRows,bool $complete): array {
    $date=array_key_exists('date',$query) ? onec_receivables_date($query['date']) : null;
    $key=$date??ONEC_RECEIVABLES_LATEST;
    $status=onec_receivables_status($key);
    $model=onec_receivables_grid_model();
    $prefix=onec_data_schema_prefix();
    $ids=array_map('intval',wquery("SELECT id FROM {$prefix}onec_receivable_rows
        WHERE report_key=? ORDER BY account_code,organization_key,counterparty_key,contract_key,id",[$key])->fetchAll(PDO::FETCH_COLUMN));
    $positions=array_flip($ids);
    $visible=$complete ? $ids : ($requestedRows===null ? array_slice($ids,0,ONEC_DATA_INITIAL_ROWS)
        : array_values(array_filter($requestedRows,static fn(int $id): bool=>isset($positions[$id]))));
    $rows=[];
    $catalogs=['organization_key'=>'organizations','counterparty_key'=>'counterparties','contract_key'=>'contracts'];
    foreach (array_chunk($visible,500) as $chunk) {
        $slots=implode(',',array_fill(0,count($chunk),'?'));
        $records=wquery("SELECT * FROM {$prefix}onec_receivable_rows WHERE report_key=? AND id IN ($slots)",[$key,...$chunk])->fetchAll();
        $refs=[];
        foreach ($records as $record) {
            foreach ($catalogs as $field=>$catalog) {
                if ($record[$field]!==null) $refs[$catalog][$record[$field]]=true;
            }
        }
        $labels=onec_data_catalog_labels($refs,$prefix);
        foreach ($records as $record) {
            $id=(int)$record['id'];
            $values=[];
            foreach (array_keys($catalogs) as $index=>$field) {
                $ref=$record[$field];
                $values[column_letter($index+1)]=$ref===null ? '' : (($labels[$catalogs[$field]][$ref]??'') ?: $ref);
            }
            $values['D']=$record['account_code'];
            $values['E']=workspace_trip_amount_label((int)$record['debit_minor']);
            $rows[$id]=['rowIndex'=>$id,'rowLabel'=>$positions[$id]+1,'values'=>$values];
        }
    }
    $notice=match (true) {
        $status['queued'] || $status['running']=>'Отчёт формируется.',
        $status['outcome']!==null && $status['outcome']!=='ok'=>
            ($status['updatedAt']!==null ? 'Показаны данные последней успешной загрузки. ' : '')
            .'Не удалось загрузить остатки из 1С. '.integration_connection_outcome($status['outcome'],false).'.',
        $status['updatedAt']===null && $date!==null=>'Сформируйте отчёт на выбранную дату.',
        $status['updatedAt']===null=>'Остатки появятся после первой успешной загрузки в CRONE.',
        !$ids=>'За выбранную дату дебетовое сальдо отсутствует.',
        default=>null,
    };
    return ['table'=>$model,'columns'=>$model['columns'],
        'rows'=>array_values(array_filter(array_replace(array_fill_keys($visible,null),$rows))),
        'rowIds'=>$ids,'palette'=>[],'onecTab'=>ONEC_RECEIVABLES_TAB,'onecReceivables'=>$status+['date'=>$date],
        'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>'','notice'=>$notice]];
}
