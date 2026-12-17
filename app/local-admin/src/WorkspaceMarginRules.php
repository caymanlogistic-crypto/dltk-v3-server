<?php
declare(strict_types=1);
require_once __DIR__.'/VitrineClipboard.php';
require_once __DIR__.'/WorkspaceTripMargin.php';
require_once __DIR__.'/WorkspaceTripDates.php';

const WORKSPACE_MARGIN_GLOBAL_LABEL = 'ГЛОБАЛЬНОЕ ПРАВИЛО';

function workspace_margin_rule_inputs(): array {
    return ['A'=>'date','B'=>'percent','C'=>'money','E'=>'money','F'=>'percent','G'=>'money'];
}

function workspace_margin_calendar_date(mixed $value): ?string {
    if (!is_string($value)) return null;
    $value=trim($value);
    if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$value,$parts)) {
        [, $year,$month,$day]=$parts;
    } elseif (preg_match('/^([0-9]{1,2})\.([0-9]{1,2})\.([0-9]{2}|[0-9]{4})$/D',$value,$parts)) {
        [, $day,$month,$year]=$parts;
        if (strlen($year)===2) $year='20'.$year;
    } else return null;
    return checkdate((int)$month,(int)$day,(int)$year) ? sprintf('%04d-%02d-%02d',$year,$month,$day) : null;
}

function workspace_margin_rule_date(mixed $value): string {
    $date=is_string($value) ? vitrine_compact_input($value,'date') : null;
    return workspace_margin_calendar_date($date)
        ?? throw new ApiError('invalid_margin_rule_date','Введите действительную дату в формате ДДММГГ.');
}

function workspace_margin_rule_date_label(string $iso): string {
    return implode('.',array_reverse(explode('-',$iso)));
}

function workspace_margin_rule_client_catalog(): ?array {
    return workspace_role_matrix_can('catalog.clients') ? workspace_client_grid_catalog() : null;
}

