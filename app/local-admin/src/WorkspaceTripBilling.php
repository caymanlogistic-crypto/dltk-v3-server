<?php
declare(strict_types=1);

require_once __DIR__.'/VitrineClipboard.php';
require_once __DIR__.'/WorkspaceClientInvoices.php';
require_once __DIR__.'/WorkspaceVitrine.php';
require_once __DIR__.'/WorkspaceTripBillingTransport.php';
require_once __DIR__.'/WorkspaceTripBillingDemo.php';
require_once __DIR__.'/WorkspaceTripBillingDiadocOnly.php';
require_once __DIR__.'/WorkspaceTripBillingComposition.php';
require_once __DIR__.'/WorkspaceTripBillingCombined.php';
require_once __DIR__.'/WorkspaceTripBillingHistory.php';
require_once __DIR__.'/WorkspaceTripBillingAmountStatus.php';

const TRIP_BILLING_VIEW = 'client-billing';
const TRIP_BILLING_PAGE_SIZE = 50;
const TRIP_BILLING_MAX_SELECTED = 50;
const TRIP_BILLING_COLUMNS = ['A'=>'Рейс','B'=>'Дата загрузки','C'=>'Контейнер','D'=>'Клиент',
    'E'=>'Готовность','F'=>'Сумма клиенту','G'=>'Счёт 1С','I'=>'Дней до счёта','H'=>'Черновик Диадока'];
const TRIP_BILLING_WIDTHS = ['B'=>120,'C'=>143,'D'=>170,'E'=>242,'F'=>125,'G'=>146,'I'=>130,'H'=>158];

function trip_billing_service_group(string $key): string {
    if ($key==='BO') return 'idle';
    return $key==='X' || isset(TRIP_BILLING_TRANSPORT_EXTRAS[$key]) ? 'transport' : 'terminal';
}

function trip_billing_table(): array {
    workspace_role_matrix_require('trip.billing.view');
    workspace_role_matrix_require('catalog.clients');
    $table=workspace_table('vyvoz');
    trip_billing_require_source_access($table);
    return $table;
}

function trip_billing_can_view(): bool {
    try {
        trip_billing_table();
        return true;
    } catch (ApiError $e) {
        if ($e->httpStatus!==403) throw $e;
        return false;
    }
}

function trip_billing_require_source_access(array $table): void {
    $columns=array_column($table['columns'],null,'letter');
    $required=['A','B','F','H','X','AQ','AW','BL','DC','CU','CV','CY','CZ','DJ','DK','BM','BN','BP','BQ',
        ...array_keys(TRIP_BILLING_TRANSPORT_EXTRAS),...WORKSPACE_TRIP_STORAGE_INPUTS,
        ...WORKSPACE_TRIP_STORAGE_FIELDS,...WORKSPACE_TRIP_SERVICE_FIELDS];
    foreach ($required as $field) {
        if (!isset($columns[$field]) || !workspace_vitrine_field_visible($columns[$field],$table['id'])) {
            throw new ApiError('forbidden','Для работы со счетами нужен доступ ко всем начислениям рейса.',403);
        }
    }
    if (!workspace_client_grid_catalog()) {
        throw new ApiError('forbidden','Справочник «Клиенты» недоступен.',403);
    }
    if (workspace_trip_storage_catalog($table,$columns,vitrine_catalog_links($table))===null
        || workspace_trip_storage_client_catalog($table['id'])===null) {
        throw new ApiError('forbidden','Для работы со счетами нужен доступ к расчёту дохода ТО.',403);
    }
}

function trip_billing_grid(array $table): array {
    $grid=['id'=>$table['id'],'slug'=>'vyvoz','title'=>$table['title'],'tripView'=>TRIP_BILLING_VIEW,
        'directoryKey'=>'vyvoz-client-billing','defaultHiddenColumns'=>[],'columns'=>[]];
    foreach (array_slice(trip_billing_columns($table),1) as $letter=>$label) {
        $grid['columns'][]=['letter'=>$letter,'label'=>$label];
    }
    return $grid;
}

function trip_billing_columns(array $table): array {
    $labels=array_column($table['columns'],'label','letter');
    $services=['X'=>'Автодоставка','BF'=>'Хранение','BC'=>'Хранение до выпуска','BE'=>'Хранение после выпуска'];
    foreach (WORKSPACE_TRIP_SERVICE_FIELDS as $letter) $services[$letter]=$labels[$letter]??$letter;
    $services+=TRIP_BILLING_TRANSPORT_EXTRAS;
    return TRIP_BILLING_COLUMNS+$services;
}

function trip_billing_preferences(array $grid,?array $body=null): array {
    $result=workspace_preferences($grid,$body);
    $serviceWidths=array_fill_keys(array_column($grid['columns'],'letter'),150);
    $result['layoutDefaults']['settings']['widths']=(array)($result['layoutDefaults']['settings']['widths']??[])
        +TRIP_BILLING_WIDTHS+['BC'=>190,'BE'=>190,'BT'=>180]+$serviceWidths;
    return $result;
}

function trip_billing_client(int $id): array {
    $catalog=(int)workspace_client_grid_catalog()['id'];
    workspace_require('catalog',(string)$catalog,'view');
    $entry=wquery("SELECT e.id,e.name FROM catalog_entries e WHERE e.id=? AND e.catalog_id=? AND e.active=1
        AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))",[$id,$catalog])->fetch();
    if (!$entry) throw new ApiError('not_found','Активный клиент не найден.',404);
    $requisites=workspace_client_requisites($catalog,[$id])[$id]??[];
    return ['id'=>$id,'name'=>$entry['name'],'inn'=>$requisites['D']??''];
}

function trip_billing_has_act_date(string $value): bool {
    $date=trim($value);
    return $date!=='' && vitrine_compact_input($date,'documentDate')===$date;
}

function trip_billing_records(array $table,?array $client,array $options=[]): array {
    $ids=$options['ids']??[];
    $terminal=($options['group']??null)==='terminal';
    $where='r.table_id=? AND r.archived=0';
    if ($terminal && trip_billing_server_onec_enabled() && empty($options['keepIssued'])) {
        $where.=" AND LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.AQ'))))='да'";
    }
    $catalog=(int)workspace_client_grid_catalog()['id'];
    $args=[$catalog,$table['id']];
    $demoScope=trip_billing_demo_record_scope();
    if ($demoScope!==null) {
        $where.=' AND r.id IN ('.implode(',',array_fill(0,count($demoScope),'?')).')';
        array_push($args,...$demoScope);
    }
    if ($client!==null) {
        $where.=' AND e.id=?';
        $args[]=$client['id'];
    }
    if ($ids) {
        $where.=' AND r.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
        array_push($args,...$ids);
    } elseif (!$terminal) {
        // Filter for the stored shape. trip_billing_rows validates the calendar date.
        $act="JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.AQ')) LIKE '%__.__.20__%'";
        $issued="EXISTS (SELECT 1 FROM trip_client_billing_claims c JOIN trip_client_billing b ON b.draft_id=c.draft_id
            WHERE c.record_id=r.id AND (b.onec_status='saved' OR (b.onec_status='ready' AND b.diadoc_status<>'ready')))";
        $delivered='';
        if (!empty($options['includeHistorical'])) {
            $delivered=" OR EXISTS(SELECT 1 FROM change_history h WHERE h.record_id=r.id AND h.table_id=r.table_id
                AND h.field_key='A' AND LOWER(TRIM(JSON_UNQUOTE(h.after_value)))='сдан')";
        }
        $where.=empty($options['keepIssued']) ? " AND $act AND NOT $issued" : " AND ($act OR $issued$delivered)";
    }
    $search=$options['search']??'';
    if ($search!=='') {
        if ($terminal) {
            $where.=" AND (CAST(r.row_num AS CHAR)=? OR LOCATE(?,UPPER(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.H'))))>0)";
            array_push($args,$search,mb_strtoupper($search));
        } else {
            $where.=' AND (LOCATE(?,LOWER(e.name))=1 OR CAST(r.row_num AS CHAR)=?)';
            array_push($args,mb_strtolower($search),$search);
        }
    }
    if ($terminal && isset($options['before'])) {
        $where.=' AND r.row_num<?';
        $args[]=$options['before'];
    }
    $order=$ids ? 'r.id' : ($terminal ? 'r.row_num DESC LIMIT '.(TRIP_BILLING_PAGE_SIZE+1) : 'e.name,e.id,r.row_num');
    $lock=empty($options['lock']) ? '' : ' FOR UPDATE';
    if (!$terminal && !empty($options['keepIssued']) && $lock==='') {
        return wquery("SELECT r.id,r.row_num,e.id AS client_id,e.name AS client_name FROM records r
            LEFT JOIN record_references rr ON rr.record_id=r.id AND rr.field_key='B'
            LEFT JOIN (
                SELECT name,MIN(id) AS id FROM catalog_entries
                WHERE catalog_id=? AND active=1 GROUP BY name HAVING COUNT(*)=1
            ) named ON rr.entry_id IS NULL AND named.name=JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.B'))
            JOIN catalog_entries e ON e.id=COALESCE(rr.entry_id,named.id) AND e.catalog_id=? AND e.active=1
            WHERE $where AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))
            ORDER BY $order",[$catalog,...$args])->fetchAll();
    }
    return wquery("SELECT r.id,r.row_num,e.id AS client_id,e.name AS client_name FROM records r
        LEFT JOIN record_references rr ON rr.record_id=r.id AND rr.field_key='B'
        JOIN catalog_entries e ON e.catalog_id=? AND e.active=1
            AND e.id=COALESCE(rr.entry_id,(SELECT IF(COUNT(*)=1,MIN(a.id),NULL)
                FROM catalog_entries a WHERE a.catalog_id=e.catalog_id AND a.active=1
                AND a.name=JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.B'))))
        WHERE $where AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))
        ORDER BY $order$lock",$args)->fetchAll();
}

function trip_billing_contract_refs(array $details,array $refs): array {
    $seller=$details['seller']??'';
    $currency=$details['currency']??'';
    return array_filter($refs['contractInfo'],static fn(array $info): bool=>
        $seller!=='' && $currency!=='' && $info['seller']===$seller
        && (!$info['currency'] || $info['currency']===$currency));
}

function trip_billing_contract_choices(array $details): array {
    $refs=client_invoice_references($details['buyer']??null);
    $options=[];
    foreach (trip_billing_contract_refs($details,$refs) as $ref=>$info) {
        $name=$refs['contracts'][$ref];
        $date=$info['date']==='' ? '' : implode('.',array_reverse(explode('-',$info['date'])));
        $number=$info['number'];
        $identity=implode(' · ',array_filter([$number,$date],static fn(string $part): bool=>$part!==''));
        $label=$identity==='' ? $name : ($name==='' || $name===$number ? $identity : $identity.' · '.$name);
        $options[]=['value'=>$ref,'label'=>$label,'display'=>$identity ?: $name,'search'=>$name];
    }
    $counts=array_count_values(array_column($options,'display'));
    foreach ($options as &$option) {
        if ($counts[$option['display']]>1) $option['display']=$option['label'];
    }
    unset($option);
    return $options;
}

