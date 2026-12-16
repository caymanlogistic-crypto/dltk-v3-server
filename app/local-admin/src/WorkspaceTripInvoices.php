<?php
declare(strict_types=1);

function workspace_trip_invoice_title(string $group): string {
    return match ($group) {
        'terminal'=>'Счета по терминальным услугам',
        'idle'=>'Счета за простой',
        default=>'Счета по перевозке',
    };
}

function workspace_trip_invoice_target(array $body,?array $table=null): array {
    $number=$body['row']??null;
    $group=$body['group']??null;
    if (!is_int($number) || $number<2 || !is_string($group) || !isset(WORKSPACE_TRIP_INVOICE_GROUPS[$group])) {
        throw new ApiError('invalid_trip_invoice','Выберите рейс и группу счетов.');
    }
    $table??=workspace_table();
    if ($table['slug']!=='vyvoz') throw new ApiError('not_found','Счета рейса не найдены.',404);
    return [$table,$number,$group];
}

function workspace_trip_invoice_version(array $record,string $group,array $sides,?string $carrierInn=null): string {
    $snapshot=[workspace_table_row_token($record),$group,$sides];
    if ($carrierInn!==null) $snapshot[]=$carrierInn;
    return hash('sha256',wjson($snapshot));
}

function workspace_trip_carrier_idle_plan_ready(): bool {
    static $ready=null;
    return $ready??=(bool)wquery("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name='trip_carrier_idle_plan'")->fetchColumn();
}

