<?php
declare(strict_types=1);

function workspace_merge_preferences(array $current, array $changes): array {
    $keys = ['order', 'hidden', 'pinned', 'widths', 'preset', 'lines', 'layoutWidth', 'groupTripsByDate'];
    if (array_diff(array_keys($changes), $keys)) throw new ApiError('invalid_preferences', 'Неизвестный параметр отображения.');
    foreach ($changes as $key => $value) {
        if ($key !== 'widths') {
            $current[$key] = $value;
            continue;
        }
        if (!is_array($value)) throw new ApiError('invalid_preferences', 'Некорректные размеры столбцов.');
        $current['widths'] ??= [];
        foreach ($value as $column => $width) {
            if ($width === null) unset($current['widths'][$column]);
            else $current['widths'][$column] = $width;
        }
    }
    return $current;
}

function workspace_grid_new_hidden_columns(array $grid,mixed $previousVersion): array {
    if (!isset($grid['columnVisibilityAdditions'])) {
        return $grid['columnVisibilityNewHidden']??$grid['defaultHiddenColumns'];
    }
    $previous=is_int($previousVersion) ? $previousVersion : 0;
    $columns=$previous<1 ? ($grid['columnVisibilityNewHidden']??[]) : [];
    foreach ($grid['columnVisibilityAdditions'] as $version=>$additions) {
        if ($previous<$version) array_push($columns,...$additions);
    }
    return $columns;
}

function workspace_upgrade_grid_preferences(array $grid,array $saved,bool $personal=false): array {
    $version=$grid['columnVisibilityVersion']??null;
    if ($version===null || ($saved['columnVisibilityVersion']??null)===$version
        || !is_array($saved['settings']??null)) return $saved;

    $optional=workspace_grid_new_hidden_columns($grid,$saved['columnVisibilityVersion']??null);
    if ($personal && empty($saved['settings']['_layoutOverrides'])) {
        // Legacy full snapshots used the old visible column set as the inherited baseline.
        $oldOrder=array_values(array_diff(array_column($grid['columns'],'letter'),$optional));
        if (($saved['settings']['order']??null)===$oldOrder) unset($saved['settings']['order']);
        if (($saved['settings']['hidden']??null)===[]) unset($saved['settings']['hidden']);
    }
    if (is_array($saved['settings']['hidden']??null)) {
        $saved['settings']['hidden']=array_values(array_unique([...$saved['settings']['hidden'],...$optional]));
        if (($grid['tripView']??null)==='etrn') {
            $saved['settings']['hidden']=array_values(array_diff($saved['settings']['hidden'],WORKSPACE_ETRN_SOURCE_COLUMNS));
        }
    }
    return $saved;
}

function workspace_merge_legacy_column_list(array $legacy,array $current,array $optional): array {
    $legacy=array_values(array_filter($legacy,static fn($column): bool=>!in_array($column,$optional,true)));
    $order=[];
    $index=0;
    foreach ($current as $column) {
        if (in_array($column,$optional,true)) $order[]=$column;
        elseif (array_key_exists($index,$legacy)) $order[]=$legacy[$index++];
    }
    return array_merge($order,array_slice($legacy,$index));
}

