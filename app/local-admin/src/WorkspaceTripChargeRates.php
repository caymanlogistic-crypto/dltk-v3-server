<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripStorage.php';

const WORKSPACE_TRIP_CHARGE_VARIANTS = [
    'BJ'=>['inspection-10-50'=>'10–50%', 'inspection-50-80'=>'50–80%', 'inspection-100'=>'100%'],
    'BK'=>['train'=>'Контейнерный поезд', 'wagon'=>'Повагонная отправка'],
];

function workspace_trip_charge_service(string $field,array $row): ?string {
    $service=str_replace('ё','е',vitrine_catalog_key($row['service']));
    return match ($field) {
        'BG'=>str_starts_with($service,'крановые операции на терминале') ? 'Крановые операции' : null,
        'BH'=>str_starts_with($service,'стоимость услуг документального сопровождения') ? 'Документальное сопровождение за 1 ДТ' : null,
        'BI'=>str_starts_with($service,'прибытие нескольких товарных партий') ? 'Несколько товарных партий' : null,
        'BJ'=>str_starts_with($service,'организация досмотра, крановые операции и прр')
            && preg_match('/(10% до 50%|50% до 80%|100%)/u',$service.' '.($row['condition']??''),$match)
            ? str_replace('% до ','–',$match[1]) : null,
        'BK'=>str_starts_with($service,'терминальная обработка') && str_contains($service,'по приему груженого')
            ? (str_contains($service,'повагон') ? 'Повагонная отправка'
                : (str_contains($service,'поезд') ? 'Контейнерный поезд' : null)) : null,
        default=>null,
    };
}

function workspace_trip_charge_candidates(array $rows,string $field): array {
    $candidates=[];
    foreach ($rows as $row) {
        if ($row['section']!=='Терминалы') continue;
        $label=workspace_trip_charge_service($field,$row);
        if ($label===null) continue;
        $rowMode=$row['mode'];
        // A shared price-list block can still contain distinct TO services for the two regimes.
        if ($field==='BK' && workspace_trip_storage_mode($rowMode)===''
            && preg_match('/в режиме (ГТД|ВТТ)/iu',$row['service'],$match)) {
            $rowMode=workspace_trip_storage_mode($match[1]);
        }
        $candidates[$label][$rowMode][]=$row;
    }
    return $candidates;
}

function workspace_trip_charge_options(array $rows,string $field,int $size,string $mode,?callable $discountForRate=null): array {
    $candidates=workspace_trip_charge_candidates($rows,$field);
    $prices=[];
    foreach ($candidates as $label=>$modes) {
        if ($mode==='' && (isset($modes['ГТД']) || isset($modes['ВТТ']))) {
            return ['prices'=>[],'message'=>'Выберите ГТД или ВТТ.'];
        }
        foreach ($modes[$mode]??$modes['Общий']??[] as $row) {
            $rate=$row['rates'][$size]??null;
            if (!is_numeric($rate) || $rate<=0 || empty($row['from'])) continue;
            $discount=$discountForRate===null ? null : $discountForRate($row);
            $minor=$discount['minor']??(int)round((float)$rate*100);
            $prices[wjson([$label,$minor,$row['from'],$discount['discount']??null])]=[
                'option'=>array_search($label,WORKSPACE_TRIP_CHARGE_VARIANTS[$field]??[],true) ?: '',
                'label'=>$label,'amount'=>workspace_trip_amount_label($minor),'minor'=>$minor,'from'=>$row['from'],
            ]+($discount===null ? [] : ['discount'=>$discount['discount']]);
        }
    }
    return ['prices'=>array_values($prices)];
}

function workspace_trip_charge_context(array $row,int $catalogId,string $date,?array $source=null,bool $withRateKeys=false): array {
    $values=$row['values'];
    if (!preg_match('/^(20|40|45)(?:\s*(?:ф(?:ут(?:а|ов)?)?\.?|ft|\x27|DC|HC|DV|PW|OT|FR|RF))?$/iuD',
        trim(workspace_string($values['I']??'')),$size)) {
        return ['prices'=>[],'message'=>'Укажите размер контейнера.'];
    }
    $source??=workspace_terminal_tariff_source($catalogId);
    $catalog=$source['catalog'];
    $reference=$row['references']['E']??[];
    $id=($reference['catalogId']??null)===$catalogId ? $reference['id']
        : ($catalog['names'][vitrine_catalog_key(workspace_string($values['E']??''))]??null);
    $terminal=$catalog['ids'][$id]??null;
    if ($terminal===null) return ['prices'=>[],'message'=>'Укажите терминал постановки.'];
    $data=workspace_terminal_tariff_data($catalogId,$date,(string)$terminal,$source,$withRateKeys);
    $mode=workspace_trip_tariff_mode(workspace_string($values['AZ']??''));
    return ['rows'=>$data['terminals'][$terminal]['rows']??[],'size'=>(int)$size[1],'mode'=>$mode,
        'terminal'=>$terminal,'terminalName'=>$data['options'][$terminal]??$catalog['labels'][$terminal],
        'editionDates'=>$data['editionDates'],'completeFrom'=>$data['complete']['effectiveFrom']??null];
}

function workspace_trip_charge_rates(array $row,int $catalogId,string $field,string $date): array {
    $context=workspace_trip_charge_context($row,$catalogId,$date);
    return isset($context['message']) ? $context
        : workspace_trip_charge_options($context['rows'],$field,$context['size'],$context['mode']);
}
