<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceFleetPhones.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceUnloadPoints.php';

function check_trip_lookup(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

// The search fixture has no database. Reject extra directory reads and any
// request for phone data when L is hidden.
function wquery(string $sql,array $args=[]): object {
    global $readContacts;
    if (str_contains($sql,'FROM unload_point_contacts') && !str_contains($sql,'JOIN unload_points')) {
        check_trip_lookup($readContacts && $args===[8],'Extra phones require L and a point with multiple contacts');
        $rows=[['entry_id'=>8,'phone'=>'+79990001235','phone_extension'=>'007','original'=>'']];
    } else {
        check_trip_lookup($args===[42] && str_contains($sql,'e.catalog_id=?') &&
            str_contains($sql,'NOT EXISTS') && str_contains($sql,'catalog_deleted_client_'),'Catalog and deletion scope');
        check_trip_lookup(!str_contains($sql,'e.active') && !str_contains($sql,'ORDER BY') &&
            !str_contains($sql,'JOIN catalog_entries client'),'Historical points should not need active clients or sorting');
        check_trip_lookup(str_contains($sql,'unload_point_contacts')===$readContacts,'Contact lookup must follow L visibility');
        $rows=[['id'=>8,'address'=>'Линия 8'],['id'=>3,'address'=>'Линия 3']];
        if ($readContacts) {
            $rows[0]+=['contact_name'=>'Диспетчер','phone'=>'+79990001234','phone_extension'=>'002',
                'email'=>'','original'=>'','contact_count'=>2];
            $rows[1]+=['contact_name'=>null,'phone'=>null,'phone_extension'=>null,
                'email'=>null,'original'=>'','contact_count'=>0];
        }
    }
    return new class($rows) extends ArrayIterator {
        public function fetchAll(): array {return $this->getArrayCopy();}
    };
}

$selection=[['pointId'=>3,'redirected'=>true],['pointId'=>99,'redirected'=>false],['pointId'=>8,'redirected'=>false]];
foreach ([false,true] as $readContacts) {
    $points=workspace_trip_search_unload_points(42,$readContacts);
    $phones=$readContacts ? workspace_unload_additional_phones($points) : [];
    $view=workspace_trip_unload_view($selection,$points,$phones,$readContacts);
    check_trip_lookup(array_keys($points)===[8,3] && $view['value']==="1. ПЕРАДР Линия 3\n2. Линия 8",
        'Selection order, redirection or missing point changed');
    if (!$readContacts) {
        check_trip_lookup($view['contact']==='' && array_keys($points[8])===['id','address'],'Address-only view leaked contact data');
        continue;
    }
    $contact=workspace_unload_trip_contact($points[8],$phones[8]);
    check_trip_lookup(str_contains($contact,'Диспетчер') && str_contains($contact,'доб. 002') &&
        str_contains($contact,'доб. 007') && $view['contact']==="1. —\n2. ".$contact,'Single and multiple contacts diverged');
}
echo "Trip search unload lookups OK\n";
