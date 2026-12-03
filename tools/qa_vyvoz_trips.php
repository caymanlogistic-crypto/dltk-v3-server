<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';

const QA_VYVOZ_KEY='qa_vyvoz_trips_20261203_v1';
const QA_VYVOZ_MARKER='QAVYVOZ261203';
const QA_VYVOZ_DAYS=['2026-12-03','2026-12-04','2026-12-05'];
const QA_VYVOZ_TOTAL=24;
const QA_VYVOZ_DRIVER_NAMES=['Север','Юг','Восток'];
const QA_VYVOZ_CLIENT_ZONES=['Север','Юг','Запад','Восток'];

function qa_vyvoz_active_records(array $table): array {
    $counts=array_fill_keys(QA_VYVOZ_DAYS,0);
    $rows=wquery("SELECT archived,JSON_EXTRACT(values_json,'$.F') AS trip_date,
        JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.tripClipboardDay')) AS placement,
        JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.V')) AS note
        FROM records WHERE table_id=?",[$table['id']])->fetchAll();
    foreach ($rows as $record) {
        $day=workspace_trip_record_group($record);
        if (!$record['archived'] && isset($counts[$day])) $counts[$day]++;
        if (str_starts_with($record['note']??'',QA_VYVOZ_MARKER)) {
            throw new RuntimeException('Обнаружена метка пакета без его реестра. Проверьте прежний запуск.');
        }
    }
    return $counts;
}

function qa_vyvoz_cycle(array $values,int $index): mixed {
    return $values[$index%count($values)];
}

function qa_vyvoz_options(array $table): array {
    $links=vitrine_catalog_links($table);
    [$choices]=vitrine_catalog_options($table,$links);
    $sort=static function(array $values): array {
        $values=array_values(array_unique($values));
        sort($values,SORT_STRING);
        return $values;
    };
    $terminals=workspace_terminal_tariff_data($links['E']['id'],QA_VYVOZ_DAYS[0])['catalog'];
    $likely=['Белый раст (Д)','Электроугли (Д)','Купавна (Д)','Ворсино (Д)','Селятино (Д)'];
    $terminalNames=array_values(array_intersect($likely,$terminals['options'],$choices['E']));
    $types=array_values(array_intersect(['20','40'],$choices['I']??[]));
    $statuses=$sort(array_column(workspace_status_catalog($table)['statuses'],'name'));
    $corporate=static fn(string $name): bool=>preg_match('/\b(?:ООО|АО|ПАО|ЗАО|ОАО|LLC|LTD)\b/u',$name)===1;
    $fleets=[];
    foreach (workspace_trip_transport_carriers($links['S']['id']) as $carrier) {
        $fleet=workspace_trip_transport_options($carrier['value']);
        if (!$fleet['tractors'] || !$fleet['trailers'] || !preg_match('/\b(?:ООО|АО|ПАО|ЗАО|ОАО|LLC|LTD)\b/u',$carrier['name'])) continue;
        $fleets[$carrier['name']]=['id'=>(int)$carrier['id'],
            'tractors'=>$sort(array_keys($fleet['tractors'])),'trailers'=>$sort(array_keys($fleet['trailers']))];
    }
    ksort($fleets,SORT_STRING);
    $fleets=array_values(array_slice($fleets,0,5,true));
    $catalogFields=[];
    foreach (['M','T','U','U2','AA','AC','AE','AG'] as $field) {
        $options=$choices[$field]??[];
        if (in_array($field,['AA','AC','AE','AG'],true)) $options=array_filter($options,$corporate);
        $catalogFields[$field]=array_slice($sort($options),0,8);
    }
    if (count($terminalNames)<2 || count($types)<2 || count($statuses)<3 || !$fleets ||
        array_filter($catalogFields,static fn(array $options): bool=>!$options)) {
        throw new RuntimeException('Недостаточно активных вариантов в справочниках для полного набора.');
    }
    return compact('terminalNames','types','statuses','fleets','catalogFields','links');
}

function qa_vyvoz_container(int $index): string {
    $prefix='QAZU'.sprintf('%06d',261200+$index);
    for ($check=0;$check<10;$check++) {
        $container=vitrine_container_input($prefix.$check);
        if ($container!==null) return $container;
    }
    throw new RuntimeException('Не удалось создать номер КТК для пакета.');
}

function qa_vyvoz_fields(array $options,int $ordinal,string $day): array {
    $date=new DateTimeImmutable($day,new DateTimeZone('Europe/Moscow'));
    $slotStart=$ordinal%10===0 ? 22 : 6+$ordinal%13;
    $slotEnd=($slotStart+2)%24;
    $container=qa_vyvoz_container($ordinal);
    $client=qa_vyvoz_cycle(array_keys($options['clients']),$ordinal);
    $code=$date->format('dm').'-'.sprintf('%02d',$ordinal);
    $marker=QA_VYVOZ_MARKER.' '.$day.' #'.$ordinal;
    $fields=[
        'A'=>qa_vyvoz_cycle($options['statuses'],$ordinal),'B'=>$client,
        'C'=>$ordinal%11===0 ? 'Слот?' : sprintf('%02d%02d%s',$slotStart,$slotEnd,$date->format('dmy')),
        'D'=>'Релиз QA '.$code,'E'=>qa_vyvoz_cycle($options['terminalNames'],$ordinal),
        'F'=>$date->format('dmy'),'G'=>sprintf('%02d%02d',6+$ordinal%15,($ordinal*10)%60),
        'H'=>$container,'I'=>qa_vyvoz_cycle($options['types'],$ordinal),'J'=>(string)(18400+($ordinal*317)%12000),
        'K'=>qa_vyvoz_cycle($options['clients'][$client],$ordinal),
        'N'=>'Заявка QA '.$code,'V'=>$marker,'W'=>(string)(45+($ordinal*21)%560),
        'X'=>(string)(190000+$ordinal*650),'AH'=>(string)(480000+$ordinal*18000),
        'AI'=>(string)(11500+($ordinal*271)%10500),'AJ'=>(string)(12+($ordinal*3)%68),
        'AK'=>qa_vyvoz_cycle(['Паллеты, сухой груз','Упакованное оборудование','Сборный груз'],$ordinal),
        'AN'=>$date->modify('+12 days')->format('d.m.y'),'AO'=>'QA-ТН-'.$code,'AP'=>'QA-АГ-'.$code,
        'AQ'=>'QA-АП-'.$code,'AR'=>'Передача QA '.$code,'AS'=>'Синтетический рейс для проверки трёх видов',
        'AT'=>($ordinal%3).' ч','AU'=>$container,'AV'=>'QA бюджет '.$code,'AW'=>'QA заявка к счёту '.$code,
        'AZ'=>$ordinal%2===0 ? 'ВТТ' : 'ГТД','BM'=>(string)(1+$ordinal%3),'BN'=>'650,50',
        'BP'=>(string)(1+$ordinal%4),'BQ'=>'1250,25','BS'=>'2200,50','BT'=>'9500',
        'BW'=>'QA операции и взаиморасчёты '.$code,
    ];
    foreach ($options['catalogFields'] as $field=>$values) $fields[$field]=qa_vyvoz_cycle($values,$ordinal);
    return $fields;
}

function qa_vyvoz_paste(int $row,array $fields,string $baseHash,string $request,?string $day=null,array $revisions=[]): array {
    $cells=[];
    foreach ($fields as $column=>$value) {
        $cells[]=['row'=>$row,'column'=>$column,'value'=>$value,'revision'=>(int)($revisions[$column]['revision']??0),
            'baseHash'=>$baseHash]+($day!==null ? ['draftDaySlot'=>true] : []);
    }
    return vitrine_save_range(null,['action'=>'pasteRange','cells'=>$cells,'requestId'=>$request]+
        ($day===null ? [] : ['pasteDay'=>$day]));
}

function qa_vyvoz_record(array $table,int $number): array {
    $record=wquery('SELECT * FROM records WHERE table_id=? AND row_num=?',[$table['id'],$number])->fetch();
    if (!$record) throw new RuntimeException('Рейс из реестра не найден.');
    return $record;
}

function qa_vyvoz_services(int $number,string $day,int $ordinal,string $request): void {
    $date=new DateTimeImmutable($day);
    $state=workspace_trip_services_read($number,false);
    $dates=['BA'=>$date->modify('-'.(2+$ordinal%7).' days')->format('d.m.y'),
        'BB'=>$date->format('d.m.y'),'BD'=>$date->modify('+'.(3+$ordinal%9).' days')->format('d.m.y')];
    $preview=workspace_trip_services_preview(['row'=>$number,'dates'=>$dates]);
    $rates=(array)$preview['rates'];
    $items=[];
    $preferred=$ordinal%3===0 ? 'wagon' : 'train';
    $other=$preferred==='train' ? 'wagon' : 'train';
    $chargeCodes=[isset($rates[$preferred]) ? $preferred : $other,
        qa_vyvoz_cycle(['inspection-10-50','inspection-50-80','inspection-100'],$ordinal),
        ...array_slice(['crane','representative','kfk','documents','telegram','move-crane','parties','slot'],$ordinal%6,3)];
    $serviceCodes=array_column($state['items'],null,'code');
    foreach ($chargeCodes as $index=>$code) {
        if (!isset($serviceCodes[$code])) continue;
        $rate=$rates[$code]??null;
        $manual=$rate===null;
        $items[$code]=['base'=>$rate['amount']??(string)(1250+($index+1)*740+$ordinal*8),
            'factor'=>(string)($index===0 ? 1 : 1+($ordinal+$index)%2)];
        if ($manual) $items[$code]['manualRate']=true;
        else $items[$code]['quotedRate']=['from'=>$rate['from'],'discount'=>$rate['discount']??null];
    }
    $storage=[];
    $storageQuote=(array)$preview['storage'];
    if ($ordinal%5===0 && !empty($storageQuote['terminal'])) {
        $period=$ordinal%10===0 ? 'BC' : 'BE';
        $storage['terminal:'.$period]=[['days'=>2+$ordinal%5,'base'=>'3900,25','from'=>null]];
    }
    if ($ordinal%7===0 && !empty($storageQuote['client'])) {
        $period=$ordinal%14===0 ? 'BE' : 'BC';
        $storage['client:'.$period]=[['days'=>3,'base'=>'5200','from'=>null]];
    }
    $commission=$ordinal%6===0 && $state['commission']!==null ? [$chargeCodes[0]=>'1750,50'] : [];
    workspace_trip_services_save(['row'=>$number,'requestId'=>$request,'version'=>$state['version'],
        'items'=>$items,'dates'=>$dates,'storageEdits'=>$storage,'commissionEdits'=>$commission]);
}

function qa_vyvoz_apply(array $table,array $options,array $add): array {
    $run='qavz-'.bin2hex(random_bytes(5));
    $clientCatalog=$options['links']['B']['id'];
    $unloadCatalog=$options['links']['K']['id'];
    $drivers=$clients=$points=[];
    $options['clients']=[];
    foreach (QA_VYVOZ_CLIENT_ZONES as $index=>$zone) {
        $client='ООО Тестовый склад '.$zone.' '.QA_VYVOZ_MARKER;
        if (wquery('SELECT 1 FROM catalog_entries WHERE catalog_id=? AND normalized=?',
            [$clientCatalog,vitrine_catalog_key($client)])->fetchColumn()) {
            throw new RuntimeException('Клиент с меткой набора уже существует.');
        }
        $entry=workspace_catalog_save(['catalogId'=>$clientCatalog,'name'=>$client,'clientRequisites'=>
            ['F'=>(string)($index*2),'G'=>(string)$index,'H'=>(string)(1800+$index*650)]]);
        $clients[]=$entry+['name'=>$client,'catalogId'=>$clientCatalog];
        $address='Учебная площадка '.$zone.', склад '.($index+1).', ворота '.(2+$index);
        $point=workspace_unload_save_point($unloadCatalog,['B'=>$address],clientId:$entry['id']);
        $points[]=['id'=>$point['id'],'revision'=>$point['revision'],'name'=>$client,'catalogId'=>$unloadCatalog];
        $options['clients'][$client]=[$address];
    }
    $driverCatalog=$options['links']['P']['id'];
    foreach (QA_VYVOZ_DRIVER_NAMES as $given) {
        $surname='Тестовый-Вывоз';
        $name=$surname.' '.$given;
        if (wquery('SELECT 1 FROM catalog_entries WHERE catalog_id=? AND normalized=?',
            [$driverCatalog,vitrine_catalog_key($name)])->fetchColumn()) {
            throw new RuntimeException('Запись водителя с меткой набора уже существует.');
        }
        $entry=workspace_fleet_write('fleet-drivers',$driverCatalog,['A'=>$surname,'B'=>$given]);
        $drivers[]=['id'=>$entry['id'],'revision'=>$entry['revision'],'name'=>$name,'catalogId'=>$driverCatalog];
    }
    $journal=[];
    foreach (QA_VYVOZ_DAYS as $dayIndex=>$day) {
        for ($position=1;$position<=$add[$day];$position++) {
            $ordinal=$dayIndex*QA_VYVOZ_TOTAL+$position;
            $request=$run.'-'.$ordinal;
            $fields=qa_vyvoz_fields($options,$ordinal,$day);
            if (wquery("SELECT 1 FROM records WHERE table_id=? AND values_json->>'$.H'=? LIMIT 1",
                [$table['id'],$fields['H']])->fetchColumn()) throw new RuntimeException('Номер контейнера пакета уже занят.');
            $ranks=workspace_trip_row_order_ranks([$day],$table['id'])[$day]??[];
            $next=workspace_trip_slot_next($ranks)??1;
            $draft=-(int)(str_replace('-','',$day).str_pad((string)$next,$next<=10 ? 2 : 4,'0',STR_PAD_LEFT));
            $template=vitrine_data([$draft])['tripDraft']??null;
            if ($template===null) throw new RuntimeException('Не удалось открыть пустую строку даты.');
            $result=qa_vyvoz_paste($draft,array_diff_key($fields,['M'=>true]),$template['baseHash'],$request.'-row',$day);
            $number=((array)$result['createdRows'])[$draft]??null;
            if (!is_int($number)) throw new RuntimeException('Новая строка не создана.');
            $dropoff=vitrine_data([$number])['rows'][0];
            vitrine_table_cell(['row'=>$number,'column'=>'M','value'=>$fields['M'],'baseHash'=>$dropoff['baseHash'],
                'revision'=>(int)($dropoff['edits']['M']['revision']??0),'reset'=>false,'requestId'=>$request.'-dropoff',
                'dropoffDetails'=>['release'=>'QA релиз '.$ordinal,'booking'=>'QA букинг '.$ordinal,
                    'validUntil'=>$fields['AN']]]);
            $transport=workspace_trip_transport_read($number);
            $fleet=qa_vyvoz_cycle($options['fleets'],$ordinal);
            workspace_trip_transport_save(['row'=>$number,'requestId'=>$request.'-truck','baseHash'=>$transport['baseHash'],
                'vehicleRevision'=>$transport['vehicleRevision'],'carrierRevision'=>$transport['carrierRevision'],
                'carrierId'=>$fleet['id'],'tractor'=>qa_vyvoz_cycle($fleet['tractors'],$ordinal),
                'trailer'=>qa_vyvoz_cycle($fleet['trailers'],$ordinal),
                'driverId'=>qa_vyvoz_cycle($drivers,$ordinal)['id'],'driverRevision'=>$transport['driverRevision']]);
            qa_vyvoz_services($number,$day,$ordinal,$request.'-services');
            $row=vitrine_data([$number])['rows'][0];
            $expense=(string)(51000+$ordinal*710);
            $invoice='QA-'.sprintf('%03d',$ordinal);
            $clientTotal=workspace_trip_amount_minor($row['tripServicesClientTotal']??'');
            $terminalTotal=workspace_trip_amount_minor($row['values']['BL']??'');
            if ($clientTotal===null || $terminalTotal===null) throw new RuntimeException('Не рассчитан итог ТО на тестовом рейсе '.$ordinal.'.');
            qa_vyvoz_paste($number,['Y'=>$expense],$row['baseHash'],$request.'-expense',revisions:$row['edits']??[]);
            $invoices=[
                'transport'=>['client'=>['number'=>$invoice.'-К','amount'=>$fields['X']],
                    'provider'=>['number'=>$invoice.'-П','amount'=>$expense]],
                'terminal'=>['client'=>['number'=>$invoice.'-ТОК','amount'=>workspace_trip_amount_label($clientTotal)],
                    'provider'=>['number'=>$invoice.'-ТОП','amount'=>workspace_trip_amount_label($terminalTotal)]],
            ];
            foreach ($invoices as $group=>$sides) {
                $target=['row'=>$number,'group'=>$group];
                $state=workspace_trip_invoices_read($target);
                workspace_trip_invoices_save($target+['version'=>$state['version'],'sides'=>$sides,
                    'requestId'=>$request.'-invoice-'.$group]);
            }
            $record=qa_vyvoz_record($table,$number);
            $stored=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
            if (($stored['V']??null)!==$fields['V'] || workspace_trip_display_group($stored['F']??null,$stored['tripClipboardDay']??null)!==$day) {
                throw new RuntimeException('Созданный рейс не совпал с запланированной группой.');
            }
            $journal[]=['row'=>$number,'note'=>$fields['V'],'token'=>workspace_table_row_token($record)];
        }
    }
    $registry=['status'=>'applied','rows'=>$journal,'entries'=>[...$points,...$clients,...$drivers],'counts'=>$add,'run'=>$run];
    wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?)',[QA_VYVOZ_KEY,wjson($registry)]);
    return ['status'=>'applied','created'=>$add,'total'=>array_sum($add)];
}

