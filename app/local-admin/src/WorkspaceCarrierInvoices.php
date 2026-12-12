<?php
declare(strict_types=1);

function workspace_carrier_invoices_view(): bool {
    return !empty($GLOBALS['workspaceCarrierInvoicesView']);
}

function workspace_carrier_invoice_can_prepare(): bool {
    return workspace_role_matrix_can('trip.carrier-invoice-prepare');
}

function workspace_carrier_invoice_can_adjust(): bool {
    return workspace_role_matrix_can('trip.carrier-invoice-accept')
        && (bool)array_intersect(workspace_current_role_codes(),['directory_senior_logist','superadmin']);
}

function workspace_carrier_invoice_profile(int $carrierId,bool $lock=false): array {
    return wquery('SELECT * FROM carrier_invoice_profiles WHERE carrier_id=?'.($lock ? ' FOR UPDATE' : ''),[$carrierId])
        ->fetch()?:[];
}

function workspace_carrier_invoice_owner(array $table,array $register): int {
    $link=vitrine_catalog_links($table)['S']??null;
    return $link ? (int)(workspace_carrier_logist_accounts($link['id'])[(int)$register['carrier_id']]??0) : 0;
}

function workspace_carrier_invoice_can_review(array $table,array $register): bool {
    return workspace_role_matrix_can('trip.carrier-invoice-review')
        && (workspace_carrier_register_manage_all()
            || (!(int)$register['carrier_id'] && (int)$register['created_by']===(int)workspace_current_user()['id'])
            || workspace_carrier_invoice_owner($table,$register)===(int)workspace_current_user()['id']);
}

function workspace_carrier_invoice_require_review(array $table,array $register): void {
    if (!workspace_carrier_invoice_can_review($table,$register)) {
        throw new ApiError('forbidden','Сверку ведёт закреплённый за перевозчиком логист.',403);
    }
}

function workspace_carrier_invoice_info(int $id): array {
    return wquery('SELECT * FROM carrier_register_invoices WHERE register_id=?',[$id])->fetch()?:[];
}

function workspace_carrier_invoice_require_preparation(array $carrier): void {
    workspace_role_matrix_require('trip.carrier-invoice-prepare');
    if (!$carrier['usesRegister']) {
        throw new ApiError('carrier_register_policy','Перевозчик не работает по нашему реестру.',409);
    }
    if (!$carrier['logist']) {
        throw new ApiError('carrier_logist_required','За перевозчиком нужно закрепить логиста.',409);
    }
}

function workspace_carrier_invoice_header(array $body): array {
    $number=trim(is_string($body['invoice']??null) ? $body['invoice'] : '');
    $date=workspace_carrier_register_date($body['invoiceDate']??null);
    $total=workspace_carrier_register_minor($body['total']??null);
    if ($number==='' || mb_strlen($number)>160 || preg_match('/[\x00-\x1f]/u',$number) || !$date || $total===null || $total<=0) {
        throw new ApiError('invoice','Укажите номер, дату и положительную сумму счёта.');
    }
    return ['invoice'=>$number,'invoiceDate'=>$date,'total'=>$total];
}

function workspace_carrier_invoice_identity(int $carrierId,?string $organization,array $header,int $id): string {
    $number=preg_replace('/\s+/u',' ',mb_strtolower($header['invoice']));
    return hash('sha256',wjson([$carrierId,$organization,$header['invoiceDate'],$number,$organization===null ? $id : null]));
}

function workspace_carrier_invoice_intake(int $id): bool {
    return (bool)wquery('SELECT 1 FROM carrier_invoice_intake WHERE register_id=?',[$id])->fetchColumn();
}

function workspace_carrier_invoice_merge_originals(int $source,int $destination): void {
    wquery('INSERT IGNORE INTO carrier_trip_register_files(register_id,fingerprint,filename,mime,content,source_key,signature,extracted)
        SELECT ?,fingerprint,filename,mime,content,source_key,signature,extracted FROM carrier_trip_register_files WHERE register_id=?',
        [$destination,$source]);
    wquery('UPDATE carrier_invoice_diadoc_intake SET register_id=? WHERE register_id=?',[$destination,$source]);
    wquery('INSERT INTO carrier_invoice_aliases(source_id,register_id) VALUES(?,?)',[$source,$destination]);
    wquery("UPDATE carrier_trip_registers SET status='cancelled',revision=revision+1 WHERE id=?",[$source]);
}

