<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceInternationalAccess.php';

const WORKSPACE_ROLE_MATRIX_KEY = 'role_access_matrix_v1';
const WORKSPACE_ROLE_MATRIX_SENIOR = ['directory_senior_manager','directory_senior_logist'];
const WORKSPACE_ROLE_MATRIX_ADMIN = ['admin','superadmin'];

function workspace_role_matrix_roles(): array {
    return [
        'manager'=>'Менеджер', 'directory_senior_manager'=>'Старший менеджер',
        'logist'=>'Логист', 'directory_senior_logist'=>'Старший логист',
        'dispatcher'=>'Диспетчер', 'head'=>'Руководитель',
        'directory_analytics'=>'Аналитика', 'admin'=>'Админ', 'superadmin'=>'Суперадмин',
    ];
}

function workspace_role_matrix_rows(): array {
    $super=['superadmin'];
    $admin=WORKSPACE_ROLE_MATRIX_ADMIN;
    $senior=WORKSPACE_ROLE_MATRIX_SENIOR;
    $quick=[...$senior,...$admin];
    $accounts=[...$quick,'directory_analytics'];
    $technical=[...$quick,'directory_analytics'];
    $journal=['head','directory_analytics',...$admin];
    $activity=['head','directory_analytics',...$super];
    return [
        'menu'=>[
            'Автовывоз'=>[
                'trip.main'=>['Основное',null],
                'trip.etrn'=>['ЭТрН',$super],
                'trip.ezz'=>['ЭЗЗ',$super],
                'trip.ezz.prepare'=>['Подготовка черновика ЭЗЗ',$super],
                'trip.expenses'=>['Терминальные расходы',null],
                'trip.carrier-registers'=>['Реестры перевозчиков',['logist','directory_senior_logist',...$admin]],
                'trip.carrier-invoices'=>['Счета перевозчиков',$super],
                'trip.terminal-invoices.view'=>['Счета терминалов',$super],
                'trip.carrier-invoice-adjustments'=>['Согласованные превышения',$super],
                'trip.billing.view'=>['Выставление счетов',$super],
                'trip.settlements'=>['Взаиморасчёты с контрагентами',null],
            ],
            'Автовывоз · меню ячейки'=>[
                'trip.cell-history'=>['История ячейки',array_keys(workspace_role_matrix_roles())],
            ],
            'Автовывоз · меню строки'=>[
                'trip.row-menu.history'=>['История строки',null],
                'trip.row-menu.archive'=>['Переместить в архив',null],
                'trip.row-menu.grey'=>['Закрасить строку серым / Снять серую заливку',null],
                'trip.row-menu.delete'=>['Удалить строку',null],
                'trip.row-menu.restore'=>['Восстановить строку',null],
            ],
            'ИП'=>[
                'ip.reports.view'=>['Отчёты ИП',$super],
            ],
            'Сводный отчёт'=>[
                'analytics.view'=>['Сводный отчёт',['directory_analytics','superadmin']],
                'analytics.share'=>['Управлять доступом к разделам отчёта',['head','directory_analytics','superadmin']],
            ],
            'Система'=>[
                'users.view'=>['Учётные записи',[...$accounts,'head']],
                'roles.view'=>['Роли',['head','directory_analytics',...$admin]],
                'integrations.view'=>['Интеграции',$super],
                'diagnostics.view'=>['Производительность',$super],
                'activity.top'=>['Активность сотрудников',$activity],
            ],
            'Отображение данных'=>[
                'display.colors'=>['Цветовые пресеты',null],
                'display.lines'=>['Линии таблицы',null],
                'display.width'=>['Ширина блока',null],
                'display.system'=>['Настройки столбцов / Личные настройки столбцов',$super],
            ],
            'Статусы'=>[
                'status.trips'=>['Рейсы',null],
                'status.clients'=>['Клиенты',null],
                'status.slot'=>['Слот',null],
                'status.unload'=>['Выгрузка',null],
                'status.dropoff'=>['Сдача',null],
                'status.slot-application'=>['Слот/заявка',null],
                'status.driver'=>['Водитель',null],
                'status.carrier'=>['Перевозчик',null],
                'status.load-date'=>['Дата загрузки',null],
                'status.load-time'=>['Время загрузки',null],
                'status.container-number'=>['Номер КТК',null],
                'status.container-type'=>['Тип контейнера',null],
                'status.income'=>['Доход',null],
                'status.expense'=>['Расход',null],
                'status.orderer'=>['Заказчик',null],
                'status.consignee'=>['Грузополучатель',null],
                'status.assignment'=>['Поручения',null],
                'status.etrn'=>['ЭТрН',null],
                'status.etrn-signing'=>['Подписание ЭТРН',null],
            ],
            'Справочники'=>[
                'terminal.main'=>['Терминалы / Основное',null],
                'terminal.tariffs'=>['Терминалы / Тарифы',null],
                'terminal.discounts'=>['Терминалы / Скидки',null],
                'catalog.unload'=>['Точки выгрузки',null],
                'catalog.dropoff'=>['Точки сдачи',null],
                'catalog.margin'=>['Минимальная маржа',null],
                'catalog.carrier-register-template'=>['Шаблон реестра рейсов для перевозчика',null],
            ],
            'Контрагенты'=>[
                'catalog.clients'=>['Клиенты',null],
                'catalog.carriers'=>['Перевозчики',null],
                'catalog.edo-parties'=>['Контрагенты ЭДО',null],
            ],
            'Бухгалтерия'=>[
                'accounting.templates.view'=>['Шаблоны счетов',[...$senior,...$super]],
            ],
            'Тех. справочники'=>[
                'catalog.edo'=>['Операторы ЭДО',$technical],
                'catalog.container'=>['Типы контейнеров',$technical],
                'catalog.customs'=>['Режим',$technical],
            ],
            'Учётная запись'=>['account.logout'=>['Выйти',null]],
            'Страница журнала'=>[
                'journal.history'=>['Журнал изменений',$journal],
                'journal.catalogs'=>['Справочники',$journal],
                'journal.reports'=>['Сводные',$journal],
                'activity.journal'=>['Активность сотрудников',[...$activity,'admin']],
                'users.journal'=>['Учётные записи',$accounts],
            ],
        ],
        'actions'=>[
            'Рейсы'=>[
                'trip.quick'=>['Быстро править справочник из ячейки «Автовывоза»',$quick],
                'trip.delivered-terms'=>['Менять защищённые поля рейса «Сдан»',$senior,'После подтверждения. Статус, клиент, перевозчик и обе ставки.'],
                'trip.edit'=>['Редактировать обычные поля рейса',null],
                'trip.delivered-other'=>['Редактировать остальные поля рейса «Сдан»',null],
                'trip.archive'=>['Архивировать одиночный рейс',null],
                'trip.restore'=>['Восстанавливать рейс из архива',null],
                'trip.delete'=>['Удалять рейс или выделенные рейсы',null],
                'trip.invoices'=>['Вводить счета за перевозку и ТО',null],
                'trip.etrn.prepare'=>['Подготовить черновик Т1 ЭТрН',$super],
                'trip.carrier-invoice-allocate'=>['Распределять оплаты счетов перевозчиков',[]],
                'trip.carrier-invoice-accept'=>['Принимать счета перевозчиков с корректировкой',[]],
                'trip.carrier-invoice-prepare'=>['Формировать реестры перевозчиков и вводить реквизиты счёта',[]],
                'trip.carrier-invoice-review'=>['Сверять счета закреплённых перевозчиков',$super],
                'trip.carrier-invoice-payments'=>['Просматривать оплаты счетов перевозчиков',$super],
                'trip.terminal-invoices.approve'=>['Связывать рейсы и согласовывать счета терминалов',$super],
                'diadoc.rates.carriers'=>['Диадок · сверка и разнесение счетов перевозчиков',['logist','directory_senior_logist']],
                'diadoc.rates.terminals'=>['Диадок · сверка и разнесение счетов терминалов',['manager','directory_senior_manager']],
                'trip.billing.prepare'=>['Готовить счета клиентам',$super],
                'trip.billing.issue'=>['Выставлять счета клиентам',$super],
            ],
            'Справочники'=>[
                'catalog.edit'=>['Редактировать записи обычных справочников',null],
                'client-unload.edit'=>['Добавлять и править точки в окне «Клиенты»',null],
                'client-unload.delete'=>['Удалять точку в окне «Клиенты»',null],
                'tariffs.import'=>['Менять тарифы через загрузку Excel',[...$journal,...$senior]],
                'discounts.edit'=>['Добавлять и править скидки терминалов',[...$journal,...$senior]],
                'technical.edit'=>['Редактировать технические справочники',['dispatcher','head','directory_analytics',...$admin]],
                'status.edit'=>['Редактировать справочники статусов',null],
            ],
            'Настройки'=>[
                'display.personal'=>['Менять свою ширину, порядок, закрепление и видимость столбцов',null],
                'display.defaults'=>['Менять общие настройки столбцов',$super],
                'display.tariffs'=>['Менять ширину столбцов в матрице тарифов',$super],
                'colors.personal'=>['Выбирать личный цветовой пресет',null],
                'colors.default'=>['Задавать общий цветовой пресет',$super],
            ],
            'Учётные записи'=>[
                'users.all'=>['Видеть все учётные записи',['head','directory_analytics',...$super]],
                'users.scope'=>['Открывать учётные записи в своей области',$accounts],
                'users.create'=>['Создавать учётные записи',$accounts],
                'users.login'=>['Редактировать логины в своей области',$quick],
                'users.password'=>['Задавать пароли в своей области',$accounts],
                'users.pause'=>['Приостанавливать и возобновлять доступ',$accounts],
                'users.reorder'=>['Менять порядок строк учётных записей',$quick],
                'users.delete'=>['Удалять учётные записи в своей области',$quick],
                'users.archive'=>['Архивировать, восстанавливать и импортировать учётные записи',$admin],
            ],
            'Система'=>[
                'roles.edit'=>['Управлять списком ролей',$super],
                'integrations.edit'=>['Управлять интеграциями',$super],
            ],
        ],
    ];
}

