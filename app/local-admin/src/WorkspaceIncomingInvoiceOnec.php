<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

final class IncomingInvoiceOnecReview extends RuntimeException {}

function incoming_invoice_onec_storage_ready(): bool {
    static $ready=null;
    return $ready??=(int)wquery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('incoming_invoice_onec_exports','incoming_invoice_onec_payments')")->fetchColumn()===2;
}

function incoming_invoice_onec_key(string $source,string $sourceId): array {
    if (!in_array($source,['diadoc','manual'],true) || !preg_match('/^[a-zA-Z0-9._:-]{1,80}$/D',$sourceId)) {
        throw new LogicException('Invalid incoming invoice reference');
    }
    return [$source,$sourceId];
}

function incoming_invoice_onec_date(mixed $value): ?string {
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts)) return null;
    return checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]) ? $value : null;
}

function incoming_invoice_onec_identity(array $invoice): ?string {
    $number=mb_strtoupper(trim((string)($invoice['number']??'')),'UTF-8');
    $date=incoming_invoice_onec_date($invoice['date']??null);
    $parties=[];
    foreach (['organizationInn','sellerInn'] as $field) {
        $inn=(string)($invoice[$field]??'');
        if (!preg_match('/^(?:\d{10}|\d{12})$/D',$inn)) return null;
        $parties[]=$inn;
    }
    if ($number==='' || mb_strlen($number,'UTF-8')>80 || $date===null) return null;
    return hash('sha256',wjson([...$parties,$number,$date]));
}

function incoming_invoice_onec_documents(array $documents): array {
    $result=[];
    foreach ($documents as $document) {
        if (!is_array($document)) continue;
        $kind=$document['kind']??null;
        if ($kind==='registry') $document['kind']=$kind='register';
        if (!in_array($kind,['invoice','act','upd','register','vat'],true)) continue;
        $clean=array_intersect_key($document,array_fill_keys(['kind','number','date','identity','sha256','locator','function',
            'sellerInn','buyerInn','sellerKpp','buyerKpp','totalMinor','vatMinor'],true));
        $identity=$clean['identity']??$clean['sha256']??null;
        if (!is_string($identity) || $identity==='') {
            $identity=wjson([$kind,$clean['number']??null,$clean['date']??null]);
        }
        $key=hash('sha256',wjson([$kind,$identity]));
        ksort($clean);
        $result[$key]=$clean;
    }
    ksort($result);
    return $result;
}

function incoming_invoice_onec_row(string $source,string $sourceId,bool $lock=false): ?array {
    return wquery('SELECT * FROM incoming_invoice_onec_exports WHERE source=? AND source_id=?'.($lock ? ' FOR UPDATE' : ''),
        incoming_invoice_onec_key($source,$sourceId))->fetch() ?: null;
}

