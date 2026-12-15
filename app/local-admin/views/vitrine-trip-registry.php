<?php
declare(strict_types=1);
$registryColumns=$initialLayout['columns'];
?>
<section class="vitrine-catalog-toolbar" aria-label="Управление таблицей">
  <h1><strong>Реестр рейсов</strong></h1>
  <?php require __DIR__.'/vitrine-grid-settings-button.php'; ?>
  <form class="vitrine-catalog-search" data-registry-filters data-endpoint="<?= $escape($viewUrl('/api/trip-registry')) ?>" novalidate>
    <label>
      <span class="vitrine-sr-only">Перевозчик</span>
      <select class="field-input" name="carrier" aria-label="Перевозчик">
        <option value="">Все перевозчики</option>
        <?php foreach ($data['carriers'] as $entry): ?>
        <option value="<?= (int)$entry['id'] ?>"><?= $escape($entry['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="vitrine-tariff-edition"><span class="field-label">С</span>
      <input class="field-input" type="date" name="start" value="<?= $escape($data['start']) ?>" required>
    </label>
    <label class="vitrine-tariff-edition"><span class="field-label">По</span>
      <input class="field-input" type="date" name="end" value="<?= $escape($data['end']) ?>" required>
    </label>
    <span role="status" data-registry-count></span>
    <button class="btn btn-primary" type="button" disabled>Экспорт в Excel</button>
  </form>
</section>
<div class="vitrine-grid-region" data-carrier-registers data-grid-width="<?= $escape($gridWidth) ?>" data-grid-default-width="<?= $escape($defaultGridWidth) ?>">
  <section class="table-card vitrine-table-card" aria-label="Реестр рейсов">
    <div class="table-scroll vitrine-table-scroll" tabindex="0" role="region" aria-label="Таблица, прокрутка по горизонтали и вертикали">
      <table class="table vitrine-table" aria-label="Реестр рейсов" data-freeze-columns data-column-resize-keyboard
        data-original-columns="<?= $escape(implode(',',$initialLayout['schema'])) ?>"
        <?php if ($initialLayout['widths']): ?>data-initial-widths="<?= $escape(wjson($initialLayout['widths'])) ?>"<?php endif; ?>
        <?php if ($initialLayout['visiblePinned']): ?>data-initial-pinned="<?= $escape(implode(',',$initialLayout['visiblePinned'])) ?>"<?php endif; ?>>
        <colgroup><col class="vitrine-row-column">
          <?php foreach ($registryColumns as $column): ?>
          <col class="vitrine-data-column" data-column="<?= $escape($column['letter']) ?>"<?= isset($initialLayout['hidden'][$column['letter']]) ? ' hidden' : '' ?>>
          <?php endforeach; ?>
        </colgroup>
        <thead><tr>
          <th scope="col" class="vitrine-row-number">
            <label class="vitrine-billing-row-number">
              <input class="ui-checkbox" data-registry-all type="checkbox" aria-label="Выбрать все рейсы" disabled>
              <span>Рейс</span>
            </label>
          </th>
          <?php foreach ($registryColumns as $column): $displayLetter=$column['letter']; ?>
          <th scope="col" data-column="<?= $escape($displayLetter) ?>" data-field="<?= $escape($column['field']) ?>"
            <?= isset($initialLayout['hidden'][$displayLetter]) ? 'hidden' : '' ?>>
            <span class="vitrine-column-letter"><?= $escape($displayLetter) ?></span>
            <?php require __DIR__.'/vitrine-column-controls.php'; ?>
            <span class="vitrine-column-label"><?= $escape($column['label']) ?></span>
          </th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody data-registry-rows></tbody>
      </table>
    </div>
  </section>
</div>
<?php require __DIR__.'/vitrine-hide-column-dialog.php'; ?>
