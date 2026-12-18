<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceIncomingInvoiceOnec.php';

function incoming_invoice_onec_ref(string $identity,string $kind): string {
    $hash=hash('sha256','DLTK incoming 1C:'.$identity.':'.$kind);
    return substr($hash,0,8).'-'.substr($hash,8,4).'-5'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
}

/** Validate an entire export before the first mutating request. */
function incoming_invoice_onec_plan(array $snapshot,array $documents,string $identity,array $known): array {
    $invoice=$snapshot['invoice'];
    $basis=null;
    $byKind=[];
    foreach ($documents as $key=>$document) $byKind[$document['kind']][$key]=$document;
    foreach (['act','upd','vat'] as $kind) {
        if (count($byKind[$kind]??[])>1) throw new IncomingInvoiceOnecReview('ambiguous_closing_document');
    }
    $upd=array_values($byKind['upd']??[])[0]??null;
    $act=array_values($byKind['act']??[])[0]??null;
    $vat=array_values($byKind['vat']??[])[0]??null;
    if (!is_array($upd)) $upd=null;
    if (!is_array($act)) $act=null;
    if (!is_array($vat)) $vat=null;
    $amount=$invoice['amountMinor']??null;
    if (!is_int($amount) || $amount<=0 || ($invoice['currency']??null)!=='RUB') {
        throw new IncomingInvoiceOnecReview('invoice_amount_or_currency');
    }
    foreach (array_filter([$upd,$act,$vat]) as $document) {
        if (!is_string($document['number']??null) || trim($document['number'])==='' || incoming_invoice_onec_date($document['date']??null)===null
            || (isset($document['totalMinor']) && $document['totalMinor']!==$amount)
            || (isset($document['sellerInn']) && $document['sellerInn']!==$invoice['sellerInn'])
            || (isset($document['buyerInn']) && $document['buyerInn']!==$invoice['organizationInn'])) {
            throw new IncomingInvoiceOnecReview('closing_document_identity');
        }
    }
    if ($upd!==null && !in_array($upd['function']??null,['ДОП','СЧФДОП'],true)) {
        throw new IncomingInvoiceOnecReview('upd_function');
    }
    if (isset($known['basisKey'])) {
        $basis=$documents[$known['basisKey']]??null;
    } else {
        $basis=$upd??$act;
    }
    if ($basis===null) throw new IncomingInvoiceOnecReview('missing_closing_document');
    $basisKey=array_search($basis,$documents,true);
    $sellerInvoiceRef=incoming_invoice_onec_ref($identity,'supplier-invoice');
    $receiptRef=incoming_invoice_onec_ref($identity,'receipt');
    $taxDocument=($upd['function']??null)==='СЧФДОП' ? $upd : $vat;
    $operations=[
        'supplierInvoice'=>['ref'=>$sellerInvoiceRef,'document'=>$invoice,'parent'=>null],
        'receipt'=>['ref'=>$receiptRef,'document'=>$basis,'parent'=>'supplierInvoice'],
    ];
    if ($taxDocument!==null) $operations['vatInvoice']=['ref'=>incoming_invoice_onec_ref($identity,'vat-invoice'),
        'document'=>$taxDocument,'parent'=>'receipt'];
    $attachments=[];
    foreach ($documents as $key=>$document) {
        $attachments[$key]=['ref'=>incoming_invoice_onec_ref($identity,'attachment:'.$key),
            'document'=>$document,'owner'=>$document['kind']==='invoice' ? 'supplierInvoice' : 'receipt'];
    }
    return ['snapshot'=>$snapshot,'operations'=>$operations,'attachments'=>$attachments,'basisKey'=>$basisKey];
}

