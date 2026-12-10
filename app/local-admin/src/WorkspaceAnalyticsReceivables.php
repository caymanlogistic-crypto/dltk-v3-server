<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

const WORKSPACE_RECEIVABLES_LIMIT_PREFIX='analytics-receivable-limit:';

function workspace_receivables_snapshot(?string $party=null): array {
    $partyFilter=$party===null ? '' : ' AND counterparty_key=?';
    try {
        $rows=wquery("SELECT report.balance_at,report.updated_at,journal.outcome,debt.counterparty_key,debt.amount
            FROM onec_receivable_reports report
            LEFT JOIN integration_connection_journal journal ON journal.id=report.last_run_id
            LEFT JOIN (
                SELECT counterparty_key,SUM(debit_minor) AS amount
                FROM onec_receivable_rows WHERE report_key='latest'$partyFilter GROUP BY counterparty_key
            ) debt ON TRUE
            WHERE report.report_key='latest'",$party===null ? [] : [$party])->fetchAll();
    } catch (PDOException $error) {
        if (($error->errorInfo[1]??null)!==1146) throw $error;
        $rows=[];
    }
    $snapshot=$rows[0]??[];
    $debts=[];
    if (($snapshot['updated_at']??null)!==null) {
        foreach ($rows as $row) {
            if ($row['amount']!==null) $debts[$row['counterparty_key']??'']=(int)$row['amount'];
        }
    }
    return [$snapshot,$debts];
}

function workspace_receivables_blocked(?int $debt,?int $limit): bool {
    return $debt!==null && $limit!==null && $limit<$debt;
}

function workspace_receivables_parties(array $keys,string $search): array {
    $select="SELECT ref_key,
        JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description')) AS name,
        JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"ИНН\"')) AS inn
        FROM onec_data_records WHERE resource='counterparties'";
    $parties=[];
    if ($search!=='') {
        $match="LOCATE(?,LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description')),'')))>0
            OR LOCATE(?,COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"ИНН\"')),''))>0";
        foreach (wquery("$select AND source_present=1 AND ($match)",[mb_strtolower($search),$search]) as $party) {
            $parties[$party['ref_key']]=$party;
        }
    }
    foreach (array_chunk(array_values(array_diff($keys,[''],array_keys($parties))),500) as $chunk) {
        $slots=implode(',',array_fill(0,count($chunk),'?'));
        foreach (wquery("$select AND ref_key IN ($slots)",$chunk) as $party) {
            $parties[$party['ref_key']]=$party;
        }
    }
    return $parties;
}

function workspace_receivables_table(array $query): array {
    $search=mb_substr(trim(workspace_analytics_selection($query,'q')??''),0,100);
    [$snapshot,$debts]=workspace_receivables_snapshot();
    $ready=($snapshot['updated_at']??null)!==null;
    $limits=wquery("SELECT SUBSTRING(`key`,?) AS party,JSON_UNQUOTE(value) AS amount
        FROM workspace_meta WHERE `key` LIKE ? AND JSON_TYPE(value) IN ('INTEGER','UNSIGNED INTEGER')",
        [strlen(WORKSPACE_RECEIVABLES_LIMIT_PREFIX)+1,WORKSPACE_RECEIVABLES_LIMIT_PREFIX.'%'])->fetchAll(PDO::FETCH_KEY_PAIR);
    $keys=array_keys($debts+$limits);
    $parties=workspace_receivables_parties($keys,$search);
    if ($search!=='') {
        $keys=array_keys(array_filter($parties,static fn(array $party): bool=>
            mb_stripos((string)$party['name'],$search)!==false || str_contains((string)$party['inn'],$search)));
    }

    $rows=[];
    $configured=0;
    $debtTotal=0;
    $limitTotal=0;
    $remainingTotal=0;
    foreach ($keys as $key) {
        $party=$parties[$key]??[];
        $name=trim($party['name']??'');
        $inn=trim($party['inn']??'');
        $label=$name!=='' && $name!=='null' ? $name : ($key==='' ? 'Контрагент не указан в 1С' : $key);
        if ($inn!=='' && $inn!=='null' && !str_contains($label,$inn)) $label.=' · ИНН '.$inn;
        $debt=$ready ? ($debts[$key]??0) : null;
        $limit=isset($limits[$key]) ? (int)$limits[$key] : null;
        $remaining=$debt!==null && $limit!==null ? $limit-$debt : null;
        $display=$limit===null ? 'Не задан' : workspace_analytics_money($limit);
        $limitCell=$key==='' ? null : [
            'text'=>$display,'receivableLimit'=>[
                'key'=>$key,'client'=>$label,
                'amount'=>$limit===null ? '' : workspace_trip_amount_label($limit),
            ],
        ];
        $blocked=workspace_receivables_blocked($debt,$limit);
        $balance=workspace_analytics_money($remaining);
        if ($blocked && $remaining>-50) $balance='< 0 ₽';
        $rows[]=[$blocked ? ['text'=>$label,'receivableBlocked'=>true] : $label,$debt,$limitCell,
            $blocked ? ['text'=>$balance,'emphasized'=>true,'receivableOverdue'=>true] : $balance];
        $debtTotal+=$debt??0;
        if ($limit!==null) {
            ++$configured;
            $limitTotal+=$limit;
            $remainingTotal+=$remaining??0;
        }
    }

    $note='Срез из 1С ещё не загружен.';
    if ($ready) {
        $balanceAt=$snapshot['balance_at']===null ? '' :
            (new DateTimeImmutable($snapshot['balance_at']))->format('d.m.Y H:i');
        $note=$balanceAt==='' ? 'Последний сохранённый срез 1С.' : 'Сальдо 1С на '.$balanceAt.' МСК.';
        if (($snapshot['outcome']??null)!==null && $snapshot['outcome']!=='ok') {
            $note.=' Показан последний успешный срез.';
        }
    }
    $note.=' Остаток = лимит − долг. В итог остатка входят клиенты с заданным лимитом.';
    $emptyMessage=match (true) {
        $search!==''=>'Клиенты не найдены.',
        !$ready=>'Отчёт ещё не загружен.',
        default=>'В срезе нет дебиторской задолженности.',
    };
    $table=workspace_analytics_table('Дебиторка и лимиты',['Клиент','Долг','Лимит','Остаток'],$rows,$note,[1,2,3],[
        'Итого · клиентов: '.count($rows),
        $ready ? workspace_analytics_money($debtTotal) : null,
        $configured ? workspace_analytics_money($limitTotal) : null,
        $ready && $configured ? workspace_analytics_money($remainingTotal) : null,
    ],clientCountColumn:1);
    $table['rows']=array_map(static function(array $row): array {
        $row[1]=workspace_analytics_money($row[1]);
        return $row;
    },$table['rows']);
    return $table+['receivablesSearch'=>$search,'emptyMessage'=>$emptyMessage];
}

function workspace_receivables_save_limit(array $body): array {
    workspace_role_matrix_require('analytics.view');
    $party=onec_data_guid($body['party']??null);
    $input=$body['amount']??null;
    if ($party===null || !is_string($input)) {
        throw new ApiError('analytics_receivable_limit','Укажите клиента и лимит.',422);
    }
    $input=trim($input);
    $limit=$input==='' ? null : workspace_trip_amount_minor($input);
    if ($input!=='' && ($limit===null || $limit<0)) {
        throw new ApiError('analytics_receivable_limit','Введите сумму от 0 с точностью до копеек.',422);
    }

    $metaKey=WORKSPACE_RECEIVABLES_LIMIT_PREFIX.$party;
    $confirmation=$body['confirmation']??null;
    return workspace_transaction(static function() use ($party,$limit,$metaKey,$confirmation): array {
        $created=wquery('INSERT IGNORE INTO workspace_meta (`key`,value) VALUES (?,?)',[$metaKey,'null'])->rowCount()===1;
        $saved=wquery('SELECT value FROM workspace_meta WHERE `key`=? FOR UPDATE',[$metaKey])->fetchColumn();
        $before=json_decode($saved,true,flags:JSON_THROW_ON_ERROR);
        $name=wquery("SELECT JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description')) FROM onec_data_records
            WHERE resource='counterparties' AND ref_key=?",[$party])->fetchColumn();
        [$snapshot,$debts]=workspace_receivables_snapshot($party);
        if ($name===false && $before===null && !array_key_exists($party,$debts)) {
            throw new ApiError('analytics_receivable_client','Контрагент 1С не найден.',404);
        }
        $debt=($snapshot['updated_at']??null)!==null ? ($debts[$party]??0) : null;
        if (workspace_receivables_blocked($debt,$limit) && !workspace_receivables_blocked($debt,$before)) {
            $pending=hash('sha256',wjson([$party,$debt,$before,$limit]));
            if ($confirmation!==$pending) {
                if ($created) wquery('DELETE FROM workspace_meta WHERE `key`=?',[$metaKey]);
                return ['confirmation'=>$pending];
            }
        }
        if ($before!==$limit) {
            wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($limit),$metaKey]);
            $context=['counterparty'=>$party,'client'=>$name ?: $party];
            workspace_audit(['category'=>'management','label'=>'Лимит дебиторской задолженности','action'=>'edit',
                'before'=>$context+['amountMinor'=>$before],'after'=>$context+['amountMinor'=>$limit]]);
        }
        return ['limit'=>workspace_analytics_money($limit)];
    });
}