function workspace_upgrade_grid_order(array $grid,array $saved): array {
    $version=$grid['columnOrderVersion']??null;
    if (($saved['columnOrderVersion']??null)===$version) return $saved;

    if (!empty($grid['resetLegacyPersonalLayout'])) {
        unset($saved['settings']['order'],$saved['settings']['pinned'],$saved['settings']['hidden']);
        $saved['columnOrderVersion']=$version;
        return $saved;
    }

    $order=$saved['settings']['order']??null;
    $letters=array_column($grid['columns'],'letter');
    if (isset($grid['columnOrderBlock']) && ($saved['columnOrderVersion']??0)<1 && is_array($order)) {
        $block=array_values(array_intersect($grid['columnOrderBlock'],$letters));
        foreach ($order as $index=>$column) {
            if (!in_array($column,$block,true)) continue;
            $order=[...array_slice($order,0,$index),...$block,
                ...array_values(array_diff(array_slice($order,$index),$block))];
            break;
        }
    }
    $previousVersion=$saved['columnOrderVersion']??0;
    $beforeGroups=$previousVersion<($grid['columnOrderBeforeVersion']??$version) ? ($grid['columnOrderBefore']??[]) : [];
    $afterFields=array_merge([], ...array_values($grid['columnOrderAfter']??[]));
    foreach ($beforeGroups as $anchor=>$columns) {
        if (!in_array($anchor,$letters,true)) continue;
        $before=array_values(array_intersect($columns,$letters));
        if (is_array($order)) {
            $order=array_values(array_diff($order,$before));
            $position=array_search($anchor,$order,true);
            if ($position===false && ($grid['tripView']??null)==='counterparty-settlements') {
                // A saved order may predate the invoice columns as well as the new totals.
                $order=[...$order,...array_diff($letters,$before,$afterFields,$order)];
                $position=array_search($anchor,$order,true);
            }
            if ($position===false) $order=[...$order,...$before,$anchor];
            else array_splice($order,$position,0,$before);
        }
        if (is_array($saved['settings']['hidden']??null)) {
            $saved['settings']['hidden']=array_values(array_diff($saved['settings']['hidden'],$before));
        }
        if (!empty($grid['ezzInEtrn']) && $anchor==='DY' && is_array($saved['settings']['pinned']??null)) {
            $pinned=array_values(array_diff($saved['settings']['pinned'],$before));
            $position=array_search($anchor,$pinned,true);
            if ($position!==false) array_splice($pinned,$position,0,$before);
            $saved['settings']['pinned']=$pinned;
        }
    }
    if (is_array($order)) foreach ($grid['columnOrderAfter']??[] as $anchor=>$columns) {
        $after=array_values(array_diff(array_intersect($columns,$letters),$order));
        if (!$after) continue;
        $position=array_search($anchor,$order,true);
        if ($position===false && in_array($anchor,$letters,true)) {
            $order=[...$order,...array_diff($letters,$afterFields,$order)];
            $position=array_search($anchor,$order,true);
        }
        array_splice($order,$position===false ? count($order) : $position+1,0,$after);
    }
    if (is_array($order) && (isset($grid['columnOrderBlock']) || isset($grid['columnOrderBefore']) || isset($grid['columnOrderAfter']))) {
        $saved['settings']['order']=$order;
    } else {
        unset($saved['settings']['order']);
    }
    $saved['columnOrderVersion']=$version;
    return $saved;
}

function workspace_read_preferences(array $grid, int $userId): array {
    if (isset($grid['catalogId']) || isset($grid['directoryKey'])) {
        $key = workspace_catalog_preferences_key($grid, $userId);
        $value = wquery('SELECT value FROM workspace_meta WHERE `key`=?', [$key])->fetchColumn();
        $preferences=$value === false ? ['settings'=>null, 'version'=>0] : json_decode($value, true);
        if (isset($grid['columnOrderVersion'])) $preferences=workspace_upgrade_grid_order($grid,$preferences);
        return workspace_upgrade_grid_preferences($grid,$preferences,true);
    }
    $row = wquery('SELECT settings,version FROM user_view_preferences WHERE user_id=? AND table_id=?', [$userId, $grid['id']])->fetch();
    if (!$row) return ['settings'=>null,'version'=>0];
    $settings=json_decode($row['settings'],true);
    $preferences=['settings'=>$settings,'version'=>(int)$row['version']];
    if (!empty($grid['resetLegacyPersonalLayout']) &&
        ($settings['_columnOrderVersion']??null)!==$grid['columnOrderVersion']) {
        return ['settings'=>null,'version'=>0];
    }
    if (!isset($grid['columnVisibilityVersion'])) return $preferences;
    return workspace_upgrade_grid_preferences($grid,$preferences+[
        'columnVisibilityVersion'=>$settings['_columnVisibilityVersion']??null],true);
}

function workspace_catalog_preferences_key(array $grid, int $userId): string {
    if (isset($grid['directoryKey'])) return 'directory_preferences_'.$userId.'_'.$grid['directoryKey'];
    return 'catalog_preferences_'.$userId.'_'.$grid['catalogId'];
}

function workspace_width_defaults_key(array $grid): string {
    if (isset($grid['directoryKey'])) return 'directory_width_defaults_'.$grid['directoryKey'];
    if (isset($grid['catalogId'])) return 'catalog_width_defaults_'.$grid['catalogId'];
    return 'table_width_defaults_'.$grid['id'];
}

function workspace_read_width_defaults(array $grid): array {
    $key=workspace_width_defaults_key($grid);
    $saved=wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$key])->fetchColumn();
    if ($saved!==false) return json_decode($saved,true);

    return ['widths'=>[],'version'=>0];
}

function workspace_layout_baseline(array $grid): array {
    return ['order'=>array_column($grid['columns'],'letter'), 'hidden'=>[], 'pinned'=>[],
        'widths'=>[], 'lines'=>'base', 'layoutWidth'=>$grid['defaultGridWidth']??'full']
        + ($grid['slug']==='vyvoz' ? ['groupTripsByDate'=>true] : [])
        + (!empty($grid['ezzInMain']) ? ['_ezzPinConfigured'=>false] : []);
}