/** Run export steps using stable IDs; verify the persisted document and posting after all attempts. */
function incoming_invoice_onec_export(array $plan,array $refs,callable $transport,callable $checkpoint): array {
    $transport('verifyPlan',$plan);
    foreach ($plan['operations'] as $kind=>$operation) {
        $input=$operation+['kind'=>$kind,'snapshot'=>$plan['snapshot'],
            'parentRef'=>$refs[$operation['parent']??'']??null,'knownRef'=>$refs[$kind]??null];
        $document=$transport('find',$input);
        if ($document===null && $input['knownRef']===null) {
            $checkpoint($refs,true);
            $transport('create',$input);
            $document=$transport('find',$input);
        }
        $actualRef=onec_data_guid($document['ref']??null);
        if ($actualRef===null || ($input['knownRef']!==null && $actualRef!==$input['knownRef'])) {
            throw new RuntimeException('external_create_unconfirmed');
        }
        $refs[$kind]=$actualRef;
        if ($kind==='receipt') $refs['basisKey']=$plan['basisKey'];
        $checkpoint($refs,false);
        if (($document['posted']??false)!==true) {
            $checkpoint($refs,true);
            $input['knownRef']=$actualRef;
            $transport('post',$input);
            $document=$transport('find',$input);
            if (($document['posted']??false)!==true || ($document['ref']??null)!==$actualRef) {
                throw new RuntimeException('external_post_unconfirmed');
            }
        }
    }
    foreach ($plan['attachments'] as $key=>$attachment) {
        if (($refs['attachments'][$key]??null)===$attachment['ref']) continue;
        $checkpoint($refs,true);
        if ($transport('attach',$attachment+['ownerRef'=>$refs[$attachment['owner']]])!==$attachment['ref']) {
            throw new RuntimeException('external_attachment_unconfirmed');
        }
        $refs['attachments'][$key]=$attachment['ref'];
        $checkpoint($refs,false);
    }
    return $refs;
}

