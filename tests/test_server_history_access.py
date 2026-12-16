import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


@unittest.skipUnless(shutil.which('php'), 'PHP is required for history policy checks')
class HistoryPolicyTest(unittest.TestCase):
    def test_carrier_kpp_uses_the_same_permission_in_history_as_in_the_directory(self):
        source = """
function workspace_role_matrix_can($permission): bool {
    return $permission==='trip.etrn' && $GLOBALS['allow'];
}
require $argv[1];
$details=['carrierDetails'=>['B'=>'7700000001','kpp'=>'770001001']];
$GLOBALS['allow']=false;
if (workspace_history_catalog_requisites($details)!==['carrierDetails'=>['B'=>'7700000001']]) exit(1);
if (workspace_history_catalog_requisites(null)!==null || workspace_history_catalog_requisites('text')!=='text') exit(2);
$GLOBALS['allow']=true;
if (workspace_history_catalog_requisites($details)!==$details || $details['carrierDetails']['kpp']!=='770001001') exit(3);
"""
        result = subprocess.run(
            ['php', '-r', source, str(ROOT / 'app/local-admin/src/WorkspaceHistoryAccess.php')],
            capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_trip_placement_is_projected_for_history_without_mutating_the_stored_value(self):
        source = """
function workspace_table($slug): array {
    $dateField=$slug==='international' ? 'C' : 'F';
    return ['columns'=>[['letter'=>$dateField],['letter'=>'V']]];
}
function workspace_vitrine_field_visible($column,$tableId): bool {
    return !in_array($column['letter'],['C','F'],true) || $GLOBALS['viewDate'];
}
require $argv[2];
require $argv[1];
$event=['table_id'=>4,'table_slug'=>'vyvoz'];
$original=['date'=>'2049-04-25','position'=>2,'draft'=>-2049042501,
    'nested'=>['day'=>'2049-04-25','target'=>'-2049042502','values'=>['F'=>'2049-04-25','V'=>'visible']],
    'rows'=>[101,-2049042503],'general'=>['draft'=>-25]];
$GLOBALS['viewDate']=false;
$limited=workspace_history_row_values($event,$original);
if ($limited!==['position'=>2,'nested'=>['values'=>['V'=>'visible']],'rows'=>[101],'general'=>['draft'=>-25]]) exit(1);
$GLOBALS['viewDate']=true;
if (workspace_history_row_values($event,$original)!==$original || $original['draft']!==-2049042501) exit(2);
$international=['table_id'=>5,'table_slug'=>'international'];
$move=['date'=>'2049-04-25','position'=>2];
$GLOBALS['viewDate']=false;
if (workspace_history_row_values($international,$move)!==['position'=>2]) exit(3);
$GLOBALS['viewDate']=true;
if (workspace_history_row_values($international,$move)!==$move) exit(4);
"""
        result = subprocess.run(
            ['php', '-r', source, str(ROOT / 'app/local-admin/src/WorkspaceHistoryAccess.php'),
             str(ROOT / 'app/local-admin/src/WorkspaceTripDates.php')],
            capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_reorder_uses_explicit_catalog_identity_and_role_matrix(self):
        source = """
final class Rows {
    public function __construct(private int $id) {}
    function fetchColumn(): string|false { return [12=>'clients',13=>'generic'][$this->id]??false; }
}
function wquery($sql,$args): Rows { return new Rows($args[0]); }
function workspace_role_matrix_rows(): array { return ['menu'=>[['catalog.clients'=>[]]]]; }
function workspace_role_matrix_can($permission): bool { return $permission!=='catalog.clients'; }
function workspace_catalog_directory_available($kind): bool {
    return $kind!=='clients' || workspace_role_matrix_can('catalog.clients');
}
function workspace_can($type,$id,$action,$table=null): bool { return true; }
require $argv[1];
$event=['category'=>'catalog-order','action'=>'reorder','column_label'=>'Порядок строк справочника'];
$entry=static fn($id)=>['position'=>2,'_historySource'=>['directory'=>'entries','catalogId'=>$id]];
if (workspace_history_catalog_visible($event,1,$entry(12))) exit(1);
if (!workspace_history_catalog_visible($event,1,$entry(13))) exit(2);
if (workspace_history_catalog_visible($event,1,$entry(99))) exit(3);
if (workspace_history_catalog_visible($event,1,2)) exit(4);
"""
        result = subprocess.run(
            ['php', '-r', source, str(ROOT / 'app/local-admin/src/WorkspaceHistoryAccess.php')],
            capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_posting_summaries_use_the_same_field_policy_in_history_routes(self):
        src = ROOT / 'app/local-admin/src'
        route = (src / 'Workspace.php').read_text(encoding='utf-8')
        history = route.split("$path==='/api/workspace/history'", 1)[1]
        history = history.split("json_response(['events'=>$events", 1)[0]
        self.assertTrue(
            'workspace_history_event($r,$fleetDocuments)' in history
            or '[$before,$after]=workspace_history_diadoc_posting_values($r,$before,$after);' in history
        )
        self.assertIn(
            'workspace_history_event($raw,$fleetDocuments,perService:true)',
            (src / 'WorkspaceTripCellHistory.php').read_text(encoding='utf-8'),
        )
        source = """
const WORKSPACE_TRIP_SERVICE_FIELDS=['BK'];
const WORKSPACE_TRIP_INVOICE_COLUMNS=['CW','CX','DL','DM','DA','DB'];
function workspace_table($slug): array {
    return ['columns'=>array_map(static fn($field)=>['letter'=>$field],
        [...WORKSPACE_TRIP_INVOICE_COLUMNS,'Y','BF','BK'])];
}
function workspace_vitrine_field_visible($column,$tableId): bool {
    return !in_array($column['letter'],$GLOBALS['hidden'],true);
}
function workspace_trip_invoice_field_allowed($field,$action,$tableId): bool {
    return !in_array($field,$GLOBALS['deniedInvoiceFields'],true);
}
function check(bool $valid): void {
    if (!$valid) throw new RuntimeException('Unexpected posting summary');
}
require $argv[1];
$event=['table_id'=>1,'table_slug'=>'vyvoz','category'=>'diadoc-rate-posting','field_key'=>null];
$public=['result'=>'posted','document'=>91,'serviceActor'=>'diadoc-carrier-autopost'];
$posted=['document'=>91,'serviceActor'=>'diadoc-carrier-autopost','total'=>70300,
    'lines'=>[['key'=>'transport','amountMinor'=>50000],['key'=>'idle','amountMinor'=>10300],
        ['key'=>'BF','amountMinor'=>10000]]];
$GLOBALS['deniedInvoiceFields']=[];
foreach (['CW','CX','Y','DL','DM','DA','DB','BF'] as $field) {
    $GLOBALS['hidden']=[$field];
    check(workspace_history_diadoc_posting_values($event,null,$posted)===[null,$public]);
}
$GLOBALS['hidden']=[];
check(workspace_history_diadoc_posting_values($event,null,$posted)===[null,$posted]);
$GLOBALS['deniedInvoiceFields']=['CX'];
check(workspace_history_diadoc_posting_values($event,null,$posted)===[null,$public]);
check(workspace_history_diadoc_posting_values(array_replace($event,['field_key'=>'CX']),null,$posted)===[null,$posted]);
check(workspace_history_diadoc_posting_values(array_replace($event,['category'=>'cell']),null,$posted)===[null,$posted]);
"""
        result = subprocess.run(
            ['php', '-r', source, str(src / 'WorkspaceHistoryAccess.php')],
            capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_virtual_sources_and_compound_fields_use_their_own_permission(self):
        source = """
final class ApiError extends RuntimeException {
    public function __construct(public int $httpStatus) { parent::__construct(); }
}
final class Rows {
    function fetchColumn(): int { return 44; }
    function fetchAll(): array { return [['id'=>44,'title'=>'Терминалы','kind'=>'terminals-main']]; }
}
function wquery($sql, $args=[]): Rows {
    if (!in_array($sql,['SELECT id,title,kind FROM catalogs','SELECT catalog_id FROM catalog_entries WHERE id=?'],true)) {
        throw new RuntimeException($sql);
    }
    return new Rows();
}
function workspace_trip_field_status_directories(): array {
    return ['P'=>['title'=>'Статусы водителя','directory'=>'driver-color-statuses']];
}
function workspace_order_status_require($directory,$action): void {
    $GLOBALS['statusChecks']++;
    if ($action!=='view' || !in_array($directory,['client-order-statuses','driver-color-statuses'],true)) {
        throw new RuntimeException('Unexpected status check');
    }
    if (!$GLOBALS['allow']) throw new ApiError(403);
}
function workspace_role_matrix_can($permission): bool { return $GLOBALS['allow']; }
function workspace_catalog_directory_available($kind): bool { return $kind==='terminals-main'; }
function workspace_can($type,$id,$action): bool { return $type==='catalog' && $id==='44' && $GLOBALS['allow']; }
function workspace_table($slug): array { return ['columns'=>[['letter'=>'B'],['letter'=>'V']]]; }
function workspace_vitrine_field_visible($column,$tableId): bool { return $column['letter']!=='B'; }
require $argv[1];
function check($passed): void { if (!$passed) throw new RuntimeException('Policy assertion failed'); }
$GLOBALS['allow']=false;
$GLOBALS['statusChecks']=0;
foreach (['Статусы клиентов','Статусы водителя'] as $label) {
    $event=['category'=>'catalog','column_label'=>$label,'table_id'=>null,'action'=>'create'];
    check(!workspace_history_catalog_visible($event,null,['id'=>44,'label'=>'example']));
}
$nameCollision=['category'=>'catalog','column_label'=>'Статусы клиентов','table_id'=>null,'action'=>'edit'];
check(!workspace_history_catalog_visible($nameCollision,null,['id'=>40,'name'=>'example']));
check(!workspace_history_catalog_visible($nameCollision,null,['id'=>40,'name'=>'example','_historyCatalogId'=>44]));
check($GLOBALS['statusChecks']===2);
$tariff=['category'=>'management','column_label'=>'Тарифы терминалов','table_id'=>null,'action'=>'import'];
check(!workspace_history_catalog_visible($tariff,null,['catalogId'=>44]));
$GLOBALS['allow']=true;
check(workspace_history_catalog_visible($tariff,null,['catalogId'=>44]));
check(workspace_history_catalog_visible($event,null,['id'=>44]));
check(workspace_history_row_values(['table_id'=>4,'table_slug'=>'vyvoz'],
    ['values'=>['B'=>'private','V'=>'visible'],'archived'=>false])===['values'=>['V'=>'visible'],'archived'=>false]);
"""
        result = subprocess.run(
            ['php', '-r', source, str(ROOT / 'app/local-admin/src/WorkspaceHistoryAccess.php')],
            capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(0, result.returncode, result.stderr)
