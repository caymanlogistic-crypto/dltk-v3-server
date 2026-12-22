<?php
declare(strict_types=1);

const DIADOC_HUB_ONLY_OLD='В счёте только рейсы старого периода';

function diadoc_invoice_hub_trip_evidence(array $reading): array {
    $services=$reading['services']??[];
    $found=$old=0;
    $tripIssue=$tripDisplayIssue=null;
    foreach ($services as $service) {
        if (($service['amountMinor']??null)===0) continue;
        $result=$service['tripResult']??[];
        $state=$result['state']??null;
        if (empty($service['dateConflict']) && $state==='found' && ($result['row']??0)>0) {
            $found++;
        } elseif (empty($service['dateConflict']) && $state==='old_period' && empty($result['row'])
            && diadoc_rate_confirmed_historical_date($service)) {
            $old++;
        } else {
            if ($state==='old_period') $result=['state'=>'date_missing'];
            $tripIssue??=diadoc_rate_trip_status($result,!empty($service['dateConflict'])) ?? 'Рейс не найден в новой базе';
            $tripDisplayIssue??=diadoc_invoice_hub_trip_issue_label($result,$service['container']??null,!empty($service['dateConflict']));
        }
    }
    foreach (['pairResults','undatedResults'] as $group) foreach ($reading[$group]??[] as $index=>$result) {
        if (($result['state']??null)!=='old_period') $tripIssue??=diadoc_rate_trip_status($result);
        if ($tripDisplayIssue===null) {
            $container=$group==='pairResults' ? ($reading['pairs'][$index]['container']??null) : (string)$index;
            $tripDisplayIssue=diadoc_invoice_hub_trip_issue_label($result,$container);
        }
    }
    if (!$tripIssue && $services && !$found) $tripIssue=$old ? DIADOC_HUB_ONLY_OLD : 'Рейсы не найдены';

    return ['tripIssue'=>$tripIssue,'tripDisplayIssue'=>$tripDisplayIssue,'historical'=>$old>0];
}

function diadoc_invoice_trip_hub_services(array $reading): array {
    $rows=$trips=$rateParts=[];
    $identified=0;
    $hasTotals=false;
    if (($reading['serviceReview']??null)!=='revoked') {
        // Combined carrier rates have source rows. Count those rows without adding the computed rate.
        foreach ($reading['carrierRates']??[] as $rate) {
            if (($rate['tripResult']['state']??null)!=='found' || !diadoc_invoice_service_recognized($rate)) continue;
            foreach ($rate['sourceRows']??[] as $index) $rateParts[$index]=$rate['tripResult']['row']??null;
        }
        foreach ($reading['services']??[] as $index=>$line) {
            $trip=$line['tripResult']['row']??null;
            $name=trim($line['label']??'');
            if ($trip===null || $trip<=0 || ($line['tripResult']['state']??null)!=='found'
                || !is_int($line['amountMinor']??null) || $name==='') continue;
            if (preg_match('/^итого(?:\s|:|$)/iu',$name) || !empty($line['totalOnly'])) {
                $hasTotals=$hasTotals || diadoc_rate_registry_aggregate_line($line);
                continue;
            }
            if (preg_match('/^доплат[аы]\h+без\h+денежной\h+разбивки$/iuD',$name)) continue;
            $rows[]=$index;
            $trips[$trip]=true;
            if (diadoc_invoice_service_recognized($line) || ($rateParts[$index]??null)===$trip) $identified++;
        }
    }
    // A verified registry with total-only lines can establish the trip, but names no individual service.
    if ($hasTotals) foreach (diadoc_rate_registry_trip_totals($reading) as $total) {
        if (!empty($total['totalOnly']) && $total['trip']!==null && $total['issue']===null) $trips[$total['trip']]=true;
    }
    return ['serviceCount'=>count($rows),'identifiedServiceCount'=>$identified,'tripCount'=>count($trips)];
}

function diadoc_invoice_hub_trip_issue_label(array $result,?string $container,bool $dateConflict=false): ?string {
    return match ($dateConflict ? 'date_review' : ($result['state']??null)) {
        'carrier_unverified'=>'НЕИЗВЕСТНЫЙ ИНН',
        'not_found'=>$container!==null && preg_match('/^[A-Z]{4}\d{7}$/D',$container) ? 'Рейс не найден · '.$container : null,
        'date_missing','date_review','container_missing','ambiguous','carrier_mismatch'=>diadoc_rate_trip_status($result,$dateConflict),
        default=>null,
    };
}

