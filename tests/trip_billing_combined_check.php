<?php
declare(strict_types=1);

// Only an in-memory OData fixture. No HTTP, database, or integration credentials.
require_once __DIR__.'/trip_billing_live_check.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceOnecSync.php';

final class PackageOnecFixture {
    public array $documents=[];
    public array $writes=[];
    public ?string $lose=null;
    public ?string $defer=null;
    public ?string $stale=null;
    public ?string $changeAmount=null;
    public ?string $noVersion=null;
    public ?string $invalidEtag=null;
    public array $emptyReplies=[];
    public ?string $changeVersionAfterWrite=null;
    public ?Closure $beforeDelete=null;
    public ?Closure $afterPatch=null;
    public bool $hideUpdLinks=false;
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
            $typedBasis="ДокументОснование eq cast(guid'$ref', 'Document_РеализацияТоваровУслуг')";
            $findsUpd=$filter===$typedBasis && !$this->hideUpdLinks;
            $results=[];
            foreach ($this->documents as $candidate=>$row) {
                if (str_starts_with($filter,'Ref_Key eq') && $row['Ref_Key']===$ref) $results[]=['Ref_Key'=>$ref];
                if (str_starts_with($filter,'СчетНаОплатуПокупателю_Key eq') && ($row['СчетНаОплатуПокупателю_Key']??null)===$ref) {
                    $results[]=['Ref_Key'=>$candidate];
                }
                if ($findsUpd && ($row['ДокументОснование']??null)===$ref) {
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
        if ($this->defer===$op) {
            $this->defer=null;
            throw new RuntimeException('fixture lost response before update became visible');
        }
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
        if ($step==='patch' && $this->afterPatch!==null) ($this->afterPatch)($this);
        return match ($step) {
            'create'=>['http'=>201,'data'=>$data],
            'patch'=>['http'=>200,'data'=>$data],
            'delete'=>['http'=>204,'data'=>[]],
            default=>['http'=>200,'data'=>[],'emptyBody'=>in_array($op,$this->emptyReplies,true),
                'etag'=>$this->noVersion===$op || in_array($op,$this->emptyReplies,true) ? null : $data['DataVersion'],
                'hasEtag'=>$this->invalidEtag===$op || !in_array($op,$this->emptyReplies,true)],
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
billing_check(trip_billing_package_covers_lines($profile,$details['lines']),
    'All products in a scoped package must have an accounting entry');
$unknown=$details['lines'][0];
$unknown['product']='00000000-0000-4000-8000-000000000045';
billing_check(!trip_billing_package_covers_lines($profile,[...$details['lines'],$unknown]),
    'One unmapped product keeps the complete draft out of the combined scope');
billing_check(!trip_billing_package_covers_lines($profile,[]),'An empty draft cannot enable the combined route');
$missingHeader=array_replace($profile,['header'=>[]]);
billing_check(!trip_billing_package_covers_lines($missingHeader,$details['lines']),
    'A scoped package must have a complete accounting header');
$missingAccounts=$profile;
$missingAccounts['items'][$details['lines'][0]['product']]=[];
billing_check(!trip_billing_package_covers_lines($missingAccounts,$details['lines']),
    'An empty accounting entry cannot enable the combined route');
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

$actDocs=$clean;
$actFixture=new PackageOnecFixture();
$actChecks=0;
$actGuard=static function() use (&$actChecks): void {
    if (++$actChecks===3) throw new RuntimeException('Act removed before posting');
};
$reject(static function() use (&$actDocs,$base,$upd,$totals,$actFixture,$actGuard): void {
    trip_billing_package_issue_onec($actDocs,$base,$upd,$totals,$actFixture,static fn()=>null,true,$actGuard);
},'Act removed before posting');
billing_check($actFixture->writes===['invoice.create','sale.create'] && !isset($actDocs['sale']['transition']),
    'An invalid act must block the next write before its attempt is recorded');
trip_billing_package_issue_onec($actDocs,$base,$upd,$totals,$actFixture,static fn()=>null,true,$actGuard);
billing_check($actFixture->writes===['invoice.create','sale.create','sale.post','sale.patch','upd.create','upd.post'],
    'Restoring the act permits continuation of the same documents');
$route=['mode'=>['url'=>$base]];
$billingConfig['TRIP_BILLING_PACKAGE_IF_MATCH_SHA256']=hash('sha256',$base);
trip_billing_package_require_write_admission($route);
$billingConfig['TRIP_BILLING_PACKAGE_READBACK_SHA256']=hash('sha256',$base);
billing_check(!trip_billing_package_readback_enabled($route),'Strict admission takes precedence');
unset($billingConfig['TRIP_BILLING_PACKAGE_IF_MATCH_SHA256']);
trip_billing_package_require_write_admission($route);
billing_check(trip_billing_package_readback_enabled($route),'Readback mode is explicitly bound to its publication');
$reject(static fn()=>trip_billing_package_require_write_admission(['mode'=>['url'=>$base.'foreign/']]),'billing_package');
unset($billingConfig['TRIP_BILLING_PACKAGE_READBACK_SHA256']);
$reject(static fn()=>trip_billing_package_require_write_admission($route),'billing_package');
$billingConfig['TRIP_BILLING_TRANSPORT']='onec-live';
$standalone=['onec_status'=>'ready','diadoc_status'=>'saved','onec_id'=>null,'onec_number'=>null,'diadoc_id'=>$upd];
$standaloneDetails=['demoDraft'=>['box'=>$billingConfig['TRIP_BILLING_DIADOC_BOX_ID']]];
billing_check(trip_billing_existing_unnumbered_live($standalone,$standaloneDetails),'Old Diadoc drafts retain their original path in live mode');
billing_check(!trip_billing_existing_unnumbered_live($standalone,['demoDraft'=>['box'=>'00000000-0000-4000-8000-000000000075']])
    && !trip_billing_existing_unnumbered_live(array_replace($standalone,['diadoc_status'=>'ready']),$standaloneDetails)
    && !trip_billing_existing_unnumbered_live(array_replace($standalone,['diadoc_status'=>'pending','diadoc_id'=>null]),$standaloneDetails)
    && !trip_billing_existing_unnumbered_live(array_replace($standalone,['diadoc_id'=>null]),$standaloneDetails)
    && !trip_billing_existing_unnumbered_live($standalone,$standaloneDetails+['combined'=>[]]),
    'Live mode cannot start new standalone drafts or continue an unrelated snapshot');
$billingConfig['TRIP_BILLING_TRANSPORT']='onec-demo';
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

$resumeDocs=$clean;
$resumeFixture=new PackageOnecFixture();
$resumeFixture->hideUpdLinks=true;
$reject(static function() use (&$resumeDocs,$resumeFixture,$run,$save): void {
    $run($resumeDocs,$resumeFixture,$save);
},'billing_package');
billing_check(count($resumeFixture->documents)===3 && $resumeFixture->documents[$upd]['Posted'],
    'An empty OData association result can interrupt issuance after all three documents were created');
$writes=$resumeFixture->writes;
$resumeFixture->hideUpdLinks=false;
foreach ($resumeDocs as &$savedDoc) {
    foreach (['created','proof'] as $field) {
        // MySQL JSON returns object keys ordered by length, then lexically.
        uksort($savedDoc[$field],static fn(string $a,string $b): int=>strlen($a)<=>strlen($b) ?: strcmp($a,$b));
    }
}
unset($savedDoc);
$number=trip_billing_package_issue_onec($resumeDocs,$base,$upd,$totals,$resumeFixture,$save,true);
billing_check($number==='00БП-007676' && $resumeFixture->writes===$writes && count($resumeFixture->documents)===3,
    'Continuing an issued draft with a restored association performs no 1C writes');
$changedProof=$resumeDocs;
$changedProof['invoice']['proof']['version']='different version';
$reject(static function() use (&$changedProof,$resumeFixture,$run,$save): void {
    $run($changedProof,$resumeFixture,$save);
},'billing_package');
$reject(static function() use ($changedProof,$resumeFixture,$base): void {
    trip_billing_package_check_rollback_onec($changedProof,$base,$resumeFixture);
},'billing_package');
billing_check($resumeFixture->writes===$writes,'A changed saved version blocks both operations before 1C writes');
billing_check(!trip_billing_package_same_proof(['posted'=>false],['posted'=>0]),
    'Comparing stored proof still requires the same field types');
$resumeFixture->emptyReplies=['upd.unpost','sale.unpost'];
trip_billing_package_check_rollback_onec($resumeDocs,$base,$resumeFixture);
trip_billing_package_rollback_onec($resumeDocs,$base,$resumeFixture,$save,true);
billing_check($resumeFixture->documents===[] && array_slice($resumeFixture->writes,count($writes))===
    ['sale.patch','upd.unpost','upd.delete','sale.unpost','sale.delete','invoice.delete'],
    'The same resumed package is physically deleted in dependency order after readback');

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

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->emptyReplies=['sale.post','upd.post'];
billing_check($run($docs,$fixture,$save)==='00БП-007676','Empty successful Post responses are verified on the same document');
trip_billing_package_check_rollback_onec($docs,$base,$fixture);
trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
billing_check($fixture->documents===[] && array_slice($fixture->writes,6)===['sale.patch','upd.unpost','upd.delete',
    'sale.unpost','sale.delete','invoice.delete'],'An issued package still supports rollback with verified write versions');

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->emptyReplies=['sale.post'];
$fixture->changeAmount='sale.post';
$reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'billing_package');
billing_check($fixture->writes===['invoice.create','sale.create','sale.post'],'Empty success with changed fields stops the package');

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->emptyReplies=['sale.post'];
$fixture->invalidEtag='sale.post';
$reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'billing_package');
billing_check($fixture->writes===['invoice.create','sale.create','sale.post'],'An invalid ETag cannot be treated as an absent header');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->emptyReplies=['upd.unpost'];
$fixture->changeVersionAfterWrite='upd.unpost';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save);
},'billing_package');
billing_check(array_slice($fixture->writes,6)===['sale.patch','upd.unpost'],
    'A matching readback without the Unpost write version cannot authorize deletion');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->emptyReplies=['upd.unpost','sale.unpost'];
