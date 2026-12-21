<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationOnec.php';
require_once __DIR__.'/IntegrationKontur.php';
require_once __DIR__.'/IntegrationDiadoc.php';
require_once __DIR__.'/IntegrationIpReports.php';

const INTEGRATION_TRANSPORT_STATUS_PROVIDER='transport-document-status';
const INTEGRATION_TRANSPORT_STATUS_TITLE='Контур.Диадок и Контур.Логистика';
const INTEGRATION_TRANSPORT_STATUS_SOURCE='CRONE · Статусы ЭЗЗ и ЭТрН';

const INTEGRATION_DATABASE_DUMPS_PROVIDER='database-dump';
const INTEGRATION_DATABASE_DUMPS_TITLE='Дамп БД';
const INTEGRATION_DATABASE_DUMPS_OUTCOMES=[
    'ok'=>'Успешно', 'running'=>'Создаётся архив', 'interrupted'=>'Копирование прервано',
    'storage'=>'Ошибка резервного копирования',
];

function integration_connection_dump_outcome(string $outcome): string {
    return INTEGRATION_DATABASE_DUMPS_OUTCOMES[$outcome]??$outcome;
}

function integration_connection_outcome(string $outcome,bool $kontur): string {
    $labels=$kontur ? INTEGRATION_KONTUR_OUTCOMES : INTEGRATION_ONEC_OUTCOMES;
    if ($kontur) $labels+=['subscription'=>'Подписка на API недоступна'];
    return $labels[$outcome]??$outcome;
}

function integration_connection_journal_add(
    int $actorId,string $actor,string $source,string $outcome,int $duration,array $parameters,array $checks
): int {
    wquery('INSERT INTO integration_connection_journal
        (actor_id, actor_name, source, outcome, duration_ms, parameters_json, checks_json)
        VALUES (?,?,?,?,?,?,?)',[$actorId,$actor,$source,$outcome,$duration,wjson($parameters),wjson($checks)]);
    return (int)workspace_db()->lastInsertId();
}

function integration_connection_journal_provider(array $settings,string $source): ?string {
    if (isset($settings['provider'])) return $settings['provider'];
    if ($source===INTEGRATION_TRANSPORT_STATUS_SOURCE) return INTEGRATION_TRANSPORT_STATUS_PROVIDER;
    if (str_starts_with($source,'Дамп БД · ') || str_starts_with($source,'CRONE · Резервное копирование базы · ')) {
        return INTEGRATION_DATABASE_DUMPS_PROVIDER;
    }
    return null;
}

function integration_connection_journal_page(array $query): array {
    $search=is_string($query['q']??null) ? mb_substr(trim($query['q']),0,120) : '';
    $before=filter_var($query['before']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]])?:0;
    $where=[];
    $values=[];
    if ($before) {
        $where[]='id < ?';
        $values[]=$before;
    }
    if ($search!=='') {
        $provider="COALESCE(parameters_json->>'$.provider',CASE
            WHEN source LIKE 'Дамп БД · %' OR source LIKE 'CRONE · Резервное копирование базы · %'
            THEN 'database-dump' WHEN source=? THEN 'transport-document-status' ELSE '' END)";
        $where[]="(INSTR(actor_name,?) > 0 OR INSTR(source,?) > 0 OR INSTR(CONVERT(outcome USING utf8mb4),?) > 0
            OR (CONVERT(outcome USING utf8mb4)=? AND $provider NOT IN (?,?,?,?))
            OR (CONVERT(outcome USING utf8mb4)=? AND $provider IN (?,?,?))
            OR (CONVERT(outcome USING utf8mb4)=? AND $provider=?))";
        $onec=array_search($search,INTEGRATION_ONEC_OUTCOMES,true) ?: '';
        $kontur=array_search($search,INTEGRATION_KONTUR_OUTCOMES,true) ?: '';
        $backup=array_search($search,INTEGRATION_DATABASE_DUMPS_OUTCOMES,true) ?: '';
        array_push($values,$search,$search,$search,$onec,INTEGRATION_TRANSPORT_STATUS_SOURCE,
            INTEGRATION_KONTUR_PROVIDER,INTEGRATION_DIADOC_PROVIDER,INTEGRATION_DATABASE_DUMPS_PROVIDER,INTEGRATION_TRANSPORT_STATUS_PROVIDER,
            $kontur,INTEGRATION_TRANSPORT_STATUS_SOURCE,INTEGRATION_KONTUR_PROVIDER,INTEGRATION_DIADOC_PROVIDER,
            INTEGRATION_TRANSPORT_STATUS_PROVIDER,$backup,INTEGRATION_TRANSPORT_STATUS_SOURCE,INTEGRATION_DATABASE_DUMPS_PROVIDER);
    }
    $filter=$where ? ' WHERE '.implode(' AND ',$where) : '';
    $rows=wquery('SELECT * FROM integration_connection_journal'.$filter.' ORDER BY id DESC LIMIT 51',$values)->fetchAll();
    $more=count($rows)>50;
    if ($more) array_pop($rows);
    return ['rows'=>$rows,'search'=>$search,'before'=>$before,'next'=>$more ? (int)$rows[array_key_last($rows)]['id'] : null];
}
