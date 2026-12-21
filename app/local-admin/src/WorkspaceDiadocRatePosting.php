<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocRateAccess.php';
require_once __DIR__.'/WorkspaceDiadocRateProof.php';
require_once __DIR__.'/WorkspaceDiadocPendingRegistryDifference.php';
require_once __DIR__.'/WorkspaceTripInvoices.php';
require_once __DIR__.'/WorkspaceTripExpenseMax.php';

function diadoc_rate_storage_ready(): bool {
    static $ready=null;
    return $ready??= (int)wquery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('diadoc_invoice_rate_postings','diadoc_invoice_rate_claims','diadoc_invoice_rate_max_texts')")->fetchColumn()===3;
}

function diadoc_rate_receipts(array $ids): array {
    if (!$ids || !diadoc_rate_storage_ready()) return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $active=diadoc_incoming_invoice_updated_rules() ? ' AND reversed_at IS NULL' : '';
    return array_column(wquery("SELECT * FROM diadoc_invoice_rate_postings WHERE document_id IN ($slots)".$active,$ids)
        ->fetchAll(),null,'document_id');
}

function diadoc_rate_fully_matched(array $comparison): bool {
    if (!in_array($comparison['state'],['matched','posted'],true) || !$comparison['lines']) return false;
    foreach ([...$comparison['lines'],...($comparison['registryTripTotals']??[])] as $line) {
        if ($line['differenceMinor']!==0 || $line['issue']!==null) return false;
    }
    return true;
}

function diadoc_rate_reference(array $row,bool $checkTerminalSeries=true): ?array {
    $row['invoice_title']=preg_replace('/(\bот\h+\d{1,2}\.\d{1,2}\.)(\d{2})(?!\d)/iu','${1}20${2}',$row['invoice_title']??'');
    $printed=diadoc_invoice_printed_references($row['invoice_title']??'');
    if (count($printed)>1) return null;
    $formal=in_array($row['document_type'],['ProformaInvoice','XmlProformaInvoice'],true);
    if ($formal) {
        $structured=workspace_carrier_register_date($row['provider_document_date']??null);
        if ($structured===null && !$printed) return null;
        $row['document_date']=$structured??reset($printed)['date'];
    }
    $reference=diadoc_invoice_document_reference($row);
    return $reference ?? ($checkTerminalSeries ? diadoc_rate_terminal_series_reference($row,$printed) : null);
}

function diadoc_rate_trip_status(array $result,bool $dateConflict=false): ?string {
    return match ($dateConflict ? 'date_review' : ($result['state']??null)) {
        'found'=>null,
        'old_period'=>'Старый период · до 09.12.2026',
        'ambiguous'=>'Найдено несколько рейсов',
        'date_review'=>'Даты расходятся',
        'date_missing'=>'Нет даты рейса',
        'container_missing'=>'Нет номера контейнера',
        'carrier_mismatch'=>'ИНН перевозчика не совпадает',
        'carrier_unverified'=>'ИНН перевозчика рейса не подтверждён',
        default=>'Рейс не найден в новой базе',
    };
}

function diadoc_rate_confirmed_historical_date(array $line): bool {
    $date=$line['date']??null;
    $until=$line['dateTo']??$date;
    return is_string($date) && is_string($until)
        && workspace_carrier_register_date($date)===$date && workspace_carrier_register_date($until)===$until
        && $date<=$until && $until<CARRIER_INBOX_CUTOFF;
}

function diadoc_rate_invoice_periods(array $lines): ?array {
    $current=$historical=[];
    foreach ($lines as $line) {
        if (empty($line['old'])) {
            $current[]=$line;
            continue;
        }
        if ($line['old']!==true || !diadoc_rate_confirmed_historical_date($line)
            || !empty($line['trip']) || !empty($line['recordId'])
            || ($line['issue']??null)!==diadoc_rate_trip_status(['state'=>'old_period'])
            || !is_int($line['incomingMinor']??null) || $line['incomingMinor']<0) return null;
        $historical[]=$line;
    }
    return ['current'=>$current,'historical'=>$historical];
}

function diadoc_rate_invoice_period_totals(array $periods): array {
    return ['currentMinor'=>array_sum(array_column($periods['current'],'incomingMinor')),
        'historicalMinor'=>array_sum(array_column($periods['historical'],'incomingMinor'))];
}

function diadoc_rate_registry_aggregate_line(array $line): bool {
    return ($line['label']??null)==='Итого за рейс по реестру' && ($line['source']??null)==='register'
        && ($line['fields']??null)===[] && !empty($line['container']) && !empty($line['date'])
        && is_int($line['amountMinor']??null) && $line['amountMinor']>0
        && ($line['registerTripTotalMinor']??null)===$line['amountMinor'];
}

function diadoc_rate_registry_aggregate_proof(array $reading): bool {
    $total=$reading['serviceInvoiceTotal']??null;
    $services=$reading['services']??[];
    // The checked flag records an attempt. Only the original invoice total proves the parsed registry sum.
    return ($reading['source']??null)==='register' && !empty($reading['registerTotalChecked']) && empty($reading['missing'])
        && is_int($total) && $total>0 && array_sum(array_column($services,'amountMinor'))===$total
        && !array_filter($services,static fn(array $line): bool=>!is_int($line['amountMinor']??null) || $line['amountMinor']<0);
}

