<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

const WORKSPACE_RECEIVABLES_LIMIT_PREFIX='analytics-receivable-limit:';
const WORKSPACE_RECEIVABLES_BLOCK_PREFIX='analytics-receivable-block:';

function workspace_receivables_snapshot(?string $party=null): array {
    $prefix=onec_data_schema_prefix();
    $partyFilter=$party===null ? '' : ' AND counterparty_key=?';
    try {
        $rows=wquery("SELECT report.updated_at,debt.counterparty_key,debt.amount
            FROM {$prefix}onec_receivable_reports report
            LEFT JOIN (
                SELECT counterparty_key,SUM(debit_minor) AS amount
                FROM {$prefix}onec_receivable_rows WHERE report_key='latest'$partyFilter GROUP BY counterparty_key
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

function workspace_receivables_limit_state(?int $debt,?int $limit,bool $manual): array {
    $overdue=workspace_receivables_blocked($debt,$limit);
    $remaining=$debt!==null && $limit!==null ? $limit-$debt : null;
    $balance=$overdue && $remaining>-50 ? '< 0 ₽' : workspace_analytics_money($remaining);
    return [
        'amount'=>$limit===null ? '' : workspace_trip_amount_label($limit),
        'blocked'=>$manual,'overdue'=>$overdue,
        'limitText'=>$manual ? '—' : ($limit===null ? 'Не задан' : workspace_analytics_money($limit)),
        'debtText'=>workspace_analytics_money($debt),
        'balance'=>$manual
            ? ['text'=>'РАБОТА ЗАБЛОКИРОВАНА','receivableWorkBlocked'=>true,'receivableBalanceWarning'=>true]
            : ($overdue ? ['text'=>$balance,'emphasized'=>true,'receivableBalanceWarning'=>true] : $balance),
    ];
}

function workspace_receivables_parties(array $keys,string $search): array {
    $prefix=onec_data_schema_prefix();
    $select="SELECT ref_key,
        JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Description')) AS name,
        JSON_UNQUOTE(JSON_EXTRACT(payload,'$.\"ИНН\"')) AS inn
        FROM {$prefix}onec_data_records WHERE resource='counterparties'";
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
    $blocks=array_fill_keys(wquery("SELECT SUBSTRING(`key`,?) FROM workspace_meta
        WHERE `key` LIKE ? AND JSON_UNQUOTE(value)='true'",
        [strlen(WORKSPACE_RECEIVABLES_BLOCK_PREFIX)+1,WORKSPACE_RECEIVABLES_BLOCK_PREFIX.'%'])->fetchAll(PDO::FETCH_COLUMN),true);
    $keys=array_keys($debts+$limits+$blocks);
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
        $manuallyBlocked=isset($blocks[$key]);
        $state=workspace_receivables_limit_state($debt,$limit,$manuallyBlocked);
        $overdue=$state['overdue'];
        $limitCell=$key==='' ? null : [
            'text'=>$state['limitText'],'receivableLimit'=>[
                'key'=>$key,'client'=>$label,
                'amount'=>$state['amount'],
                'blocked'=>$manuallyBlocked,'overdue'=>$overdue,
            ],
        ];
        $rows[]=[$overdue ? ['text'=>$label,'receivableOverdue'=>true] : $label,$debt,$limitCell,
            $state['balance']];
        $debtTotal+=$debt??0;
        if ($limit!==null) {
            ++$configured;
            $limitTotal+=$limit;
            $remainingTotal+=$remaining??0;
        }
    }

    $emptyMessage=match (true) {
        $search!==''=>'Клиенты не найдены.',
        !$ready=>'Отчёт ещё не загружен.',
        default=>'В срезе нет дебиторской задолженности.',
    };
    $table=workspace_analytics_table('Дебиторка и лимиты',['Клиент','Долг','Лимит','Остаток'],$rows,'',[1,2,3],[
        'Итого · клиентов: '.count($rows),
        $ready ? workspace_trip_amount_label($debtTotal).' ₽' : null,
        $configured ? workspace_analytics_money($limitTotal) : null,
        $ready && $configured ? workspace_analytics_money($remainingTotal) : null,
    ],clientCountColumn:1);
    $table['rows']=array_map(static function(array $row): array {
        $row[1]=workspace_analytics_money($row[1]);
        return $row;
    },$table['rows']);
    return $table+[
        'receivablesSearch'=>$search,'emptyMessage'=>$emptyMessage,
        'receivablesUpdatedAt'=>$ready ? workspace_analytics_event_time($snapshot['updated_at'])->format('d.m.Y H:i') : null,
        'receivablesTotal'=>$ready ? workspace_trip_amount_label(array_sum($debts)).' ₽' : null,
    ];
}

function workspace_receivables_limit_amount(string $input): ?int {
    $input=trim($input);
    $digits=str_replace([' ',"\u{00A0}","\u{202F}"],'',$input);
    $limit=$input==='' ? null : workspace_trip_amount_minor($digits);
    if ($input!=='' && ($limit===null || $limit<0)) {
        throw new ApiError('analytics_receivable_limit','Введите до 12 цифр в рублях и до двух знаков после запятой.',422);
    }

    return $limit;
}

function workspace_receivables_save_limit(array $body): array {
    workspace_role_matrix_require('analytics.view');
    $party=onec_data_guid($body['party']??null);
    $changeAmount=array_key_exists('amount',$body);
    $changeBlock=array_key_exists('blocked',$body);
    $input=$body['amount']??null;
    $block=$body['blocked']??null;
    if ($party===null || (!$changeAmount && !$changeBlock) ||
        ($changeAmount && !is_string($input)) || ($changeBlock && !is_bool($block))) {
        throw new ApiError('analytics_receivable_limit','Укажите клиента и изменение лимита или блокировки.',422);
    }
    $expected=$body['expected']??null;
    if (!is_array($expected) || !is_string($expected['amount']??null) || !is_bool($expected['blocked']??null)) {
        throw new ApiError('revision_conflict','Обновите отчёт и откройте лимит заново.',409);
    }
    $expectedAmount=workspace_receivables_limit_amount($expected['amount']);
    $expectedBlock=$expected['blocked'];
    $requestedLimit=$changeAmount ? workspace_receivables_limit_amount($input) : null;
    $changeAmount=$changeAmount && $requestedLimit!==$expectedAmount;
    if ($block===$expectedBlock) $block=null;
    $metaKey=WORKSPACE_RECEIVABLES_LIMIT_PREFIX.$party;
    $blockKey=WORKSPACE_RECEIVABLES_BLOCK_PREFIX.$party;
    $confirmation=$body['confirmation']??null;
    return workspace_transaction(static function() use ($party,$changeAmount,$requestedLimit,$expectedAmount,
        $metaKey,$blockKey,$block,$expectedBlock,$confirmation): array {
        $created=wquery('INSERT IGNORE INTO workspace_meta (`key`,value) VALUES (?,?)',[$metaKey,'null'])->rowCount()===1;
        $saved=wquery('SELECT value FROM workspace_meta WHERE `key`=? FOR UPDATE',[$metaKey])->fetchColumn();
        $before=json_decode($saved,true,flags:JSON_THROW_ON_ERROR);
        $beforeBlock=wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$blockKey])->fetchColumn()==='true';
        $limit=$changeAmount ? $requestedLimit : $before;
        $afterBlock=$block??$beforeBlock;
        $counterparty=workspace_receivables_parties([$party],'')[$party]??null;
        [$snapshot,$debts]=workspace_receivables_snapshot($party);
        if ($counterparty===null && $before===null && !$beforeBlock && !array_key_exists($party,$debts)) {
            throw new ApiError('analytics_receivable_client','Контрагент 1С не найден.',404);
        }
        $debt=($snapshot['updated_at']??null)!==null ? ($debts[$party]??0) : null;
        if (($changeAmount && $before!==$expectedAmount && $before!==$limit) ||
            ($block!==null && $beforeBlock!==$expectedBlock && $beforeBlock!==$afterBlock)) {
            throw new ApiError('revision_conflict','Настройки клиента уже изменились. Сверьте сохранённые значения.',409,
                ['current'=>workspace_receivables_limit_state($debt,$before,$beforeBlock)]);
        }
        if (workspace_receivables_blocked($debt,$limit) && !workspace_receivables_blocked($debt,$before)) {
            $pending=hash('sha256',wjson([$party,$debt,$before,$limit,$beforeBlock,$afterBlock]));
            if ($confirmation!==$pending) {
                if ($created) wquery('DELETE FROM workspace_meta WHERE `key`=?',[$metaKey]);
                return ['confirmation'=>$pending];
            }
        }
        if ($before!==$limit) {
            wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($limit),$metaKey]);
        }
        if ($beforeBlock!==$afterBlock) {
            if ($afterBlock) {
                wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?)',[$blockKey,'true']);
            } else {
                wquery('DELETE FROM workspace_meta WHERE `key`=?',[$blockKey]);
            }
        }
        if ($before!==$limit || $beforeBlock!==$afterBlock) {
            $context=['counterparty'=>$party,'client'=>($counterparty['name']??null) ?: $party];
            workspace_audit(['category'=>'management','label'=>'Лимит дебиторской задолженности','action'=>'edit',
                'before'=>$context+['amountMinor'=>$before,'blocked'=>$beforeBlock],
                'after'=>$context+['amountMinor'=>$limit,'blocked'=>$afterBlock]]);
        } elseif ($created) {
            wquery('DELETE FROM workspace_meta WHERE `key`=?',[$metaKey]);
        }
        return ['limit'=>workspace_analytics_money($limit),'blocked'=>$afterBlock,
            'current'=>workspace_receivables_limit_state($debt,$limit,$afterBlock)];
    });
}