function workspace_role_matrix_definitions(): array {
    static $definitions;
    if ($definitions!==null) return $definitions;
    $definitions=[];
    foreach (workspace_role_matrix_rows() as $groups) {
        foreach ($groups as $rows) $definitions+=$rows;
    }
    return $definitions;
}

function workspace_role_matrix_state(bool $refresh=false): array {
    static $state;
    if ($refresh || $state===null) {
        $stored=wquery('SELECT value FROM workspace_meta WHERE `key`=?',[WORKSPACE_ROLE_MATRIX_KEY])->fetchColumn();
        $state=$stored===false ? ['version'=>0,'overrides'=>[]] : json_decode($stored,true,512,JSON_THROW_ON_ERROR);
        $state['overrides']=array_intersect_key($state['overrides'],workspace_role_matrix_definitions());
    }
    return $state;
}

function workspace_role_matrix_value(string $permission,string $role,array $overrides): bool {
    $definition=workspace_role_matrix_definitions()[$permission]??null;
    if ($definition===null) throw new LogicException('Unknown role permission: '.$permission);
    if ($permission==='account.logout') return true;
    if (workspace_role_matrix_billing_locked($permission,$role)) return false;
    if (in_array($role,[WORKSPACE_INTERNATIONAL_LOGIST,WORKSPACE_INTERNATIONAL_GROUPAGE_LOGIST],true)) {
        return in_array($permission,['trip.main','trip.edit','status.trips','display.personal','display.colors',
            'display.lines','display.width','colors.personal'],true);
    }
    if ($role===WORKSPACE_INTERNATIONAL_SENIOR_MANAGER) {
        return workspace_international_senior_permission($permission)
            && workspace_role_matrix_value($permission,'directory_senior_manager',$overrides);
    }
    return $overrides[$permission][$role]??($role==='superadmin' || $definition[1]===null ||
        in_array($role,$definition[1],true));
}

