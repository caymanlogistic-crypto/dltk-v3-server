<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceVitrine.php';
require_once __DIR__.'/WorkspaceAnalytics.php';
require_once __DIR__.'/WorkspaceCatalogDirectory.php';
require_once __DIR__.'/DiadocArchive.php';

const TERMINAL_INVOICE_ACCESS = 'trip.terminal-invoices.view';
const TERMINAL_INVOICE_APPROVE = 'trip.terminal-invoices.approve';
const TERMINAL_INVOICE_LINE_LIMIT = 500;
const TERMINAL_INVOICE_FILE_LIMIT = 12_000_000;
const TERMINAL_INVOICE_TYPES = ['ProformaInvoice','XmlProformaInvoice','Invoice','Nonformalized'];

function terminal_invoices_can_view(array $table): bool {
    if (($table['slug']??null)!=='vyvoz' || !workspace_role_matrix_can(TERMINAL_INVOICE_ACCESS)
        || !workspace_can('table',(string)$table['id'],'view',$table['id'])) return false;
    foreach (['E','F','H'] as $field) if (!terminal_invoice_visible($table,$field)) return false;
    $catalog=vitrine_catalog_links($table)['E']['id']??null;
    return $catalog!==null && workspace_can('catalog',(string)$catalog,'view',$table['id']);
}

function terminal_invoices_access(): array {
    workspace_role_matrix_require(TERMINAL_INVOICE_ACCESS);
    $table=workspace_table('vyvoz');
    if (!terminal_invoices_can_view($table)) {
        throw new ApiError('forbidden','Для работы со счетами нужен доступ к терминалам, датам и контейнерам рейсов.',403);
    }
    return $table+['terminalInvoiceCatalog'=>vitrine_catalog_links($table)['E']['id']];
}

function terminal_invoice_visible(array $table,string $field): bool {
    $column=array_column($table['columns'],null,'letter')[$field]??null;
    return $column!==null && workspace_vitrine_field_visible($column,$table['id']);
}

function terminal_invoice_can_approve(array $table): bool {
    return workspace_role_matrix_can(TERMINAL_INVOICE_APPROVE) && terminal_invoice_visible($table,'DD');
}

function terminal_invoice_date(mixed $value): ?string {
    if (is_string($value) && preg_match('/^\d{1,5}(?:\.0+)?$/D',trim($value))) $value=(int)$value;
    return workspace_analytics_source_date($value);
}

function terminal_invoice_container(mixed $value): string {
    if (!is_string($value)) return '';
    $container=preg_replace('/[\s\p{Pd}\x{00a0}]+/u','',mb_strtoupper($value));
    $container=strtr($container??'',['А'=>'A','В'=>'B','Е'=>'E','К'=>'K','М'=>'M','Н'=>'H',
        'О'=>'O','Р'=>'P','С'=>'C','Т'=>'T','У'=>'Y','Х'=>'X']);
    return preg_match('/^[A-Z]{4}\d{7}$/D',$container) ? $container : '';
}

function terminal_invoice_id(mixed $value): int {
    if (!is_int($value) && !is_string($value)) return 0;
    return filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
}

function terminal_invoice_status(array $row): string {
    if ($row['approval']!==null) return 'approved';
    return 'needs_review';
}

function terminal_invoice_header(array $row): array {
    $assignments=json_decode($row['linked_trips'],true,16,JSON_THROW_ON_ERROR);
    return ['id'=>(int)$row['id'],'number'=>$row['invoice_number'],'date'=>$row['invoice_date'],
        'terminal'=>$row['terminal_name'],'totalMinor'=>(int)$row['total_minor'],'lineCount'=>(int)$row['line_count'],
        'tripCount'=>count(array_unique($assignments)),'status'=>terminal_invoice_status($row)];
}

function terminal_invoice_record_query(): string {
    return 'SELECT t.*,e.name AS terminal_name,JSON_LENGTH(t.source_lines) AS line_count
        FROM terminal_invoice_documents t JOIN catalog_entries e ON e.id=t.terminal_id WHERE e.catalog_id=?';
}

function terminal_invoice_read(array $table,int $id,bool $lock=false): array {
    $row=wquery(terminal_invoice_record_query().' AND t.id=?'.($lock ? ' FOR UPDATE OF t' : ''),
        [$table['terminalInvoiceCatalog'],$id])->fetch();
    if (!$row) throw new ApiError('not_found','Счёт терминала не найден.',404);
    return $row;
}

