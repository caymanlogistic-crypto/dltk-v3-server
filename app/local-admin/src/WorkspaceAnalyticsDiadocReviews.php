<?php
declare(strict_types=1);

const WORKSPACE_ANALYTICS_DIADOC_HEADERS=['Передан','Счёт','Поставщик','Категория','Статус','Разница по счёту'];
const WORKSPACE_ANALYTICS_DIADOC_COLUMNS=['c0','c4','c3','c2','c12','c13'];

function workspace_analytics_diadoc_workflow_available(): bool {
    static $available=null;
    return $available??=(bool)wquery("SELECT 1 FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='diadoc_invoice_workflow'")->fetchColumn();
}

function workspace_analytics_diadoc_transfer_times(string $from,string $to,?int $documentId): array {
    $moscow=workspace_activity_moscow();
    $utc=new DateTimeZone('UTC');
    $start=(new DateTimeImmutable($from,$moscow))->setTimezone($utc)->format('Y-m-d H:i:s');
    $end=(new DateTimeImmutable($to,$moscow))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    $document=$documentId===null ? '' : ' AND document_id=?';
    $parameters=$documentId===null ? [$start,$end] : [$start,$end,$documentId];
    return array_column(wquery("SELECT document_id,transferred_at FROM (
            SELECT document_id,approved_at AS transferred_at FROM diadoc_invoice_approvals
            UNION ALL
            SELECT w.document_id,MAX(w.approval_at) AS transferred_at FROM diadoc_invoice_workflow w
            LEFT JOIN diadoc_invoice_approvals a ON a.document_id=w.document_id
            WHERE a.document_id IS NULL
            GROUP BY w.document_id
        ) transfers WHERE transferred_at>=? AND transferred_at<?$document",$parameters)->fetchAll(),'transferred_at','document_id');
}

function workspace_analytics_diadoc_workflow_rows(string $from,string $to,array $table,?int $documentId=null): array {
    require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';
    $transfers=workspace_analytics_diadoc_transfer_times($from,$to,$documentId);
    if (!$transfers) return [];
    $incoming=diadoc_original_invoice_candidate_condition();
    $ids=array_keys($transfers);
    $selection=' AND d.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
    $history=wquery("SELECT w.*,a.document_id IS NOT NULL AS active_approval,
            COALESCE(d.payload->>'$.RevocationStatus','')='RevocationAccepted' AS revoked
        FROM diadoc_documents d JOIN diadoc_invoice_workflow w ON w.document_id=d.id
        LEFT JOIN diadoc_invoice_approvals a ON w.document_id=a.document_id AND w.approval_at=a.approved_at
            AND w.source_revision=a.source_revision
        WHERE $incoming $selection
        ORDER BY w.document_id,w.approval_at DESC,w.id DESC",$ids);
    $states=$archived=[];
    foreach ($history as $row) {
        $id=(int)$row['document_id'];
        $comparison=json_decode($row['comparison']??'null',true);
        $row['comparison']=is_array($comparison['lines']??null) && is_array($comparison['registryTripTotals']??[])
            ? $comparison : null;
        if ($row['active_approval']) $states[$id]=$row;
        if ($row['comparison']!==null) {
            $archived[$id]??=$row;
        }
    }

    $directories=diadoc_invoice_catalog_directories($table);
    $exclusions=diadoc_invoice_exclusions();
    $boxes=$pending=$invoices=[];
    $docs=wquery(diadoc_invoice_catalog_query(point:true,approval:true).$selection,$ids);
    foreach ($docs as $doc) {
        $id=(int)$doc['id'];
        if (diadoc_rate_currency_metadata($doc)===false) {
            unset($archived[$id]);
            continue;
        }
        [$bucket,$inn,$name,$exclusion]=diadoc_invoice_catalog_decision($doc,$directories,$boxes,$exclusions);
        $current=$states[$id]??[];
        $revoked=(bool)($doc['revoked'] || $doc['review_revoked']);
        if ($revoked) {
            $state=($current['state']??null)==='revoke_pending' ? 'revoke_pending' : 'revoked';
            $snapshot=($current['comparison']??null)!==null ? $current : ($archived[$id]??null);
            if ($snapshot!==null) {
                $invoices[$id]=['state'=>$state]+$snapshot;
                continue;
            }
        }
        if (!in_array($bucket,['carriers','terminals'],true)) continue;
        $approved=!$revoked && ($current || $bucket==='terminals') && diadoc_invoice_approval_current($doc,$bucket,$inn);
        if (!$approved && !$revoked) $current=[];
        $state=$revoked ? $state : ($current['state']??($approved && $bucket==='terminals' ? 'senior_review' : 'review'));
        if (!$revoked && ($current['comparison']??null)!==null &&
            in_array($state,['approved','accepted','rejected','revoke_pending','revoked'],true)) {
            $invoices[$id]=['state'=>$state]+$current;
            continue;
        }
        $states[$id]=['state'=>$state,'bucket'=>$bucket]+$current;
        $pending[$bucket][]=[$doc,$inn,$name,$exclusion];
    }
    foreach ($pending as $bucket=>$docs) {
        foreach (array_chunk($docs,100) as $batch) {
            foreach (diadoc_invoice_catalog_list_documents($batch,$bucket,$directories,false,true) as $doc) {
                $id=$doc['id'];
                $state=$states[$id]['state'];
                if ($state==='review' && $doc['rateState']==='posted') $state='posted';
                $comparison=$doc['comparison'];
                if ($comparison===null) continue;
                $invoices[$id]=['state'=>$state,'comparison'=>$comparison]+$states[$id];
            }
        }
    }
    foreach ($archived as $id=>$historical) {
        if (isset($invoices[$id])) continue;
        $current=$states[$id]??[];
        if ($historical['revoked'] && ($current['state']??null)!=='revoke_pending') {
            $invoices[$id]=['state'=>'revoked']+(($current['comparison']??null)!==null ? $current : $historical);
        }
    }
    foreach ($invoices as $id=>&$invoice) $invoice['transferred_at']=$transfers[$id];
    unset($invoice);
    uksort($invoices,static fn(int $a,int $b): int=>[$transfers[$b],$b]<=>[$transfers[$a],$a]);
    return $invoices;
}

function workspace_analytics_diadoc_discrepancy_lines(array $comparison): array {
    $matched=static fn(array $line): bool=>((int)($line['recordId']??0)>0 || (int)($line['trip']??0)>0)
        && in_array($line['issue']??null,[null,'Расход уже учтён в рейсе.'],true) && is_int($line['incomingMinor']??null)
        && is_int($line['baseMinor']??null) && is_int($line['differenceMinor']??null);
    $key=static fn(array $line): string=>!empty($line['recordId']) ? 'record:'.$line['recordId'] : 'trip:'.$line['trip'];
    $totals=[];
    foreach ($comparison['registryTripTotals']??[] as $total) {
        if ($matched($total) && $total['differenceMinor']!==0 && empty($total['needsBreakdown'])) {
            $totals[$key($total)]??=array_replace($total,['service'=>'Итого по реестру','registryTotal'=>true]);
        }
    }
    $services=[];
    foreach ($comparison['lines'] as $line) {
        if (!$matched($line) || isset($totals[$key($line)]) || $line['differenceMinor']===0
            || empty($line['key']) || !empty($line['old'])
            || !empty($line['compareOnly']) || ($line['type']??null)==='part_of_carrier_rate') continue;
        $services[]=$line;
    }
    return [...array_values($totals),...$services];
}

function workspace_analytics_diadoc_line_visible(array $line,bool $terminal,?array $table): bool {
    if ($table===null) return true;
    if (!empty($line['registryTotal'])) {
        return terminal_invoice_visible($table,'Y') && terminal_invoice_visible($table,'DM');
    }
    $key=$line['key']??null;
    return $key!==null && terminal_invoice_visible($table,$terminal ? $key : ($key==='transport' ? 'Y' : 'DM'));
}

function workspace_analytics_diadoc_difference(int $amount): string {
    return ($amount<0 ? '−' : ($amount>0 ? '+' : '')).workspace_trip_amount_label(abs($amount)).' ₽';
}

function workspace_analytics_diadoc_service_table(?array $decision,array $differences,?string $total,?array $table): array {
    $rows=[];
    $registry=array_filter($differences,static fn(array $line): bool=>!empty($line['registryTotal']));
    if ($decision!==null) {
        $terminal=$decision['bucket']==='terminals';
        foreach ([...$registry,...$decision['comparison']['lines']] as $line) {
            if (empty($line['service']) || ($line['type']??null)==='part_of_carrier_rate'
                || !workspace_analytics_diadoc_line_visible($line,$terminal,$table)) continue;
            $billed=$line['incomingMinor']??null;
            $matched=empty($line['compareOnly']) && in_array($line['issue']??null,[null,'Расход уже учтён в рейсе.'],true);
            $expected=$matched ? ($line['baseMinor']??null) : null;
            $rows[]=[
                ['text'=>$line['service'],'wrap'=>true],$matched && !empty($line['trip']) ? '№ '.$line['trip'] : null,
                is_int($billed) ? workspace_trip_amount_label($billed).' ₽' : null,
                is_int($expected) ? workspace_trip_amount_label($expected).' ₽' : null,
                is_int($billed) && is_int($expected) ? workspace_analytics_diadoc_difference($expected-$billed) : null,
            ];
        }
    }
    $number=$decision['comparison']['number']??null;
    $title=$number===null || $number==='' ? 'Услуги по счёту' : 'Услуги по счёту '.$number;
    $note=$registry ? 'Итог по реестру уже включает услуги этого рейса.' : '';
    $detail=workspace_analytics_table($title,['Услуга','Рейс','По счёту','По рейсу','Разница'],$rows,
        $note,[2,3,4],$total===null ? [] : ['Разница по счёту','','','',$total]);
    $detail['signedDifferenceColumns']=[4];
    $detail['emptyMessage']=$decision===null ? 'Счёт недоступен в отчёте за эту неделю.' : 'Нет доступных услуг по этому счёту.';
    return $detail;
}

function workspace_analytics_diadoc_reviews(array $decisions,string $today,?array $table=null,?int $documentId=null,
    bool $includeDetail=true,bool $weekly=true): array {
    $categories=['carriers'=>'Перевозчик','terminals'=>'Терминал'];
    $statuses=[
        'review'=>'На проверке','senior_review'=>'На согласовании',
        'prepare_pending'=>'Передача на подпись ожидает подтверждения','reject_pending'=>'Отклонение ожидает подтверждения',
        'revoke_pending'=>'Аннулирование ожидает подтверждения','approved'=>'Согласован с расхождениями',
        'accepted'=>'Принят бухгалтерией','posted'=>'Разнесён ранее','rejected'=>'Отклонён','revoked'=>'Аннулирован',
        'operation_failed'=>'Действие в Диадоке не подтверждено',
    ];
    $rows=[];
    $count=$todayCount=0;
    $weekDifference=0;
    $selected=null;
    foreach ($decisions as $id=>$decision) {
        $comparison=$decision['comparison'];
        $lines=workspace_analytics_diadoc_discrepancy_lines($comparison);
        $allLineCount=count($lines);
        $terminal=$decision['bucket']==='terminals';
        $lines=array_filter($lines,static fn(array $line): bool=>workspace_analytics_diadoc_line_visible($line,$terminal,$table));
        if (!$lines) continue;
        $count++;
        $date=workspace_analytics_event_time($decision['transferred_at'])->format('Y-m-d');
        if ($date===$today) $todayCount++;
        if (!$includeDetail) continue;
        $category=$categories[$decision['bucket']];
        $supplier=$comparison['supplier']??null;
        $status=$decision['state'];
        $invoiceDifference=count($lines)===$allLineCount ? -array_sum(array_column($lines,'differenceMinor')) : null;
        $total=$invoiceDifference===null ? null : workspace_analytics_diadoc_difference($invoiceDifference);
        $weekDifference=$weekDifference===null || $invoiceDifference===null ? null : $weekDifference+$invoiceDifference;
        $id=(int)($decision['document_id']??$comparison['documentId']??$id);
        if ($id===$documentId) $selected=workspace_analytics_diadoc_service_table($decision,$lines,$total,$table);
        $rows[]=[
            workspace_analytics_date($date),
            ['text'=>($comparison['number']??null) ?: 'Без номера','query'=>['primary'=>(string)$id]],
            $supplier===null ? null : ['text'=>$supplier,'wrap'=>true],$category,
            ['text'=>$statuses[$status]??$statuses['review'],'wrap'=>true,
                'statusTone'=>match($status) {'approved'=>'negative','revoked'=>'positive',default=>null}],
            $total,
        ];
    }
    if (!$includeDetail) return compact('count','todayCount');
    $totalTone=$weekDifference===null ? null : match($weekDifference<=>0) {-1=>'negative',1=>'positive',0=>null};
    $footer=[0=>['text'=>'Итого · счетов: '.$count,'statusTone'=>$totalTone],
        5=>$weekDifference===null ? null : workspace_analytics_diadoc_difference($weekDifference)];
    $detail=workspace_analytics_table(WORKSPACE_ANALYTICS_REPORTS['diadoc-discrepancies'],
        WORKSPACE_ANALYTICS_DIADOC_HEADERS,
        $rows,($weekly ? 'Неделя' : 'Период').' по дате передачи на проверку, МСК. Разница по счёту — ожидаемая сумма по рейсам за вычетом суммы по счёту по сверенным начислениям.',
        [5],$footer);
    $detail['columnKeys']=WORKSPACE_ANALYTICS_DIADOC_COLUMNS;
    $detail['signedDifferenceColumns']=[5];
    $detail['emptyMessage']=($weekly ? 'За эту неделю' : 'За этот период').' нет входящих счетов с расхождениями.';
    if ($documentId!==null) {
        $detail=$selected??workspace_analytics_diadoc_service_table(null,[],null,$table);
        if (!$weekly && $selected===null) $detail['emptyMessage']='Счёт недоступен в отчёте за этот период.';
    }
    return compact('detail','count','todayCount');
}
