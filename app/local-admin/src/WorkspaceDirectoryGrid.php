<?php
declare(strict_types=1);

function vitrine_directory_requested(): ?string {
    if (!isset($_GET['catalog'])) return null;
    if ($_GET['catalog']==='contracts') {
        workspace_role_matrix_require('catalog.contracts');
        return 'contracts';
    }
    if (($_GET['catalog']==='entries' && ($_GET['discounts']??null)==='1')) return 'terminal-discounts';
    if ($_GET['catalog']==='entries') {
        $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id && $id===(int)(workspace_client_grid_catalog()['id']??0)) return 'clients';
    }
    if (!is_string($_GET['catalog']) || (!in_array($_GET['catalog'],['clients','employees','roles','flight-statuses','entries','integrations','terminal-discounts','crone','database-dumps','onec-data','kontur-data','diadoc-data'],true)
        && workspace_order_status_directory($_GET['catalog'])===null)) {
        throw new ApiError('not_found','Страница справочника не найдена.',404);
    }
    if ($_GET['catalog']==='integrations') {
        require_once __DIR__.'/WorkspaceIntegrationGrid.php';
        workspace_integration_require();
    } elseif (in_array($_GET['catalog'],['crone','database-dumps','onec-data','kontur-data','diadoc-data'],true)) {
        require_once __DIR__.'/WorkspaceCrone.php';
        crone_require_admin();
    }
    return $_GET['catalog'];
}

function workspace_directory_row_order_key(int|string $catalogId): string {
    return 'directory_excel_order_'.($catalogId==='client-order-statuses' || !$catalogId ? 'client_order_statuses' : $catalogId);
}

function workspace_directory_row_order(int|string $catalogId): array {
    return workspace_client_catalog_metadata(workspace_directory_row_order_key($catalogId));
}

function workspace_directory_order_entries(array $entries,int|string $catalogId): array {
    $order=workspace_directory_row_order($catalogId);
    if (!$order) return $entries;
    $position=array_flip($order);
    uasort($entries,static fn(array $left,array $right): int =>
        ($position[$left['id']]??PHP_INT_MAX)<=>($position[$right['id']]??PHP_INT_MAX));
    return $entries;
}

function workspace_directory_grid_model(string $directory): array {
    if ($directory==='contracts') {
        require_once __DIR__.'/WorkspaceContracts.php';
        return workspace_contracts_grid_model();
    }
    if ($directory==='database-dumps') {
        require_once __DIR__.'/WorkspaceDatabaseDumps.php';
        return database_dump_grid_model();
    }
    if ($directory==='diadoc-data') {
        require_once __DIR__.'/WorkspaceDiadocPages.php';
        return diadoc_data_model(diadoc_data_tab());
    }
    if ($directory==='onec-data') {
        require_once __DIR__.'/WorkspaceOnecPages.php';
        return onec_data_grid_model(onec_data_tab($_GET));
    }
    if ($directory==='kontur-data') {
        require_once __DIR__.'/WorkspaceKonturPages.php';
        if (kontur_data_tab($_GET)==='forwarding') {
            require_once __DIR__.'/WorkspaceDiadocPages.php';
            return diadoc_data_model('LogisticsForwardingOrder',true);
        }
        return kontur_data_grid_model();
    }
    if ($directory==='crone') {
        require_once __DIR__.'/WorkspaceCrone.php';
        return crone_grid_model();
    }
    if ($directory==='integrations') {
        require_once __DIR__.'/WorkspaceIntegrationGrid.php';
        return workspace_integration_grid_model();
    }
    if ($directory === 'terminal-discounts') {
        require_once __DIR__.'/WorkspaceTerminalTariffs.php';
        return workspace_terminal_tariff_discount_grid_model();
    }
    if ($directory === 'entries') return workspace_catalog_directory_model();
    if ($directory === 'clients') return workspace_client_grid_model();
    if ($directory === 'flight-statuses') {
        [$table] = workspace_flight_status_grid();
        $key = $directory.'-'.$table['slug'];
        return ['id'=>0,'directoryKey'=>$key,'slug'=>'catalog-'.$key,'sourceTable'=>$table['slug'],'title'=>'Статусы рейса',
            'columns'=>[['letter'=>'A','label'=>'Статус рейса'],['letter'=>'B','label'=>'Цвет']]];
    }
    if ($statusDirectory=workspace_order_status_directory($directory)) {
        workspace_order_status_require($directory,'view');
        return ['id'=>0,'directoryKey'=>$directory,'slug'=>'catalog-'.$directory,'title'=>$statusDirectory['title'],
            'columns'=>[['letter'=>'A','label'=>$statusDirectory['label']],['letter'=>'B','label'=>'Цвет']]];
    }
    $employees = $directory === 'employees';
    if ($employees) {
        workspace_employee_require_view_scope();
    } else workspace_require('system','roles','view');
    $labels = $employees ? ['A'=>'ФИО','B'=>'Логин','C'=>'Пароль','E'=>'Роль'] : ['A'=>'Роль'];
    $columns = [];
    foreach ($labels as $letter => $label) $columns[] = ['letter'=>$letter,'label'=>$label];
    return [
        'id'=>0, 'directoryKey'=>$directory, 'slug'=>'catalog-'.$directory,
        'title'=>$employees ? 'Учётные записи' : 'Роли', 'columns'=>$columns,
    ];
}