function diadoc_rate_registry_transport_rows_verified(array $reading): bool {
    // A register parser can supply dates on each priced row even when the generic
    // container reader could not extract any dated pairs from the PDF.
    if (($reading['state']??null)!=='partial' || !empty($reading['pairs'])
        || !diadoc_rate_registry_aggregate_proof($reading)) return false;
    $containers=array_count_values($reading['undated']??[]);
    if (count($containers)!==count($reading['services'])) return false;
    $trips=[];
    foreach ($reading['services'] as $line) {
        $container=$line['container']??'';
        $date=$line['date']??null;
        $trip=$line['tripResult']['row']??0;
        if (($containers[$container]??0)!==1 || !preg_match('/^[A-Z]{4}\d{7}$/D',$container)
            || !is_string($date) || workspace_carrier_register_date($date)!==$date
            || ($line['dateTo']??$date)!==$date || !empty($line['dateConflict'])
            || ($line['source']??null)!=='register' || ($line['fields']??null)!==['Y','CW','CX']
            || ($line['label']??null)!=='Ставка за рейс' || $line['amountMinor']<=0
            || ($line['registerTripTotalMinor']??null)!==$line['amountMinor']
            || ($line['tripResult']['state']??null)!=='found' || $trip<=0 || isset($trips[$trip])) return false;
        unset($containers[$container]);
        $trips[$trip]=true;
    }
    return !$containers && (bool)$trips;
}

function diadoc_rate_registry_distance_rows_verified(array $reading,array $input): bool {
    $sources=$reading['services']??[];
    $rates=$reading['carrierRates']??[];
    $total=$input['total']??null;
    // Some carrier registers enumerate a tariff and an out-of-ring-road
    // surcharge on two lines without producing generic container/date pairs.
    if (($reading['source']??null)!=='register' || ($reading['state']??null)!=='empty'
        || !empty($reading['pairs']) || !empty($reading['undated']) || !empty($reading['missing'])
        || !$sources || !$rates || empty($input['confirmedAmounts']) || !empty($input['messages'])
        || !is_int($total) || $total<=0 || array_sum(array_column($sources,'amountMinor'))!==$total) return false;
    foreach ($sources as $line) {
        $container=$line['container']??null;
        $date=$line['date']??null;
        if (($line['source']??null)!=='register' || !is_string($container) || !preg_match('/^[A-Z]{4}\d{7}$/D',$container)
            || !is_string($date) || workspace_carrier_register_date($date)!==$date || ($line['dateTo']??$date)!==$date
            || !empty($line['dateConflict']) || ($line['tripResult']['state']??null)!=='found' || empty($line['tripResult']['row'])
            || !is_int($line['amountMinor']??null) || $line['amountMinor']<=0) return false;
    }
    $covered=$expected=[];
    foreach ($rates as $rate) {
        $indexes=$rate['sourceRows']??[];
        $trip=$rate['tripResult']['row']??null;
        if (count($indexes)!==2 || count(array_unique($indexes))!==2 || !$trip || isset($expected[$trip])
            || ($rate['fields']??null)!==['Y','CW','CX']) return false;
        $parts=[];
        foreach ($indexes as $index) {
            $part=$sources[$index]??null;
            if ($part===null || isset($covered[$index]) || ($part['type']??null)!=='part_of_carrier_rate'
                || !empty($part['fields']) || $part['container']!==($rate['container']??null)
                || $part['date']!==($rate['date']??null) || $part['tripResult']['row']!==$trip
                || isset($parts[$part['label']??''])) return false;
            $parts[$part['label']??'']=$part['amountMinor'];
            $covered[$index]=true;
        }
        if (($parts['Ставка за рейс']??null)!==($rate['baseMinor']??null)
            || ($parts['Пробег за МКАД']??null)!==($rate['extraMinor']??null)
            || !isset($parts['Ставка за рейс'],$parts['Пробег за МКАД'])
            || array_sum($parts)!==($rate['amountMinor']??null)) return false;
        $expected[$trip]=$rate['amountMinor'];
    }
    foreach (array_diff_key($sources,$covered) as $line) {
        $trip=$line['tripResult']['row'];
        if (($line['label']??null)!=='Ставка за рейс' || ($line['fields']??null)!==['Y','CW','CX']
            || isset($expected[$trip])) return false;
        $expected[$trip]=$line['amountMinor'];
    }
    foreach ($input['groups'] as $group) {
        $trip=$group['trip']??0;
        if (($group['key']??null)!=='transport' || !empty($group['issue']) || !isset($expected[$trip])
            || $expected[$trip]!==($group['incomingMinor']??null)) return false;
        unset($expected[$trip]);
    }
    return !$expected;
}

