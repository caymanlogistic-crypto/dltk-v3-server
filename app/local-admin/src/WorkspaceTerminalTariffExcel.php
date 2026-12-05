<?php
declare(strict_types=1);

require_once __DIR__.'/DirectoryXlsx.php';
require_once __DIR__.'/WorkspaceTerminalTariffs.php';
require_once __DIR__.'/WorkspaceTerminalTariffMatrixExcel.php';
require_once __DIR__.'/WorkspaceTerminalTariffArchiveExcel.php';

const TERMINAL_TARIFF_EXCEL_MAX_COLUMNS = 256;
const TERMINAL_TARIFF_EXCEL_COLUMNS = ['ID терминала','Терминал','Тип тарифа','Раздел','Услуга','Условия','Ед.','Режим',
    '20 футов','40 футов','45 футов'];

function workspace_terminal_tariff_excel_amount(string $value,string $address): ?float {
    if (in_array($value,['—','–','-'],true)) return null;
    $number=str_replace(["\u{00A0}","\u{202F}",' ',','],['','','','.'],$value);
    if ($number!=='' && is_numeric($number)) {
        $amount=(float)$number;
        $rounded=round($amount,2);
        if ($rounded>0 && $rounded<=999_999_999.99 && abs($amount-$rounded)<0.0000001) return $rounded;
    }
    directory_xlsx_error('Ячейка '.$address.'. Укажите положительную сумму или прочерк.');
}

function workspace_terminal_tariff_excel_plan(array $sheet,array $catalog,int $selected): array {
    $header=array_combine(range(1,count(TERMINAL_TARIFF_EXCEL_COLUMNS)),TERMINAL_TARIFF_EXCEL_COLUMNS);
    $actual=array_map('trim',$sheet[1]??[]);
    ksort($actual);
    if ($actual!==$header) directory_xlsx_error('Используйте скачанный шаблон тарифов.');
    unset($sheet[1]);
    $plan=$seen=[];
    foreach ($sheet as $number=>$cells) {
        $cells=array_map('trim',$cells);
        if (array_filter($cells,static fn($v,$col): bool=>$col>11 && $v!=='',ARRAY_FILTER_USE_BOTH)) {
            directory_xlsx_error('Строка '.$number.'. Есть значения за пределами шаблона.');
        }
        [$terminalId,$name,$scheme,$section,$service,$condition,$unit,$mode,$size20,$size40,$size45]=
            array_map(static fn(int $column): string=>$cells[$column]??'',range(1,11));
        $terminal=(int)($catalog['ids'][$terminalId]??0);
        if (!$terminal || !isset($catalog['options'][$terminal]) || ($selected && $terminal!==$selected)) {
            directory_xlsx_error('Строка '.$number.'. Терминал недоступен для этой загрузки.');
        }
        $nameKey=mb_strtolower(preg_replace('/\s+/u',' ',$name));
        if (($catalog['ids'][$catalog['names'][$nameKey]??0]??0)!==$terminal) {
            directory_xlsx_error('Строка '.$number.'. Название терминала не соответствует его ID.');
        }
        if ($service==='' && $section==='' && $condition==='' && $unit===''
            && !array_diff([$size20,$size40,$size45],['—','–','-',''])) continue;
        if ($service==='' || mb_strlen($service)>400 || mb_strlen($section)>120 || mb_strlen($unit)>40 || mb_strlen($condition)>2048) {
            directory_xlsx_error('Строка '.$number.'. Проверьте название услуги, раздел, условия и единицу.');
        }
        if (!in_array($scheme,TERMINAL_TARIFF_SCHEMES,true) || !in_array($mode,TERMINAL_TARIFF_MODES,true)
            || ($scheme==='Единый')!==($mode==='Общий')) {
            directory_xlsx_error('Строка '.$number.'. Для единого тарифа укажите «Общий», для раздельного — «ВТТ» или «ГТД».');
        }
        $plan[$terminal]??=['scheme'=>$scheme,'rows'=>[]];
        if ($plan[$terminal]['scheme']!==$scheme) directory_xlsx_error('Строка '.$number.'. Для терминала нужен один тип тарифа.');
        $rates=[];
        foreach ([20=>[$size20,'I'],40=>[$size40,'J'],45=>[$size45,'K']] as $size=>[$value,$letter]) {
            $rates[$size]=workspace_terminal_tariff_excel_amount($value,$letter.$number);
        }
        $row=compact('section','service','condition','unit','mode','rates');
        $key=mb_strtolower(wjson(compact('section','service','condition','unit','mode')));
        if (str_starts_with($section,'Терминалы · ')) {
            $row['section']='Терминалы';
            $row['sourceSection']=substr($section,strlen('Терминалы · '));
        }
        if (isset($seen[$terminal][$key])) directory_xlsx_error('Строка '.$number.'. Эта услуга с теми же условиями и режимом уже указана.');
        $seen[$terminal][$key]=true;
        $plan[$terminal]['rows'][]=$row;
    }
    if (!$plan) directory_xlsx_error('Добавьте хотя бы одну услугу со ставками или прочерками.');
    ksort($plan);
    return $plan;
}