function workspace_role_matrix_billing_locked(string $permission,string $role): bool {
    return $role!=='superadmin' && str_starts_with($permission,'trip.billing.');
}

function workspace_role_matrix_effective(string $permission,array $roles,array $overrides): bool {
    foreach ($roles as $role) {
        if (workspace_role_matrix_value($permission,$role,$overrides)) return true;
    }
    return false;
}

function workspace_role_matrix_can(string $permission): bool {
    $roles=workspace_current_role_codes();
    if (in_array($permission,['trip.etrn','trip.etrn.prepare'],true) && !in_array('superadmin',$roles,true)) return false;
    return workspace_role_matrix_effective($permission,$roles,workspace_role_matrix_state()['overrides']);
}

function workspace_trip_row_menu(bool $canEdit,bool $archive): array {
    $archiveAction=$archive ? 'restore' : 'archive';
    return [
        'history'=>workspace_role_matrix_can('journal.history') && workspace_role_matrix_can('trip.row-menu.history'),
        'archiveToggle'=>$canEdit && workspace_role_matrix_can('trip.'.$archiveAction)
            && workspace_role_matrix_can('trip.row-menu.'.$archiveAction),
        'grey'=>$canEdit && !$archive && workspace_role_matrix_can('trip.row-menu.grey'),
        'delete'=>$canEdit && workspace_role_matrix_can('trip.delete') && workspace_role_matrix_can('trip.row-menu.delete'),
    ];
}

