<?php
declare(strict_types=1);

function workspace_edo_operator_code(mixed $value): string {
    $code=is_string($value) ? strtoupper(trim($value)) : '';
    if (!preg_match('/^2[A-Z0-9]{2}$/D',$code)) {
        throw new ApiError('invalid_edo_operator_code','Укажите код из трёх символов, например 2BM.');
    }
    return $code;
}

function workspace_edo_operator_values(array $entry): array {
    return ['A'=>strtoupper($entry['normalized']),'B'=>$entry['name']];
}

function workspace_edo_operator_names(): array {
    static $names=null;
    return $names??=wquery("SELECT e.normalized,e.name FROM catalog_entries e
        JOIN catalogs c ON c.id=e.catalog_id WHERE c.kind='edo-operators' AND e.active=TRUE ORDER BY e.normalized"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
}

function workspace_edo_operator_assert_unused(string $code): void {
    $used=(int)wquery("SELECT COUNT(*) FROM catalog_entries e JOIN catalogs c ON c.id=e.catalog_id
        JOIN workspace_meta m ON m.`key`=CONCAT('carrier_details_',e.id)
        WHERE c.kind='carriers' AND NOT EXISTS (
            SELECT 1 FROM workspace_meta d WHERE d.`key`=CONCAT('catalog_deleted_client_',e.id))
        AND UPPER(LEFT(JSON_UNQUOTE(JSON_EXTRACT(m.value,'$.edoId')),3))=?", [strtoupper($code)])->fetchColumn();
    $parties=(int)wquery("SELECT COUNT(*) FROM catalog_entries e JOIN catalogs c ON c.id=e.catalog_id
        JOIN workspace_meta m ON m.`key`=CONCAT('edo_party_',e.id)
        WHERE c.kind='edo-counterparties' AND NOT EXISTS (
            SELECT 1 FROM workspace_meta d WHERE d.`key`=CONCAT('catalog_deleted_client_',e.id))
        AND (UPPER(LEFT(JSON_UNQUOTE(JSON_EXTRACT(m.value,'$.F')),3))=?
            OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(m.value,'$.operatorCode')))=?)",
        [strtoupper($code),strtolower($code)])->fetchColumn();
    if ($used || $parties) throw new ApiError('entry_in_use','Код используется в справочниках. Связанных записей — '.($used+$parties).'.',409);
}