function diadoc_rate_registry_trip_totals(array $reading): array {
    $byTrip=[];
    foreach ($reading['services']??[] as $line) {
        if (empty($line['container']) || empty($line['date'])) continue;
        $byTrip[$line['container'].'|'.$line['date']][]=$line;
    }
    $totals=[];
    $aggregateProven=diadoc_rate_registry_aggregate_proof($reading);
    foreach ($byTrip as $key=>$lines) {
        $transport=array_values(array_filter($lines,static fn(array $line): bool=>($line['fields']??[])===['Y','CW','CX']));
        $only=count($lines)===1 ? $lines[0] : [];
        if (!$transport && $aggregateProven && diadoc_rate_registry_aggregate_line($only)) {
            $result=$only['tripResult']??[];
            $issue=diadoc_rate_trip_status($result,!empty($only['dateConflict']));
            $totals[$key]=['container'=>$only['container'],'date'=>$only['date'],'trip'=>$issue===null ? ($result['row']??null) : null,
                'incomingMinor'=>$only['amountMinor'],'issue'=>$issue,'needsBreakdown'=>true,'totalOnly'=>true];
            continue;
        }
        if (count($transport)!==1) continue;
        $base=$transport[0];
        $explicit=$base['registerTripTotalMinor']??null;
        // Existing readings and reviewed PDFs retain the printed total as the base, idle and residual.
        $legacy=($base['label']??null)==='Ставка за рейс' && array_filter($lines,static fn(array $line): bool=>
            in_array($line['label']??null,['Доплата без денежной разбивки','Доплаты без денежной разбивки'],true)
            && (($line['source']??null)==='register'
                || preg_match('/Разница между «Суммой за рейс»\h+\d+\h*₽/u',$line['note']??'')));
        if ($explicit===null && !$legacy) continue;
        if (array_filter($lines,static fn(array $line): bool=>!is_int($line['amountMinor']??null) || $line['amountMinor']<0
            || (!in_array($line['fields']??[],[['Y','CW','CX'],['DL','DM']],true)
                && !in_array($line['label']??null,['Доплата без денежной разбивки','Доплаты без денежной разбивки'],true)))) continue;
        $total=array_sum(array_column($lines,'amountMinor'));
        if ($explicit!==null && $explicit!==$total) continue;
        $result=$base['tripResult']??[];
        $trip=(int)($result['row']??0);
        $issue=diadoc_rate_trip_status($result,!empty($base['dateConflict']));
        if (!$issue && array_filter($lines,static fn(array $line): bool=>($line['tripResult']['row']??null)!==$trip
            || ($line['tripResult']['state']??null)!=='found')) $issue='Проверьте соответствие строк рейсу';
        $totals[$key]=['container'=>$base['container'],'date'=>$base['date'],'trip'=>$trip ?: null,'incomingMinor'=>$total,
            'issue'=>$issue,'needsBreakdown'=>(bool)array_filter(
                $lines,static fn(array $line): bool=>empty($line['fields']) && $line['amountMinor']>0)];
    }
    return array_values($totals);
}

function diadoc_rate_carrier_supplement(array $position): string {
    $label=$position['label']??'';
    if (preg_match('/^\h*простой\h*(?:\+|и)\h*перевес\h*$/iuD',$label)) return 'combined';
    $type=$position['type']??diadoc_carrier_service_mapping($label)['type'];
    return in_array($type,['idle','overweight'],true) ? $type : 'unallocated';
}

function diadoc_rate_supplement_cost(array $line,array $row): array {
    return match ($line['supplement']) {
        'idle'=>[$row['carrierIdle']['amountMinor']??null,'Нет суммы простоя в рейсе'],
        'overweight'=>[isset($row['carrierIdle']['carrierInn'])
            && ($row['carrierIdle']['carrierId']??null)===($row['legacy']['overweightCarrierId']??null)
            ? ($row['legacy']['overweightPlanMinor']??null) : null,'Нет суммы перевеса в рейсе'],
        default=>[null,'Нужна разбивка простоя и перевеса'],
    };
}

function diadoc_rate_pending_register_difference(array $item,array $row,array $reading,bool $terminal): ?array {
    if ($terminal || !$item['needsRegister'] || !$item['archive'] || ($row['seller_inn']??null)!==DIADOC_PROMTEH_SELLER_INN
        || ($reference=diadoc_rate_reference($row))===null) return null;
    $readTotal=$reading['serviceInvoiceTotal']??null;
    $metadataTotal=diadoc_invoice_register_meta_total($row);
    if ($readTotal!==null && $metadataTotal!==null && $readTotal!==$metadataTotal) return null;
    return diadoc_pending_register_difference($row,$reference,$readTotal??$metadataTotal);
}

