<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecReceivables.php';
require_once __DIR__.'/WorkspaceTripMargin.php';

const ONEC_DATA_INITIAL_ROWS=50;

function onec_data_title(): string {
    return onec_data_schema_prefix()!=='' ? INTEGRATION_ONEC_LIVE_TITLE : 'Данные 1С';
}

function onec_pages_route(string $path): void {
    if ($path==='/api/system/crone') crone_api($_SERVER['REQUEST_METHOD']??'');
    if ($path==='/api/system/onec-receivables') onec_receivables_api($_SERVER['REQUEST_METHOD']??'');
    crone_require_admin();
    if ($path==='/onec-data' && onec_data_tab($_GET)===ONEC_RECEIVABLES_TAB && array_key_exists('date',$_GET)) {
        onec_receivables_date($_GET['date']);
    }
    require_once __DIR__.'/Vitrine.php';
    render_vitrine(onecView:$path==='/system/crone' ? 'crone' : 'onec-data');
}

function onec_data_tab(array $query): string {
    $tab=$query['tab']??null;
    return is_string($tab) && (isset(ONEC_DATA_TABS[$tab]) || $tab===ONEC_RECEIVABLES_TAB) ? $tab : 'clients';
}

function onec_data_path(string $tab,array $extra=[]): string {
    $query=['tab'=>$tab]+$extra;
    if (($_GET['layoutScope']??null)==='system') $query['layoutScope']='system';
    return '/onec-data?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
}

function onec_data_field_label(string $field): string {
    $standard=[
        'Code'=>'Код','Description'=>'Наименование','Date'=>'Дата','Number'=>'Номер','Presentation'=>'Представление',
        'Ref_Key'=>'Ссылка на запись 1С','DataVersion'=>'Версия записи','DeletionMark'=>'Пометка удаления',
        'IsFolder'=>'Это группа','Posted'=>'Проведён','Predefined'=>'Предопределён',
        'PredefinedDataName'=>'Имя предопределённой записи','LineNumber'=>'Номер строки',
        'Parent'=>'Родительская группа','Owner'=>'Владелец','Recorder'=>'Регистратор','Period'=>'Период','Active'=>'Активен',
        'Дата'=>'Дата выписки','СуммаДокумента'=>'Сумма документа','ИНН'=>'ИНН','КПП'=>'КПП',
        'INN'=>'ИНН','KPP'=>'КПП','odata.type'=>'Тип записи 1С','odata.etag'=>'Метка версии записи',
    ];
    if (isset($standard[$field])) return $standard[$field];
    foreach (['_Key'=>' (ссылка 1С)','_Type'=>' (тип значения)'] as $suffix=>$label) {
        if (str_ends_with($field,$suffix)) return onec_data_field_label(substr($field,0,-strlen($suffix))).$label;
    }
    $spaced=preg_replace('/(?<=[\p{Ll}\d])(?=\p{Lu})|(?<=\p{Lu})(?=\p{Lu}\p{Ll})/u',' ',str_replace('_',' ',$field))??$field;
    $words=preg_split('/\s+/u',trim($spaced),-1,PREG_SPLIT_NO_EMPTY) ?: [$field];
    foreach ($words as $index=>&$word) {
        if ($index>0 && $word!==mb_strtoupper($word)) $word=mb_strtolower($word);
    }
    unset($word);
    $label=implode(' ',$words);
    return preg_match('/\p{Cyrillic}/u',$label) ? $label : 'Поле 1С «'.$label.'»';
}