function trip_billing_template(array $client,?array $queue=null,?array $previous=null,?string $contract=null): array {
    $state=client_invoice_state($client,tripBilling:true,queue:$queue,applyPreferred:true);
    $individual=$state['templateKind']==='individual';
    $details=$individual ? $state['template'] : $state['initial'];
    $details['lines']=$state['invoiceLines'];
    $details['templateKind']=$state['templateKind'];
    $refs=array_map(static fn(object $items): array=>(array)$items,$state['references']);
    // Another employee can change the common preference without changing this draft's template.
    if ($previous && (int)$previous['template_revision']===$state['revision']) {
        $prior=trip_billing_details($previous);
        $details['contract']=$prior['contract']??'';
        // Validate an already saved selection even if the viewer lost access to the contract catalog.
        if (!workspace_role_matrix_can('catalog.contracts') && !isset($refs['contracts'][$details['contract']])) {
            $saved=client_invoice_scope_contracts(client_invoice_references($details['buyer']??null),$prior);
            $refs['contracts']=$saved['contracts'];
            $refs['contractInfo']=$saved['contractInfo'];
        }
    } elseif (!$individual && empty($details['contract']) && count($refs['contracts'])===1) {
        $details['contract']=array_key_first($refs['contracts']);
    }
    $templateContract=$details['contract']??'';
    if ($contract!==null) {
        if (!isset(trip_billing_contract_refs($details,$refs)[$contract])) {
            throw new ApiError('invalid_billing_contract','Выберите действующий договор для покупателя, поставщика и валюты счёта.',
                422,['field'=>'contract']);
        }
        $details['contract']=$contract;
    } elseif ($previous && $templateContract!=='' && !isset($refs['contracts'][$templateContract])) {
        throw new ApiError('invalid_billing_contract','Договор в черновике больше недоступен. Выберите действующий договор.',
            409,['field'=>'contract']);
    }
    $details=client_invoice_validate_billing_requisites($client,$details,(array)$state['buyers'],$refs);
    return ['revision'=>$state['revision'],'details'=>$details,'templateContract'=>$templateContract];
}

function trip_billing_diadoc_grid_status(string $status,?string $rollback): string {
    return $status==='saved' && $rollback==='onec' ? 'recycled' : $status;
}

function trip_billing_claims(array $ids): array {
    if (!$ids) return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $claims=wquery("SELECT c.record_id,c.service_key,c.draft_id,b.actor_id,b.onec_status,b.onec_number,b.diadoc_status,d.client_id AS draft_client_id,
        JSON_UNQUOTE(JSON_EXTRACT(d.details,'$.rollback')) AS rollback_step,
        b.onec_status='ready' AND b.diadoc_status<>'ready' AS unnumbered,
        COALESCE(JSON_UNQUOTE(JSON_EXTRACT(d.details,'$.partialBilling'))='true',0) AS partial
        FROM trip_client_billing_claims c JOIN trip_client_billing b ON b.draft_id=c.draft_id
        JOIN client_invoice_drafts d ON d.id=b.draft_id WHERE c.record_id IN ($slots) ORDER BY c.draft_id DESC",$ids)->fetchAll();
    $result=[];
    foreach ($claims as $claim) {
        $claim['diadoc_status']=trip_billing_diadoc_grid_status($claim['diadoc_status'],$claim['rollback_step']);
        $result[(int)$claim['record_id']][$claim['service_key']]=$claim;
    }
    return $result;
}

function trip_billing_saved_by_record(array $ids): array {
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $drafts=wquery("SELECT s.record_id,s.draft_id,b.onec_status,b.onec_number,b.diadoc_status,d.client_id AS draft_client_id
        FROM trip_client_billing_sources s JOIN trip_client_billing b ON b.draft_id=s.draft_id
        JOIN client_invoice_drafts d ON d.id=b.draft_id WHERE s.record_id IN ($slots) AND b.actor_id=? AND b.onec_status IN ('ready','rejected') AND b.diadoc_status='ready' ORDER BY s.draft_id DESC",
        [...$ids,workspace_current_user()['id']])->fetchAll();
    $result=[];
    foreach ($drafts as $draft) $result[(int)$draft['record_id']]??=$draft;
    return $result;
}

function trip_billing_driver_short_name(string $name,?array $profile=null): string {
    if ($profile!==null && trim($profile['surname']??'')!=='' && trim($profile['given_name']??'')!=='') {
        $parts=array_values(array_filter(array_map(static fn(string $part): string=>preg_replace('/\s+/u',' ',trim($part))??'',
            [$profile['surname'],$profile['given_name'],$profile['patronymic']??'']),'strlen'));
    } else {
        $parts=preg_split('/[\s.]+/u',trim($name),-1,PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts)===4 && in_array(mb_strtolower($parts[3]),['оглы','угли','улы','кызы','кизи','гызы'],true)) {
            array_pop($parts);
        }
    }
    if (count($parts)<2 || count($parts)>3) return '';
    foreach ($parts as $part) {
        if (!preg_match("/^\\p{L}[\\p{L}\\p{M}]*(?:[ '’-]\\p{L}[\\p{L}\\p{M}]*)*$/uD",$part)) return '';
    }
    $surname=array_shift($parts);
    $initials=array_map(static fn(string $part): string=>mb_strtoupper(mb_substr($part,0,1)).'.',$parts);
    return $surname.' '.implode('',$initials);
}

function trip_billing_print_text(string $text,array $values): array {
    $labels=['H'=>'H «Контейнер»','E'=>'E «Постановка»','K'=>'K «Адрес выгрузки»','F'=>'F «Дата рейса»','O'=>'O «АМ»',
        'M'=>'M «Сдача»','P'=>'P «ФИО»'];
    $prepared=[];
    $missing=[];
    foreach (TRIP_BILLING_TEXT_FIELDS as $token=>$fields) {
        if (!str_contains($text,$token)) continue;
        $parts=[];
        foreach ($fields as $field) {
            $raw=$values[$field]??'';
            $value=trim((string)$raw);
            if ($field==='F') {
                $date=workspace_trip_date_key($raw);
                $value=$date===null ? '' : (new DateTimeImmutable($date))->format('d.m.Y');
            } elseif ($field==='O') {
                $tractor=explode('/',$value,2)[0];
                $plate=workspace_fleet_plate_format($tractor);
                $value=$plate===null ? '' : (preg_replace('/\s+/u','',$plate)??$plate);
            }
            if ($field==='P') $value=trip_billing_driver_short_name($value,$values['driverNameParts']??null);
            if (in_array($value,['','—','-'],true)) $missing[$field]=$labels[$field];
            $parts[]=preg_replace('/\\R/u',' / ',$value)??$value;
        }
        $prepared[$token]=implode(' - ',$parts);
    }
    return ['text'=>strtr($text,$prepared),'missing'=>$missing];
}

function trip_billing_missing_text_fields(array $missing,array $visible): array {
    $denied=array_diff_key(array_intersect_key($missing,['M'=>true,'P'=>true]),$visible);
    return [array_diff_key($missing,$denied),$denied];
}

function trip_billing_storage_sources(array $terminal,array $storage,array $scope,array $covered): array {
    $split=(!isset($scope['BF']) && array_intersect_key($scope,TRIP_BILLING_STORAGE_PARTS))
        || array_intersect_key($covered,TRIP_BILLING_STORAGE_PARTS);
    if (!$split || !isset($terminal['BF']) || !$storage || array_sum($storage)!==$terminal['BF']) {
        return [$terminal,$covered];
    }
    unset($terminal['BF']);
    foreach (TRIP_BILLING_STORAGE_PARTS as $key=>[$column]) {
        $terminal[$key]=$storage[$column];
        if (isset($covered['BF'])) $covered[$key]=$covered['BF'];
    }
    return [$terminal,$covered];
}

function trip_billing_gross_by_record(array $details): array {
    $amounts=[];
    foreach ($details['tripSources']??[] as $index=>$source) {
        if (!isset($source['record'],$details['lines'][$index])) continue;
        $record=(int)$source['record'];
        $totals=client_invoice_totals([$details['lines'][$index]]);
        $gross=workspace_trip_amount_minor($totals['gross']??null);
        if ($gross!==null) $amounts[$record]=($amounts[$record]??0)+$gross;
    }
    return $amounts;
}

function trip_billing_issued_amounts(array $claims): array {
    $wanted=$amounts=[];
    foreach ($claims as $record=>$lines) {
        foreach ($lines as $claim) {
            if ($claim['onec_status']!=='saved' && !trip_billing_unnumbered($claim)) continue;
            $wanted[(int)$claim['draft_id']][$record]=$record;
            $amounts[$record]=null;
        }
    }
    if (!$wanted) return [];
    $ids=array_keys($wanted);
    $slots=implode(',',array_fill(0,count($ids),'?'));
    foreach (wquery("SELECT id,details FROM client_invoice_drafts WHERE id IN ($slots)",$ids) as $row) {
        $grossByRecord=trip_billing_gross_by_record(trip_billing_details($row));
        foreach (array_intersect_key($grossByRecord,$wanted[(int)$row['id']]) as $record=>$gross) {
            $amounts[$record]=($amounts[$record]??0)+$gross;
        }
    }
    return $amounts;
}

function trip_billing_days_to_invoice(string $invoiceDate,array $deliveredDates): ?int {
    if (!$deliveredDates) return null;
    $deliveredDate=$deliveredDates[0];
    foreach ($deliveredDates as $date) {
        if ($date>$invoiceDate) break;
        $deliveredDate=$date;
    }
    return (int)(new DateTimeImmutable($deliveredDate))->diff(new DateTimeImmutable($invoiceDate))->format('%r%a');
}

function trip_billing_issue_delays(int $tableId,array $groups,array $historyInvoices=[]): array {
    $draftsByTrip=$drafts=[];
    foreach ($groups as $group) {
        foreach ($group['rows'] as $row) {
            foreach ($row['documents'] as $document) {
                if ($document['onec_status']!=='saved' || empty($document['onec_number'])) continue;
                $draftId=(int)$document['draft_id'];
                $draftsByTrip[$row['id']][$draftId]=$document['onec_number'];
                $drafts[$draftId]=$draftId;
            }
        }
    }
    if (!$drafts && !$historyInvoices) return [];
    $invoiceDates=[];
    if ($drafts) {
        $draftIds=array_values($drafts);
        $draftSlots=implode(',',array_fill(0,count($draftIds),'?'));
        foreach (wquery("SELECT id,details FROM client_invoice_drafts WHERE id IN ($draftSlots)",$draftIds) as $draft) {
            $details=trip_billing_details($draft);
            $legacyDate=$details['demoPayload']['Date']??null;
            $invoiceDate=$details['invoiceDate']??(is_string($legacyDate) ? substr($legacyDate,0,10) : null);
            if (trip_billing_is_invoice_date($invoiceDate)) $invoiceDates[(int)$draft['id']]=$invoiceDate;
        }
    }
    $tripIds=array_keys($draftsByTrip+$historyInvoices);
    $tripSlots=implode(',',array_fill(0,count($tripIds),'?'));
    $history=wquery("SELECT record_id,before_value,after_value,created_at FROM change_history
        WHERE table_id=? AND field_key='A' AND record_id IN ($tripSlots) ORDER BY created_at,id",
        [$tableId,...$tripIds]);
    $utc=new DateTimeZone('UTC');
    $moscow=new DateTimeZone('Europe/Moscow');
    $deliveredDates=[];
    foreach ($history as $event) {
        $after=json_decode($event['after_value']??'null',true);
        $before=json_decode($event['before_value']??'null',true);
        if (!is_string($after) || !workspace_trip_delivered_name($after)
            || (is_string($before) && workspace_trip_delivered_name($before))) continue;
        $deliveredDates[(int)$event['record_id']][]=(new DateTimeImmutable($event['created_at'],$utc))
            ->setTimezone($moscow)->format('Y-m-d');
    }
    $delays=[];
    foreach ($draftsByTrip as $tripId=>$numbers) {
        foreach ($numbers as $draftId=>$number) {
            $days=isset($invoiceDates[$draftId])
                ? trip_billing_days_to_invoice($invoiceDates[$draftId],$deliveredDates[$tripId]??[]) : null;
            $delays[$tripId][$draftId]=['number'=>$number,'days'=>$days];
        }
    }
    foreach ($historyInvoices as $tripId=>$documents) {
        foreach ($documents as $ref=>$invoice) {
            $delays[$tripId][$ref]=['number'=>$invoice['number'],
                'days'=>trip_billing_days_to_invoice($invoice['date'],$deliveredDates[$tripId]??[])];
        }
    }
    return $delays;
}

