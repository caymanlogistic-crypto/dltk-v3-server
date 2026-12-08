<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';

const INTEGRATION_CONNECTION_OUTCOMES=[
    'ok'=>'Успешно','credentials'=>'Ошибка входа','forbidden'=>'Нет доступа',
    'rate_limit'=>'Превышен лимит запросов','upstream'=>'Ошибка сервиса',
    'response'=>'Неожиданный ответ','unavailable'=>'Подключение недоступно',
];

function integration_connection_outcome_label(string $provider,string $outcome): string {
    $labels=$provider==='onec-demo' ? INTEGRATION_ONEC_OUTCOMES : INTEGRATION_CONNECTION_OUTCOMES;
    return $labels[$outcome]??$outcome;
}

function integration_connection_journal_add(
    string $provider,string $source,string $outcome,int $duration,array $parameters,array $checks
): void {
    $actor=workspace_current_user();
    wquery('INSERT INTO integration_connection_journal
        (provider, actor_id, actor_name, source, outcome, duration_ms, parameters_json, checks_json)
        VALUES (?,?,?,?,?,?,?,?)',[$provider,(int)$actor['id'],$actor['name'],$source,$outcome,$duration,wjson($parameters),wjson($checks)]);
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
        $matches=['INSTR(actor_name,?) > 0','INSTR(source,?) > 0','INSTR(CONVERT(outcome USING utf8mb4),?) > 0'];
        array_push($values,$search,$search,$search);
        foreach ([
            'provider'=>INTEGRATION_NAMES,
            "provider <> 'onec-demo' AND outcome"=>INTEGRATION_CONNECTION_OUTCOMES,
            "provider = 'onec-demo' AND outcome"=>INTEGRATION_ONEC_OUTCOMES,
        ] as $clause=>$labels) {
            $keys=array_keys(array_filter($labels,static fn(string $label): bool=>mb_stripos($label,$search)!==false));
            if ($keys) {
                $matches[]='('.$clause.' IN ('.implode(',',array_fill(0,count($keys),'?')).'))';
                array_push($values,...$keys);
            }
        }
        $where[]='('.implode(' OR ',$matches).')';
    }
    $filter=$where ? ' WHERE '.implode(' AND ',$where) : '';
    $rows=wquery('SELECT * FROM integration_connection_journal'.$filter.' ORDER BY id DESC LIMIT 51',$values)->fetchAll();
    $more=count($rows)>50;
    if ($more) array_pop($rows);
    return ['rows'=>$rows,'search'=>$search,'before'=>$before,'next'=>$more ? (int)$rows[array_key_last($rows)]['id'] : null];
}