function terminal_invoice_list(array $table,string $search,int $before): array {
    $where='';
    $parameters=[$table['terminalInvoiceCatalog']];
    if ($search!=='') {
        $byInn=preg_match('/^(?:\d{10}|\d{12})$/D',$search)===1;
        $where.=' AND (LOCATE(?, t.invoice_number)>0 OR LOCATE(?, e.name)>0'.($byInn ? ' OR t.seller_inn=?' : '').')';
        array_push($parameters,$search,$search);
        if ($byInn) $parameters[]=$search;
    }
    if ($before) {
        $anchor=terminal_invoice_read($table,$before);
        $where.=' AND (t.invoice_date<? OR (t.invoice_date=? AND t.id<?))';
        array_push($parameters,$anchor['invoice_date'],$anchor['invoice_date'],$before);
    }
    $rows=wquery(terminal_invoice_record_query().$where.' ORDER BY t.invoice_date DESC,t.id DESC LIMIT 201',$parameters)->fetchAll();
    $more=count($rows)>200;
    if ($more) array_pop($rows);
    return ['invoices'=>array_map('terminal_invoice_header',$rows),'canApprove'=>terminal_invoice_can_approve($table),
        'nextBefore'=>$more ? (int)$rows[array_key_last($rows)]['id'] : null];
}

function terminal_invoice_locations(int $catalog,int $terminal,string $inn,?int $invoiceId=null): array {
    // Older invoices predate manual edits. Their original mapping remains in catalog_details.
    if ($invoiceId!==null) {
        $snapshot=workspace_client_catalog_metadata('terminal_invoice_locations_'.$invoiceId);
        if ($snapshot) return $snapshot;
    }
    $entries=wquery('SELECT id,name FROM catalog_entries WHERE catalog_id=? ORDER BY id',[$catalog])->fetchAll();
    $selected=array_column($entries,'name','id')[$terminal]??null;
    if ($selected===null) return [];
    $base=vitrine_catalog_key(workspace_terminal_tariff_base($selected));
    $details=$invoiceId===null ? workspace_terminal_directory_details($catalog)
        : workspace_client_catalog_metadata('catalog_details_'.$catalog);
    $locations=[];
    foreach ($entries as $entry) {
        if (vitrine_catalog_key(workspace_terminal_tariff_base($entry['name']))!==$base) continue;
        $values=workspace_terminal_requisite_values($details,(int)$entry['id']);
        preg_match_all('/(?<!\d)(?:\d{12}|\d{10})(?!\d)/D',(string)$values['F'],$numbers);
        if (in_array($inn,$numbers[0],true)) $locations[(int)$entry['id']]=$entry['name'];
    }
    return $locations;
}

function terminal_invoice_trip_records(array $table,array $invoice,?array $only=null,bool $lock=false): array {
    if ($only===[]) return [];
    require_once __DIR__.'/WorkspaceTerminalTariffs.php';
    $locations=terminal_invoice_locations($table['terminalInvoiceCatalog'],(int)$invoice['terminal_id'],$invoice['seller_inn'],(int)$invoice['id']);
    if (!$locations) return [];
    $slots=implode(',',array_fill(0,count($locations),'?'));
    $selected=$only===null ? '' : ' AND r.id IN ('.implode(',',array_fill(0,count($only),'?')).')';
    $records=wquery("SELECT r.*,client.entry_id AS billing_client,v.value AS edited_status,v.active AS status_edited,
        status_entry.name AS selected_status
        FROM records r LEFT JOIN record_references rr ON rr.record_id=r.id AND rr.field_key='E'
        LEFT JOIN record_references client ON client.record_id=r.id AND client.field_key='B'
        LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        LEFT JOIN catalog_entries status_entry ON status_entry.id=v.status_id AND status_entry.active=TRUE
        WHERE r.table_id=? AND r.row_num>1 AND r.archived=FALSE AND ".workspace_archive_row_visible()."
            AND (rr.entry_id IN ($slots) OR (rr.entry_id IS NULL AND r.values_json->>'$.E' COLLATE utf8mb4_bin IN ($slots)))".
        $selected.' ORDER BY r.id'.($lock ? ' FOR UPDATE OF r,rr,v' : ''),
        [$table['id'],...array_keys($locations),...array_values($locations),...($only??[])])->fetchAll();
    $result=[];
    foreach ($records as $record) {
        $values=json_decode($record['values_json'],true,128,JSON_THROW_ON_ERROR);
        $record['raw_status']=$values['A']??'';
        if (workspace_analytics_trip_cancelled($record)) continue;
        $date=terminal_invoice_date($values['F']??null);
        $container=terminal_invoice_container($values['H']??null);
        if (!$date || !$container) continue;
        $result[(int)$record['id']]=$record+['tripDate'=>$date,'container'=>$container];
    }
    return $result;
}