$fixture->afterPatch=static function(PackageOnecFixture $state) use ($upd): void {
    $state->documents[$upd]['DataVersion']=base64_encode(pack('V',999));
};
trip_billing_package_check_rollback_onec($docs,$base,$fixture);
trip_billing_package_rollback_onec($docs,$base,$fixture,$save,true);
billing_check($fixture->documents===[] && array_slice($fixture->writes,6)===['sale.patch','upd.unpost','upd.delete',
    'sale.unpost','sale.delete','invoice.delete'],'Readback verifies the linked UPD and both empty Unpost responses before deletion');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->afterPatch=static function(PackageOnecFixture $state) use ($upd): void {
    $state->documents[$upd]['ConfigurationField']='Another accountant edited the UPD';
};
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save,true);
},'billing_package');
billing_check(array_slice($fixture->writes,6)===['sale.patch'],'A changed UPD snapshot stops rollback before Unpost and DELETE');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->emptyReplies=['upd.unpost'];
$fixture->changeAmount='upd.unpost';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save,true);
},'billing_package');
billing_check(array_slice($fixture->writes,6)===['sale.patch','upd.unpost'],'Readback must confirm every original field before deletion');

$docs=$issuedDocs;
$fixture=clone $issuedFixture;
$fixture->emptyReplies=['upd.unpost'];
$fixture->invalidEtag='upd.unpost';
$reject(static function() use (&$docs,$base,$fixture,$save): void {
    trip_billing_package_rollback_onec($docs,$base,$fixture,$save,true);
},'billing_package');
billing_check(array_slice($fixture->writes,6)===['sale.patch','upd.unpost'],'A malformed tag during Unpost stops deletion');

