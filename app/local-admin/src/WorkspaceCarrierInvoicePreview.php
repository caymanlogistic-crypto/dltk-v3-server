<?php
declare(strict_types=1);

function workspace_carrier_invoice_register_preview(array $snapshot,int $total): array {
    $expected=0;
    $lines=[];
    foreach ($snapshot['trips'] as $index=>$trip) {
        $idle=$trip['idle']+$trip['overweight'];
        $expected+=$trip['rate']+$idle;
        $lines[]=['recordId'=>$trip['id'],'ordinal'=>$index+1,'container'=>$trip['values']['H']??'','date'=>$trip['date'],
            'expectedRate'=>$trip['rate'],'expectedIdle'=>$idle,'rate'=>null,'idle'=>null,'state'=>'unprovided'];
    }
    if ($total===$expected) {
        foreach ($lines as &$line) {
            $line['rate']=$line['expectedRate'];
            $line['idle']=$line['expectedIdle'];
            $line['state']='matched';
        }
        unset($line);
    }
    return ['source'=>'register','total'=>$total,'expectedTotal'=>$expected,'rowsTotal'=>$total===$expected ? $expected : null,
        'lines'=>$lines];
}

function workspace_carrier_invoice_preview(array $table,array $register,array $snapshot,array $files,array $invoice,
    bool $standalone,bool $canReview): ?array {
    $registerPreview=!$standalone && $register['sent_at']!==null && $invoice && $snapshot['trips']
        ? workspace_carrier_invoice_register_preview($snapshot,(int)$invoice['total_minor']) : null;
    if (!$canReview) return $registerPreview;

    $documents=array_filter($files,static fn(array $file): bool=>!empty($file['source_key']));
    if (!$documents) return $registerPreview;
    $sources=$totals=[];
    foreach ($documents as $file) {
        $extracted=$file['extracted']??[];
        $total=workspace_carrier_register_minor($extracted['total']??null);
        if ($total!==null) $totals[$total]=true;
        $lines=$extracted['lines']??null;
        if (!is_array($lines) || !array_is_list($lines) || !$lines || count($lines)>500) continue;
        $sources[wjson([$lines,$extracted['registerNumber']??''])]??=$file;
    }
    if (!$sources && $registerPreview) return $registerPreview;
    $total=$invoice ? (int)$invoice['total_minor'] : (count($totals)===1 ? array_key_first($totals) : null);
    $preview=['source'=>'diadoc','total'=>$total,'fileId'=>null,'registerNumber'=>'','expectedTotal'=>null,'rowsTotal'=>null,
        'lines'=>[],'trips'=>[],'multipleSources'=>count($sources)>1];
    if (count($sources)!==1) return $preview;

    $file=reset($sources);
    $lines=$file['extracted']['lines'];
    $number=$file['extracted']['registerNumber']??'';
    if ($standalone) $snapshot=workspace_carrier_invoice_candidate_snapshot($table,$register,['lines'=>$lines],$snapshot,onlyMatching:true);
    $findByOrdinal=!$standalone && mb_strtoupper(trim($number))===workspace_carrier_register_number((int)$register['id'])
        && in_array('number',array_column($snapshot['columns'],'field'),true);
    $result=workspace_carrier_register_compare_rows($snapshot['trips'],$lines,$standalone,$findByOrdinal);
    return array_replace($preview,$result,['fileId'=>(int)$file['id'],'registerNumber'=>$number,
        'expectedTotal'=>$standalone && !array_filter(array_column($result['lines'],'recordId')) ? null : $result['expectedTotal'],
        'trips'=>array_map(static fn(array $trip): array=>array_intersect_key($trip,array_flip(['id','row','date']))+
            ['values'=>['H'=>$trip['values']['H']??'']],$snapshot['trips'])]);
}
