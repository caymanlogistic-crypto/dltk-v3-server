<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

const TRIP_BILLING_PAYMENT_RESOURCES=['outgoing','receipts','debits','currencies'];

function trip_billing_payment_snapshot(string $prefix): ?array {
    $rows=wquery("SELECT id,outcome,checks_json,parameters_json FROM {$prefix}integration_connection_journal
        WHERE parameters_json->>'$.operation'='sync' AND JSON_CONTAINS_PATH(parameters_json,'one','$.documentStart')
          AND created_at>=UTC_TIMESTAMP()-INTERVAL 1 HOUR ORDER BY id DESC LIMIT 2")->fetchAll();
    if (!$rows) return null;
    $last=$rows[0];
    $progress=[];
    if ($last['outcome']==='running') {
        $checks=json_decode($last['checks_json'],true,32,JSON_THROW_ON_ERROR);
        if (!isset($rows[1]) || !$checks || end($checks)['outcome']!=='running') return null;
        $progress=array_column($checks,null,'resource');
        $last=$rows[1];
    }
    if (!in_array($last['outcome'],['ok','partial'],true)) return null;
    $checks=json_decode($last['checks_json'],true,32,JSON_THROW_ON_ERROR);
    if (!is_array($checks)) return null;
    $results=array_column($checks,'outcome','resource');
    $ready=[];
    foreach (TRIP_BILLING_PAYMENT_RESOURCES as $resource) {
        $check=$progress[$resource]??null;
        $unchanged=$check===null || ($check['outcome']==='ok' && ($check['inserted']??null)===0
            && ($check['updated']??null)===0 && ($check['hidden']??null)===0);
        if (($results[$resource]??null)==='ok' && $unchanged) $ready[$resource]=true;
    }
    $start=json_decode($last['parameters_json'],true,32,JSON_THROW_ON_ERROR)['documentStart']??null;
    if (!isset($ready['outgoing']) || !trip_billing_is_invoice_date($start)) return null;
    return ['start'=>$start,'journal'=>$rows[0],'payments'=>count($ready)===count(TRIP_BILLING_PAYMENT_RESOURCES)];
}

function trip_billing_paid_minor(array $invoices,iterable $bankRows): array {
    $paid=$invalid=[];
    foreach ($bankRows as $row) {
        $payment=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        if (($payment['Posted']??null)!==true || ($payment['DeletionMark']??null)!==false) continue;
        $receipt=$row['resource']==='receipts';
        $bankFlag='НеПодтвержденоВыпискойБанка';
        // Some 1C publications omit the bank flag on posted customer receipts. The operation
        // recognizes a recorded customer payment. An explicitly unconfirmed document never counts.
        if ($receipt && ($payment['ВидОперации']??null)!=='ОплатаПокупателя') continue;
        if ((!$receipt || array_key_exists($bankFlag,$payment)) && ($payment[$bankFlag]??null)!==false) continue;
        $parts=$payment['РасшифровкаПлатежа']??null;
        if (!is_array($parts) || !array_is_list($parts)) continue;
        $lines=[];
        foreach ($parts as $part) {
            $first=onec_data_guid($part['СчетНаОплату_Key']??null);
            $second=onec_data_guid($part['СчетНаОплатуПокупателю_Key']??null);
            $ref=$first??$second;
            $line=filter_var($part['LineNumber']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $duplicate=$line!==false && array_key_exists($line,$lines);
            if ($duplicate) $invalid[$lines[$line]??'']=true;
            if ($line!==false) $lines[$line]=$ref;
            if ($first!==null && $second!==null && $first!==$second) $invalid[$second]=true;
            $invoice=$ref===null ? null : ($invoices[$ref]??null);
            if ($invoice===null) continue;
            $minor=workspace_trip_amount_minor($part['СуммаПлатежа']??null);
            if ($duplicate || $line===false || ($first!==null && $second!==null && $first!==$second) || $minor===null || $minor<=0
                || onec_data_guid($payment['Организация_Key']??null)!==$invoice['seller']
                || onec_data_guid($payment['ВалютаДокумента_Key']??null)!==$invoice['currency']) {
                $invalid[$ref]=true;
                continue;
            }
            $paid[$ref]=($paid[$ref]??0)+($receipt ? $minor : -$minor);
        }
    }
    return array_filter(array_diff_key($paid,$invalid),static fn(int $amount): bool=>$amount>0);
}

function trip_billing_amount_payment_data(array $refs): array {
    if (!$refs || ($prefix=onec_data_schema_prefix())==='') return [];
    $snapshot=trip_billing_payment_snapshot($prefix);
    if ($snapshot===null) return [];
    $records=$prefix.'onec_data_records';
    $slots=implode(',',array_fill(0,count($refs),'?'));
    $invoices=$removed=[];
    foreach (wquery("SELECT i.ref_key,i.payload,i.source_present,c.ref_key AS rubles FROM $records i
        LEFT JOIN $records c ON c.resource='currencies' AND c.source_present=1
          AND c.ref_key=LOWER(i.payload->>'$.\"ВалютаДокумента_Key\"') AND c.payload->>'$.Code'='643'
        WHERE i.resource='outgoing' AND i.ref_key IN ($slots)",$refs) as $row) {
        $invoice=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        $date=substr((string)($invoice['Date']??''),0,10);
        if (!trip_billing_is_invoice_date($date) || $date<$snapshot['start']) continue;
        $number=trim((string)($invoice['Number']??''));
        $identity=['date'=>$date,'number'=>$number];
        if ((int)$row['source_present']!==1 || ($invoice['DeletionMark']??null)===true) {
            $removed[$row['ref_key']]=$identity+['removed'=>true];
            continue;
        }
        $total=workspace_trip_amount_minor($invoice['СуммаДокумента']??null);
        $seller=onec_data_guid($invoice['Организация_Key']??null);
        $currency=onec_data_guid($invoice['ВалютаДокумента_Key']??null);
        if ($total===null || $total<=0 || !$seller || !$currency || $row['rubles']===null
            || ($invoice['DeletionMark']??null)!==false) continue;
        $invoices[$row['ref_key']]=$identity+['total'=>$total,'seller'=>$seller,'currency'=>$currency];
    }
    if (!$invoices || !$snapshot['payments']) return $snapshot===trip_billing_payment_snapshot($prefix) ? $removed : [];
    $keys=json_encode(array_keys($invoices),JSON_THROW_ON_ERROR);
    $bank=wquery("SELECT resource,payload FROM $records WHERE resource IN ('receipts','debits') AND source_present=1
        AND payload->>'$.Posted'='true' AND payload->>'$.DeletionMark'='false'
        AND (resource='receipts' OR payload->>'$.\"НеПодтвержденоВыпискойБанка\"'='false')
        AND (JSON_OVERLAPS(CAST(LOWER(JSON_EXTRACT(payload,'$.\"РасшифровкаПлатежа\"[*].\"СчетНаОплату_Key\"')) AS JSON),CAST(? AS JSON))
          OR JSON_OVERLAPS(CAST(LOWER(JSON_EXTRACT(payload,'$.\"РасшифровкаПлатежа\"[*].\"СчетНаОплатуПокупателю_Key\"')) AS JSON),CAST(? AS JSON)))",
        [$keys,$keys]);
    $paid=trip_billing_paid_minor($invoices,$bank);
    if ($snapshot!==trip_billing_payment_snapshot($prefix)) return [];
    foreach ($invoices as $ref=>&$invoice) {
        $invoice['paid']=isset($paid[$ref]) && $paid[$ref]<=$invoice['total'] ? $paid[$ref] : null;
    }
    unset($invoice);
    return $invoices+$removed;
}

function trip_billing_amount_saved_invoices(array $claims,array $visible): array {
    $wanted=$saved=[];
    foreach (array_intersect_key($claims,$visible) as $id=>$rowClaims) {
        foreach ($rowClaims as $service=>$claim) {
            if ($claim['onec_status']==='saved' && $claim['onec_number'] && empty($claim['rollback_step'])) {
                $wanted[(int)$claim['draft_id']][$id][$service]=true;
            }
        }
    }
    if (!$wanted) return [];
    $ids=array_keys($wanted);
    $slots=implode(',',array_fill(0,count($ids),'?'));
    foreach (wquery("SELECT d.id,d.details,b.onec_id,b.onec_number FROM client_invoice_drafts d
        JOIN trip_client_billing b ON b.draft_id=d.id WHERE d.id IN ($slots) AND b.onec_status='saved'",$ids) as $row) {
        $details=trip_billing_details($row);
        if (!empty($details['rollback'])) continue;
        $ref=onec_data_guid($row['onec_id'])??('draft:'.$row['id']);
        $date=$details['invoiceDate']??substr((string)($details['demoPayload']['Date']??''),0,10);
        $total=workspace_trip_amount_minor(client_invoice_totals($details['lines']??[])['gross']??null);
        foreach ($details['tripSources']??[] as $index=>$source) {
            $id=(int)$source['record'];
            $service=$source['service'];
            if (!isset($wanted[$row['id']][$id][$service],$details['lines'][$index])) continue;
            $line=client_invoice_totals([$details['lines'][$index]]);
            $amount=workspace_trip_amount_minor($line['gross']??null);
            if ($amount===null || $amount<=0) continue;
            $invoice=&$saved[$id][$service][$ref];
            $invoice??=['number'=>trim($row['onec_number']),'date'=>trip_billing_is_invoice_date($date) ? $date : null,
                'total'=>$total,'amount'=>0];
            $invoice['amount']+=$amount;
            unset($invoice);
        }
    }
    return $saved;
}

function trip_billing_amount_status(array $groups,array $claims,array $archived): array {
    $visible=$cells=$refs=[];
    foreach ($groups as $group) foreach ($group['rows'] as $row) $visible[$row['id']]=$row['serviceAmounts'];
    $saved=trip_billing_amount_saved_invoices($claims,$visible);
    // A saved source claim takes precedence over a historical guess for the same service.
    foreach ($visible as $id=>$amounts) {
        $services=($saved[$id]??[])+array_diff_key($archived[$id]??[],$claims[$id]??[]);
        foreach ($services as $service=>$invoices) {
            $column=TRIP_BILLING_STORAGE_PARTS[$service][0]??$service;
            if (empty($amounts[$column])) continue;
            foreach ($invoices as $ref=>$invoice) {
                $cells[$id][$column][$ref]=$invoice+['amount'=>$amounts[$column],'total'=>null];
                if (onec_data_guid($ref)!==null) $refs[$ref]=true;
            }
        }
    }
    try {
        $payments=trip_billing_amount_payment_data(array_keys($refs));
    } catch (PDOException|JsonException|ApiError $exception) {
        error_log('Trip billing payment cache unavailable: '.$exception->getCode());
        $payments=[];
    }
    foreach ($cells as $id=>&$services) {
        foreach ($services as $column=>&$invoices) {
            foreach ($invoices as $ref=>&$invoice) {
                $current=$payments[$ref]??null;
                $same=$current && $current['number']===$invoice['number']
                    && ($invoice['date']===null || $current['date']===$invoice['date']);
                $invoice['removed']=$same && !empty($current['removed']);
                $confirmed=$same && !$invoice['removed']
                    && ($invoice['total']===null || $current['total']===$invoice['total']);
                if ($confirmed) {
                    $invoice['total']=$current['total'];
                    $invoice['date']??=$current['date'];
                }
                $invoice['paid']=$confirmed ? $current['paid'] : null;
            }
            unset($invoice);
            $full=count($invoices)===1 && !reset($invoices)['removed'] && reset($invoices)['amount']===$visible[$id][$column];
            $only=$full ? reset($invoices) : null;
            $status=$full ? ($only['paid']!==null && $only['paid']===$only['total'] ? 'paid' : 'issued') : null;
            $invoices=['status'=>$status,'invoices'=>array_values($invoices)];
        }
        unset($invoices);
    }
    unset($services);
    return $cells;
}
