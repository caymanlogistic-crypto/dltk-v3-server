<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocPdfIndex.php';

function private_dir(): string { return $GLOBALS['sandbox']; }
function diadoc_original_invoice_text(string $text): array { return ['readable'=>true,'heading'=>null,'register'=>null]; }
function diadoc_referenced_pdf_register_filename(string $name): ?array { return str_starts_with($name,'reestr_') ? ['source'=>true] : null; }

function diadoc_register_pdf_text(string $bytes,string $mode,int $pages,int $deadline): string {
    if ($bytes==='%PDF-error') throw new RuntimeException('Invalid test file');
    $GLOBALS['conversions'][]=[$bytes,$mode];
    return $mode.' '.substr($bytes,5)."\f".'Next page'."\f";
}

function diadoc_invoice_archive_scope(): string { return '1=1'; }
function diadoc_invoice_connection_archive_path(array $row): ?string { return $row['path']; }
function wquery(string $sql): object {
    return new class {
        public function fetchAll(): array { return $GLOBALS['messages']; }
    };
}

function expect_pdf(bool $pass,string $message): void {
    if (!$pass) throw new RuntimeException($message);
}

function sample_zip(string $path,array $files): void {
    $zip=new ZipArchive();
    expect_pdf($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)===true,'Create fixture');
    foreach ($files as $name=>$content) $zip->addFromString($name,$content);
    expect_pdf($zip->close(),'Publish fixture');
    DiadocPdfIndex::remember($path,array_map(static fn(string $bytes): string=>hash('sha256',$bytes),$files));
}

