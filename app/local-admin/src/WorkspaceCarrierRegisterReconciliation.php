<?php
declare(strict_types=1);

function workspace_carrier_register_container(mixed $value): string {
    if (!is_string($value)) return '';
    $value=strtr(mb_strtoupper(trim($value)),['А'=>'A','В'=>'B','Е'=>'E','К'=>'K','М'=>'M','Н'=>'H',
        'О'=>'O','Р'=>'P','С'=>'C','Т'=>'T','У'=>'Y','Х'=>'X']);
    return preg_replace('/[\s\p{Pd}]+/u','',$value)??'';
}

function workspace_carrier_register_comparison(array $snapshot,array $input,string $number): array {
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
    $trips=$snapshot['trips'];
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
        if ($rate!==null) $actualTotal+=$rate;
        if ($idle!==null) $actualTotal+=$idle;
        $matches[$offset]=['recordId'=>null,'ordinal'=>$rowNo ?: null,'container'=>$containerLabel,
            'date'=>$tripDate,'rate'=>$rate,'idle'=>$idle,'expectedRate'=>null,'expectedIdle'=>null,'state'=>'invalid'];
        if ($container==='' || !$tripDate || $rate===null) continue;
        $window=(new DateTimeImmutable($tripDate))->modify('-14 days')->format('Y-m-d');
        $end=(new DateTimeImmutable($tripDate))->modify('+14 days')->format('Y-m-d');
        $eligible=static fn(array $trip): bool=>$trip['date']>=$window && $trip['date']<=$end
            && workspace_carrier_register_container((string)($trip['values']['H']??''))===$container;
        if ($findByOrdinal && $rowNo) {
            $candidate=$trips[$rowNo-1]??null;
            $candidates=$candidate && $eligible($candidate) ? [$candidate] : [];
        } else {
            $candidates=array_values(array_filter($trips,$eligible));
        }
        if (count($candidates)!==1) {
            $matches[$offset]['state']=$candidates ? 'ambiguous' : 'missing';
            continue;
        }
        $trip=$candidates[0];
        $id=$trip['id'];
        $expectedIdle=$trip['idle']+$trip['overweight'];
        if ($idle===null && ($line['idle']??'')==='' && $expectedIdle===0) $idle=0;
        $matches[$offset]=array_replace($matches[$offset],['recordId'=>$id,'expectedRate'=>$trip['rate'],'expectedIdle'=>$expectedIdle,
            'idle'=>$idle,'state'=>$trip['rate']===$rate && $expectedIdle===$idle ? 'matched' : 'amount']);
        $seen[$id][]=$offset;
    }
    foreach ($seen as $offsets) {
        if (count($offsets)>1) foreach ($offsets as $offset) $matches[$offset]['state']='duplicate';
    }
    foreach ($trips as $trip) if (!isset($seen[$trip['id']])) {
        $matches[]=['recordId'=>$trip['id'],'ordinal'=>null,'container'=>$trip['values']['H']??'','date'=>$trip['date'],
            'rate'=>null,'idle'=>null,'expectedRate'=>$trip['rate'],'expectedIdle'=>$trip['idle']+$trip['overweight'],'state'=>'absent'];
    }
    $expectedTotal=array_sum(array_map(static fn(array $trip): int=>$trip['rate']+$trip['idle']+$trip['overweight'],$trips));
    $numberConflict=$suppliedNumber!=='' && !$numberMatches;
    $matched=!$numberConflict && $total===$actualTotal && $total===$expectedTotal
        && count(array_filter($matches,static fn(array $line): bool=>$line['state']!=='matched'))===0;
    return ['invoice'=>$invoice,'invoiceDate'=>$date,'registerNumber'=>$suppliedNumber,'total'=>$total,
        'expectedTotal'=>$expectedTotal,'rowsTotal'=>$actualTotal,'numberConflict'=>$numberConflict,
        'matched'=>$matched,'lines'=>$matches];
}