function workspace_terminal_tariff_excel_endpoint(): never {
    $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id || wquery('SELECT kind FROM catalogs WHERE id=?',[$id])->fetchColumn()!=='terminals-main') {
        throw new ApiError('not_found','Справочник терминалов не найден.',404);
    }
    workspace_require('catalog',(string)$id,'view');
    workspace_role_matrix_require('terminal.tariffs');
    $method=$_SERVER['REQUEST_METHOD'];
    if ($method==='GET') {
        $date=workspace_terminal_tariff_date($_GET['tariffDate']??null);
        if (!$date) throw new ApiError('invalid_date','Укажите дату тарифов.');
        $data=workspace_terminal_tariff_data($id,$date);
        $selected=workspace_terminal_tariff_excel_selected($data['catalog'],$data['options']);
        [$offer,$columns]=workspace_terminal_tariff_excel_layout($data,$selected,($_GET['tariffScheme']??null)==='split');
        $visible=null;
        if (($_GET['visibleColumns']??null)==='1') {
            $sheet=is_string($_GET['tariffSheet']??null) ? mb_substr(trim($_GET['tariffSheet']),0,160) : '';
            $search=is_string($_GET['tariffQuery']??null) ? mb_substr(trim($_GET['tariffQuery']),0,160) : '';
            $visible=workspace_terminal_tariff_matrix($data,$selected ?: '',$sheet,$search)['matrixTerminals'];
        }
        if ($columns) {
            $displayed=$visible===null ? null : workspace_terminal_tariff_excel_visible_columns($columns,$visible);
            $workbook=workspace_terminal_tariff_matrix_workbook($offer,$columns,$data['terminals'],$displayed);
        } else {
            $archive=workspace_terminal_tariff_archive_excel($data,$selected);
            $displayed=$visible===null ? null : workspace_terminal_tariff_excel_visible_columns($archive['columns'],$visible);
            $workbook=workspace_terminal_tariff_archive_workbook($archive,$displayed);
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="terminal-tariffs.xlsx"');
        header('Cache-Control: private, no-store');
        echo $workbook;
        exit;
    }
    if ($method!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
    workspace_role_matrix_require('tariffs.import');
    workspace_require('catalog',(string)$id,'edit');
    $date=workspace_terminal_tariff_date($_POST['effectiveFrom']??null);
    if (!$date) throw new ApiError('invalid_date','Укажите дату начала действия тарифов.');
    $sheet=directory_xlsx_read($_FILES['workbook']??[],range(3,TERMINAL_TARIFF_EXCEL_MAX_COLUMNS),TERMINAL_TARIFF_EXCEL_MAX_COLUMNS);
    $matrix=mb_strtolower(trim($sheet[1][1]??''))==='вид услуги';
    $confirm=$_POST['token']??null;
    if ($confirm!==null && !is_string($confirm)) directory_xlsx_error();
    $change=static function() use ($id,$date,$sheet,$confirm,$matrix): array {
        if ($confirm!==null) wquery('SELECT id FROM catalogs WHERE id=? FOR UPDATE',[$id]);
        $displayDate=workspace_terminal_tariff_date($_GET['tariffDate']??null)??$date;
        $data=workspace_terminal_tariff_data($id,$displayDate);
        $catalog=$data['catalog'];
        $selected=workspace_terminal_tariff_excel_selected($catalog,$data['options']);
        $sourceColumns=$data['complete']['matrix']['columns']??[];
        $firstNewColumn=$sourceColumns ? max(array_keys($sourceColumns))+1 : 0;
        $split=($sheet[2][$firstNewColumn]??$sheet[3][$firstNewColumn]??null)==='ГТД';
        [$offer,$columns]=workspace_terminal_tariff_excel_layout($data,$selected,$split);
        $target=$displayDate===$date ? $offer : workspace_terminal_tariff_data($id,$date)['complete'];
        $source=null;
        if ($columns) {
            if (!$matrix) directory_xlsx_error('Скачайте актуальный шаблон тарифов с колонками терминалов.');
            if (($target['hash']??null)!==$offer['hash']) {
                directory_xlsx_error('Выберите в справочнике дату той редакции, для которой загружаете тарифы, и скачайте её шаблон.');
            }
            $source=$offer['hash'];
            $plan=workspace_terminal_tariff_matrix_plan($sheet,$offer['matrix'],$columns);
            if ($selected && array_diff_key($columns,$sourceColumns)
                && !workspace_terminal_tariff_has_rates($data['terminals'][$selected]??[])
                && !workspace_terminal_tariff_has_rates($plan[$selected])) {
                directory_xlsx_error('Заполните хотя бы одну ставку для добавления тарифов.');
            }
        } else {
            if (isset($offer['matrix']) || isset($target['matrix'])) {
                directory_xlsx_error('Откройте действующую редакцию и скачайте её шаблон.');
            }
            if (!$matrix && is_string($selected)) directory_xlsx_error('Скачайте актуальный шаблон тарифов с колонками терминалов.');
            $plan=$matrix ? workspace_terminal_tariff_archive_plan($sheet,workspace_terminal_tariff_archive_excel($data,$selected))
                : workspace_terminal_tariff_excel_plan($sheet,$catalog,$selected);
        }
        $versions=workspace_terminal_tariff_meta('terminal_tariff_revision_'.$id.'_');
        $signatures=[];
        $latest=[];
        foreach ($versions as $version) {
            $key=workspace_terminal_tariff_revision_terminal($version['terminalId'],$catalog);
            if (!isset($plan[$key])) continue;
            if ($source && ($version['sequence']<($offer['auditVersion']??0) || $version['from']<$offer['effectiveFrom'])) continue;
            $signatures[]=$version['sequence'];
            if ($version['from']===$date && ($latest[$key]['sequence']??0)<$version['sequence']) {
                $latest[$key]=$version;
            }
        }
        sort($signatures);
        $discounts=workspace_terminal_tariff_discount_preview($plan,
            workspace_terminal_tariff_discount_history($id),$date,$catalog['labels']);
        $token=hash_hmac('sha256',wjson([$id,$date,$source,$plan,$signatures,$catalog['ids'],$discounts]),csrf_token());
        $effectiveAtDate=null;
        $changed=array_filter($plan,static function(array $value,int|string $terminal) use($latest,$data,$date,$displayDate,$id,&$effectiveAtDate): bool {
            $current=$latest[$terminal]??[];
            if (isset($current['patches'])) {
                $effectiveAtDate??=$displayDate===$date ? $data : workspace_terminal_tariff_data($id,$date);
                $current=$effectiveAtDate['terminals'][$terminal]??[];
                $current['rows']=array_map(static function (array $row): array {
                    unset($row['from'],$row['through'],$row['patchedRates']);
                    return $row;
                },$current['rows']??[]);
            }
            return ($current['rows']??null)!=$value['rows'] || ($current['scheme']??null)!==$value['scheme'] ||
                ($current['modeOrder']??null)!==($value['modeOrder']??null);
        },ARRAY_FILTER_USE_BOTH);
        if ($confirm!==null) {
            if (!hash_equals($token,$confirm)) {
                throw new ApiError('revision_conflict','Тарифы, скидки, дата или файл изменились. Проверьте загрузку ещё раз.',409);
            }
            if ($changed) {
                $sequence=workspace_audit(['category'=>'management','action'=>'import','label'=>'Тарифы терминалов',
                    'after'=>['catalogId'=>$id,'effectiveFrom'=>$date,'terminals'=>array_keys($changed),
                        'rows'=>array_sum(array_map(static fn(array $rates): int => count($rates['rows']),$changed))]]);
                foreach ($changed as $terminal=>$revision) {
                    workspace_terminal_tariff_write_revision($id,$terminal,$revision,$date,$sequence);
                }
                $aliases=workspace_client_catalog_metadata('terminal_tariff_aliases_'.$id);
                foreach ($catalog['ids'] as $alias=>$terminal) {
                    if ($alias!==$terminal && isset($changed[$terminal])) $aliases[$alias]=$terminal;
                }
                if ($aliases) wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                    ['terminal_tariff_aliases_'.$id,wjson($aliases)]);
                workspace_event('terminal-tariffs.changed',['catalogId'=>$id,'terminals'=>array_keys($changed),'from'=>$date]);
            }
        }
        return ['token'=>$token,'discounts'=>$confirm===null ? $discounts : [],'counts'=>['terminals'=>count($plan),'updated'=>count($changed),
            'rows'=>array_sum(array_map(static fn(array $value): int => count($value['rows']),$plan))]];
    };
    json_response($confirm===null ? $change() : workspace_transaction($change));
}

function workspace_terminal_tariff_excel_selected(array $catalog,array $options): int|string {
    $requested=$_GET['tariffTerminal']??'';
    if ($requested==='') return 0;
    $id=is_string($requested) ? ($catalog['ids'][$requested]??$requested) : 0;
    if (!$id || !isset($options[$id]) && !isset($catalog['options'][$id])) {
        throw new ApiError('invalid_terminal','Выберите терминал из справочника.');
    }
    return $id;
}
