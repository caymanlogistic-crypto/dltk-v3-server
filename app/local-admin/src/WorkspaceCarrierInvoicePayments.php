<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecPages.php';

function workspace_carrier_payment_details(array $record): array {
    $payload=json_decode($record['payload'],true,512,JSON_THROW_ON_ERROR);
    $date=substr((string)$record['record_date'],0,10);
    $amount=workspace_carrier_register_minor($payload['СуммаДокумента']??null);
    $party=onec_data_party_reference($payload);
    $inn=$party ? wquery("SELECT payload->>'$.\"ИНН\"' FROM onec_data_records
        WHERE resource='counterparties' AND ref_key=? AND source_present=TRUE",[$party])->fetchColumn() : false;
    return ['key'=>$record['record_key'],'hash'=>$record['payload_hash'],'date'=>$date,'amount'=>$amount,
        'inn'=>$inn===false ? '' : (string)$inn,'organization'=>onec_data_guid($payload['Организация_Key']??null),
        'currency'=>onec_data_guid($payload['ВалютаДокумента_Key']??null),'number'=>workspace_string($payload['Number']??''),
        'purpose'=>workspace_string($payload['НазначениеПлатежа']??''),
        'confirmed'=>($payload['Posted']??null)===true && ($payload['DeletionMark']??null)===false];
}

function workspace_carrier_payment_same_party(array $payment,array $invoice,int $carrierId): bool {
    $inn=workspace_carrier_entry_details($carrierId)['B'];
    return $payment['organization']!==null && $payment['organization']===$invoice['organization_key']
        && $payment['currency']!==null && $payment['currency']===$invoice['currency_key']
        && preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn) && $inn===$payment['inn'];
}

function workspace_carrier_payment_reference(array $payment): ?string {
    if (!$payment['confirmed']) return null;
    $purpose=mb_strtolower(trim($payment['purpose']));
    if (!preg_match('/^оплата по сч[её]ту\s*№\s*([\p{L}\p{N}][\p{L}\p{N}\-\/]*)$/uD',$purpose,$match)) return null;
    return $match[1];
}

function workspace_carrier_payment_invoice_candidates(array $invoice,int $carrierId,?string $number): array {
    if ($number===null) return [];
    return array_map('intval',wquery("SELECT i.register_id FROM carrier_register_invoices i
        JOIN carrier_trip_registers r ON r.id=i.register_id
        WHERE r.carrier_id=? AND i.organization_key=? AND i.currency_key=?
        AND LOWER(i.invoice_number)=? AND r.status<>'cancelled'",
        [$carrierId,$invoice['organization_key'],$invoice['currency_key'],$number])->fetchAll(PDO::FETCH_COLUMN));
}

