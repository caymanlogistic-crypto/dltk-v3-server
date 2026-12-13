<?php
declare(strict_types=1);
$columns = $initialLayout['columns'];
$initialColumnHidden = $initialLayout['hidden'];
$filtered = $columnFilters || ($catalogGrid ? $catalogGrid['search']!==''
    : ($initialTripWindow!==null ? workspace_vyvoz_filter('q')!=='' : count($rows)>0));
$hideEmpty = $initialTripWindow!==null ? ($initialTripWindow['length']>0 || ($tripDraft && !$filtered))
    : (count($rows) || (!$columnFilters && ($tripDraft || ($showDraftRows && $catalogGrid['search']===''))));
?>
    <?php if ($filterColumns): ?>
    <template id="vitrine-column-filter-form">
      <form class="vitrine-editor" role="dialog" id="vitrine-column-filter-editor" aria-labelledby="vitrine-column-filter-title">
        <h2 class="vitrine-editor-title" id="vitrine-column-filter-title"></h2>
        <div>
          <div class="filter-chips cs-options" data-column-filter-conditions role="group" aria-label="Условия фильтра" hidden></div>
          <div data-column-filter-select></div>
          <div class="vitrine-select-empty" role="status" data-column-filter-loading hidden>Загрузка значений…</div>
          <div class="vitrine-editor-actions">
            <button type="submit" class="btn btn-primary">Сохранить</button>
            <button type="button" class="btn btn-secondary" data-column-filter-cancel>Отмена</button>
            <button type="button" class="btn btn-secondary vitrine-editor-reset" data-column-filter-clear>Сбросить</button>
          </div>
        </div>
      </form>
    </template>
    <?php endif; ?>
    <div class="vitrine-grid-region" data-grid-width="<?= $escape($gridWidth) ?>" data-grid-default-width="<?= $escape($defaultGridWidth) ?>">
    <?php if ($filterColumns): ?>
      <div class="vitrine-active-column-filters" data-column-filter-layer role="group" aria-label="Активные фильтры столбцов" hidden></div>
    <?php endif; ?>
    <section class="table-card vitrine-table-card" aria-label="<?= $escape($directory ? 'Справочник «'.$currentTable['title'].'»' : $currentTable['title']) ?>">
      <div class="table-scroll vitrine-table-scroll"<?= $isAvtovyvoz ? ' data-trip-copy-controls' : '' ?><?= $canReorderCatalogRows || !empty($canReorderTripRows) ? " data-quick-row-order" : "" ?><?= !empty($showTripRowOrder) ? " data-trip-row-order" : "" ?><?= !empty($internationalDates) ? " data-trip-order-saved-only" : "" ?><?= !empty($canReorderTripRows) && workspace_can('field',$orderDateField,'edit',$currentTable['id']) ? " data-trip-row-change-day" : "" ?> tabindex="0" role="region" aria-label="Таблица, прокрутка по горизонтали и вертикали">
        <table class="table vitrine-table<?= !empty($catalogGrid['unloadPoints']) ? ' vitrine-unload-points' : '' ?>" data-freeze-columns<?= (!empty($terminalInvoiceView) || !empty($carrierInboxView)) ? ' data-column-resize-keyboard' : '' ?>
          <?= !empty($tripClientCopy) ? 'data-trip-client-copy' : '' ?>
          data-original-columns="<?= $escape(implode(',',$initialLayout['schema'])) ?>"
          <?php if ($isAvtovyvoz && isset($preferences['tripVatDisplay'])): ?>
          data-trip-vat-income="<?= $escape($preferences['tripVatDisplay']['settings']['income']) ?>"
          data-trip-vat-expense="<?= $escape($preferences['tripVatDisplay']['settings']['expense']) ?>"
          <?php endif; ?>
          <?php if ($initialLayout['widths']): ?>data-initial-widths="<?= $escape(wjson($initialLayout['widths'])) ?>"<?php endif; ?>
          <?php if ($initialLayout['visiblePinned']): ?>data-initial-pinned="<?= $escape(implode(',',$initialLayout['visiblePinned'])) ?>"<?php endif; ?>
          <?php if ($initialTripWindow!==null): ?>data-initial-window="<?= $escape(wjson(array_diff_key($initialTripWindow,['entries'=>true]))) ?>"<?php endif; ?>
          <?php if (workspace_catalog_shows_terminal_requisites($currentTable['catalogKind']??'')): ?>data-terminal-requisites<?php endif; ?>
          <?php if (!empty($catalogGrid['carrierFleet'])): ?>data-carrier-fleet-columns<?php endif; ?>
          <?= ($currentTable['catalogKind']??null)==='clients' ? ' data-client-requisites' : '' ?><?= $isAvtovyvoz ? ' data-row-page-size="'.WORKSPACE_AVTOVYVOZ_PAGE_SIZE.'"' : '' ?><?= $loginArrival ? ' data-vitrine-login-arrival' : '' ?>>
          <caption class="vitrine-sr-only"><?php if ($directory): ?>Справочник «<?= $escape($currentTable['title']) ?>»<?php elseif ($carrierRegisterView || !empty($terminalInvoiceView)): ?><?= $escape($currentTable['title']) ?><?php elseif ($tripView!==''): ?>Автовывоз. <?= $escape(WORKSPACE_TRIP_VIEW_LABELS[$tripView]) ?>.<?php else: ?>Последние непустые строки листа <?= $escape($data['sheetTitle'] ?? 'ВЫВОЗ') ?>. Все исходные столбцы.<?php endif; ?></caption>
          <colgroup><col class="vitrine-row-column"><?php foreach ($columns as $column): ?><col class="vitrine-data-column<?= $columnClass($column) ?>" data-column="<?= $escape($column['letter']) ?>"<?= isset($initialColumnHidden[$column['letter']]) ? ' hidden' : '' ?>><?php endforeach; ?></colgroup>
          <thead><tr><th scope="col" class="vitrine-row-number">Строка</th>
            <?php foreach ($columns as $column): $displayLetter=$column['displayLetter']??$column['letter']; ?>
              <th scope="col" data-column="<?= $escape($column['letter']) ?>"<?= ($column['export']??true) ? '' : ' data-no-export' ?><?= ($column['copy']??true)===false ? ' data-no-copy' : '' ?><?= isset($column['tripInvoiceGroup']) ? ' data-no-row-copy' : '' ?> class="<?= trim($columnClass($column)) ?>"<?= isset($initialColumnHidden[$column['letter']]) ? ' hidden' : '' ?>
                <?php if (!empty($column['carrierTemplateDraft'])): ?>data-column-settings-fixed<?php endif; ?>
                <?php if (isset($column['templateHeading'])): ?>data-column-settings-label="<?= $escape($column['templateHeading']) ?>"<?php endif; ?>>
                <span class="vitrine-column-letter"><?= $escape(empty($column['carrierTemplateDraft']) ? $displayLetter : '') ?><?php if (!$isAvtovyvoz && isset($column['derivedSource'])): ?>
                  <span class="vitrine-derived-icon" role="img" tabindex="0" aria-label="<?= $escape($column['derivedSource']) ?>">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7L12 5"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7L12 19"/></svg>
                  </span><?php endif; ?></span>
                  <?php if (empty($column['carrierTemplateDraft'])): ?>
                  <div class="display-column-controls">
                  <button type="button" class="display-column-hide" data-column-hide aria-label="<?= $escape('Скрыть столбец '.$displayLetter.' '.$column['label']) ?>" aria-haspopup="dialog">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m3 3 18 18M10.6 10.7a2 2 0 0 0 2.7 2.7M9.2 5.3a10.8 10.8 0 0 1 2.8-.4c6 0 10 7.1 10 7.1a17.4 17.4 0 0 1-2.7 3.4M6.3 6.3A18.3 18.3 0 0 0 2 12s4 7.1 10 7.1c1.6 0 3-.5 4.3-1.2"/></svg>
                  </button>
                  <button type="button" class="display-column-drag" data-column-drag aria-label="<?= $escape('Переместить столбец '.$displayLetter.' '.$column['label']) ?>" aria-keyshortcuts="ArrowLeft ArrowRight">
                    <?php require __DIR__.'/vitrine-drag-grip.php'; ?>
                  </button>
                  <button type="button" class="display-column-pin" data-column-pin aria-pressed="<?= isset($initialLayout['pinned'][$column['letter']]) ? 'true' : 'false' ?>" aria-label="<?= $escape('Закрепление столбца '.$displayLetter.' '.$column['label']) ?>">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 17v5m-7-5v-1a2 2 0 0 1 1.1-1.8l1.8-.9A2 2 0 0 0 9 11.5V6H8a2 2 0 0 1 0-4h8a2 2 0 0 1 0 4h-1v5.5a2 2 0 0 0 1.1 1.8l1.8.9A2 2 0 0 1 19 16v1z"/></svg>
                  </button>
                  </div>
                  <?php endif; ?>
                <span class="vitrine-column-label"<?php if (empty($column['carrierTemplateDraft']) && array_key_exists($column['letter'],$filterColumns)): ?> data-column-filter-trigger role="button" tabindex="0" aria-haspopup="dialog" aria-expanded="false" aria-pressed="<?= isset($columnFilters[$column['letter']]) ? 'true' : 'false' ?>" aria-label="<?= $escape('Фильтр столбца '.$displayLetter.' '.$column['label']) ?>"<?php endif; ?>><?= $escape($column['label']!=='' ? $column['label'] : "\u{00A0}") ?></span>
              </th>
            <?php endforeach; ?>
          </tr></thead>
          <?php if (!empty($terminalInvoiceView)): ?>
          <tbody data-terminal-invoice-rows></tbody>
          <?php elseif ($carrierRegisterView): ?>
          <tbody data-register-list-rows></tbody>
          <?php else: ?>
          <tbody id="vitrine-rows">
          <?php $tripRowOrdinals = $isAvtovyvoz ? array_flip($data['rowIds'] ?? []) : []; ?>
          <?php require __DIR__.($initialTripWindow!==null ? '/vitrine-initial-trip-rows.php' : '/vitrine-rows.php'); ?>
          </tbody>
          <?php endif; ?>
          <?php if ($showDraftRows || $tripDraft) require __DIR__.'/vitrine-drafts.php'; ?>
        </table>
        <?php if ($canReorderCatalogRows || !empty($canReorderTripRows)): ?>
        <template id="vitrine-row-drag-template">
          <button type="button" class="vitrine-cell-icon" draggable="<?= empty($canReorderTripRows) ? 'true' : 'false' ?>" data-quick-row-drag aria-keyshortcuts="ArrowUp ArrowDown"><?php require __DIR__.'/vitrine-drag-grip.php'; ?></button>
        </template>
        <?php endif; ?>
        <?php if (!empty($terminalInvoiceView)): ?>
        <div class="vitrine-message vitrine-empty" data-terminal-invoice-empty role="status" hidden></div>
        <?php else: ?>
        <div class="vitrine-message vitrine-empty" <?= $carrierRegisterView ? 'data-register-list-rows-empty hidden' : 'id="vitrine-empty"'.($hideEmpty ? ' hidden' : '') ?> role="status"><?= $carrierRegisterView ? 'Реестров пока нет.' : ($filtered ? 'По вашему запросу ничего не найдено.' : 'В таблице пока нет строк для отображения.') ?></div>
        <?php endif; ?>
      </div>
    </section>
    </div>
