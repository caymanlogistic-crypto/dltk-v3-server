<?php
declare(strict_types=1);

function workspace_carrier_register_template(): never {
    if ($_SERVER['REQUEST_METHOD']!=='GET') throw new ApiError('method','Метод не поддерживается.',405);
    $model=workspace_catalog_directory_model();
    if ($model['catalogKind']!=='carrier-register-template') {
        throw new ApiError('not_found','Шаблон реестра не найден.',404);
    }

    $id=$model['catalogId'];
    $stmt=wquery("SELECT e.id,e.name,fields.value AS fields,row_order.value AS row_order
        FROM catalog_entries e
        LEFT JOIN workspace_meta fields ON fields.key=CONCAT('carrier_register_template_fields_',e.catalog_id)
        LEFT JOIN workspace_meta row_order ON row_order.key=CONCAT('directory_excel_order_',e.catalog_id)
        WHERE e.catalog_id=? AND e.active=TRUE ORDER BY e.name,e.id",[$id]);
    $entries=$stmt->fetchAll();
    if (!$entries) throw new ApiError('empty_template','Добавьте в шаблон хотя бы один столбец.',422);

    $order=array_flip(json_decode($entries[0]['row_order']??'[]',true));
    $fields=json_decode($entries[0]['fields']??'{}',true);
    usort($entries,static fn(array $a,array $b): int=>
        ($order[$a['id']]??PHP_INT_MAX)<=>($order[$b['id']]??PHP_INT_MAX));
    json_response(['columns'=>array_map(static fn(array $entry): array=>[
        'label'=>$entry['name'],
        'field'=>$fields[$entry['id']]??null,
    ],$entries)]);
}
