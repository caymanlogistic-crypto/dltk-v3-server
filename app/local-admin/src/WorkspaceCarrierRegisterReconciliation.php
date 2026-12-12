<?php
declare(strict_types=1);

function workspace_carrier_register_container(mixed $value): string {
    if (!is_string($value)) return '';
    $value=strtr(mb_strtoupper(trim($value)),['А'=>'A','В'=>'B','Е'=>'E','К'=>'K','М'=>'M','Н'=>'H',
        'О'=>'O','Р'=>'P','С'=>'C','Т'=>'T','У'=>'Y','Х'=>'X']);
    return preg_replace('/[\s\p{Pd}]+/u','',$value)??'';
}

function workspace_carrier_register_comparison(array $snapshot,array $input,string $number,bool $standalone=false): array {
    $invoice=trim(is_string($input['invoice']??null) ? $input['invoice'] : '');
    $date=workspace_carrier_register_date($input['invoiceDate']??null);
    $total=workspace_carrier_register_minor($input['total']??null);
    $lines=$input['lines']??null;
    if ($invoice==='' || mb_strlen($invoice)>160 || preg_match('/[\x00-\x1f]/u',$invoice) || !$date || $total===null
        || !is_array($lines) || !array_is_list($lines) || !$lines || count($lines)>500) {
        throw new ApiError('invoice','Укажите номер, дату, итог счёта и строки полученного реестра.');
    }
    $suppliedNumber=trim(is_string($input['registerNumber']??null) ? $input['registerNumber'] : '');
    $numberMatches=mb_strtoupper($suppliedNumber)===mb_strtoupper($number);
    $findByOrdinal=$numberMatches && in_array('number',array_column($snapshot['columns'],'field'),true);
    $result=workspace_carrier_register_compare_rows($snapshot['trips'],$lines,$standalone,$findByOrdinal);
    $numberConflict=$suppliedNumber!=='' && !$numberMatches;
    $complete=!$numberConflict && $total===$result['rowsTotal']
        && !array_filter($result['lines'],static fn(array $line): bool=>!in_array($line['state'],['matched','amount'],true));
    $matched=$complete && $total===$result['expectedTotal']
        && !array_filter($result['lines'],static fn(array $line): bool=>$line['state']!=='matched');
    return ['invoice'=>$invoice,'invoiceDate'=>$date,'registerNumber'=>$suppliedNumber,'total'=>$total,
        'numberConflict'=>$numberConflict,'matched'=>$matched,'complete'=>$complete]+$result;
}