function workspace_carrier_invoice_bind(array $table,array $register,array $header): void {
    $id=(int)$register['id'];
    $carrierId=(int)$register['carrier_id'];
    $saved=workspace_carrier_invoice_info($id);
    $owner=workspace_carrier_invoice_owner($table,$register);
    if (!$owner && !workspace_carrier_invoice_intake($id)) {
        throw new ApiError('carrier_logist_required','За перевозчиком нужно закрепить логиста.',409);
    }
    $profile=$saved ?: workspace_carrier_invoice_profile($carrierId);
    $organization=$profile['organization_key']??null;
    $currency=$profile['currency_key']??null;
    $identity=workspace_carrier_invoice_identity($carrierId,$organization,$header,$id);
    try {
        if ($saved) {
            wquery('UPDATE carrier_register_invoices SET identity_hash=?,owner_id=?,invoice_number=?,invoice_date=?,total_minor=? WHERE register_id=?',
                [$identity,$owner,$header['invoice'],$header['invoiceDate'],$header['total'],$id]);
        } else {
            wquery('INSERT INTO carrier_register_invoices(register_id,identity_hash,owner_id,organization_key,currency_key,invoice_number,invoice_date,total_minor)
                VALUES(?,?,?,?,?,?,?,?)',[$id,$identity,$owner,$organization,$currency,$header['invoice'],$header['invoiceDate'],$header['total']]);
        }
    } catch (PDOException $error) {
        if (($error->errorInfo[1]??null)===1062) {
            throw new ApiError('duplicate_invoice','Этот счёт уже зарегистрирован. Продолжите сверку в существующей карточке.',409);
        }
        throw $error;
    }
}

function workspace_carrier_invoice_create_intake(array $table,array $files,string $channel='manual',?array $carrier=null): array {
    workspace_role_matrix_require('trip.carrier-invoice-review');
    $originals=array_filter($files,static fn(array $file): bool=>$file['mime']!=='application/octet-stream');
    if (!$originals) throw new ApiError('documents','Загрузите счёт или реестр. Файл подписи можно добавить вместе с документом.');
    return workspace_transaction(static function() use ($table,$files,$originals,$channel,$carrier): array {
        $actor=(int)workspace_current_user()['id'];
        wquery('SELECT id FROM users WHERE id=? FOR UPDATE',[$actor]);
        $hashes=array_values(array_unique(array_column($originals,'hash')));
        $placeholders=implode(',',array_fill(0,count($hashes),'?'));
        $prior=(int)wquery("SELECT r.id FROM carrier_trip_registers r JOIN carrier_invoice_intake n ON n.register_id=r.id
            JOIN carrier_trip_register_files f ON f.register_id=r.id
            WHERE r.created_by=? AND r.status NOT IN ('cancelled','posted') AND r.carrier_id=? AND n.channel=?
            AND f.fingerprint IN ($placeholders) GROUP BY r.id HAVING COUNT(*)=? ORDER BY r.id DESC LIMIT 1",
            [$actor,$carrier['id']??0,$channel,...$hashes,count($hashes)])->fetchColumn();
        if ($prior) {
            $draft=workspace_carrier_register_read($prior,true);
            return workspace_carrier_register_save_files($table,['id'=>$prior,'revision'=>(int)$draft['revision']],$files);
        }
        wquery("INSERT INTO carrier_trip_registers(carrier_id,carrier_name,created_by,date_from,date_to,status,snapshot,received_at)
            VALUES(?,?,?,CURRENT_DATE(),CURRENT_DATE(),'received',?,UTC_TIMESTAMP(6))",
            [$carrier['id']??0,$carrier['name']??'',$actor,wjson(['columns'=>[],'trips'=>[]])]);
        $id=(int)workspace_db()->lastInsertId();
        wquery('INSERT INTO carrier_invoice_intake(register_id,channel) VALUES(?,?)',[$id,$channel]);
        return workspace_carrier_register_save_files($table,['id'=>$id,'revision'=>1],$files);
    },true);
}

function workspace_carrier_invoice_assign_intake(array $table,array $body): array {
    workspace_role_matrix_require('trip.carrier-invoice-review');
    $header=workspace_carrier_invoice_header($body);
    $carrier=workspace_carrier_register_carrier($table,$body['carrier']??null);
    if (!workspace_carrier_register_manage_all() && $carrier['logist']!==(int)workspace_current_user()['id']) {
        throw new ApiError('forbidden','Выберите закреплённого за вами перевозчика.',403);
    }
    return workspace_transaction(static function() use ($table,$body,$header,$carrier): array {
        $draft=workspace_carrier_register_current($body);
        $id=(int)$draft['id'];
        if (!workspace_carrier_invoice_intake($id) || workspace_carrier_invoice_info($id)) {
            throw new ApiError('invoice_already_registered','Счёт уже зарегистрирован.',409);
        }
        if ((int)$draft['carrier_id'] && (int)$draft['carrier_id']!==$carrier['id']) {
            throw new ApiError('carrier_mismatch','Ящик Диадока связан с другим перевозчиком.',409);
        }
        wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$carrier['id']]);
        $profile=workspace_carrier_invoice_profile($carrier['id']);
        $key=workspace_carrier_invoice_identity($carrier['id'],$profile['organization_key']??null,$header,$id);
        $existing=wquery('SELECT * FROM carrier_register_invoices WHERE identity_hash=? FOR UPDATE',[$key])->fetch();
        if ($existing) {
            $target=(int)$existing['register_id'];
            workspace_carrier_register_read($target,true);
            if ((int)$existing['total_minor']!==$header['total'] || $existing['currency_key']!==($profile['currency_key']??null)) {
                throw new ApiError('duplicate_invoice','У существующего счёта отличается сумма или валюта. Проверьте реквизиты обоих оригиналов.',
                    409,['existingId'=>$target,'invoice'=>$header['invoice']]);
            }
            workspace_carrier_invoice_merge_originals($id,$target);
            workspace_carrier_register_audit($table,$target,'Оригинал добавлен из входящего комплекта',['intake'=>$id]);
            return workspace_carrier_register_details($table,$target);
        }
        wquery('UPDATE carrier_trip_registers SET carrier_id=?,carrier_name=?,date_from=?,date_to=?,revision=revision+1 WHERE id=?',
            [$carrier['id'],$carrier['name'],$header['invoiceDate'],$header['invoiceDate'],$id]);
        $draft['carrier_id']=$carrier['id'];
        workspace_carrier_invoice_bind($table,$draft,$header);
        workspace_carrier_register_audit($table,$id,'Входящий счёт зарегистрирован',['invoice'=>$header['invoice']]);
        return workspace_carrier_register_details($table,$id);
    },true);
}

