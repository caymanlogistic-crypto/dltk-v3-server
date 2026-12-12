<?php
declare(strict_types=1);

function trip_billing_transport_enabled(): bool {
    $runtime=runtime_config();
    return ($runtime['TRIP_BILLING_TRANSPORT']??'')==='fixture'
        && in_array(parse_url($runtime['APP_URL'],PHP_URL_HOST),['localhost','127.0.0.1'],true)
        && str_starts_with($runtime['APP_SESSION_COOKIE'],'dltk_v3_qa_');
}

/**
 * The fixture has its own persistent ledger so a lost response leaves a document to reconcile.
 * The transport contract distinguishes a definitive rejection from an unknown outcome.
 */
function trip_billing_transport(string $provider,string $operation,array $details,bool $lookup): array {
    $config=private_dir().'/trip-client-billing-test.json';
    $fixtures=is_file($config) ? json_decode(file_get_contents($config),true,64,JSON_THROW_ON_ERROR) : [];
    $firstSource=$details['tripSources'][0];
    $behavior=$fixtures[$firstSource['record']][$provider]??'success';
    $reference=hash('sha256',$provider.':'.$operation);
    $file=fopen(private_dir().'/trip-billing-'.$reference.'.json','c+b');
    if (!$file || !flock($file,LOCK_EX)) return ['status'=>'pending'];
    try {
        $previous=stream_get_contents($file);
        $stored=$previous==='' ? null : json_decode($previous,true,64,JSON_THROW_ON_ERROR);
        if (($stored['status']??null)==='saved') return $stored;
        if ($lookup) return ['status'=>'rejected'];
        if ($behavior==='reject-once' && $stored===null) {
            $stored=['status'=>'rejected'];
        } else {
            $stored=['status'=>'saved','id'=>'QA-'.strtoupper($provider).'-'.substr($reference,0,24),
                'number'=>'QA-'.strtoupper(substr($reference,0,10))];
        }
        rewind($file);
        $json=wjson($stored);
        if (fwrite($file,$json)!==strlen($json) || !ftruncate($file,strlen($json)) || !fflush($file)) {
            return ['status'=>'pending'];
        }
        return $behavior==='lost-once' ? ['status'=>'pending'] : $stored;
    } finally {
        fclose($file);
    }
}
