<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripVatAmounts.php';

function workspace_trip_margin_enabled(array $table): bool {
    if ($table['slug']!=='vyvoz') return false;
    $labels=array_column($table['columns'],'label','letter');
    foreach (['X'=>'доход','Y'=>'расход','Z'=>'маржа'] as $column=>$label) {
        if (mb_strtolower(trim($labels[$column]??''))!==$label) return false;
    }
    return true;
}

// Use integer hundredths so archived fractional amounts subtract exactly.
function workspace_trip_amount_minor(mixed $value): ?int {
    if (is_float($value)) $value=number_format($value,2,'.','');
    if (!is_string($value) && !is_int($value)) return null;
    if (!preg_match('/^([+-]?)((?:[0-9]+|[0-9]{1,3}(?:[ \x{00A0}\x{202F}][0-9]{3})+))(?:[.,]([0-9]{1,2}))?$/uD',
        trim((string)$value),$parts)) return null;
    $whole=str_replace([' ',"\u{00A0}","\u{202F}"],'',$parts[2]);
    if (strlen($whole)>12) return null;
    $minor=(int)$whole*100+(int)str_pad($parts[3]??'',2,'0');
    return $parts[1]==='-' ? -$minor : $minor;
}

function workspace_trip_income_net_minor(mixed $gross): ?int {
    $amount=workspace_trip_amount_minor($gross);
    return $amount===null ? null : workspace_trip_gross_to_net_minor($amount,22);
}

function workspace_trip_expense_net_minor(mixed $gross,mixed $rate): ?int {
    $amount=workspace_trip_amount_minor($gross);
    $savedRate=workspace_expense_vat_rate($rate);
    return $amount===null || $savedRate===null ? null : workspace_trip_gross_to_net_minor($amount,(int)$savedRate);
}

function workspace_trip_margin(array $values,?string $savedExpenseVatRate=null): string {
    $income=workspace_trip_income_net_minor($values['X']??null);
    $cost=workspace_trip_expense_net_minor($values['Y']??null,$savedExpenseVatRate??$values['tripExpenseVatRate']??null);
    if ($income===null || $cost===null) return '';
    return workspace_trip_amount_label($income-$cost);
}

function workspace_trip_invoice_margin_value(?int $income,?int $cost): string {
    return $income===null || $cost===null ? '' : workspace_trip_amount_label($income-$cost);
}

function workspace_trip_invoice_margin(array $values,array $inputs): string {
    [$income,$cost]=$inputs;
    return workspace_trip_invoice_margin_value(
        workspace_trip_amount_minor($values[$income]??null),workspace_trip_amount_minor($values[$cost]??null));
}

function workspace_trip_terminal_total_values(?string $clientTotal,mixed $terminalTotal): array {
    $income=workspace_trip_amount_minor($clientTotal);
    $expense=workspace_trip_amount_minor($terminalTotal);
    return [
        'DC'=>$income===null ? '' : workspace_trip_amount_label($income),
        'DD'=>$expense===null ? '' : workspace_trip_amount_label($expense),
        'DE'=>$income===null || $expense===null ? '' : workspace_trip_amount_label($income-$expense),
    ];
}

function workspace_trip_amount_label(int $minor): string {
    $absolute=abs($minor);
    $whole=vitrine_compact_input((string)intdiv($absolute,100),'money');
    $fraction=$absolute%100;
    return ($minor<0 ? '-' : '').$whole.($fraction ? ','.str_pad((string)$fraction,2,'0',STR_PAD_LEFT) : '');
}

function workspace_trip_margin_display(string $value): string {
    $minor=workspace_trip_amount_minor($value);
    if ($minor===null) return $value;
    $rounded=intdiv(abs($minor)+50,100)*100;
    return workspace_trip_amount_label($minor<0 ? -$rounded : $rounded);
}
