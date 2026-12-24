<?php
declare(strict_types=1);

const WORKSPACE_ETRN_STATUS_CATALOG='etrn-auto-statuses';
const WORKSPACE_ETRN_STATUS_TITLE='ЭТРН (А)';
const WORKSPACE_ETRN_STATUS_DEFAULTS=[
    'draft'=>['Черновик','Жёлтый'],
    'checking'=>['На проверке','Оранжевый'],
    'waiting-driver'=>['Ждём водителя','Синий'],
    'waiting-carrier'=>['Ждём перевозчика','Синий'],
    'waiting-consignee'=>['Ждём получателя','Синий'],
    'readdressing'=>['Переадресовка','Синий'],
    'partial'=>['Частичная приёмка','Оранжевый'],
    'completed'=>['Завершена','Зелёный'],
    'reception-rejected'=>['Отказ в приёме','Красный'],
    'delivery-rejected'=>['Отказ в приёмке','Красный'],
    'signature-error'=>['Ошибка подписи','Красный'],
    'revoked'=>['Аннулирована','Красный'],
    'draft-deleted'=>['Черновик удалён','Красный'],
    'observed'=>['Статус уточняется','Серый'],
];

function workspace_trip_etrn_status_entries(): array {
    static $entries;
    return $entries??=array_column(wquery(
        'SELECT e.normalized,e.name,e.color FROM catalog_entries e JOIN catalogs c ON c.id=e.catalog_id
        WHERE c.kind=? AND e.active=TRUE ORDER BY e.id',[WORKSPACE_ETRN_STATUS_CATALOG]
    )->fetchAll(),null,'normalized');
}

function workspace_trip_etrn_status_display(string $code,string $title,array $entries=[]): array {
    [$name,$group]=WORKSPACE_ETRN_STATUS_DEFAULTS[$code];
    $entry=$entries[$code]??[];
    $fill=$entry['color']??workspace_directory_color($group);
    return ['label'=>($entry['name']??$name).($title!=='' ? ' · '.$title : ''),'fill'=>$fill];
}
