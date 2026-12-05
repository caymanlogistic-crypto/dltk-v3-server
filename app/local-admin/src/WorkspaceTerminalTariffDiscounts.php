<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripMargin.php';
require_once __DIR__.'/WorkspaceTerminalTariffDiscountRows.php';

function workspace_terminal_tariff_discount_key(array $row,string $mode,int $size): ?string {
    if (($row['section']??null)!=='Терминалы' || ($row['rates'][$size]??0)<=0) return null;
    $normalize=static fn(string $text): string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$text)));
    $service=$normalize($row['service']);
    if (!str_starts_with($service,'терминальная обработка ')) return null;
    $condition=$normalize($row['matrixCondition']??$row['condition']);
    return hash('sha256',wjson([$service,$condition,$normalize($row['unit']),$mode,$size]));
}

function workspace_terminal_tariff_discount_history(int $catalogId): array {
    return array_column(workspace_terminal_tariff_meta('terminal_tariff_discounts_'.$catalogId.'_'),'cells','terminalId');
}

function workspace_terminal_tariff_discount_at(array $versions,string $date): ?int {
    $latest='';
    $discount=null;
    foreach ($versions as $from=>$value) {
        if ($from<=$date && $from>$latest) {
            $latest=$from;
            $discount=$value;
        }
    }
    return $discount;
}

function workspace_terminal_tariff_discount_amount(float $rate,int $discount): float {
    return intdiv((int)round($rate*100)*(10000-$discount)+5000,10000)/100;
}

function workspace_terminal_tariff_discount_cell(array $row,int $terminal,string $mode,int $size,array $history,string $date): ?array {
    $key=workspace_terminal_tariff_discount_key($row,$mode,$size);
    if ($key===null) return null;
    $discount=workspace_terminal_tariff_discount_at($history[$terminal][$key]??[],$date);
    return compact('key','discount');
}

function workspace_terminal_tariff_discount_quote(array $row,int $terminal,int $size,array $history,string $date): ?array {
    if (!isset($history[$terminal])) return null;
    $cell=workspace_terminal_tariff_discount_cell($row,$terminal,$row['mode'],$size,$history,$date);
    if (!isset($cell['discount'])) return null;
    $base=(float)$row['rates'][$size];
    $percent=$cell['discount'];
    $minor=(int)round(workspace_terminal_tariff_discount_amount($base,$percent)*100);
    return ['minor'=>$minor,'discount'=>['key'=>$cell['key'],'percent'=>$percent,'baseMinor'=>(int)round($base*100)]];
}

function workspace_terminal_tariff_discount_rates(array $item): array {
    $rates=[];
    foreach ($item['rows']??[] as $row) {
        foreach (TERMINAL_TARIFF_SIZES as $size) {
            $key=workspace_terminal_tariff_discount_key($row,$row['mode'],$size);
            if ($key===null) continue;
            $mode=$row['mode'];
            if ($mode==='Общий' && preg_match('/в режиме (ГТД|ВТТ)/iu',$row['service'],$matches)) $mode=mb_strtoupper($matches[1]);
            $service=match (true) {
                mb_stripos($row['service'],'повагон')!==false=>'Повагонная отправка',
                mb_stripos($row['service'],'контейнерного поезда')!==false=>'Контейнерный поезд',
                default=>$row['service'],
            };
            $rates[$key]=['value'=>$key,'service'=>$service,'size'=>$size,'mode'=>$mode,
                'base'=>$row['rates'][$size]];
        }
    }
    return $rates;
}

