<?php
declare(strict_types=1);

function vitrine_save_range(?string $directory, array $body): array {
    $cells = $body['cells'] ?? null;
    $request = $body['requestId'] ?? null;
    $paste = $body['action'] === 'pasteRange';
    $clearing = $body['action'] === 'clearRange';
    $insertBefore=$body['insertBefore']??null;
    $insertAfter=$body['insertAfter']??null;
    $insertAnchor=$insertBefore??$insertAfter;
    $wholeRows=$body['insertRows']??null;
    $draftAnchor=$body['insertBeforeDraftAnchor']??null;
    $pasteDay=$body['pasteDay']??null;
    if (!is_array($cells) || !array_is_list($cells) || (!$cells && $wholeRows===null) ||
        !is_string($request) || !preg_match('/^[a-z0-9-]{8,48}$/Di',$request)) {
        throw new ApiError('invalid_range','Проверьте данные диапазона.');
    }
    $orderTable=$directory===null && ($clearing || $insertAnchor!==null) ? workspace_table() : null;
    $slug=$orderTable['slug']??'';
    $active=!in_array($_GET['archive']??null,['1','all'],true);
    $flatInsert=workspace_international_table($slug) && $wholeRows!==null && $insertBefore!==null && $insertAfter===null;
    if ($clearing && (!workspace_vitrine_supports_row_selection($slug) || !$active || isset($body['pasteRequestId']))) {
        throw new ApiError('invalid_range','Выберите ячейки в активной таблице.');
    }
    if ($insertAnchor!==null && (!$paste || $directory!==null || !is_int($insertAnchor)
        || ($insertBefore!==null && ($insertAfter!==null || ($insertBefore<2 && $wholeRows===null)))
        || !$active || ($slug!=='vyvoz' && !$flatInsert))) {
        throw new ApiError('invalid_range','Выберите строку в активной таблице.');
    }
    if ($insertAfter!==null && (count($cells)<2 || ($cells[0]['row']??null)!==$insertAfter)) {
        throw new ApiError('invalid_range','Начните вставку с ячейки «Номер КТК».');
    }
    if ($pasteDay!==null && (!$paste || $directory!==null || !workspace_trip_move_date_valid($pasteDay)
        || ($_GET['archive']??null)==='1' || workspace_table()['slug']!=='vyvoz')) {
        throw new ApiError('invalid_range','Выберите день в активном «Автовывозе».');
    }
    $ids = $targets = [];
    if ($wholeRows!==null) {
        $validAnchor=$insertBefore!==null && ($insertBefore>=2 || ($flatInsert
            ? workspace_vitrine_draft_key($orderTable,$insertBefore) : workspace_trip_draft_key($insertBefore)));
        if (!$validAnchor || !is_array($wholeRows) || !array_is_list($wholeRows) || !$wholeRows || count($wholeRows)>100) {
            throw new ApiError('invalid_range','Выберите строку и вставьте перед ней до 100 целых строк.');
        }
        foreach ($wholeRows as $key) {
            // New clients use separate temporary IDs; accept the previous IDs from open tabs.
            $validKey=$flatInsert ? is_int($key) && (($key>=-1100 && $key<=-1001) || ($key>=-101 && $key<=-2))
                : workspace_trip_draft_key($key);
            if (!$validKey || $key===$insertBefore || isset($targets[$key])) {
                throw new ApiError('invalid_range','Проверьте список вставляемых строк.');
            }
            $targets[$key]=[];
        }
    }
    $invoiceFieldsLocked=null;
    $draftTable=$orderTable;
    foreach ($cells as $index=>$cell) {
        if (!is_array($cell) || !is_int($cell['row']??null) || $cell['row']===0 ||
            ($cell['row']<0 && (!$paste || $directory!==null || ($flatInsert
                ? !isset($targets[$cell['row']]) : !workspace_vitrine_draft_key($draftTable??=workspace_table(),$cell['row'])))) ||
            !is_string($cell['column']??null) || !preg_match('/^(?:[A-Z]{1,3}|U2)$/D',$cell['column']) ||
            !is_string($cell['value']??null) || mb_strlen($cell['value'])>20000 ||
            !is_int($cell['revision']??null) || $cell['revision']<0 ||
            !is_string($cell['baseHash']??null) || !preg_match('/^[0-9a-f]{64}$/D',$cell['baseHash']) ||
            ($clearing && ($cell['value']!=='' || isset($cell['reset']) || isset($cell['source'])))) {
            throw new ApiError('invalid_range','Проверьте данные и длину значений в диапазоне.');
        }
        $row = $cell['row'];
        if ($insertBefore!==null && ($row>=0 || ($wholeRows!==null && !isset($targets[$row])))) {
            throw new ApiError('invalid_range','Выберите вставку в новые строки.');
        }
        $column = $cell['column'];
        if ($directory===null && (in_array($column,WORKSPACE_TRIP_INVOICE_COLUMNS,true) || $column===WORKSPACE_TRIP_IDLE_INVOICE_COLUMN || isset(WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS[$column]))) {
            $invoiceFieldsLocked ??= workspace_table()['slug']==='vyvoz';
            if ($invoiceFieldsLocked) {
                if ($wholeRows===null) throw new ApiError('readonly',WORKSPACE_TRIP_INVOICE_EDIT_NOTE,403);
                unset($cells[$index]);
                continue;
            }
        }
        if ($insertAfter!==null && ($column!=='H' || ($row>0 && $row!==$insertAfter)
            || $row===1 || vitrine_container_input($cell['value'])===null)) {
            throw new ApiError('invalid_range','Вставьте номера КТК в текущую ячейку и новые строки.');
        }
        if (isset($targets[$row][$column])) throw new ApiError('invalid_range','Ячейка указана дважды.');
        $targets[$row][$column] = $cell;
        $ids[$row] = $row;
        $source = $cell['source'] ?? null;
        if (is_array($source) && is_int($source['row']??null) && $source['row']>1) $ids[$source['row']] = $source['row'];
    }

    $user = workspace_current_user()['id'];
    $pasteRequest=$body['pasteRequestId']??null;
    $deliveryRequest=$directory===null ? workspace_trip_delivered_request($body['action'],$body) : null;
    return workspace_transaction(static function() use ($directory,$cells,$request,$paste,$clearing,$ids,$targets,$user,$pasteRequest,$insertAnchor,$insertAfter,$pasteDay,$wholeRows,$draftAnchor,$deliveryRequest,$body,$flatInsert,$orderTable) {
        $cached = wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user,$request])->fetchColumn();
        if ($cached) {
            $result=json_decode($cached,true,512,JSON_THROW_ON_ERROR);
            $result['createdRows']=(object)($result['createdRows']??[]);
            return $result;
        }
        $activity = WorkspaceActivityOperation::$current;
        if ($activity !== null) $activity->range = $clearing ? 'clear' : ($paste ? 'paste' : 'undo');
        $newRows = $removedRows = $restoredRows = $emptyCandidates = [];
        $draftDays=$draftAssignments=$transitDrafts=[];
        $wholeRowDay=$wholeRows!==null && !$flatInsert ? workspace_trip_whole_row_day($orderTable,$insertAnchor,$draftAnchor) : null;
        if ($flatInsert && $insertAnchor>0) {
            $anchor=vitrine_data([$insertAnchor],table:$orderTable)['rows'];
            if (!in_array($insertAnchor,array_column($anchor,'rowIndex'),true)) {
                throw new ApiError('revision_conflict','Строка вставки больше недоступна.',409);
            }
        }
        if ($pasteDay!==null) {
            $table=workspace_table();
            workspace_require('field','F','view',$table['id']);
            $savedTargets=$insertAnchor===null ? array_filter(array_keys($targets),static fn(int $row): bool=>$row>0)
                : ($insertAnchor>0 ? [$insertAnchor] : []);
            if ($savedTargets) {
                $placeholders=implode(',',array_fill(0,count($savedTargets),'?'));
                $records=wquery("SELECT JSON_EXTRACT(values_json,'$.F') AS trip_date,
                    JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.tripClipboardDay')) AS placement
                    FROM records WHERE table_id=? AND row_num IN ($placeholders) AND archived=FALSE FOR UPDATE",
                    [$table['id'],...$savedTargets])->fetchAll();
                if (count($records)!==count($savedTargets) ||
                    array_filter($records,static fn(array $record): bool=>workspace_trip_record_group($record)!==$pasteDay)) {
                    throw new ApiError('trip_day_changed','Группа даты изменилась. Выберите строку заново.',409);
                }
            }
        }
        if (!$paste && $directory===null && is_string($pasteRequest) && preg_match('/^[a-z0-9-]{8,48}$/Di',$pasteRequest)) {
            $saved=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user,$pasteRequest])->fetchColumn();
            $prior=$saved ? json_decode($saved,true,512,JSON_THROW_ON_ERROR) : [];
            $table=workspace_table();
            if ($table['slug']==='vyvoz') foreach ($prior['removedRows']??[] as $row) {
                $changes=$targets[$row]??[];
                if (!array_filter($changes,static fn(array $cell): bool=>workspace_trip_has_content($cell['value']))) continue;
                workspace_require('table',(string)$table['id'],'edit',$table['id']);
                workspace_restore_empty_trip_after_paste($table,$row,$pasteRequest,$user,$request);
                $restoredRows[]=$row;
            }
        }
        $draftSlots = array_filter(array_keys($targets),static fn(int $row): bool=>$row<0);
        if ($draftSlots) {
            $draftData = vitrine_data([$flatInsert ? -1 : min($draftSlots)]);
            $draft = $draftData['tripDraft'];
            if (!$draft) throw new ApiError('forbidden','Нет доступа к созданию строк.',403);
            foreach ($draftSlots as $slot) {
                $firstCell=reset($targets[$slot]);
                $displayDay=$wholeRowDay;
                if ($wholeRowDay===null && !$flatInsert) {
                    $date=workspace_trip_day_draft_value($draftData['table'],$slot,$firstCell['draftAnchor']??null);
                    $displayDay=workspace_trip_date_key($date);
                }
                if ($pasteDay!==null && $displayDay!==$pasteDay && !($insertAnchor!==null && $displayDay===null)) {
                    throw new ApiError('trip_day_changed','Для вставки выберите строки одного дня.',409);
                }
                $transitStatus=null;
                if (($firstCell['draftTransit']??false)===true) {
                    $transitStatus=workspace_trip_transit_draft_status($draftData['table'],$slot);
                    $transitDrafts[$slot]=true;
                }
                $tripStatus=trim($targets[$slot]['A']['value']??'')==='' ? $transitStatus : null;
                foreach ($targets[$slot] as $cell) {
                    if ($cell['revision']!==0 || !hash_equals($draft['baseHash'],$cell['baseHash'])) {
                        throw new ApiError('revision_conflict','Шаблон новой строки изменился. Обновите таблицу.',409);
                    }
                    if (trim($cell['value'])!=='') {
                        $newRows[$slot] ??= workspace_create_record($draftData['table'],null,$displayDay==='flat' ? null : $displayDay,
                            tripStatus:$tripStatus);
                    }
                }
                if ($wholeRows!==null && !$flatInsert && !isset($newRows[$slot])) {
                    $newRows[$slot]=workspace_create_record($draftData['table'],null,$displayDay==='flat' ? null : $displayDay,true);
                }
                unset($ids[$slot]);
                if (isset($newRows[$slot])) {
                    $ids[$newRows[$slot]]=$newRows[$slot];
                    if ($wholeRows===null && $displayDay!==null && ($insertAnchor===null || $slot===$insertAfter)) {
                        $draftAssignments[$slot]=['row'=>$newRows[$slot],'slot'=>($firstCell['draftDaySlot']??null)===true];
                    }
                    if ($wholeRows===null && $displayDay!==null && trim($targets[$slot]['F']['value']??'')!=='') {
                        $draftDays[$newRows[$slot]]=$displayDay;
                    }
                }
            }
        }
        $data = $directory === null ? vitrine_data(array_values($ids)) : null;
        $displayLetters=workspace_international_table($data['table']['slug']??null)
            ? array_column($data['columns'],'displayLetter','letter') : [];
        if (($data['table']['slug']??null)==='vyvoz') {
            $protectedTargets=[];
            $byRow=array_column($data['rows'],null,'rowIndex');
            foreach ($targets as $row=>$changes) {
                if ($row<=0) continue;
                if ($paste && ($changes['Y']['value']??'')!=='' && !empty($byRow[$row]['expenseVatNeedsReview'])) {
                    throw new ApiError('expense_vat_confirmation_required',
                        'Y'.$row.' · Откройте «Расход» и подтвердите сумму в редакторе.',409);
                }
                $protected=array_intersect_key($changes,WORKSPACE_TRIP_DELIVERED_FIELDS);
                if (isset($changes['W']) && WorkspaceTripFormula::usesDistance($byRow[$row]['tripFormulas']['Y']??null)) {
                    $protected['Y']=true;
                }
                $vehicle=$changes['O']??null;
                if ($paste && ($vehicle['value']??'')!=='' && workspace_trip_transport_copy_source($vehicle['source']??null,'O')) {
                    $source=$byRow[$vehicle['source']['row']??0]??null;
                    if ($source!==null && ($source['values']['S']??'')!==($byRow[$row]['values']['S']??'')) $protected['S']=true;
                }
                if ($protected) $protectedTargets[$row]=$protected;
            }
            if ($protectedTargets) workspace_trip_require_delivered_confirmation($data['table'],$protectedTargets,$deliveryRequest);
        }
        $directoryRows = $directory === null ? [] :
            array_column(workspace_directory_grid_data($directory,array_keys($targets))['rows'],null,'rowIndex');
        $versions = $results = $updated = $refreshUnload = $carrierPatches = [];
        $batchTripDates=($data['table']['slug']??null)==='vyvoz' &&
            count(array_filter($targets,static fn(array $changes,int $row): bool=>$row>0 && isset($changes['F']),ARRAY_FILTER_USE_BOTH))>1;
        $changedTripDates=[];
        $carrierEffects=[];
        $collectCarrierEffect=static function(int $row,array $effect) use (&$carrierEffects): void {
            $carrierEffects[$row]=$effect;
        };

        $order = array_keys($cells);
        if ($directory === null) {
            $rowOrder = array_flip(array_keys($targets));
            // Validate dependent values against the inputs from the same paste, regardless of column positions.
            $priority = static function(array $cell) use ($data,$targets): int {
                $column=$cell['column'];
                if ($data['table']['slug']==='vyvoz' && $column==='O' &&
                    isset($targets[$cell['row']]['S']) && ($targets[$cell['row']]['Y']['value']??'')!=='' &&
                    workspace_trip_transport_copy_source($cell['source']??null,'O')) return 2;
                return ['B'=>-1,'F'=>-1,'X'=>-1,'K'=>1,'Y'=>1][$column]??0;
            };
            usort($order,static fn(int $a,int $b): int=>
                [$rowOrder[$cells[$a]['row']],$priority($cells[$a]),$a] <=>
                [$rowOrder[$cells[$b]['row']],$priority($cells[$b]),$b]);
        }
        foreach ($order as $index) {
            $cell = $cells[$index];
            $row = $cell['row'];
            $column = $cell['column'];
            $value = $cell['value'];
            if ($row<0 && trim($value)==='') continue;
            $reset = !$paste && $directory === null && ($cell['reset']??false) === true;
            $clear = $value === '' && !$reset;
            $cell = array_intersect_key($cell,array_flip(['row','column','value','revision','baseHash','source','transportRevisions']));
            $cell['requestId'] = $request.':'.$index;
            $cell['reset'] = $reset;
            $cell['editAction'] = $clear ? 'clear' : ($paste ? 'paste' : 'undo');
            unset($cell['paste']);
            if ($paste && !$clear && $directory === null) $cell['paste'] = ['source'=>$cell['source']??null];
            if (!$paste && !$clear && $directory===null && $column==='B' && isset($cells[$index]['orderStatus'])) {
                $cell['orderStatus'] = $cells[$index]['orderStatus'];
            }
            if (!$paste && !$clear && $directory===null && isset($cells[$index]['tripChargeOption'])) {
                $cell['tripChargeOption']=$cells[$index]['tripChargeOption'];
            }
            if (!$paste && !$clear && $directory===null && isset($cells[$index]['fieldColorStatus'])) {
                $cell['fieldColorStatus']=$cells[$index]['fieldColorStatus'];
            }
            try {
                if ($directory === null) {
                    $cell['row'] = $newRows[$row] ?? $row;
                    if (isset($newRows[$row],$byRow[$cell['row']])) {
                        $cell['baseHash']=$byRow[$cell['row']]['baseHash'];
                    }
                    if (isset($updated[$row][$column])) $cell['revision'] = $updated[$row][$column];
                    // Read destination fields changed by earlier cells while keeping the original clipboard snapshot.
                    $refreshTransport=$column==='O' && isset($carrierPatches[$row]);
                    if ($refreshTransport && isset($cell['transportRevisions'])) {
                        workspace_trip_transport_copy_check($byRow[$cell['row']],$cell['transportRevisions'],array_keys($carrierPatches[$row]));
                        $cell['transportRevisions']=array_replace($cell['transportRevisions'],$carrierPatches[$row]);
                    }
                    $state = ($column==='K' && isset($refreshUnload[$row])) || $refreshTransport
                        ? vitrine_data([$cell['row']],table:$data['table']) : $data;
                    $batchTripDate=$batchTripDates && $row>0 && $column==='F';
                    $result = vitrine_table_cell($cell,$state,$data['rows'],batchTripDateEvents:$batchTripDate,
                        collectCarrierEffect:$collectCarrierEffect,replaceTripExpense:isset($targets[$row]['Y']),
                        createdInTransit:isset($newRows[$row],$transitDrafts[$row]));
                    if ($batchTripDate && $result['revision']>$cell['revision']) $changedTripDates[]=$row;
                    if ($paste && $row>0 && !empty($result['emptyTripCandidate'])) $emptyCandidates[$row]=true;
                    unset($result['emptyTripCandidate']);
                    if ($column==='B' && isset($targets[$row]['K'])) $refreshUnload[$row] = true;
                    if ($column==='S' && isset($targets[$row]['O'])) $carrierPatches[$row]=['S'=>$result['revision']];
                    foreach (array_merge($result['unloadCells']??[],$result['dependentCells']??[]) as $patch) {
                        if ($column==='S' && isset($carrierPatches[$row]) && in_array($patch['column'],['O','P'],true)) {
                            $carrierPatches[$row][$patch['column']]=$patch['revision'];
                        }
                        $next = $targets[$row][$patch['column']]??null;
                        if ($next && ($updated[$row][$patch['column']]??$next['revision'])+1===$patch['revision']) {
                            $updated[$row][$patch['column']] = $patch['revision'];
                        }
                    }
                } else {
                    $beforeAudit = $activity?->auditCount;
                    if ($directory === 'employees' && $column === 'C') {
                        throw new ApiError('readonly','Откройте редактор ячейки для смены пароля.',403);
                    }
                    $state = $directoryRows[$row]??null;
                    if (!$state || !array_key_exists($column,$state['values']) || !empty($state['readOnly'][$column])) {
                        throw new ApiError('readonly','Ячейка доступна только для просмотра.',403);
                    }
                    $hash = $cell['baseHash'];
                    $version = $versions[$row][$hash]??null;
                    if ($version) {
                        if ($cell['revision']!==$version['before']) workspace_directory_conflict();
                        $cell['revision'] = $version['after'];
                        $cell['baseHash'] = $version['hash'];
                    }
                    $result = workspace_order_status_directory($directory)!==null
                        ? workspace_client_order_status_grid_edit($cell,false,$directory) : match ($directory) {
                        'entries' => workspace_catalog_directory_edit($cell),
                        'clients' => workspace_client_grid_edit($cell),
                        'employees' => workspace_employee_grid_edit($cell),
                        'flight-statuses' => workspace_flight_status_grid_edit($cell),
                        default => throw new ApiError('readonly','Запись доступна только для просмотра.',403),
                    };
                    $versions[$row][$hash] = ['before'=>$version['before']??$cell['revision'],
                        'after'=>$result['revision'],'hash'=>$result['baseHash']];
                    if ($activity !== null && $activity->auditCount > $beforeAudit) $activity->cell($cell['editAction'],true);
                }
            } catch (ApiError $error) {
                $knownColumn = $directory === null
                    ? in_array($column,array_column($data['columns'],'letter'),true)
                    : array_key_exists($column,$directoryRows[$row]['values']??[]);
                if ($knownColumn && class_exists(DiagnosticsRequest::class, false)) DiagnosticsRequest::$active?->setField($column);
                $day=workspace_trip_day_draft_date($row);
                $draftNumber=$flatInsert ? array_search($row,$wholeRows,true)+1 : abs($row);
                $displayLetter=$displayLetters[$column]??$column;
                $label = $row<0
                    ? 'Новая строка '.($day===null || $flatInsert ? $draftNumber : 'на '.vitrine_compact_display($day,'date')).', столбец '.$displayLetter
                    : $displayLetter.($directoryRows[$row]['rowLabel']??$row);
                $message = $clearing && $error->publicCode==='revision_conflict'
                    ? 'Ячейку изменил коллега. Закройте подтверждение и выделите диапазон заново.'
                    : $error->publicMessage;
                throw new ApiError($error->publicCode,$label.' · '.$message,$error->httpStatus);
            }
            $results[$index] = ['row'=>$row,'column'=>$column,'result'=>$result];
        }
        if ($carrierEffects) workspace_trip_transport_confirm_carrier($data['table'],$carrierEffects,$body);
        if ($emptyCandidates) {
            $table=$data['table'];
            $numbers=array_keys($emptyCandidates);
            $slots=implode(',',array_fill(0,count($numbers),'?'));
            $records=wquery("SELECT * FROM records WHERE table_id=? AND row_num IN ($slots) AND archived=FALSE FOR UPDATE",
                [$table['id'],...$numbers])->fetchAll();
            $byNumber=array_column($records,null,'row_num');
            $ordered=[];
            foreach ($numbers as $number) {
                if (isset($byNumber[$number])) $ordered[]=$byNumber[$number];
            }
            $removedRows=workspace_remove_empty_trips_after_paste($table,$ordered,$request,$user);
        }
        foreach ($restoredRows as $row) {
            $values=wquery('SELECT values_json FROM records WHERE table_id=? AND row_num=?',[$data['table']['id'],$row])->fetchColumn();
            if (!workspace_trip_values_have_content(json_decode($values,true,512,JSON_THROW_ON_ERROR))) {
                throw new ApiError('revision_conflict','После вставки строка изменилась. Отмена не выполнена.',409);
            }
        }
        foreach ($draftDays as $row=>$day) workspace_trip_set_display_day($data['table']['id'],$row,$day);
        if ($draftAssignments) workspace_trip_claim_draft_slots($data['table'],$draftAssignments,$request,true);
        if ($pasteDay!==null && $insertAnchor===null) foreach ($targets as $row=>$columns) {
            if ($row>0 && isset($columns['F']) && !in_array($row,$removedRows,true)) {
                workspace_trip_set_display_day($data['table']['id'],$row,$pasteDay);
            }
        }
        if ($wholeRows!==null && !$flatInsert) {
            workspace_trip_insert_whole_rows($data['table'],$wholeRowDay,$insertAnchor,array_values($newRows),$request);
        } elseif ($insertAnchor!==null && !$flatInsert && $newRows) {
            $anchorRow=$insertAnchor>0 ? $insertAnchor : $newRows[$insertAnchor];
            $inserted=array_diff_key($newRows,[$insertAnchor=>true]);
            workspace_trip_insert_order($data['table'],$anchorRow,array_values($inserted),$insertAfter!==null);
        }
        if ($newRows) workspace_publish_inserted_rows($data['table'],array_values($newRows),$user,$request);
        if ($changedTripDates) {
            workspace_event('row.changed',['tableSlug'=>'vyvoz','action'=>'moveTripRange','actorId'=>$user,'requestId'=>$request]
                +workspace_undo_broadcast_rows($changedTripDates));
        }
        ksort($results);
        $result = ['cells'=>array_values($results),'createdRows'=>(object)$newRows];
        if ($removedRows) $result['removedRows']=$removedRows;
        if ($restoredRows) $result['restoredRows']=$restoredRows;
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user,$request,wjson($result)]);
        return $result;
    },$directory===null);
}