$sandbox=sys_get_temp_dir().'/diadoc-index-'.bin2hex(random_bytes(8));
if (!mkdir($sandbox,0700)) throw new RuntimeException('Fixture directory');
$conversions=[];
try {
    $invoice='%PDF-invoice';
    $file='001-invoice.PDF';
    $one=$sandbox.'/original.zip';
    sample_zip($one,[$file=>$invoice,'002-meta.xml'=>'<info/>']);
    $zip=new class extends ZipArchive {
        public int $reads=0;
        public function getFromIndex(int $index,int $len=0,int $flags=0): string|false {
            if ($index===0) $this->reads++;
            return parent::getFromIndex($index,$len,$flags);
        }
    };
    expect_pdf($zip->open($one,ZipArchive::RDONLY)===true,'Open fixture');
    DiadocPdfIndex::reading(static function() use ($zip): void {
        expect_pdf(DiadocPdfIndex::member($zip,0)===false && DiadocPdfIndex::incomplete(),'Queue instead of opening the file');
    });
    expect_pdf($zip->reads===0 && !$conversions,'Cold list cannot convert an invoice');
    expect_pdf(!DiadocPdfIndex::prepare($one,0)['complete'],'No work after the budget');
    $first=DiadocPdfIndex::prepare($one,PHP_INT_MAX);
    expect_pdf($first['read']===1 && $first['processed']===1 && $first['complete'],'One new original');
    foreach ([1,2] as $cycle) {
        $again=DiadocPdfIndex::prepare($one,PHP_INT_MAX);
        expect_pdf($again['read']===0 && $again['processed']===0 && $again['complete'],'Warm sync');
        DiadocPdfIndex::reading(static function() use ($zip,$invoice): void {
            $saved=DiadocPdfIndex::member($zip,0);
            expect_pdf($saved instanceof DiadocPdfReading && $saved->valid(),'Indexed PDF');
            expect_pdf($saved->digest===hash('sha256',$invoice),'Preserve original identity');
            expect_pdf($saved->text('-raw',1)==="-raw invoice\f",'Invoice header only');
            expect_pdf($saved->text('-layout',0)==="-layout invoice\fNext page\f",'Register columns');
            expect_pdf(DiadocPdfIndex::prefix($zip,0,16)==='%PDF-','Presentation');
            expect_pdf(DiadocPdfIndex::member($zip,1)==='<info/>','XML still available');
        });
    }
    expect_pdf($zip->reads===0 && count($conversions)===3,'Zero reads and conversions on a warm list');
    expect_pdf(DiadocPdfIndex::member($zip,0)===$invoice && $zip->reads===1,'Explicit download uses the original');
    $zip->close();
    $two=$sandbox.'/with-act.zip';
    sample_zip($two,[$file=>$invoice,'003-act.pdf'=>'%PDF-act']);
    $delta=DiadocPdfIndex::prepare($two,PHP_INT_MAX);
    expect_pdf($delta['read']===1 && $delta['processed']===1 && $delta['reused']===1,'Read only the new act');
    $three=$sandbox.'/corrected.zip';
    sample_zip($three,[$file=>'%PDF-new','004-copy.pdf'=>$invoice]);
    $changed=DiadocPdfIndex::prepare($three,PHP_INT_MAX);
    expect_pdf($changed['read']===1 && $changed['processed']===1 && $changed['reused']===1,'Same filename, changed content');
    expect_pdf(count($conversions)===9,'One set of text views per distinct PDF');
    $four=$sandbox.'/same-register.zip';
    sample_zip($four,['001-reestr_1_k_schetu_2_ot_01.12.2026.pdf'=>$invoice]);
    $copy=DiadocPdfIndex::prepare($four,PHP_INT_MAX);
    expect_pdf(!$copy['read'] && !$copy['processed'] && $copy['complete'],'New role for the same content');
    expect_pdf($zip->open($four,ZipArchive::RDONLY)===true,'Open the register');
    DiadocPdfIndex::reading(static function() use ($zip): void {
        $saved=DiadocPdfIndex::member($zip,0);
        expect_pdf($saved instanceof DiadocPdfReading && $saved->text('-bbox',2)!=='','New role has page coordinates');
    });
    $zip->close();
    $five=$sandbox.'/register-first.zip';
    sample_zip($five,['001-reestr_1_k_schetu_2_ot_01.12.2026.pdf'=>'%PDF-another']);
    expect_pdf(DiadocPdfIndex::prepare($five,PHP_INT_MAX)['processed']===1,'Register first');
    $six=$sandbox.'/same-invoice.zip';
    sample_zip($six,[$file=>'%PDF-another']);
    expect_pdf(DiadocPdfIndex::prepare($six,PHP_INT_MAX)['read']===0,'Renamed original reuses text');
    expect_pdf(count($conversions)===12,'No repeated conversion for changed names');
    $bad=$sandbox.'/error.zip';
    sample_zip($bad,['001-scan.pdf'=>'%PDF-error','002-good.pdf'=>'%PDF-ready']);
    $messages=[['path'=>$bad],['path'=>$four]];
    $summary=DiadocPdfIndex::batch(true);
    expect_pdf($summary['errors']===1 && $summary['processed']===1,'Isolate errors within an envelope');
    $summary=DiadocPdfIndex::batch(true);
    expect_pdf($summary['errors']===1 && !$summary['processed'] && $summary['read']===1,'Retry only the failed member');
    expect_pdf(DiadocPdfIndex::prepare($four,PHP_INT_MAX)['read']===0,'Other completed archives stay warm');
    $badZip=new ZipArchive();
    expect_pdf($badZip->open($bad,ZipArchive::RDONLY)===true,'Open the failed document');
    DiadocPdfIndex::reading(static function() use ($badZip): void {
        expect_pdf(DiadocPdfIndex::member($badZip,0)===false && DiadocPdfIndex::incomplete(),'Defer failed document');
        DiadocPdfIndex::checkpoint();
        expect_pdf(!DiadocPdfIndex::incomplete(),'Independent work can continue');
        $saved=DiadocPdfIndex::member($badZip,1);
        expect_pdf($saved instanceof DiadocPdfReading && $saved->valid(),'Invoice after failed scan is ready');
    });
    $badZip->close();
    $large=$sandbox.'/preview.zip';
    sample_zip($large,['001-large.PDF'=>'%PDF-'.str_repeat('x',24_000_000)]);
    $oversize=DiadocPdfIndex::prepare($large,PHP_INT_MAX);
    expect_pdf($oversize['complete'] && !$oversize['processed'],'Large member is preview only');
    expect_pdf(DiadocPdfIndex::prepare($large,PHP_INT_MAX)['read']===0,'Large file stays warm');
    $view=new ZipArchive();
    expect_pdf($view->open($large,ZipArchive::RDONLY)===true,'Open the full-size preview');
    DiadocPdfIndex::reading(static function() use ($view): void {
        expect_pdf(DiadocPdfIndex::prefix($view,0,16)==='%PDF-','Presentation sees oversized original');
        expect_pdf(DiadocPdfIndex::member($view,0)===false && !DiadocPdfIndex::incomplete(),'Enforce recognition limit');
    });
    $view->close();
    echo "Diadoc PDF sync and list OK\n";
} finally {
    unset($zip);
    $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sandbox,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($sandbox);
}