function trip_billing_projection(array $table,array $records,bool $includeDrafts,bool $keepIssued=false): array {
    if (!$records) return [[],[],[],[]];
    $numbers=array_map('intval',array_column($records,'row_num'));
    $fields=array_fill_keys(['A','B','E','F','H','K','M','O','P','X','AQ','AW','BL','DC','CU','CV','CY','CZ','DJ','DK','BF','BM','BN','BP','BQ',
        ...array_keys(TRIP_BILLING_TRANSPORT_EXTRAS),...WORKSPACE_TRIP_SERVICE_FIELDS],true);
    $projection=vitrine_data($numbers,false,$fields,$table,false,true,includeDriverNameParts:true);
    $ids=array_map('intval',array_column($records,'id'));
    $claims=trip_billing_claims($ids);
    return [array_column($projection['rows'],null,'rowIndex'),$claims,
        $includeDrafts ? trip_billing_saved_by_record($ids) : [],$keepIssued ? trip_billing_issued_amounts($claims) : []];
}

function trip_billing_rows(array $table,array $client,array $records,?int $draftId=null,?string $group=null,
    ?array $projection=null,?array $queue=null,?array $mapping=null,?array $previous=null,?string $contract=null,
    bool $useSourceQuantity=false): array {
    [$values,$claims,$saved,$issuedAmounts]=$projection??trip_billing_projection($table,$records,$draftId===null);
    $mapping??=trip_billing_effective_mapping(trip_billing_mapping(),trip_billing_source_overrides());
    $templateError='';
    try {
        $template=trip_billing_template($client,$queue,$previous,$contract);
    } catch (ApiError $error) {
        if ($contract!==null || $error->publicCode==='invalid_billing_contract') throw $error;
        $template=null;
        $templateError=$error->publicMessage;
    }
    $fieldsByProduct=trip_billing_client_scope($mapping,$client['id'],$template['details']['tripSourceColumns']??[]);
    $byProduct=array_column($template['details']['lines']??[],null,'product');
    $products=client_invoice_products(array_keys($byProduct));
    $manualProducts=empty($template['details']['billingGroups']) ? []
        : array_diff_key(array_intersect_key($byProduct,$products),array_flip($fieldsByProduct));
    $columns=array_column($table['columns'],'label','letter');
    $newTextFieldsVisible=[];
    foreach ($table['columns'] as $column) {
        if (in_array($column['letter'],['M','P'],true) && workspace_vitrine_field_visible($column,$table['id'])) {
            $newTextFieldsVisible[$column['letter']]=true;
        }
    }
    $rows=[];
    $hasValue=static fn(mixed $value): bool=>!in_array(trim((string)$value),['','-','—'],true);
    $actor=(int)workspace_current_user()['id'];
    foreach ($records as $record) {
        $id=(int)$record['id'];
        $number=(int)$record['row_num'];
        if (!isset($values[$number])) continue;
        $data=$values[$number];
        $v=$data['values'];
        $reason=[];
        $repairs=[];
        $report=static function(string $message,string $action='',string $field='',?string $product=null) use (&$reason,&$repairs): void {
            $reason[]=$message;
            if ($action!=='') $repairs[$action.':'.$field.':'.($action==='template' ? $product : '')]=
                compact('message','action','field','product');
        };
        $allClaims=$claims[$id]??[];
        $legacy=[];
        foreach (['transport'=>['CU','CV'],'terminal'=>['CY','CZ'],'idle'=>['DJ','DK']] as $legacyGroup=>[$document,$sum]) {
            if ($hasValue($v[$document]??'') || $hasValue($v[$sum]??'')) {
                $legacy[$legacyGroup]=$hasValue($v[$document]??'') ? $v[$document] : 'Счёт указан во взаиморасчётах';
            }
        }
        $oldInvoice=trim((string)($v['AW']??''));
        if ($hasValue($oldInvoice) && !in_array(mb_strtolower($oldInvoice),['нет','0'],true)) {
            $legacy['transport']??=$oldInvoice;
        }
        $hasActDate=trip_billing_has_act_date((string)($v['AQ']??''));
        $gross=workspace_trip_amount_minor($v['X']??null);
        $terminalItems=$data['terminalItems']??[];
        $covered=array_filter($allClaims,static fn(array $claim): bool=>(int)$claim['draft_id']!==$draftId);
        [$terminal,$covered]=trip_billing_storage_sources($terminalItems['client']??[],
            $terminalItems['clientStorage']??[],$fieldsByProduct,$covered);
        if (isset($terminal['BF']) && array_intersect_key($covered,TRIP_BILLING_STORAGE_PARTS)) {
            $report('Уточнить раздельные суммы хранения','trip','BL');
            unset($terminal['BF']);
        }
        $amounts=['X'=>$gross,...$terminal];
        foreach (TRIP_BILLING_TRANSPORT_EXTRAS as $key=>$label) {
            $amounts[$key]=workspace_trip_amount_minor($v[$key]??null);
        }
        if ($group==='terminal') {
            $amounts=$terminal;
            $allClaims=array_filter($allClaims,static fn(string $key): bool=>trip_billing_service_group($key)==='terminal',ARRAY_FILTER_USE_KEY);
            $legacy=array_intersect_key($legacy,['terminal'=>true]);
        }
        $serviceAmounts=$amounts;
        foreach (TRIP_BILLING_STORAGE_PARTS as $key=>[$column]) {
            $serviceAmounts[$column]=$amounts[$key]??null;
        }
        $otherClaims=array_filter($allClaims,static fn(array $claim): bool=>(int)$claim['draft_id']!==$draftId);
        $legacySaved=(bool)array_filter($otherClaims,static fn(array $claim): bool=>$claim['onec_status']==='saved' && empty($claim['partial']));
        $draftClaims=array_filter($otherClaims,'trip_billing_unnumbered');
        $fullDraft=(bool)array_filter($draftClaims,static fn(array $claim): bool=>empty($claim['partial']));
        $hasManual=false;
        foreach ($manualProducts as $product=>$item) {
            if (!isset($legacy['terminal']) && !isset($otherClaims[trip_billing_manual_service($product)])
                && workspace_expense_vat_rate($item['vat']??null)!==null) {
                $hasManual=true;
                break;
            }
        }
        $issued=(bool)$legacy || in_array('saved',array_column($otherClaims,'onec_status'),true);
        $pending=(bool)array_filter($otherClaims,static fn(array $claim): bool=>in_array($claim['onec_status'],['ready','pending'],true));
        $amounts=array_filter($amounts,static fn(?int $amount,string $key): bool=>
            !isset($covered[$key]) && !isset($legacy[trip_billing_service_group($key)]) && $amount!==null && $amount!==0,
            ARRAY_FILTER_USE_BOTH);
        $incompleteExtras=[];
        foreach (['BO'=>['BM','BN'],'BR'=>['BP','BQ']] as $key=>[$quantityField,$rateField]) {
            if ($group!=='terminal' && !isset($covered[$key]) && !isset($legacy[trip_billing_service_group($key)])
                && workspace_trip_amount_minor($v[$quantityField]??null)>0 && workspace_trip_amount_minor($v[$rateField]??null)===null) {
                $incompleteExtras[$rateField]='Укажите ставку для «'.TRIP_BILLING_TRANSPORT_EXTRAS[$key].'»';
            }
        }
        $missingTransport=$group!=='terminal' && !isset($covered['X']) && !isset($legacy['transport']) && ($gross===null || $gross<=0);
        $terminalCharges=array_filter($terminalItems['terminal']??[]);
        $terminalTotals=array_map('trim',explode(' / ',$v['BL']??''));
        $unknownTerminalCharges=(bool)array_filter($terminalTotals,static fn(string $total): bool=>
            !in_array($total,['','—'],true) && workspace_trip_amount_minor($total)!==0);
        $missingTerminal=!isset($legacy['terminal']) && !$terminal
            && (array_diff_key($terminalCharges,$covered) || (!$terminalCharges && $unknownTerminalCharges));
        $cancelled=workspace_trip_cancelled_name($v['A']??'');
        if ($cancelled) $report('Рейс отменён','trip','A');
        if ($group===null) {
            if (!$hasActDate) $report('Укажите дату в столбце «Акт Пор»','trip','AQ');
            if ($legacySaved) $report('Клиентский счёт уже выставлен');
            if ($pending && !$amounts && !$hasManual && !$draftClaims) $report('Начисления уже заняты другим черновиком или счётом');
        }
        if ($amounts || $missingTransport || $missingTerminal || $incompleteExtras) {
            if (empty($v['F'])) $report('Укажите дату загрузки','trip','F');
            if (empty($v['H'])) $report('Укажите контейнер','trip','H');
            if ($missingTransport) $report('Укажите доход перевозки','trip','X');
            if ($missingTerminal) $report('Завершите расчёт дохода ТО','trip','BL');
            foreach ($incompleteExtras as $field=>$message) $report($message,'trip',$field);
            if ($templateError!=='') $report($templateError,'requisites');
        }
        $lines=[];
        $printValues=$v;
        if (isset($v['P'],$data['driverNameParts'])) {
            $printValues['driverNameParts']=$data['driverNameParts'];
        }
        if (!empty($data['tripUnloadPoints'])) {
            $printValues['K']=implode(' / ',array_column($data['tripUnloadPoints'],'address'));
        }
        foreach ($template===null ? [] : $amounts as $key=>$amount) {
            $label=match ($key) {
                'X'=>'Перевозка', 'BF'=>'Хранение',
                default=>TRIP_BILLING_STORAGE_PARTS[$key][1]??TRIP_BILLING_TRANSPORT_EXTRAS[$key]??$columns[$key]??$key,
            };
            $product=$fieldsByProduct[$key]??null;
            $line=is_string($product) && isset($products[$product]) ? ($byProduct[$product]??null) : null;
            if ($amount<0) {
                $field=trip_billing_service_group($key)==='terminal' ? 'BL' : $key;
                $report('Исправьте начисление для «'.$label.'»','trip',$field);
            }
            if ($key==='BF' && $line===null && !isset($fieldsByProduct['BF'])
                && array_intersect_key($fieldsByProduct,TRIP_BILLING_STORAGE_PARTS)) {
                $report('Разнесите хранение до и после выпуска','trip','BL');
            } elseif ($line===null) {
                $report('Выберите номенклатуру для «'.$label.'»','service',$key,$product);
            }
            if ($line===null || $amount<0) continue;
            $vat=workspace_expense_vat_rate($line['vat']??null);
            if ($vat===null || ($key==='X' && $vat!=='22')) {
                $report('Проверьте ставку НДС для «'.$label.'»','template','I',$product);
                continue;
            }
            $sourceQuantity=$useSourceQuantity ? trip_billing_calculated_quantity($key,$data,$v) : null;
            $price=trip_billing_price_for_quantity($amount,(int)$vat,$sourceQuantity);
            $printed=trip_billing_print_text($line['text'],$printValues);
            if ($printed['missing']) {
                [$fillable,$denied]=trip_billing_missing_text_fields($printed['missing'],$newTextFieldsVisible);
                foreach ($denied as $name) {
                    $reason[]='Для текста счёта нужен доступ к '.$name;
                }
                foreach ($fillable as $field=>$name) {
                    $message='Заполнить '.$name;
                    $repairs['trip:'.$field.':']??=['message'=>$message,'action'=>'trip','field'=>$field,'product'=>null];
                }
                if ($fillable) $reason[]='Для текста счёта заполните '.implode(', ',$fillable);
                continue;
            }
            if (mb_strlen($printed['text'])>1000) {
                $report('Сократите текст счёта до 1 000 знаков','template','C',$product);
                continue;
            }
            $preset=['product'=>$product,'text'=>$printed['text'],'quantity'=>$sourceQuantity??'1',
                'unit'=>$sourceQuantity!==null && ($key==='BF' || isset(TRIP_BILLING_STORAGE_PARTS[$key])) ? 'сут.' : ($line['unit']??''),
                'price'=>$price,'vat'=>$vat,'included'=>true];
            $lines[$id.':'.$key]=['record'=>$id,'row'=>$number,'service'=>$key,'original'=>$amount,
                'sourceQuantity'=>$sourceQuantity,'basis'=>hash('sha256',wjson([$preset,$amount])),
                'line'=>trip_billing_source_gross_line($preset,$amount,$sourceQuantity)];
        }
        $documents=array_column(array_filter($allClaims,static fn(array $claim): bool=>
            (int)($claim['actor_id']??0)===$actor || !empty($claim['unnumbered']) || in_array($claim['onec_status'],['pending','saved'],true)),null,'draft_id');
        if (!$lines && !$hasManual && !$documents && !$legacy && !$reason) $report('Нет услуг к выставлению','trip',$group==='terminal' ? 'BL' : 'X');
        // A split draft can cover all automatic charges even when manual additions are still allowed.
        $coveredByDraft=$fullDraft || ($draftClaims && !$lines && !$reason);
        $savedDraft=in_array('saved',array_column($draftClaims,'diadoc_status'),true);
        $ready=!$fullDraft && !$reason && ((bool)$lines || $hasManual);
        $totals=$ready ? client_invoice_totals(array_column($lines,'line')) : null;
        $state=match (true) {
            $cancelled=>'Отменён',
            $coveredByDraft && $savedDraft=>'Черновик Диадока',
            $coveredByDraft=>'Услуги зарезервированы',
            $ready=>'Готов',
            $pending=>'Услуги зарезервированы',
            $issued=>'Счёт выставлен',
            default=>'Нужно заполнить',
        };
        $keepIssued=$issued && !$fullDraft && array_key_exists($id,$issuedAmounts) && ($legacySaved || (!$amounts && !$hasManual));
        if ($keepIssued) $legacy=array_diff($legacy,array_column($documents,'onec_number'));
        if ($group===null && !$keepIssued && isset($saved[$id])) $documents[$saved[$id]['draft_id']]??=$saved[$id];
        $rows[$id]=['id'=>$id,'row'=>$number,'date'=>$v['F']??'','container'=>$v['H']??'','client'=>$client['name'],
            'ready'=>$ready && !$keepIssued,'eligible'=>$hasActDate && !$legacySaved && ($fullDraft || !$issued || (bool)$amounts || $hasManual)
                && !$cancelled,'keptIssued'=>$keepIssued,
            'status'=>$keepIssued ? 'Счёт выставлен' : $state,'reason'=>$keepIssued || $fullDraft ? [] : array_values(array_unique($reason)),
            'gross'=>$keepIssued || $coveredByDraft ? ($issuedAmounts[$id]??null) : workspace_trip_amount_minor($totals['gross']??null),'legacy'=>array_values($legacy),
            'documents'=>array_values($documents),'lines'=>$lines,'serviceAmounts'=>$serviceAmounts,
            'repairs'=>$keepIssued ? [] : array_values($repairs),'otherClaims'=>$otherClaims,'legacyGroups'=>$legacy,
            'printValues'=>$printValues,'newTextFieldsVisible'=>$newTextFieldsVisible,
            'individual'=>($template['details']['templateKind']??null)==='individual'];
    }
    return [$rows,$template];
}