function incoming_invoice_onec_enqueue(string $source,string $sourceId,array $approved,array $documents): void {
    [$source,$sourceId]=incoming_invoice_onec_key($source,$sourceId);
    if (!incoming_invoice_onec_storage_ready()) return;
    $invoice=$approved['invoice']??[];
    $identity=incoming_invoice_onec_identity($invoice);
    $snapshot=wjson(['invoice'=>$invoice,'lines'=>array_values($approved['lines']??[])]);
    $documents=incoming_invoice_onec_documents($documents);
    $hasClosing=(bool)array_filter($documents,static fn(array $document): bool=>in_array($document['kind'],['act','upd'],true));
    if (!$hasClosing) return;
    $db=workspace_db();
    $ownTransaction=!$db->inTransaction();
    if ($ownTransaction) $db->beginTransaction();
    try {
        $existing=incoming_invoice_onec_row($source,$sourceId,true);
        $diagnostic=$identity===null ? 'invoice_identity' : null;
        if ($identity!==null) {
            $other=wquery('SELECT source,source_id FROM incoming_invoice_onec_exports WHERE invoice_key=UNHEX(?)',[$identity])->fetch();
            if ($other && ($other['source']!==$source || $other['source_id']!==$sourceId)) {
                $identity=null;
                $diagnostic='duplicate_invoice';
            }
        }
        if ($existing===null) {
            wquery('INSERT INTO incoming_invoice_onec_exports
                (source,source_id,invoice_key,snapshot,documents,remote_refs,state,diagnostic)
                VALUES (?,?,UNHEX(?),?,?,JSON_OBJECT(),?,?)',[$source,$sourceId,$identity,$snapshot,wjson($documents),
                    $diagnostic===null ? 'queued' : 'review',$diagnostic]);
        } elseif ($existing['state']!=='cancelled') {
            $previous=json_decode($existing['snapshot'],true,flags:JSON_THROW_ON_ERROR);
            $priorDocs=json_decode($existing['documents'],true,flags:JSON_THROW_ON_ERROR);
            $snapshotChanged=$previous!=json_decode($snapshot,true,flags:JSON_THROW_ON_ERROR);
            if ($snapshotChanged && $existing['external_attempted']) {
                wquery("UPDATE incoming_invoice_onec_exports SET generation=generation+1,state='review',diagnostic='invoice_changed'
                    WHERE source=? AND source_id=?",[$source,$sourceId]);
            } else {
                $allDocs=$snapshotChanged ? $documents : $documents+$priorDocs;
                ksort($allDocs);
                if ($snapshotChanged || $priorDocs!=$allDocs) {
                    wquery('UPDATE incoming_invoice_onec_exports SET generation=generation+1,invoice_key=UNHEX(?),snapshot=?,documents=?,
                        state=?,diagnostic=?,attempts=0,next_attempt=NOW(6) WHERE source=? AND source_id=?',
                        [$identity,$snapshot,wjson($allDocs),$diagnostic===null ? 'queued' : 'review',$diagnostic,$source,$sourceId]);
                }
            }
        }
        if ($ownTransaction) $db->commit();
    } catch (Throwable $error) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function incoming_invoice_onec_lock_name(string $source,string $sourceId): string {
    return 'dltk:in1c:'.substr(hash('sha256',runtime_config()['DB_NAME'].':'.$source.':'.$sourceId),0,48);
}

function incoming_invoice_onec_has_remote(array $row): bool {
    return (bool)json_decode($row['remote_refs'],true,flags:JSON_THROW_ON_ERROR);
}

function incoming_invoice_onec_cancel(string $source,string $sourceId): bool {
    $key=incoming_invoice_onec_key($source,$sourceId);
    if (!incoming_invoice_onec_storage_ready()) return false;
    $name=incoming_invoice_onec_lock_name($source,$sourceId);
    if ((int)wquery('SELECT GET_LOCK(?,5)',[$name])->fetchColumn()!==1) {
        throw new ApiError('invoice_onec_busy','Счёт сейчас передаётся в 1С. Повторите аннулирование.',409);
    }
    try {
        $row=incoming_invoice_onec_row($source,$sourceId,true);
        if ($row===null) return false;
        wquery("UPDATE incoming_invoice_onec_exports SET state='cancelled',generation=generation+1 WHERE source=? AND source_id=?",$key);
        return incoming_invoice_onec_has_remote($row) || (bool)$row['external_attempted'];
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$name]);
    }
}

function incoming_invoice_onec_payment_totals(array $invoice,array $lines,int $paid): array {
    $amount=max(0,(int)($invoice['amountMinor']??0));
    $weights=[];
    foreach ($lines as $line) {
        $trip=(int)($line['tripId']??0);
        $value=(int)($line['grossMinor']??0);
        if ($trip>0 && $value>0) $weights[$trip]=($weights[$trip]??0)+$value;
    }
    $trips=[];
    if (array_sum($weights)===$amount && $amount>0) {
        ksort($weights,SORT_NUMERIC);
        $distributable=min($paid,$amount);
        $before=0;
        foreach ($weights as $trip=>$weight) {
            $after=$before+$weight;
            $tripPaid=(int)round($distributable*($after/$amount))-(int)round($distributable*($before/$amount));
            $trips[]=['tripId'=>$trip,'amountMinor'=>$weight,'paidMinor'=>$tripPaid,'balanceMinor'=>$weight-$tripPaid];
            $before=$after;
        }
    }
    return ['amountMinor'=>$amount,'paidMinor'=>$paid,'balanceMinor'=>max(0,$amount-$paid),'trips'=>$trips,
        'paymentStatus'=>$paid===0 ? 'unpaid' : ($paid<$amount ? 'partial' : 'paid')];
}

function incoming_invoice_onec_status(string $source,string $sourceId,bool $includeTrips=false): ?array {
    if (!incoming_invoice_onec_storage_ready()) return null;
    $row=incoming_invoice_onec_row($source,$sourceId);
    if ($row===null) return null;
    $snapshot=json_decode($row['snapshot'],true,flags:JSON_THROW_ON_ERROR);
    $paid=(int)wquery('SELECT COALESCE(SUM(amount_minor),0) FROM incoming_invoice_onec_payments
        WHERE source=? AND source_id=?',[$source,$sourceId])->fetchColumn();
    $totals=incoming_invoice_onec_payment_totals($snapshot['invoice'],$snapshot['lines'],$paid);
    if (!$includeTrips) unset($totals['trips']);
    return ['state'=>$row['state'],'hasOnec'=>incoming_invoice_onec_has_remote($row),'diagnostic'=>$row['diagnostic']]+$totals;
}