function workspace_layout_overrides(array $grid, array $preferences): array {
    $baseline=workspace_layout_baseline($grid);
    $columns=$baseline['order'];
    $settings=workspace_prune_preference_columns(
        array_intersect_key($preferences['settings']??[], $baseline),$columns,$grid['slug'],!empty($grid['ezzInMain']));
    if (empty($preferences['settings']['_layoutOverrides'])) {
        // Old writers stored a full baseline even when the user only changed one setting.
        foreach ($baseline as $key=>$value) {
            if (($settings[$key]??null)===$value) unset($settings[$key]);
        }
    }
    return $settings;
}

function workspace_upgrade_settlement_default_visibility(array $grid,array $saved): array {
    $hidden=$saved['settings']['hidden']??null;
    if (($grid['tripView']??null)!=='counterparty-settlements' || ($saved['columnOrderVersion']??0)>=3 || !is_array($hidden)) {
        return $saved;
    }
    $previousHidden=array_diff($grid['defaultHiddenColumns'],WORKSPACE_TRIP_SETTLEMENT_COLUMNS);
    $hidden=array_intersect($hidden,array_column($grid['columns'],'letter'));
    if (!array_diff($previousHidden,$hidden) && !array_diff($hidden,$previousHidden)) {
        $saved['settings']['hidden']=$grid['defaultHiddenColumns'];
    }
    return $saved;
}

function workspace_read_layout_defaults(array $grid, string $key): array {
    $saved=wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$key])->fetchColumn();
    $orderVersion=$grid['columnOrderVersion']??null;
    $columns=array_column($grid['columns'],'letter');
    $baseline=isset($grid['defaultHiddenColumns'])
        ? ['hidden'=>array_values(array_intersect($grid['defaultHiddenColumns'],$columns))]
        : [];
    if ($saved!==false) {
        $defaults=workspace_upgrade_settlement_default_visibility($grid,json_decode($saved,true));
        $defaults=workspace_upgrade_grid_preferences($grid,$defaults);
        $defaults=workspace_upgrade_grid_order($grid,$defaults);
        $defaults['settings']=workspace_prune_preference_columns(
            $defaults['settings'],$columns,$grid['slug'],!empty($grid['ezzInMain']))+$baseline;
        return $defaults;
    }

    $admins=empty($grid['personalLayoutForAdmin'])
        ? wquery("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id=u.id
            JOIN roles r ON r.id=ur.role_id WHERE u.active=TRUE AND r.code='superadmin' ORDER BY u.id")->fetchAll(PDO::FETCH_COLUMN)
        : [];
    $settings=[];
    foreach ($admins as $adminId) {
        $settings=workspace_layout_overrides($grid,workspace_read_preferences($grid,(int)$adminId));
        if ($settings) break;
    }
    $widths=workspace_read_width_defaults($grid);
    if ($widths['version'] || $widths['widths']) $settings['widths']=$widths['widths'];
    return ['settings'=>workspace_prune_preference_columns($settings,$columns,$grid['slug'],!empty($grid['ezzInMain']))+$baseline,
        'version'=>0,'columnOrderVersion'=>$orderVersion,'columnVisibilityVersion'=>$grid['columnVisibilityVersion']??null];
}

function workspace_effective_preferences(array $grid, array $personal, array $defaults, bool $editsDefaults): array {
    $overrides=$editsDefaults ? [] : workspace_layout_overrides($grid,$personal);
    $settings=$overrides+$defaults['settings']+workspace_layout_baseline($grid);
    $settings['widths']=$overrides['widths']??[];
    if (!empty($grid['carrierTemplate'])) {
        $settings['order']=array_column($grid['columns'],'letter');
        $draft=array_column(array_filter($grid['columns'],static fn(array $column): bool=>!empty($column['carrierTemplateDraft'])),'letter');
        $settings['pinned']=array_values(array_diff($settings['pinned']??[],$draft));
        $settings['hidden']=array_values(array_diff($settings['hidden']??[],$draft));
    }
    return ['settings'=>$settings,'layoutOverrides'=>$overrides,'layoutDefaults'=>$defaults,
        'version'=>$personal['version'],'columnOrderVersion'=>$grid['columnOrderVersion']??null,
        'columnVisibilityVersion'=>$grid['columnVisibilityVersion']??null,'editsLayoutDefaults'=>$editsDefaults];
}

