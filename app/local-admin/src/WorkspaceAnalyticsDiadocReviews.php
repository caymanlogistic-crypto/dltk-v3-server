<?php
declare(strict_types=1);

function workspace_analytics_diadoc_workflow_available(): bool {
    static $available=null;
    return $available??=(bool)wquery("SELECT 1 FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='diadoc_invoice_workflow'")->fetchColumn();
}

function workspace_analytics_diadoc_workflow_rows(string $from,string $to,bool $details): array {
    $moscow=workspace_activity_moscow();
    $utc=new DateTimeZone('UTC');
    $start=(new DateTimeImmutable($from,$moscow))->setTimezone($utc)->format('Y-m-d H:i:s');
    $end=(new DateTimeImmutable($to,$moscow))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    $select=$details ? 'latest.approved_at,workflow.bucket,workflow.comparison,workflow.comment,approver.name AS decided_by_name'
        : 'latest.approved_at';
    $joins=$details ? 'JOIN diadoc_invoice_workflow workflow ON workflow.id=latest.id
        LEFT JOIN users approver ON approver.id=workflow.decided_by' : '';
    $rows=wquery("SELECT $select FROM (
            SELECT id,approved_at,ROW_NUMBER() OVER (PARTITION BY document_id ORDER BY approved_at DESC,id DESC) AS chronology
            FROM diadoc_invoice_workflow WHERE has_difference=1 AND approved_at>=? AND approved_at<?
        ) latest $joins WHERE latest.chronology=1 ORDER BY latest.approved_at DESC,latest.id DESC",[$start,$end])->fetchAll();
    if (!$details) return $rows;
    foreach ($rows as &$row) {
        $comparison=json_decode($row['comparison']??'',true);
        if (!is_array($comparison) || !is_array($comparison['lines']??null) ||
            !is_array($comparison['registryTripTotals']??[])) {
            throw new ApiError('analytics_diadoc_comparison','Снимок сверки согласованного счёта недоступен.',503);
        }
        $row['comparison']=$comparison;
    }
    unset($row);
    return $rows;
}

function workspace_analytics_diadoc_discrepancy_lines(array $comparison): array {
    $matched=static fn(array $line): bool=>is_int($line['recordId']??null) && $line['recordId']>0
        && ($line['issue']??null)===null && is_int($line['incomingMinor']??null)
        && is_int($line['baseMinor']??null) && is_int($line['differenceMinor']??null);
    $totals=[];
    foreach ($comparison['registryTripTotals']??[] as $total) {
        if ($matched($total) && $total['differenceMinor']!==0 && empty($total['needsBreakdown'])) {
            $totals[$total['recordId']]??=array_replace($total,['service'=>'Итого по реестру']);
        }
    }
    $services=[];
    foreach ($comparison['lines'] as $line) {
        if (!$matched($line) || isset($totals[$line['recordId']]) || $line['differenceMinor']===0
            || empty($line['key']) || !empty($line['old'])
            || !empty($line['compareOnly']) || ($line['type']??null)==='part_of_carrier_rate') continue;
        $services[]=$line;
    }
    return [...array_values($totals),...$services];
}

function workspace_analytics_diadoc_reviews(array $decisions,string $today): array {
    $categories=['carriers'=>'Перевозчик','terminals'=>'Терминал'];
    $rows=[];
    foreach ($decisions as $decision) {
        $time=workspace_analytics_event_time($decision['approved_at']);
        $category=$categories[$decision['bucket']];
        $comparison=$decision['comparison'];
        $supplier=$comparison['supplier']??null;
        foreach (workspace_analytics_diadoc_discrepancy_lines($comparison) as $line) {
            $billed=$line['incomingMinor'];
            $expected=$line['baseMinor'];
            $difference=$expected-$billed;
            $sign=$difference<0 ? '−' : ($difference>0 ? '+' : '');
            $rows[]=[
                ['text'=>$time->format('d.m.Y H:i'),'today'=>$time->format('Y-m-d')===$today],
                $decision['decided_by_name']===null ? null : ['text'=>$decision['decided_by_name'],'wrap'=>true],$category,
                $supplier===null ? null : ['text'=>$supplier,'wrap'=>true],$comparison['number']??null,
                isset($line['trip']) ? '№ '.$line['trip'] : null,$line['container']??null,
                isset($line['service']) ? ['text'=>$line['service'],'wrap'=>true] : null,
                workspace_trip_amount_label($billed).' ₽',workspace_trip_amount_label($expected).' ₽',
                $sign.workspace_trip_amount_label(abs($difference)).' ₽',
                $decision['comment']===null ? null : ['text'=>$decision['comment'],'wrap'=>true],
            ];
        }
    }
    $detail=workspace_analytics_table(WORKSPACE_ANALYTICS_REPORTS['diadoc-discrepancies'],
        ['Согласовано, МСК','Кто согласовал','Категория','Поставщик','Счёт','Рейс','Контейнер',
            'Позиция сверки','По счёту','По рейсу','Разница','Комментарий'],
        $rows,'Разница по строке равна сумме по рейсу за вычетом суммы по счёту.',[8,9,10],
        ['Итого · счетов: '.count($decisions).' · строк: '.count($rows)]);
    $detail['columnKeys']=['c0','c1','c2','c3','c4','c5','c6','c11','c7','c8','c9','c10'];
    $detail['signedDifferenceColumn']=10;
    $detail['emptyMessage']='За эту неделю нет согласованных счетов с разночтениями.';
    return $detail;
}