function terminal_invoice_trip_matches(array $trip,array $line,bool $automatic): bool {
    $date=$line['serviceDate'];
    $container=$line['container'];
    if ($automatic && ($date===null || $container==='')) return false;
    if ($container!=='' && $container!==$trip['container']) return false;
    if ($date===null) return true;
    $distance=(new DateTimeImmutable($date))->diff(new DateTimeImmutable($trip['tripDate']))->days;
    return $distance<=14;
}

function terminal_invoice_client_bill_amounts(array $details): array {
    $amounts=$primary=$aliases=[];
    foreach ($details['tripSources']??[] as $index=>$source) {
        if (!isset($source['record'],$source['service'],$details['lines'][$index])) continue;
        $id=(int)$source['record'];
        $key=$id.':'.$source['service'];
        $total=client_invoice_totals([$details['lines'][$index]]);
        $gross=workspace_trip_amount_minor($total['gross']??null);
        $fragment=($source['splitParent']??null)===$key;
        if (!array_key_exists($key,$amounts)) $amounts[$key]=0;
        if ($gross===null || (!$fragment && isset($primary[$key]))) $amounts[$key]=null;
        elseif ($amounts[$key]!==null) $amounts[$key]+=$gross;
        if (!$fragment) $primary[$key]=true;
        foreach ($source['extraClaims']??[] as $alias) $aliases[$id.':'.$alias]=true;
    }
    return [array_intersect_key($amounts,$primary),array_diff_key($aliases,$primary)];
}

