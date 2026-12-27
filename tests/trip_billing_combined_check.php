<?php
declare(strict_types=1);

// Only an in-memory OData fixture. No HTTP, database, or integration credentials.
require_once __DIR__.'/trip_billing_live_check.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceOnecSync.php';

final class PackageOnecFixture {
    public array $documents=[];
    public array $writes=[];
    public ?string $lose=null;
    public ?string $stale=null;
    public ?string $changeAmount=null;
    public ?string $noVersion=null;
    public ?string $changeVersionAfterWrite=null;
    public ?Closure $beforeDelete=null;
    public array $numbers=[];
    private int $clock=0;

    public function __invoke(string $method,string $url,?array $payload=null,?string $version=null): array {
        $path=rawurldecode(parse_url($url,PHP_URL_PATH));
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        $filter=$query['$filter']??null;
        if ($filter!==null) {
            preg_match("/'([a-f0-9-]{36})'/",$filter,$match);
            $ref=$match[1];
            $basis=str_contains($path,'_ДокументыОснования');
            $results=[];
            foreach ($this->documents as $candidate=>$row) {
                if (str_starts_with($filter,'Ref_Key eq') && $row['Ref_Key']===$ref) $results[]=['Ref_Key'=>$ref];
                if (str_starts_with($filter,'СчетНаОплатуПокупателю_Key eq') && ($row['СчетНаОплатуПокупателю_Key']??null)===$ref) {
                    $results[]=['Ref_Key'=>$candidate];
                }
                if (str_starts_with($filter,'ДокументОснование eq') && ($row['ДокументОснование']??null)===$ref) {
                    $results[]=['Ref_Key'=>$candidate]+($basis ? $row['ДокументыОснования'][0] : $row);
                }
            }
            return ['http'=>200,'data'=>['value'=>$results]];
        }
        preg_match("/\(guid'([a-f0-9-]{36})'\)/",$path,$found);
        $ref=$found[1]??null;
        if ($method==='GET') {
            return isset($this->documents[$ref]) ? ['http'=>200,'data'=>$this->documents[$ref]] : ['http'=>404,'data'=>[]];
        }
        $kind=null;
        foreach (TRIP_BILLING_PACKAGE_ENTITIES as $key=>$name) {
            if (str_contains($path,$name)) $kind=$key;
        }
        billing_check($kind!==null,'Fixture saw unknown OData entity');
        $step=match (true) {
            $method==='DELETE'=>'delete',
            $method==='PATCH'=>'patch',
            str_ends_with($path,'/Post')=>'post',
            str_ends_with($path,'/Unpost')=>'unpost',
            default=>'create',
        };
        $op="$kind.$step";
        $this->writes[]=$op;
        if ($this->stale===$op) return ['http'=>412,'data'=>[]];
        if ($step==='create') {
            billing_check($method==='POST' && !array_key_exists('Number',$payload),'1C allocates its own number');
            $ref=$payload['Ref_Key'];
            billing_check(!isset($this->documents[$ref]),'Duplicate create attempt');
            $data=$payload+['Posted'=>false,'DeletionMark'=>false,'Number'=>$this->numbers[$kind]??'00БП-007676',
                'ConfigurationField'=>'Verified 1C defaults'];
            if ($kind==='upd' && $data['ДокументыОбОтгрузке'][0]['НомерДокумента']==='00БП-007676') {
                $data['ДокументыОбОтгрузке'][0]['НомерДокумента']='7676';
            }
        } else {
            $data=$this->documents[$ref];
            billing_check($version===$data['DataVersion'],'Mutation must use the previously verified 1C version');
            if ($step==='delete') {
                billing_check(!$data['Posted'],'Only an unposted document can be deleted');
                if ($this->beforeDelete!==null) ($this->beforeDelete)($ref,$this);
                foreach ($this->documents as $linked) {
                    if (($linked['СчетНаОплатуПокупателю_Key']??null)===$ref || ($linked['ДокументОснование']??null)===$ref) {
                        return ['http'=>409,'data'=>[]];
                    }
                }
                unset($this->documents[$ref]);
            } elseif ($step==='patch') {
                $data=array_replace($data,$payload);
            } else {
                $data['Posted']=$step==='post';
            }
        }
        if ($step!=='delete') {
            if ($this->changeAmount===$op) {
                $data['СуммаДокумента']=12345.67;
                $data['Услуги'][0]['Сумма']=12345.67;
            }
            $data['DataVersion']=base64_encode(pack('V',++$this->clock));
            $this->documents[$ref]=$data;
        }
        if ($this->lose===$op) {
            $this->lose=null;
            throw new RuntimeException('fixture lost response');
        }
        if ($this->changeVersionAfterWrite===$op && $step!=='delete') {
            $this->documents[$ref]['DataVersion']=base64_encode(pack('V',++$this->clock));
        }
        return match ($step) {
            'create'=>['http'=>201,'data'=>$data],
            'patch'=>['http'=>200,'data'=>$data],
            'delete'=>['http'=>204,'data'=>[]],
            default=>['http'=>200,'data'=>[],'etag'=>$this->noVersion===$op ? null : $data['DataVersion']],
        };
    }
}