foreach (['upd.unpost','upd.delete'] as $uncertain) {
    $docs=$issuedDocs;
    $fixture=clone $issuedFixture;
    $fixture->emptyReplies=['upd.unpost'];
    $fixture->defer=$uncertain;
    $rollback=static function() use (&$docs,$base,$fixture,$save): void {
        trip_billing_package_rollback_onec($docs,$base,$fixture,$save,true);
    };
    $reject($rollback,'fixture lost response before update became visible');
    $writes=$fixture->writes;
    $reject($rollback,'billing_package');
    billing_check($fixture->writes===$writes && isset($fixture->documents[$upd]),
        'An invisible but potentially queued request is never issued again in readback mode');
}

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->defer='sale.post';
$issue=static function() use (&$docs,$base,$upd,$totals,$fixture,$save): void {
    trip_billing_package_issue_onec($docs,$base,$upd,$totals,$fixture,$save,true);
};
$reject($issue,'fixture lost response before update became visible');
$reject($issue,'billing_package');
billing_check($fixture->writes===['invoice.create','sale.create','sale.post'],
    'Readback mode never submits the unresolved posting again');

$docs=$clean;
$fixture=new PackageOnecFixture();
$fixture->emptyReplies=['sale.post'];
$lostReadback=static function(string $method,string $url,?array $payload=null,?string $version=null) use ($fixture): array {
    if ($method==='GET' && end($fixture->writes)==='sale.post') throw new RuntimeException('fixture lost readback');
    return $fixture($method,$url,$payload,$version);
};
$reject(static function() use (&$docs,$base,$upd,$totals,$lostReadback,$save): void {
    trip_billing_package_issue_onec($docs,$base,$upd,$totals,$lostReadback,$save);
},'fixture lost readback');
$reject(static function() use (&$docs,$fixture,$run,$save): void { $run($docs,$fixture,$save); },'billing_package');
billing_check($fixture->writes===['invoice.create','sale.create','sale.post'],
    'A delayed read after a lost immediate readback cannot continue or repeat the action');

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
billing_check(!in_array('upd.delete',$fixture->writes,true),'Unpost with an unrecognized response cannot authorize deletion');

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
