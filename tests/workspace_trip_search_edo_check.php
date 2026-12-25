<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceEdoCounterparties.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCarrierDirectory.php';

function check_trip_edo(bool $ok,string $context): void {
    if (!$ok) throw new RuntimeException($context);
}

function workspace_edo_operator_names(): array {return ['2bm'=>'Operator','2zz'=>'Legacy'];}

// Simulate the full catalog, including an inactive entry, one without metadata and
// one removed from the ordered picker but still referenced by an earlier trip.
$reads=0;
$entries=[
    ['id'=>6,'name'=>'A','active'=>1,'profile'=>'{"B":"0000012345","operatorCode":"2bm","I":"Да"}','deleted'=>0],
    ['id'=>7,'name'=>'B','active'=>0,'profile'=>'{"F":"2ZZ-SAMPLE","J":"Да"}','deleted'=>0],
    ['id'=>8,'name'=>'C','active'=>1,'profile'=>null,'deleted'=>0],
    ['id'=>9,'name'=>'D','active'=>1,'profile'=>'{"B":"4321","operatorCode":"2zz"}','deleted'=>1],
];
function wquery(string $sql,array $args): object {
    global $reads,$entries;
    $reads++;
    check_trip_edo(count($args)===1 && str_contains($sql,'WHERE e.catalog_id=?'),'Catalog constraint');
    if (str_contains($sql,'LEFT JOIN workspace_meta')) {
        check_trip_edo(str_contains($sql,'catalog_deleted_client_') && str_contains($sql,'ORDER BY e.name,e.id'),
            'Ordered directory must check deletions and sort by name and ID');
        $rows=array_filter($entries,static fn(array $entry): bool=>!$entry['deleted'] || str_contains($sql,'AS deleted'));
    } else {
        $rows=[];
        foreach ($entries as $entry) if ($entry['profile']!==null) $rows[]=['id'=>$entry['id'],'value'=>$entry['profile']];
    }
    return new class($rows) {
        public function __construct(private array $rows) {}
        public function fetchAll(): array {return $this->rows;}
    };
}

$directory=workspace_trip_ordered_party_directory(26,prefetchProfiles:true);
$profiles=workspace_edo_party_profiles(26);
check_trip_edo($reads===1 && array_keys($directory)===[6,7,8] && array_keys($profiles)===[6,7,9],
    'One read must preserve both representations');
check_trip_edo($directory[6]['label']===workspace_edo_party_label('A',$profiles[6]) && !$directory[7]['active'] &&
    $directory[7]['roles']===['J'=>'Да'] && $directory[8]['label']==='C','Historical, inactive and absent profiles');
check_trip_edo(workspace_trip_ordered_party_operators([6,9,7],$directory)==='Operator · — · Legacy' &&
    array_map('workspace_edo_party_operator',$profiles)===[6=>'Operator',7=>'Legacy',9=>'Legacy'],
    'Ordered placeholders and direct operators must remain distinct');
check_trip_edo(workspace_trip_ordered_party_directory(26)===$directory && $reads===1,'Warm directory was read again');

$entries[0]['profile']='{"B":"0000098765"}';
check_trip_edo(workspace_edo_party_profiles(26,fresh:true)[6]['B']==='0000098765' &&
    workspace_trip_ordered_party_directory(26,fresh:true)[6]['operator']==='' && $reads===3,'Fresh reads must bypass cached values');
check_trip_edo(workspace_trip_ordered_party_directory(27)[6]['operator']==='' && $reads===4,'Ordinary directory or catalog isolation');
check_trip_edo(workspace_edo_party_profiles(27)[9]['B']==='4321' && $reads===5,'Standalone profile fallback');
echo "Trip search EDO lookups OK\n";
