<?php
declare(strict_types=1);

function workspace_terminal_tariff_discount_row_number(int $terminal,string $cell,string $date): int {
    return (int)hexdec(substr(hash('sha256',wjson([$terminal,$cell,$date])),0,12));
}

function workspace_terminal_tariff_discount_row_plan(array $versions,string $date,string $today): ?array {
    if (!is_int($versions[$date]??null) || $versions[$date]<=0) return null;
    if ($date>$today) return ['action'=>'cancel','date'=>$date];
    foreach (array_keys($versions) as $from) {
        if ($from>$date && $from<=$today) return null;
    }
    $tomorrow=(new DateTimeImmutable($today,new DateTimeZone('Europe/Moscow')))->modify('+1 day')->format('Y-m-d');
    return array_key_exists($tomorrow,$versions) ? null : ['action'=>'stop','date'=>$tomorrow];
}

function workspace_terminal_tariff_discount_row_token(int $catalogId,int $terminal,string $cell,string $date,array $versions,array $plan): string {
    ksort($versions,SORT_STRING);
    return hash('sha256',wjson([$catalogId,$terminal,$cell,$date,$versions,$plan]));
}

function workspace_terminal_tariff_discount_row_versions(array $versions,array $plan): array {
    if ($plan['action']==='stop') $versions[$plan['date']]=null;
    else unset($versions[$plan['date']]);
    return $versions;
}

function workspace_terminal_tariff_discount_row_change(array $body,bool $preview): never {
    workspace_role_matrix_require('terminal.discounts');
    workspace_role_matrix_require('discounts.edit');
    $catalogId=workspace_terminal_tariff_discount_grid_model()['catalogId'];
    workspace_require('catalog',(string)$catalogId,'edit');
    if (in_array($_GET['archive']??null,['1','all'],true)) {
        throw new ApiError('readonly','Архив скидок доступен для просмотра.',403);
    }
    $selection=$body['discountRow']??[];
    if (!is_array($selection)) throw new ApiError('invalid_discount_row','Выберите редакцию скидки.');
    $terminal=$selection['terminal']??null;
    $cell=$selection['cell']??null;
    $date=workspace_terminal_tariff_date($selection['date']??null);
    $token=$selection['token']??null;
    if (!is_int($terminal) || !is_string($cell) || !preg_match('/^[0-9a-f]{64}$/D',$cell) || !$date || !is_string($token)
        || ($body['row']??null)!==workspace_terminal_tariff_discount_row_number($terminal,$cell,$date)) {
        throw new ApiError('invalid_discount_row','Выберите редакцию скидки.');
    }
    $change=static function() use ($catalogId,$terminal,$cell,$date,$token,$preview): array {
        if (!$preview) wquery('SELECT id FROM catalogs WHERE id=? FOR UPDATE',[$catalogId]);
        $terminalName=wquery('SELECT name FROM catalog_entries WHERE id=? AND catalog_id=?',[$terminal,$catalogId])->fetchColumn();
        $key='terminal_tariff_discounts_'.$catalogId.'_'.$terminal;
        $saved=workspace_client_catalog_metadata($key);
        $versions=$saved['cells'][$cell]??[];
        $plan=workspace_terminal_tariff_discount_row_plan($versions,$date,workspace_terminal_tariff_today());
        if ($terminalName===false || !$plan || !hash_equals(workspace_terminal_tariff_discount_row_token($catalogId,$terminal,$cell,$date,$versions,$plan),$token)) {
            throw new ApiError('revision_conflict','Редакция скидки изменилась. Обновите список и повторите действие.',409);
        }
        $rate=$saved['rates'][$cell]??[];
        $name=implode(' · ',array_filter([$terminalName,$rate['service']??null,$rate['mode']??null,isset($rate['size']) ? $rate['size'].'ф' : null]));
        if ($preview) return ['name'=>$name]+$plan;

        $saved['cells'][$cell]=workspace_terminal_tariff_discount_row_versions($versions,$plan);
        wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($saved),$key]);
        workspace_audit(['category'=>'management','action'=>'edit','label'=>$plan['action']==='stop'
            ? 'Снятие скидки на терминальную обработку' : 'Отмена запланированной скидки',
            'before'=>['terminalId'=>$terminal,'rate'=>$cell,'from'=>$date,'discount'=>$versions[$date]/100],
            'after'=>['_historyCatalogId'=>$catalogId,'terminalId'=>$terminal,'rate'=>$cell,'from'=>$plan['date'],'discount'=>null]]);
        workspace_event('terminal-tariffs.changed',['catalogId'=>$catalogId,'terminals'=>[$terminal],'from'=>$plan['date']]);
        return $plan;
    };
    json_response($preview ? $change() : workspace_transaction($change));
}