function workspace_directory_grid_data(string $directory,?array $requestedRows=null,bool $complete=false,bool $ignoreToolbar=false): array {
    if ($directory==='contracts') {
        require_once __DIR__.'/WorkspaceContracts.php';
        return workspace_contracts_grid_data($requestedRows,$complete,$ignoreToolbar);
    }
    if ($directory==='database-dumps') {
        require_once __DIR__.'/WorkspaceDatabaseDumps.php';
        return database_dump_grid_data($requestedRows,$complete,$ignoreToolbar);
    }
    if ($directory==='diadoc-data') {
        require_once __DIR__.'/WorkspaceDiadocPages.php';
        return diadoc_data_grid_data($requestedRows,$complete,$ignoreToolbar);
    }
    if ($directory==='onec-data') {
        require_once __DIR__.'/WorkspaceOnecPages.php';
        return onec_data_grid_data($_GET,$requestedRows,$complete);
    }
    if ($directory==='kontur-data') {
        require_once __DIR__.'/WorkspaceKonturPages.php';
        return kontur_data_grid_data($requestedRows,$complete,$ignoreToolbar);
    }
    if ($directory==='crone') {
        require_once __DIR__.'/WorkspaceCrone.php';
        return crone_grid_data($requestedRows,$complete,$ignoreToolbar);
    }
    if ($directory==='integrations') {
        require_once __DIR__.'/WorkspaceIntegrationGrid.php';
        return workspace_integration_grid_data($requestedRows,$complete,$ignoreToolbar);
    }
    if ($directory === 'terminal-discounts') {
        require_once __DIR__.'/WorkspaceTerminalTariffs.php';
        return workspace_terminal_tariff_discount_grid_data($requestedRows,$complete,$ignoreToolbar);
    }
    if ($directory === 'entries') return workspace_catalog_directory_data($requestedRows,$complete,$ignoreToolbar);
    if ($directory === 'clients') return workspace_client_grid_data($requestedRows,$complete,$ignoreToolbar);
    $model = workspace_directory_grid_model($directory);
    $employees = $directory === 'employees';
    $archive = ($_GET['archive'] ?? null) === '1';
    $search = !$ignoreToolbar && is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $flightStatuses = $directory === 'flight-statuses';
    $statusDirectory = workspace_order_status_directory($directory);
    $orderStatuses = $statusDirectory !== null || $flightStatuses;
    $canEditStatuses = false;
    $entries = $employees ? workspace_employee_visible_records(active: !$archive) : ($orderStatuses ? [] : workspace_employee_roles($archive));
    $palette = workspace_palette();
    if ($orderStatuses) {
        $colorOptions = workspace_directory_palette_options();
        $colorNames = array_column($palette,'name','fill');
        $entries = [];
        if ($flightStatuses) {
            [$table,$catalog] = workspace_flight_status_grid();
            $canEditStatuses = $catalog['id'] && workspace_role_matrix_can('status.edit') &&
                workspace_can('catalog',(string)$catalog['id'],'edit',$table['id']);
            $flightEntries = $archive && $catalog['id']
                ? wquery("SELECT id,name,color,revision FROM catalog_entries e WHERE catalog_id=? AND active=FALSE
                    AND NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('catalog_deleted_client_',e.id)) ORDER BY id",[$catalog['id']])->fetchAll()
                : ($archive ? [] : $catalog['statuses']);
            foreach ($flightEntries as $status) {
                $status['id'] = (int)$status['id'];
                $status['baseHash'] = workspace_flight_status_hash($catalog['id'],$status['id']);
                $entries[] = $status;
            }
        } else {
            $canEditStatuses = isset($statusDirectory['column'])
                ? workspace_trip_field_status_can(workspace_table('vyvoz'),$statusDirectory['column'],'edit')
                : workspace_can('system',$directory,'edit');
            foreach (workspace_client_order_statuses(false,$directory) as $code=>$status) {
                if (!empty($status['deleted']) || $status['active'] === $archive) continue;
                $entries[] = ['id'=>$status['id'],'name'=>$status['label'],'color'=>$status['color'],
                    'revision'=>$status['revision'],'baseHash'=>workspace_order_status_hash($directory,$code)];
            }
        }
    }
    if (!$archive) {
        $entries=workspace_directory_order_entries($entries,$flightStatuses ? (int)$catalog['id'] : $directory);
    }
    $scope = $employees ? workspace_employee_credential_scope() : null;
    $employeeViewScope = $employees ? ($scope ?? workspace_employee_view_scope()) : null;
    $canManageEmployees = in_array($scope,['superadmin','admin'],true);
    $roleChoices = array_column(workspace_employee_role_options($scope),'name');
    $canEdit = $employees ? $canManageEmployees : ($orderStatuses ? $canEditStatuses : workspace_directory_roles_editable());
    $rowIds = [];
    $rows = [];
    $requested = $requestedRows !== null ? array_fill_keys($requestedRows,true) : null;
    foreach ($entries as $entry) {
        $values = $employees ? workspace_employee_grid_values($entry) : ['A'=>$entry['name']];
        if ($orderStatuses) $values['B']=$colorNames[$entry['color']] ?? '';
        if ($search !== '' && mb_stripos(implode(' ',array_diff_key($values,['C'=>true])),$search) === false) continue;
        $id = $entry['id'];
        $rowIds[] = $id;
        if (!$complete && ($requested === null ? count($rows)>=100 : !isset($requested[$id]))) continue;
        $row = [
            'rowIndex'=>$id, 'rowLabel'=>count($rowIds), 'values'=>$values,
            'kinds'=>array_fill_keys(array_keys($values),'text'),
            'rowActions'=>$employees ? $scope!==null && workspace_employee_can_delete($scope,$entry) : $canEdit,
        ];
        if ($employees) {
            $row['baseHash'] = workspace_employee_revision($entry);
            if ($entry['active']) $row['employeeAccess'] = [
                'paused'=>$entry['accessPaused'],'editable'=>workspace_employee_can_set_access($employeeViewScope,$entry),
            ];
            $row['singleLine'] = ['A'=>true,'B'=>true,'C'=>true];
            $row['kinds']['C'] = 'password';
            foreach (array_keys($values) as $column) {
                $row['readOnly'][$column] = workspace_employee_grid_readonly($column,$scope,$entry) ?? '';
                $row['edits'][$column] = ['revision'=>$entry['authVersion']];
            }
            if ($row['readOnly']['E'] === '') {
                $row['choices']['E'] = $roleChoices;
                $row['requiredChoices']['E'] = true;
            }
        }
        if ($orderStatuses) {
            $row['orderFill'] = $entry['color'];
            $row['baseHash'] = $entry['baseHash'];
            $row['singleLine']['A'] = true;
            $row['edits'] = array_fill_keys(['A','B'],['revision'=>(int)$entry['revision']]);
            $row['choices']['B'] = $colorOptions;
            $row['requiredChoices']['B'] = true;
        }
        if ($directory === 'roles') $row['readOnly']['A'] = 'Название роли записывается при создании.';
        $rows[] = $row;
    }
    $catalogGrid = ['archive'=>$archive,'search'=>$search,'canEdit'=>$canEdit,
        'orderKey'=>$flightStatuses ? (int)$catalog['id'] : $directory,
        'draftFields'=>workspace_directory_draft_fields($directory,$roleChoices)];
    if ($employees) {
        $catalogGrid += ['canAdd'=>$roleChoices!==[] && workspace_role_matrix_can('users.create'),'draftRowCount'=>2,
            'canSetEmployeeAccess'=>!$archive && $employeeViewScope!==null && workspace_role_matrix_can('users.pause'),
            'canDelete'=>workspace_employee_can_manage_dispatchers($scope) && workspace_role_matrix_can('users.delete'),
            'canReorder'=>workspace_employee_can_reorder($scope),
            'passwordEdit'=>$scope!==null,'passwordEye'=>$scope==='superadmin'];
    }
    return [
        'table'=>$model, 'columns'=>$model['columns'], 'rows'=>$rows, 'rowIds'=>$rowIds,
        'palette'=>$palette, 'catalogGrid'=>$catalogGrid,
    ];
}


