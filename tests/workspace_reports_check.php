<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/WorkspaceReports.php';

const REPORT_EVENTS=[
    [10,'Shared actor'], [20,'Shared actor'], [20,'Hidden-only actor'], [null,'General actor'],
];

function wquery(string $sql,array $ids): object {
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $byUser=str_contains($sql,'GROUP BY actor_name');
    $tableFilter="table_id IN ($placeholders)";
    $scope=$byUser ? 'table_id IS NULL'.($ids ? " OR $tableFilter" : '') : $tableFilter;
    if (!str_contains($sql,"WHERE $scope GROUP BY ")) {
        throw new RuntimeException('An aggregate did not apply the report visibility scope');
    }
    $counts=[];
    foreach (REPORT_EVENTS as [$id,$actor]) {
        if ($id===null ? !$byUser : !in_array($id,$ids,true)) continue;
        $key=$byUser ? $actor : $id;
        $counts[$key]=($counts[$key]??0)+1;
    }
    arsort($counts);
    $rows=[];
    foreach ($counts as $key=>$count) $rows[]=[$byUser ? 'name' : 'table_id'=>$key,'count'=>$count];
    return new class($rows) {
        public function __construct(private array $rows) {}
        public function fetchAll(): array {return $this->rows;}
    };
}

$regular=['id'=>10,'title'=>'Visible table','rowCount'=>3];
$hidden=['id'=>20,'title'=>'Restricted table','rowCount'=>4];
$idle=['id'=>30,'title'=>'Empty table','rowCount'=>0];
$restricted=workspace_reports([$regular,$idle]);
if ($restricted['tables']!==[$regular,$idle] || $restricted['totals']!==['tables'=>2,'rows'=>3,'changes'=>2]
    || array_column($restricted['byUser'],'count','name')!==['Shared actor'=>1,'General actor'=>1]
    || array_column($restricted['byTable'],'count','title')!==['Visible table'=>1,'Empty table'=>0]) {
    throw new RuntimeException('A report with a restricted table did not return exclusively visible changes');
}
$owner=workspace_reports([$regular,$hidden,$idle]);
if ($owner['totals']!==['tables'=>3,'rows'=>7,'changes'=>4]
    || array_column($owner['byUser'],'count','name')['Shared actor']!==2
    || array_column($owner['byTable'],'count','title')['Restricted table']!==2) {
    throw new RuntimeException('A report with all tables did not retain the full visible totals');
}
$empty=workspace_reports([]);
if ($empty!==['tables'=>[],'totals'=>['tables'=>0,'rows'=>0,'changes'=>1],
    'byUser'=>[['name'=>'General actor','count'=>1]],'byTable'=>[]]) {
    throw new RuntimeException('A report without visible tables did not preserve the table-independent event');
}
echo "Workspace report visibility passed\n";