function workspace_terminal_tariff_discount_summaries(int $catalogId,array $data,string $date): array {
    $history=workspace_terminal_tariff_discount_history($catalogId);
    $summaries=[];
    foreach (array_intersect_key($history,$data['catalog']['owners']) as $terminal=>$cells) {
        $groups=[];
        foreach (workspace_terminal_tariff_discount_rates($data['terminals'][$terminal]??[]) as $key=>$rate) {
            $discount=workspace_terminal_tariff_discount_at($cells[$key]??[],$date);
            if ($discount===null) continue;
            $group=wjson([$rate['service'],$rate['mode'],$discount]);
            $groups[$group]??=['service'=>$rate['service'],'mode'=>$rate['mode'],'discount'=>$discount,'sizes'=>[]];
            $groups[$group]['sizes'][]=$rate['size'];
        }
        $lines=[];
        foreach ($groups as $group) {
            sort($group['sizes'],SORT_NUMERIC);
            $lines[]=$group['service'].($group['mode']==='Общий' ? '' : ' · '.$group['mode'])
                .' · '.implode('/',$group['sizes']).'ф — '.workspace_terminal_tariff_amount($group['discount']/100).'%';
        }
        if ($lines) $summaries[$terminal]=implode("\n",$lines);
    }
    return $summaries;
}

function workspace_terminal_tariff_discount_directory(int $catalogId,bool $archive=false): array {
    workspace_role_matrix_require('terminal.discounts');
    workspace_require('catalog',(string)$catalogId,'view');
    $canEdit=!$archive && workspace_role_matrix_can('discounts.edit') && workspace_can('catalog',(string)$catalogId,'edit');
    $today=workspace_terminal_tariff_today();
    $source=workspace_terminal_tariff_source($catalogId);
    $catalog=$source['catalog'];
    $data=workspace_terminal_tariff_data($catalogId,$today,null,$source);
    $options=[];
    foreach ($catalog['options'] as $terminal=>$label) {
        $rates=workspace_terminal_tariff_discount_rates($data['terminals'][$terminal]??[]);
        if ($rates) $options[$terminal]=['label'=>$label,'rates'=>array_values($rates)];
    }

    $rows=$historical=[];
    $records=workspace_terminal_tariff_meta('terminal_tariff_discounts_'.$catalogId.'_');
    foreach ($records as $record) {
        $terminal=(int)$record['terminalId'];
        $label=$catalog['labels'][$terminal]??null;
        if ($label===null) continue;
        $current=workspace_terminal_tariff_discount_rates($data['terminals'][$terminal]??[]);
        foreach ($record['cells'] as $key=>$versions) {
            krsort($versions,SORT_STRING);
            $past=false;
            foreach ($versions as $date=>$discount) {
                if ($past===$archive && $discount!==null) {
                    $viewDate=$today;
                    $rate=$current[$key]??null;
                    if ($rate===null) {
                        $viewDate=$date;
                        $earlier=$historical[$date]??=workspace_terminal_tariff_data($catalogId,$date,null,$source)['terminals'];
                        $rate=workspace_terminal_tariff_discount_rates($earlier[$terminal]??[])[$key]??null;
                    }
                    $description=$rate??$record['rates'][$key]??[];
                    $plan=$canEdit ? workspace_terminal_tariff_discount_row_plan($versions,$date,$today) : null;
                    $rows[]=['id'=>workspace_terminal_tariff_discount_row_number($terminal,$key,$date),
                        'key'=>$key,'terminal'=>$terminal,'label'=>$label,'date'=>$date,'discount'=>$discount,
                        'service'=>$description['service']??'Терминальная обработка',
                        'size'=>$description['size']??null,'mode'=>$description['mode']??null,
                        'stop'=>$plan ? ['terminal'=>$terminal,'cell'=>$key,'date'=>$date,'action'=>$plan['action'],
                            'token'=>workspace_terminal_tariff_discount_row_token($catalogId,$terminal,$key,$date,$versions,$plan)] : null,
                        'edit'=>$canEdit && isset($catalog['options'][$terminal]) && $rate!==null
                            ? $rate+['terminal'=>$terminal,'terminalLabel'=>$label,'date'=>$date,
                                'viewDate'=>$viewDate,'discount'=>$discount] : null];
                }
                if ($date<=$today) {
                    if (!$archive) break;
                    $past=true;
                }
            }
        }
    }
    usort($rows,static fn(array $a,array $b): int=>strnatcasecmp($a['label'],$b['label']) ?: ($b['date']<=>$a['date']));
    return compact('catalogId','today','canEdit','options','rows');
}

