<?php
declare(strict_types=1);

require_once __DIR__.'/VitrineClipboard.php';
require_once __DIR__.'/WorkspaceVitrine.php';
require_once __DIR__.'/WorkspaceTripDates.php';

function workspace_trip_search_records(array $table,string $from,string $where,array $args): PDOStatement {
    $canViewDocuments=workspace_fleet_trip_documents_can_view($table['id']);
    $canViewPhone=workspace_can('field','Q','view',$table['id']);
    $canViewDriver=workspace_can('field','P','view',$table['id']);
    $driverCatalog=workspace_fleet_catalog('fleet-drivers');
    $documents=$canViewDocuments
        ? 'd.document_text,doc.driver_id AS document_driver_id,doc.'.implode(',doc.',workspace_fleet_document_fields())
        : 'NULL AS document_text,NULL AS document_driver_id';
    $joinDocuments=$canViewDocuments ? 'LEFT JOIN fleet_trip_documents d ON d.record_id=r.id
        LEFT JOIN fleet_driver_documents doc ON doc.driver_id=driver.id' : '';
    $phones=$canViewPhone ? 'p.phone,p.additional_phone' : 'NULL AS phone,NULL AS additional_phone';
    $joinPhones=$canViewPhone ? 'LEFT JOIN fleet_driver_profiles p ON p.entry_id=driver.id' : '';
    $driverName=$canViewDriver ? 'driver.name' : 'NULL';
    $joinDriver=($canViewDriver || $canViewDocuments || $canViewPhone) ? "LEFT JOIN record_references dr ON dr.record_id=r.id AND dr.field_key='P'
        LEFT JOIN cell_versions dp ON dp.record_id=r.id AND dp.field_key='P'
        LEFT JOIN fleet_trip_origins os ON os.record_id=r.id AND os.field_key='P' AND COALESCE(dp.active,0)=0
        LEFT JOIN catalog_entries driver ON driver.id=COALESCE(dr.entry_id,os.entry_id) AND driver.catalog_id=$driverCatalog" : '';
    return wquery("SELECT r.row_num,r.values_json,$documents,$phones,$driverName AS driver_name,
        (SELECT JSON_OBJECTAGG(rr.field_key,JSON_OBJECT('id',e.id,'catalogId',e.catalog_id,'name',e.name))
         FROM record_references rr JOIN catalog_entries e ON e.id=rr.entry_id
         WHERE rr.record_id=r.id AND rr.field_key NOT IN ('O','P','Q','R')) AS cell_references, cv.status_id
        $from
        LEFT JOIN cell_versions cv ON cv.record_id=r.id AND cv.field_key='A'
        $joinDriver $joinPhones $joinDocuments $where ORDER BY r.row_num DESC",$args);
}

function workspace_trip_search_group_matches(array $table,array $rows,string $search,bool $checkFilters=false): ?array {
    try {
        if ($checkFilters && workspace_column_filters($table)) return null;
        $slots=implode(',',array_fill(0,count($rows),'?'));
        $records=workspace_trip_search_records($table,'FROM records r',
            "WHERE r.table_id=? AND r.archived=0 AND r.row_num IN ($slots)",[$table['id'],...$rows]);
        return array_fill_keys(workspace_trip_search_ids($table,$records,$search,null),true);
    } catch (Throwable $error) {
        // A failed preview must not cancel the reorder while its write transaction is intact.
        if (!workspace_db()->inTransaction()) throw $error;
        return null;
    }
}

// Case folding and whitespace normalization do not affect a sequence of ASCII digits.
function workspace_trip_search_predicate(string $query,array $spaces): Closure {
    return preg_match('/\A[0-9]+\z/',$query)===1
        ? static fn(string $value): bool=>str_contains($value,$query)
        : static fn(string $value): bool=>$value!=='' && mb_stripos(str_replace($spaces,' ',$value),$query)!==false;
}

function workspace_trip_search_ids(array $table,PDOStatement $records,string $query,?int $limit=WORKSPACE_MANIFEST_LIMIT): array {
    $spaces=["\u{00A0}","\u{202F}"];
    $query=trim(str_replace($spaces,' ',$query));
    if ($query==='') return [];
    $rowNumber=ctype_digit($query) ? (int)$query : 0;
    $numeric=preg_match('/[0-9]/',$query)===1;
    $contains=workspace_trip_search_predicate($query,$spaces);
    $columns=array_filter($table['columns'],static fn(array $column): bool=>
        workspace_vitrine_field_visible($column,$table['id']) &&
        ($column['letter']!=='R' || workspace_fleet_trip_documents_can_view($table['id'])));
    $visible=array_fill_keys(array_column($columns,'letter'),true);
    $invoiceMargins=($_GET['tripView']??null)==='counterparty-settlements'
        ? array_intersect_key(WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS,$visible) : [];
    $compact=vitrine_trip_compact_inputs($columns);
    $slots=array_fill_keys(array_column(array_filter($columns,static fn(array $column): bool=>
        mb_strtolower(trim($column['label']))==='слот'),'letter'),true);
    $links=vitrine_catalog_links($table);
    $phoneColumn=$links['P']['phoneTarget']??null;
    $margin=workspace_trip_margin_enabled($table);
    $storageCatalog=workspace_trip_storage_catalog($table,$columns,$links);
    $servicesEnabled=workspace_trip_services_enabled($table);
    $operations=array_filter($columns,static fn(array $column): bool=>isset($column['tripServiceOperation']));
    $storageEnabled=workspace_trip_storage_enabled($table);
    $calculated=$storageEnabled
        ? workspace_trip_calculation_columns($storageCatalog,array_keys($visible),$servicesEnabled,
            in_array(true,array_column($columns,'tripServiceSubtotal'),true)) : [];
    $fullStorageAccess=!empty($calculated['BF']['field']);
    $readUnloadContacts=isset($visible['L']);
    $unloadPoints=isset($links['K']) && (isset($visible['K']) || $readUnloadContacts)
        ? workspace_trip_search_unload_points($links['K']['id'],$readUnloadContacts) : [];
    $unloadPhones=$readUnloadContacts ? workspace_unload_additional_phones($unloadPoints) : [];
    $dependentLinks=array_filter($links,static fn(array $link): bool=>isset($link['target'],$visible[$link['target']]) &&
        $link['kind']!=='unload-points');
    $operatorCatalogs=array_column(array_filter($dependentLinks,
        static fn(array $link): bool=>$link['kind']==='edo-counterparties'),'id','id');
    $orderedParties=[];
    foreach (array_keys(WORKSPACE_TRIP_ORDERED_EDO_PARTIES) as $field) {
        $link=$links[$field]??null;
        $target=$link['target']??null;
        if (($link['kind']??null)!=='edo-counterparties' || (!isset($visible[$field]) && ($field==='AG' || !isset($visible[$target]))) ||
            !workspace_can('catalog',(string)$link['id'],'view',$table['id'])) continue;
        $orderedParties[$field]=['catalogId'=>$link['id'],'target'=>$target,
            'directory'=>workspace_trip_ordered_party_directory($link['id'],prefetchProfiles:isset($operatorCatalogs[$link['id']]))];
    }
    // EDO bindings share a catalog's profile operators, regardless of the trip role.
    $dependentValues=$operatorsByCatalog=[];
    foreach ($dependentLinks as $field=>$link) {
        $dependentValues[$field]=$link['kind']==='edo-counterparties'
            ? ($operatorsByCatalog[$link['id']]??=vitrine_catalog_values($link))
            : vitrine_catalog_values($link);
    }
    $logistPeople=isset($visible['AM']) ? workspace_carrier_logist_people() : [];
    $names=array_map(static fn(array $link): array=>vitrine_trip_people_catalog_names($link['id']),
        array_intersect_key($dependentLinks,['B'=>true,'S'=>true]));
    $statuses=isset($visible['A']) ? array_column(workspace_status_catalog($table)['statuses'],'name','id') : [];
    $shortQuery=mb_strlen($query)<=2;
    $preferredFields=$shortQuery ? ['A'=>true,'B'=>true] : [];
    if ($shortQuery && $numeric) $preferredFields+=['H'=>true,'F'=>true,'D'=>true,'V'=>true];
    $preferredFields=array_intersect_key($preferredFields,$visible);
    foreach ($dependentLinks as $link) unset($preferredFields[$link['target']]);
    $computedFields=array_intersect_key($invoiceMargins+$calculated+array_fill_keys([
        'Z',...WORKSPACE_TRIP_STORAGE_FIELDS,...array_column($operations,'letter'),
    ],true),$visible);
    // Amounts and days contain only digits, separators and a sign. A legacy value may still match the query.
    $computedCanMatch=preg_match('/[^0-9 ,.+-]/',$query)!==1;
    $numericMargin=$margin || (bool)$invoiceMargins;
    $canJoin=!str_contains($query,"\0");
    $personFields=['AL'=>true,'AM'=>true];
    $formattedFields=$slots+$personFields;
    if ($numeric) {
        $formattedFields+=array_fill_keys(array_keys(array_filter($compact,static fn($kind)=>$kind!=='container')),true);
        if ($phoneColumn!==null) $formattedFields[$phoneColumn]=true;
        if ($margin) $formattedFields+=['X'=>true,'Y'=>true];
    }
    $formattedFields=array_intersect_key($formattedFields,$visible);
    $formattedMatches=[];
    $pointContacts=[];
    $matches=[];
    while ($record=$records->fetch()) {
        $number=(int)$record['row_num'];
        if ($number===$rowNumber) {
            $matches[]=$number;
        } else {
            $values=json_decode($record['values_json'],true);
            $references=json_decode($record['cell_references']??'{}',true);
            $status=$statuses[(int)$record['status_id']]??null;
            foreach ($preferredFields as $field=>$_) {
                $reference=$references[$field]??null;
                $value=$reference!==null ? vitrine_catalog_reference_label($reference,$links[$field]??null)
                    : ($field==='A' && $status!==null ? $status : workspace_string($values[$field]??''));
                if (!$contains($value)) continue;
                $matches[]=$number;
                if ($limit!==null && count($matches)===$limit) break 2;
                continue 2;
            }
            if ($numeric && ($computedCanMatch || workspace_trip_search_matches_fields($values,$computedFields,$contains))) {
                foreach ($invoiceMargins as $field=>$projection) {
                    [$income,$cost]=$projection['input'];
                    $values[$field]=isset($visible[$income],$visible[$cost]) ? workspace_trip_invoice_margin($values,$projection['input']) : '';
                }
                if ($numericMargin && isset($visible['Z'])) $values['Z']=workspace_trip_margin($values);
                if ($storageCatalog!==null && !empty($values['BB'])) {
                    $storage=workspace_trip_storage_result($values,$references,$storageCatalog,$fullStorageAccess,
                        overrides:$servicesEnabled ? ($values['tripStorageOverrides']??[]) : []);
                    $values=array_replace($values,['BF'=>$storage['value']],$storage['days']??[]);
                }
                workspace_trip_apply_totals($values,$calculated,$servicesEnabled,isset($values['tripServices']));
                if ($operations) {
                    $services=$values['tripServices']??workspace_trip_services_legacy($values,$values['tripChargeOptions']??[]);
                    $values=array_replace($values,workspace_trip_service_operation_amounts($services,$operations));
                }
            }
            if ($status!==null) $values['A']=$status;
            $pointId=$references['K']['id']??0;
            $point=$unloadPoints[$pointId]??null;
            if (!empty($values['tripUnloadPoints'])) {
                $view=workspace_trip_unload_view($values['tripUnloadPoints'],$unloadPoints,$unloadPhones,$readUnloadContacts);
                $values['K']=$view['value'];
                if ($readUnloadContacts) $values['L']=$view['contact'];
            } elseif ($point!==null) {
                $values['K']=$point['address'];
                if ($readUnloadContacts) $values['L']=$pointContacts[$pointId]??=workspace_unload_trip_contact($point,$unloadPhones[$pointId]??[]);
            }
            if ($record['driver_name']!==null) $values['P']=$record['driver_name'];
            if ($record['document_driver_id']!==null) $values['R']=workspace_fleet_trip_documents_text($record);
            elseif ($record['document_text']!==null) $values['R']=$record['document_text'];
            if ($phoneColumn!==null && $record['phone']!==null) {
                $values[$phoneColumn]=workspace_fleet_driver_phone_display($record['phone'],$record['additional_phone']);
            }
            foreach ($references as $field=>$reference) {
                if ($field==='AG' && !isset($orderedParties[$field])) continue;
                if (!in_array($field,['K','O','P','Q','R'],true)) {
                    $values[$field]=vitrine_catalog_reference_label($reference,$links[$field]??null);
                }
            }
            vitrine_apply_catalog_dependents($values,$references,$dependentLinks,$names,$dependentValues);
            foreach ($orderedParties as $field=>$party) {
                $reference=$references[$field]??null;
                $ids=workspace_trip_ordered_party_ids($field,$values,
                    $reference && $reference['catalogId']===$party['catalogId'] ? $reference['id'] : 0);
                if ($ids && isset($visible[$field])) {
                    $values[$field]=implode(' · ',workspace_trip_ordered_party_labels($ids,$party['directory']));
                }
                if (isset($visible[$party['target']]) && ($field==='AG' || $ids)) {
                    $values[$party['target']]=workspace_trip_ordered_party_operators($ids,$party['directory']);
                }
            }
            if (isset($visible['AM']) && !empty($values['tripLogistAccountId'])) {
                $values['AM']=$logistPeople[(int)$values['tripLogistAccountId']]['label']??'';
            }
            if ($storageEnabled && workspace_trip_terminal_fields_blocked($values['E']??null)) {
                $values=array_replace($values,array_fill_keys(array_keys(WORKSPACE_TRIP_TERMINAL_FIELDS),
                    WORKSPACE_TRIP_TERMINAL_FIELDS_PLACEHOLDER));
            }
            $rawValues=array_intersect_key($values,$visible);
            $matched=!$shortQuery && ($contains(workspace_string($rawValues['A']??'')) || $contains(workspace_string($rawValues['B']??'')));
            $strings=[];
            if (!$matched) {
                $strings=array_map(static fn($value): string=>is_string($value) ? $value : workspace_string($value),$rawValues);
                // The separator cannot occur in the query, so a match cannot cross cell boundaries.
                if ($canJoin) {
                    $matched=$contains(implode("\0",$strings));
                } else {
                    foreach ($strings as $value) {
                        if ($contains($value)) {
                            $matched=true;
                            break;
                        }
                    }
                }
            }
            if ($matched) {
                $matches[]=$number;
            }
            foreach ($matched ? [] : array_intersect_key($rawValues,$formattedFields) as $field=>$raw) {
                if ($raw==='' || $raw===null) continue;
                $value=$strings[$field];
                $cacheKey=gettype($raw).':'.$value;
                $shownMatches=$formattedMatches[$field][$cacheKey]??null;
                if ($shownMatches===null) {
                    $display=match (true) {
                        isset($personFields[$field])=>workspace_account_short_names($value),
                        isset($slots[$field])=>vitrine_slot_input($value)??$value,
                        $field===$phoneColumn=>workspace_fleet_trip_phone_display($value),
                        $numericMargin && in_array($field,['X','Y'],true)=>($amount=workspace_trip_amount_minor($raw))!==null
                            ? workspace_trip_amount_label($amount) : $value,
                        default=>vitrine_compact_display($value,$compact[$field]),
                    };
                    $shownMatches=$display!==$value && $contains($display);
                    if (!$shownMatches && ($compact[$field]??null)==='date' && (is_int($raw) || is_float($raw))) {
                        $date=$field==='F' ? workspace_trip_date_key($raw) : workspace_trip_storage_date($raw);
                        $shownMatches=$date!==null && $contains(vitrine_compact_display($date,'date'));
                    }
                    if (strlen($value)<=128 && count($formattedMatches[$field]??[])<1024) {
                        $formattedMatches[$field][$cacheKey]=$shownMatches;
                    }
                }
                if ($shownMatches) {
                    $matches[]=$number;
                    break;
                }
            }
        }
        if ($limit!==null && count($matches)===$limit) break;
    }
    return $matches;
}

function workspace_trip_search_matches_fields(array $values,array $fields,Closure $contains): bool {
    foreach ($fields as $field=>$_) {
        if (isset($values[$field]) && $contains(workspace_string($values[$field]))) return true;
    }
    return false;
}