function workspace_carrier_invoice_attach_existing_review(array $table,array $register,array $header): ?array {
    $id=(int)$register['id'];
    $carrierId=(int)$register['carrier_id'];
    $profile=workspace_carrier_invoice_profile($carrierId);
    $key=workspace_carrier_invoice_identity($carrierId,$profile['organization_key']??null,$header,$id);
    $incoming=wquery('SELECT r.id,r.status,r.review,i.total_minor,i.currency_key,n.register_id IS NOT NULL AS standalone
        FROM carrier_register_invoices i JOIN carrier_trip_registers r ON r.id=i.register_id
        LEFT JOIN carrier_invoice_intake n ON n.register_id=r.id
        WHERE i.identity_hash=? AND r.id<>? AND r.carrier_id=? FOR UPDATE',[$key,$id,$carrierId])->fetch();
    if (!$incoming) return null;
    $source=(int)$incoming['id'];
    if (!$incoming['standalone'] || $incoming['status']==='posted' || $register['review'] ||
        (int)$incoming['total_minor']!==$header['total'] || $incoming['currency_key']!==($profile['currency_key']??null)) {
        $details=[];
        try {
            workspace_carrier_register_read($source);
            $details=['existingId'=>$source,'invoice'=>$header['invoice']];
        } catch (ApiError $error) {
            if ($error->publicCode!=='not_found') throw $error;
        }
        throw new ApiError('duplicate_invoice','Существующий счёт требует проверки. Сверьте его сумму, валюту и состояние с закреплённым логистом.',
            409,$details);
    }
    workspace_carrier_invoice_merge_originals($source,$id);
    $review=$incoming['review'] ? json_decode($incoming['review'],true,512,JSON_THROW_ON_ERROR) : null;
    if ($review) {
        $review['fileId']=(int)wquery('SELECT dst.id FROM carrier_trip_register_files src JOIN carrier_trip_register_files dst
            ON dst.fingerprint=src.fingerprint AND dst.register_id=? WHERE src.register_id=? AND src.id=?',
            [$id,$source,$review['fileId']])->fetchColumn();
        $review['stale']=true;
        $review['matched']=$review['complete']=false;
        unset($review['tripRevisions']);
    }
    wquery('UPDATE carrier_register_invoices SET register_id=?,owner_id=? WHERE register_id=?',
        [$id,workspace_carrier_invoice_owner($table,$register),$source]);
    wquery("UPDATE carrier_trip_registers SET status='received',received_at=COALESCE(received_at,UTC_TIMESTAMP(6)),
        review=?,revision=revision+1 WHERE id=?",[$review ? wjson($review) : null,$id]);
    workspace_carrier_register_audit($table,$id,'Входящий счёт привязан к отправленному реестру',['source'=>$source,'invoice'=>$header['invoice']]);
    return workspace_carrier_register_details($table,$id);
}

function workspace_carrier_invoice_candidate_snapshot(array $table,array $register,array $body,array $snapshot,bool $onlyMatching=false): array {
    $lines=$body['lines']??[];
    if (!is_array($lines) || count($lines)>500) return $snapshot;
    $from=[];
    $containers=[];
    $undated=[];
    $chosen=[];
    foreach ($lines as $line) {
        if (!is_array($line)) continue;
        $date=workspace_carrier_register_date($line['date']??null);
        if ($date) $from[]=$date;
        $choice=filter_var($line['choice']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($choice) $chosen[$choice]=true;
        $container=workspace_carrier_register_container($line['container']??null);
        if ($container!=='') {
            $containers[$container]=true;
            if (!$date) $undated[$container]=true;
        }
    }
    if ((!$from && !$undated && !$chosen) || ($onlyMatching && !$containers)) return $snapshot;
    $carrier=workspace_carrier_register_carrier($table,(int)$register['carrier_id']);
    $candidates=[];
    if ($from) {
        $start=(new DateTimeImmutable(min($from)))->modify('-14 days')->format('Y-m-d');
        $end=(new DateTimeImmutable(max($from)))->modify('+14 days')->format('Y-m-d');
        $candidates=workspace_carrier_register_trip_query($table,$carrier,$start,$end,containers:$onlyMatching ? $containers : null);
    }
    if ($undated) $candidates+=workspace_carrier_register_trip_query($table,$carrier,'1000-01-01','9999-12-31',containers:$undated);
    $explicit=$chosen ? workspace_carrier_register_trip_query($table,$carrier,'1000-01-01','9999-12-31',array_keys($chosen)) : [];
    $candidates=$explicit+$candidates;
    foreach ($candidates as &$trip) $trip+=['idle'=>0,'overweight'=>0];
    unset($trip);
    $matching=array_filter($candidates,static fn(array $trip): bool=>
        isset($containers[workspace_carrier_register_container($trip['values']['H']??'')]));
    $snapshot['trips']=array_values(array_slice(array_intersect_key($candidates,$chosen)+$matching+$candidates,0,500,true));
    return $snapshot;
}

function workspace_carrier_invoice_search_manual_trips(array $table,int $id,string $query): array {
    $register=workspace_carrier_register_read($id);
    workspace_carrier_invoice_require_review($table,$register);
    if (!workspace_carrier_invoice_intake($id) || !(int)$register['carrier_id'] || in_array($register['status'],['posted','cancelled'],true)) {
        return [];
    }
    $query=workspace_carrier_register_container(preg_replace('/^(?:№|рейс)\s*/ui','',$query)??'');
    if (!preg_match('/^(?:[0-9]{1,9}|[A-Z0-9]{4,24})$/D',$query)) return [];
    $carrier=workspace_carrier_register_carrier($table,(int)$register['carrier_id']);
    $matches=workspace_carrier_register_trip_query($table,$carrier,'1000-01-01','9999-12-31',search:$query);
    return array_values(array_map(static fn(array $trip): array=>['id'=>$trip['id'],'row'=>$trip['row'],'date'=>$trip['date'],
        'container'=>$trip['values']['H']??''],$matches));
}

function workspace_carrier_invoice_save_header(array $table,array $body): array {
    workspace_role_matrix_require('trip.carrier-invoice-prepare');
    $header=workspace_carrier_invoice_header($body);
    return workspace_transaction(static function() use ($table,$body,$header): array {
        $register=workspace_carrier_register_current($body);
        $id=(int)$register['id'];
        if (!workspace_carrier_register_manage_all() && (int)$register['created_by']!==(int)workspace_current_user()['id']) {
            throw new ApiError('not_found','Реестр не найден.',404);
        }
        $existing=workspace_carrier_invoice_info($id);
        if ($existing && $existing['invoice_number']===$header['invoice'] && $existing['invoice_date']===$header['invoiceDate']
            && (int)$existing['total_minor']===$header['total']) return workspace_carrier_register_details($table,$id);
        if (!$existing) {
            $merged=workspace_carrier_invoice_attach_existing_review($table,$register,$header);
            if ($merged) return $merged;
        }
        workspace_carrier_invoice_bind($table,$register,$header);
        $review=$register['review'] ? json_decode($register['review'],true,512,JSON_THROW_ON_ERROR) : null;
        if ($review) {
            $review['stale']=true;
            $review['matched']=$review['complete']=false;
        }
        wquery('UPDATE carrier_trip_registers SET status=?,review=?,revision=revision+1 WHERE id=?',
            [$review ? 'received' : $register['status'],$review ? wjson($review) : null,$id]);
        workspace_carrier_register_audit($table,$id,'Реквизиты счёта сохранены',$header);
        return workspace_carrier_register_details($table,$id);
    },true);
}

function workspace_carrier_invoice_review_rates(array $table,array $snapshot): array {
    $ids=array_column($snapshot['trips'],'id');
    if (!$ids) return [$snapshot,[],[]];
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $records=wquery("SELECT * FROM records WHERE table_id=? AND id IN ($placeholders) AND archived=FALSE ORDER BY id",
        [$table['id'],...$ids])->fetchAll();
    $byId=array_column($records,null,'id');
    $revisions=[];
    $valuesById=[];
    foreach ($snapshot['trips'] as &$trip) {
        $record=$byId[$trip['id']]??null;
        if (!$record) throw new ApiError('trip_changed','Рейс №'.$trip['row'].' удалён или перемещён в архив.',409);
        $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $rate=workspace_trip_amount_minor($values['Y']??null);
        if ($rate===null || $rate<0 || workspace_carrier_register_date($values['F']??null)!==$trip['date']
            || workspace_carrier_register_container($values['H']??null)!==workspace_carrier_register_container($trip['values']['H']??null)
            || preg_match('/отмен/ui',(string)($values['A']??''))) {
            throw new ApiError('trip_changed','У рейса №'.$record['row_num'].' изменились данные. Проверьте рейс перед сверкой.',409);
        }
        $trip['rate']=$rate;
        $revisions[$trip['id']]=workspace_table_row_token($record);
        $valuesById[$trip['id']]=$values;
    }
    unset($trip);
    return [$snapshot,$revisions,$valuesById];
}

function workspace_carrier_invoice_review_margins(array $lines,array $valuesById): array {
    $result=[];
    foreach ($lines as $line) {
        $id=$line['recordId'];
        if ($id===null || $line['rate']===null || !isset($valuesById[$id])) continue;
        $values=$valuesById[$id];
        $previous=workspace_trip_amount_minor(workspace_trip_margin($values));
        $values['Y']=workspace_trip_amount_label($line['rate']);
        $next=workspace_trip_amount_minor(workspace_trip_margin($values));
        $result[$id]=['previous'=>$previous,'proposed'=>$next];
    }
    return $result;
}

function workspace_carrier_invoice_write_rate(array $table,array $record,int $amount,int $id): array {
    $raw=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $before=workspace_trip_amount_minor($raw['Y']??null);
    $beforeMargin=workspace_trip_amount_minor(workspace_trip_margin($raw));
    if ($amount!==$before) {
        workspace_trip_require_delivered_confirmation($table,[(int)$record['row_num']=>['Y'=>true]],null,
            records:[$record],confirmedInvoiceAdjustment:true);
        $baseline=json_decode($record['baseline_json'],true,512,JSON_THROW_ON_ERROR);
        $revision=(int)wquery("SELECT revision FROM cell_versions WHERE record_id=? AND field_key='Y'",[$record['id']])->fetchColumn();
        $rate=workspace_expense_vat_rate($raw['tripExpenseVatRate']??null);
        vitrine_store(['action'=>'save','row'=>(int)$record['row_num'],'column'=>'Y','value'=>workspace_trip_amount_label($amount),
            'revision'=>$revision,'reset'=>false,'original'=>workspace_string($baseline['Y']??''),'editAction'=>'edit',
            'tripFormula'=>null,'expenseVat'=>['rate'=>$rate,'side'=>'gross'],
            'requestId'=>'carrier-rate-'.$id.'-'.$record['id']],table:$table,rangeDeliveryChecked:true);
    }
    $saved=wquery('SELECT values_json FROM records WHERE id=?',[$record['id']])->fetchColumn();
    $after=json_decode($saved,true,512,JSON_THROW_ON_ERROR);
    return ['recordId'=>(int)$record['id'],'row'=>(int)$record['row_num'],'container'=>$raw['H']??'',
        'date'=>workspace_carrier_register_date($raw['F']??null),'previousRate'=>$before,'acceptedRate'=>$amount,
        'difference'=>$before===null ? null : $amount-$before,
        'previousMargin'=>$beforeMargin,'acceptedMargin'=>workspace_trip_amount_minor(workspace_trip_margin($after))];
}

function workspace_carrier_invoice_adjustments(?int $id=null): array {
    workspace_role_matrix_require('trip.carrier-invoice-adjustments');
    $query=workspace_carrier_register_search_query();
    $parameters=$id===null ? [] : [$id];
    $condition=$id===null ? '' : ' WHERE register_id=?';
    if ($id===null && $query!=='') {
        $pattern='%'.strtr($query,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $condition=" WHERE invoice_number LIKE ? ESCAPE '!' OR carrier_name LIKE ? ESCAPE '!'
            OR CONCAT('РП-',LPAD(CAST(register_id AS CHAR),GREATEST(6,CHAR_LENGTH(CAST(register_id AS CHAR))),'0')) LIKE ? ESCAPE '!'";
        $parameters=[$pattern,$pattern,$pattern];
    }
    $rows=wquery('SELECT register_id,invoice_number,carrier_name,invoice_total,previous_total,accepted_total,
        accepted_by_name,accepted_at,reason'.($id===null ? '' : ',trips').' FROM carrier_invoice_adjustments'.
        $condition.($id===null ? ' ORDER BY accepted_at DESC,register_id DESC LIMIT 200' : ''),$parameters)->fetchAll();
    if ($id===null) return $rows;
    if (!$rows) throw new ApiError('not_found','Согласованное превышение не найдено.',404);
    $row=$rows[0];
    $row['trips']=json_decode($row['trips'],true,512,JSON_THROW_ON_ERROR);
    $table=workspace_table('vyvoz');
    if (!workspace_can('field','Z','view',$table['id'])) {
        foreach ($row['trips'] as &$trip) unset($trip['previousMargin'],$trip['acceptedMargin']);
        unset($trip);
    }
    $row['canOpenOriginal']=false;
    if (workspace_role_matrix_can('trip.carrier-invoices')) {
        try {
            workspace_carrier_register_read($id);
            $row['canOpenOriginal']=true;
        } catch (ApiError $error) {
            if ($error->publicCode!=='not_found') throw $error;
        }
    }
    return $row;
}