function workspace_terminal_tariff_discount_grid_model(): array {
    $terminal=workspace_catalog_directory_model();
    if ($terminal['catalogKind']!=='terminals-main') {
        throw new ApiError('not_found','Справочник скидок не найден.',404);
    }
    $columns=[];
    foreach (['A'=>'Терминал','B'=>'Обработка','C'=>'Режим','D'=>'Размер','E'=>'Скидка','F'=>'Действует с'] as $letter=>$label) {
        $columns[]=['letter'=>$letter,'label'=>$label,'readOnly'=>'Скидка редактируется через столбец «Скидка».'];
    }
    return ['id'=>0,'catalogId'=>$terminal['catalogId'],'directoryKey'=>'terminal-discounts-'.$terminal['catalogId'],
        'catalogKind'=>'terminal-discounts','slug'=>'catalog-terminal-discounts-'.$terminal['catalogId'],
        'title'=>'Скидки терминалов','columns'=>$columns];
}

function workspace_terminal_tariff_discount_grid_data(?array $requestedRows,bool $complete,bool $ignoreToolbar): array {
    $model=workspace_terminal_tariff_discount_grid_model();
    $archive=($_GET['archive']??null)==='1';
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $directory=workspace_terminal_tariff_discount_directory($model['catalogId'],$archive);
    $allowed=$requestedRows===null ? null : array_fill_keys($requestedRows,true);
    $rows=$rowIds=[];
    $entries=$archive ? $directory['rows'] : workspace_directory_order_entries($directory['rows'],$model['directoryKey']);
    foreach ($entries as $entry) {
        $values=[
            'A'=>$entry['label'],'B'=>$entry['service'],'C'=>$entry['mode']??'—',
            'D'=>$entry['size']===null ? '—' : $entry['size'].'ф',
            'E'=>workspace_terminal_tariff_amount($entry['discount']/100).'%',
            'F'=>(new DateTimeImmutable($entry['date']))->format('d.m.Y'),
        ];
        if ($search!=='' && mb_stripos(implode(' ',$values),$search)===false) continue;
        // Grid transport uses numeric IDs. Writes use the full rate key from discountEdit.
        $id=$entry['id'];
        $rowIds[]=$id;
        if (!$complete && ($allowed===null ? count($rows)>=100 : !isset($allowed[$id]))) continue;
        $rows[]=['rowIndex'=>$id,'rowLabel'=>count($rowIds),'values'=>$values,'discountEdit'=>$entry['edit'],
            'discountStop'=>$entry['stop'],'rowActions'=>$entry['edit']!==null || $entry['stop']!==null,'archived'=>$archive,
            'singleLine'=>array_fill_keys(array_keys($values),true)];
    }
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>$rows,'rowIds'=>$rowIds,'palette'=>workspace_palette(),
        'terminalDiscountDirectory'=>$directory,'catalogGrid'=>['id'=>$model['catalogId'],'archive'=>$archive,
            'search'=>$search,'canEdit'=>false,'canAdd'=>$directory['canEdit'] && $directory['options']!==[],
            'canReorder'=>$directory['canEdit'],'orderKey'=>$model['directoryKey'],
            'draftRowCount'=>3,'draftFields'=>[]]];
}

function workspace_terminal_tariff_discount_preview(array $plan,array $history,string $date,array $labels): array {
    $preview=[];
    foreach (array_intersect_key($plan,$history) as $terminal=>$item) {
        foreach ($item['rows'] as $row) {
            foreach (TERMINAL_TARIFF_SIZES as $size) {
                $cell=workspace_terminal_tariff_discount_cell($row,$terminal,$row['mode'],$size,$history,$date);
                if (!isset($cell['discount'])) continue;
                $rate=$row['rates'][$size];
                $discount=$cell['discount'];
                $preview[]=['label'=>$labels[$terminal].' · '.$row['service'].' · '.$size.'ф'
                    .($row['mode']==='Общий' ? '' : ' · '.$row['mode']),
                    'base'=>workspace_terminal_tariff_amount($rate),
                    'payment'=>workspace_terminal_tariff_amount(workspace_terminal_tariff_discount_amount($rate,$discount)),
                    'discount'=>workspace_terminal_tariff_amount($discount/100)];
            }
        }
    }
    return $preview;
}