function workspace_carrier_payment_remaining(int $id,int $total): int {
    return $total-(int)wquery("SELECT COALESCE(SUM(a.amount_minor),0) FROM carrier_invoice_allocations a
        JOIN onec_data_records p ON p.resource='debits' AND p.record_key=a.payment_key AND p.payload_hash=a.payment_hash
        AND p.source_present=TRUE WHERE a.register_id=?",[$id])
        ->fetchColumn();
}

function workspace_carrier_payment_rows(int $id): array {
    workspace_role_matrix_require('trip.carrier-invoice-payments');
    $register=workspace_carrier_register_read($id);
    $invoice=workspace_carrier_invoice_info($id);
    if ($register['status']!=='posted' || !$invoice) {
        return ['paid'=>0,'remaining'=>$invoice ? (int)$invoice['total_minor'] : null,'linked'=>[],'suggestions'=>[],
            'canAllocate'=>false,'configured'=>false];
    }
    $linked=[];
    $paid=0;
    foreach (wquery("SELECT a.*,p.payload,p.payload_hash,p.record_date,p.source_present,p.record_key,
        (SELECT COALESCE(SUM(part.amount_minor),0) FROM carrier_invoice_allocations part
        WHERE part.payment_key=p.record_key AND part.payment_hash=p.payload_hash) AS allocated
        FROM carrier_invoice_allocations a LEFT JOIN onec_data_records p ON p.resource='debits' AND p.record_key=a.payment_key
        WHERE a.register_id=? ORDER BY p.record_date,a.payment_key",[$id]) as $record) {
        $valid=$record['source_present'] && $record['payment_hash']===$record['payload_hash'];
        $payment=$record['payload'] ? workspace_carrier_payment_details($record) : [];
        $linked[]=['number'=>$payment['number']??null,'date'=>$payment['date']??null,'purpose'=>$payment['purpose']??null,
            'paymentAmount'=>$payment['amount']??null,'amount'=>(int)$record['amount_minor'],
            'unallocated'=>$valid && $payment['amount'] ? $payment['amount']-(int)$record['allocated'] : null,'needsReview'=>!$valid];
        if ($valid) $paid+=(int)$record['amount_minor'];
    }
    $suggestions=[];
    $configured=!empty($invoice['organization_key']) && !empty($invoice['currency_key'])
        && (bool)wquery("SELECT 1 FROM onec_sync_scope WHERE id=1")->fetchColumn();
    if ($configured && $paid<(int)$invoice['total_minor']) {
        foreach (wquery("SELECT p.*,CAST(COALESCE((SELECT SUM(a.amount_minor) FROM carrier_invoice_allocations a
            WHERE a.payment_key=p.record_key AND a.payment_hash=p.payload_hash),0) AS SIGNED) AS allocated,
            EXISTS(SELECT 1 FROM carrier_invoice_allocations a WHERE a.payment_key=p.record_key) AS hasHistory
            FROM onec_data_records p
            JOIN onec_sync_scope s ON s.id=1 AND p.record_date>=CAST(s.document_start AS CHAR)
            WHERE p.resource='debits' AND p.source_present=TRUE
            AND p.payload->>'$.\"Организация_Key\"'=? AND p.payload->>'$.\"ВалютаДокумента_Key\"'=?
            ORDER BY p.record_date DESC,p.record_key",[$invoice['organization_key'],$invoice['currency_key']]) as $record) {
            $payment=workspace_carrier_payment_details($record);
            if (!workspace_carrier_payment_same_party($payment,$invoice,(int)$register['carrier_id'])
                || $payment['amount']<=(int)$record['allocated']) continue;
            $matches=workspace_carrier_payment_invoice_candidates($invoice,(int)$register['carrier_id'],
                workspace_carrier_payment_reference($payment));
            $assigned=[];
            if ((int)$record['allocated']>0) {
                foreach (wquery('SELECT register_id FROM carrier_invoice_allocations WHERE payment_key=? AND payment_hash=?',
                    [$record['record_key'],$record['payload_hash']])->fetchAll(PDO::FETCH_COLUMN) as $linkedId) {
                    try {
                        workspace_carrier_register_read((int)$linkedId);
                        $assigned[]=(int)$linkedId;
                    } catch (ApiError $error) {
                        if ($error->publicCode!=='not_found') throw $error;
                    }
                }
            }
            $suggestions[]=$payment+['available'=>$payment['amount']-(int)$record['allocated'],'matchesInvoice'=>in_array($id,$matches,true),
                'assignedInvoices'=>$assigned,'canAuto'=>$matches===[$id] && !$record['hasHistory']
                    && $payment['amount']<=(int)$invoice['total_minor']-$paid];
            if (count($suggestions)>=200) break;
        }
    }
    return ['paid'=>$paid,'remaining'=>(int)$invoice['total_minor']-$paid,'linked'=>$linked,'suggestions'=>$suggestions,
        'canAllocate'=>workspace_role_matrix_can('trip.carrier-invoice-allocate'),'configured'=>$configured];
}