function incoming_invoice_onec_refresh_payment(array $row,array $refs,callable $transport): void {
    $invoiceRef=onec_data_guid($refs['supplierInvoice']??null);
    if ($invoiceRef===null) return;
    if (!incoming_invoice_onec_trip_payment_storage_ready()) throw new RuntimeException('trip_payment_migration_missing');
    $loaded=$transport('payments',['invoiceRef'=>$invoiceRef]);
    if (!is_array($loaded) || !array_is_list($loaded)) throw new RuntimeException('external_payments_unconfirmed');
    $payments=[];
    foreach ($loaded as $entry) {
        $ref=onec_data_guid($entry['ref']??null);
        $amount=$entry['amountMinor']??null;
        if ($ref===null || !is_int($amount) || $amount<=0 || ($entry['invoiceRef']??null)!==$invoiceRef || isset($payments[$ref])) {
            throw new IncomingInvoiceOnecReview('payment_reference');
        }
        $payments[$ref]=['amountMinor'=>$amount,'tripAmounts'=>$entry['tripAmounts']??[]];
    }
    $snapshot=json_decode($row['snapshot'],true,flags:JSON_THROW_ON_ERROR);
    $trips=incoming_invoice_onec_trip_allocation($snapshot['invoice'],$snapshot['lines'],$payments);
    $key=[$row['source'],$row['source_id']];
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $current=incoming_invoice_onec_row($key[0],$key[1],true);
        if ($current===null || $current['generation']!==$row['generation'] || $current['state']==='cancelled') {
            $db->rollBack();
            return;
        }
        foreach ($payments as $ref=>$payment) {
            wquery('INSERT INTO incoming_invoice_onec_payments (source,source_id,payment_ref,amount_minor)
                VALUES (?,?,?,?) AS new_payment ON DUPLICATE KEY UPDATE amount_minor=new_payment.amount_minor',
                [...$key,$ref,$payment['amountMinor']]);
        }
        if (!$payments) {
            wquery('DELETE FROM incoming_invoice_onec_payments WHERE source=? AND source_id=?',$key);
        } else {
            $slots=implode(',',array_fill(0,count($payments),'?'));
            wquery("DELETE FROM incoming_invoice_onec_payments WHERE source=? AND source_id=? AND payment_ref NOT IN ($slots)",
                [...$key,...array_keys($payments)]);
        }
        wquery('DELETE FROM incoming_invoice_onec_trip_payments WHERE source=? AND source_id=?',$key);
        foreach ($trips as $trip) {
            wquery('INSERT INTO incoming_invoice_onec_trip_payments (source,source_id,trip_id,amount_minor,paid_minor)
                VALUES (?,?,?,?,?)',[...$key,$trip['tripId'],$trip['amountMinor'],$trip['paidMinor']]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function incoming_invoice_onec_run(callable $transport,int $limit=15): array {
    $result=['exported'=>0,'payments'=>0,'review'=>0,'retry'=>0];
    if (!incoming_invoice_onec_storage_ready()) return $result;
    $limit=max(1,min(100,$limit));
    $due=wquery("SELECT source,source_id FROM incoming_invoice_onec_exports
        WHERE state IN ('queued','retry','exported') AND next_attempt<=NOW(6) ORDER BY next_attempt,source,source_id LIMIT $limit")->fetchAll();
    foreach ($due as $key) {
        $name=incoming_invoice_onec_lock_name($key['source'],$key['source_id']);
        if ((int)wquery('SELECT GET_LOCK(?,0)',[$name])->fetchColumn()!==1) continue;
        try {
            $row=incoming_invoice_onec_row($key['source'],$key['source_id'],true);
            if ($row===null || !in_array($row['state'],['queued','retry','exported'],true)) continue;
            incoming_invoice_onec_process_row($row,$transport,$result);
        } finally {
            wquery('SELECT RELEASE_LOCK(?)',[$name]);
        }
    }
    return $result;
}

function incoming_invoice_onec_process_row(array $row,callable $transport,array &$result): void {
    $key=[$row['source'],$row['source_id'],$row['generation']];
    $condition=' WHERE source=? AND source_id=? AND generation=? AND state IN (\'queued\',\'retry\',\'exported\')';
    $refs=json_decode($row['remote_refs'],true,flags:JSON_THROW_ON_ERROR);
    try {
        if ($row['state']!=='exported') {
            $snapshot=json_decode($row['snapshot'],true,flags:JSON_THROW_ON_ERROR);
            $documents=json_decode($row['documents'],true,flags:JSON_THROW_ON_ERROR);
            $identity=incoming_invoice_onec_identity($snapshot['invoice']);
            if ($identity===null) throw new IncomingInvoiceOnecReview('invoice_identity');
            $plan=incoming_invoice_onec_plan($snapshot,$documents,$identity,$refs);
            $refs=incoming_invoice_onec_export($plan,$refs,$transport,static function(array $newRefs,bool $attempted) use ($key,$condition): void {
                $current=incoming_invoice_onec_row($key[0],$key[1]);
                if ($current===null || (int)$current['generation']!==(int)$key[2]) throw new RuntimeException('invoice_generation_changed');
                wquery('UPDATE incoming_invoice_onec_exports SET remote_refs=?,external_attempted=(external_attempted OR ?)'.$condition,
                    [wjson($newRefs),(int)$attempted,...$key]);
            });
            wquery("UPDATE incoming_invoice_onec_exports SET state='exported',attempts=0,diagnostic=NULL".$condition,$key);
            $result['exported']++;
        }
        incoming_invoice_onec_refresh_payment($row,$refs,$transport);
        wquery('UPDATE incoming_invoice_onec_exports SET next_attempt=DATE_ADD(NOW(6),INTERVAL 5 MINUTE),diagnostic=NULL,attempts=0'
            .$condition,$key);
        $result['payments']++;
    } catch (IncomingInvoiceOnecReview $error) {
        wquery("UPDATE incoming_invoice_onec_exports SET diagnostic=?,next_attempt=DATE_ADD(NOW(6),INTERVAL 5 MINUTE),
            state=IF(state='exported','exported','review')".$condition,[$error->getMessage(),...$key]);
        $result['review']++;
    } catch (Throwable $error) {
        $delay=min(60,2 ** min(6,(int)$row['attempts']));
        wquery("UPDATE incoming_invoice_onec_exports SET state=IF(state='exported','exported','retry'),
            diagnostic='onec_request_unconfirmed',attempts=attempts+1,next_attempt=DATE_ADD(NOW(6),INTERVAL $delay MINUTE)".$condition,$key);
        $result['retry']++;
    }
}
