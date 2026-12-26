<?php
declare(strict_types=1);

const WORKSPACE_EZZ_STATUS_CATALOG='ezz-statuses';
const WORKSPACE_EZZ_STATUS_TITLE='ЭЗЗ (А)';
const WORKSPACE_EZZ_DISCREPANCY_FIELDS=['tractor'=>'Тягач','trailer'=>'ПП','driver'=>'Водитель'];
const WORKSPACE_EZZ_STATUS_DEFAULTS=[
    'saving'=>['Сохраняем черновик','Жёлтый'],
    'draft'=>['Черновик в Диадоке','Жёлтый'],
    'sending'=>['Проверяем отправку ЭЗЗ','Оранжевый'],
    'sent'=>['Передана перевозчику','Синий'],
    'accepted'=>['Подписана перевозчиком','Зелёный'],
    'rejected'=>['Отклонена перевозчиком','Красный'],
    'replacement'=>['Замена','Красный'],
    'discrepancy'=>['Расхождение','Оранжевый'],
    'annulled'=>['Аннулирована','Красный'],
    'accepted_partial'=>['Подписана с разногласиями','Оранжевый'],
    'signature_error'=>['Ошибка подписи','Красный'],
    'revocation_pending'=>['На аннулировании','Оранжевый'],
    'needs_review'=>['Нужна сверка','Оранжевый'],
    'observed'=>['Статус уточняется','Серый'],
    'archived'=>['Оформлена в архиве','Серый'],
    'cancelled'=>['Рейс отменён','Красный'],
    'no_carrier'=>['Выберите перевозчика','Красный'],
    'no_date'=>['Укажите дату загрузки','Красный'],
    'no_container'=>['Укажите контейнер','Красный'],
    'prepare'=>['Подготовить черновик',null],
    'preview'=>['Предпросмотр ЭЗЗ',null],
    'offline'=>['Испытательный контур не подключён','Красный'],
    'no_access'=>['Нет права на подготовку','Красный'],
    'preparing'=>['Подготовка черновика',null],
    'sending_now'=>['Отправка ЭЗЗ…',null],
];

function workspace_ezz_status_entries(): array {
    static $entries;
    return $entries??=array_column(wquery(
        'SELECT e.normalized,e.name,e.color FROM catalog_entries e JOIN catalogs c ON c.id=e.catalog_id
        WHERE c.kind=? AND e.active=TRUE ORDER BY e.id',[WORKSPACE_EZZ_STATUS_CATALOG]
    )->fetchAll(),null,'normalized');
}

function workspace_ezz_status_label(?string $code,?array $entries=null): ?string {
    if ($code===null || !isset(WORKSPACE_EZZ_STATUS_DEFAULTS[$code])) return null;
    return ($entries??workspace_ezz_status_entries())[$code]['name']??WORKSPACE_EZZ_STATUS_DEFAULTS[$code][0];
}

function workspace_ezz_status_caption(?string $code,array $discrepancy=[]): ?string {
    if ($code==='client_vehicle') return '—';
    $label=workspace_ezz_status_label($code);
    if ($code!=='discrepancy') return $label;
    $listed=array_intersect_key(WORKSPACE_EZZ_DISCREPANCY_FIELDS,array_fill_keys($discrepancy,true));
    return $listed ? $label.' · '.implode(', ',$listed) : $label;
}

function workspace_ezz_status_color(?string $code,?array $archive=null,?array $entries=null): ?string {
    if ($code==='archived') $code=workspace_ezz_archive_status($archive??[]);
    if ($code===null || !isset(WORKSPACE_EZZ_STATUS_DEFAULTS[$code])) return null;
    $entry=($entries??workspace_ezz_status_entries())[$code]??null;
    if ($entry!==null) return $entry['color'];
    static $palette;
    $group=WORKSPACE_EZZ_STATUS_DEFAULTS[$code][1];
    if ($group===null) return null;
    $palette??=array_column(workspace_palette(),'fill','name');
    return $palette[$group]??null;
}