function qa_vyvoz_revert(array $table,array $registry): array {
    $links=vitrine_catalog_links($table);
    $selection=$ownedRecords=[];
    foreach ($registry['rows'] as $entry) {
        $record=qa_vyvoz_record($table,$entry['row']);
        $data=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        if ($record['archived'] || ($data['V']??null)!==$entry['note'] ||
            !hash_equals($entry['token'],workspace_table_row_token($record))) {
            throw new RuntimeException('Один из тестовых рейсов изменён. Откат не выполнен.');
        }
        $selection[]=['row'=>$entry['row'],'rowToken'=>$entry['token']];
        $ownedRecords[]=(int)$record['id'];
    }
    $ownedRecordsSql=implode(',',array_fill(0,count($ownedRecords),'?'));
    foreach ($registry['entries'] as $entry) {
        $changed=wquery('SELECT 1 FROM catalog_entries WHERE id=? AND catalog_id=? AND name=? AND revision=? AND active=1',
            [$entry['id'],$entry['catalogId'],$entry['name'],$entry['revision']])->fetchColumn();
        if (!$changed) throw new RuntimeException('Одна из записей справочника изменена. Откат не выполнен.');
    }
    $request=bin2hex(random_bytes(16));
    $request=substr($request,0,8).'-'.substr($request,8,4).'-4'.substr($request,13,3).'-a'.substr($request,17,3).'-'.substr($request,20);
    workspace_delete_trip_rows(['rows'=>$selection,'requestId'=>$request,'reason'=>'Откат тестового пакета '.QA_VYVOZ_MARKER]);
    foreach ($registry['entries'] as $entry) {
        $outside=wquery("SELECT 1 FROM record_references WHERE entry_id=?
             AND record_id NOT IN ($ownedRecordsSql) LIMIT 1",[$entry['id'],...$ownedRecords])->fetchColumn();
        $fleetLink=$entry['catalogId']===$links['P']['id'] && wquery(
            'SELECT 1 FROM fleet_vehicle_profiles v JOIN catalog_entries e ON e.id=v.entry_id
             WHERE v.driver_id=? AND e.active=1 LIMIT 1',[$entry['id']])->fetchColumn();
        $newPoint=$entry['catalogId']===$links['B']['id'] && wquery(
            'SELECT 1 FROM unload_points p JOIN catalog_entries e ON e.id=p.entry_id
             WHERE p.client_id=? AND e.active=1 LIMIT 1',[$entry['id']])->fetchColumn();
        if ($outside || $fleetLink || $newPoint) {
            throw new RuntimeException('Тестовая запись справочника привязана вне набора. Откат не выполнен.');
        }
        // The archived fixture keeps its references so its original data can still be audited.
        $updated=wquery('UPDATE catalog_entries SET active=0,revision=revision+1
            WHERE id=? AND catalog_id=? AND name=? AND revision=? AND active=1',
            [$entry['id'],$entry['catalogId'],$entry['name'],$entry['revision']])->rowCount();
        if ($updated!==1) throw new RuntimeException('Справочная запись изменилась во время отката. Откат не выполнен.');
        $reference=['id'=>$entry['id'],'catalogId'=>$entry['catalogId'],'name'=>$entry['name']];
        workspace_audit(['category'=>'catalog','label'=>'Отзыв тестового пакета','action'=>'archive',
            'before'=>$reference+['active'=>true],'after'=>$reference+['active'=>false],'requestId'=>$request]);
        workspace_event('catalog.changed',$reference+['active'=>false,'revision'=>$entry['revision']+1]);
    }
    $registry['status']='reverted';
    wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($registry),QA_VYVOZ_KEY]);
    return ['status'=>'reverted','archived'=>count($selection)];
}

try {
    $args=getopt('',['dry-run','apply','revert','actor:','expect-app-url:','expect-mysql-uuid:']);
    $actions=array_intersect(['dry-run','apply','revert'],array_keys($args));
    if (count($actions)!==1 || !isset($args['actor'],$args['expect-app-url'],$args['expect-mysql-uuid'])) {
        throw new RuntimeException('Укажите --dry-run, --apply или --revert и точные --actor, --expect-app-url, --expect-mysql-uuid.');
    }
    $action=array_values($actions)[0];
    $db=workspace_db();
    $live=wquery('SELECT @@server_uuid AS uuid,DATABASE() AS db')->fetch();
    if ($live['uuid']!==$args['expect-mysql-uuid'] || $live['db']!==runtime_config()['DB_NAME'] ||
        rtrim(runtime_config()['APP_URL'],'/')!==rtrim($args['expect-app-url'],'/')) {
        throw new RuntimeException('Профиль и проверенная цель MySQL не совпали.');
    }
    $_GET=['table'=>'vyvoz','tripServiceColumns'=>'1','tripServiceSubtotals'=>'1','tripOperationColumns'=>'1','tripInvoiceColumns'=>'3'];
    $actor=workspace_user((int)wquery('SELECT id FROM users WHERE login=? AND active=1',[$args['actor']])->fetchColumn());
    if (!$actor || !empty($actor['access_paused'])) throw new RuntimeException('Выберите действующего суперадминистратора.');
    $_SESSION=['user_id'=>$actor['id'],'auth_version'=>$actor['auth_version']];
    if (!in_array('superadmin',workspace_current_role_codes(),true)) throw new RuntimeException('Требуется роль суперадминистратора.');
    $table=workspace_table();
    $operation=static function() use ($action,$table) {
        $registry=workspace_client_catalog_metadata(QA_VYVOZ_KEY);
        if ($registry) {
            if ($action==='revert' && $registry['status']==='applied') {
                return qa_vyvoz_revert($table,$registry);
            }
            return ['status'=>$registry['status'],'changed'=>0,'original_counts'=>$registry['counts']];
        }
        if ($action==='revert') return ['status'=>'not_applied','changed'=>0];
        $before=qa_vyvoz_active_records($table);
        if (max($before)>30) throw new RuntimeException('Одна из дат уже превышает лимит 30 рейсов.');
        $add=array_map(static fn(int $count): int=>max(0,QA_VYVOZ_TOTAL-$count),$before);
        $options=qa_vyvoz_options($table);
        if ($action==='dry-run' || !array_sum($add)) {
            return ['status'=>'dry-run','current'=>$before,'would_create'=>$add,
                'terminal_options'=>count($options['terminalNames']),'synthetic_clients'=>count(QA_VYVOZ_CLIENT_ZONES),
                'carrier_options'=>count($options['fleets'])];
        }
        return qa_vyvoz_apply($table,$options,$add);
    };
    if ($action==='dry-run') {
        $db->exec('START TRANSACTION READ ONLY');
        try { $result=$operation(); }
        finally { $db->exec('ROLLBACK'); }
    } else {
        $_SERVER['REQUEST_METHOD']='POST';
        // The package has its own rollback. Preserve the operator's ordinary undo/redo history.
        $_SERVER['DLTK_UNDO_REQUEST']=true;
        $result=workspace_transaction($operation);
    }
    echo wjson($result),PHP_EOL;
} catch (Throwable $error) {
    $safe=$error instanceof ApiError ? $error->publicMessage :
        (get_class($error)===RuntimeException::class ? $error->getMessage() : 'Операция завершилась ошибкой. Проверьте приватный журнал приложения.');
    fwrite(STDERR,$safe.PHP_EOL);
    exit(1);
}
