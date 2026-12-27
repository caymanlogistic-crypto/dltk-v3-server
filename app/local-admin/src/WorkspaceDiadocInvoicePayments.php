<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

const DIADOC_PAYMENT_RESOURCES=['incoming','debits','statements','counterparties','organizations','currencies'];

// One batch per page. A missing, stale or demo cache must never certify a payment.
function diadoc_invoice_payment_cache_ready(array $checks): bool {
    $results=array_column($checks,'outcome','resource');
    foreach (DIADOC_PAYMENT_RESOURCES as $resource) {
        if (($results[$resource]??null)!=='ok') return false;
    }
    return true;
}

function diadoc_invoice_payment_key(string $number,string $date,string $inn,int $total): string {
    return implode('|',[mb_strtoupper(trim($number)),$date,$inn,$total]);
}

function diadoc_invoice_payment_sources(string $prefix,array $dates): array {
    $records=$prefix.'onec_data_records';
    $marks=implode(',',array_fill(0,count($dates),'?'));
    // Refuse to infer the buyer if more than one organization is present in the export.
    return wquery("SELECT i.ref_key AS ref,i.payload->>'$.\"НомерВходящегоДокумента\"' AS number,
            LEFT(i.payload->>'$.\"ДатаВходящегоДокумента\"',10) AS invoice_date,i.payload->>'$.\"СуммаДокумента\"' AS total,
            c.payload->>'$.\"ИНН\"' AS inn,i.payload->>'$.\"Организация_Key\"' AS buyer,
            i.payload->>'$.\"ВалютаДокумента_Key\"' AS currency,i.payload->>'$.Posted' AS posted
        FROM $records i
        JOIN $records c ON c.resource='counterparties' AND c.source_present=1
          AND c.ref_key=i.payload->>'$.\"Контрагент_Key\"' AND c.payload->>'$.DeletionMark'='false'
        JOIN $records org ON org.resource='organizations' AND org.source_present=1
          AND org.ref_key=i.payload->>'$.\"Организация_Key\"' AND org.payload->>'$.DeletionMark'='false'
        JOIN $records rub ON rub.resource='currencies' AND rub.source_present=1
          AND rub.ref_key=i.payload->>'$.\"ВалютаДокумента_Key\"' AND rub.payload->>'$.Code'='643'
        WHERE i.resource='incoming' AND i.source_present=1 AND i.payload->>'$.DeletionMark'='false'
          AND (SELECT COUNT(*) FROM $records WHERE resource='organizations' AND source_present=1)=1
          AND LEFT(i.payload->>'$.\"ДатаВходящегоДокумента\"',10) IN ($marks)",$dates)->fetchAll();
}

function diadoc_invoice_payment_lines(string $prefix): Generator {
    // Only the payment breakdown identifies the supplier invoice. A bank document can cover several bills.
    $sql="SELECT ref_key,payload FROM {$prefix}onec_data_records
        WHERE resource='debits' AND source_present=1 AND payload->>'$.Posted'='true'
          AND payload->>'$.DeletionMark'='false' AND payload->>'$.\"НеПодтвержденоВыпискойБанка\"'='false'";
    foreach (wquery($sql) as $row) {
        $payment=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        $parts=$payment['РасшифровкаПлатежа']??null;

        if (!is_array($parts) || !array_is_list($parts)) throw new JsonException('Invalid payment details');
        foreach ($parts as $part) {
            yield ['ref'=>$part['СчетНаОплату_Key']??null,'amount'=>$part['СуммаПлатежа']??null,
                'buyer'=>$payment['Организация_Key']??null,'currency'=>$payment['ВалютаДокумента_Key']??null,
                'document'=>$row['ref_key'],'line'=>$part['LineNumber']??null];
        }
    }
}

function diadoc_invoice_balances(array $requests,array $invoices,iterable $payments): array {
    $links=[];
    foreach ($invoices as $invoice) {
        $sum=workspace_trip_amount_minor($invoice['total']);
        if ($sum===null || $sum<=0 || !is_string($invoice['number']) || !is_string($invoice['inn'])) continue;
        $key=diadoc_invoice_payment_key($invoice['number'],$invoice['invoice_date'],$invoice['inn'],$sum);
        if (isset($requests[$key])) $links[$key][]=$invoice;
    }
    $byRef=[];
    foreach ($links as $key=>$matches) {
        if (count($matches)!==1 || $matches[0]['posted']!=='true') continue;
        $ref=onec_data_guid($matches[0]['ref']);
        if ($ref!==null) $byRef[$ref]=$matches[0]+$requests[$key];
    }
    $paid=$seen=[];
    foreach ($payments as $line) {
        $ref=onec_data_guid($line['ref']);
        $number=filter_var($line['line']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($number===false || empty($line['document'])) {
            unset($byRef[$ref]);
            continue;
        }
        // Check before filtering by page. A duplicate may point to a different invoice.
        $index=$line['document'].'/'.$number;
        if (array_key_exists($index,$seen)) {
            unset($byRef[$seen[$index]],$byRef[$ref]);
            continue;
        }
        $seen[$index]=$ref;
        $invoice=$byRef[$ref]??null;
        if ($invoice===null) continue;
        $amount=workspace_trip_amount_minor($line['amount']);
        if ($amount===null || $amount<=0 || $line['buyer']!==$invoice['buyer'] || $line['currency']!==$invoice['currency']) {
            unset($byRef[$ref]);
            continue;
        }
        $paid[$ref]=($paid[$ref]??0)+$amount;
    }
    $result=[];
    foreach ($byRef as $ref=>$invoice) {
        if (!isset($paid[$ref]) || $paid[$ref]>$invoice['minor']) continue;
        $result[$invoice['id']]=$invoice['minor']-$paid[$ref];
    }
    return $result;
}

// The continuous importer publishes progress before each resource. Reuse a completed
// batch only while it is provably unchanged and the current writer is on unrelated data.
function diadoc_invoice_payment_cache_unchanged(array $checks): bool {
    $active=false;
    foreach ($checks as $check) {
        $resource=$check['resource']??null;
        if (!is_string($resource) || $active) return false;
        $active=($check['outcome']??null)==='running';
        if (!in_array($resource,DIADOC_PAYMENT_RESOURCES,true)) continue;
        if (($check['outcome']??null)!=='ok') return false;
        foreach (['inserted','updated','hidden'] as $field) {
            if (($check[$field]??null)!==0) return false;
        }
    }
    return $active;
}

function diadoc_invoice_payment_sync(string $prefix): ?array {
    // The ledger job also logs sync, but uses balanceAt instead of documentStart.
    $attempts=wquery("SELECT id,outcome,checks_json,duration_ms
        FROM {$prefix}integration_connection_journal
        WHERE parameters_json->>'$.operation'='sync' AND JSON_CONTAINS_PATH(parameters_json,'one','$.documentStart')
          AND created_at>=UTC_TIMESTAMP()-INTERVAL 1 HOUR
        ORDER BY id DESC LIMIT 2")->fetchAll();
    if (!$attempts) return null;
    $last=$attempts[0];
    if ($last['outcome']==='running') {
        $progress=json_decode($last['checks_json'],true,32,JSON_THROW_ON_ERROR);
        if (!isset($attempts[1]) || !is_array($progress) || !array_is_list($progress)
            || !diadoc_invoice_payment_cache_unchanged($progress)) return null;
        $last=$attempts[1];
    }
    if (!in_array($last['outcome'],['ok','partial'],true)) return null;
    $checks=json_decode($last['checks_json'],true,32,JSON_THROW_ON_ERROR);
    if (!is_array($checks) || !array_is_list($checks) || !diadoc_invoice_payment_cache_ready($checks)) return null;
    return [$last['id'],$attempts[0]['id'],$attempts[0]['duration_ms'],$attempts[0]['checks_json']];
}

function diadoc_invoice_live_balances(array $requests): array {
    if (!$requests) return [];
    $prefix=onec_data_schema_prefix();
    if ($prefix==='') return [];
    $sync=diadoc_invoice_payment_sync($prefix);
    if ($sync===null) return [];
    $dates=array_values(array_unique(array_column($requests,'date')));
    $invoices=diadoc_invoice_payment_sources($prefix,$dates);
    if (!$invoices) return [];
    $balances=diadoc_invoice_balances($requests,$invoices,diadoc_invoice_payment_lines($prefix));
    return $sync===diadoc_invoice_payment_sync($prefix) ? $balances : [];
}

function diadoc_invoice_list_amounts(array &$documents,array $selected,array $directories): void {
    $rows=array_column(array_column($selected,0),null,'id');
    $requests=$duplicates=$candidates=[];
    foreach ($documents as $index=>$item) {
        $row=$rows[$item['id']];
        $original=$item['invoiceAmountMinor']??null;
        unset($documents[$index]['invoiceAmountMinor'],$documents[$index]['invoiceAmountConflict'],$documents[$index]['invoiceBalanceMinor']);
        if (!empty($item['invoiceAmountConflict'])) continue;
        if (($item['documentStatuses']['invoice']??null)!=='Доступен' || !$row['current_recognition']
            || diadoc_rate_currency_metadata($row)===false) continue;
        $meta=diadoc_invoice_register_meta_total($row);
        if ($meta!==null && $original!==null && $meta!==$original) continue;
        $minor=$meta??$original;
        // The invoice list uses rubles throughout. Match payments only to a posted ruble invoice from 1C.
        if ($minor===null || $minor<=0) continue;
        $documents[$index]['invoiceAmountMinor']=$minor;
        $ref=diadoc_invoice_document_reference($row);
        $inn=$item['sellerInn']??null;
        if (!$ref || !$inn || $row['seller_conflict'] || $row['seller_inn']!==$inn) continue;
        if (diadoc_rate_reference($row,false)!==$ref) continue;
        $candidates[$index]=[$row,$inn];
        $key=diadoc_invoice_payment_key($ref['number'],$ref['date'],$inn,$minor);
        if (isset($requests[$key])) $duplicates[$key]=true;
        $requests[$key]=['id'=>$index,'date'=>$ref['date'],'minor'=>$minor];
    }
    try {
        $balances=diadoc_invoice_live_balances(array_diff_key($requests,$duplicates));
    } catch (PDOException|JsonException|ApiError $exception) {
        // Keep the original invoice amount visible during an outage of the accounting cache.
        error_log('Diadoc invoice payment cache unavailable: '.$exception->getCode());
        return;
    }
    if (!$balances) return;
    $conflicts=diadoc_rate_conflicting_originals(array_intersect_key($candidates,$balances),$directories);
    foreach ($balances as $index=>$remaining) {
        if (!isset($conflicts[$documents[$index]['id']])) $documents[$index]['invoiceBalanceMinor']=$remaining;
    }
}
