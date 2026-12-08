<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripMargin.php';

const WORKSPACE_EXPENSE_VAT_OPTIONS = [
    'none'=>'Без НДС',
    '0'=>'0%',
    '5'=>'5%',
    '7'=>'7%',
    '10'=>'10%',
    '20'=>'20%',
    '22'=>'22%',
];

function workspace_expense_vat_rate(mixed $value): ?string {
    return is_string($value) && array_key_exists($value,WORKSPACE_EXPENSE_VAT_OPTIONS) ? $value : null;
}

function workspace_expense_vat_amounts(int $amount,string $side,string $rate): array {
    $factor=100+(int)$rate;
    if ($side==='net') {
        return ['gross'=>intdiv($amount*$factor+50,100),'net'=>$amount];
    }
    return ['gross'=>$amount,'net'=>intdiv($amount*100+intdiv($factor,2),$factor)];
}

function workspace_expense_vat_can_choose(): bool {
    return (bool)array_intersect(['superadmin','logist','directory_senior_logist'],workspace_current_role_codes());
}

function workspace_expense_vat_can_complete_legacy(): bool {
    return (bool)array_intersect(['manager','directory_senior_manager'],workspace_current_role_codes());
}

function workspace_expense_vat_needs_review(mixed $amount,?string $rate): bool {
    return $rate===null && (workspace_trip_amount_minor($amount)??0)>0;
}

function workspace_expense_vat_require_legacy_logist(): void {
    if (!workspace_expense_vat_can_choose()) {
        throw new ApiError('expense_vat_confirmation_logist','Подтвердить старый расход может логист.',403);
    }
}

function workspace_expense_vat_input(mixed $value): array {
    $rate=is_array($value) ? workspace_expense_vat_rate($value['rate']??null) : null;
    $side=is_array($value) ? ($value['side']??null) : null;
    if ($rate===null || !in_array($side,['gross','net'],true)) {
        throw new ApiError('invalid_expense_vat','Выберите ставку НДС и укажите сумму расхода.');
    }
    return ['rate'=>$rate,'side'=>$side];
}

function workspace_expense_vat_carrier_rates(): array {
    $rows=wquery("SELECT SUBSTRING(`key`,13),JSON_UNQUOTE(value) FROM workspace_meta
        WHERE `key` LIKE 'carrier=_vat=_%' ESCAPE '='")->fetchAll(PDO::FETCH_KEY_PAIR);
    return array_filter($rows,static fn($rate): bool=>workspace_expense_vat_rate($rate)!==null);
}

function workspace_expense_vat_carrier_rate(int $carrierId): ?string {
    if (!$carrierId) return null;
    $stored=wquery('SELECT JSON_UNQUOTE(value) FROM workspace_meta WHERE `key`=?',
        ['carrier_vat_'.$carrierId])->fetchColumn();
    return workspace_expense_vat_rate($stored);
}

function workspace_expense_vat_select(int $carrierId,?string $tripRate,?string $submitted,
    bool $sameCarrierCopy=false,bool $completeLegacy=false): string {
    $default=$tripRate===null ? workspace_expense_vat_carrier_rate($carrierId) : null;
    $current=$tripRate??$default;
    if ($completeLegacy && $current!==null) workspace_expense_vat_require_legacy_logist();
    if ($submitted===null && $current!==null) return $current;
    $mayReuseCopiedRate=$sameCarrierCopy && $current!==null;
    $mayCompleteLegacy=$current===null && $completeLegacy && workspace_expense_vat_can_complete_legacy();
    if ($submitted===null || ($submitted!==$current && !$mayReuseCopiedRate && !$mayCompleteLegacy && !workspace_expense_vat_can_choose())) {
        throw new ApiError('expense_vat_required',$current===null
            ? 'Сначала логисту нужно выбрать ставку НДС перевозчика в поле «Расход».'
            : 'Ставку НДС может изменить логист.',409);
    }
    if ($current===null) {
        wquery('SELECT id FROM catalog_entries WHERE id=? FOR UPDATE',[$carrierId]);
        $default=workspace_expense_vat_carrier_rate($carrierId);
        if ($default!==null && ($default!==$submitted || ($completeLegacy && !workspace_expense_vat_can_choose()))) {
            throw new ApiError('expense_vat_conflict','Ставку для перевозчика уже указали. Откройте расход заново.',409);
        }
        if ($default===null) {
            wquery('INSERT INTO workspace_meta (`key`,value) VALUES(?,?)',
                ['carrier_vat_'.$carrierId,wjson($submitted)]);
        }
    }
    return $submitted;
}

function workspace_expense_vat_gross(string $value,string $side,string $rate): string {
    $amount=workspace_trip_amount_minor($value);
    if ($amount===null || $amount<0 || $amount>999999900) {
        throw new ApiError('invalid_expense_vat_amount','Укажите сумму расхода в рублях с точностью до копейки.');
    }
    $gross=workspace_expense_vat_amounts($amount,$side,$rate)['gross'];
    if ($gross<100000 || $gross>999999900) {
        throw new ApiError('invalid_expense_vat_amount','Расход с НДС должен быть от 1 000 до 9 999 999 ₽.');
    }
    return workspace_trip_amount_label($gross);
}