function trip_billing_ids(mixed $value): array {
    if (!is_array($value) || !$value || count($value)>TRIP_BILLING_MAX_SELECTED || !array_is_list($value)) {
        throw new ApiError('invalid_billing','Выберите от одного до 50 рейсов одного клиента.');
    }
    if (array_filter($value,static fn($id): bool=>!is_int($id) || $id<1)) {
        throw new ApiError('invalid_billing','Проверьте выбранные рейсы.');
    }
    $ids=array_values(array_unique($value));
    sort($ids,SORT_NUMERIC);
    return $ids;
}

function trip_billing_draft(int $id,int $clientId,bool $lock=false): array {
    $suffix=$lock ? ' FOR UPDATE' : '';
    $record=wquery('SELECT d.*,b.actor_id,b.onec_status,b.onec_id,b.onec_number,b.diadoc_status,b.diadoc_id,b.lease_token,
        b.lease_until>UTC_TIMESTAMP(6) AS busy FROM trip_client_billing b
        JOIN client_invoice_drafts d ON d.id=b.draft_id WHERE d.id=? AND d.client_id=?'.$suffix,[$id,$clientId])->fetch();
    if (!$record) throw new ApiError('not_found','Черновик этого клиента не найден.',404);
    $demoScope=trip_billing_demo_record_scope();
    if ($demoScope!==null) {
        $sourceIds=array_column(trip_billing_details($record)['tripSources']??[],'record');
        if (!$sourceIds || array_diff($sourceIds,$demoScope)) {
            throw new ApiError('not_found','Черновик недоступен в текущем учебном прогоне.',404);
        }
    }
    return $record;
}

function trip_billing_source_gross_line(array $line,?int $original,?string $sourceQuantity=null): array {
    unset($line['sourceGross']);
    $vat=workspace_expense_vat_rate($line['vat']??null);
    $quantity=client_invoice_quantity_thousandths($line['quantity']??'');
    if ($original!==null && $original>0 && $vat!==null && $quantity>0
        && workspace_trip_amount_minor($line['price']??null)===workspace_trip_amount_minor(
            trip_billing_price_for_quantity($original,(int)$vat,$sourceQuantity))) {
        if ($sourceQuantity===null) $line['sourceGross']=intdiv($original*$quantity+500,1000);
        elseif ($quantity===client_invoice_quantity_thousandths($sourceQuantity)) $line['sourceGross']=$original;
    }
    return $line;
}

function trip_billing_source_gross_lines(array $lines,array $sources): array {
    foreach ($lines as $index=>&$line) {
        $line=trip_billing_source_gross_line($line,$sources[$index]['original']??null,$sources[$index]['sourceQuantity']??null);
    }
    unset($line);
    return $lines;
}

function trip_billing_details(array $record): array {
    $details=json_decode($record['details'],true,64,JSON_THROW_ON_ERROR);
    if (!trip_billing_unnumbered($record) && isset($details['lines'],$details['tripSources']) && in_array($record['onec_status']??null,['ready','rejected'],true)) {
        $details['lines']=trip_billing_source_gross_lines($details['lines'],$details['tripSources']);
    }
    return $details;
}

function trip_billing_present(array $record,?array $details=null): array {
    $details??=trip_billing_details($record);
    $locked=trip_billing_unnumbered($record);
    $separate=trip_billing_diadoc_only();
    $standaloneAvailable=$separate || trip_billing_existing_unnumbered_live($record,$details);
    $combined=trip_billing_package_selected($record,$details);
    $diadocOnly=$locked || (!$combined && $separate && $record['onec_status']==='ready' && !isset($details['demoPayload']));
    $external=!$locked && trip_billing_onec_enabled()
        && (!trip_billing_live_scoped() || (isset($details['demoPayload']) && $record['onec_status']==='saved'))
        && (isset($details['demoPayload']) || in_array($record['onec_status'],['ready','rejected'],true));
    if ($combined) {
        try {
            trip_billing_package_route($details['combined']??null);
            $external=true;
        } catch (IntegrationServiceError|ApiError $error) {
            $external=false;
        }
    } elseif ($external && isset($details['demoPayload'])) {
        try {
            $external=trip_billing_same_source($details,trip_billing_onec_route()['source']);
        } catch (IntegrationServiceError|ApiError $error) {
            $external=false;
        }
    }
    $fixture=!$locked && !$combined && trip_billing_fixture_enabled() && !isset($details['demoPayload']);
    $diadocPdf=trip_billing_demo_diadoc_pdf_ready($record,$details);
    $trainingPdf=trip_billing_training_pdf_ready($record,$details);
    $invoiceDate=$details['invoiceDate']??(isset($details['demoPayload']['Date'])
        ? substr($details['demoPayload']['Date'],0,10) : null);
    $rollbackBlockReason=null;
    if ($external && isset($details['combined']) && ($details['rollback']??null)!=='done') {
        try {
            trip_billing_package_rollback_available($details['combined'],trip_billing_package_route($details['combined']));
        } catch (ApiError $exception) {
            $rollbackBlockReason=$exception->publicMessage;
        }
    } elseif ($external && $record['onec_status']==='saved' && ($details['rollback']??null)!=='done') {
        try {
            trip_billing_require_conditional_rollback($record,trip_billing_onec_route()['mode']['url']);
        } catch (ApiError $exception) {
            $rollbackBlockReason=$exception->publicMessage;
        }
    }
    unset($details['demoPayload'],$details['demoDraft'],$details['onecSource'],$details['onecDeleteVersion'],$details['onecMarkVersion'],
        $details['onecIssueProof'],$details['rollbackConsent'],$details['combined']);
    $canPrepare=!$locked && trip_billing_can_edit($record);
    $contractChoices=$canPrepare && in_array($record['onec_status'],['ready','rejected'],true)
        && workspace_role_matrix_can('catalog.contracts') ? trip_billing_contract_choices($details) : [];
    return ['id'=>(int)$record['id'],'revision'=>(int)$record['revision'],'details'=>$details,
        'invoiceDate'=>$invoiceDate,
        'templateKind'=>$details['templateKind']??((int)$record['template_revision']>0 ? 'individual' : null),
        'totals'=>client_invoice_totals($details['lines']),'onec'=>$record['onec_status'],
        'tripGross'=>(object)(($record['onec_status']==='saved' || $locked) ? array_map('workspace_trip_amount_label',trip_billing_gross_by_record($details)) : []),
        'onecNumber'=>$record['onec_number'],'diadoc'=>$record['diadoc_status'],'diadocId'=>$record['diadoc_id'],
        'diadocGridStatus'=>trip_billing_diadoc_grid_status($record['diadoc_status'],$details['rollback']??null),
        'diadocPdf'=>$diadocPdf,
        'trainingPdf'=>$trainingPdf,
        'rollback'=>$details['rollback']??null,'rollbackBlocked'=>$rollbackBlockReason!==null,'rollbackBlockReason'=>$rollbackBlockReason,
        'busy'=>(bool)$record['busy'],'canIssue'=>workspace_role_matrix_can('trip.billing.issue'),
        'canPrepare'=>$canPrepare,'contractChoices'=>$contractChoices,
        'diadocOnly'=>$diadocOnly,'draftLocked'=>$locked,'combined'=>$combined,
        'compositionCanChangeRoute'=>!$locked && in_array($record['onec_status'],['ready','rejected'],true)
            && trip_billing_package_scoped_profile($details)!==null,
        'transport'=>$external || $fixture || ($diadocOnly && $standaloneAvailable),'demoTransport'=>$external && trip_billing_demo_enabled(),
        'liveTransport'=>$external && trip_billing_live_connection_available()];
}

function trip_billing_can_edit(array $record): bool {
    return workspace_role_matrix_can('trip.billing.prepare') && (int)$record['actor_id']===(int)workspace_current_user()['id'];
}

function trip_billing_revision(array $record,array $input): void {
    if ((int)$record['revision']!==($input['revision']??null)) {
        throw new ApiError('stale_invoice','Черновик изменился. Откройте актуальную версию.',409);
    }
}

function trip_billing_build(array $table,array $client,array $ids,array $edits,?array $previous,
    ?string $requestedGroup=null,?string $contract=null,array $compositionInput=[],bool $preview=false): array {
    trip_billing_require_source_access($table);
    $prior=$previous ? trip_billing_details($previous) : [];
    $group=$previous ? ($prior['billingGroup']??null) : $requestedGroup;
    $records=trip_billing_records($table,$client,['ids'=>$ids,'lock'=>!$preview,'group'=>$group]);
    if (count($records)!==count($ids)) throw new ApiError('not_found','В отборе есть недоступный рейс или рейс другого клиента.',404);
    $partitioned=array_key_exists('selectedKeys',$compositionInput) || ($prior['partialBilling']??false)===true;
    $calculatedQuantities=$previous ? ($prior['sourceCalculatedQuantities']??$prior['partialBilling']??false) : true;
    $mapping=trip_billing_effective_mapping(trip_billing_mapping(),trip_billing_source_overrides());
    [$rows,$template]=trip_billing_rows($table,$client,$records,$previous ? (int)$previous['id'] : null,$group,
        mapping:$mapping,previous:$previous,contract:$contract,useSourceQuantity:($partitioned || $preview) && $calculatedQuantities);
    if (count($rows)!==count($ids)) throw new ApiError('not_found','Не удалось получить расчёт всех выбранных рейсов.',404);
    $sources=$claims=[];
    foreach ($rows as $row) {
        if (!$row['ready'] && (!$partitioned || $row['reason'])) {
            throw new ApiError('invalid_billing','Рейс '.$row['row'].'. '.(implode('. ',$row['reason']) ?: 'Все услуги уже заняты счётом.'),
                409,['row'=>$row['id']]);
        }
        $sources+=$row['lines'];
        $claims[$row['id']]=$row['otherClaims'];
    }
    $details=$template['details'];
    $composition=null;
    if ($partitioned || $preview) {
        $groups=$details['billingGroups']??[];
        foreach ($sources as &$source) {
            $source['group']=trip_billing_group_for_service($source['service'],$groups);
        }
        unset($source);
        $sourceKeys=$compositionInput['selectedKeys']??$prior['selectedKeys']??array_keys($sources);
        $selection=trip_billing_composition_keys($sourceKeys);
        if (array_diff($selection,array_keys($sources))) {
            throw new ApiError('stale_invoice','Выбранное начисление уже выставлено или изменилось. Обновите список услуг.',409);
        }
        $chosen=array_intersect_key($sources,array_fill_keys($selection,true));
        $options=trip_billing_composition_options($details,$mapping,$client['id']);
        $manual=trip_billing_composition_manual_input($compositionInput['manualRows']??$prior['manualRows']??[]);
        if (!$chosen && !$manual && !$preview) throw new ApiError('invalid_billing','Выберите хотя бы одну услугу для счёта.');
        $composition=trip_billing_composition_view($sources,$chosen,$options,$manual,$groups,$rows);
        $sources=trip_billing_composition_sources($chosen,$manual,$options,$rows,$claims,$details);
        if ($partitioned) {
            $details['partialBilling']=true;
            $details['sourceCalculatedQuantities']=$calculatedQuantities;
            $details['selectedKeys']=$selection;
            $details['manualRows']=array_values($manual);
            $details['compositionTrips']=$ids;
        }
    }
    if ($group!==null) $details['billingGroup']=$group;
    if (isset($prior['invoiceDate'])) $details['invoiceDate']=$prior['invoiceDate'];
    $priorSources=array_column($prior['tripSources']??[],null,'key');
    $priorLines=array_combine(array_keys($priorSources),$prior['lines']??[]);
    $partyFields=['buyer','seller','contract','currency'];
    $party=static fn(array $data): array=>array_map(static fn(string $key): mixed=>$data[$key]??null,$partyFields);
    if ($previous && $party(array_replace($details,['contract'=>$template['templateContract']]))!==$party($prior)) {
        throw new ApiError('invalid_billing','Реквизиты шаблона изменились. Подготовьте новый черновик.',409);
    }
    uasort($sources,static fn(array $a,array $b): int=>[$a['row'],$a['service']!=='X',$a['service']]
        <=>[$b['row'],$b['service']!=='X',$b['service']]);
    $lines=[];
    foreach ($sources as $key=>&$source) {
        $canonicalLine=$line=$source['line'];
        unset($source['line']);
        $source['key']=$key;
        $previousSource=$priorSources[$key]??null;
        $currentBasis=$source['inputBasis']??$source['basis'];
        $priorBasis=$previousSource['inputBasis']??$previousSource['basis']??$currentBasis;
        $edit=$edits[$key]??[];
        if (!is_array($edit)) throw new ApiError('invalid_billing','Проверьте правку услуги.');
        if ($edit && ($priorBasis!==$currentBasis || (isset($compositionInput['editBases'][$key])
                && $compositionInput['editBases'][$key]!==$currentBasis))) {
            throw new ApiError('stale_invoice','Начисление изменилось. Сверьте исходную сумму перед сохранением.',409,
                ['row'=>$source['record']]);
        }
        if (($previousSource['basis']??null)===$source['basis']) {
            $line=$priorLines[$key];
        } elseif ($previousSource && $priorBasis===$currentBasis) {
            $line['text']=$priorLines[$key]['text'];
        }
        if ($partitioned || ($previousSource['basis']??null)===$source['basis']) {
            $line=array_replace($line,array_intersect_key($edit,array_fill_keys(['text','quantity','price','vat'],true)));
        }
        if (!empty($source['split']) || !empty($source['manual'])) {
            $line=array_replace($line,array_intersect_key($canonicalLine,array_fill_keys(['quantity','price','vat'],true)));
        }
        $lines[]=$line;
    }
    unset($source);
    $details['tripSources']=array_values($sources);
    $lines=client_invoice_lines($lines);
    foreach ($lines as &$line) $line['unit']=client_invoice_service_unit($line['unit'],$line['code']);
    unset($line);
    $details['lines']=trip_billing_source_gross_lines($lines,$details['tripSources']);
    if ($composition!==null) {
        $composition=trip_billing_refresh_composition_lines($composition,$details['tripSources'],$details['lines']);
    }
    return [$template['revision'],$details,$composition];
}

function trip_billing_preview(array $table,array $client,array $input): array {
    $id=filter_var($input['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $record=$id ? trip_billing_draft($id,$client['id']) : null;
    if ($record && (!trip_billing_can_edit($record) || trip_billing_unnumbered($record) || !in_array($record['onec_status'],['ready','rejected'],true) || $record['busy'])) {
        throw new ApiError('forbidden','Состав может изменить автор открытого черновика.',403);
    }
    $prior=$record ? trip_billing_details($record) : [];
    if (($prior['discarded']??false)===true) throw new ApiError('rolled_back_invoice','Черновик удалён.',409);
    $trips=$input['trips']??$prior['compositionTrips']??array_values(array_unique(array_column($prior['tripSources']??[],'record')));
    $ids=trip_billing_ids($trips);
    $group=($input['billingGroup']??null)==='terminal' ? 'terminal' : null;
    [, $details,$composition]=trip_billing_build($table,$client,$ids,[],$record,$group,trip_billing_input_contract($input),$input,true);
    $combined=$record===null && trip_billing_package_selected(['onec_status'=>'ready','diadoc_status'=>'ready'],$details);
    $result=$record ? trip_billing_present($record,$details) : ['id'=>null,'revision'=>0,'onec'=>'ready','diadoc'=>'ready',
        'invoiceDate'=>null,'busy'=>false,'canPrepare'=>true,'canIssue'=>workspace_role_matrix_can('trip.billing.issue'),
        'diadocOnly'=>!$combined && trip_billing_diadoc_only(),'transport'=>trip_billing_transport_enabled(),'demoTransport'=>trip_billing_demo_enabled(),
        'liveTransport'=>$combined,'combined'=>$combined,
        'compositionCanChangeRoute'=>trip_billing_package_scoped_profile($details)!==null];
    $result['details']=$details;
    $result['templateKind']=$details['templateKind'];
    $result['contractChoices']=workspace_role_matrix_can('catalog.contracts') ? trip_billing_contract_choices($details) : [];
    $result['totals']=client_invoice_totals($details['lines']);
    $result['composition']=$composition;
    return $result;
}

function trip_billing_input_contract(array $input): ?string {
    if (!array_key_exists('contract',$input)) return null;
    workspace_role_matrix_require('catalog.contracts');
    $contract=onec_data_guid($input['contract']);
    if ($contract===null) throw new ApiError('invalid_billing_contract','Выберите договор из списка.',422,['field'=>'contract']);
    return $contract;
}

function trip_billing_save(array $table,array $client,array $input): array {
    $id=filter_var($input['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $request=onec_data_guid($input['request']??null);
    if (!$id && $request===null) throw new ApiError('invalid_billing','Обновите страницу для создания черновика.');
    $ids=trip_billing_ids($input['trips']??null);
    $edits=$input['edits']??[];
    if (!is_array($edits)) throw new ApiError('invalid_billing','Проверьте правки услуг.');
    return workspace_transaction(static function() use ($table,$client,$input,$id,$request,$ids,$edits): array {
        wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$client['id']]);
        $record=$id ? trip_billing_draft($id,$client['id'],true) : null;
        if ($record===null) {
            $existing=wquery('SELECT d.id FROM client_invoice_drafts d JOIN trip_client_billing b ON b.draft_id=d.id
                WHERE d.client_id=? AND d.request_key=?',[$client['id'],$request])->fetchColumn();
            if ($existing!==false) {
                $replay=trip_billing_draft((int)$existing,$client['id']);
                if (!trip_billing_can_edit($replay)) throw new ApiError('forbidden','Черновик может изменить его автор.',403);
                $replayDetails=trip_billing_details($replay);
                if (($replayDetails['discarded']??false)===true) {
                    throw new ApiError('rolled_back_invoice','Черновик удалён. Подготовьте новый черновик.',409);
                }
                if (($replayDetails['requestComposition']??null)!==trip_billing_request_composition($input,$ids)) {
                    throw new ApiError('stale_invoice','Этот запрос уже сохранён с другим составом. Откройте актуальный черновик.',409);
                }
                return trip_billing_present($replay)+['replayed'=>true];
            }
        } else {
            if (!trip_billing_can_edit($record)) throw new ApiError('forbidden','Черновик может изменить его автор.',403);
            trip_billing_revision($record,$input);
            if ((trip_billing_details($record)['discarded']??false)===true) {
                throw new ApiError('rolled_back_invoice','Черновик удалён. Подготовьте новый черновик.',409);
            }
            if (trip_billing_unnumbered($record) || !in_array($record['onec_status'],['ready','rejected'],true)) {
                if ((trip_billing_details($record)['rollback']??null)==='done') {
                    throw new ApiError('rolled_back_invoice','Счёт отменён. Подготовьте новый черновик.',409);
                }
                throw new ApiError('issued_invoice','Счёт передан на выставление.',409);
            }
            if ($record['busy']) throw new ApiError('billing_pending','Запрос ещё выполняется. Проверьте результат позже.',409);
        }
        $group=($input['billingGroup']??null)==='terminal' ? 'terminal' : null;
        [$templateRevision,$details,$composition]=trip_billing_build($table,$client,$ids,$edits,$record,$group,
            trip_billing_input_contract($input),$input);
        $details['requestComposition']=$record ? (trip_billing_details($record)['requestComposition']??null)
            : trip_billing_request_composition($input,$ids);
        if ($record===null) {
            wquery('INSERT INTO client_invoice_drafts (client_id,template_revision,request_key,details) VALUES (?,?,?,?)',
                [$client['id'],$templateRevision,$request,wjson($details)]);
            $id=(int)workspace_db()->lastInsertId();
            wquery('INSERT INTO trip_client_billing (draft_id,actor_id) VALUES (?,?)',[$id,workspace_current_user()['id']]);
        } else {
            wquery('UPDATE client_invoice_drafts SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
                [wjson($details),$id]);
            wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
            if ($record['onec_status']==='rejected') {
                wquery("UPDATE trip_client_billing SET onec_status='ready' WHERE draft_id=?",[$id]);
            }
            wquery('DELETE FROM trip_client_billing_sources WHERE draft_id=?',[$id]);
        }
        foreach (trip_billing_unique_claim_sources($details['tripSources']) as $source) {
            wquery('INSERT INTO trip_client_billing_sources (draft_id,record_id,service_key) VALUES (?,?,?)',
                [$id,$source['record'],$source['service']]);
        }
        if (($details['partialBilling']??false)===true) trip_billing_insert_claims($id,$details['tripSources']);
        workspace_audit(['row'=>$client['id'],'label'=>'Черновик счёта №'.$id,'category'=>'client_invoice',
            'after'=>['lines'=>count($details['lines'])],'action'=>'save_trip_invoice_draft']);
        $result=trip_billing_present(trip_billing_draft($id,$client['id']));
        if ($composition!==null) $result['composition']=$composition;
        if ($record!==null) {
            $before=trip_billing_source_basis(trip_billing_details($record)['tripSources']);
            $after=trip_billing_source_basis($details['tripSources']);
            $result['sourcesChanged']=$composition===null ? $before!=$after
                : array_intersect_key($before,$after)!=array_intersect_key($after,$before);
        }
        return $result;
    },true);
}

function trip_billing_discard(array $client,int $id,array $input): array {
    return workspace_transaction(static function() use ($client,$id,$input): array {
        wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$client['id']]);
        $record=trip_billing_draft($id,$client['id'],true);
        if (!trip_billing_can_edit($record)) throw new ApiError('forbidden','Черновик может удалить его автор.',403);
        $details=trip_billing_details($record);
        if (($details['discarded']??false)===true) return ['discarded'=>true];
        trip_billing_revision($record,$input);
        if (trip_billing_unnumbered($record) || !in_array($record['onec_status'],['ready','rejected'],true) || $record['busy']) {
            throw new ApiError('issued_invoice','Удалить можно только невыставленный черновик.',409);
        }
        wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
        wquery('DELETE FROM trip_client_billing_sources WHERE draft_id=?',[$id]);
        $details['discarded']=true;
        wquery('UPDATE client_invoice_drafts SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
            [wjson($details),$id]);
        workspace_audit(['row'=>$client['id'],'label'=>'Черновик счёта №'.$id,'category'=>'client_invoice',
            'action'=>'discard_trip_invoice_draft']);
        return ['discarded'=>true];
    },true);
}

function trip_billing_validate_to_issue(array $table,array $client,array $record): ?array {
    $details=trip_billing_details($record);
    $oldSources=$details['tripSources'];
    $ids=array_values(array_unique(array_column($oldSources,'record')));
    [, $current]=trip_billing_build($table,$client,$ids,[],$record);
    if (array_column($oldSources,'basis','key')!=array_column($current['tripSources'],'basis','key')) {
        throw new ApiError('stale_invoice','Начисления рейсов изменились. Вернитесь к отбору и проверьте суммы.',409);
    }
    if (!client_invoice_totals($details['lines'])) {
        throw new ApiError('invalid_billing','Проверьте цену и НДС во всех строках.');
    }
    $snapshot=static fn(array $data): array=>[
        $data['buyerDetails']['inn']??null,$data['buyerDetails']['kpp']??null,$data['buyerDetails']['name']??null,
        $data['sellerLabel']??null,$data['contractLabel']??null,$data['currencyLabel']??null,
    ];
    if ($snapshot($details)!==$snapshot($current)) {
        $live=array_intersect_key($current,array_fill_keys(['buyerDetails','sellerLabel','contractLabel','currencyLabel'],true));
        wquery('UPDATE client_invoice_drafts SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
            [wjson(array_replace($details,$live)),$record['id']]);
        workspace_audit(['row'=>$client['id'],'label'=>'Черновик счёта №'.$record['id'],'category'=>'client_invoice',
            'action'=>'refresh_trip_invoice_requisites','after'=>['revision'=>(int)$record['revision']+1]]);
        return trip_billing_draft((int)$record['id'],$client['id']);
    }
    return null;
}

function trip_billing_reserve(array $record): void {
    trip_billing_insert_claims((int)$record['id'],trip_billing_details($record)['tripSources']);
}

function trip_billing_insert_claims(int $id,array $sources): void {
    $current=wquery('SELECT record_id,service_key FROM trip_client_billing_claims WHERE draft_id=? FOR UPDATE',[$id]);
    $owned=[];
    foreach ($current as $claim) $owned[$claim['record_id'].':'.$claim['service_key']]=true;
    try {
        foreach (trip_billing_unique_claim_sources($sources) as $source) {
            if (isset($owned[$source['record'].':'.$source['service']])) continue;
            wquery('INSERT INTO trip_client_billing_claims (record_id,service_key,draft_id) VALUES (?,?,?)',
                [$source['record'],$source['service'],$id]);
        }
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1]??0)!==1062) throw $error;
        throw new ApiError('duplicate_billing','Услуга уже связана с другим счётом. Вернитесь к отбору.',409);
    }
}

