<?php
declare(strict_types=1);

function diagnostics_host_overview(array $history, bool $healthy, int $now): array {
    $unknown = ['title'=>'Нет свежих данных', 'tone'=>'info', 'mark'=>'i',
        'fact'=>'Для оценки нужны свежие замеры процессора и памяти сервера.'];
    $streak = array_slice($history, 0, 3);
    if (!$healthy || count($streak) !== 3) return $unknown;
    $cpu = $memory = $disk = [];
    $previous = null;
    foreach ($streak as $entry) {
        if (!is_array($entry) || !isset($entry[0], $entry[1]) || !is_array($entry[1])) return $unknown;
        [$timestamp, $snapshot] = $entry;
        if (!is_int($timestamp) || $now < $timestamp || $now-$timestamp > 65
            || ($previous === null && $now-$timestamp > 25)
            || ($previous !== null && ($previous-$timestamp < 8 || $previous-$timestamp > 25))) return $unknown;
        $host = $snapshot['host'] ?? [];
        $previous = $timestamp;
        $value = $host['cpu_pct'] ?? null;
        if (($host['available'] ?? false) && is_numeric($value) && $value >= 0 && $value <= 100) $cpu[] = $value;
        $total = $host['memory_total_mib'] ?? null;
        $free = $host['memory_available_mib'] ?? null;
        if (($host['available'] ?? false) && is_int($total) && is_int($free) && $total > 0 && $free >= 0 && $free <= $total) {
            $memory[] = 100*($total-$free)/$total;
        }
        $delay = $host['disk_delay_ms'] ?? null;
        $some = $host['pressure']['io']['some'] ?? null;
        $full = $host['pressure']['io']['full'] ?? null;
        if (($host['platform'] ?? null) === 'Linux' && is_numeric($delay) && $delay >= 0
            && is_numeric($some) && $some >= 0 && $some <= 100
            && is_numeric($full) && $full >= 0 && $full <= $some) $disk[] = [$delay, $some, $full];
    }

    $values = ['Процессор'=>[$cpu, 80], 'ОЗУ'=>[$memory, 85]];
    $limits = $high = $available = [];
    foreach ($values as $label=>[$samples, $warn]) {
        if (count($samples) !== 3) continue;
        $low = (int)floor(min($samples));
        $peak = (int)ceil(max($samples));
        $fact = $label.' '.$low.($low !== $peak ? '–'.$peak : '').' %';
        $available[] = $fact;
        if ($low >= 95) $limits[] = $fact;
        if ($low >= $warn) $high[] = $fact;
    }
    if (count($disk) === 3) {
        $delay = (int)floor(min(array_column($disk, 0)));
        $some = (int)floor(min(array_column($disk, 1)));
        $full = (int)floor(min(array_column($disk, 2)));
        if ($delay >= 75 && $full >= 30) $limits[] = 'диск от '.$delay.' мс, общее ожидание ввода-вывода от '.$full.' %';
        elseif ($delay >= 30 && $some >= 10) $high[] = 'диск от '.$delay.' мс, ожидание ввода-вывода от '.$some.' %';
    }
    if ($limits) return ['title'=>'На пределе','tone'=>'error','mark'=>'!',
        'fact'=>implode(', ', $limits).' в каждом из трёх последних замеров.'];
    if ($high) return ['title'=>'Высокая нагрузка','tone'=>'warning','mark'=>'!',
        'fact'=>implode(', ', $high).' в каждом из трёх последних замеров.'];
    if (count($available) !== count($values)) return $unknown;
    return ['title'=>'Справляется','tone'=>'success','mark'=>'✓',
        'fact'=>implode(', ', $available).' за три замера. По этим показателям устойчивого превышения нет.'];
}

function diagnostics_overview_names(array $people): array {
    $ids = array_values(array_unique(array_filter(array_column(array_slice($people, 0, 4), 'actor'), 'is_int')));
    if (!$ids) return [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return wquery("SELECT id,name FROM users WHERE id IN ($placeholders)", $ids)->fetchAll(PDO::FETCH_KEY_PAIR);
}

function diagnostics_human_range(array $range): string {
    return 'от '.diagnostics_human_time($range[0]).' до '.diagnostics_human_time($range[1]);
}

function diagnostics_human_time(int $ms): string {
    if ($ms < 1000) return $ms.' мс';
    $seconds = number_format($ms/1000, $ms % 1000 === 0 ? 0 : 1, ',', ' ');
    return $seconds.' с';
}
