<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';

if (PHP_SAPI!=='cli' || $argc!==4 || $argv[3]!=='--apply' || !getenv('DLTK_CONFIG_FILE')) {
    fwrite(STDERR,"Usage: set DLTK_CONFIG_FILE and run php tools/import_terminal_official_requisites.php CATALOG_ID PRIVATE_JSON --apply\n");
    exit(2);
}

$catalogId=filter_var($argv[1],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$raw=@file_get_contents($argv[2]);
$requisites=$raw===false ? null : json_decode($raw,true);
if (!$catalogId || !is_array($requisites) || !$requisites) {
    fwrite(STDERR,"Provide a terminal catalog ID and a non-empty JSON object of requisites by INN.\n");
    exit(2);
}
foreach ($requisites as $inn=>$details) {
    $name=$details['name']??null;
    $kpp=$details['kpp']??null;
    if (!preg_match('/\A(?:[0-9]{10}|[0-9]{12})\z/',(string)$inn) || !is_string($name) ||
        mb_strlen($name)>1024 || preg_match('/[\x00-\x1F\x7F]/',$name) ||
        !is_string($kpp) || ($kpp!=='' && !preg_match('/\A[0-9]{9}\z/',$kpp)) ||
        (trim($name)==='' && $kpp==='')) {
        fwrite(STDERR,"Invalid INN, KPP or official name in the input.\n");
        exit(2);
    }
}

$kind=wquery('SELECT kind FROM catalogs WHERE id=?',[$catalogId])->fetchColumn();
if ($kind!=='terminals-main') {
    fwrite(STDERR,"The selected catalog is not the main terminal directory.\n");
    exit(2);
}
$value=wjson($requisites);
wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=?',
    ['terminal_official_requisites_'.$catalogId,$value,$value]);
printf("Saved official requisites for %d INNs in terminal catalog %d.\n",count($requisites),$catalogId);
