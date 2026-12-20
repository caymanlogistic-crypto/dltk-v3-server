<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceIncomingInvoiceOnec.php';

function incoming_invoice_onec_ref(string $identity,string $kind): string {
    $hash=hash('sha256','DLTK incoming 1C:'.$identity.':'.$kind);
    return substr($hash,0,8).'-'.substr($hash,8,4).'-5'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
}

function incoming_invoice_onec_require_complete_package(mixed $package,array $documents): void {
    if (!is_array($package) || !is_bool($package['registerRequired']??null)
        || !is_array($package['requiredAttachments']??null) || !array_is_list($package['requiredAttachments'])) {
        throw new IncomingInvoiceOnecReview('onec_package_manifest_missing');
    }
    $expected=[];
    foreach ($package['requiredAttachments'] as $attachment) {
        $kind=$attachment['kind']??null;
        $identity=$attachment['identity']??null;
        if (!in_array($kind,['invoice','act','upd','register','vat'],true)
            || !is_string($identity) || trim($identity)==='') {
            throw new IncomingInvoiceOnecReview('onec_package_manifest_missing');
        }
        $key=incoming_invoice_onec_document_key($kind,$identity);
        if (isset($expected[$key])) throw new IncomingInvoiceOnecReview('onec_package_manifest_missing');
        $expected[$key]=$kind;
    }
    $counts=array_count_values($expected);
    if (($counts['invoice']??0)===0) throw new IncomingInvoiceOnecIncompletePackage('onec_invoice_original_missing');
    if (($counts['invoice']??0)!==1 || ($counts['register']??0)>1) throw new IncomingInvoiceOnecReview('onec_package_changed');
    if (!isset($counts['act']) && !isset($counts['upd'])) throw new IncomingInvoiceOnecIncompletePackage('onec_closing_original_missing');
    if ($package['registerRequired'] && !isset($counts['register'])) {
        throw new IncomingInvoiceOnecIncompletePackage('onec_register_original_missing');
    }
    foreach ($expected as $key=>$kind) {
        $document=$documents[$key]??null;
        if (!is_array($document) || ($document['kind']??null)!==$kind || !is_array($document['locator']??null)
            || !is_string($document['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$document['sha256'])) {
            throw new IncomingInvoiceOnecIncompletePackage(incoming_invoice_onec_missing_original($kind));
        }
        if (!empty($document['conflictingOriginal'])) throw new IncomingInvoiceOnecReview('onec_package_changed');
    }
    if (array_diff_key($documents,$expected)) throw new IncomingInvoiceOnecReview('onec_package_changed');
}

/** Validate an entire export before the first mutating request. */
function incoming_invoice_onec_plan(array $snapshot,array $documents,string $identity,array $known): array {
    incoming_invoice_onec_require_complete_package($snapshot['package']??null,$documents);
    $invoice=$snapshot['invoice'];
    $basis=null;
    $byKind=[];
    foreach ($documents as $key=>$document) $byKind[$document['kind']][$key]=$document;
    $original=array_values($byKind['invoice'])[0];
    if (($original['number']??null)!==($invoice['number']??null) || ($original['date']??null)!==($invoice['date']??null)) {
        throw new IncomingInvoiceOnecReview('onec_package_changed');
    }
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
    return ['snapshot'=>$snapshot,'operations'=>$operations,'attachments'=>$attachments,'basisKey'=>$basisKey,
        'packageKey'=>incoming_invoice_onec_completion_key($snapshot['package'],$documents)];
}

/** Run export steps using stable IDs; verify the persisted document and posting after all attempts. */
function incoming_invoice_onec_export(array $plan,array $refs,callable $transport,callable $checkpoint): array {
    $transport('verifyPlan',$plan);

    $pending=[];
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
        if ($actualRef===null || ($input['knownRef']!==null && $actualRef!==$input['knownRef'])
            || !is_bool($document['posted']??null)) {
            throw new RuntimeException('external_create_unconfirmed');
        }
        $refs[$kind]=$actualRef;
        if ($kind==='receipt') $refs['basisKey']=$plan['basisKey'];
        $checkpoint($refs,false);
        if (!$document['posted']) {
            $input['knownRef']=$actualRef;
            $pending[]=$input;
        }
    }

    // Recheck stored attachments on retry as well: a remote file may have been changed or removed.
    foreach ($plan['attachments'] as $key=>$attachment) {
        $checkpoint($refs,true);
        if ($transport('attach',$attachment+['ownerRef'=>$refs[$attachment['owner']]])!==$attachment['ref']) {
            throw new IncomingInvoiceOnecIncompletePackage('onec_attachment_unconfirmed');
        }
        $refs['attachments'][$key]=$attachment['ref'];
        $checkpoint($refs,false);
    }

    foreach ($pending as $input) {
        $checkpoint($refs,true);
        $transport('post',$input);
        $document=$transport('find',$input);
        if (($document['posted']??false)!==true || ($document['ref']??null)!==$input['knownRef']) {
            throw new RuntimeException('external_post_unconfirmed');
        }
    }
    if ($plan['packageKey']!==null) $refs['completion']=$plan['packageKey'];
    else unset($refs['completion']);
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

function incoming_invoice_onec_due(int $limit,?array $only=null): array {
    $states="state IN ('queued','retry','exported')";
    if ($only!==null) {
        return wquery("SELECT source,source_id FROM incoming_invoice_onec_exports WHERE $states AND source=? AND source_id=?",
            incoming_invoice_onec_key($only['source'],$only['sourceId']))->fetchAll();
    }
    $limit=max(1,min(100,$limit));
    return wquery("SELECT source,source_id FROM incoming_invoice_onec_exports
        WHERE $states AND next_attempt<=NOW(6) ORDER BY next_attempt,source,source_id LIMIT $limit")->fetchAll();
}

function incoming_invoice_onec_run(callable $transport,int $limit=15,?callable $packageReady=null,?array $only=null): array {
    $packageReady??=static fn(string $source,string $id,array $manifest): bool=>
        function_exists('diadoc_incoming_invoice_onec_package_ready') && diadoc_incoming_invoice_onec_package_ready($source,$id,$manifest);
    $result=['exported'=>0,'payments'=>0,'review'=>0,'retry'=>0];
    if (!incoming_invoice_onec_storage_ready()) return $result;
    foreach (incoming_invoice_onec_due($limit,$only) as $key) {
        $name=incoming_invoice_onec_lock_name($key['source'],$key['source_id']);
        if ((int)wquery('SELECT GET_LOCK(?,0)',[$name])->fetchColumn()!==1) continue;
        try {
            $row=incoming_invoice_onec_row($key['source'],$key['source_id'],true);
            if ($row===null || !in_array($row['state'],['queued','retry','exported'],true)) continue;
            incoming_invoice_onec_process_row($row,$transport,$result,$packageReady);
        } finally {
            wquery('SELECT RELEASE_LOCK(?)',[$name]);
        }
    }
    return $result;
}

function incoming_invoice_onec_process_row(array $row,callable $transport,array &$result,callable $packageReady): void {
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
            $guard=static function() use ($key,$packageReady,$snapshot): void {
                if (!$packageReady($key[0],$key[1],$snapshot['package'])) {
                    throw new IncomingInvoiceOnecIncompletePackage('onec_package_current');
                }
            };
            $guard();
            $refs=incoming_invoice_onec_export($plan,$refs,$transport,static function(array $newRefs,bool $attempted) use ($key,$condition,$guard): void {
                if ($attempted) $guard();
                $current=incoming_invoice_onec_row($key[0],$key[1]);
                if ($current===null || (int)$current['generation']!==(int)$key[2]) throw new RuntimeException('invoice_generation_changed');
                wquery('UPDATE incoming_invoice_onec_exports SET remote_refs=?,external_attempted=(external_attempted OR ?)'.$condition,
                    [wjson($newRefs),(int)$attempted,...$key]);
            });
            $guard();
            wquery("UPDATE incoming_invoice_onec_exports SET remote_refs=?,state='exported',attempts=0,diagnostic=NULL".$condition,
                [wjson($refs),...$key]);
            $result['exported']++;
        }
        incoming_invoice_onec_refresh_payment($row,$refs,$transport);
        wquery('UPDATE incoming_invoice_onec_exports SET next_attempt=DATE_ADD(NOW(6),INTERVAL 5 MINUTE),diagnostic=NULL,attempts=0'
            .$condition,$key);
        $result['payments']++;
    } catch (IncomingInvoiceOnecIncompletePackage $error) {
        wquery("UPDATE incoming_invoice_onec_exports SET state='retry',diagnostic=?,attempts=attempts+1,
            next_attempt=DATE_ADD(NOW(6),INTERVAL 5 MINUTE)".$condition,[$error->getMessage(),...$key]);
        $result['retry']++;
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