function trip_billing_verify_confirmed_totals(array $record,mixed $confirmed): void {
    $lines=trip_billing_details($record)['lines'];
    $current=client_invoice_totals($lines);
    if ($confirmed===null) {
        // Older tabs calculate totals from the rounded unit price without the source gross.
        foreach ($lines as &$line) unset($line['sourceGross']);
        unset($line);
        $confirmed=client_invoice_totals($lines);
    }
    if ($current===null || !is_array($confirmed) || ($confirmed['gross']??null)!==$current['gross']
        || ($confirmed['vat']??null)!==$current['vat']) {
        throw new ApiError('billing_totals_changed','Сумма счёта или НДС изменились. Обновите страницу и заново подтвердите счёт.',409);
    }
}

function trip_billing_is_invoice_date(mixed $value): bool {
    return is_string($value) && preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D',$value,$parts)
        && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
}

function trip_billing_invoice_date(mixed $value): ?string {
    if ($value===null) return null;
    if (!trip_billing_is_invoice_date($value)) {
        throw new ApiError('invalid_billing_date','Введите действительную дату счёта в формате ДД.ММ.ГГГГ.',
            400,['field'=>'invoiceDate']);
    }
    return $value;
}

function trip_billing_prepare_submission(array $client,int $id,array $input,string $provider): array {
    if ($provider==='onec' && trip_billing_live_scoped()) {
        throw new ApiError('billing_confirmation','Подключение изменилось. Откройте счёт заново.',409);
    }
    return workspace_transaction(static function() use ($client,$id,$input,$provider): array {
        $record=trip_billing_draft($id,$client['id'],true);
        trip_billing_revision($record,$input);
        if ((trip_billing_details($record)['discarded']??false)===true) {
            throw new ApiError('rolled_back_invoice','Черновик удалён. Подготовьте новый черновик.',409);
        }
        $details=trip_billing_details($record);
        if (trip_billing_unnumbered($record)) {
            throw new ApiError('billing_unavailable','Откройте сохранённый черновик Диадока. Повторное выставление в 1С заблокировано.',409);
        }
        $demoPayload=$details['demoPayload']??null;
        if (trip_billing_onec_enabled()) {
            if ($demoPayload!==null || in_array($record['onec_status'],['saved','pending'],true)) {
                trip_billing_require_source($details);
            }
        } elseif ($demoPayload!==null) {
            throw new ApiError('billing_unavailable','Для счёта требуется исходное подключение.',409);
        }
        if (isset($details['rollback'])) {
            throw new ApiError('billing_rollback','Для этого счёта начат откат.',409);
        }
        if ($provider==='diadoc' && $record['onec_status']!=='saved') {
            throw new ApiError('invalid_billing','Сначала подтвердите результат выставления в 1С.',409);
        }
        $field=$provider==='onec' ? 'onec_status' : 'diadoc_status';
        $status=$record[$field];
        if ($status==='saved') return [$record,null,null];
        if ($record['busy']) throw new ApiError('billing_pending','Запрос ещё выполняется. Проверьте результат позже.',409);
        $invoiceDate=null;
        if ($provider==='onec' && in_array($status,['ready','rejected'],true)) {
            if (($input['confirmed']??null)!==true) {
                throw new ApiError('billing_confirmation','Подтвердите выставление счёта.');
            }
            $liveConfirmed=($input['liveConfirmed']??false)===true;
            if ($liveConfirmed!==trip_billing_live_connection_available()) {
                throw new ApiError('billing_confirmation','База 1С изменилась. Откройте счёт заново и подтвердите выставление.',409);
            }
            trip_billing_verify_confirmed_totals($record,$input['confirmedTotals']??null);
            $invoiceDate=trip_billing_invoice_date($input['invoiceDate']??null);
        }
        $token=bin2hex(random_bytes(16));
        wquery('UPDATE trip_client_billing SET lease_token=?,lease_until=UTC_TIMESTAMP(6)+INTERVAL 90 SECOND
            WHERE draft_id=?',[$token,$id]);
        return [$record,$token,$invoiceDate];
    });
}

function trip_billing_lease_record(array $client,int $id,string $token): array {
    $record=trip_billing_draft($id,$client['id'],true);
    if ($record['lease_token']!==$token || !wquery('SELECT lease_until>UTC_TIMESTAMP(6)
        FROM trip_client_billing WHERE draft_id=?',[$id])->fetchColumn()) {
        throw new ApiError('billing_pending','Допуск к запросу истёк. Откройте актуальный черновик.',409);
    }
    workspace_role_matrix_require('trip.billing.issue');
    return $record;
}

function trip_billing_record_result(array $client,int $id,string $provider,array $result,bool $fixture): array {
    if ($provider==='onec') {
        if (!$fixture && $result['status']==='saved' && isset($result['issueProof'])) {
            // Same lease and transaction as the issued number. Do not rewrite any unrelated details.
            wquery("UPDATE client_invoice_drafts SET details=JSON_SET(details,'$.onecIssueProof',CAST(? AS JSON)) WHERE id=?",
                [wjson($result['issueProof']),$id]);
        }
        wquery('UPDATE trip_client_billing SET onec_status=?,onec_id=?,onec_number=?,lease_token=NULL,lease_until=NULL
            WHERE draft_id=?',[$result['status'],$result['id']??null,$result['number']??null,$id]);
        if ($result['status']==='rejected') wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
    } else {
        wquery('UPDATE trip_client_billing SET diadoc_status=?,diadoc_id=?,lease_token=NULL,lease_until=NULL
            WHERE draft_id=?',[$result['status'],$result['id']??null,$id]);
    }
    workspace_audit(['row'=>$client['id'],'label'=>'Черновик счёта №'.$id,'category'=>'client_invoice',
        'action'=>'trip_invoice_'.$provider,'after'=>['result'=>$result['status'],'fixture'=>$fixture]]);
    return trip_billing_draft($id,$client['id']);
}

function trip_billing_dispatch(array $table,array $client,int $id,string $provider,string $token,?string $invoiceDate): array {
    return workspace_transaction(static function() use ($table,$client,$id,$provider,$token,$invoiceDate): array {
        if ($provider==='onec') wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$client['id']]);
        $record=trip_billing_lease_record($client,$id,$token);
        $lookup=$record[$provider==='onec' ? 'onec_status' : 'diadoc_status']==='pending';
        if ($provider==='onec' && !$lookup) {
            if (trip_billing_validate_to_issue($table,$client,$record)!==null) {
                wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=?',[$id]);
                return [trip_billing_draft($id,$client['id']),true];
            }
            trip_billing_reserve($record);
        }
        // The fixture uses this transaction for admission, its ledger and the local outcome.
        // A network transport cannot take part in this transaction.
        $details=trip_billing_details($record);
        if ($provider==='onec' && !$lookup) {
            $details['invoiceDate']=$invoiceDate??(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
            wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[wjson($details),$id]);
            $details=trip_billing_details(trip_billing_draft($id,$client['id']));
        }
        $details['onecId']=$record['onec_id'];
        $details['onecNumber']=$record['onec_number'];
        $result=trip_billing_fixture($provider,$id,$record['request_key'],$details,$lookup,$token);
        return [trip_billing_record_result($client,$id,$provider,$result,true),false];
    },true);
}

function trip_billing_require_server_act(array $table,array $client,array $details): void {
    $ids=array_values(array_unique(array_map('intval',array_column($details['tripSources']??[],'record'))));
    $group=$details['billingGroup']??null;
    $terminal=$group==='terminal';
    $message=$terminal ? 'Для записи в 1С подтвердите «Акт Пор = Да» во всех рейсах счёта.'
        : 'Для записи в 1С укажите действительную дату в столбце «Акт Пор» во всех рейсах счёта.';
    $records=$ids ? trip_billing_records($table,$client,['ids'=>$ids,'group'=>$group]) : [];
    if (!$records || count($records)!==count($ids)) {
        throw new ApiError('billing_act_required',$message,409);
    }
    if ($terminal) return;

    $numbers=array_map('intval',array_column($records,'row_num'));
    $projection=vitrine_data($numbers,false,null,$table,includeViewOptions:false)['rows'];
    $dated=array_filter($projection,static fn(array $row): bool=>trip_billing_has_act_date((string)($row['values']['AQ']??'')));
    if (array_diff($ids,array_column($dated,'recordId'))) {
        throw new ApiError('billing_act_required',$message,409);
    }
}

function trip_billing_check_before_create(array $table,array $client,array $record,string $token,bool $lookup): void {
    $details=trip_billing_details($record);
    try {
        trip_billing_require_server_act($table,$client,$details);
    } catch (ApiError $error) {
        // This worker has not sent POST. A previous worker's outcome may still be unknown.
        if ($lookup || $error->publicCode!=='billing_act_required') throw $error;
        $id=(int)$record['id'];
        $draft=workspace_transaction(static function() use ($client,$id,$record,$token,$details): array {
            wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$client['id']]);
            $current=trip_billing_lease_record($client,$id,$token);
            if ($current['onec_status']!=='pending' || $current['onec_id']!==null) {
                throw new ApiError('billing_pending','Проверьте результат выставления счёта.',409);
            }
            // Partial drafts already held their service claims before submission.
            if (empty($details['partialBilling']) || $record['onec_status']==='rejected') {
                wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
            }
            wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[$record['details'],$id]);
            wquery('UPDATE trip_client_billing SET onec_status=?,lease_token=NULL,lease_until=NULL WHERE draft_id=?',
                [$record['onec_status'],$id]);
            return trip_billing_draft($id,$client['id']);
        },true);
        throw new ApiError('billing_act_required',$error->publicMessage,409,['draft'=>trip_billing_present($draft)]);
    }
}