function workspace_role_matrix_undo_delta(array $roles): array {
    $current=workspace_role_matrix_state()['overrides'];
    $legacy=[];
    foreach (['tariffs.import','discounts.edit'] as $permission) {
        $legacy[$permission]=array_fill_keys(['manager','logist','dispatcher'],true);
    }
    foreach (['catalog.edo','catalog.container','catalog.customs'] as $permission) {
        $legacy[$permission]=array_fill_keys(['dispatcher','head'],true);
    }
    $delta=[];
    foreach ($current+$legacy as $permission=>$_) {
        if (str_starts_with($permission,'trip.row-menu.')) continue;
        $allowed=workspace_role_matrix_effective($permission,$roles,$current);
        if ($allowed!==workspace_role_matrix_effective($permission,$roles,$legacy)) $delta[$permission]=$allowed;
    }
    ksort($delta);
    return $delta;
}

function workspace_role_matrix_require(string $permission): void {
    if (!workspace_role_matrix_can($permission)) throw new ApiError('forbidden','Для этого действия нет доступа.',403);
}

function workspace_role_matrix_status(string $directory): ?string {
    return [
        'client-order-statuses'=>'status.clients', 'slot-color-statuses'=>'status.slot',
        'unload-color-statuses'=>'status.unload', 'dropoff-color-statuses'=>'status.dropoff',
        'slot-application-color-statuses'=>'status.slot-application',
        'driver-color-statuses'=>'status.driver', 'carrier-color-statuses'=>'status.carrier',
        'load-date-color-statuses'=>'status.load-date', 'load-time-color-statuses'=>'status.load-time',
        'container-number-color-statuses'=>'status.container-number', 'container-type-color-statuses'=>'status.container-type',
        'income-color-statuses'=>'status.income', 'expense-color-statuses'=>'status.expense',
        'orderer-color-statuses'=>'status.orderer', 'consignee-color-statuses'=>'status.consignee',
        'flight-statuses'=>'status.trips', 'assignment-statuses'=>'status.assignment',
        'etrn-statuses'=>'status.etrn', 'etrn-signing-statuses'=>'status.etrn-signing',
    ][$directory]??null;
}