$base='https://package.example.invalid/odata/standard.odata/';
$request='00000000-0000-4000-8000-000000000033';
$upd=trip_billing_package_ref($request,'upd');
$invoice=trip_billing_demo_onec_payload($request,'2026-01-01T00:00:00',$details,true);
$account='00000000-0000-4000-8000-000000000044';
$profile=['header'=>array_fill_keys(['СчетУчетаРасчетовСКонтрагентом_Key','СчетУчетаРасчетовПоАвансам_Key',
    'БанковскийСчетОрганизации_Key'],$account),'items'=>[]];
foreach ($invoice['Товары'] as $line) {
    $profile['items'][$line['Номенклатура']]=array_fill_keys(['СчетДоходов_Key','СчетРасходов_Key',
        'СчетУчетаНДСПоРеализации_Key','Субконто'],$account);
}
$sale=trip_billing_package_sale($invoice,trip_billing_package_ref($request,'sale'),$profile);
billing_check($sale['СчетНаОплатуПокупателю_Key']===$request && $sale['Услуги'][0]['СчетНаОплатуПокупателю_Key']===$request,
    'Sale and services link to the invoice');
$clean=['invoice'=>['payload'=>$invoice],'sale'=>['payload'=>$sale]];
$totals=client_invoice_totals($details['lines']);
$run=static function(array &$docs,PackageOnecFixture $fixture,callable $save) use ($base,$upd,$totals): string {
    return trip_billing_package_issue_onec($docs,$base,$upd,$totals,$fixture,$save);
};
$reject=static function(callable $run,string $expected): void {
    try { $run(); } catch (RuntimeException $error) {
        billing_check($error->getMessage()===$expected,'Expected '.$expected.', got '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected an exception: '.$expected);
};
$route=['mode'=>['url'=>$base]];
$billingConfig['TRIP_BILLING_PACKAGE_IF_MATCH_SHA256']=hash('sha256',$base);
trip_billing_package_require_write_admission($route);
unset($billingConfig['TRIP_BILLING_PACKAGE_IF_MATCH_SHA256']);
$reject(static fn()=>trip_billing_package_require_write_admission($route),'billing_package');
$save=static function(): void {};
$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->numbers['upd']='00БП-007676 ';
billing_check($run($docs,$fixture,$save)==='00БП-007676','Use the common confirmed number');
billing_check($fixture->writes===['invoice.create','sale.create','sale.post','sale.patch','upd.create','upd.post'],
    'Creation and posting order follows the proved sequence');
billing_check(count($fixture->documents)===3 && !$fixture->documents[$request]['Posted'] && $fixture->documents[$upd]['Posted'],
    'Invoice remains unposted and UPD is posted');
billing_check($docs['upd']['proof']['number']==='00БП-007676' && str_ends_with($fixture->documents[$upd]['Number'],' '),
    'Compare the OData UPD number without fixed-width padding and preserve the original document');
$run($docs,$fixture,$save);
billing_check(count($fixture->writes)===6,'Repeated issue uses existing documents');
$issuedDocs=$docs;
$issuedFixture=clone $fixture;

$changedNumber=clone $issuedFixture;
$changedNumber->documents[$upd]['Number']='00БП-007676';
$reject(static fn()=>trip_billing_package_check_rollback_onec($issuedDocs,$base,$changedNumber),'billing_package');
billing_check(count($changedNumber->writes)===6,'Normalized numbering does not weaken proof of the original document');
$changedShipment=clone $issuedFixture;
$changedShipment->documents[$upd]['ДокументыОбОтгрузке'][0]['НомерДокумента']='7677';
$reject(static fn()=>trip_billing_package_check_rollback_onec($issuedDocs,$base,$changedShipment),'billing_package');
billing_check(count($changedShipment->writes)===6,'An unrelated printed shipment number cannot pass the OData checks');
foreach (['invoice'=>'00БП-007676 ','sale'=>'00БП-007676 ','upd'=>'00БП-007676  '] as $kind=>$badNumber) {
    $payload=$issuedDocs[$kind]['payload'];
    $bad=$issuedFixture->documents[$payload['Ref_Key']];
    $bad['Number']=$badNumber;
    $reject(static fn()=>trip_billing_package_copy(['http'=>200,'data'=>$bad],$payload),'billing_package');
}

trip_billing_package_check_rollback_onec($docs,$base,$fixture);
$fixture->lose='upd.delete';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'fixture lost response');
trip_billing_package_check_rollback_onec($docs,$base,$fixture);
trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
billing_check($fixture->documents===[] && array_slice($fixture->writes,6)===['sale.patch','upd.unpost','upd.delete',
    'sale.unpost','sale.delete','invoice.delete'],'Rollback continues after a confirmed missing UPD, in dependency order');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->documents[$request]['ConfigurationField']='Another accountant changed a default';
$reject(static fn()=>trip_billing_package_check_rollback_onec($docs,$base,$fixture),'billing_package');
billing_check(count($fixture->writes)===6,'A change outside the issue payload prevents rollback');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$foreign='00000000-0000-4000-8000-000000000088';
$fixture->documents[$foreign]=['Ref_Key'=>$foreign,'СчетНаОплатуПокупателю_Key'=>$request];
$reject(static fn()=>trip_billing_package_check_rollback_onec($docs,$base,$fixture),'billing_package');
billing_check(count($fixture->writes)===6,'A foreign linked sale prevents rollback before touching the draft');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->stale='upd.unpost';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'billing_package');
billing_check(isset($fixture->documents[$upd],$fixture->documents[$request]),'A stale unpost cannot proceed to deletion');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->stale='invoice.delete';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'billing_package');
$fixture->stale=null;
$fixture->documents[$foreign]=['Ref_Key'=>$foreign,'СчетНаОплатуПокупателю_Key'=>$request];
$reject(static fn()=>trip_billing_package_check_rollback_onec($docs,$base,$fixture),'billing_package');
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'billing_package');
billing_check(isset($fixture->documents[$request],$fixture->documents[$foreign]),'A rejected delete does not skip link checks on retry');