function onec_data_grid_fields(array $resources,?string $lineResource,string $prefix): array {
    if ($lineResource!==null) $resources[]=$lineResource;
    $placeholders=implode(',',array_fill(0,count($resources),'?'));
    return wquery("SELECT field_key, IF(resource=?,'invoice-line','record') AS field_source
        FROM {$prefix}onec_data_fields WHERE resource IN ($placeholders)
        GROUP BY field_key,field_source ORDER BY MIN(id)",[$lineResource,...$resources])->fetchAll();
}

function onec_data_line_resource(string $tab): ?string {
    return in_array($tab,['incoming','outgoing'],true) ? $tab.'Lines' : null;
}

function onec_data_grid_model(string $tab): array {
    crone_require_admin();
    if ($tab===ONEC_RECEIVABLES_TAB) return onec_receivables_grid_model();
    [, $resources]=ONEC_DATA_TABS[$tab];
    $columns=[];
    $add=static function (string $field,string $label,string $source='record') use (&$columns): void {
        $columns[]=['letter'=>column_letter(count($columns)+1),'label'=>$label,'onecField'=>$field,'onecSource'=>$source,
            'alignRight'=>(bool)preg_match('/Сумм|Цена|Количество|Курс/u',$label),
            'filter'=>false,'readOnly'=>'Данные 1С доступны для просмотра.'];
    };
    if ($tab==='bank') $add('resource','Вид операции','record-type');

    $primary=match ($tab) {
        'clients'=>['Code','Description','ИНН','КПП'],
        'products'=>['Code','Description','IsFolder','DeletionMark'],
        default=>['Date','Number','СуммаДокумента'],
    };
    foreach ($primary as $field) $add($field,onec_data_field_label($field));
    if (onec_sync_date_field($resources[0])!==null) $add('party_name','Контрагент','resolved-name');
    foreach (onec_data_grid_fields($resources,onec_data_line_resource($tab),onec_data_schema_prefix()) as $entry) {
        $field=$entry['field_key'];
        $source=$entry['field_source'];
        if ($source==='record' && in_array($field,$primary,true)) continue;
        $label=onec_data_field_label($field);
        $add($field,$source==='invoice-line' ? 'Товары · '.$label : $label,$source);
    }

    $key='onec-data-'.$tab;
    return ['id'=>0,'directoryKey'=>$key,'slug'=>'catalog-'.$key,'title'=>onec_data_title(),'columns'=>$columns];
}

function onec_data_value(mixed $value,string $field): string {
    if (is_bool($value)) return $value ? 'Да' : 'Нет';
    if ($value===null) return '';
    if (is_array($value)) {
        $parts=[];
        $list=array_is_list($value);
        foreach ($value as $key=>$part) {
            $text=onec_data_value($part,(string)$key);
            if ($text!=='') $parts[]=$list ? $text : onec_data_field_label((string)$key).' — '.$text;
        }
        return implode(' · ',$parts);
    }
    if (in_array($field,['Date','Дата'],true) && is_string($value)
        && preg_match('/^(\d{4})-(\d\d)-(\d\d)T(\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)?)$/D',$value,$date)) {
        return $date[3].'.'.$date[2].'.'.$date[1].' '.$date[4];
    }
    if (in_array($field,['СуммаДокумента','Сумма'],true) && ($minor=workspace_trip_amount_minor($value))!==null) {
        return workspace_trip_amount_label($minor);
    }
    return (string)$value;
}

function onec_data_lines(?string $resource,array $records,string $prefix=''): array {
    if ($resource===null || !$records) return [];
    $refs=array_values(array_unique(array_filter(array_column($records,'ref_key'))));
    if (!$refs) return [];
    $placeholders=implode(',',array_fill(0,count($refs),'?'));
    $lines=[];
    foreach (wquery("SELECT ref_key,payload FROM {$prefix}onec_data_records WHERE resource=? AND source_present=1 AND ref_key IN ($placeholders)
        ORDER BY ref_key, CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.LineNumber')) AS UNSIGNED),record_key",
        [$resource,...$refs]) as $row) {
        $lines[$row['ref_key']][]=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
    }
    return $lines;
}

function onec_data_line_values(array $lines,string $field,array $labels=[]): string {
    $parts=[];
    foreach ($lines as $index=>$line) {
        $value=onec_data_reference_value($line,$field,$labels);
        if ($value==='') continue;
        $parts[]=count($lines)>1 && $field!=='LineNumber' ? '№'.($line['LineNumber']??($index+1)).' — '.$value : $value;
    }
    return implode(' · ',$parts);
}

function onec_data_party_reference(array $payload): ?string {
    foreach (['Контрагент_Key','Контрагент'] as $field) {
        if ($field==='Контрагент' && ($payload['Контрагент_Type']??null)!=='StandardODATA.Catalog_Контрагенты') continue;
        $ref=onec_data_guid($payload[$field]??null);
        if ($ref!==null) return $ref;
    }
    return null;
}

function onec_data_party_name(array $payload,array $labels): string {
    $ref=onec_data_party_reference($payload);
    $name=$ref===null ? '' : ($labels['counterparties'][$ref]??'');
    if ($name!=='') return $name;

    $details=$payload['РеквизитыКонтрагента']??null;
    if (!is_array($details)) return '';
    $names=[];
    foreach ($details as $entry) {
        if (!is_array($entry)) continue;
        $field=$entry['Реквизит']??null;
        $text=$entry['Значение']??null;
        if (in_array($field,['Наименование','НаименованиеРасширен'],true) && is_string($text) && trim($text)!=='') {
            $names[$field][trim($text)]=true;
        }
    }
    $candidates=array_keys($names['Наименование']??$names['НаименованиеРасширен']??[]);
    return count($candidates)===1 ? (string)$candidates[0] : '';
}

function onec_data_catalog_labels(array $refs,string $prefix=''): array {
    $labels=[];
    foreach ($refs as $resource=>$ids) {
        $active=$resource==='counterparties' ? '' : ' AND source_present=1';
        foreach (array_chunk(array_keys($ids),500) as $keys) {
            $placeholders=implode(',',array_fill(0,count($keys),'?'));
            foreach (wquery("SELECT ref_key,payload FROM {$prefix}onec_data_records WHERE resource=? AND ref_key IN ($placeholders)$active",
                [$resource,...$keys]) as $record) {
                $payload=json_decode($record['payload'],true,64,JSON_THROW_ON_ERROR);
                $number=$resource==='bankAccounts' ? ($payload['НомерСчета']??null) : null;
                $name=is_string($number) && trim($number)!=='' ? $number : ($payload['Description']??null);
                $labels[$resource][$record['ref_key']]=is_string($name) ? trim($name) : '';
            }
        }
    }
    return $labels;
}

function onec_data_reference_value(array $payload,string $field,array $labels): string {
    $value=$payload[$field]??null;
    $catalog=onec_data_catalog_for_field($field,$payload);
    $raw=onec_data_value($value,$field);
    $ref=onec_data_guid($value);
    $name=$catalog===null || $ref===null ? '' : ($labels[$catalog][$ref]??'');
    return $name!=='' && $name!==$raw ? $name.' · '.$raw : $raw;
}

function onec_data_cell_value(array $column,array $record,array $payload,array $lines,array $labels=[]): string {
    $field=$column['onecField'];
    return match ($column['onecSource']) {
        'record-type'=>INTEGRATION_ONEC_RESOURCES[$record['resource']][1],
        'resolved-name'=>onec_data_party_name($payload,$labels),
        'invoice-line'=>onec_data_line_values($lines,$field,$labels),
        default=>onec_data_reference_value($payload,$field,$labels),
    };
}

function onec_data_grid_data(array $query,?array $requestedRows,bool $complete=false): array {
    $tab=onec_data_tab($query);
    if ($tab===ONEC_RECEIVABLES_TAB) {
        crone_require_admin();
        return onec_receivables_grid_data($query,$requestedRows,$complete);
    }
    [, $resources]=ONEC_DATA_TABS[$tab];
    $model=onec_data_grid_model($tab);
    $prefix=onec_data_schema_prefix();
    $placeholders=implode(',',array_fill(0,count($resources),'?'));
    $documents=onec_sync_date_field($resources[0])!==null;
    $order=$documents ? 'record_date DESC,resource,record_key' : 'record_key';
    $start=$documents ? wquery("SELECT document_start FROM {$prefix}onec_sync_scope WHERE id=1")->fetchColumn() : false;
    $dateCondition=$start===false ? '' : ' AND record_date>=?';
    $bindings=$start===false ? $resources : [...$resources,$start.'T00:00:00'];
    $rowIds=array_map('intval',wquery("SELECT record_id FROM {$prefix}onec_data_records WHERE resource IN ($placeholders) AND source_present=1
        $dateCondition ORDER BY $order",$bindings)->fetchAll(PDO::FETCH_COLUMN));
    $positions=array_flip($rowIds);
    $visibleIds=$requestedRows===null ? array_slice($rowIds,0,ONEC_DATA_INITIAL_ROWS) :
        array_values(array_filter($requestedRows,static fn(int $id): bool=>isset($positions[$id])));
    $rows=[];
    if ($visibleIds) {
        $idPlaceholders=implode(',',array_fill(0,count($visibleIds),'?'));
        $records=wquery("SELECT record_id,resource,ref_key,payload FROM {$prefix}onec_data_records
            WHERE resource IN ($placeholders) AND source_present=1 AND record_id IN ($idPlaceholders)",
            [...$resources,...$visibleIds])->fetchAll();
        $lines=onec_data_lines(onec_data_line_resource($tab),$records,$prefix);
        $payloads=[];
        $refs=[];
        foreach ($records as $record) {
            $payload=json_decode($record['payload'],true,64,JSON_THROW_ON_ERROR);
            if ($record['resource']==='statements') $payload['Date']=$payload['Дата']??null;
            if (in_array($record['resource'],['receipts','debits'],true)
                && onec_data_guid($payload['БанковскийСчет_Key']??null)===null) {
                $payload['БанковскийСчет_Key']=$payload['СчетОрганизации_Key']??null;
            }
            $payloads[$record['record_id']]=$payload;
            $ref=onec_data_party_reference($payload);
            if ($documents && $ref!==null) $refs['counterparties'][$ref]=true;
            foreach ([$payload,...($lines[$record['ref_key']??'']??[])] as $item) {
                foreach (onec_data_related_refs($item) as $catalog=>$ids) {
                    foreach ($ids as $ref) $refs[$catalog][$ref]=true;
                }
            }
        }
        $labels=onec_data_catalog_labels($refs,$prefix);
        foreach ($records as $record) {
            $id=$record['record_id'];
            $payload=$payloads[$id];
            $values=[];
            $recordLines=$lines[$record['ref_key']??'']??[];
            foreach ($model['columns'] as $column) {
                $values[$column['letter']]=onec_data_cell_value($column,$record,$payload,$recordLines,$labels);
            }
            $rows[$id]=['rowIndex'=>$id,'rowLabel'=>$positions[$id]+1,'values'=>$values];
        }
    }
    $orderedRows=[];
    foreach ($visibleIds as $id) {
        if (isset($rows[$id])) $orderedRows[]=$rows[$id];
    }
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>$orderedRows,'rowIds'=>$rowIds,'palette'=>[],
        'onecTab'=>$tab,'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>'']];
}