function diadoc_rate_input(array $item,array $row,array $reading,bool $terminal,bool $forDiscrepancies=false,
    ?array $difference=null): array {
    $positions=[];
    $messages=[];
    $sourceTotal=$reading['serviceInvoiceTotal']??null;
    $metadataTotal=diadoc_invoice_register_meta_total($row);
    $total=$sourceTotal??$metadataTotal;
    $reference=diadoc_rate_reference($row);
    $inn=$item['sellerInn'];
    if ($reference===null || $inn===null) $messages['identity']='Нет номера, даты или ИНН в счёте.';
    if (!$item['archive']) $messages['archive']='Оригинал счёта ещё не загружен.';
    if (($reading['serviceReview']??null)==='revoked' || !empty($row['revoked'])) $messages['revoked']='Счёт аннулирован.';
    if ($item['needsRegister']) {
        $messages['register']=$difference===null ? 'Нужен реестр.' : 'Нужен исправленный реестр.';
        if ($difference!==null) $messages['registerAmounts']='По счёту '.workspace_trip_amount_label($difference['invoice']).' ₽. По строкам реестра '
                .workspace_trip_amount_label($difference['items']).' ₽. Расхождение '
                .workspace_trip_amount_label(abs($difference['difference'])).' ₽.';
    }
    $currency=array_key_exists('rate_currency',$row) ? $row['rate_currency'] : diadoc_rate_currency_metadata($row);
    if ($currency===false) $messages['currency']='Счёт в другой валюте или валюты в источниках расходятся.';
    elseif (array_key_exists('rate_currency',$row) && $currency!==true) $messages['currency']='Валюта исходного счёта не подтверждена.';
    if (!empty($row['rate_duplicate'])) $messages['duplicate']=DIADOC_RATE_CONFLICTING_ORIGINAL;
    $services=$reading['services']??[];
    $combined=[];
    foreach ($reading['carrierRates']??[] as $rate) {
        $parts=$rate['sourceRows']??[];
        $sum=0;
        if (!$parts) $messages['amount']='Проверьте суммы услуг.';
        foreach ($parts as $index) {
            $part=$services[$index]??[];
            if (isset($combined[$index]) || ($part['type']??null)!=='part_of_carrier_rate' || !is_int($part['amountMinor']??null)) {
                $messages['amount']='Проверьте суммы услуг.';
                continue;
            }
            $combined[$index]=true;
            $sum+=$part['amountMinor'];
        }
        if ($sum!==($rate['amountMinor']??null)) $messages['amount']='Проверьте суммы услуг.';
        $positions[]=$rate+['label'=>'Ставка с выездом за МКАД'];
    }
    foreach ($services as $index=>$service) {
        if (!isset($combined[$index]) && ($service['amountMinor']??null)!==0) $positions[]=$service;
    }
    if (!$positions) $messages['empty']='Нет услуг к разнесению.';
    if (!is_int($total) || $total<=0 || ($metadataTotal!==null && $metadataTotal!==$total)
        || array_sum(array_column($positions,'amountMinor'))!==$total || array_sum(array_column($services,'amountMinor'))!==$total) {
        $messages['amount']='Итог услуг не подтверждён.';
    }
    $registryTotals=$terminal ? [] : diadoc_rate_registry_trip_totals($reading);
    if (!$terminal && ($reading['source']??null)==='register' && array_filter($services,'diadoc_rate_registry_aggregate_line')) {
        if (!diadoc_rate_registry_aggregate_proof($reading)) $messages['amount']='Итог услуг не подтверждён.';
        $rubles=array_key_exists('rate_currency',$row) ? $currency===true
            : ($currency!==false && !empty($row['archive_version']) && diadoc_rate_preview_currency($row,false)===true);
        if ($messages || !$rubles) {
            $registryTotals=array_values(array_filter($registryTotals,static fn(array $total): bool=>empty($total['totalOnly'])));
        }
    }
    $groups=[];
    foreach ($positions as $position) {
        $fields=$position['fields']??[];
        $key=$terminal ? ($fields[0]??null) : match ($fields) {
            ['Y','CW','CX']=>'transport',
            ['DL','DM']=>'idle',
            default=>null,
        };
        if ($terminal && !in_array($key,['BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true)) $key=null;
        $supplement=$key==='idle' ? diadoc_rate_carrier_supplement($position) : null;
        $trip=$position['tripResult']??[];
        $number=(int)($trip['row']??0);
        if (($trip['state']??null)==='old_period' && ($number || !diadoc_rate_confirmed_historical_date($position))) {
            $trip=['state'=>'date_missing'];
        }
        $state=$trip['state']??null;
        $amount=$position['amountMinor']??null;
        $issue=diadoc_rate_trip_status($trip,!empty($position['dateConflict'])) ?? match (true) {
            !is_int($amount) || $amount<0=>'Проверьте сумму услуги.',
            !$terminal && $key===null && ($position['source']??null)==='register'
                && in_array($position['label']??null,['Доплата без денежной разбивки','Доплаты без денежной разбивки'],true)
                =>'Нужна денежная разбивка доплат в реестре',
            $key===null=>'Не определено поле ЛК для услуги',
            default=>null,
        };
        $compareOnly=!$terminal && $number>0 && $key!==null && is_int($amount) && $amount>=0
            && in_array($state,['carrier_mismatch','carrier_unverified'],true);
        $id=$issue===null || $compareOnly ? $number.':'.$key.($supplement===null ? '' : ':'.$supplement) : 'unmatched:'.count($groups);
        $groups[$id]??=['serviceLabels'=>[],'incomingMinor'=>0,'trip'=>$number ?: null,'key'=>$key,'issue'=>$issue,
            'old'=>$state==='old_period' && is_int($amount) && $amount>=0];
        if ($groups[$id]['old']) $groups[$id]+=array_intersect_key($position,array_fill_keys(['container','date','dateTo'],true));
        if ($supplement!==null) $groups[$id]['supplement']=$supplement;
        if ($compareOnly) $groups[$id]['compareOnly']=true;
        $groups[$id]['serviceLabels'][$position['label']??'Услуга']=true;
        $groups[$id]['incomingMinor']=is_int($amount) ? ($groups[$id]['incomingMinor']??0)+$amount : null;
    }
    foreach ($groups as &$line) {
        $line['service']=implode(' + ',array_keys($line['serviceLabels']));
        unset($line['serviceLabels']);
    }
    unset($line);
    $input=['groups'=>array_values($groups),'registryTripTotals'=>$registryTotals,
        'messages'=>array_values($messages),'reference'=>$reference,
        'identity'=>$reference!==null && $inn!==null ? hash('sha256',wjson([$inn,$reference])) : null,
        'total'=>$total];
    if ($forDiscrepancies) {
        $input['confirmedAmounts']=!array_filter($services,static fn(array $line): bool=>!is_int($line['amountMinor']??null))
            && !array_intersect_key($messages,array_fill_keys(['identity','archive','register','amount','currency','duplicate','revoked'],true));
    }
    return $input;
}

function diadoc_rate_trip_state(array $table,array $inputs,bool $terminal): array {
    $numbers=[];
    $supplementTrips=[];
    foreach ($inputs as $input) {
        foreach ($input['groups'] as $line) {
            if ($line['issue']===null || !empty($line['compareOnly'])) $numbers[$line['trip']]=true;
            if ($line['issue']===null && isset($line['supplement'])) $supplementTrips[$line['trip']]=true;
        }
        foreach ($input['registryTripTotals']??[] as $total) {
            if (!empty($total['totalOnly']) && $total['issue']===null && !empty($total['trip'])) {
                $numbers[$total['trip']]=$supplementTrips[$total['trip']]=true;
            }
        }
    }
    if (!$numbers) return [];
    $actualFields=$terminal ? ['DA','DB'] : ['CW','CX','DL','DM'];
    $fields=array_fill_keys($terminal ? ['BF',...WORKSPACE_TRIP_SERVICE_FIELDS,...$actualFields] : ['Y',...$actualFields],true);
    $rows=[];
    foreach (array_chunk(array_keys($numbers),200) as $chunk) {
        foreach (vitrine_data($chunk,false,$fields,$table,false,$terminal)['rows'] as $trip) $rows[$trip['rowIndex']]=$trip;
        $slots=implode(',',array_fill(0,count($chunk),'?'));
        foreach (wquery("SELECT id,row_num,updated_at,archived,values_json FROM records WHERE table_id=? AND archived=FALSE AND row_num IN ($slots)",
            [$table['id'],...$chunk]) as $record) {
            $number=(int)$record['row_num'];
            if (!isset($rows[$number])) continue;
            $rows[$number]['record']=$record;
            $raw=json_decode($record['values_json'],true,64,JSON_THROW_ON_ERROR);
            foreach ($actualFields as $field) $rows[$number]['actual'][$field]=trim((string)($raw[$field]??''));
        }
    }
    $records=array_column(array_column($rows,'record'),'id');
    [$claims,$legacy]=diadoc_rate_trip_cost_facts($records,$terminal);
    $supplementRecords=array_column(array_column(array_intersect_key($rows,$supplementTrips),'record'),'id');
    $plans=$supplementRecords && terminal_invoice_visible($table,'DM') ? workspace_trip_carrier_idle_facts($supplementRecords) : [];
    foreach ($rows as &$row) {
        $id=$row['record']['id']??0;
        $row['claims']=$claims[$id]??[];
        $row['legacy']=$legacy[$id]??[];
        if (isset($plans[$id])) $row['carrierIdle']=$plans[$id];
    }
    unset($row);
    return $rows;
}

function diadoc_rate_trip_cost_facts(array $records,bool $terminal): array {
    if (!$records || !diadoc_rate_storage_ready()) return [[],[]];
    $slots=implode(',',array_fill(0,count($records),'?'));
    $claims=$legacy=[];
    foreach (wquery("SELECT c.record_id,c.service_key,c.amount_minor,p.snapshot FROM diadoc_invoice_rate_claims c
        JOIN diadoc_invoice_rate_postings p ON p.document_id=c.document_id WHERE c.record_id IN ($slots) ORDER BY c.document_id,c.service_key",$records) as $claim) {
        $saved=json_decode($claim['snapshot'],true,64,JSON_THROW_ON_ERROR);
        $claims[$claim['record_id']][$claim['service_key']]=['number'=>$saved['number'],'amount'=>(int)$claim['amount_minor']];
    }
    if ($terminal) {
        foreach (wquery("SELECT record_id,service_key FROM terminal_invoice_claims WHERE record_id IN ($slots)",$records) as $claim) {
            $legacy[$claim['record_id']][$claim['service_key']]=true;
        }
    } else {
        foreach (wquery("SELECT t.record_id,r.status,r.snapshot,r.carrier_id FROM carrier_trip_register_trips t
            JOIN carrier_trip_registers r ON r.id=t.register_id
            WHERE r.status<>'cancelled' AND t.record_id IN ($slots)",$records) as $register) {
            $id=(int)$register['record_id'];
            $snapshot=json_decode($register['snapshot'],true,64,JSON_THROW_ON_ERROR);
            $plan=array_column($snapshot['trips']??[],null,'id')[$id]??[];
            if ($register['status']==='posted') {
                $legacy[$id]=['transport'=>true,'idle'=>true];
            } else {
                $legacy[$id]['idlePlan']=($plan['idle']??0)+($plan['overweight']??0);
            }
            if ($register['status']!=='prepared' && is_int($plan['overweight']??null)) {
                $legacy[$id]['overweightPlanMinor']=$plan['overweight'];
                $legacy[$id]['overweightCarrierId']=(int)$register['carrier_id'];
            }
        }
    }
    return [$claims,$legacy];
}

function diadoc_rate_terminal_written(array $claims): array {
    $services=array_diff_key($claims,['transport'=>true,'idle'=>true]);
    $numbers=array_values(array_unique(array_column($services,'number')));
    sort($numbers,SORT_STRING);
    return [implode(' / ',$numbers),array_sum(array_column($services,'amount'))];
}

function diadoc_rate_provider_pair_occupied(string $number,string $amount,array $claims,bool $terminal): bool {
    if ($terminal) {
        [$knownNumbers,$knownAmount]=diadoc_rate_terminal_written($claims);
        if ($knownNumbers!=='') {
            return $number!==$knownNumbers || workspace_trip_amount_minor($amount)!==$knownAmount;
        }
    }
    return $number!=='' || $amount!=='';
}

function diadoc_rate_aggregate_trip_base(array $row,string $sellerInn): array {
    $base=workspace_trip_amount_minor($row['values']['Y']??null);
    if ($base===null || $base<0) return [null,'Нет стоимости в базе'];
    $carrierIdle=$row['carrierIdle']??[];
    $legacy=$row['legacy']??[];
    $idle=$carrierIdle['amountMinor']??null;
    $overweight=$legacy['overweightPlanMinor']??null;
    $knownSupplements=($idle??0)+($overweight??0);
    $actualAmount=$row['actual']['DM']??'';
    $unexplainedAmount=$actualAmount!=='' && !in_array(workspace_trip_amount_minor($actualAmount),[0,$knownSupplements],true);
    $actualSupplement=($row['actual']['DL']??'')!=='' || ($row['actual']['DM']??'')!==''
        || isset($row['claims']['idle']) || !empty($legacy['idle']);
    if (($carrierIdle['carrierInn']??null)!==$sellerInn || ($overweight!==null
        && ($legacy['overweightCarrierId']??null)!==($carrierIdle['carrierId']??null))
        || (($legacy['idlePlan']??0)>0 && $legacy['idlePlan']!==$knownSupplements)
        || $unexplainedAmount
        || ($actualSupplement && $idle===null && $overweight===null)) {
        return [null,'Расходы по рейсу требуют сверки'];
    }
    return [$base+$knownSupplements,null];
}

function diadoc_rate_compare_registry_totals(array $totals,array $lines,array $rows,array $table,?string $sellerInn=null): array {
    $expected=[];
    $byTrip=[];
    foreach ($lines as $line) {
        if (!$line['trip'] || !in_array($line['key'],['transport','idle'],true)) continue;
        if ($line['key']==='idle') $expected[$line['trip']]['supplements'][]=$line;
        else $expected[$line['trip']]['transport']=$line;
    }
    foreach ($totals as $total) {
        $trip=$total['trip'];
        if (!$trip) continue;
        $transport=$expected[$trip]['transport']??null;
        if ($total['issue']===null || (!empty($transport['compareOnly']) && $total['issue']===$transport['issue'])) {
            $byTrip[$trip]=($byTrip[$trip]??0)+1;
        }
    }
    foreach ($totals as &$total) {
        $total['baseMinor']=$total['differenceMinor']=null;
        $trip=$total['trip'];
        if (!$trip) continue;
        $transport=$expected[$trip]['transport']??null;
        if ($total['issue']!==null && (empty($transport['compareOnly']) || $total['issue']!==$transport['issue'])) continue;
        if (($byTrip[$trip]??0)>1) {
            $total['issue']??='Несколько строк реестра относятся к одному рейсу';
            continue;
        }
        if (!empty($total['totalOnly'])) {
            if ($sellerInn===null || !terminal_invoice_visible($table,'Y') || !terminal_invoice_visible($table,'DM')) {
                $total['issue']='Нет стоимости в базе';
                continue;
            }
            [$total['baseMinor'],$total['issue']]=diadoc_rate_aggregate_trip_base($rows[$trip]??[],$sellerInn);
            if ($total['baseMinor']!==null) $total['differenceMinor']=$total['incomingMinor']-$total['baseMinor'];
            continue;
        }
        $supplements=$expected[$trip]['supplements']??[];
        $supplementIssue=array_values(array_filter(array_column($supplements,'issue')))[0]??null;
        $missingSupplement=false;
        foreach ($supplements as $line) {
            if (!is_int($line['baseMinor']??null)) {
                $missingSupplement=true;
                break;
            }
        }
        if ($missingSupplement || !is_int($transport['baseMinor']??null) || !terminal_invoice_visible($table,'DM')) {
            $total['issue']??=$supplementIssue??'Нет стоимости в базе';
            continue;
        }
        $supplementBase=$supplements ? array_sum(array_column($supplements,'baseMinor')) : ($rows[$trip]['legacy']['idlePlan']??0);
        $total['baseMinor']=$transport['baseMinor']+$supplementBase;
        $total['differenceMinor']=$total['incomingMinor']-$total['baseMinor'];
        $total['issue']=$transport['issue']??$supplementIssue;
    }
    unset($total);
    return $totals;
}

function diadoc_rate_comparison(array $item,array $input,array $rows,array $table,string $bucket,?array $saved=null): array {
    if ($saved!==null) {
        $snapshot=json_decode($saved['snapshot'],true,64,JSON_THROW_ON_ERROR);
        foreach ($snapshot['lines'] as &$line) {
            $field=$bucket==='terminals' ? $line['key'] : ($line['key']==='transport' ? 'Y' : 'DM');
            if ($field!==null && !terminal_invoice_visible($table,$field)) {
                $line['baseMinor']=$line['differenceMinor']=null;
            }
        }
        unset($line);
        if (isset($snapshot['registryTripTotals'])
            && (!terminal_invoice_visible($table,'Y') || !terminal_invoice_visible($table,'DM'))) {
            foreach ($snapshot['registryTripTotals'] as &$total) $total['baseMinor']=$total['differenceMinor']=null;
            unset($total);
        }
        $snapshot['hasDifference']=(bool)array_filter(array_column(
            [...$snapshot['lines'],...($snapshot['registryTripTotals']??[])],'differenceMinor'));
        return array_replace($snapshot,['state'=>'posted','canPost'=>false,'postedAt'=>$saved['posted_at']]);
    }
    $terminal=$bucket==='terminals';
    $canPost=workspace_role_matrix_can('trip.invoices') && workspace_can('table',(string)$table['id'],'edit',$table['id']);
    $senior=diadoc_rate_override_allowed($bucket);
    $messages=$input['messages'];
    $different=false;
    $fingerprints=[];
    $lines=$input['groups'];
    foreach ($lines as &$line) {
        $row=$rows[$line['trip']??0]??[];
        $key=$line['key'];
        $group=$terminal ? 'terminal' : $key;
        $line['baseMinor']=$line['differenceMinor']=null;
        $compareOnly=!empty($line['compareOnly']);
        if ($line['issue']!==null && !$compareOnly) continue;
        if (!isset($row['record'])) {
            $line['issue']??='Рейс недоступен.';
            continue;
        }
        $claims=$row['claims']??[];
        $definition=WORKSPACE_TRIP_INVOICE_GROUPS[$group]['provider'];
        if (!$compareOnly) foreach ([$definition['number'],$definition['amount']] as $field) {
            $canPost=$canPost && terminal_invoice_visible($table,$field) && workspace_trip_invoice_field_allowed($field,'edit',$table['id']);
        }
        $missingCost='Нет стоимости в базе.';
        if ($terminal) $base=$row['terminalItems']['terminal'][$key]??null;
        elseif ($key==='transport') $base=workspace_trip_amount_minor($row['values']['Y']??null);
        elseif (terminal_invoice_visible($table,'DM') && !$compareOnly) {
            $carrierInn=$row['carrierIdle']['carrierInn']??null;
            if ($carrierInn!==null && $carrierInn!==$item['sellerInn']) {
                $line['issue']='ИНН перевозчика не совпадает';
                continue;
            }
            [$base,$missingCost]=diadoc_rate_supplement_cost($line,$row);
        }
        else $base=null;
        if ($terminal && $base===null && array_key_exists($key,$row['terminalItems']['terminal']??[])
            && trim((string)($row['values'][$key]??''))==='') {
            $line['issue']??='Нет ставки для сверки';
            continue;
        }
        if ($base===null || $base<0) {
            $line['issue']??=$missingCost;
            continue;
        }
        $line['baseMinor']=$base;
        $line['differenceMinor']=$line['incomingMinor']-$base;
        $different=$different || $line['differenceMinor']!==0;
        if ($compareOnly) continue;
        $numberValue=$row['actual'][$definition['number']]??'';
        $amountValue=$row['actual'][$definition['amount']]??'';
        $legacy=$row['legacy']??[];
        if (isset($claims[$key]) || isset($legacy[$key]) || isset($legacy['*'])
            || diadoc_rate_provider_pair_occupied($numberValue,$amountValue,$claims,$terminal)) {
            $line['issue']='Расход уже учтён в рейсе.';
        }
        $fingerprints[$line['trip']]=[workspace_table_row_token($row['record']),$claims];
    }
    unset($line);
    if (!diadoc_rate_storage_ready()) $messages[]='Разнесение пока недоступно.';
    $periods=diadoc_rate_invoice_periods($lines);
    $eligible=$periods['current']??[];
    $registryTripTotals=diadoc_rate_compare_registry_totals($input['registryTripTotals']??[],$lines,$rows,$table,$item['sellerInn']);
    $registryIssues=array_filter($registryTripTotals,static fn(array $total): bool=>
        $total['trip']!==null && ($total['issue']!==null || !empty($total['totalOnly'])));
    $different=$different || (bool)array_filter(array_column($registryTripTotals,'differenceMinor'));
    $blocked=(bool)($messages || !$eligible || array_filter(array_column($eligible,'issue')) || $registryIssues);
    $state=$blocked ? 'review' : ($different ? 'different' : 'matched');
    $periodTotals=!empty($periods['historical']) && is_int($input['total'])
        && !array_filter($lines,static fn(array $line): bool=>!is_int($line['incomingMinor']??null) || $line['incomingMinor']<0)
        ? diadoc_rate_invoice_period_totals($periods) : [];
    return ['state'=>$state,'hasDifference'=>$different,'canPost'=>!$blocked && $canPost && (!$different || $senior),'lines'=>$lines,
        'registryTripTotals'=>$registryTripTotals,
        'supplier'=>$item['partyName'],'messages'=>$messages,'number'=>$input['reference']['number']??null,
        'date'=>$input['reference']['date']??null,'identity'=>$input['identity'],'total'=>$input['total'],
        'revision'=>hash('sha256',wjson([$item['id'],$item['archiveVersion'],$bucket,$input,$lines,$registryTripTotals,$fingerprints]))]
        +($periodTotals && array_sum($periodTotals)===$input['total'] ? ['periodTotals'=>$periodTotals] : []);
}

function diadoc_rate_notification_lines(array $preview): array {
    $totals=[];
    foreach ($preview['registryTripTotals']??[] as $total) {
        if ($total['differenceMinor'] && empty($total['totalOnly'])) $totals[$total['trip']]=$total+['service'=>'Итого за рейс по реестру'];
    }
    return [...$totals,...array_filter($preview['lines'],static fn(array $line): bool=>
        $line['differenceMinor'] && !isset($totals[$line['trip']]))];
}

function diadoc_rate_queue_max(int $document,array $preview,string $actor): void {
    $header="Принят счёт №".$preview['number'].' от '.implode('.',array_reverse(explode('-',$preview['date'])))
        ." с расхождениями\n".$preview['supplier']."\nПринял: ".$actor."\nДокумент Диадока №".$document."\n";
    $message=$header;
    $firstTrip=null;
    $format=static fn(int $amount): string=>workspace_trip_amount_label($amount).' ₽';
    foreach (diadoc_rate_notification_lines($preview) as $line) {
        $service=mb_substr($line['service'],0,640);
        $difference=$line['baseMinor']-$line['incomingMinor'];
        $detail="\nРейс №".$line['trip'].' · '.$service."\nВ базе ".$format($line['baseMinor'])
            .' · принято '.$format($line['incomingMinor']).' · разница '.($difference>0 ? '+' : '').$format($difference)."\n";
        if ($firstTrip!==null && mb_strlen($message.$detail)>3000) {
            workspace_diadoc_rate_max_enqueue($firstTrip,$actor,$message);
            $message=$header;
            $firstTrip=null;
        }
        $firstTrip??=$line['trip'];
        $message.=$detail;
    }
    if ($firstTrip!==null) workspace_diadoc_rate_max_enqueue($firstTrip,$actor,$message);
}

function diadoc_rate_post(string $bucket,array $body): array {
    $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $revision=$body['revision']??null;
    if (($body['action']??null)!=='post-rates' || !$id || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)) {
        throw new ApiError('invalid_rate_posting','Откройте сверку этого счёта.',400);
    }
    if (!diadoc_rate_storage_ready()) throw new ApiError('rate_posting_unavailable','Разнесение пока недоступно.',409);
    $table=workspace_table('vyvoz');
    $directories=diadoc_invoice_catalog_directories($table);
    [$sourceRow,$sourceInn]=diadoc_invoice_catalog_find($id,$bucket,$directories,workingInbox:true);
    $currency=diadoc_rate_receipts([$id]) ? null : diadoc_rate_currency_original($sourceRow);
    $undo=$_SERVER['DLTK_UNDO_REQUEST']??false;
    $_SERVER['DLTK_UNDO_REQUEST']=true;
    try {
        return workspace_transaction(static function() use ($bucket,$id,$revision,$sourceRow,$sourceInn,$currency): array {
            workspace_current_role_codes(true);
            workspace_role_matrix_state(true);
            diadoc_rate_require_tab($bucket);
            $table=workspace_table('vyvoz');
            $directories=diadoc_invoice_catalog_directories($table);
            [$row,$inn,$name]=diadoc_invoice_catalog_find($id,$bucket,$directories,true,workingInbox:true);
            $saved=diadoc_rate_receipts([$id])[$id]??null;
            if ($saved!==null) return ['state'=>'posted'];
            if ($sourceRow['archive_version']!==$row['archive_version'] || $sourceInn!==$inn
                || diadoc_rate_reference($sourceRow)!==diadoc_rate_reference($row)
                || diadoc_rate_currency_metadata($sourceRow)!==diadoc_rate_currency_metadata($row)) {
                throw new ApiError('revision_conflict','Данные изменились. Проверьте обновлённые суммы.',409);
            }
            $row['rate_currency']=$currency;
            $row['rate_duplicate']=$currency===true && diadoc_rate_conflicting_original($row,$inn,$directories);
            [$item,$reading]=diadoc_invoice_catalog_detail($row,$inn,$name,$bucket,$directories,false);
            $terminal=$bucket==='terminals';
            $input=diadoc_rate_input($item,$row,$reading,$terminal);
            $rows=diadoc_rate_trip_state($table,[$input],$terminal);
            $preview=diadoc_rate_comparison($item,$input,$rows,$table,$bucket);
            if (!hash_equals($preview['revision'],$revision)) {
                throw new ApiError('revision_conflict','Данные изменились. Проверьте обновлённые суммы.',409);
            }
            diadoc_invoice_workflow_require_accepted($row,$item,$preview,$rows);
            if ($preview['state']==='review') throw new ApiError('rate_posting_review','Проверьте строки счёта.',409);
            if (!$preview['canPost']) throw new ApiError('forbidden','У вас нет права разнести этот счёт.',403);
            $duplicate=wquery('SELECT document_id FROM diadoc_invoice_rate_postings WHERE identity_hash=?',[$preview['identity']])->fetchColumn();
            if ($duplicate!==false) throw new ApiError('rate_posting_duplicate','Этот счёт уже разнесён по другому документу Диадока.',409);
            $grouped=[];
            foreach ($preview['lines'] as $line) {
                if ($line['old']) continue;
                $group=$terminal ? 'terminal' : $line['key'];
                $grouped[$line['trip']][$group][]=$line;
            }
            $expected=[];
            foreach (array_keys($grouped) as $number) {
                $record=$rows[$number]['record'];
                $expected[(int)$record['id']]=workspace_table_row_token($record);
            }
            $slots=implode(',',array_fill(0,count($expected),'?'));
            foreach (wquery("SELECT id,updated_at,archived,values_json FROM records
                WHERE id IN ($slots) AND archived=FALSE ORDER BY id FOR UPDATE",array_keys($expected)) as $record) {
                if (hash_equals($expected[(int)$record['id']],workspace_table_row_token($record))) {
                    unset($expected[(int)$record['id']]);
                }
            }
            if ($expected) throw new ApiError('revision_conflict','Рейс изменился. Откройте сверку заново.',409);
            $actor=workspace_current_user();
            $snapshot=$preview+['bucket'=>$bucket,'actor'=>$actor['name']];
            foreach ($grouped as $number=>$groups) foreach ($groups as $group=>$lines) {
                $record=wquery('SELECT * FROM records WHERE id=? AND archived=FALSE FOR UPDATE',[$rows[$number]['record']['id']])->fetch();
                if (!$record) throw new ApiError('revision_conflict','Рейс изменился. Откройте сверку заново.',409);
                $state=workspace_trip_invoice_state($table,$number,$group,$record,false);
                $invoice=$preview['number'];
                $amount=array_sum(array_column($lines,'incomingMinor'));
                if ($terminal) {
                    $claims=$rows[$number]['claims']??[];
                    foreach ($lines as $line) $claims[$line['key']]=['number'=>$invoice,'amount'=>$line['incomingMinor']];
                    [$invoice,$amount]=diadoc_rate_terminal_written($claims);
                }
                workspace_trip_invoices_save(['row'=>$number,'group'=>$group,'version'=>$state['version'],
                    'requestId'=>'diadoc-'.substr(hash('sha256',wjson([$id,$record['id'],$group])),0,32),
                    'sides'=>['provider'=>['number'=>$invoice,'amount'=>workspace_trip_amount_label($amount)]]],$table,true);
                if ($terminal) {
                    foreach ($lines as $line) wquery('INSERT INTO diadoc_invoice_rate_claims VALUES (?,?,?,?)',
                        [$record['id'],$line['key'],$id,$line['incomingMinor']]);
                } else wquery('INSERT INTO diadoc_invoice_rate_claims VALUES (?,?,?,?)',[$record['id'],$group,$id,$amount]);
            }
            wquery('INSERT INTO diadoc_invoice_rate_postings (document_id,identity_hash,revision,actor_id,snapshot) VALUES (?,?,?,?,?)',
                [$id,$preview['identity'],$revision,$actor['id'],wjson($snapshot)]);
            workspace_audit(['tableId'=>$table['id'],'label'=>'Счёт Диадока разнесён','category'=>'diadoc-rate-posting',
                'after'=>['document'=>$id,'number'=>$preview['number'],'supplier'=>$preview['supplier'],'lines'=>$preview['lines']]]);
            if ($preview['state']==='different') diadoc_rate_queue_max($id,$snapshot,$actor['name']);
            return ['state'=>'posted'];
        },true);
    } finally {
        $_SERVER['DLTK_UNDO_REQUEST']=$undo;
    }
}