function workspace_carrier_register_compare_rows(array $trips,array $lines,bool $standalone,bool $findByOrdinal=false): array {
    $tripsById=array_column($trips,null,'id');
    $matches=$seen=[];
    $actualTotal=0;
    foreach ($lines as $offset=>$line) {
        if (!is_array($line)) throw new ApiError('invoice_rows','Проверьте строки полученного реестра.');
        $containerLabel=is_string($line['container']??null) ? mb_substr($line['container'],0,80) : '';
        $container=workspace_carrier_register_container($containerLabel);
        $tripDate=workspace_carrier_register_date($line['date']??null);
        $rate=workspace_carrier_register_minor($line['rate']??null);
        $idle=workspace_carrier_register_minor($line['idle']??null);
        $rowNo=filter_var($line['ordinal']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $choice=filter_var($line['choice']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($rate!==null) $actualTotal+=$rate;
        if ($idle!==null) $actualTotal+=$idle;
        $matches[$offset]=['recordId'=>null,'ordinal'=>$rowNo ?: null,'container'=>$containerLabel,
            'date'=>$tripDate,'rate'=>$rate,'idle'=>$idle,'expectedRate'=>null,'expectedIdle'=>null,'state'=>'invalid',
            'choice'=>$choice ?: null,'candidates'=>[]];
        if (!$choice && !$tripDate && $container!=='') {
            $matches[$offset]['candidates']=array_column(array_filter($trips,static fn(array $trip): bool=>
                workspace_carrier_register_container($trip['values']['H']??null)===$container),'id');
        }
        if (!$choice && ($container==='' || !$tripDate)) continue;
        if ($choice) {
            $candidate=$tripsById[$choice]??null;
            $candidates=$candidate ? [$candidate] : [];
        } else {
            $window=(new DateTimeImmutable($tripDate))->modify('-14 days')->format('Y-m-d');
            $end=(new DateTimeImmutable($tripDate))->modify('+14 days')->format('Y-m-d');
            $candidates=array_values(array_filter($trips,static fn(array $trip): bool=>
                $trip['date']>=$window && $trip['date']<=$end
                && workspace_carrier_register_container((string)($trip['values']['H']??''))===$container));
            if ($findByOrdinal && $rowNo && count($candidates)>1) {
                $ordinalId=$trips[$rowNo-1]['id']??null;
                $candidates=array_values(array_filter($candidates,static fn(array $trip): bool=>$trip['id']===$ordinalId));
            }
        }
        $matches[$offset]['candidates']=array_column($candidates,'id');
        if (count($candidates)!==1) {
            $matches[$offset]['state']=$candidates ? 'ambiguous' : 'missing';
            continue;
        }
        $trip=$candidates[0];
        $id=$trip['id'];
        $expectedIdle=$trip['idle']+$trip['overweight'];
        if ($idle===null && ($line['idle']??'')==='' && $expectedIdle===0) $idle=0;
        $matches[$offset]=array_replace($matches[$offset],['recordId'=>$id,'expectedRate'=>$trip['rate'],'expectedIdle'=>$expectedIdle,
            'idle'=>$idle,'state'=>$rate===null || $idle===null ? 'invalid' :
                ($trip['rate']===$rate && $expectedIdle===$idle ? 'matched' : 'amount')]);
        $seen[$id][]=$offset;
    }
    foreach ($seen as $offsets) {
        if (count($offsets)>1) foreach ($offsets as $offset) $matches[$offset]['state']='duplicate';
    }
    foreach ($trips as $trip) if (!$standalone && !isset($seen[$trip['id']])) {
        $matches[]=['recordId'=>$trip['id'],'ordinal'=>null,'container'=>$trip['values']['H']??'','date'=>$trip['date'],
            'rate'=>null,'idle'=>null,'expectedRate'=>$trip['rate'],'expectedIdle'=>$trip['idle']+$trip['overweight'],'state'=>'absent'];
    }
    $expectedTrips=$standalone ? array_intersect_key($tripsById,$seen) : $trips;
    $expectedTotal=array_sum(array_map(static fn(array $trip): int=>$trip['rate']+$trip['idle']+$trip['overweight'],$expectedTrips));
    return ['expectedTotal'=>$expectedTotal,'rowsTotal'=>$actualTotal,'lines'=>$matches];
}

function workspace_carrier_register_compare(array $table,array $body): array {
    return workspace_transaction(static function() use ($table,$body): array {
        $register=workspace_carrier_register_current($body);
        if (workspace_carrier_invoices_view()) workspace_carrier_invoice_require_review($table,$register);
        $id=(int)$register['id'];
        $snapshot=json_decode($register['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $standalone=workspace_carrier_invoices_view() && workspace_carrier_invoice_intake($id);
        $snapshotSource=workspace_carrier_invoices_view() && ($body['source']??null)==='snapshot';
        $fileId=$snapshotSource ? 0 : (int)($body['fileId']??0);
        $file=$fileId ? wquery('SELECT mime,extracted FROM carrier_trip_register_files WHERE register_id=? AND id=?',[$id,$fileId])->fetch() : false;
        if ($snapshotSource) {
            if ($standalone || !$register['sent_at']) {
                throw new ApiError('missing_document','Для этого счёта приложите оригинал с разбивкой по рейсам.');
            }
            $header=workspace_carrier_invoice_header($body);
            $total=array_sum(array_map(static fn(array $trip): int=>$trip['rate']+$trip['idle']+$trip['overweight'],$snapshot['trips']));
            if ($header['total']!==$total) {
                throw new ApiError('invoice_breakdown_required','Итог отличается от отправленного реестра. Загрузите разбивку по рейсам.',409);
            }
            $body['registerNumber']=workspace_carrier_register_number($id);
            $body['lines']=array_map(static fn(array $trip): array=>['choice'=>$trip['id'],'container'=>$trip['values']['H'],
                'date'=>$trip['date'],'rate'=>workspace_trip_amount_label($trip['rate']),
                'idle'=>workspace_trip_amount_label($trip['idle']+$trip['overweight'])],$snapshot['trips']);
        } elseif (!$file || $file['mime']==='application/octet-stream') {
            throw new ApiError('missing_document','Прикрепите оригиналы и выберите файл, по которому сверяете строки.');
        }
        if ($standalone) $snapshot=workspace_carrier_invoice_candidate_snapshot($table,$register,$body,$snapshot);
        $calculated=$snapshot;
        $revisions=[];
        $tripValues=[];
        if (workspace_carrier_invoices_view()) [$calculated,$revisions,$tripValues]=workspace_carrier_invoice_review_rates($table,$snapshot);
        $review=workspace_carrier_register_comparison($calculated,$body,$standalone ? '' : workspace_carrier_register_number($id),$standalone);
        if (workspace_carrier_invoices_view()) {
            workspace_carrier_invoice_bind($table,$register,$review);
            $review['tripRevisions']=$revisions;
            if (!$standalone) {
                $review['registerTotal']=array_sum(array_map(static fn(array $trip): int=>
                    $trip['rate']+$trip['idle']+$trip['overweight'],$snapshot['trips']));
                $sentTrips=array_column($snapshot['trips'],null,'id');
                $review['registerConflict']=$review['total']!==$review['registerTotal'];
                foreach ($review['lines'] as &$line) {
                    $sent=$sentTrips[$line['recordId']]??null;
                    if ($sent && $line['rate']!==null && $line['idle']!==null && ($sent['rate']!==$line['rate']
                        || $sent['idle']+$sent['overweight']!==$line['idle'])) {
                        $line['sentRate']=$sent['rate'];
                        $line['sentIdle']=$sent['idle']+$sent['overweight'];
                        $review['registerConflict']=true;
                    }
                }
                unset($line);
                if ($review['registerConflict']) $review['matched']=false;
            }
            $review['margins']=workspace_carrier_invoice_review_margins($review['lines'],$tripValues);
        }
        $review['source']=$snapshotSource ? 'snapshot' : 'document';
        $review['fileId']=$snapshotSource ? null : $fileId;
        $review['scanReviewed']=($body['scanReviewed']??false)===true;
        $extracted=$file && $file['extracted'] ? json_decode($file['extracted'],true,512,JSON_THROW_ON_ERROR) : [];
        $review['needsScanReview']=($file && (str_starts_with($file['mime'],'image/') || ($extracted['method']??null)==='ocr'))
            && !$review['scanReviewed'];
        if ($review['needsScanReview']) $review['matched']=$review['complete']=false;
        $status=$review['matched'] ? 'matched' : 'mismatch';
        wquery('UPDATE carrier_trip_registers SET status=?,review=?,snapshot=?,revision=revision+1 WHERE id=?',
            [$status,wjson($review),wjson($snapshot),$id]);
        workspace_carrier_register_audit($table,$id,$review['matched'] ? 'Сверено' : 'Есть расхождения',
            ['invoice'=>$review['invoice'],'fileId'=>$fileId,'total'=>$review['total']]);
        return workspace_carrier_register_details($table,$id);
    },true);
}

function workspace_carrier_register_post_trip(array $table,array $record,array $line,array $review,int $registerId,string $group): void {
    $row=(int)$record['row_num'];
    $state=workspace_trip_invoice_state($table,$row,$group,$record,false);
    $prior=$state['sides']['provider'];
    $amount=$group==='transport' ? $line['rate'] : $line['idle'];
    if (!$prior['canEditNumber'] || !$prior['canEditAmount']) throw new ApiError('forbidden','У логиста нет права записать этот счёт.',403);
    if (($prior['number']!==null && $prior['number']!==$review['invoice'])
        || ($prior['amountMinor']!==null && $prior['amountMinor']!==$amount)
        || $prior['amountText']!==null) {
        throw new ApiError('invoice_exists','У рейса №'.$row.' уже записан другой счёт. Проверьте взаиморасчёты.',409);
    }
    workspace_trip_invoices_save(['row'=>$row,'group'=>$group,'version'=>$state['version'],
        'requestId'=>'register-'.$registerId.'-'.$record['id'].'-'.$group,
        'sides'=>['provider'=>['number'=>$review['invoice'],'amount'=>workspace_trip_amount_label($amount)]]]);
}

function workspace_carrier_register_post(array $table,array $body,bool $adjust=false): array {
    workspace_role_matrix_require('trip.invoices');
    if ($adjust && (!workspace_carrier_invoices_view() || !workspace_carrier_invoice_can_adjust())) {
        throw new ApiError('forbidden','Корректировку принимает старший логист.',403);
    }
    $reason=$adjust && is_string($body['reason']??null) ? trim($body['reason']) : '';
    if ($adjust && ($reason==='' || mb_strlen($reason)>1000)) throw new ApiError('adjustment_reason','Укажите причину корректировки.');
    $undoRequest=$_SERVER['DLTK_UNDO_REQUEST']??false;
    $_SERVER['DLTK_UNDO_REQUEST']=true;
    try {
        return workspace_transaction(static function() use ($table,$body,$adjust,$reason): array {
            $id=(int)($body['id']??0);
            $locked=workspace_carrier_register_read($id,true);
            if (workspace_carrier_invoices_view() && !$adjust) workspace_carrier_invoice_require_review($table,$locked);
            if ($locked['status']==='posted') {
                $saved=wquery('SELECT reason FROM carrier_invoice_adjustments WHERE register_id=?',[$id])->fetchColumn();
                if (($saved!==false)!==$adjust || ($adjust && $saved!==$reason)) {
                    throw new ApiError('closed_register','Счёт уже принят.',409);
                }
                return workspace_carrier_register_details($table,$id);
            }
            $register=workspace_carrier_register_current($body);
            $review=$register['review'] ? json_decode($register['review'],true,512,JSON_THROW_ON_ERROR) : [];
            if ($adjust ? ($register['status']!=='mismatch' || empty($review['complete'])) : $register['status']!=='matched') {
                throw new ApiError('reconciliation_pending','Сначала завершите сверку всех строк счёта.',409);
            }
            $snapshot=json_decode($register['snapshot'],true,512,JSON_THROW_ON_ERROR);
            $invoice=workspace_carrier_invoices_view() ? workspace_carrier_invoice_info($id) : [];
            if (workspace_carrier_invoices_view() && !$invoice) {
                throw new ApiError('reconciliation_pending','Сверьте счёт повторно, чтобы зарегистрировать его реквизиты.',409);
            }
            $carrier=workspace_carrier_register_carrier($table,(int)$register['carrier_id']);
            $legacyKey=hash('sha256',wjson([(int)$register['carrier_id'],$review['invoiceDate'],mb_strtolower($review['invoice'])]));
            $invoiceKey=$invoice['identity_hash']??$legacyKey;
            if ($invoice && wquery('SELECT 1 FROM carrier_trip_registers r LEFT JOIN carrier_register_invoices i ON i.register_id=r.id
                WHERE r.invoice_key=? AND r.id<>? AND i.register_id IS NULL',[$legacyKey,$id])->fetchColumn()) {
                throw new ApiError('duplicate_invoice','По прежней разноске с этими реквизитами не определено юрлицо. Проверьте прежний счёт.',409);
            }
            try {
                wquery('UPDATE carrier_trip_registers SET invoice_key=? WHERE id=?',[$invoiceKey,$id]);
            } catch (PDOException $error) {
                if (($error->errorInfo[1]??null)===1062) throw new ApiError('duplicate_invoice','Этот счёт уже разнесён по другому реестру.',409);
                throw $error;
            }
            $matchById=array_column($review['lines'],null,'recordId');
            $trips=array_column($snapshot['trips'],null,'id');
            $standalone=workspace_carrier_invoices_view() && workspace_carrier_invoice_intake($id);
            if ($standalone) $trips=array_intersect_key($trips,$matchById);
            ksort($trips,SORT_NUMERIC);
            $rates=[];
            foreach ($trips as $recordId=>$trip) {
                $record=wquery('SELECT r.* FROM records r WHERE r.table_id=? AND r.id=? AND r.archived=FALSE AND '.
                    workspace_archive_row_visible().' FOR UPDATE',[$table['id'],$recordId])->fetch();
                if (!$record) throw new ApiError('trip_changed','Рейс из реестра перемещён в архив или удалён.',409);
                $raw=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
                $link=vitrine_catalog_links($table)['S'];
                $carrierId=workspace_trip_transport_saved_carrier($link,$recordId,vitrine_trip_people_catalog_names($link['id']),
                    workspace_string($raw['S']??''));
                if ($carrierId!==$carrier['id'] || (!workspace_carrier_invoices_view() && !workspace_carrier_register_trip_scope($raw,$carrier))
                    || workspace_carrier_register_container((string)($raw['H']??''))!==workspace_carrier_register_container($trip['values']['H'])) {
                    throw new ApiError('trip_changed','У рейса №'.$record['row_num'].' изменились данные. Сверьте счёт повторно.',409);
                }
                if (workspace_carrier_invoices_view()
                    && !hash_equals($review['tripRevisions'][$recordId]??'',workspace_table_row_token($record))) {
                    throw new ApiError('trip_changed','Рейс №'.$record['row_num'].' изменился. Сверьте счёт повторно.',409);
                }
                $line=$matchById[$recordId];
                if ($standalone) {
                    if (wquery('SELECT 1 FROM carrier_trip_register_trips WHERE record_id=? FOR UPDATE',[$recordId])->fetchColumn()) {
                        throw new ApiError('trip_changed','Рейс №'.$record['row_num'].' уже связан с другим счётом.',409);
                    }
                    wquery('INSERT INTO carrier_trip_register_trips(record_id,register_id) VALUES(?,?)',[$recordId,$id]);
                }
                if ($adjust) {
                    $rates[]=workspace_carrier_invoice_write_rate($table,$record,$line['rate'],$id);
                    $record=wquery('SELECT * FROM records WHERE id=?',[$recordId])->fetch();
                }
                workspace_carrier_register_post_trip($table,$record,$line,$review,$id,'transport');
                if ($line['idle']>0) {
                    $record=wquery('SELECT * FROM records WHERE id=?',[$recordId])->fetch();
                    workspace_carrier_register_post_trip($table,$record,$line,$review,$id,'idle');
                }
            }
            if ($adjust) {
                $actor=workspace_current_user();
                wquery('INSERT INTO carrier_invoice_adjustments(register_id,invoice_number,carrier_name,invoice_total,previous_total,
                    accepted_total,accepted_by,accepted_by_name,reason,trips) VALUES(?,?,?,?,?,?,?,?,?,?)',
                    [$id,$review['invoice'],$register['carrier_name'],$review['total'],$review['registerTotal']??$review['expectedTotal'],$review['rowsTotal'],
                        $actor['id'],$actor['name'],$reason,wjson($rates)]);
            }
            wquery("UPDATE carrier_trip_registers SET status='posted',posted_at=UTC_TIMESTAMP(6),revision=revision+1 WHERE id=?",[$id]);
            if (workspace_carrier_invoices_view()) workspace_undo_retire_carrier_invoice((int)$table['id'],$id,$matchById,$adjust);
            workspace_carrier_register_audit($table,$id,$adjust ? 'Принято с корректировкой' : 'Разнесено',
                ['invoice'=>$review['invoice'],'trips'=>count($trips)]);
            return workspace_carrier_register_details($table,$id);
        },true);
    } catch (ApiError $error) {
        if ($adjust && $error->publicCode==='margin_rule_rejected') WorkspaceTripExpenseAttempts::saveRejection();
        throw $error;
    } finally {
        $_SERVER['DLTK_UNDO_REQUEST']=$undoRequest;
    }
}
