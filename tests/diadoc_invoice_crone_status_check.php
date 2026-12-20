<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceCrone.php';

function runtime_config(): array {
    return ['DIADOC_INCOMING_INVOICE_WORKFLOW_V2'=>$GLOBALS['workflowV2']];
}

function wquery(string $sql,array $args=[]): object {
    $result=match (true) {
        str_contains($sql,'FROM crone_job_schedules')=>['enabled'=>$GLOBALS['scheduleEnabled'],
            'interval_minutes'=>5,'version'=>1,'next_run_at'=>'2026-12-20 19:00:00',
            'last_run_id'=>null,'last_success_at'=>null,'requested_by'=>null],
        str_contains($sql,'information_schema.tables')=>3,
        str_contains($sql,'information_schema.statistics')=>3,
        str_contains($sql,'information_schema.columns')=>$GLOBALS['schemaReady'] ? 5 : 4,
        default=>throw new RuntimeException('Unexpected CRONE query'),
    };
    return new class ($result) {
        public function __construct(private mixed $result) {}
        public function fetch(): mixed { return $this->result; }
        public function fetchColumn(): mixed { return $this->result; }
    };
}

$cases=[
    ['0',true,true,false],
    ['1',true,false,false],
    ['1',false,true,true],
    ['1',true,true,true],
];
foreach ($cases as [$workflowV2,$scheduleEnabled,$schemaReady,$expected]) {
    $status=crone_status(CRONE_DIADOC_INVOICES_JOB);
    if ($status['enabled']!==$scheduleEnabled || $status['automaticPostingEnabled']!==$expected) {
        throw new RuntimeException('Invoice CRONE schedule and posting readiness must be independent');
    }
}
if (array_key_exists('automaticPostingEnabled',crone_status(CRONE_ONEC_JOB))) {
    throw new RuntimeException('Other CRONE jobs must retain their response shape');
}
echo "Invoice CRONE posting readiness checks passed.\n";