function workspace_carrier_register_compare(array $table,array $body): array {
    return workspace_transaction(static function() use ($table,$body): array {
        $register=workspace_carrier_register_current($body);
        $id=(int)$register['id'];
        $fileId=(int)($body['fileId']??0);
        $file=wquery('SELECT mime,extracted FROM carrier_trip_register_files WHERE register_id=? AND id=?',[$id,$fileId])->fetch();
        if (!$file || $file['mime']==='application/octet-stream') {
            throw new ApiError('missing_document','Прикрепите оригиналы и выберите файл, по которому сверяете строки.');
        }
        $snapshot=json_decode($register['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $review=workspace_carrier_register_comparison($snapshot,$body,workspace_carrier_register_number($id));
        $review['fileId']=$fileId;
        $review['scanReviewed']=($body['scanReviewed']??false)===true;
        $extracted=$file['extracted'] ? json_decode($file['extracted'],true,512,JSON_THROW_ON_ERROR) : [];
        $review['needsScanReview']=(str_starts_with($file['mime'],'image/') || ($extracted['method']??null)==='ocr')
            && !$review['scanReviewed'];
        if ($review['needsScanReview']) $review['matched']=false;
        $status=$review['matched'] ? 'matched' : 'mismatch';
        wquery('UPDATE carrier_trip_registers SET status=?,review=?,revision=revision+1 WHERE id=?',[$status,wjson($review),$id]);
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

function workspace_carrier_register_post(array $table,array $body): array {
    workspace_role_matrix_require('trip.invoices');
    return workspace_transaction(static function() use ($table,$body): array {
        $id=(int)($body['id']??0);
        if (workspace_carrier_register_read($id,true)['status']==='posted') return workspace_carrier_register_details($table,$id);
        $register=workspace_carrier_register_current($body);
        if ($register['status']!=='matched') {
            throw new ApiError('reconciliation_pending','Разнести можно только реестр, прошедший сверку.',409);
        }
        $review=json_decode($register['review'],true,512,JSON_THROW_ON_ERROR);
        $snapshot=json_decode($register['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $carrier=workspace_carrier_register_carrier($table,(int)$register['carrier_id']);
        $invoiceKey=hash('sha256',wjson([(int)$register['carrier_id'],$review['invoiceDate'],mb_strtolower($review['invoice'])]));
        try {
            wquery('UPDATE carrier_trip_registers SET invoice_key=? WHERE id=?',[$invoiceKey,$id]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1]??null)===1062) throw new ApiError('duplicate_invoice','Этот счёт уже разнесён по другому реестру.',409);
            throw $error;
        }
        $matchById=array_column($review['lines'],null,'recordId');
        $trips=array_column($snapshot['trips'],null,'id');
        ksort($trips,SORT_NUMERIC);
        foreach ($trips as $recordId=>$trip) {
            $record=wquery('SELECT r.* FROM records r WHERE r.table_id=? AND r.id=? AND r.archived=FALSE AND '.
                workspace_archive_row_visible().' FOR UPDATE',[$table['id'],$recordId])->fetch();
            if (!$record) throw new ApiError('trip_changed','Рейс из реестра перемещён в архив или удалён.',409);
            $raw=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
            $link=vitrine_catalog_links($table)['S'];
            $carrierId=workspace_trip_transport_saved_carrier($link,$recordId,vitrine_trip_people_catalog_names($link['id']),
                workspace_string($raw['S']??''));
            if ($carrierId!==$carrier['id'] || !workspace_carrier_register_trip_scope($raw,$carrier)
                || workspace_carrier_register_container((string)($raw['H']??''))!==workspace_carrier_register_container($trip['values']['H'])) {
                throw new ApiError('trip_changed','У рейса №'.$record['row_num'].' изменились перевозчик, контейнер или логист.',409);
            }
            $line=$matchById[$recordId];
            workspace_carrier_register_post_trip($table,$record,$line,$review,$id,'transport');
            if ($line['idle']>0) {
                $record=wquery('SELECT * FROM records WHERE id=?',[$recordId])->fetch();
                workspace_carrier_register_post_trip($table,$record,$line,$review,$id,'idle');
            }
        }
        wquery("UPDATE carrier_trip_registers SET status='posted',posted_at=UTC_TIMESTAMP(6),revision=revision+1 WHERE id=?",[$id]);
        workspace_carrier_register_audit($table,$id,'Разнесено',['invoice'=>$review['invoice'],'trips'=>count($trips)]);
        return workspace_carrier_register_details($table,$id);
    },true);
}
