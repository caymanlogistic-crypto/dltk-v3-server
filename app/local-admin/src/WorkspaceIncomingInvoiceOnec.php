<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';

final class IncomingInvoiceOnecReview extends RuntimeException {}
final class IncomingInvoiceOnecIncompletePackage extends RuntimeException {}

function incoming_invoice_onec_missing_original(string $kind): string {
    return match ($kind) {
        'invoice'=>'onec_invoice_original_missing',
        'register'=>'onec_register_original_missing',
        default=>'onec_closing_original_missing',
    };
}

function incoming_invoice_onec_document_key(string $kind,string $identity): string {
    return hash('sha256',wjson([$kind,$identity]));
}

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
        $key=incoming_invoice_onec_document_key($kind,$identity);
        if (isset($result[$key]) && (($result[$key]['sha256']??null)!==($clean['sha256']??null))) {
            $clean['conflictingOriginal']=true;
        } elseif (!empty($result[$key]['conflictingOriginal'])) {
            $clean['conflictingOriginal']=true;
        }
        ksort($clean);
        $result[$key]=$clean;
    }
    ksort($result);
    return $result;
}

/** Identifies the accounting-approved revision including every original's verified bytes. */
function incoming_invoice_onec_completion_key(mixed $manifest,array $documents): ?string {
    if (!is_array($manifest) || !is_string($manifest['approvalAt']??null) || $manifest['approvalAt']===''
        || !is_string($manifest['approvalRevision']??null) || !preg_match('/^[a-f0-9]{64}$/D',$manifest['approvalRevision'])
        || !is_bool($manifest['registerRequired']??null) || !is_array($manifest['requiredAttachments']??null)) return null;
    $hashes=[];
    foreach ($manifest['requiredAttachments'] as $entry) {
        if (!is_array($entry) || !is_string($entry['kind']??null) || !is_string($entry['identity']??null)) return null;
        $key=incoming_invoice_onec_document_key($entry['kind'],$entry['identity']);
        $sha=$documents[$key]['sha256']??null;
        if (isset($hashes[$key]) || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D',$sha)) return null;
        $hashes[$key]=$sha;
    }
    if (!$hashes || array_diff_key($documents,$hashes)) return null;
    ksort($hashes,SORT_STRING);
    return hash('sha256',wjson([$manifest['approvalAt'],$manifest['approvalRevision'],$manifest['registerRequired'],$hashes]));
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
    $approvedSnapshot=['invoice'=>$invoice,'lines'=>array_values($approved['lines']??[])];
    $package=$approved['package']??null;
    $snapshot=wjson($approvedSnapshot+['package'=>$package]);
    $documents=incoming_invoice_onec_documents($documents);
    $hasClosing=(bool)array_filter($documents,static fn(array $document): bool=>in_array($document['kind'],['act','upd'],true));
    if (!$hasClosing && $package===null) return;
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
            $snapshotChanged=array_intersect_key($previous,$approvedSnapshot)!=$approvedSnapshot;
            $packageChanged=($previous['package']??null)!=$package;
            $previouslyAttempted=(bool)$existing['external_attempted'] || incoming_invoice_onec_has_remote($existing);
            $originalChanged=false;
            foreach (array_intersect_key($documents,$priorDocs) as $key=>$document) {
                $oldHash=$priorDocs[$key]['sha256']??null;
                $newHash=$document['sha256']??null;
                if ($oldHash!==null && $newHash!==null && $oldHash!==$newHash) $originalChanged=true;
            }
            if ($previouslyAttempted && ($snapshotChanged || $originalChanged)) {
                wquery("UPDATE incoming_invoice_onec_exports SET generation=generation+1,state='review',diagnostic=?
                    WHERE source=? AND source_id=?",[$snapshotChanged ? 'invoice_changed' : 'onec_package_changed',$source,$sourceId]);
            } else {
                $allDocs=$previouslyAttempted ? $documents+$priorDocs : $documents;
                ksort($allDocs);
                if ($snapshotChanged || $packageChanged || $priorDocs!=$allDocs) {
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

function incoming_invoice_onec_trip_payment_storage_ready(): bool {
    static $ready=null;
    return $ready??=(int)wquery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name='incoming_invoice_onec_trip_payments'")->fetchColumn()===1;
}

function incoming_invoice_onec_payment_total_minor(array $invoice): int {
    return max(0,(int)($invoice['amountMinor']??0));
}

function incoming_invoice_onec_trip_weights(array $lines): array {
    $weights=[];
    foreach ($lines as $line) {
        $trip=(int)($line['tripId']??0);
        $value=(int)($line['grossMinor']??0);
        if ($trip>0 && $value>0) $weights[$trip]=($weights[$trip]??0)+$value;
    }
    ksort($weights,SORT_NUMERIC);
    return $weights;
}

function incoming_invoice_onec_trip_allocation(array $invoice,array $lines,array $payments): array {
    $amount=incoming_invoice_onec_payment_total_minor($invoice);
    $weights=incoming_invoice_onec_trip_weights($lines);
    if ($amount===0 || array_sum($weights)!==$amount) return [];
    $paid=array_fill_keys(array_keys($weights),0);
    $unallocated=0;
    foreach ($payments as $payment) {
        $split=$payment['tripAmounts']??[];
        if (!$split) {
            $unallocated+=$payment['amountMinor'];
            continue;
        }
        if (!is_array($split) || array_sum($split)!==$payment['amountMinor']) {
            throw new IncomingInvoiceOnecReview('payment_trip_split');
        }
        foreach ($split as $trip=>$value) {
            if (!isset($paid[$trip]) || !is_int($value) || $value<=0) throw new IncomingInvoiceOnecReview('payment_trip_split');
            $paid[$trip]+=$value;
        }
    }
    $remaining=[];
    foreach ($weights as $trip=>$weight) $remaining[$trip]=max(0,$weight-$paid[$trip]);
    $capacity=array_sum($remaining);
    $toDistribute=min($unallocated,$capacity);
    $trips=[];
    $before=0;
    foreach ($weights as $trip=>$weight) {
        $after=$before+$remaining[$trip];
        $part=$toDistribute===0 ? 0
            : (int)round($toDistribute*($after/$capacity))-(int)round($toDistribute*($before/$capacity));
        $tripPaid=$paid[$trip]+$part;
        $trips[]=['tripId'=>$trip,'amountMinor'=>$weight,'paidMinor'=>$tripPaid,'balanceMinor'=>max(0,$weight-$tripPaid)];
        $before=$after;
    }
    return $trips;
}

function incoming_invoice_onec_payment_totals(array $invoice,int $paid): array {
    $amount=incoming_invoice_onec_payment_total_minor($invoice);
    return ['amountMinor'=>$amount,'paidMinor'=>$paid,'balanceMinor'=>max(0,$amount-$paid),
        'paymentStatus'=>$paid===0 ? 'unpaid' : ($paid<$amount ? 'partial' : 'paid')];
}

/** The detail endpoint passes only record IDs the caller has already been authorised to see. */
function incoming_invoice_onec_trip_payments_visible(string $source,string $sourceId,array $tripIds): array {
    $key=incoming_invoice_onec_key($source,$sourceId);
    $tripIds=array_values(array_unique(array_filter($tripIds,static fn(mixed $id): bool=>is_int($id) && $id>0)));
    if (!$tripIds || !incoming_invoice_onec_trip_payment_storage_ready()) return [];
    $slots=implode(',',array_fill(0,count($tripIds),'?'));
    $rows=wquery("SELECT trip_id,amount_minor,paid_minor FROM incoming_invoice_onec_trip_payments
        WHERE source=? AND source_id=? AND trip_id IN ($slots) ORDER BY trip_id",[...$key,...$tripIds])->fetchAll();
    return array_map(static fn(array $row): array=>['tripId'=>(int)$row['trip_id'],'amountMinor'=>(int)$row['amount_minor'],
        'paidMinor'=>(int)$row['paid_minor'],'balanceMinor'=>max(0,(int)$row['amount_minor']-(int)$row['paid_minor'])],$rows);
}

function incoming_invoice_onec_status(string $source,string $sourceId): ?array {
    if (!incoming_invoice_onec_storage_ready()) return null;
    $row=incoming_invoice_onec_row($source,$sourceId);
    if ($row===null) return null;
    $snapshot=json_decode($row['snapshot'],true,flags:JSON_THROW_ON_ERROR);
    $paid=(int)wquery('SELECT COALESCE(SUM(amount_minor),0) FROM incoming_invoice_onec_payments
        WHERE source=? AND source_id=?',[$source,$sourceId])->fetchColumn();
    $totals=incoming_invoice_onec_payment_totals($snapshot['invoice'],$paid);
    $diagnostic=match ($row['diagnostic']) {
        'onec_primary_document_fields'=>'Для передачи в 1С подтвердите количество, суммы и НДС по акту или УПД.',
        'onec_service_mapping'=>'Для передачи в 1С сопоставьте услуги и ставки НДС со справочниками 1С.',
        'upd_function'=>'Для передачи в 1С подтвердите функцию УПД по оригиналу.',
        'onec_payment_source'=>'Не удалось получить полный перечень оплат из 1С. Сохранены предыдущие подтверждённые суммы.',
        'onec_attachment_mapping'=>'Для передачи файлов в 1С требуется подтвердить тип хранилища и доступ к содержимому.',
        'onec_package_manifest_missing'=>'ЛК ещё не подтвердил состав комплекта для передачи в 1С.',
        'onec_invoice_original_missing'=>'Для передачи в 1С нужен доступный оригинал счёта.',
        'onec_register_original_missing'=>'Для передачи в 1С нужен доступный оригинал реестра.',
        'onec_closing_original_missing'=>'Для передачи в 1С нужны оригиналы всех связанных актов и УПД.',
        'onec_package_changed'=>'Состав комплекта для 1С изменился. Проверьте перечень оригиналов.',
        'onec_package_current'=>'Ожидаем подтверждения актуального комплекта для передачи в 1С.',
        'onec_attachment_unconfirmed'=>'1С не подтвердила содержимое всех вложений. Проведение ждёт проверки.',
        'onec_original_bytes_changed'=>'Не удалось подтвердить содержимое оригинала в комплекте для 1С.',
        default=>null,
    };
    return ['state'=>$row['state'],'hasOnec'=>incoming_invoice_onec_has_remote($row),'diagnostic'=>$row['diagnostic'],
        'diagnosticMessage'=>$diagnostic]+$totals;
}
