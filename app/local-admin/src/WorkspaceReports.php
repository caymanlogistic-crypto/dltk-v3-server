<?php
declare(strict_types=1);

function workspace_reports(array $tables): array {
    $tableIds=array_column($tables,'id');
    $visibleTables=$tableIds ? 'table_id IN ('.implode(',',array_fill(0,count($tableIds),'?')).')' : '';
    $scope='table_id IS NULL'.($tableIds ? ' OR '.$visibleTables : '');
    $byUser=wquery("SELECT actor_name AS name,COUNT(*) AS count FROM change_history
        WHERE $scope GROUP BY actor_name ORDER BY count DESC,name",$tableIds)->fetchAll();
    $counts=$tableIds ? array_column(wquery("SELECT table_id,COUNT(*) AS count FROM change_history
        WHERE $visibleTables GROUP BY table_id",$tableIds)->fetchAll(),'count','table_id') : [];
    $byTable=array_map(static fn(array $table): array=>[
        'title'=>$table['title'],
        'count'=>(int)($counts[$table['id']]??0),
    ],$tables);
    return [
        'tables'=>$tables,
        'totals'=>[
            'tables'=>count($tables),
            'rows'=>array_sum(array_column($tables,'rowCount')),
            'changes'=>array_sum(array_column($byUser,'count')),
        ],
        'byUser'=>$byUser,
        'byTable'=>$byTable,
    ];
}
