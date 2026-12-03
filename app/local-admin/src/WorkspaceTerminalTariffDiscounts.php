<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripMargin.php';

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
    $service=null;
    if (isset($data['catalog']['options'][$terminal])) {
        foreach ($data['terminals'][$terminal]['rows']??[] as $row) {
            foreach (TERMINAL_TARIFF_SIZES as $size) {
                if (workspace_terminal_tariff_discount_key($row,$row['mode'],$size)===$cellKey) {
                    $service=$row['service'].' · '.$size.'ф · '.$row['mode'];
                    break 2;
                }
            }
        }
    }
    if ($service===null) throw new ApiError('invalid_service','Выберите ставку терминальной обработки.');

    workspace_transaction(static function() use ($catalogId,$terminal,$cellKey,$date,$discount,$service): void {
        $key='terminal_tariff_discounts_'.$catalogId.'_'.$terminal;
        wquery('SELECT id FROM catalogs WHERE id=? FOR UPDATE',[$catalogId]);
        $saved=workspace_client_catalog_metadata($key);
        $versions=$saved['cells'][$cellKey]??[];
        $previous=workspace_terminal_tariff_discount_at($versions,$date);
        if ($previous===$discount) return;
        $saved['terminalId']=$terminal;
        $saved['cells'][$cellKey][$date]=$discount;
        wquery('INSERT INTO workspace_meta VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$key,wjson($saved)]);
        workspace_audit(['category'=>'management','label'=>'Скидка на терминальную обработку',
            'before'=>['discount'=>$previous===null ? null : $previous/100],
            'after'=>['terminalId'=>$terminal,'service'=>$service,'from'=>$date,'discount'=>$discount===null ? null : $discount/100]]);
        workspace_event('terminal-tariffs.changed',['catalogId'=>$catalogId,'terminals'=>[$terminal],'from'=>$date]);
    });
    json_response(['date'=>$date]);
}
