<?php
declare(strict_types=1);

$activeConnectionTab=$catalogGrid['dumpGroup'];
$connectionTabs=DATABASE_DUMP_GROUPS;
$dataTabsLabel='Виды резервных копий';
$connectionTabPath=static function(string $group) use ($directoryUrl,$systemLayout): string {
    return $directoryUrl.'?'.http_build_query(['group'=>$group]+($systemLayout ? ['layoutScope'=>'system'] : []));
};
require __DIR__.'/vitrine-connection-data-tabs.php';
if (($_GET['unavailable']??null)==='1'): ?>
<span hidden data-database-dump-unavailable></span>
<?php endif; ?>