function diadoc_invoice_hub_trip_check(array $review,int $tripCount,bool $missingService,?bool $totalsDiffer): array {
    if ($review['tripDisplayIssue']!==null) return ['label'=>$review['tripDisplayIssue'],'color'=>'review'];
    if (!$tripCount) return ['label'=>$review['tripIssue']===DIADOC_HUB_ONLY_OLD ? 'Старый период' : 'Рейсы не найдены','color'=>'review'];
    $label='Рейсов '.$tripCount;
    if ($review['tripIssue']!==null) return ['label'=>$label,'color'=>'review'];
    if ($missingService) return ['label'=>'НЕТ УСЛУГИ','color'=>'different'];
    if ($review['historical'] || $totalsDiffer===false) return ['label'=>$label,'color'=>'matched'];
    if ($totalsDiffer===true) return ['label'=>$label,'color'=>'different','totalsDiffer'=>true];
    return ['label'=>$label,'color'=>'review'];
}

function diadoc_invoice_hub_source_total(array $reading): ?int {
    $total=$reading['serviceInvoiceTotal']??null;
    $services=$reading['services']??[];
    if (!is_int($total) || $total<=0 || !$services || !empty($reading['missing'])
        || (($reading['source']??null)==='register' && empty($reading['registerTotalChecked']))) return null;
    $sum=0;
    foreach ($services as $service) {
        $amount=$service['amountMinor']??null;
        if (!is_int($amount) || $amount<0) return null;
        $sum+=$amount;
    }
    return $sum===$total ? $total : null;
}

function diadoc_invoice_hub_totals_differ(array $comparison,array $rates,?string $sellerInn,bool $terminal,?int $sourceTotal,
    bool $confirmedAmounts,?bool $cachedCurrency,bool $conflictingOriginal): ?bool {
    if ($sourceTotal===null || $sourceTotal!==$comparison['total']
        || !$confirmedAmounts || $cachedCurrency===false || $conflictingOriginal) return null;
    $totals=diadoc_invoice_hub_comparable_totals($comparison,$rates,$sellerInn,$terminal);
    return $totals===null ? null : $totals['invoiceMinor']!==$totals['systemMinor'];
}

function diadoc_invoice_hub_comparable_totals(array $comparison,array $rates,?string $sellerInn,bool $terminal): ?array {
    $periods=diadoc_rate_invoice_periods($comparison['lines']);
    if (!$periods || !$periods['current']) return null;
    $totals=diadoc_rate_invoice_period_totals($periods);
    if (array_sum($totals)!==$comparison['total']) return null;

    $trips=[];
    foreach ($periods['current'] as $line) {
        if (empty($line['trip']) || !is_int($line['incomingMinor']??null) || $line['incomingMinor']<0 || !empty($line['compareOnly'])) return null;
        $trips[$line['trip']][]=$line;
    }
    $registry=[];
    foreach ($comparison['registryTripTotals']??[] as $total) {
        $trip=$total['trip'];
        if ($trip===null || !isset($trips[$trip])) continue;
        if (isset($registry[$trip])) return null;
        $registry[$trip]=$total;
    }
    $system=0;
    foreach ($trips as $trip=>$lines) {
        $billed=array_sum(array_column($lines,'incomingMinor'));
        $total=$registry[$trip]??null;
        if ($total!==null && $total['incomingMinor']!==$billed) return null;
        if ($total!==null && $total['issue']===null && (empty($total['needsBreakdown']) || !empty($total['totalOnly']))
            && is_int($total['baseMinor']??null) && $total['baseMinor']>=0) {
            $system+=$total['baseMinor'];
            continue;
        }
        $unchecked=array_filter($lines,static fn(array $line): bool=>
            !is_int($line['baseMinor']??null) || $line['baseMinor']<0 || ($line['issue']??null)!==null);
        if (!$unchecked) {
            $system+=array_sum(array_column($lines,'baseMinor'));
            continue;
        }
        // An existing carrier trip total can cover freight plus an itemized supplement.
        // An unknown service or an invoice for supplements alone cannot use the whole trip cost.
        if ($terminal || $sellerInn===null || !in_array('transport',array_column($lines,'key'),true)
            || array_filter($unchecked,static fn(array $line): bool=>($line['key']??null)!=='idle'
                || !in_array($line['supplement']??null,['idle','overweight'],true)
                || !in_array($line['issue']??null,['Нет суммы простоя в рейсе','Нет суммы перевеса в рейсе'],true))) return null;
        $rate=$rates[$trip]??[];
        $supplements=array_column($lines,'supplement');
        if ((!empty($rate['carrierIdle']['amountMinor']) && !in_array('idle',$supplements,true))
            || (!empty($rate['legacy']['overweightPlanMinor']) && !in_array('overweight',$supplements,true))) return null;
        [$base]=diadoc_rate_aggregate_trip_base($rate,$sellerInn);
        if ($base===null) return null;
        $system+=$base;
    }
    return ['invoiceMinor'=>$totals['currentMinor'],'systemMinor'=>$system];
}