function workspace_trip_carrier_idle_facts(array $recordIds): array {
    if (!$recordIds || !workspace_trip_carrier_idle_plan_ready()) return [];
    require_once __DIR__.'/WorkspaceCarrierInbox.php';
    $slots=implode(',',array_fill(0,count($recordIds),'?'));
    $directory=carrier_inbox_directory();
    $byName=carrier_inbox_carrier_names($directory);
    $facts=[];
    foreach (wquery("SELECT r.id,r.values_json->>'$.S' AS carrier_name,ref.entry_id,p.carrier_inn,p.amount_minor
        FROM records r LEFT JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='S'
        LEFT JOIN trip_carrier_idle_plan p ON p.record_id=r.id WHERE r.id IN ($slots)",$recordIds) as $row) {
        $carrier=carrier_inbox_trip_carrier_id((int)$row['entry_id'],(string)$row['carrier_name'],$byName);
        $inn=$carrier===null ? null : ($directory[0][$carrier]['inn']??null);
        $facts[(int)$row['id']]=['carrierId'=>$carrier,'carrierInn'=>$inn,
            'amountMinor'=>$inn!==null && $row['carrier_inn']===$inn ? (int)$row['amount_minor'] : null];
    }
    return $facts;
}

function workspace_trip_invoice_comparison(?int $clientActual,?int $clientExpected,?int $providerActual,?int $providerExpected): array {
    if ($clientActual===null || $clientExpected===null || $providerActual===null || $providerExpected===null) {
        return ['state'=>'pending','label'=>'Для сверки пока не хватает данных'];
    }
    return $clientActual===$clientExpected && $providerActual===$providerExpected
        ? ['state'=>'matched','label'=>'Обе суммы совпадают с расчётом']
        : ['state'=>'mismatch','label'=>'Есть расхождение с расчётом'];
}

function workspace_trip_invoice_sides_comparison(array $sides): array {
    return workspace_trip_invoice_comparison($sides['client']['amountMinor'],$sides['client']['expectedMinor'],
        $sides['provider']['amountMinor'],$sides['provider']['expectedMinor']);
}

function workspace_trip_invoice_state(array $table,int $number,string $group,array $record,bool $archive,?array $idle=null): array {
    $definitions=WORKSPACE_TRIP_INVOICE_GROUPS[$group];
    $columns=array_column($table['columns'],null,'letter');
    $canEdit=!$archive && workspace_role_matrix_can('trip.invoices') && workspace_can('table',(string)$table['id'],'edit',$table['id']);
    $fields=$visible=[];
    foreach ($definitions as $side=>$definition) {
        $visible[$side]=[];
        foreach ($definition as $kind=>$column) {
            if (isset($columns[$column]) && workspace_vitrine_field_visible($columns[$column],$table['id'])) {
                $fields[$column]=$visible[$side][$kind]=true;
            }
        }
    }
    if (!array_filter($visible,static fn(array $side): bool=>isset($side['number']) || isset($side['amount']))) {
        throw new ApiError('forbidden','Счета этого рейса недоступны.',403);
    }
    $row=vitrine_data([$number],$archive,$fields,$table)['rows'][0]??null;
    if (!$row || $row['rowIndex']!==$number) throw new ApiError('not_found','Рейс не найден.',404);

    $sides=[];
    foreach ($definitions as $side=>$definition) {
        $visibility=$visible[$side];
        $numberValue=isset($visibility['number']) ? ($row['values'][$definition['number']]??'') : '';
        $amountValue=isset($visibility['amount']) ? ($row['values'][$definition['amount']]??'') : '';
        $expected=isset($visibility['expected']) ? workspace_trip_amount_minor($row['values'][$definition['expected']]??null) : null;
        $amount=workspace_trip_amount_minor($amountValue);
        $sides[$side]=[
            'number'=>$numberValue==='' ? null : $numberValue,
            'amountMinor'=>$amount,
            'amountText'=>$amount===null && $amountValue!=='' ? $amountValue : null,
            'expectedMinor'=>$expected,
            'differenceMinor'=>$amount===null || $expected===null ? null : $amount-$expected,
            'canViewNumber'=>isset($visibility['number']),
            'canViewAmount'=>isset($visibility['amount']),
            'canViewExpected'=>isset($visibility['expected']),
            'canEditNumber'=>$canEdit && isset($visibility['number'])
                && workspace_trip_invoice_field_allowed($definition['number'],'edit',$table['id']),
            'canEditAmount'=>$canEdit && isset($visibility['amount'])
                && workspace_trip_invoice_field_allowed($definition['amount'],'edit',$table['id']),
        ];
    }
    $carrierInn=null;
    if ($group==='idle' && $sides['provider']['canViewAmount'] && workspace_trip_carrier_idle_plan_ready()) {
        $id=(int)$record['id'];
        $idle??=workspace_trip_carrier_idle_facts([$id])[$id]??[];
        $carrierInn=$idle['carrierInn']??null;
        $sides['provider']+=['canViewAgreedIdle'=>true,
            'canEditAgreedIdle'=>$sides['provider']['canEditAmount'] && $carrierInn!==null,
            'agreedIdleMinor'=>$idle['amountMinor']??null];
    }
    return ['row'=>$number,'group'=>$group,'version'=>workspace_trip_invoice_version($record,$group,$sides,$carrierInn),'sides'=>$sides,
        'comparison'=>$group==='idle' ? null : workspace_trip_invoice_sides_comparison($sides),'rowVersion'=>$record['updated_at']];
}

function workspace_trip_invoices_read(array $body): array {
    return workspace_with_access_snapshot(static function() use ($body): array {
        [$table,$number,$group]=workspace_trip_invoice_target($body);
        $archive=($_GET['archive']??null)==='1';
        $record=wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND archived=?',[$table['id'],$number,(int)$archive])->fetch();
        if (!$record) throw new ApiError('not_found','Рейс не найден.',404);
        $state=workspace_trip_invoice_state($table,$number,$group,$record,$archive);
        if (workspace_role_matrix_can('trip.billing.view') && $state['sides']['client']['canViewNumber']) {
            require_once __DIR__.'/WorkspaceTripBilling.php';
            try {
                trip_billing_table();
                $state['billingLinks']=trip_billing_settlement_links((int)$record['id'],$group);
            } catch (ApiError $error) {
                if ($error->httpStatus!==403) throw $error;
            }
        }
        return $state;
    });
}

function workspace_trip_invoice_edits(string $group,array $state,array $submitted): array {
    $writes=[];
    foreach ($submitted as $side=>$fields) {
        $definition=WORKSPACE_TRIP_INVOICE_GROUPS[$group][$side]??null;
        if ($definition===null || !is_array($fields) || !$fields || array_diff_key($fields,['number'=>true,'amount'=>true])) {
            throw new ApiError('invalid_trip_invoice','Проверьте поля счета.');
        }
        foreach ($fields as $kind=>$value) {
            if (!$state[$side][$kind==='number' ? 'canEditNumber' : 'canEditAmount']) {
                throw new ApiError('forbidden','Для изменения этого поля счета нет доступа.',403);
            }
            $value ??= '';
            if (!is_string($value) || mb_strlen($value)>20000) throw new ApiError('invalid_trip_invoice','Проверьте длину значения счета.');
            if ($kind==='number') vitrine_validate_single_line($value,['singleLine'=>WORKSPACE_TRIP_INVOICE_NUMBERS],$definition[$kind]);
            else $value=workspace_trip_calc_input($value);
            $previous=$kind==='number' ? ($state[$side]['number']??'') :
                ($state[$side]['amountText']??($state[$side]['amountMinor']===null ? '' : workspace_trip_amount_label($state[$side]['amountMinor'])));
            $writes[$definition[$kind]]=['value'=>$value,'previous'=>$previous,'side'=>$side,'kind'=>$kind];
        }
    }
    return $writes;
}

function workspace_trip_invoice_derived_cells(array $state,array $record,int $tableId): array {
    $cells=[];
    foreach (WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS as $column=>$definition) {
        if ($definition['group']!==$state['group'] || !workspace_can('field',$column,'view',$tableId)) continue;
        $sides=$state['sides'];
        $cells[]=['row'=>$state['row'],'column'=>$column,'rowVersion'=>$record['updated_at'],
            'value'=>workspace_trip_invoice_margin_value($sides['client']['amountMinor'],$sides['provider']['amountMinor'])];
    }
    return $cells;
}

function workspace_trip_invoices_save(array $body,?array $table=null,bool $fromDiadoc=false): array {
    workspace_role_matrix_require('trip.invoices');
    if (in_array($_GET['archive']??null,['1','all'],true)) throw new ApiError('forbidden','Счета архивного рейса доступны только для просмотра.',403);
    $version=$body['version']??null;
    $request=$body['requestId']??null;
    $submitted=$body['sides']??null;
    if (!is_string($version) || !preg_match('/^[0-9a-f]{64}$/D',$version) || !is_string($request) ||
        !preg_match('/^[a-z0-9-]{8,48}$/Di',$request) || !is_array($submitted) || !$submitted) {
        throw new ApiError('invalid_trip_invoice','Проверьте данные для сохранения счетов.');
    }
    return workspace_transaction(static function() use ($body,$version,$request,$submitted,$table,$fromDiadoc): array {
        [$table,$number,$group]=workspace_trip_invoice_target($body,$table);
        $record=wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND archived=FALSE FOR UPDATE',[$table['id'],$number])->fetch();
        if (!$record) throw new ApiError('not_found','Рейс не найден.',404);
        $id=(int)$record['id'];
        $idle=$group==='idle' ? (workspace_trip_carrier_idle_facts([$id])[$id]??[]) : [];
        $state=workspace_trip_invoice_state($table,$number,$group,$record,false,$idle);
        $carrierInn=!empty($state['sides']['provider']['canViewAgreedIdle']) ? ($idle['carrierInn']??null) : null;
        $invoiceFields=$submitted;
        $idlePlanChanged=false;
        if ($group==='idle' && is_array($submitted['provider']??null) && array_key_exists('agreedIdle',$submitted['provider'])) {
            if ($fromDiadoc || empty($state['sides']['provider']['canEditAgreedIdle'])) {
                throw new ApiError('forbidden','Для изменения согласованной суммы простоя нет доступа.',403);
            }
            $raw=$submitted['provider']['agreedIdle']??'';
            $minor=is_string($raw) && strlen($raw)<=80 ? workspace_trip_amount_minor($raw) : null;
            if ($raw!=='' && ($minor===null || $minor<0)) {
                throw new ApiError('invalid_trip_amount','Укажите неотрицательную сумму простоя с точностью до копеек.');
            }
            $beforeIdlePlan=$state['sides']['provider']['agreedIdleMinor'];
            $idlePlanChanged=$beforeIdlePlan!==$minor;
            unset($invoiceFields['provider']['agreedIdle']);
            if (!$invoiceFields['provider']) unset($invoiceFields['provider']);
        }
        $writes=workspace_trip_invoice_edits($group,$state['sides'],$invoiceFields);
        $user=workspace_current_user();
        $dedup='trip-invoices:'.hash('sha256',wjson([$table['id'],$number,$group,$request]));
        $payload=hash('sha256',wjson([$version,$submitted]));
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user['id'],$dedup])->fetchColumn();
        if ($cached) {
            $saved=json_decode($cached,true,512,JSON_THROW_ON_ERROR);
            if (($saved['tripInvoicePayload']??null)!==$payload) throw new ApiError('revision_conflict','Запрос на сохранение уже использован.',409);
            return $state+['changed'=>(bool)$saved['changedCells'] || !empty($saved['idlePlanChanged']),'changedCells'=>$saved['changedCells'],
                'derivedCells'=>workspace_trip_invoice_derived_cells($state,$record,$table['id'])];
        }
        if (!hash_equals($state['version'],$version)) {
            throw new ApiError('revision_conflict',$group==='idle'
                ? 'Счета изменились. Проверьте данные и сохраните ещё раз.'
                : 'Рейс или суммы изменились. Проверьте обновлённый расчёт и сохраните ещё раз.',409);
        }
        if (!$fromDiadoc && array_filter($writes,static fn(array $write): bool=>$write['side']==='provider'
            && $write['value']!==$write['previous'])) {
            require_once __DIR__.'/WorkspaceDiadocRatePosting.php';
            $condition=$group==='terminal' ? "service_key NOT IN ('transport','idle')" : 'service_key=?';
            $parameters=$group==='terminal' ? [$record['id']] : [$record['id'],$group];
            if (diadoc_rate_storage_ready() && wquery('SELECT 1 FROM diadoc_invoice_rate_claims WHERE record_id=? AND '.
                $condition.' LIMIT 1',$parameters)->fetchColumn()) {
                throw new ApiError('diadoc_rate_posted','Расход разнесён по счёту Диадока.',409);
            }
        }

        $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $operation=bin2hex(random_bytes(12));
        $patches=[];
        if ($idlePlanChanged) {
            if ($minor===null) wquery('DELETE FROM trip_carrier_idle_plan WHERE record_id=?',[$id]);
            else wquery('INSERT INTO trip_carrier_idle_plan (record_id,carrier_inn,amount_minor) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE carrier_inn=?,amount_minor=?',[$id,$carrierInn,$minor,$carrierInn,$minor]);
            $state['sides']['provider']['agreedIdleMinor']=$minor;
            workspace_audit(['tableId'=>$table['id'],'recordId'=>$record['id'],'row'=>$number,'column'=>'DM',
                'label'=>'Согласованный простой перевозчика','category'=>'trip-carrier-idle-plan',
                'before'=>$beforeIdlePlan===null ? null : workspace_trip_amount_label($beforeIdlePlan),
                'after'=>$minor===null ? null : workspace_trip_amount_label($minor),
                'action'=>$minor===null ? 'clear' : 'edit','requestId'=>$request,'operationId'=>$operation]);
        }
        foreach ($writes as $column=>$write) {
            if ($write['value']===$write['previous']) continue;
            $patch=vitrine_update_catalog_value($table,$record,$values,$column,$write['value'],$write['previous'],
                $user,$write['value']==='' ? 'clear' : 'edit',$request,$operation,false,publish:false);
            if (!$patch) continue;
            $patches[]=$patch;
            $side=&$state['sides'][$write['side']];
            if ($write['kind']==='number') $side['number']=$write['value']==='' ? null : $write['value'];
            else {
                $side['amountMinor']=workspace_trip_amount_minor($write['value']);
                $side['amountText']=null;
                $side['differenceMinor']=$side['amountMinor']===null || $side['expectedMinor']===null
                    ? null : $side['amountMinor']-$side['expectedMinor'];
            }
            unset($side);
        }
        if ($patches || $idlePlanChanged) {
            wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$record['id']]);
            $record=wquery('SELECT * FROM records WHERE id=?',[$record['id']])->fetch();
            $state['version']=workspace_trip_invoice_version($record,$group,$state['sides'],$carrierInn);
            $state['comparison']=$group==='idle' ? null : workspace_trip_invoice_sides_comparison($state['sides']);
            $state['rowVersion']=$record['updated_at'];
            $rowToken=workspace_table_row_token($record);
            foreach ($patches as &$patch) $patch+=['rowToken'=>$rowToken,'rowVersion'=>$record['updated_at']];
            unset($patch);
            // The realtime relay broadcasts this signal without field-level access filtering.
            workspace_event('row.changed',['tableSlug'=>'vyvoz','row'=>$number,'action'=>'saveTripInvoices','requestId'=>$request]);
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user['id'],$dedup,
            wjson(['tripInvoicePayload'=>$payload,'changedCells'=>$patches,'idlePlanChanged'=>$idlePlanChanged])]);
        return $state+['changed'=>(bool)$patches || $idlePlanChanged,'changedCells'=>$patches,
            'derivedCells'=>workspace_trip_invoice_derived_cells($state,$record,$table['id'])];
    },true);
}
