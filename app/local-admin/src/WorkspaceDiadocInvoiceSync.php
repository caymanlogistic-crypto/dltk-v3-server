<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocSync.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceRecognition.php';
require_once __DIR__.'/Vitrine.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceWorkflowSync.php';

function diadoc_invoice_archive_scope(): string {
    return 'EXISTS (SELECT 1 FROM diadoc_documents d WHERE d.box_id=m.box_id AND d.message_id=m.message_id AND '
        .diadoc_original_invoice_candidate_condition().')';
}

function diadoc_invoice_archive_status(string $scope,bool $requeue): array {
    $available=0;
    $pending=0;
    foreach (wquery('SELECT m.box_id,m.message_id,m.archive_version,m.pending FROM diadoc_messages m WHERE '.$scope) as $row) {
        $path=diadoc_invoice_connection_archive_path($row);
        if ($path!==null && is_file($path)) {
            $available++;
            if ($row['pending']) $pending++;
            continue;
        }
        $pending++;
        if ($requeue && !$row['pending']) {
            wquery('UPDATE diadoc_messages SET pending=1,retry_at=NULL WHERE box_id=? AND message_id=? AND archive_version<=>? AND pending=0',
                [$row['box_id'],$row['message_id'],$row['archive_version']]);
        }
    }
    return [$available,$pending];
}

function diadoc_invoice_connection_run(bool $drain=false,bool $offline=false,bool $mirrorRefreshed=false): array {
    $timezone=new DateTimeZone('Europe/Moscow');
    $begin=new DateTimeImmutable(DIADOC_INVOICE_CONNECTION_FROM,$timezone);
    $lock=diadoc_sync_lock_name();
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return ['status'=>'busy'];
    try {
        $journal=diadoc_sync_claim($begin,$drain,CRONE_DIADOC_INVOICES_JOB);
        if ($journal===null) return ['status'=>'idle'];
        $started=hrtime(true);
        $outcome='ok';
        $checks=[];
        try {
            $token=null;
            $updated=0;
            $recentMirror=$mirrorRefreshed || (bool)wquery('SELECT last_success_at>=UTC_TIMESTAMP(6)-INTERVAL 4 MINUTE
                FROM crone_job_schedules WHERE job_key=?',[CRONE_DIADOC_JOB])->fetchColumn();
            if (!$offline && !$recentMirror) {
                [$token,$boxes]=diadoc_sync_token_boxes();
                $starts=array_column(wquery('SELECT box_id,document_start FROM diadoc_sync_state')->fetchAll(),'document_start','box_id');
                $firstStart=min(diadoc_sync_start(),$begin);
                foreach ($boxes as $box) {
                    $sourceBegin=isset($starts[$box]) ? new DateTimeImmutable($starts[$box],$timezone) : $firstStart;
                    $updated+=diadoc_sync_registry($token,$box,$sourceBegin);
                }
            }
            $checks[]=['resource'=>'Реестр Диадока','outcome'=>'ok','updated'=>$updated];

            $scope=diadoc_invoice_archive_scope();
            [$available,$pending]=diadoc_invoice_archive_status($scope,!$offline);
            $archived=$errors=0;
            if (!$offline && $pending>0) {
                $token??=integration_diadoc_access(true);
                [$archived,$errors]=diadoc_archive_queue($token,$drain,$scope);
                [$available,$pending]=diadoc_invoice_archive_status($scope,false);
            }
            if ($pending>0) $outcome='partial';
            $checks[]=['resource'=>"Входящие комплекты для распознавания: сохранено $available, ожидают $pending, ошибок $errors",
                'outcome'=>$outcome,'updated'=>$archived];

            $pdf=DiadocPdfIndex::batch($drain);
            $checks[]=['resource'=>"PDF: распознано {$pdf['processed']}, в очереди {$pdf['waiting']}, ошибок {$pdf['errors']}",
                'outcome'=>($pdf['waiting'] || $pdf['errors']) ? 'partial' : 'ok','updated'=>$pdf['processed']];
            if ($pdf['waiting'] || $pdf['errors']) $outcome='partial';
            $readingErrors=0;
            DiadocPdfIndex::reading(static function() use ($drain,&$checks,&$outcome,&$readingErrors): void {
                $processed=$invoices=$conflicts=0;
                do {
                    $recognition=diadoc_original_invoice_batch();
                    $processed+=$recognition['processed'];
                    $invoices+=$recognition['invoices'];
                    $conflicts+=$recognition['conflicts'];
                } while ($drain && $recognition['processed']>0);
                $checks[]=['resource'=>"Распознавание оригиналов: счетов $invoices, конфликтов продавца $conflicts",
                    'outcome'=>'ok','updated'=>$processed];

                $checked=$linked=$review=0;
                do {
                    $registers=diadoc_separate_register_batch();
                    $checked+=$registers['processed'];
                    $linked+=$registers['linked'];
                    $review+=$registers['review'];
                } while ($drain && $registers['processed']>0);
                $checks[]=['resource'=>"Отдельные реестры: связано $linked, на проверку $review",'outcome'=>'ok','updated'=>$checked];

                $readings=$pairs=$currencies=$readingErrors=0;
                do {
                    $reading=diadoc_invoice_trip_reading_batch();
                    $readings+=$reading['processed'];
                    $pairs+=$reading['pairs'];
                    $currencies+=$reading['currencyChecked'];
                    $readingErrors+=$reading['errors'];
                } while ($drain && $reading['processed']+$reading['currencyChecked']>0);
                $checks[]=['resource'=>"Даты перевозки и контейнеры: распознано пар $pairs",'outcome'=>'ok','updated'=>$readings];
                $checks[]=['resource'=>'Проверка валюты оригиналов','outcome'=>'ok','updated'=>$currencies];
                if ($readingErrors>0) {
                    $outcome='unavailable';
                    $checks[]=['resource'=>'Ошибки при чтении счетов','outcome'=>$outcome,'updated'=>$readingErrors];
                }
            });
            // The queue is per member. A missing PDF can only defer the
            // affected invoice. Signed decisions still validate their originals.
            if (!$offline && diadoc_incoming_invoice_updated_rules()) {
                $checks[]=['resource'=>'Проверка закрывающих документов входящих счетов','outcome'=>'ok',
                    'updated'=>diadoc_incoming_invoice_refresh_packages()];
            }
            if (!$offline && !$readingErrors && (runtime_config()['DIADOC_INVOICE_WORKFLOW_ENABLED']??null)==='1') {
                $checks[]=['resource'=>'Согласование и подпись входящих счетов','outcome'=>'ok',
                    'updated'=>diadoc_invoice_workflow_sync()];
            }
        } catch (Throwable $error) {
            if (!$error instanceof IntegrationServiceError) diadoc_invoice_trip_log_failure($error);
            $outcome=$error instanceof IntegrationServiceError ? $error->kind : 'unavailable';
            $checks[]=['resource'=>'Синхронизация счетов','outcome'=>$outcome,
                'http'=>$error instanceof IntegrationServiceError ? $error->httpStatus : null];
        }
        if (in_array($outcome,['ok','partial'],true)) {
            wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_DIADOC_INVOICES_JOB]);
        }
        wquery('UPDATE integration_connection_journal SET outcome=?,duration_ms=?,checks_json=? WHERE id=?',
            [$outcome,(int)((hrtime(true)-$started)/1000000),wjson($checks),$journal]);
        return ['status'=>$outcome,'checks'=>$checks];
    } finally { wquery('SELECT RELEASE_LOCK(?)',[$lock]); }
}
