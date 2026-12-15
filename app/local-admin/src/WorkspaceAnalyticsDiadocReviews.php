<?php
declare(strict_types=1);

function workspace_analytics_diadoc_reviews(array $decisions,string $from,string $to,string $today): array {
    $categories=[
        'carriers'=>['Перевозчик','directory_senior_logist'],
        'terminals'=>['Терминал','directory_senior_manager'],
    ];
    $approved=[];
    foreach ($decisions as $decision) {
        $category=$categories[$decision['category']]??null;
        if ($decision['source']!=='incoming_diadoc' || $decision['outcome']!=='approved' ||
            $category===null || $category[1]!==$decision['approverRole'] ||
            !$decision['authorized'] || $decision['approvedAt']===null || $decision['invoiceVersion']==='') continue;
        $time=workspace_analytics_event_time($decision['approvedAt']);
        $date=$time->format('Y-m-d');
        if ($date<$from || $date>$to) continue;
        $approved[]=['time'=>$time,'date'=>$date,'category'=>$category[0],'decision'=>$decision];
    }
    usort($approved,static fn(array $a,array $b): int=>
        ($b['time']<=>$a['time']) ?: strcmp($a['decision']['invoiceId'],$b['decision']['invoiceId']));
    $invoices=$todayInvoices=[];
    $rows=[];
    foreach ($approved as ['time'=>$time,'date'=>$date,'category'=>$category,'decision'=>$decision]) {
        foreach ($decision['lines'] as $line) {
            $billed=$line['invoiceMinor'];
            $expected=$line['tripMinor'];
            if ($billed===null || $expected===null || $billed===$expected) continue;
            $invoices[$decision['invoiceId']]=true;
            if ($date===$today) $todayInvoices[$decision['invoiceId']]=true;
            $difference=$billed-$expected;
            $rows[]=[
                ['text'=>$time->format('d.m.Y H:i'),'today'=>$date===$today],
                ['text'=>$decision['approver'],'wrap'=>true],$category,
                ['text'=>$decision['supplier'],'wrap'=>true],$decision['invoiceNumber'],
                $line['trip'],$line['container'],workspace_trip_amount_label($billed).' ₽',workspace_trip_amount_label($expected).' ₽',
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