function trip_billing_demo_dispatch(array $table,array $client,int $id,string $provider,string $token,?string $pdf,?string $invoiceDate): array {
    [$record,$payload,$lookup,$reconfirm,$box]=workspace_transaction(static function() use ($table,$client,$id,$provider,$token,$pdf,$invoiceDate): array {
        if ($provider==='onec') wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$client['id']]);
        $record=trip_billing_lease_record($client,$id,$token);
        $details=trip_billing_details($record);
        $field=$provider==='onec' ? 'onec_status' : 'diadoc_status';
        $lookup=$record[$field]==='pending';
        if ($provider==='onec' && !$lookup) {
            if (trip_billing_validate_to_issue($table,$client,$record)!==null) {
                wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=?',[$id]);
                return [trip_billing_draft($id,$client['id']),null,false,true,null];
            }
            trip_billing_reserve($record);
            $now=new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow'));
            $details['invoiceDate']=$invoiceDate??$now->format('Y-m-d');
            $date=$details['invoiceDate'].$now->format('\TH:i:s');
            $live=trip_billing_live_connection_available();
            if ($live) $details['onecSource']=trip_billing_onec_route()['source'];
            unset($details['onecIssueProof'],$details['onecDeleteVersion'],$details['onecMarkVersion'],$details['rollbackConsent']);
            $details['demoPayload']=trip_billing_demo_onec_payload($record['request_key'],$date,$details,$live);
            wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[wjson($details),$id]);
            $details=trip_billing_details(trip_billing_draft($id,$client['id']));
        }
        $box=null;
        if ($provider==='diadoc') {
            $box=strtolower(runtime_config()['TRIP_BILLING_DIADOC_BOX_ID']);
            $attachment=['box'=>$box,'sha256'=>hash('sha256',$pdf)];
            if (($details['demoDraft']??$attachment)!==$attachment) {
                throw new ApiError('billing_pdf','Ящик или файл изменился. Возобновите сохранение с исходным PDF и ящиком.',409);
            }
            if (!isset($details['demoDraft'])) {
                $details['demoDraft']=$attachment;
                wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[wjson($details),$id]);
            }
        }
        $payload=$details['demoPayload']??null;
        if ($payload===null) throw new ApiError('billing_unavailable','Снимок выставления в 1С отсутствует.',409);
        // A later worker may look up this immutable submission even if the request times out.
        wquery("UPDATE trip_client_billing SET $field='pending' WHERE draft_id=?",[$id]);
        return [$record,$payload,$lookup,false,$box];
    },true);
    if ($reconfirm) return [$record,true];

    $beforeCreate=trip_billing_server_onec_enabled()
        ? static fn()=>trip_billing_check_before_create($table,$client,$record,$token,$lookup) : null;
    $result=$provider==='onec'
        ? trip_billing_demo_onec($payload,$lookup,$beforeCreate)
        : trip_billing_demo_diadoc($record['onec_id'],$record['onec_number'],$pdf,$lookup,$box);
    return workspace_transaction(static function() use ($client,$id,$provider,$token,$result): array {
        trip_billing_lease_record($client,$id,$token);
        return [trip_billing_record_result($client,$id,$provider,$result,false),false];
    },true);
}

