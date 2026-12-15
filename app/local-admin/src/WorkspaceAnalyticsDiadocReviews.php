<?php
declare(strict_types=1);

function workspace_analytics_diadoc_workflow_rows(string $from,string $to): array {
    $moscow=workspace_activity_moscow();
    $utc=new DateTimeZone('UTC');
    $start=(new DateTimeImmutable($from,$moscow))->setTimezone($utc)->format('Y-m-d H:i:s');
    $end=(new DateTimeImmutable($to,$moscow))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    $rows=wquery('SELECT workflow.id,workflow.document_id,workflow.bucket,workflow.approved_at,workflow.has_difference,
            workflow.comparison,workflow.comment,approver.name AS decided_by_name
        FROM diadoc_invoice_workflow workflow LEFT JOIN users approver ON approver.id=workflow.decided_by
        WHERE workflow.has_difference=1 AND workflow.approved_at>=? AND workflow.approved_at<?',
        [$start,$end])->fetchAll();
    foreach ($rows as &$row) {
        $comparison=json_decode($row['comparison']??'',true);
        if (!is_array($comparison) || !is_array($comparison['lines']??null)) {
            throw new ApiError('analytics_diadoc_comparison','Снимок сверки согласованного счёта недоступен.',503);
        }
        $row['comparison']=$comparison;
    }
    unset($row);
    return $rows;
}

function workspace_analytics_diadoc_reviews(array $decisions,string $from,string $to,string $today): array {
    require_once __DIR__.'/WorkspaceDiadocRatePosting.php';
    $categories=['carriers'=>'Перевозчик','terminals'=>'Терминал'];
    $approved=[];
    foreach ($decisions as $decision) {
        $category=$categories[$decision['bucket']]??null;
        if ($category===null || $decision['approved_at']===null || !(bool)$decision['has_difference']) continue;
        $time=workspace_analytics_event_time($decision['approved_at']);
        $date=$time->format('Y-m-d');
        if ($date<$from || $date>$to) continue;
        $approved[]=['time'=>$time,'date'=>$date,'category'=>$category,'decision'=>$decision];
    }
    usort($approved,static fn(array $a,array $b): int=>
        ($b['time']<=>$a['time']) ?: ($b['decision']['id']<=>$a['decision']['id']));
    $invoices=$todayInvoices=[];
    $rows=[];
    foreach ($approved as ['time'=>$time,'date'=>$date,'category'=>$category,'decision'=>$decision]) {
        $comparison=$decision['comparison'];
        foreach (diadoc_rate_notification_lines($comparison) as $line) {
            $billed=$line['incomingMinor'];
            $expected=$line['baseMinor'];
            $difference=$line['differenceMinor'];
            if ($billed===null || $expected===null || $difference===null || $difference===0) continue;
            $invoices[$decision['document_id']]=true;
            if ($date===$today) $todayInvoices[$decision['document_id']]=true;
            $rows[]=[
                ['text'=>$time->format('d.m.Y H:i'),'today'=>$date===$today],
                $decision['decided_by_name']===null ? null : ['text'=>$decision['decided_by_name'],'wrap'=>true],$category,
                $comparison['supplier']===null ? null : ['text'=>$comparison['supplier'],'wrap'=>true],$comparison['number'],
                $line['trip']===null ? null : '№ '.$line['trip'],$line['container'],
                workspace_trip_amount_label($billed).' ₽',workspace_trip_amount_label($expected).' ₽',
                ($difference>0 ? '+' : '').workspace_trip_amount_label($difference).' ₽',
                $decision['comment']===null ? null : ['text'=>$decision['comment'],'wrap'=>true],
            ];
        }
    }
    $count=count($invoices);
    $detail=workspace_analytics_table(WORKSPACE_ANALYTICS_REPORTS['diadoc-discrepancies'],
        ['Согласовано, МСК','Кто согласовал','Категория','Поставщик','Счёт','Рейс','Контейнер',
            'По счёту','По рейсу','Разница','Комментарий'],
        $rows,'Разница по строке — сумма по счёту минус сумма по рейсу.',[7,8,9],
        ['Итого · счетов: '.$count.' · строк: '.count($rows)]);
    $detail['emptyMessage']='За эту неделю нет согласованных счетов с разночтениями.';
    return ['detail'=>$detail,'count'=>$count,'todayCount'=>count($todayInvoices)];
}
