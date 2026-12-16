<?php
declare(strict_types=1);
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Управление таблицей">
  <h1>Таблица: <strong><?= $escape(onec_data_title()) ?></strong></h1>
  <?php
    $connectionTabs=array_map(static fn(array $tab): string=>$tab[0],ONEC_DATA_TABS);
    $connectionTabs[ONEC_RECEIVABLES_TAB]=ONEC_RECEIVABLES_TITLE;
    $activeConnectionTab=$data['onecTab'];
    $connectionTabPath='onec_data_path';
    $dataTabsLabel='Данные 1С';
    require __DIR__.'/vitrine-connection-data-tabs.php';
  ?>
  <?php if ($receivables=$data['onecReceivables']??null): ?>
    <?php $today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d'); ?>
    <?php if ($receivables['date']!==null): ?>
      <a class="btn btn-secondary" href="<?= $escape($viewUrl(onec_data_path(ONEC_RECEIVABLES_TAB))) ?>">Текущие остатки</a>
    <?php endif; ?>
    <form class="vitrine-catalog-search" method="post" action="<?= $escape($viewUrl('/api/system/onec-receivables')) ?>"
          data-onec-receivable-form data-report-date="<?= $escape($receivables['date']??'') ?>"
          data-pending="<?= $receivables['queued'] || $receivables['running'] ? '1' : '0' ?>">
      <input class="field-input" type="date" name="date" required aria-label="Дата отчёта"
             min="1000-01-01" max="<?= $escape($today) ?>" value="<?= $escape($receivables['date']??$today) ?>">
      <button class="btn btn-primary" type="submit">Сформировать отчёт</button>
    </form>
  <?php endif; ?>
</section>
<?php if (!empty($receivables) && ($receivables['updatedAt']!==null || !empty($catalogGrid['notice']))): ?>
<section class="vitrine-message" aria-live="polite">
  <?php if ($receivables['updatedAt']!==null): ?>
    <p><?= $receivables['date']===null ? 'Остатки на '.$escape($receivables['balanceAt']).' МСК'
        : 'Остатки на конец '.(new DateTimeImmutable($receivables['date']))->format('d.m.Y') ?>
      · сформировано <?= $escape($receivables['updatedAt']) ?> МСК</p>
  <?php endif; ?>
  <?php if (!empty($catalogGrid['notice'])): ?><p><?= $escape($catalogGrid['notice']) ?></p><?php endif; ?>
</section>
<?php endif; ?>