function trip_billing_submit_provider(array $table,array $client,int $id,array $input,string $provider): array {
    [$record,$token,$invoiceDate]=trip_billing_prepare_submission($client,$id,$input,$provider);
    if ($token===null) return $record;
    try {
        if (trip_billing_onec_enabled()) {
            $pdf=$provider==='diadoc' ? trip_billing_demo_pdf($record) : null;
            [$record,$reconfirm]=trip_billing_demo_dispatch($table,$client,$id,$provider,$token,$pdf,$invoiceDate);
        } else {
            [$record,$reconfirm]=trip_billing_dispatch($table,$client,$id,$provider,$token,$invoiceDate);
        }
    } catch (IntegrationServiceError $error) {
        wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=? AND lease_token=?',[$id,$token]);
        throw new ApiError('billing_provider','Ошибка подключения. Откройте счёт и проверьте результат операции.',503,
            ['draft'=>trip_billing_present(trip_billing_draft($id,$client['id']))]);
    } catch (Throwable $error) {
        wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=? AND lease_token=?',[$id,$token]);
        throw $error;
    }
    if ($reconfirm) {
        throw new ApiError('billing_requisites_changed','Реквизиты 1С обновились. Проверьте их и подтвердите выставление ещё раз.',
            409,['draft'=>trip_billing_present($record)]);
    }
    return $record;
}

function trip_billing_submit(array $table,array $client,int $id,array $input,bool $onlyDiadoc): array {
    workspace_role_matrix_require('trip.billing.issue');
    if (!trip_billing_transport_enabled()) {
        throw new ApiError('billing_unavailable','Подключение для записи не настроено.',503);
    }
    $existingStandalone=false;
    if (trip_billing_live_connection_available() || isset($input['issueContract'])) {
        $record=trip_billing_draft($id,$client['id']);
        $details=trip_billing_details($record);
        $existingStandalone=trip_billing_existing_unnumbered_live($record,$details);
        if (trip_billing_package_selected($record,$details) || isset($input['issueContract'])) {
            return trip_billing_package_submit($table,$client,$id,$input,$onlyDiadoc,$record);
        }
        if (trip_billing_live_scoped() && isset($details['demoPayload']) && $record['onec_status']==='saved'
            && $onlyDiadoc && empty($input['diadocOnly'])) {
            return trip_billing_present(trip_billing_submit_provider($table,$client,$id,$input,'diadoc'));
        }
    }
    if (trip_billing_diadoc_only() || $existingStandalone) {
        if (!$onlyDiadoc || ($input['diadocOnly']??false)!==true || !empty($input['liveConfirmed'])) {
            throw new ApiError('billing_confirmation','Подтвердите сохранение черновика без 1С.',409);
        }
        return trip_billing_save_unnumbered($table,$client,$id,$input);
    }
    if (!empty($input['diadocOnly'])) throw new ApiError('billing_confirmation','Подключение изменилось. Откройте счёт заново.',409);
    if ($onlyDiadoc) return trip_billing_present(trip_billing_submit_provider($table,$client,$id,$input,'diadoc'));
    $document=trip_billing_submit_provider($table,$client,$id,$input,'onec');
    if (($input['onecOnly']??false)===true || $document['onec_status']!=='saved' || $document['diadoc_status']!=='ready') {
        return trip_billing_present($document);
    }
    return trip_billing_present(trip_billing_submit_provider($table,$client,$id,$input,'diadoc'));
}

const TRIP_BILLING_PHYSICAL_DELETE='physical-delete-v1';

// A cached client may still describe a reversible mark. Refuse its request before any side effect.
function trip_billing_require_physical_confirmation(array $input,string $provider): void {
    if (($input['confirmed']??null)!==true || ($input['rollbackContract']??null)!==TRIP_BILLING_PHYSICAL_DELETE
        || ($input['step']??null)!==$provider || !in_array($provider,['diadoc','onec'],true)) {
        throw new ApiError('billing_confirmation','Обновите страницу и заново подтвердите полное удаление счёта из 1С.',409);
    }
}

function trip_billing_rollback(array $client,int $id,array $input): array {
    workspace_role_matrix_require('trip.billing.issue');
    if (!trip_billing_transport_enabled()) {
        throw new ApiError('billing_unavailable','Подключение для отмены счёта не настроено.',503);
    }
    if (trip_billing_live_connection_available() || ($input['rollbackContract']??null)===TRIP_BILLING_PACKAGE_CONTRACT) {
        $record=trip_billing_draft($id,$client['id']);
        if (isset(trip_billing_details($record)['combined'])) return trip_billing_package_rollback($client,$id,$input,$record);
    }
    $provider=$input['step']??null;
    if (($input['confirmed']??null)!==true || !in_array($provider,['diadoc','onec'],true)) {
        throw new ApiError('billing_confirmation','Подтвердите полный откат счёта.');
    }
    if (trip_billing_onec_enabled() || trip_billing_diadoc_only()) return trip_billing_demo_rollback($client,$id,$input,$provider);
    return workspace_transaction(static function() use ($client,$id,$provider,$input): array {
        $record=trip_billing_draft($id,$client['id'],true);
        $details=trip_billing_details($record);
        if (trip_billing_unnumbered($record) || isset($details['demoPayload'])) throw new ApiError('billing_unavailable','Для счёта требуется исходное подключение.',409);
        $next=$details['rollback']??'diadoc';
        if ($next==='done' || ($next==='onec' && $provider==='diadoc')) return trip_billing_present($record);
        trip_billing_revision($record,$input);
        if ($record['onec_status']!=='saved' || $record['diadoc_status']==='pending' || $record['busy'] || $provider!==$next) {
            throw new ApiError('billing_rollback','Дождитесь подтверждения результата выставления и повторите откат.',409);
        }
        trip_billing_fixture_remove($id,$provider,$record[$provider.'_id']);
        if ($provider==='onec') wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
        $details['rollback']=$provider==='diadoc' ? 'onec' : 'done';
        wquery('UPDATE client_invoice_drafts SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
            [wjson($details),$id]);
        workspace_audit(['row'=>$client['id'],'label'=>'Счёт '.$record['onec_number'],'category'=>'client_invoice',
            'action'=>'rollback_trip_invoice_'.$provider,'after'=>['step'=>$details['rollback'],'fixture'=>true]]);
        return trip_billing_present(trip_billing_draft($id,$client['id']));
    },true);
}

function trip_billing_rollback_checkpoint(array $client,int $id,string $token,string $field,string $value): void {
    workspace_transaction(static function() use ($client,$id,$token,$field,$value): void {
        $locked=trip_billing_lease_record($client,$id,$token);
        $details=trip_billing_details($locked);
        $details[$field]=$value;
        if ($field==='rollback') {
            $details['rollbackConsent']=trip_billing_unnumbered($locked) ? 'draft-trash-v1' : TRIP_BILLING_PHYSICAL_DELETE;
        }
        wquery('UPDATE client_invoice_drafts SET details=? WHERE id=?',[wjson($details),$id]);
        wquery('UPDATE trip_client_billing SET lease_until=UTC_TIMESTAMP(6)+INTERVAL 90 SECOND WHERE draft_id=?',[$id]);
    },true);
}