function workspace_terminal_tariff_discount_endpoint(): never {
    if ($_SERVER['REQUEST_METHOD']!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
    workspace_role_matrix_require('terminal.discounts');
    workspace_role_matrix_require('discounts.edit');
    $body=wbody();
    $catalogId=filter_var($body['catalogId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $terminal=filter_var($body['terminal']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$catalogId || !$terminal || wquery('SELECT kind FROM catalogs WHERE id=?',[$catalogId])->fetchColumn()!=='terminals-main') {
        throw new ApiError('not_found','Терминал не найден.',404);
    }
    workspace_require('catalog',(string)$catalogId,'edit');
    $date=workspace_terminal_tariff_date($body['date']??null);
    $viewDate=workspace_terminal_tariff_date($body['viewDate']??null);
    $cellKey=$body['cell']??null;
    $input=$body['discount']??null;
    if (!$date || !$viewDate) throw new ApiError('invalid_date','Введите действительную дату начала действия.');
    if (!is_string($input) || ($input!=='' && !preg_match('/^\d{1,3}(?:[.,]\d{1,2})?$/D',$input))) {
        throw new ApiError('invalid_discount','Укажите скидку от 0 до 100% с точностью до двух знаков.');
    }
    $discount=$input==='' ? null : workspace_trip_amount_minor($input);
    if ($discount!==null && $discount>10000) throw new ApiError('invalid_discount','Укажите скидку от 0 до 100%.');
    if ($discount===0) $discount=null;
    if (!is_string($cellKey) || !preg_match('/^[0-9a-f]{64}$/D',$cellKey)) {
        throw new ApiError('invalid_service','Выберите ставку терминальной обработки.');
    }
    $data=workspace_terminal_tariff_data($catalogId,$viewDate);
    $rate=isset($data['catalog']['options'][$terminal])
        ? (workspace_terminal_tariff_discount_rates($data['terminals'][$terminal]??[])[$cellKey]??null) : null;
    if ($rate===null) throw new ApiError('invalid_service','Выберите ставку терминальной обработки.');

    workspace_transaction(static function() use ($catalogId,$terminal,$cellKey,$date,$discount,$rate): void {
        $key='terminal_tariff_discounts_'.$catalogId.'_'.$terminal;
        wquery('SELECT id FROM catalogs WHERE id=? FOR UPDATE',[$catalogId]);
        $saved=workspace_client_catalog_metadata($key);
        $versions=$saved['cells'][$cellKey]??[];
        $previous=workspace_terminal_tariff_discount_at($versions,$date);
        if ($previous===$discount) return;
        $saved['terminalId']=$terminal;
        $saved['cells'][$cellKey][$date]=$discount;
        $saved['rates'][$cellKey]=array_intersect_key($rate,array_flip(['service','size','mode']));
        wquery('INSERT INTO workspace_meta VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$key,wjson($saved)]);
        workspace_audit(['category'=>'management','label'=>'Скидка на терминальную обработку',
            'before'=>['discount'=>$previous===null ? null : $previous/100],
            'after'=>['_historyCatalogId'=>$catalogId,'terminalId'=>$terminal,'service'=>$rate['service'].' · '.$rate['size'].'ф · '.$rate['mode'],
                'from'=>$date,'discount'=>$discount===null ? null : $discount/100]]);
        workspace_event('terminal-tariffs.changed',['catalogId'=>$catalogId,'terminals'=>[$terminal],'from'=>$date]);
    });
    json_response(['date'=>$date]);
}