function workspace_directory_palette_options(): array {
    return array_map(static fn(array $color): array=>['value'=>$color['name'],'label'=>$color['name'],'color'=>$color['fill']],workspace_palette());
}

function workspace_directory_draft_fields(string $directory, array $roles = [], string $catalogKind = ''): array {
    $name = ['required'=>true,'type'=>'text'];
    $color = ['required'=>true,'type'=>'choice','choices'=>workspace_directory_palette_options()];
    if (workspace_order_status_directory($directory)!==null) return ['A'=>$name,'B'=>$color];
    $optionalAssignment = ['type'=>'text','required'=>true,'allowEmpty'=>true];
    return match ($directory) {
        'flight-statuses'=>['A'=>$name,'B'=>$color],
        'employees'=>['A'=>$name,'B'=>['required'=>true,'type'=>'email'],'C'=>['required'=>true,'type'=>'password'],
            'E'=>['required'=>true,'type'=>'choice','choices'=>$roles]],
        'clients'=>['A'=>$name,'B'=>$optionalAssignment]+array_fill_keys(array_keys(WORKSPACE_CLIENT_REQUISITE_LABELS),['type'=>'text']),
        'entries'=>match (true) {
            workspace_is_document_status_catalog($catalogKind)=>['A'=>$name,'B'=>array_replace($color,['required'=>false])],
            workspace_catalog_has_palette($catalogKind)=>['A'=>$name,'B'=>$color],
            $catalogKind==='container-types'=>['A'=>$name,'B'=>array_replace($color,['required'=>false]),
                'C'=>['type'=>'text','compactInput'=>'weight'],'D'=>array_replace($color,['required'=>false])]
                +array_fill_keys(array_keys(WORKSPACE_CONTAINER_DIMENSIONS),['type'=>'text','maxLength'=>7]),
            $catalogKind==='dropoff-points'=>['A'=>$name,'B'=>['type'=>'text','singleLine'=>false,'maxLength'=>1500],
                'C'=>['type'=>'text','singleLine'=>false,'maxLength'=>1500],'D'=>['type'=>'text','singleLine'=>false,'maxLength'=>6000]],
            $catalogKind==='edo-counterparties'=>['A'=>$name,'B'=>$name,'C'=>['type'=>'text'],'D'=>['type'=>'text'],
                'E'=>['type'=>'choice','choices'=>array_values(array_unique(workspace_edo_operator_names()))],'F'=>['type'=>'text']]
                +array_fill_keys(array_keys(workspace_edo_party_roles()),['type'=>'choice','choices'=>workspace_edo_party_role_choices()]),
            $catalogKind==='edo-operators'=>['A'=>$name,'B'=>$name],
            $catalogKind==='margin-rules'=>array_combine(array_keys(workspace_margin_rule_inputs()),array_map(static fn(string $kind,string $column): array=>array_replace($name,[
                'compactInput'=>$kind,'allowEmpty'=>$column!=='A']),
                workspace_margin_rule_inputs(),array_keys(workspace_margin_rule_inputs()))),
            $catalogKind==='carriers'=>['A'=>$name,'B'=>$optionalAssignment,'C'=>$optionalAssignment,
                'E'=>array_replace($optionalAssignment,['type'=>'choice','choices'=>workspace_carrier_logist_choices()]),
                'G'=>['type'=>'text','maxLength'=>1000],'H'=>['type'=>'text','maxLength'=>1000],
                'J'=>['type'=>'text','carrierKpp'=>true]],
            $catalogKind==='clients'=>workspace_directory_draft_fields('clients'),
            default=>['A'=>$name],
        },
        default=>['A'=>$name],
    };
}
