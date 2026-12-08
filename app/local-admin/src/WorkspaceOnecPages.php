<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';
require_once __DIR__.'/WorkspaceTripMargin.php';

function onec_pages_route(string $path): void {
    if (!in_array('superadmin',workspace_current_role_codes(),true)) {
        throw new ApiError('forbidden','Раздел доступен суперадминистратору.',403);
    }
    $method=$_SERVER['REQUEST_METHOD']??'';
    if ($path==='/api/system/crone') {
        if ($method==='POST') {
            $body=wbody();
            match ($body['action']??null) {
                'schedule'=>onec_sync_save_schedule($body),
                'run'=>onec_sync_request(workspace_current_user()),
                default=>throw new ApiError('onec_action','Выберите действие задания 1С.',422),
            };
        } elseif ($method!=='GET') {
            throw new ApiError('method','Метод не поддерживается.',405);
        }
        json_response(onec_crone_status());
    }
    require_once __DIR__.'/Vitrine.php';
    render_vitrine(onecView:$path==='/system/crone' ? 'crone' : 'onec-data');
}

function onec_page_moscow_time(?string $value): string {
    return $value===null ? '—' : (new DateTimeImmutable($value,new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i:s');
}

function onec_crone_status(): array {
    $schedule=onec_sync_schedule();
    $entry=$schedule['last_run_id']!==null ? wquery(
        'SELECT outcome, created_at FROM integration_connection_journal WHERE id=?',[(int)$schedule['last_run_id']]
    )->fetch() : false;
    return [
        'enabled'=>(bool)$schedule['enabled'],'minutes'=>(int)$schedule['interval_minutes'],'version'=>(int)$schedule['version'],
        'next'=>$schedule['enabled'] ? onec_page_moscow_time($schedule['next_run_at']) : '—',
        'last'=>onec_page_moscow_time($entry ? $entry['created_at'] : null),
        'success'=>onec_page_moscow_time($schedule['last_success_at']),
        'outcome'=>$entry ? (INTEGRATION_ONEC_OUTCOMES[$entry['outcome']]??$entry['outcome']) : '—',
        'queued'=>$schedule['requested_by']!==null,'running'=>$entry && $entry['outcome']==='running',
    ];
}

function onec_page_row_values(array $record, string $tab): array {
    $row=json_decode($record['payload'],true,64,JSON_THROW_ON_ERROR);
    if ($tab==='clients') return [$row['Code']??'', $row['Description']??'', $row['ИНН']??'', $row['КПП']??''];

    $date=$record['record_date'] ? new DateTimeImmutable($record['record_date']) : null;
    $amount=workspace_trip_amount_minor($row['СуммаДокумента']??$row['Сумма']??null);
    $values=[
        $date?->format('d.m.Y')??'',
        $row['Number']??'',
        $record['party_name']??'',
        $amount===null ? '' : workspace_trip_amount_label($amount),
    ];
    if ($tab==='bank') array_unshift($values,INTEGRATION_ONEC_RESOURCES[$record['resource']][1]);
    return $values;
}

function onec_data_page(array $query): array {
    $tab=is_string($query['tab']??null) && isset(ONEC_DATA_TABS[$query['tab']]) ? $query['tab'] : 'clients';
    [$title,$resources]=ONEC_DATA_TABS[$tab];
    $columns=match ($tab) {
        'clients'=>['Код','Наименование','ИНН','КПП'],
        'bank'=>['Вид','Дата','Номер','Контрагент','Сумма'],
        default=>['Дата','Номер','Контрагент','Сумма'],
    };
    $placeholders=implode(',',array_fill(0,count($resources),'?'));
    $total=(int)wquery("SELECT COUNT(*) FROM onec_data_records WHERE resource IN ($placeholders)",$resources)->fetchColumn();
    $lastPage=max(1,(int)ceil($total/50));
    $page=filter_var($query['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1;
    $page=min($page,$lastPage);
    $offset=($page-1)*50;
    $order=$tab==='clients' ? 'r.record_key' : 'r.record_date DESC,r.resource,r.record_key';
    $rows=wquery("SELECT r.resource,r.record_key,r.record_date,r.payload,
            JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.Description')) AS party_name
        FROM onec_data_records r LEFT JOIN onec_data_records c
            ON c.resource='counterparties' AND c.ref_key=CONVERT(LOWER(
                JSON_UNQUOTE(JSON_EXTRACT(r.payload,?))) USING ascii) COLLATE ascii_bin
        WHERE r.resource IN ($placeholders) ORDER BY $order LIMIT 50 OFFSET $offset",['$."Контрагент_Key"',...$resources])->fetchAll();
    $detail=null;
    $resource=$query['resource']??null;
    $key=$query['record']??null;
    if (in_array($resource,$resources,true) && is_string($key) && preg_match('/^[0-9a-f]{64}$/D',$key)) {
        $item=wquery('SELECT ref_key,payload FROM onec_data_records WHERE resource=? AND record_key=?',[$resource,$key])->fetch();
        if ($item) {
            $detail=json_decode($item['payload'],true,64,JSON_THROW_ON_ERROR);
            if (in_array($resource,['incoming','outgoing'],true) && $item['ref_key']) {
                $lines=wquery('SELECT payload FROM onec_data_records WHERE resource=? AND ref_key=?',
                    [$resource.'Lines',$item['ref_key']])->fetchAll(PDO::FETCH_COLUMN);
                if ($lines) $detail['Товары']=array_map(static fn(string $line): array=>json_decode($line,true,64,JSON_THROW_ON_ERROR),$lines);
            }
        }
    }
    return compact('tab','title','columns','rows','detail','total','page','lastPage');
}