function workspace_margin_rule_clients(bool $activeOnly=false): array {
    $catalog=workspace_margin_rule_client_catalog();
    if (!$catalog) return [];
    $active=$activeOnly ? " AND e.active=TRUE AND NOT EXISTS (
        SELECT 1 FROM workspace_meta m WHERE m.`key`=CONCAT('catalog_deleted_client_',e.id))" : '';
    return wquery("SELECT e.id,e.name FROM catalog_entries e WHERE e.catalog_id=?$active ORDER BY e.name,e.id",
        [$catalog['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
}

function workspace_margin_rule_client_input(mixed $value,int $existing=0): int {
    if (is_string($value)) {
        if (in_array(trim($value),['',WORKSPACE_MARGIN_GLOBAL_LABEL],true)) {
            return workspace_margin_rule_client_catalog() ? 0 : $existing;
        }
        $key=vitrine_catalog_key($value);
        $names=workspace_margin_rule_clients();
        if (isset($names[$existing]) && vitrine_catalog_key($names[$existing])===$key) return $existing;
        foreach (workspace_margin_rule_clients(true) as $id=>$name) {
            if (vitrine_catalog_key($name)===$key) return (int)$id;
        }
    }
    throw new ApiError('invalid_margin_client','Выберите юрлицо из справочника «Клиенты».');
}

function workspace_margin_rule_key(string $date,int $clientId): string {
    return $clientId ? $date.':'.$clientId : $date;
}

function workspace_margin_rule_percent(mixed $value): ?int {
    if ($value===null || (is_string($value) && trim($value)==='')) return null;
    if (!is_string($value) || !preg_match('/^([0-9]{1,3})(?:[.,]([0-9]{1,2}))?\s*%?$/D',trim($value),$parts)) {
        throw new ApiError('invalid_margin_percent','Укажите процент от 0 до 100, до двух знаков после запятой.');
    }
    $basis=(int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
    if ($basis>10000) throw new ApiError('invalid_margin_percent','Укажите процент от 0 до 100.');
    return $basis;
}

function workspace_margin_rule_money(mixed $value): int {
    if ($value===null || (is_string($value) && trim($value)==='')) return 0;
    $formatted=is_string($value) ? vitrine_compact_input($value,'money') : null;
    if ($formatted===null || $formatted==='' || !vitrine_compact_integer_in_range($formatted,vitrine_compact_integer_bounds('money'))) {
        throw new ApiError('invalid_margin_amount','Укажите сумму от 1 000 до 9 999 999 ₽ целым числом.');
    }
    return (int)str_replace(' ','',$formatted);
}

function workspace_margin_rule_profile(mixed $values,int $clientId=0): array {
    if (!is_array($values)) throw new ApiError('invalid_margin_rule','Заполните параметры минимальной маржи.');
    $profile=['basis'=>workspace_margin_rule_percent($values['B']??null),
        'rubles'=>workspace_margin_rule_money($values['C']??null)];
    if ($clientId) $profile['clientId']=$clientId;
    $cutoff=workspace_margin_rule_money($values['E']??null);
    $aboveBasis=workspace_margin_rule_percent($values['F']??null);
    $aboveRubles=workspace_margin_rule_money($values['G']??null);
    if ($cutoff>0) {
        $profile+=['cutoff'=>$cutoff,'aboveBasis'=>$aboveBasis,'aboveRubles'=>$aboveRubles];
    } elseif ($aboveBasis!==null || $aboveRubles>0) {
        throw new ApiError('invalid_margin_cutoff','Укажите границу дохода для верхней ступени.');
    }
    return $profile;
}

function workspace_margin_rule_percent_label(int $basis): string {
    return rtrim(rtrim(number_format($basis/100,2,',',''),'0'),',');
}

function workspace_margin_rule_values(string $date,array $profile,array $clients=[]): array {
    $money=static fn(int $amount): string=>$amount ? vitrine_compact_input((string)$amount,'money')??'' : '';
    $clientId=$profile['clientId']??0;
    return ['A'=>vitrine_compact_input($date,'date')??workspace_margin_rule_date_label($date),
        'D'=>$clientId ? ($clients[$clientId]??'') : WORKSPACE_MARGIN_GLOBAL_LABEL,
        'E'=>$money($profile['cutoff']??0),
        'B'=>isset($profile['basis']) ? workspace_margin_rule_percent_label($profile['basis']) : '',
        'C'=>$money($profile['rubles']??0),
        'F'=>isset($profile['aboveBasis']) ? workspace_margin_rule_percent_label($profile['aboveBasis']) : '',
        'G'=>$money($profile['aboveRubles']??0)];
}

function workspace_margin_rule_profiles(int $catalogId): array {
    $details=wquery("SELECT e.id,m.value FROM catalog_entries e
        JOIN workspace_meta m ON m.`key`=CONCAT('margin_rule_',e.id) WHERE e.catalog_id=?",[$catalogId])->fetchAll(PDO::FETCH_KEY_PAIR);
    return array_map(static fn(string $value): array=>json_decode($value,true,flags:JSON_THROW_ON_ERROR),$details);
}

function workspace_margin_trip_group_date(array $values): ?string {
    $group=workspace_trip_display_group($values['F']??null,$values['tripClipboardDay']??null);
    return workspace_margin_calendar_date($group);
}

function workspace_trip_can_override_minimum_margin(): bool {
    return in_array('directory_senior_logist',workspace_current_role_codes(),true);
}

function workspace_margin_rule_editions(int $tableId,?array $catalogIds=null): array {
    if ($catalogIds===[]) return [];
    $catalogFilter=$catalogIds===null ? '' : ' AND c.id IN ('.implode(',',array_fill(0,count($catalogIds),'?')).')';
    return wquery("SELECT e.name AS starts,m.value FROM catalog_bindings b
        JOIN catalogs c ON c.id=b.catalog_id AND c.kind='margin-rules'
        JOIN catalog_entries e ON e.catalog_id=c.id AND e.active=TRUE
        JOIN workspace_meta m ON m.`key`=CONCAT('margin_rule_',e.id)
        WHERE b.table_id=? AND b.field_key=''$catalogFilter ORDER BY e.name DESC,e.id DESC",[$tableId,...($catalogIds??[])])->fetchAll();
}

function workspace_margin_rule_tier(int $income,array $profile): array {
    if (isset($profile['cutoff']) && $income>$profile['cutoff']*100) {
        return ['basis'=>$profile['aboveBasis']??null,'rubles'=>$profile['aboveRubles']??0];
    }
    return $profile;
}

function workspace_margin_rule_minimum(int $income,array $profile): int {
    $tier=workspace_margin_rule_tier($income,$profile);
    return max($tier['rubles']*100,intdiv($income*($tier['basis']??0)+9999,10000));
}

function workspace_margin_rule_for_date(array $rules,string $date,int $clientId=0): ?array {
    $common=null;
    foreach ($rules as $rule) {
        if ($rule['starts']>$date) continue;
        $profile=json_decode($rule['value'],true,flags:JSON_THROW_ON_ERROR);
        $rule['profile']=$profile;
        $ruleClient=$profile['clientId']??0;
        if ($clientId && $ruleClient===$clientId) return $rule;
        if (!$ruleClient) $common??=$rule;
        if ($common!==null && !$clientId) break;
    }
    return $common;
}

function workspace_trip_margin_color(array $rules,?string $date,array $values,int $clientId=0,?string $savedExpenseVatRate=null): string {
    if (!$rules || $date===null) return '';
    $income=workspace_trip_income_net_minor($values['X']??null);
    $expense=workspace_trip_expense_net_minor($values['Y']??null,$savedExpenseVatRate??$values['tripExpenseVatRate']??null);
    if ($income===null || $expense===null) return '';
    $rule=workspace_margin_rule_for_date($rules,$date,$clientId);
    if ($rule===null) return '';
    $profile=$rule['profile'];
    return $income-$expense<workspace_margin_rule_minimum($income,$profile) ? 'red' : 'green';
}

// True means an otherwise rejected expense was allowed as an exception.
function workspace_trip_expense_require_income(array $values): int {
    return workspace_trip_income_net_minor($values['X']??null)
        ?? throw new ApiError('expense_income_required','Сначала заполните X «Доход», затем введите Y «Расход».',409);
}

function workspace_margin_rule_trip_client_id(int $catalogId,string $name,?int $recordId=null): int {
    if ($recordId) {
        $reference=wquery('SELECT e.id FROM record_references rr
            JOIN catalog_entries e ON e.id=rr.entry_id AND e.catalog_id=?
            WHERE rr.record_id=? AND rr.field_key=?',[$catalogId,$recordId,'B'])->fetchColumn();
        if ($reference!==false) return (int)$reference;
    }
    return (int)(vitrine_find_catalog_entry($catalogId,$name,true)['id']??0);
}

function workspace_margin_rule_expense_limit(int $tableId,array $values,int $clientId=0): ?array {
    $rules=workspace_margin_rule_editions($tableId);
    if (!$rules) return null;
    $date=workspace_margin_trip_group_date($values);
    if ($date===null) throw new ApiError('margin_rule_missing_date','Для проверки минимальной маржи рейс должен быть в разделе с датой.');
    $rule=workspace_margin_rule_for_date($rules,$date,$clientId);
    $income=workspace_trip_income_net_minor($values['X']??null);
    if ($rule===null || $income===null) return null;
    $profile=workspace_margin_rule_tier($income,$rule['profile']);
    $minimum=workspace_margin_rule_minimum($income,$rule['profile']);
    return ['date'=>$rule['starts'],'profile'=>$profile,'minimum'=>$minimum,'limit'=>$income-$minimum];
}

// True means an otherwise rejected expense was allowed as an exception.
function workspace_margin_rule_check_expense(int $tableId,array $values,string $expense,?array &$rule=null,int $clientId=0): bool {
    workspace_trip_expense_require_income($values);
    $cost=workspace_trip_expense_net_minor($expense,$values['tripExpenseVatRate']??null);
    if ($cost===null) {
        throw new ApiError('expense_vat_confirmation_required','Откройте «Расход» и подтвердите сумму в редакторе.',409);
    }
    $rule=workspace_margin_rule_expense_limit($tableId,$values,$clientId);
    if ($rule===null) return false;
    ['date'=>$date,'profile'=>$profile,'minimum'=>$minimum,'limit'=>$max]=$rule;
    if ($cost<=$max) return false;
    if (workspace_trip_can_override_minimum_margin()) return true;
    $formatted=number_format($minimum/100,$minimum%100 ? 2 : 0,',',' ');
    $percent=isset($profile['basis']) ? workspace_margin_rule_percent_label($profile['basis']).'%' : null;
    $threshold=number_format($profile['rubles'],0,',',' ').' ₽';
    $minimumLabel=$percent===null ? $threshold : ($profile['rubles'] ? $percent.', но не менее '.$threshold : $percent);
    $ruleDate=workspace_margin_rule_date_label($date);
    $reason='По правилу от '.$ruleDate.' минимальная маржа — '.$minimumLabel.'. Для этого рейса нужно сохранить '.$formatted.' ₽ маржи.';
    if ($max<0) throw new ApiError('margin_rule_rejected',$reason.' Доход ниже минимума.');
    throw new ApiError('margin_rule_rejected',$reason.' Максимальный расход без НДС — '.workspace_trip_amount_label($max).' ₽.');
}