$docs=$clean;
$fixture=new PackageOnecFixture();
$inject=static function() use (&$docs,$fixture,$foreign,$request): void {
    if (!empty($docs['invoice']['proof'])) {
        $fixture->documents[$foreign]=['Ref_Key'=>$foreign,'СчетНаОплатуПокупателю_Key'=>$request];
    }
};
$reject(static function() use (&$docs,$fixture,$run,$inject): void { $run($docs,$fixture,$inject); },'billing_package');
billing_check($fixture->writes===['invoice.create'],'An existing foreign sale prevents duplicate realization and UPD');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->beforeDelete=static function(string $ref,PackageOnecFixture $state) use ($foreign,$request): void {
    if ($ref===$request) $state->documents[$foreign]=['Ref_Key'=>$foreign,'СчетНаОплатуПокупателю_Key'=>$ref];
};
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'billing_package');
billing_check(isset($fixture->documents[$request],$fixture->documents[$foreign]),'The publication must physically preserve a parent with a concurrent link');

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->numbers['sale']='QA-2';
$reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'billing_package');
billing_check($fixture->writes===['invoice.create','sale.create'],'Different numbers stop publication before creating or posting the UPD');

foreach (['sale.post','sale.patch'] as $change) {
    $docs=$clean;
    $fixture=new PackageOnecFixture();
    $fixture->changeAmount=$change;
    $reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'billing_package');
    billing_check(!in_array('upd.create',$fixture->writes,true),'Changed totals stop creation of the UPD');
}
$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->changeAmount='sale.unpost';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'billing_package');
billing_check(!in_array('sale.delete',$fixture->writes,true),'Changed totals after unposting stop deletion');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->noVersion='upd.unpost';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'billing_package');
billing_check(!in_array('upd.delete',$fixture->writes,true),'Unpost without a version receipt cannot authorize deletion');

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->changeVersionAfterWrite='sale.post';
$reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'billing_package');
billing_check(!in_array('sale.patch',$fixture->writes,true),'A different version with the same fields cannot replace the write receipt');

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->lose='invoice.create';
$reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'fixture lost response');
$reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'billing_package');
billing_check($fixture->writes===['invoice.create'] && !empty($docs['invoice']['proof']),
    'A lost create response is reconciled by the same Ref_Key without duplicating or continuing the package');
$reject(static fn()=>trip_billing_package_check_rollback_onec($docs,$base,$fixture),'billing_package');

$docs=$clean;
$fixture=new PackageOnecFixture();
$writes=0;
$stop=static function() use (&$docs,&$writes): void {
    ++$writes;
    if (isset($docs['sale']['transition']['receipt'])
        && $docs['sale']['transition']['method']==='PATCH') throw new RuntimeException('fixture interrupted checkpoint');
};
$reject(static function() use (&$docs,$fixture,$run,$stop): void { $run($docs,$fixture,$stop); },'fixture interrupted checkpoint');
$run($docs,$fixture,$save);
billing_check(count(array_filter($fixture->writes,static fn(string $write): bool=>$write==='sale.patch'))===1,
    'The resumed issue reads back the receipted PATCH instead of repeating it');

echo "OK: combined 1C package issues and rolls back, conditional writes and retry guards pass offline.\n";