function terminal_invoice_client_bills(array $table,array $ids): array {
    if (!$ids || !workspace_role_matrix_can('trip.billing.view')
        || !(terminal_invoice_visible($table,'CY') || terminal_invoice_visible($table,'CZ'))) return [];
    if (!wquery("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='trip_client_billing_claims'")->fetchColumn()) return [];
    require_once __DIR__.'/WorkspaceTripBilling.php';
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $claimsByDraft=[];
    foreach (wquery("SELECT c.record_id,c.service_key,c.draft_id,b.onec_number,d.client_id
        FROM trip_client_billing_claims c JOIN trip_client_billing b ON b.draft_id=c.draft_id
        JOIN client_invoice_drafts d ON d.id=c.draft_id
        WHERE c.record_id IN ($slots) AND b.onec_status='saved' AND b.onec_number IS NOT NULL
            AND b.onec_number<>'' ORDER BY c.draft_id DESC,c.record_id,c.service_key",$ids) as $claim) {
        if (trip_billing_service_group($claim['service_key'])==='terminal') {
            $claimsByDraft[(int)$claim['draft_id']][]=$claim;
        }
    }
    $bills=[];
    foreach (array_chunk(array_keys($claimsByDraft),100) as $ids) {
        $slots=implode(',',array_fill(0,count($ids),'?'));
        foreach (wquery("SELECT id,details FROM client_invoice_drafts WHERE id IN ($slots) ORDER BY id DESC",$ids) as $draft) {
            $details=json_decode($draft['details'],true,64,JSON_THROW_ON_ERROR);
            [$amounts,$aliases]=terminal_invoice_client_bill_amounts($details);
            foreach ($claimsByDraft[(int)$draft['id']] as $claim) {
                $id=(int)$claim['record_id'];
                $key=$id.':'.$claim['service_key'];
                if (isset($aliases[$key])) continue;
                $bills[$id]??=['numbers'=>[],'known'=>true,'amount'=>0,'url'=>app_url_path('/vitrine?'.http_build_query(
                    ['table'=>'vyvoz','tripView'=>'client-billing','billingClient'=>(int)$claim['client_id'],'bill'=>(int)$draft['id']]))];
                $bills[$id]['numbers'][$claim['onec_number']]=true;
                $bills[$id]['known']=$bills[$id]['known'] && isset($amounts[$key]);
                $bills[$id]['amount']+=$amounts[$key]??0;
            }
        }
    }
    return $bills;
}

function terminal_invoice_project_trips(array $table,array $records,bool $billing=false): array {
    if (!$records) return [];
    $selected=array_fill_keys(['CY','CZ','DA','DB','DC','DD','BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true);
    $numbers=array_map('intval',array_column($records,'row_num'));
    $data=vitrine_data($numbers,false,$selected,$table,false,true);
    $rows=array_column($data['rows'],null,'rowIndex');
    $canBill=false;
    if ($billing && workspace_role_matrix_can('trip.billing.view') && terminal_invoice_visible($table,'CY')) {
        require_once __DIR__.'/WorkspaceTripBilling.php';
        $canBill=trip_billing_can_view();
    }
    $clientBills=terminal_invoice_client_bills($table,array_keys($records));
    $results=[];
    foreach ($records as $id=>$trip) {
        $row=$rows[(int)$trip['row_num']]??null;
        if (!$row) continue;
        $values=$row['values'];
        $actual=$clientBills[$id]??null;
        $links=$canBill ? trip_billing_settlement_links($id,'terminal') : [];
        $billingArgs=['table'=>'vyvoz','tripView'=>'client-billing','billingGroup'=>'terminal','q'=>(int)$trip['row_num']];
        if ($trip['billing_client']) $billingArgs['billingClient']=(int)$trip['billing_client'];
        $results[$id]=['id'=>$id,'row'=>(int)$trip['row_num'],'date'=>$trip['tripDate'],'container'=>$trip['container'],
            'clientExpectedMinor'=>workspace_trip_amount_minor($values['DC']??null),
            'clientInvoiceMinor'=>$actual===null ? workspace_trip_amount_minor($values['CZ']??null)
                : (terminal_invoice_visible($table,'CZ') && $actual['known'] ? $actual['amount'] : null),
            'clientInvoiceNumber'=>$actual===null ? (($values['CY']??'')!=='' ? $values['CY'] : null)
                : (terminal_invoice_visible($table,'CY') ? implode(', ',array_keys($actual['numbers'])) : null),
            'billingLabel'=>$canBill ? (trip_billing_transport_enabled() ? 'К выставлению клиенту' : 'К подготовке счёта') : null,
            'billingUrl'=>$canBill ? ($actual['url']??$links[0]['url']??app_url_path('/vitrine?'.http_build_query($billingArgs))) : null,
            'expectedMinor'=>workspace_trip_amount_minor($values['DD']??null),'serviceAmounts'=>$row['terminalItems']['terminal']??[],
            'providerInvoiceNumber'=>($values['DA']??'')!=='' ? $values['DA'] : null,
            'providerInvoiceMinor'=>workspace_trip_amount_minor($values['DB']??null),
            'rowToken'=>workspace_table_row_token($trip)];
    }
    return $results;
}

function terminal_invoice_public_trip(array $trip): array {
    return array_diff_key($trip,array_flip(['rowToken','serviceAmounts','providerInvoiceNumber','providerInvoiceMinor']));
}

function terminal_invoice_lines(array $invoice): array {
    return json_decode($invoice['source_lines'],true,32,JSON_THROW_ON_ERROR);
}

function terminal_invoice_assignments(array $invoice): array {
    return json_decode($invoice['linked_trips'],true,16,JSON_THROW_ON_ERROR);
}

function terminal_invoice_find_line(array $invoice,int $id): array {
    $lines=terminal_invoice_lines($invoice);
    if (!isset($lines[$id-1])) throw new ApiError('not_found','Позиция счёта не найдена.',404);
    return $lines[$id-1];
}

function terminal_invoice_manual_trips(array $table,array $invoice,int $index,string $search): array {
    $line=terminal_invoice_find_line($invoice,$index);
    $search=mb_strtoupper(trim($search));
    $results=[];
    foreach (array_reverse(terminal_invoice_trip_records($table,$invoice),true) as $id=>$record) {
        if (!terminal_invoice_trip_matches($record,$line,false)) continue;
        if ($search==='' && $line['container']==='') continue;
        if ($search!=='' && !(ctype_digit($search) && (int)$search===(int)$record['row_num'])
            && !str_contains($record['container'],$search)) continue;
        $results[$id]=$record;
        if (count($results)>=50) break;
    }
    return array_values(array_map('terminal_invoice_public_trip',terminal_invoice_project_trips($table,$results)));
}

function terminal_invoice_comparison(array $invoice,array $lines,array $assignments,array $trips): array {
    $groups=[];
    $unlinked=0;
    $totals=[];
    $missing=false;
    foreach ($lines as $offset=>$line) {
        $tripId=(int)($assignments[$offset+1]??0);
        $trip=$trips[$tripId]??null;
        if ($trip===null) {
            $unlinked++;
            continue;
        }
        $key=$line['serviceKey']??'*';
        $groupKey=$tripId.':'.$key;
        $expected=$key==='*' ? $trip['expectedMinor'] : ($trip['serviceAmounts'][$key]??null);
        $groups[$groupKey]??=['tripId'=>$tripId,'tripRow'=>$trip['row'],'serviceKey'=>$key==='*' ? null : $key,
            'expectedMinor'=>$expected,'actualMinor'=>0,'differenceMinor'=>null,'lineIds'=>[]];
        $groups[$groupKey]['actualMinor']+=$line['actualMinor'];
        $groups[$groupKey]['lineIds'][]=$offset+1;
        $totals[$tripId][$key]=true;
        $missing=$missing || $expected===null;
    }
    $sum=(int)$invoice['total_minor'];
    $positionTotal=array_sum(array_column($lines,'actualMinor'));
    $complete=$lines && $unlinked===0 && !$missing;
    foreach ($totals as $byService) {
        // Mixing the whole expected trip with its service amounts would count the expense twice.
        if (count($byService)>1 && isset($byService['*'])) $complete=false;
    }
    $expected=$complete ? array_sum(array_column($groups,'expectedMinor')) : null;
    $difference=$expected===null ? null : $sum-$expected;
    $mismatch=false;
    foreach ($groups as &$group) {
        if ($group['expectedMinor']===null) continue;
        $group['differenceMinor']=$group['actualMinor']-$group['expectedMinor'];
        $mismatch=$mismatch || $group['differenceMinor']!==0;
    }
    unset($group);
    [$status,$reason]=match (true) {
        !$lines=>['needs_review','В архиве пока нет разбивки по рейсам. Откройте оригинал и приложения.'],
        $positionTotal!==$sum=>['mismatch','Сумма позиций отличается от итога оригинала.'],
        $unlinked>0=>['needs_review','Свяжите все позиции счёта с рейсами.'],
        !$complete=>['needs_review','Проверьте расчёт и состав терминальных услуг по связанным рейсам.'],
        $mismatch=>['mismatch','По связанным рейсам или услугам есть расхождения с расчётом.'],
        default=>['matched','Суммы совпадают с расчётом.'],
    };
    return ['status'=>$status,'reason'=>$reason,'expectedMinor'=>$expected,'actualMinor'=>$sum,
        'differenceMinor'=>$difference,'unlinked'=>$unlinked,'positionTotalMinor'=>$positionTotal,'groups'=>array_values($groups)];
}

function terminal_invoice_claim_conflicts(array $groups): bool {
    if (!$groups) return false;
    $records=array_values(array_unique(array_column($groups,'tripId')));
    $slots=implode(',',array_fill(0,count($records),'?'));
    $claims=[];
    foreach (wquery("SELECT record_id,service_key FROM terminal_invoice_claims WHERE record_id IN ($slots)",$records) as $claim) {
        $claims[(int)$claim['record_id']][$claim['service_key']]=true;
    }
    require_once __DIR__.'/WorkspaceDiadocRatePosting.php';
    if (diadoc_rate_storage_ready()) {
        foreach (wquery("SELECT record_id,service_key FROM diadoc_invoice_rate_claims
            WHERE service_key NOT IN ('transport','idle') AND record_id IN ($slots)",$records) as $claim) {
            $claims[(int)$claim['record_id']][$claim['service_key']]=true;
        }
    }
    foreach ($groups as $group) {
        $occupied=$claims[$group['tripId']]??[];
        $service=$group['serviceKey'];
        if ($occupied && ($service===null || isset($occupied['*']) || isset($occupied[$service]))) return true;
    }
    return false;
}

function terminal_invoice_source_available(array $invoice): bool {
    $files=json_decode($invoice['source_files'],true,16,JSON_THROW_ON_ERROR);
    if (!$files) return false;
    foreach ($files as $file) {
        if (!terminal_invoice_has_original($file['sha256']) &&
            !is_file(diadoc_archive_path($file['box'],$file['message'],$file['version']))) return false;
    }
    return true;
}

function terminal_invoice_has_original(string $sha): bool {
    return (bool)wquery('SELECT 1 FROM terminal_invoice_originals WHERE sha256=?',[$sha])->fetchColumn();
}

function terminal_invoice_detail(array $table,array $invoice,bool $suggestions=true,bool $lockTrips=false): array {
    $lines=terminal_invoice_lines($invoice);
    $approval=$invoice['approval']===null ? null : json_decode($invoice['approval'],true,64,JSON_THROW_ON_ERROR);
    $assignments=$approval['assignments']??terminal_invoice_assignments($invoice);
    $records=terminal_invoice_trip_records($table,$invoice,array_values(array_unique($assignments)),$lockTrips);
    $stale=[];
    foreach ($assignments as $lineId=>$tripId) {
        if (isset($records[$tripId],$lines[$lineId-1]) && terminal_invoice_trip_matches($records[$tripId],$lines[$lineId-1],false)) continue;
        if ($approval) $stale[$tripId]=true;
        else unset($assignments[$lineId]);
    }
    $trips=terminal_invoice_project_trips($table,array_diff_key($records,$stale),$suggestions);
    $version=hash('sha256',wjson([(string)$invoice['revision'],array_column($trips,'rowToken','id'),
        array_map(static fn(array $trip): array=>[$trip['expectedMinor'],$trip['serviceAmounts'],
            $trip['clientExpectedMinor'],$trip['clientInvoiceMinor'],$trip['clientInvoiceNumber']],$trips)]));
    $comparison=$approval['comparison']??terminal_invoice_comparison($invoice,$lines,$assignments,$trips);
    if (!$approval && $comparison['status']==='matched' && terminal_invoice_claim_conflicts($comparison['groups'])) {
        $comparison['status']='needs_review';
        $comparison['reason']='Часть услуг по этим рейсам уже согласована в другом счёте.';
    }
    if (!$approval && $comparison['status']==='matched' && !terminal_invoice_source_available($invoice)) {
        $comparison['status']='needs_review';
        $comparison['reason']='Оригинал счёта недоступен. Повторите проверку после загрузки архива.';
    }
    if ($approval) {
        $comparison['status']='approved';
        $comparison['reason']='Счёт согласован.';
    }
    if (!terminal_invoice_visible($table,'DD')) {
        $comparison['expectedMinor']=$comparison['differenceMinor']=null;
        foreach ($comparison['groups'] as &$group) $group['expectedMinor']=$group['differenceMinor']=null;
        unset($group);
    }
    $groups=[];
    foreach ($comparison['groups'] as $group) {
        if (count($group['lineIds'])===1 && ($group['serviceKey']===null || terminal_invoice_visible($table,$group['serviceKey']))) {
            $groups[$group['lineIds'][0]]=$group;
        }
    }
    $groupSearch=[];
    $canSeeBilling=workspace_role_matrix_can('trip.billing.view');
    foreach ($lines as $index=>$line) {
        $id=$index+1;
        $tripId=(int)($assignments[$id]??0);
        $trip=$approval ? ($approval['trips'][$tripId]??null) : ($trips[$tripId]??null);
        if ($trip && $approval) {
            foreach (['CY'=>'clientInvoiceNumber','CZ'=>'clientInvoiceMinor','DC'=>'clientExpectedMinor','DD'=>'expectedMinor'] as $field=>$property) {
                if (!terminal_invoice_visible($table,$field)) $trip[$property]=null;
                elseif ($field!=='DD' && isset($trips[$tripId])) $trip[$property]=$trips[$tripId][$property];
                elseif (!$canSeeBilling && in_array($field,['CY','CZ'],true)) $trip[$property]=null;
            }
            $trip['billingUrl']=$trips[$tripId]['billingUrl']??null;
            $trip['billingLabel']=$trips[$tripId]['billingLabel']??null;
            $trip['historical']=!isset($trips[$tripId]);
        }
        $options=[];
        if (!$trip && !$approval && $suggestions && $line['container']!=='' && $line['serviceDate']!==null) {
            $groupSearch[$id]=$line;
        }
        $lines[$index]=$line+['id'=>$id,'trip'=>$trip ? terminal_invoice_public_trip($trip) : null,'suggestions'=>$options,
            'expectedMinor'=>$groups[$id]['expectedMinor']??null,'differenceMinor'=>$groups[$id]['differenceMinor']??null];
    }
    if ($groupSearch) {
        $candidates=terminal_invoice_trip_records($table,$invoice);
        $byContainer=[];
        foreach ($candidates as $record) $byContainer[$record['container']][]=$record;
        $eligible=[];
        foreach ($groupSearch as $lineId=>$line) {
            $found=array_filter($byContainer[$line['container']]??[],static fn(array $trip): bool=>terminal_invoice_trip_matches($trip,$line,true));
            if (count($found)>50) continue;
            foreach ($found as $record) $eligible[$lineId][(int)$record['id']]=$record;
        }
        $pack=[];
        foreach ($eligible as $records) $pack+=$records;
        $projected=terminal_invoice_project_trips($table,$pack);
        foreach ($eligible as $lineId=>$records) {
            $lines[$lineId-1]['suggestions']=array_values(array_map('terminal_invoice_public_trip',array_intersect_key($projected,$records)));
        }
    }
    foreach ($comparison['groups'] as &$group) {
        if ($group['serviceKey']!==null && !terminal_invoice_visible($table,$group['serviceKey'])) {
            $group['expectedMinor']=$group['differenceMinor']=null;
            $comparison['expectedMinor']=$comparison['differenceMinor']=null;
        }
    }
    unset($group);
    $files=[];
    foreach (json_decode($invoice['source_files'],true,16,JSON_THROW_ON_ERROR) as $offset=>$file) {
        $files[]=['id'=>$offset+1,'name'=>$file['name']];
    }
    $details=array_replace(terminal_invoice_header($invoice),['status'=>$comparison['status'],'revision'=>$version,
        'lines'=>$lines,'files'=>$files,'comparison'=>$comparison,
        'approval'=>$approval ? array_intersect_key($approval,['by'=>true,'at'=>true]) : null,
        'canLink'=>!$approval && terminal_invoice_can_approve($table),
        'canApprove'=>!$approval && terminal_invoice_can_approve($table) && $comparison['status']==='matched']);
    return [$details,$trips];
}

function terminal_invoice_originals(string $box,string $message,string $version,string $root): array {
    require_once __DIR__.'/WorkspaceCarrierRegisterDocuments.php';
    $zip=new ZipArchive();
    $path=diadoc_archive_path($box,$message,$version);
    if (!is_file($path) || $zip->open($path,ZipArchive::RDONLY)!==true) {
        throw new ApiError('not_found','Оригиналы этого счёта недоступны.',404);
    }
    try {
        [$members,$parents]=workspace_carrier_register_diadoc_members($zip);
        $files=[];
        foreach ($members as $index=>[$size,$filename,$entity]) {
            $ancestor=$entity;
            $seen=[];
            while ($ancestor!==$root && isset($parents[$ancestor]) && !isset($seen[$ancestor])) {
                $seen[$ancestor]=true;
                $ancestor=$parents[$ancestor];
            }
            if ($ancestor!==$root || $size>TERMINAL_INVOICE_FILE_LIMIT) continue;
            $name=mb_substr(basename(str_replace(chr(92),'/',$filename)),0,180);
            $mime=match (strtolower(pathinfo($name,PATHINFO_EXTENSION))) {
                'pdf'=>'application/pdf',
                'xml'=>'application/xml',
                'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                default=>null,
            };
            if ($mime===null) continue;
            $files[$entity]=['box'=>$box,'message'=>$message,'version'=>$version,'root'=>$root,
                'entity'=>$entity,'member'=>$zip->getNameIndex($index),'name'=>$name,'mime'=>$mime];
        }
        return $files;
    } finally {
        $zip->close();
    }
}

function terminal_invoice_read_archive(array $file): string {
    $zip=new ZipArchive();
    $path=diadoc_archive_path($file['box'],$file['message'],$file['version']);
    if (!is_file($path) || $zip->open($path,ZipArchive::RDONLY)!==true) {
        throw new ApiError('not_found','Файл недоступен. Проверьте архив Диадока.',404);
    }
    try {
        $entry=$zip->statName($file['member']);
        $data=$entry && $entry['size']<=TERMINAL_INVOICE_FILE_LIMIT ? $zip->getFromName($file['member']) : false;
        if (!is_string($data) || $data==='' || (isset($file['sha256']) && !hash_equals($file['sha256'],hash('sha256',$data)))) {
            throw new ApiError('archive_document_changed','Оригинал в архиве изменился или недоступен.',409);
        }
        return $data;
    } finally {
        $zip->close();
    }
}

function terminal_invoice_read_original(array $file): string {
    $data=wquery('SELECT content FROM terminal_invoice_originals WHERE sha256=?',[$file['sha256']])->fetchColumn();
    if ($data===false) return terminal_invoice_read_archive($file);
    if (!is_string($data) || !hash_equals($file['sha256'],hash('sha256',$data))) {
        throw new ApiError('archive_document_changed','Сохранённый оригинал не прошёл проверку целостности.',409);
    }
    return $data;
}

function terminal_invoice_store_original(string $sha,string $bytes): void {
    if (!hash_equals($sha,hash('sha256',$bytes))) throw new LogicException('Terminal invoice attachment hash mismatch');
    wquery('INSERT INTO terminal_invoice_originals(sha256,content) VALUES(?,?) ON DUPLICATE KEY UPDATE sha256=sha256',[$sha,$bytes]);
}

function terminal_invoice_download(array $invoice,int $id): never {
    $files=json_decode($invoice['source_files'],true,16,JSON_THROW_ON_ERROR);
    $file=$files[$id-1]??null;
    if (!$file) throw new ApiError('not_found','Файл счёта не найден.',404);
    $data=terminal_invoice_read_original($file);
    header('Content-Type: '.$file['mime']);
    header('X-Content-Type-Options: nosniff');
    header("Content-Disposition: attachment; filename=\"document\"; filename*=UTF-8''".rawurlencode($file['name']));
    echo $data;
    exit;
}

function terminal_invoice_approval_snapshot(array $invoice,array $details,array $trips): array {
    $user=workspace_current_user();
    return ['by'=>$user['name'],'actorId'=>$user['id'],'at'=>gmdate(DATE_ATOM),
        'byRevision'=>$details['revision'],'assignments'=>terminal_invoice_assignments($invoice),
        'trips'=>array_map('terminal_invoice_public_trip',$trips),
        'comparison'=>$details['comparison'],'number'=>$invoice['invoice_number'],'date'=>$invoice['invoice_date']];
}

function terminal_invoice_mutation(array $table,array $body,int $id): array {
    $action=$body['action']??null;
    $revision=$body['revision']??null;
    if (!in_array($action,['link','approve'],true) || !is_string($revision) || !preg_match('/^[0-9a-f]{64}$/D',$revision)) {
        throw new ApiError('invalid_terminal_invoice','Проверьте действие и откройте счёт заново.');
    }
    if (!terminal_invoice_can_approve($table)) {
        throw new ApiError('forbidden','Для сверки и согласования счёта нет доступа.',403);
    }
    workspace_transaction(static function() use ($table,$body,$id,$action,$revision): void {
        $invoice=terminal_invoice_read($table,$id,true);
        if ($invoice['approval']!==null) {
            $approval=json_decode($invoice['approval'],true,64,JSON_THROW_ON_ERROR);
            if ($action==='approve' && hash_equals($approval['byRevision'],$revision)) return;
            throw new ApiError('terminal_invoice_approved','Счёт уже согласован.',409);
        }
        [$details,$trips]=terminal_invoice_detail($table,$invoice,false,true);
        if (!hash_equals($details['revision'],$revision)) {
            throw new ApiError('revision_conflict','Данные изменились. Обновите счёт и повторите проверку.',409);
        }
        if ($action==='link') {
            $lineId=terminal_invoice_id($body['line']??null);
            $line=terminal_invoice_find_line($invoice,$lineId);
            if (!array_key_exists('trip',$body)) throw new ApiError('invalid_terminal_invoice','Выберите рейс.');
            $assignments=terminal_invoice_assignments($invoice);
            if ($body['trip']===null) {
                unset($assignments[$lineId]);
            } else {
                $tripId=terminal_invoice_id($body['trip']);
                $trip=$tripId ? (terminal_invoice_trip_records($table,$invoice,[$tripId],true)[$tripId]??null) : null;
                if (!$trip || !terminal_invoice_trip_matches($trip,$line,false)) {
                    throw new ApiError('terminal_trip_not_found','Рейс недоступен для этой позиции счёта.',404);
                }
                $assignments[$lineId]=$tripId;
            }
            if ($assignments===terminal_invoice_assignments($invoice)) return;
            wquery('UPDATE terminal_invoice_documents SET linked_trips=?,revision=revision+1 WHERE id=?',[wjson((object)$assignments),$id]);
            return;
        }
        if (!$details['canApprove']) {
            throw new ApiError('terminal_invoice_not_ready',$details['comparison']['reason'],409);
        }
        foreach (json_decode($invoice['source_files'],true,16,JSON_THROW_ON_ERROR) as $file) {
            terminal_invoice_read_original($file);
        }
        $approval=terminal_invoice_approval_snapshot($invoice,$details,$trips);
        foreach ($details['comparison']['groups'] as $group) {
            wquery('INSERT INTO terminal_invoice_claims (record_id,service_key,invoice_id) VALUES(?,?,?)',
                [$group['tripId'],$group['serviceKey']??'*',$id]);
        }
        wquery('UPDATE terminal_invoice_documents SET approval=?,revision=revision+1 WHERE id=?',[wjson($approval),$id]);
        workspace_audit(['tableId'=>$table['id'],'category'=>'terminal_invoice','action'=>'approve',
            'label'=>'Счёт терминала','after'=>['invoiceId'=>$id,'number'=>$invoice['invoice_number'],
                'date'=>$invoice['invoice_date'],'amountMinor'=>(int)$invoice['total_minor']]]);
    },true);
    return terminal_invoice_detail($table,terminal_invoice_read($table,$id))[0];
}

function terminal_invoices_api(): never {
    $table=terminal_invoices_access();
    header('Cache-Control: no-store');
    $method=$_SERVER['REQUEST_METHOD']??null;
    $search=is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,120) : '';
    if ($method==='GET') {
        if (!array_key_exists('id',$_GET)) {
            json_response(terminal_invoice_list($table,$search,terminal_invoice_id($_GET['before']??null)));
        }
        $invoice=terminal_invoice_read($table,terminal_invoice_id($_GET['id']));
        if (array_key_exists('file',$_GET)) terminal_invoice_download($invoice,terminal_invoice_id($_GET['file']));
        if (array_key_exists('line',$_GET)) {
            json_response(['trips'=>terminal_invoice_manual_trips($table,$invoice,terminal_invoice_id($_GET['line']),$search)]);
        }
        json_response(terminal_invoice_detail($table,$invoice)[0]);
    }
    if ($method==='POST') {
        $body=wbody();
        $id=terminal_invoice_id($body['id']??null);
        if (!$id) throw new ApiError('not_found','Счёт терминала не найден.',404);
        json_response(terminal_invoice_mutation($table,$body,$id));
    }
    header('Allow: GET, POST');
    throw new ApiError('method_not_allowed','Метод не поддерживается.',405);
}
