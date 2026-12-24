<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecReceivablesSource.php';

function onec_receivables_claim(bool $latest): ?array {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        if ($latest) {
            $schedule=crone_schedule(CRONE_ONEC_RECEIVABLES_JOB,true);
            if ($schedule['requested_by']===null && (!$schedule['enabled'] || !$schedule['due'])) {
                $db->commit();
                return null;
            }
            $key=ONEC_RECEIVABLES_LATEST;
            $actor=$schedule['requested_by'];
            $name=$schedule['requested_name'];
        } else {
            $request=wquery('SELECT report_key,requested_by,requested_name FROM onec_receivable_reports
                WHERE requested_at IS NOT NULL ORDER BY requested_at,report_key LIMIT 1 FOR UPDATE')->fetch();
            if (!$request) {
                $db->commit();
                return null;
            }
            $key=$request['report_key'];
            $actor=$request['requested_by'];
            $name=$request['requested_name'];
        }
        $zone=new DateTimeZone('Europe/Moscow');
        $balanceAt=$latest ? new DateTimeImmutable('now',$zone) : (new DateTimeImmutable($key,$zone))->modify('+1 day');
        $parameters=integration_onec_sync_route(onec_sync_provider())
            +['operation'=>'sync','method'=>'GET','odataLogin'=>'','balanceAt'=>$balanceAt->format('Y-m-d H:i:s')]
            +($latest ? [] : ['reportDate'=>$key]);
        $source='Дебиторская задолженность 1С · '.match (true) {
            !$latest=>'Отчёт на дату',
            $actor!==null=>'Ручное обновление',
            default=>'Автообновление',
        };
        $run=integration_connection_journal_add((int)$actor,$name??'Система',$source,'running',0,$parameters,[]);
        if ($latest) {
            wquery('INSERT INTO onec_receivable_reports (report_key,last_run_id) VALUES (?,?) AS claimed
                ON DUPLICATE KEY UPDATE last_run_id=claimed.last_run_id',[$key,$run]);
            wquery('UPDATE crone_job_schedules SET last_run_id=?,requested_by=NULL,requested_name=NULL,
                next_run_at=TIMESTAMPADD(MINUTE,interval_minutes,UTC_TIMESTAMP() - INTERVAL SECOND(UTC_TIMESTAMP()) SECOND)
                WHERE job_key=?',[$run,CRONE_ONEC_RECEIVABLES_JOB]);
        } else {
            wquery('UPDATE onec_receivable_reports SET last_run_id=?,requested_at=NULL,requested_by=NULL,requested_name=NULL
                WHERE report_key=?',[$run,$key]);
        }
        $db->commit();
        return ['key'=>$key,'run'=>$run,'balanceAt'=>$balanceAt,'sourceUrl'=>$parameters['url']??null];
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function onec_receivables_store(array $claim,array $balances,array $checks,int $started): void {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $statement=$db->prepare('INSERT INTO onec_receivable_rows
            (report_key,source_key,run_id,organization_key,counterparty_key,contract_key,account_code,debit_minor)
            VALUES (?,UNHEX(?),?,?,?,?,?,?) AS refreshed
            ON DUPLICATE KEY UPDATE run_id=refreshed.run_id,debit_minor=refreshed.debit_minor');
        foreach ($balances as $key=>$row) $statement->execute([$claim['key'],$key,$claim['run'],...$row]);
        wquery('DELETE FROM onec_receivable_rows WHERE report_key=? AND run_id<>?',[$claim['key'],$claim['run']]);
        wquery('UPDATE onec_receivable_reports SET balance_at=?,updated_at=UTC_TIMESTAMP(6) WHERE report_key=?',
            [$claim['balanceAt']->format('Y-m-d H:i:s'),$claim['key']]);
        if ($claim['key']===ONEC_RECEIVABLES_LATEST) {
            wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_ONEC_RECEIVABLES_JOB]);
        }
        onec_sync_write_journal($claim['run'],'ok',$checks,$started);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function onec_receivables_sync_run(?callable $transport=null): string {
    $lock='dltk.onec.ar.'.substr(hash('sha256',(string)workspace_db()->query('SELECT DATABASE()')->fetchColumn()),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';
    try {
        wquery("UPDATE integration_connection_journal j JOIN onec_receivable_reports r ON r.last_run_id=j.id
            SET j.outcome='interrupted' WHERE j.outcome='running'");
        $state='idle';
        foreach ([true,false] as $latest) {
            if (($claim=onec_receivables_claim($latest))===null) continue;
            $checks=[];
            $started=hrtime(true);
            try {
                if ($claim['sourceUrl']===null) {
                    throw new IntegrationServiceError('configuration','Проверьте разрешённый адрес OData боевой 1С.');
                }
                $balances=onec_receivables_fetch($claim['balanceAt'],$checks,$transport,$claim['sourceUrl']);
                onec_receivables_store($claim,$balances,$checks,$started);
                if ($state==='idle') $state='ok';
            } catch (Throwable $error) {
                $state=$error instanceof IntegrationServiceError ? $error->kind : 'storage';
                onec_sync_write_journal($claim['run'],$state,$checks,$started);
            }
        }
        return $state;
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