/** Use the rendered grid's ACL-filtered schema and its effective preferences for the first paint. */
function workspace_grid_initial_columns(array $columns, array $preferences): array {
    $byLetter = array_column($columns, null, 'letter');
    $known = array_keys($byLetter);
    $columnList = static function (mixed $value) use ($known): array {
        if (!is_array($value) || !array_is_list($value)) return [];
        return array_values(array_unique(array_filter($value, static fn(mixed $letter): bool=>in_array($letter,$known,true))));
    };
    $settings = $preferences['settings'] ?? [];
    $order = $columnList($settings['order'] ?? []);
    $pinned = $columnList($settings['pinned'] ?? []);
    $hidden = $columnList($settings['hidden'] ?? []);
    if ($hidden && count($hidden) === count($known)) array_shift($hidden);
    $readWidths = static function (mixed $value) use ($known): array {
        $widths = [];
        if (is_array($value)) foreach ($known as $letter) {
            $width = $value[$letter] ?? null;
            if ((is_int($width) || is_float($width)) && is_finite($width)) {
                $widths[$letter] = (int)max(44,min(1200, floor($width+0.5)));
            }
        }
        return $widths;
    };
    $defaults = $readWidths($preferences['layoutDefaults']['settings']['widths'] ?? []);
    $widths = !empty($preferences['editsLayoutDefaults']) ? $defaults : $readWidths($settings['widths'] ?? []) + $defaults;
    $displayOrder = array_values(array_unique([...$pinned, ...$order, ...$known]));
    return ['schema'=>$known, 'columns'=>array_map(static fn(string $letter): array=>$byLetter[$letter], $displayOrder),
        'widths'=>$widths, 'hidden'=>array_fill_keys($hidden,true), 'pinned'=>array_fill_keys($pinned,true),
        'visiblePinned'=>array_values(array_diff($pinned,$hidden))];
}

