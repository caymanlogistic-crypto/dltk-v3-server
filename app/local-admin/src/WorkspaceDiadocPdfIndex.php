<?php
declare(strict_types=1);

// The archive version covers the envelope. Text belongs to a single file, even
// when a later act or signature replaces the envelope around that file.
final class DiadocPdfIndex {
    private const VERSION='v2';
    private const LIMIT=24_000_000; // Same bound as the original invoice reader.
    private static bool $reading=false;
    private static array $archives=[];
    private static array $missing=[];

    public static function reading(callable $fn): mixed {
        $previous=self::$reading;
        self::$reading=true;
        try { return $fn(); }
        finally {
            self::$reading=$previous;
            if (!$previous) self::$archives=self::$missing=[];
        }
    }

    private static function folder(): string {
        return private_dir().'/diadoc-pdf-'.self::VERSION;
    }

    private static function entry(string $key): string {
        return self::folder().'/'.substr($key,0,2).'/'.$key;
    }

    private static function read(string $path): ?array {
        $bytes=@file_get_contents($path,false,null,0,8_000_001);
        if (!is_string($bytes) || strlen($bytes)>8_000_000) return null;
        $data=json_decode($bytes,true,8);
        return is_array($data) ? $data : null;
    }

    private static function write(string $path,array $data): void {
        $dir=dirname($path);
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('PDF index directory');
        $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>8_000_000) throw new RuntimeException('PDF index size');
        $tmp=tempnam($dir,'.part-');
        if (!$tmp) throw new RuntimeException('PDF index temporary file');
        try {
            if (file_put_contents($tmp,$json)!==strlen($json) || !@chmod($tmp,0600) || !@rename($tmp,$path)) {
                throw new RuntimeException('PDF index write');
            }
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    private static function key(string $filename): string {
        return hash('sha256',str_replace('\\','/',$filename));
    }

    // The immutable ZIP is published only after the Diadoc content check.
    public static function remember(string $path,array $digests): void {
        $members=[];
        foreach ($digests as $name=>$digest) {
            if (preg_match('~\.pdf$~iD',$name)) $members[hash('sha256',$name)]=$digest;
        }
        $path=self::entry(self::key($path)).'.members';
        $known=self::read($path);
        if (!empty($known['complete']) && $members===array_diff_key($known,['complete'=>true,'coordinates'=>true,'previewOnly'=>true])) return;
        self::write($path,$members);
    }

    // Do not store a negative recognition if a required archive is still queued.
    public static function checkpoint(): void {
        self::$missing=[];
    }

    public static function incomplete(): bool {
        return self::$reading && self::$missing!==[];
    }

    public static function pending(string $path): bool {
        return self::$reading && isset(self::$missing[self::key($path)]);
    }

    public static function member(ZipArchive $zip,int $index): string|DiadocPdfReading|false {
        $name=$zip->getNameIndex($index);
        if ($name===false) return false;
        if (!self::$reading || !preg_match('~\.pdf$~iD',$name)) return $zip->getFromIndex($index);
        $key=self::key($zip->filename);
        $map=self::$archives[$key]??=self::read(self::entry($key).'.members')??[];
        $id=hash('sha256',$name);
        if (isset($map['previewOnly'][$id])) return false;
        $hash=$map[$id]??null;
        if (is_string($hash) && preg_match('/^[0-9a-f]{64}$/D',$hash)) {
            $result=self::result($hash);
            if ($result!==null && (!$result['pdf'] || !empty($result['bbox'])
                || diadoc_referenced_pdf_register_filename(preg_replace('/^\d{3}-/','',$name))===null)) {
                return new DiadocPdfReading($hash,$result);
            }
        }
        self::$missing[$key]=true;
        return false;
    }

    public static function prefix(ZipArchive $zip,int $index,int $length): string|false {
        if (!self::$reading || !preg_match('~\.pdf$~iD',(string)$zip->getNameIndex($index))) {
            return $zip->getFromIndex($index,$length);
        }
        $key=self::key($zip->filename);
        $map=self::$archives[$key]??=self::read(self::entry($key).'.members')??[];
        $id=hash('sha256',(string)$zip->getNameIndex($index));
        if (isset($map['previewOnly'][$id])) return $map['previewOnly'][$id] ? '%PDF-' : false;
        $reading=self::member($zip,$index);
        return $reading instanceof DiadocPdfReading && $reading->valid() ? '%PDF-' : false;
    }

    private static function result(string $hash): ?array {
        $record=self::read(self::entry($hash).'.json');
        if (($record['digest']??null)!==$hash || !is_bool($record['pdf']??null)) return null;
        if ($record['pdf'] && (!is_string($record['raw']??null) || !is_string($record['layout']??null))) return null;
        return $record;
    }

    // One unpack of the member. Preserve the two existing reading orders for
    // invoice headers and column-based registers. Never store the PDF itself.
    private static function extract(string $bytes,int $deadline): array {
        if (!str_starts_with($bytes,'%PDF-')) return ['pdf'=>false];
        // Preserve the layout for original invoice recognition and
        // trip matching. Raw order serves header, currency and reconciliation.
        $raw=diadoc_register_pdf_text($bytes,'-raw',11,$deadline);
        $layout=diadoc_register_pdf_text($bytes,'-layout',25,$deadline);
        if (hrtime(true)>=$deadline) throw new RuntimeException('PDF conversion');
        $result=['pdf'=>true,'raw'=>$raw,'layout'=>$layout];
        $first=new DiadocPdfReading('', $result);
        $facts=diadoc_original_invoice_text($first->text('-layout',1));
        // Keep Xpdf's table order where the terminal recognizer relies on it.
        if (($facts['register']!==null && $facts['register']['total']===null)
            || (PHP_OS_FAMILY==='Windows' && $facts['heading']!==null)) {
            $result['table']=diadoc_register_pdf_text($bytes,'-table',25,$deadline);
        }
        if (!$facts['readable']) {
            $tmp=tempnam(private_dir(),'diadoc-scan-');
            if (!$tmp) throw new RuntimeException('PDF scan');
            try {
                if (file_put_contents($tmp,$bytes)!==strlen($bytes)) throw new RuntimeException('PDF scan');
                $result['ocr']=workspace_carrier_register_pdf_ocr($tmp,3,$deadline)??'';
            } finally { @unlink($tmp); }
        }
        if ($layout==='' && $raw==='' && empty($result['ocr'])) throw new RuntimeException('PDF conversion');
        // A later message can refer to these same bytes as a register.
        // Include coordinates regardless of the initial attachment name.
        $result['bbox']=diadoc_register_pdf_text($bytes,'-bbox',2,$deadline);
        if (hrtime(true)>=$deadline) throw new RuntimeException('PDF deadline');
        return $result;
    }

    public static function prepare(string $path,int $deadline): array {
        $key=self::key($path);
        $file=self::entry($key);
        $map=self::read($file.'.members')??[];
        unset($map['complete']);
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new RuntimeException('PDF queue archive');
        $counts=['read'=>0,'processed'=>0,'reused'=>0,'errors'=>0];
        try {
            for ($i=0;$i<$zip->numFiles;$i++) {
                $stat=$zip->statIndex($i);
                if (!$stat) throw new RuntimeException('PDF queue member');
                if (!preg_match('~\.pdf$~iD',$stat['name'])) continue;
                $name=preg_replace('/^\d{3}-/','',$stat['name']);
                $coordinates=diadoc_referenced_pdf_register_filename($name)!==null;
                $id=hash('sha256',$stat['name']);
                if ($stat['size']>self::LIMIT) {
                    // Preview allows larger files than recognition. Keep only the magic check.
                    if (isset($map['previewOnly'][$id])) continue;
                    if (hrtime(true)>=$deadline) break;
                    $prefix=$zip->getFromIndex($i,5);
                    if (!is_string($prefix)) {
                        $counts['errors']++;
                        continue;
                    }
                    $map['previewOnly'][$id]=$prefix==='%PDF-';
                    $counts['read']++;
                    continue;
                }
                if ($coordinates) $map['coordinates'][$id]=true;
                $hash=$map[$id]??null;
                $cached=is_string($hash) && preg_match('/^[0-9a-f]{64}$/D',$hash) ? self::result($hash) : null;
                if ($cached!==null && (!$coordinates || !$cached['pdf'] || !empty($cached['bbox']))) {
                    $counts['reused']++;
                    continue;
                }
                if (hrtime(true)>=$deadline) break;
                try {
                    $bytes=$zip->getFromIndex($i);
                    if (!is_string($bytes) || strlen($bytes)!==$stat['size']) throw new RuntimeException('PDF archive member');
                    $counts['read']++;
                    $digest=hash('sha256',$bytes);
                    if ($hash!==null && $hash!==$digest) throw new RuntimeException('PDF source mismatch');
                    $map[$id]=$digest;
                    $record=self::result($digest);
                    if ($record===null) {
                        $record=['digest'=>$digest]+self::extract($bytes,hrtime(true)+30_000_000_000);
                        self::write(self::entry($digest).'.json',$record);
                        $counts['processed']++;
                    } else $counts['reused']++;
                    if ($coordinates && $record['pdf'] && empty($record['bbox'])) {
                        // Upgrade a legacy text-only record without repeating OCR.
                        $bbox=diadoc_register_pdf_text($bytes,'-bbox',2,hrtime(true)+6_000_000_000);
                        if ($bbox==='') throw new RuntimeException('PDF coordinates');
                        $record['bbox']=$bbox;
                        self::write(self::entry($digest).'.json',$record);
                    }
                } catch (Throwable $e) {
                    // Keep the remaining attachments in this message eligible.
                    $counts['errors']++;
                    error_log('Diadoc PDF member: '.get_class($e));
                }
            }
            if (!$counts['errors'] && $i===$zip->numFiles) $map['complete']=true;
        } finally {
            $zip->close();
            self::write($file.'.members',$map);
            unset(self::$archives[$key]);
        }
        return $counts+['complete'=>!empty($map['complete'])];
    }

    public static function batch(bool $drain=false,int $budget=15): array {
        $stats=['read'=>0,'processed'=>0,'reused'=>0,'waiting'=>0,'errors'=>0];
        $rows=wquery('SELECT m.box_id,m.message_id,m.archive_version FROM diadoc_messages m
            WHERE m.pending=0 AND m.archive_version IS NOT NULL AND '.diadoc_invoice_archive_scope()
            .' ORDER BY m.archive_version')->fetchAll();
        $deadline=$drain ? PHP_INT_MAX : hrtime(true)+$budget*1_000_000_000;
        foreach ($rows as $row) {
            $path=diadoc_invoice_connection_archive_path($row);
            if ($path===null) continue;
            $file=self::entry(self::key($path)).'.members';
            $map=self::read($file);
            if (!empty($map['complete'])) {
                // Check the saved results, never the originals, on a warm cycle.
                unset($map['complete']);
                $coordinates=$map['coordinates']??[];
                unset($map['coordinates'],$map['previewOnly']);
                foreach ($map as $idx=>$hash) {
                    if (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D',$hash) || ($record=self::result($hash))===null
                        || (isset($coordinates[$idx]) && $record['pdf'] && empty($record['bbox']))) {
                        $map=null;
                        break;
                    }
                }
                if ($map!==null) continue;
            }
            if (hrtime(true)>=$deadline) { $stats['waiting']++; continue; }
            try {
                $result=self::prepare($path,$deadline);
                foreach (['read','processed','reused','errors'] as $name) $stats[$name]+=$result[$name];
                if (!$result['complete'] && !$result['errors']) $stats['waiting']++;
            } catch (Throwable $e) {
                $stats['errors']++;
                error_log('Diadoc PDF queue: '.get_class($e));
            }
        }
        return $stats;
    }
}

final readonly class DiadocPdfReading {
    public function __construct(public string $digest,private array $record) {}

    public function valid(): bool {
        return $this->record['pdf'];
    }

    public function invoice(): array {
        $layout=$this->text('-layout',1);
        $facts=diadoc_original_invoice_text($layout);
        if ($facts['readable']) {
            $bank=preg_match('/^\h*банк\h+получателя\b/miu',$layout)===1;
            $split=$facts['payable_total']===null && preg_match('/^\h*(?:всего|итого)\h+к\h+оплате\b/miu',$layout);
            if ($bank || $split || !$facts['sellers'] || !$facts['heading']) {
                $facts=diadoc_original_invoice_merge_pdf_text($facts,$this->text('-raw',1),$bank);
            }
        } else $facts=diadoc_original_invoice_text($this->text('-ocr',1) ?: $this->text('-raw',1));
        if ($facts['register']!==null && $facts['register']['total']===null && $layout!=='') {
            $facts['register']['total']=diadoc_invoice_register_total($this->text('-table',1));
        }
        return $facts;
    }

    public function text(string $mode,int $pages): string {
        $value=$this->record[substr($mode,1)]??'';
        if ($mode==='-table' && (!preg_match('/[\p{L}\d]{4}/u',$value) || preg_match('/^\s*(?:Usage:|pdftotext version)/i',$value))) {
            return $this->text('-layout',$pages);
        }
        if (!is_string($value) || !$this->valid()) return '';
        if ($mode==='-bbox' || !$pages) return $value;
        $end=-1;
        for ($i=0;$i<$pages;$i++) {
            $end=strpos($value,"\f",$end+1);
            if ($end===false) return $value;
        }
        return substr($value,0,$end+1);
    }
}

function diadoc_invoice_is_pdf(string|DiadocPdfReading $part): bool {
    return $part instanceof DiadocPdfReading ? $part->valid() : str_starts_with($part,'%PDF-');
}

function diadoc_invoice_content_digest(string|DiadocPdfReading $part): string {
    return $part instanceof DiadocPdfReading ? $part->digest : hash('sha256',$part);
}