function trip_billing_demo_rollback(array $client,int $id,array $input,string $provider): array {
    [$record,$token,$box]=workspace_transaction(static function() use ($client,$id,$input,$provider): array {
        $record=trip_billing_draft($id,$client['id'],true);
        $details=trip_billing_details($record);
        $next=$details['rollback']??'diadoc';
        $standalone=trip_billing_unnumbered($record);
        if ($standalone) {
            if ($provider!=='diadoc' || ($input['rollbackContract']??null)!=='draft-trash-v1') {
                throw new ApiError('billing_confirmation','Подтвердите перемещение черновика Диадока в корзину.',409);
            }
        } else {
            trip_billing_require_physical_confirmation($input,$provider);
        }
        if ($next==='done' || ($next==='onec' && $provider==='diadoc')) return [$record,null,null];
        trip_billing_revision($record,$input);
        $valid=$standalone
            ? (trip_billing_diadoc_only() || trip_billing_existing_unnumbered_live($record,$details))
                && $provider==='diadoc' && isset($details['demoDraft']) && !isset($details['demoPayload'])
                && $record['onec_id']===null && $record['onec_number']===null && $record['diadoc_status']==='saved'
                && onec_data_guid($record['diadoc_id'])!==null
            : trip_billing_onec_enabled() && isset($details['demoPayload']) && $record['onec_status']==='saved';
        if (!$valid || $record['diadoc_status']==='pending' || $record['busy'] || $provider!==$next) {
            throw new ApiError('billing_rollback','Проверьте результат выставления перед откатом.',409);
        }
        if (!$standalone) {
            trip_billing_require_source($details);
            trip_billing_require_conditional_rollback($record,trip_billing_onec_route()['mode']['url']);
        }
        $box=trip_billing_diadoc_snapshot_box($details['demoDraft']??[]);
        if ($provider==='diadoc' && $record['diadoc_id']!==null
            && $box!==strtolower(runtime_config()['TRIP_BILLING_DIADOC_BOX_ID'])) {
            throw new ApiError('billing_rollback','Для отмены нужен исходный ящик Диадока.',409);
        }
        $token=bin2hex(random_bytes(16));
        wquery('UPDATE trip_client_billing SET lease_token=?,lease_until=UTC_TIMESTAMP(6)+INTERVAL 90 SECOND
            WHERE draft_id=?',[$token,$id]);
        return [$record,$token,$box];
    },true);
    if ($token===null) return trip_billing_present($record);

    try {
        if ($provider==='diadoc') {
            // A standalone draft has no 1C invoice. Numbered invoices keep all conditional-delete checks.
            if (!trip_billing_unnumbered($record)) {
                trip_billing_check_issued_invoice($record,trip_billing_onec_route()['mode']['url'],'trip_billing_onec_request');
            }
            trip_billing_rollback_checkpoint($client,$id,$token,'rollback','diadoc');
            $pair=trip_billing_unnumbered($record) ? trip_billing_details($record)['demoDraft'] : null;
            trip_billing_remove_diadoc_draft($record['diadoc_id'],$box,$pair);
        } else {
            // Persist the verified version before DELETE so a lost response can be reconciled.
            $remember=static function(string $version,string $checkpoint) use ($client,$id,$token): void {
                trip_billing_rollback_checkpoint($client,$id,$token,$checkpoint,$version);
            };
            trip_billing_delete_onec_invoice($record,trip_billing_onec_route()['mode']['url'],$remember,'trip_billing_onec_request');
        }
        return workspace_transaction(static function() use ($client,$id,$provider,$token): array {
            $record=trip_billing_lease_record($client,$id,$token);
            $details=trip_billing_details($record);
            $details['rollback']=$provider==='diadoc' && !trip_billing_unnumbered($record) ? 'onec' : 'done';
            if ($details['rollback']==='done') wquery('DELETE FROM trip_client_billing_claims WHERE draft_id=?',[$id]);
            wquery('UPDATE client_invoice_drafts SET revision=revision+1,details=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
                [wjson($details),$id]);
            wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=?',[$id]);
            workspace_audit(['row'=>$client['id'],'label'=>'Счёт '.($record['onec_number'] ?: 'без номера'),'category'=>'client_invoice',
                'action'=>'rollback_trip_invoice_'.$provider,'after'=>['step'=>$details['rollback'],'fixture'=>false]]);
            return trip_billing_present(trip_billing_draft($id,$client['id']));
        },true);
    } catch (IntegrationServiceError $error) {
        throw new ApiError('billing_rollback','Сервис не подтвердил отмену. Продолжите откат из карточки счёта.',503);
    } finally {
        wquery('UPDATE trip_client_billing SET lease_token=NULL,lease_until=NULL WHERE draft_id=? AND lease_token=?',[$id,$token]);
    }
}

function trip_billing_page(array $query): array {
    $table=trip_billing_table();
    $grid=trip_billing_grid($table);
    $catalog=(int)workspace_client_grid_catalog()['id'];
    $clientId=filter_var($query['billingClient']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $search=is_string($query['q']??null) ? mb_substr(trim($query['q']),0,120) : '';
    $current=filter_var($query['bill']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $group=($query['billingGroup']??null)==='terminal' ? 'terminal' : null;
    $before=$group ? filter_var($query['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>2]]) : false;
    $next=null;
    $draftClient=$current
        ? (filter_var($query['billClient']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: $clientId)
        : null;
    $selectedClient=$clientId ? trip_billing_client($clientId) : null;
    $keepIssued=$group===null;
    $records=$group && !$selectedClient ? [] : trip_billing_records($table,$selectedClient,
        ['search'=>$search,'group'=>$group,'before'=>$before?:null,'keepIssued'=>$keepIssued,
        'includeHistorical'=>$group===null && onec_data_schema_prefix()!=='']);
    if ($group && count($records)>TRIP_BILLING_PAGE_SIZE) {
        array_pop($records);
        $next=(int)$records[array_key_last($records)]['row_num'];
    }
    $projection=trip_billing_projection($table,$records,$group===null,$keepIssued);
    $clientRecords=[];
    foreach ($records as $record) $clientRecords[(int)$record['client_id']][]=$record;
    $entries=[];
    if ($clientRecords) {
        $requisites=$selectedClient ? [] : workspace_client_requisites($catalog,array_keys($clientRecords));
        foreach ($clientRecords as $id=>$customerRecords) {
            $entries[$id]=$selectedClient??['id'=>$id,'name'=>$customerRecords[0]['client_name'],'inn'=>$requisites[$id]['D']??''];
        }
    }
    $contexts=client_invoice_queue_contexts($entries);
    $mapping=$entries ? trip_billing_effective_mapping(trip_billing_mapping(),trip_billing_source_overrides()) : [];
    $groups=[];
    foreach ($clientRecords as $id=>$customerRecords) {
        $entry=$entries[$id];
        [$rows]=trip_billing_rows($table,$entry,$customerRecords,group:$group,projection:$projection,queue:$contexts[$id],mapping:$mapping);
        if ($group===null) {
            uasort($rows,static fn(array $a,array $b): int=>
                [workspace_trip_date_key($a['date'])??'9999-12-31',$a['row']]
                <=>[workspace_trip_date_key($b['date'])??'9999-12-31',$b['row']]);
        }
        if (!$rows) continue;
        $groups[]=['id'=>$id,'name'=>$entry['name'],'rows'=>$rows];
    }
    $historyServices=[];
    $historyInvoices=trip_billing_history_matches((int)$table['id'],$groups,$contexts,$group,$historyServices);
    if ($group===null) {
        foreach ($groups as &$customer) {
            foreach ($customer['rows'] as $id=>&$row) {
                if ($row['eligible'] || $row['keptIssued']) continue;
                if ($row['status']==='Отменён' || !isset($historyInvoices[$id])) {
                    unset($customer['rows'][$id]);
                    continue;
                }
                $row['status']='Счёт выставлен в 1С';
                $row['ready']=false;
                $row['repairs']=$row['reason']=[];
            }
            unset($row);
        }
        unset($customer);
        $groups=array_values(array_filter($groups,static fn(array $customer): bool=>(bool)$customer['rows']));
    }
    $visibleIds=[];
    foreach ($groups as $customer) foreach ($customer['rows'] as $row) $visibleIds[$row['id']]=true;
    $historyInvoices=array_intersect_key($historyInvoices,$visibleIds);
    // The projected rows are handled by this view and never mount the editable Avtovyvoz grid.
    return ['table'=>$grid,'palette'=>workspace_palette(),'preferences'=>trip_billing_preferences($grid),'billing'=>[
        'groups'=>$groups,'client'=>$clientId?:null,'draft'=>$draftClient ? ($current?:null) : null,
        'historyInvoices'=>$historyInvoices,'issueDelays'=>trip_billing_issue_delays((int)$table['id'],$groups,$historyInvoices),
        'serviceInvoices'=>trip_billing_amount_status($groups,$projection[1],array_intersect_key($historyServices,$visibleIds)),
        'draftClient'=>$draftClient?:null,'search'=>$search,'group'=>$group,'next'=>$next,'before'=>$before?:null,
        'canPrepare'=>workspace_role_matrix_can('trip.billing.prepare'),
        'canRepairTemplate'=>workspace_role_matrix_can('trip.billing.prepare')
            && workspace_role_matrix_can('accounting.templates.view') && client_invoice_can_edit($catalog)]];
}

function trip_billing_api(string $method): never {
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $table=trip_billing_table();
    $input=$method==='POST' ? wbody(4000000) : $_GET;
    $clientId=filter_var($input['client']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$clientId) throw new ApiError('invalid_billing','Выберите клиента.');
    $client=trip_billing_client($clientId);
    $id=filter_var($input['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($method==='GET') {
        $record=trip_billing_draft($id?:0,$clientId);
        if (!trip_billing_unnumbered($record) && in_array($record['onec_status'],['ready','rejected'],true)
            && (int)$record['actor_id']!==(int)workspace_current_user()['id']) {
            throw new ApiError('not_found','Черновик недоступен.',404);
        }
        if ((trip_billing_details($record)['discarded']??false)===true) {
            throw new ApiError('rolled_back_invoice','Черновик удалён. Подготовьте новый черновик.',409);
        }
        $format=$_GET['format']??null;
        if (in_array($format,['diadoc-pdf','training-pdf'],true)) {
            $training=$format==='training-pdf';
            [$name,$pdf]=$training ? trip_billing_training_pdf($record) : trip_billing_demo_diadoc_pdf($record);
            header('Content-Type: application/pdf');
            $disposition=$training ? 'attachment' : 'inline';
            header("Content-Disposition: $disposition; filename=\"invoice.pdf\"; filename*=UTF-8''".rawurlencode($name));
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            echo $pdf;
            exit;
        }
        json_response(trip_billing_present($record));
    }
    $action=$input['action']??null;
    if ($action==='preview') {
        workspace_role_matrix_require('trip.billing.prepare');
        json_response(trip_billing_preview($table,$client,$input));
    }
    if ($action==='save') {
        workspace_role_matrix_require('trip.billing.prepare');
        json_response(trip_billing_save($table,$client,$input));
    }
    if ($id && $action==='discard') {
        workspace_role_matrix_require('trip.billing.prepare');
        json_response(trip_billing_discard($client,$id,$input));
    }
    if ($id && in_array($action,['issue','diadoc'],true)) {
        json_response(trip_billing_submit($table,$client,$id,$input,$action==='diadoc'));
    }
    if ($id && $action==='rollback') json_response(trip_billing_rollback($client,$id,$input));
    throw new ApiError('invalid_billing','Выберите действие со счётом.');
}

function trip_billing_settlement_links(int $recordId,string $group): array {
    if (!wquery("SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trip_client_billing_claims'")->fetchColumn()) return [];
    $rows=wquery("SELECT d.client_id,c.draft_id,b.onec_number,c.service_key
        FROM trip_client_billing_claims c JOIN trip_client_billing b ON b.draft_id=c.draft_id
        JOIN client_invoice_drafts d ON d.id=b.draft_id
        WHERE c.record_id=? ORDER BY c.draft_id DESC",[$recordId])->fetchAll();
    $related=array_filter($rows,static fn(array $row): bool=>trip_billing_service_group($row['service_key'])===$group);
    return array_map(static fn(array $row): array=>[
        'label'=>$row['onec_number'] ?: 'Черновик №'.$row['draft_id'],
        'url'=>app_url_path('/vitrine?'.http_build_query(['table'=>'vyvoz','tripView'=>TRIP_BILLING_VIEW,
            'billingClient'=>(int)$row['client_id'],'bill'=>(int)$row['draft_id']]))
    ],array_values(array_column($related,null,'draft_id')));
}