function workspace_read_color_preset(int $userId): ?array {
    $stored=wquery('SELECT value FROM workspace_meta WHERE `key`=?',['grid_color_preset_'.$userId])->fetchColumn();
    if ($stored!==false) return json_decode($stored,true);

    $legacy=wquery("SELECT JSON_UNQUOTE(JSON_EXTRACT(p.settings,'$.preset'))
        FROM user_view_preferences p JOIN table_definitions t ON t.id=p.table_id
        WHERE p.user_id=? AND t.slug='vyvoz'",[$userId])->fetchColumn();
    return in_array($legacy,['base','saturated','acid','night'],true) ? ['value'=>$legacy,'version'=>0] : null;
}

function workspace_read_default_color_preset(): ?array {
    $stored=wquery('SELECT value FROM workspace_meta WHERE `key`=?',['grid_color_preset_default'])->fetchColumn();
    return $stored===false ? null : json_decode($stored,true);
}

function workspace_prune_preference_columns(array $settings,array $columns,string $table,bool $ezzInMain=false): array {
    foreach (['order','hidden','pinned'] as $key) {
        if (isset($settings[$key]) && is_array($settings[$key])) {
            $settings[$key]=array_values(array_filter($settings[$key],
                static fn($column): bool=>in_array($column,$columns,true)));
        }
    }
    if (in_array('U2',$columns,true) && !empty($settings['order']) && !in_array('U2',$settings['order'],true)) {
        $prior=array_search('U',$settings['order'],true);
        $next=array_search('V',$settings['order'],true);
        if ($prior!==false || $next!==false) {
            array_splice($settings['order'],$prior!==false ? $prior+1 : $next,0,['U2']);
        }
    }
    if ($ezzInMain && in_array('EZS',$columns,true) && in_array('U2',$columns,true)) {
        foreach (['order','pinned'] as $key) {
            if ($key==='pinned' && !empty($settings['_ezzPinConfigured'])) continue;
            $position=array_search('U2',$settings[$key]??[],true);
            if ($position!==false && !in_array('EZS',$settings[$key],true)) {
                array_splice($settings[$key],$position+1,0,['EZS']);
            }
        }
    }
    if ($table==='vyvoz' && in_array(WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,$columns,true) && !empty($settings['order']) &&
        !in_array(WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,$settings['order'],true)) {
        $observer=array_search('AG',$settings['order'],true);
        if ($observer!==false) array_splice($settings['order'],$observer+1,0,[WORKSPACE_TRIP_OBSERVER_EDO_COLUMN]);
    }
    if (isset($settings['widths']) && is_array($settings['widths'])) {
        $settings['widths']=array_intersect_key($settings['widths'],array_fill_keys($columns,true));
    }
    return $settings;
}

function workspace_validate_preferences(mixed $settings, array $columns): void {
    if (!is_array($settings) || strlen(wjson($settings)) > 40000) throw new ApiError('invalid_preferences', 'Некорректные настройки отображения.');
    foreach (['order', 'hidden', 'pinned'] as $key) {
        if (!isset($settings[$key]) && ($key!=='pinned' || !array_key_exists($key,$settings))) continue;
        if (!is_array($settings[$key])) throw new ApiError('invalid_preferences', 'Некорректный список столбцов.');
        foreach ($settings[$key] as $column) {
            if (!in_array($column, $columns, true)) throw new ApiError('invalid_preferences', 'В настройках есть неизвестные столбцы.');
        }
    }
    if (isset($settings['pinned']) && (!array_is_list($settings['pinned']) || count(array_unique($settings['pinned']))!==count($settings['pinned']))) {
        throw new ApiError('invalid_preferences', 'Закреплённые столбцы должны быть указаны в порядке закрепления без повторов.');
    }
    $choices = ['preset'=>['base','saturated','acid','night'], 'lines'=>['base','dark','black'], 'layoutWidth'=>['full','compact']];
    foreach ($choices as $key => $values) {
        if (isset($settings[$key]) && !in_array($settings[$key], $values, true)) {
            throw new ApiError('invalid_preferences', 'Неизвестный вариант отображения.');
        }
    }
    $widths = $settings['widths'] ?? [];
    if (!is_array($widths)) throw new ApiError('invalid_preferences', 'Некорректные размеры столбцов.');
    foreach ($widths as $column => $width) {
        if (!in_array($column, $columns, true) || !is_numeric($width) || $width < 44 || $width > 1200) {
            throw new ApiError('invalid_preferences', 'Допустимая ширина 44–1200 пикселей.');
        }
    }
}

function workspace_edits_layout_defaults(int $userId): bool {
    return workspace_role_matrix_can('display.defaults');
}

const WORKSPACE_TRIP_VAT_DISPLAY_OPTIONS = [
    'income'=>['gross','net'],
    'expense'=>['gross','net'],
];

function workspace_trip_vat_display_supported(array $grid): bool {
    return ($grid['slug']??null)==='vyvoz' && !isset($grid['catalogId'])
        && (!isset($grid['directoryKey']) || isset($grid['tripView']));
}

function workspace_trip_vat_display_defaults(array $roles): array {
    $logist=array_intersect($roles,['logist','directory_senior_logist']);
    $manager=array_intersect($roles,['manager','directory_senior_manager']);
    $side=$logist && !$manager ? 'net' : 'gross';
    return ['income'=>$side,'expense'=>$side];
}

function workspace_trip_vat_display_preferences(array $grid,int $userId,?array $changes=null): ?array {
    if (!workspace_trip_vat_display_supported($grid)) return null;

    $key='grid_trip_vat_display_'.$userId;
    $read='SELECT value FROM workspace_meta WHERE `key`=?';
    $saved=wquery($read.($changes!==null ? ' FOR UPDATE' : ''),[$key])->fetchColumn();
    $stored=$saved===false ? [] : json_decode($saved,true);
    $personal=array_filter($stored['overrides']??[],static fn($value,$key): bool=>
        in_array($value,WORKSPACE_TRIP_VAT_DISPLAY_OPTIONS[$key]??[],true),ARRAY_FILTER_USE_BOTH);
    $version=(int)($stored['version']??0);
    if ($changes!==null) {
        $personal=$changes+$personal;
        $version++;
        wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
            [$key,wjson(['overrides'=>$personal,'version'=>$version])]);
    }
    return ['settings'=>$personal+workspace_trip_vat_display_defaults(workspace_current_role_codes()),'version'=>$version];
}

function workspace_terminal_pickup_filter_available(array $grid): bool {
    return ($grid['slug']??null)==='vyvoz' && ($_GET['tripView']??null)==='terminal-expenses'
        && workspace_role_matrix_can(workspace_role_matrix_trip_view('terminal-expenses'))
        && workspace_can('field','E','view',$grid['id']);
}

function workspace_terminal_pickup_filter_key(int $userId): string {
    return 'grid_terminal_pickup_filter_'.$userId;
}

function workspace_terminal_pickup_filter(array $grid): ?string {
    if (!workspace_terminal_pickup_filter_available($grid)) return null;
    $key=workspace_terminal_pickup_filter_key((int)workspace_current_user()['id']);
    return wquery('SELECT JSON_UNQUOTE(value) FROM workspace_meta WHERE `key`=?',[$key])->fetchColumn()==='all' ? 'all' : 'depot';
}