function workspace_role_matrix_catalog(string $kind): ?string {
    return workspace_role_matrix_status($kind)??[
        'terminals-main'=>'terminal.main', 'unload-points'=>'catalog.unload',
        'dropoff-points'=>'catalog.dropoff', 'margin-rules'=>'catalog.margin',
        'carrier-register-template'=>'catalog.carrier-register-template',
        'clients'=>'catalog.clients', 'carriers'=>'catalog.carriers',
        'edo-counterparties'=>'catalog.edo-parties',
        'edo-operators'=>'catalog.edo', 'container-types'=>'catalog.container',
        'trip-customs-modes'=>'catalog.customs', 'status'=>'status.trips',
    ][$kind]??null;
}

function workspace_role_matrix_trip_view(string $view): string {
    return match ($view) {
        'etrn'=>'trip.etrn',
        'ezz'=>'trip.ezz',
        'terminal-expenses'=>'trip.expenses', 'counterparty-settlements'=>'trip.settlements',
        'client-billing'=>'trip.billing.view', default=>'trip.main',
    };
}

function workspace_role_matrix_journal(string $section): ?string {
    return ['history'=>'journal.history','reports'=>'journal.reports','catalogs'=>'journal.catalogs'][$section]??null;
}

function workspace_role_matrix_is_admin(): bool {
    return (runtime_config()['ROLE_MATRIX_EDITOR_ENABLED']??'1')==='1' &&
        in_array('superadmin',workspace_current_role_codes(),true);
}

function workspace_role_matrix_save(array $body): array {
    if (!workspace_role_matrix_is_admin()) throw new ApiError('forbidden','Права настраивает суперадмин.',403);
    $changes=$body['changes']??null;
    $version=$body['version']??null;
    if (!is_int($version) || !is_array($changes)) throw new ApiError('invalid_permissions','Проверьте настройки прав.');
    $roles=workspace_role_matrix_roles();
    $definitions=workspace_role_matrix_definitions();
    foreach ($changes as $permission=>$values) {
        if (!isset($definitions[$permission]) || $permission==='account.logout' || !is_array($values)) {
            throw new ApiError('invalid_permissions','Неизвестное право.');
        }
        foreach ($values as $role=>$value) {
            if (!isset($roles[$role]) || !is_bool($value)) throw new ApiError('invalid_permissions','Неизвестная роль или отметка.');
            if ($value && workspace_role_matrix_billing_locked($permission,$role)) {
                throw new ApiError('forbidden','Выставление счетов доступно только суперадмину.',403);
            }
        }
    }
    $_SERVER['DLTK_UNDO_REQUEST']=true;
    return workspace_transaction(static function () use ($version,$changes,$roles,$definitions): array {
        $state=workspace_role_matrix_state(true);
        if ($state['version']!==$version) {
            throw new ApiError('permission_conflict','Права изменились в другом окне. Обновите страницу перед повторным сохранением.',409);
        }
        $overrides=$state['overrides'];
        $changed=[];
        foreach ($changes as $permission=>$values) foreach ($values as $role=>$value) {
            $old=workspace_role_matrix_value($permission,$role,$overrides);
            if ($value===$old) continue;
            if ($value===workspace_role_matrix_value($permission,$role,[])) {
                unset($overrides[$permission][$role]);
                if (!$overrides[$permission]) unset($overrides[$permission]);
            } else {
                $overrides[$permission][$role]=$value;
            }
            $changed[]=[$permission,$role,$old,$value];
        }
        if (!$changed) return ['version'=>$version];
        $next=['version'=>$version+1,'overrides'=>$overrides];
        wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
            [WORKSPACE_ROLE_MATRIX_KEY,wjson($next)]);
        foreach ($changed as [$permission,$role,$before,$after]) {
            workspace_audit(['category'=>'management','label'=>'Права доступа','action'=>'edit',
                'before'=>['permission'=>$definitions[$permission][0],'role'=>$roles[$role],'allowed'=>$before],
                'after'=>['permission'=>$definitions[$permission][0],'role'=>$roles[$role],'allowed'=>$after]]);
        }
        workspace_event('roles.permissions.changed',['version'=>$next['version']]);
        return ['version'=>$next['version']];
    });
}