function workspace_carrier_payment_allocate(array $body,bool $automatic=false): array {
    workspace_role_matrix_require('trip.carrier-invoice-payments');
    workspace_role_matrix_require('trip.carrier-invoice-allocate');
    $key=$body['payment']??null;
    $hash=$body['hash']??null;
    $parts=$body['allocations']??null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D',$key) || !is_string($hash)
        || !preg_match('/^[a-f0-9]{64}$/D',$hash) || !is_array($parts) || !array_is_list($parts) || !$parts || count($parts)>100
        || ($automatic && count($parts)!==1)) throw new ApiError('payment','Укажите платёж и счета для распределения.');
    $amounts=[];
    foreach ($parts as $part) {
        $id=$part['id']??null;
        $amount=workspace_carrier_register_minor($part['amount']??null);
        if (!is_int($id) || $id<=0 || isset($amounts[$id]) || !$amount) {
            throw new ApiError('payment','Укажите положительную сумму по каждому выбранному счёту.');
        }
        $amounts[$id]=$amount;
    }
    ksort($amounts,SORT_NUMERIC);
    $viewId=filter_var($body['viewId']??array_key_first($amounts),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$viewId) throw new ApiError('payment','Укажите счёт, из которого открыта оплата.');
    return workspace_transaction(static function() use ($key,$hash,$amounts,$automatic,$viewId): array {
        workspace_carrier_register_read($viewId);
        $record=wquery("SELECT p.* FROM onec_data_records p JOIN onec_sync_scope s
            ON s.id=1 AND p.record_date>=CAST(s.document_start AS CHAR)
            WHERE p.resource='debits' AND p.record_key=? AND p.source_present=TRUE FOR UPDATE",[$key])->fetch();
        if (!$record || !hash_equals($record['payload_hash'],$hash)) {
            throw new ApiError('payment_changed','Списание в 1С изменилось. Обновите список платежей.',409);
        }
        $payment=workspace_carrier_payment_details($record);
        if (!$payment['confirmed'] || !$payment['amount']) {
            throw new ApiError('payment_pending','В 1С требуется подтверждённое списание.',409);
        }
        $previous=array_column(wquery('SELECT register_id,amount_minor,payment_hash FROM carrier_invoice_allocations
            WHERE payment_key=? FOR UPDATE',[$key])->fetchAll(),null,'register_id');
        $confirmed=array_filter($previous,static fn(array $line): bool=>$line['payment_hash']===$hash);
        $added=0;
        foreach ($amounts as $id=>$amount) {
            $register=workspace_carrier_register_read($id,true);
            $invoice=workspace_carrier_invoice_info($id);
            if ($register['status']!=='posted' || !$invoice
                || !workspace_carrier_payment_same_party($payment,$invoice,(int)$register['carrier_id'])) {
                throw new ApiError('payment_invoice_conflict','Проверьте счёт, плательщика, перевозчика и валюту.',409);
            }
            if (isset($confirmed[$id])) {
                if ((int)$confirmed[$id]['amount_minor']===$amount) continue;
                throw new ApiError('payment_allocated','Распределение этого платежа уже сохранено.',409);
            }
            if ($automatic) {
                $candidates=workspace_carrier_payment_invoice_candidates($invoice,(int)$register['carrier_id'],
                    workspace_carrier_payment_reference($payment));
                if ($candidates!==[$id] || $previous || $amount!==$payment['amount']) {
                    throw new ApiError('payment_ambiguous','Платёж требует ручного распределения.',409);
                }
            }
            $remaining=workspace_carrier_payment_remaining($id,(int)$invoice['total_minor']);
            if ($amount>$remaining) {
                $number=$invoice['invoice_number'];
                $formatted=number_format($remaining/100,2,',',' ');
                throw new ApiError('payment_balance',
                    "Сумма превышает остаток по счёту №$number. Доступно $formatted ₽.",409,
                    ['invoiceId'=>$id,'invoiceNumber'=>$number,'remainingMinor'=>$remaining]);
            }
            $added+=$amount;
            if (isset($previous[$id])) {
                wquery('UPDATE carrier_invoice_allocations SET amount_minor=?,payment_hash=?,allocated_by=?,allocated_at=UTC_TIMESTAMP(6)
                    WHERE payment_key=? AND register_id=?',[$amount,$hash,workspace_current_user()['id'],$key,$id]);
            } else {
                wquery('INSERT INTO carrier_invoice_allocations(payment_key,register_id,amount_minor,payment_hash,allocated_by)
                    VALUES(?,?,?,?,?)',[$key,$id,$amount,$hash,workspace_current_user()['id']]);
            }
            workspace_carrier_register_audit(workspace_table('vyvoz'),$id,
                isset($previous[$id]) ? 'Платёж перепроверен' : 'Платёж распределён',
                ['payment'=>$key,'revision'=>$hash,'amount'=>$amount,'previous'=>$previous[$id]??null]);
        }
        if ($added+array_sum(array_column($confirmed,'amount_minor'))>$payment['amount']) {
            throw new ApiError('payment_balance','Сумма распределения превышает списание в 1С.',409);
        }
        return workspace_carrier_payment_rows($viewId);
    },true);
}