function workspace_save_terminal_pickup_filter(array $grid,int $userId,array $patch): array {
    if (!workspace_terminal_pickup_filter_available($grid)) {
        throw new ApiError('forbidden','Фильтр по постановке недоступен для этого вида.',403);
    }
    $mode=$patch['terminalPickupFilter'];
    if (count($patch)!==1 || !in_array($mode,['all','depot'],true)) {
        throw new ApiError('invalid_preferences','Выберите вариант показа рейсов.');
    }
    wquery('INSERT INTO workspace_meta(`key`,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
        [workspace_terminal_pickup_filter_key($userId),wjson($mode)]);
    return ['terminalPickupFilter'=>$mode];
}

function workspace_preferences(array $grid, ?array $body = null): array {
    $userId = (int)workspace_current_user()['id'];
    $systemLayout=($_GET['layoutScope']??null)==='system';
    $tariffs=str_starts_with($grid['directoryKey']??'','terminal-rates-');
    $canEditLayout=workspace_role_matrix_can($tariffs?'display.tariffs':'display.defaults');
    $editsDefaults=$systemLayout && $canEditLayout;
    $editsColorDefaults=$systemLayout && workspace_role_matrix_can('colors.default');
    $hasPersonalColors=workspace_role_matrix_can('colors.personal');
    $patch=$body['changes']??null;
    if ($patch!==null && !is_array($patch)) throw new ApiError('invalid_preferences','Некорректные изменения настроек.');
    if ($patch!==null && array_key_exists('terminalPickupFilter',$patch)) {
        return workspace_save_terminal_pickup_filter($grid,$userId,$patch);
    }
    $vatChanges=$patch['tripVatDisplay']??null;
    if ($patch!==null && array_key_exists('tripVatDisplay',$patch)) {
        if ($systemLayout || !workspace_trip_vat_display_supported($grid) || !is_array($vatChanges) || !$vatChanges) {
            throw new ApiError('invalid_preferences','Некорректные настройки отображения НДС.');
        }
        foreach ($vatChanges as $key=>$value) {
            if (!in_array($value,WORKSPACE_TRIP_VAT_DISPLAY_OPTIONS[$key]??[],true)) {
                throw new ApiError('invalid_preferences','Выберите вариант отображения НДС.');
            }
        }
    }
    $vatOnly=$vatChanges!==null && count($patch)===1;
    if ($body!==null && $systemLayout && !$editsDefaults &&
        (!$editsColorDefaults || $patch===null || array_diff_key($patch,['preset'=>true]))) {
        throw new ApiError('forbidden','Системные настройки недоступны для вашей роли.',403);
    }
    if ($body!==null && !$systemLayout && ($patch===null || array_diff_key($patch,['preset'=>true]))) {
        workspace_role_matrix_require('display.personal');
    }
    $layoutKey=str_replace('_width_defaults_', '_layout_defaults_',workspace_width_defaults_key($grid));
    if ($body === null) {
        return workspace_effective_preferences($grid,workspace_read_preferences($grid,$userId),
            workspace_read_layout_defaults($grid,$layoutKey),$editsDefaults)+
            ['colorPreset'=>($editsColorDefaults || !$hasPersonalColors) ? null : workspace_read_color_preset($userId),
                'defaultColorPreset'=>workspace_read_default_color_preset(),'layoutDefaultsKey'=>$layoutKey,
                'tripVatDisplay'=>workspace_trip_vat_display_preferences($grid,$userId)];
    }
    $columns = array_column($grid['columns'], 'letter');
    $orderVersion=$grid['columnOrderVersion']??null;
    $legacySettlementColumns=($grid['tripView']??null)==='counterparty-settlements'
        ? workspace_trip_settlement_columns_unavailable_to_tab() : [];
    $staleOrder=$orderVersion!==null && ($body['columnOrderVersion']??null)!==$orderVersion
        && !$legacySettlementColumns;
    if ($staleOrder && !empty($grid['resetLegacyPersonalLayout'])) {
        throw new ApiError('preference_conflict','Настройки таблицы сброшены. Обновите страницу и повторите изменение.',409);
    }
    $visibilityVersion=$grid['columnVisibilityVersion']??null;
    workspace_begin();
    try {
        $previous=workspace_read_preferences($grid,$userId);
        $defaults=workspace_read_layout_defaults($grid,$layoutKey);
        $version=$previous['version'];
        if ($patch === null && isset($body['expectedVersion']) && (int)$body['expectedVersion'] !== $version) {
            throw new ApiError('preference_conflict', 'Настройки изменены в другом окне. Повторите изменение.', 409);
        }
        $prior=$editsDefaults ? $defaults['settings'] : workspace_layout_overrides($grid,$previous);
        $submitted=$patch ?? ($body['settings']??null);
        if (!is_array($submitted)) throw new ApiError('invalid_preferences','Некорректные настройки отображения.');
        if ($patch!==null) unset($submitted['tripVatDisplay']);
        if (array_key_exists('groupTripsByDate',$submitted) &&
            ($grid['slug']!=='vyvoz' || !is_bool($submitted['groupTripsByDate']))) {
            throw new ApiError('invalid_preferences','Некорректное значение группировки рейсов.');
        }
        if ($staleOrder) unset($submitted['order']);
        $optional=$visibilityVersion!==null && ($body['columnVisibilityVersion']??null)!==$visibilityVersion
            ? workspace_grid_new_hidden_columns($grid,$body['columnVisibilityVersion']??null) : [];
        $unavailableEtrnColumns=($grid['tripView']??null)==='etrn'
            ? array_diff($columns,array_column(workspace_project_trip_api_columns($grid['columns']),'letter')) : [];
        if ($unavailableEtrnColumns) {
            $optional=array_unique([...$optional,...$unavailableEtrnColumns]);
            if (is_array($submitted['widths']??null)) {
                $submitted['widths']=array_diff_key($submitted['widths'],array_fill_keys($unavailableEtrnColumns,true));
            }
            if ($patch===null) {
                if (isset($prior['hidden'])) $submitted['hidden']??=$prior['hidden'];
                $legacyWidths=array_intersect_key($prior['widths']??[],array_fill_keys($unavailableEtrnColumns,true));
                if ($legacyWidths && (!isset($submitted['widths']) || is_array($submitted['widths']))) {
                    $submitted['widths']=($submitted['widths']??[])+$legacyWidths;
                }
            }
        }
        if ($grid['slug']==='vyvoz' && ($_GET['tripServiceColumns']??null)!=='1') {
            $optional=array_unique([...$optional,...array_intersect($columns,WORKSPACE_TRIP_SERVICE_NEW_COLUMNS)]);
        }
        if ($grid['slug']==='vyvoz' && ($_GET['tripOperationColumns']??null)!=='1') {
            $operations=array_filter($grid['columns'],static fn(array $column): bool=>isset($column['tripServiceOperation']));
            $optional=array_unique([...$optional,...array_column($operations,'letter')]);
        }
        if ($grid['slug']==='vyvoz' && ($_GET['tripServiceSubtotals']??null)!=='1') {
            $subtotals=array_filter($grid['columns'],static fn(array $column): bool=>!empty($column['tripServiceSubtotal']));
            $optional=array_unique([...$optional,...array_column($subtotals,'letter')]);
        }
        if ($grid['slug']==='vyvoz' && ($_GET['tripObserverEdo']??null)!=='1' && in_array(WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,$columns,true)) {
            $optional[]=WORKSPACE_TRIP_OBSERVER_EDO_COLUMN;
        }
        $ezzInMain=!empty($grid['ezzInMain']);
        $ezzColumnSupported=($_GET['tripEzzColumn']??null)==='1';
        if ($ezzInMain && !$ezzColumnSupported) $optional[]='EZS';
        $optional=array_unique([...$optional,...array_intersect($columns,$legacySettlementColumns)]);
        if ($optional) {
            // Pages with an old column list can only change that list.
            foreach (['order'=>$columns,'pinned'=>[]] as $key=>$baseline) {
                if (!is_array($submitted[$key]??null)) continue;
                $current=$prior[$key]??$defaults['settings'][$key]??$baseline;
                $submitted[$key]=workspace_merge_legacy_column_list($submitted[$key],$current,$optional);
            }
            if (is_array($submitted['hidden']??null)) {
                $hidden=$prior['hidden']??$defaults['settings']['hidden']??$grid['defaultHiddenColumns']??[];
                $submitted['hidden']=array_values(array_merge(array_filter($submitted['hidden'],
                    static fn($column): bool=>!in_array($column,$optional,true)),array_intersect($hidden,$optional)));
            }
        }
        $settings=workspace_merge_preferences($patch!==null ? $prior : [],$submitted);
        if ($ezzInMain && (!empty($prior['_ezzPinConfigured']) || ($ezzColumnSupported && isset($submitted['pinned'])))) {
            $settings['_ezzPinConfigured']=true;
        }
        if ($patch===null) {
            foreach (['order','pinned','groupTripsByDate',...($editsDefaults && isset($grid['defaultHiddenColumns']) ? ['hidden'] : [])] as $key) {
                if (!array_key_exists($key,$settings) && array_key_exists($key,$prior)) $settings[$key]=$prior[$key];
            }
        }
        workspace_validate_preferences($settings,$columns);
        if (!empty($grid['carrierTemplate']) && isset($submitted['order'])) {
            $grid['columns']=workspace_carrier_register_order($grid,$submitted['order']);
            unset($settings['order']);
        }
        $layout=array_intersect_key($settings,workspace_layout_baseline($grid));
        if ($editsDefaults && $layout!==$defaults['settings']) {
            $defaults=['settings'=>$layout,'version'=>$defaults['version']+1,'columnOrderVersion'=>$orderVersion,
                'columnVisibilityVersion'=>$visibilityVersion];
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$layoutKey,wjson($defaults)]);
            workspace_event('grid.layout.changed',['layoutDefaultsKey'=>$layoutKey,'layoutDefaults'=>$defaults]);
        }
        $settings=($editsDefaults ? [] : $layout)+['_layoutOverrides'=>true];
        $colorPreset=($editsColorDefaults || !$hasPersonalColors) ? null : workspace_read_color_preset($userId);
        $defaultColorPreset=workspace_read_default_color_preset();
        $tripVatDisplay=workspace_trip_vat_display_preferences($grid,$userId,$vatChanges);
        if (array_key_exists('preset',$submitted)) {
            $chosen=$submitted['preset'];
            if (!in_array($chosen,['base','saturated','acid','night'],true)) {
                throw new ApiError('invalid_preferences','Неизвестный цветовой пресет.');
            }
            if ($editsColorDefaults) {
                $defaultColorPreset=['value'=>$chosen,'version'=>($defaultColorPreset['version']??0)+1];
                wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                    ['grid_color_preset_default',wjson($defaultColorPreset)]);
                workspace_event('grid.color_default.changed',['defaultColorPreset'=>$defaultColorPreset]);
            } else {
                workspace_role_matrix_require('colors.personal');
                $colorPreset=['value'=>$chosen,'version'=>($colorPreset['version']??0)+1];
                wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                    ['grid_color_preset_'.$userId,wjson($colorPreset)]);
            }
        }
        if (($colorPreset['version']??null)===0 && isset($previous['settings']['preset'])) {
            $settings['preset']=$previous['settings']['preset'];
        }
        if ($editsDefaults || $vatOnly) {
            $result=workspace_effective_preferences($grid,$previous,$defaults,$editsDefaults)+
                ['layoutDefaultsKey'=>$layoutKey,'colorPreset'=>$colorPreset,'defaultColorPreset'=>$defaultColorPreset,
                    'tripVatDisplay'=>$tripVatDisplay];
            if ($vatOnly) workspace_event('preferences.changed',['userId'=>$userId,'tableSlug'=>$grid['slug']]+$result);
            workspace_commit();
            return $result;
        }
        if ($canEditLayout && $defaults['version']===0) {
            // Freeze inherited legacy admin settings before the first separate personal write.
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=value',
                [$layoutKey,wjson($defaults)]);
        }
        $result = ['settings'=>$settings, 'version'=>$version+1];
        if ($orderVersion!==null) $result['columnOrderVersion']=$orderVersion;
        if ($visibilityVersion!==null) $result['columnVisibilityVersion']=$visibilityVersion;
        if (isset($grid['catalogId']) || isset($grid['directoryKey'])) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', [workspace_catalog_preferences_key($grid, $userId), wjson($result)]);
        } else {
            $stored=$visibilityVersion===null ? $settings : $settings+['_columnVisibilityVersion'=>$visibilityVersion];
            if (!empty($grid['resetLegacyPersonalLayout'])) $stored['_columnOrderVersion']=$orderVersion;
            wquery('INSERT INTO user_view_preferences(user_id,table_id,settings,version) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE settings=VALUES(settings),version=VALUES(version)', [$userId, $grid['id'], wjson($stored), $result['version']]);
        }
        $result=workspace_effective_preferences($grid,$result,$defaults,$editsDefaults)+
            ['layoutDefaultsKey'=>$layoutKey,'colorPreset'=>$colorPreset,'defaultColorPreset'=>$defaultColorPreset,
                'tripVatDisplay'=>$tripVatDisplay];
        workspace_event('preferences.changed', ['userId'=>$userId, 'tableSlug'=>$grid['slug']] + $result);
        workspace_commit();
        return $result;
    } catch (Throwable $error) {
        if (workspace_db()->inTransaction()) workspace_db()->rollBack();
        throw $error;
    }
}
