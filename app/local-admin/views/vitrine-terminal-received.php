<?php
declare(strict_types=1);
$searchValue=is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,120) : '';
$recent=($_GET['current']??null)==='1';
$layout=$systemLayout ? ['layoutScope'=>'system'] : [];
$tripViewQuery=['table'=>'vyvoz']+$layout;
$switchQuery=http_build_query(($searchValue==='' ? [] : ['q'=>$searchValue])+$layout+($recent ? [] : ['current'=>'1']));
$switch='/terminal-invoices'.($switchQuery==='' ? '' : '?'.$switchQuery);
$savedList='/terminal-invoices?'.http_build_query(['tab'=>'saved']+$layout);
require __DIR__.'/vitrine-hide-column-dialog.php';
?>
<section class="vitrine-grid-region" data-terminal-invoices data-terminal-received
    data-page="<?= $escape($viewUrl('/terminal-invoices')) ?>"
    data-endpoint="<?= $escape($viewUrl('/api/terminal-invoices?tab=received')) ?>"
    data-archive="<?= $escape($viewUrl('/diadoc-data/archive')) ?>"
    data-saved-invoices="<?= $escape($viewUrl($savedList)) ?>" aria-label="Счета терминалов">
  <section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Виды и настройки Автовывоза">
    <h1>Таблица: <strong>Автовывоз</strong></h1>
    <?php require __DIR__.'/vitrine-trip-view-tabs.php'; ?>
  </section>
  <section class="vitrine-catalog-toolbar" aria-label="Входящие документы терминалов">
    <div class="vitrine-catalog-actions">
      <a class="btn btn-secondary" href="<?= $escape($viewUrl($savedList)) ?>">К сверке счетов</a>
      <?php if ($recent): ?><span role="status">Рейсы с 09.12.2026</span><?php endif; ?>
      <a class="btn btn-secondary" href="<?= $escape($viewUrl($switch)) ?>" data-terminal-invoice-cutoff>
        <?= $recent ? 'Все документы' : 'Показать рейсы с 09.12.2026' ?>
      </a>
    </div>
    <form class="vitrine-catalog-search" method="get" action="<?= $escape($viewUrl('/terminal-invoices')) ?>" data-terminal-invoice-search>
      <?php if ($recent): ?><input type="hidden" name="current" value="1"><?php endif; ?>
      <?php if ($systemLayout): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
      <?php $searchLabel='Номер, терминал или контейнер'; $searchProgress='Поиск документов…'; require __DIR__.'/vitrine-search-field.php'; ?>
      <?php $settingsViewLabel=$currentTable['title']; require __DIR__.'/vitrine-grid-settings-button.php'; ?>
    </form>
  </section>
  <div class="vitrine-message" data-terminal-invoice-error role="alert" hidden>
    <span data-terminal-invoice-error-text></span>
    <button class="btn btn-secondary" type="button" data-terminal-invoice-retry>Повторить загрузку</button>
  </div>
  <?php require __DIR__.'/vitrine-table.php'; ?>
  <div class="vitrine-catalog-toolbar" data-terminal-invoice-pagination hidden>
    <button class="btn btn-secondary" type="button" data-terminal-invoice-more>Показать ещё документы</button>
  </div>
  <dialog class="vitrine-status-dialog" data-terminal-invoice-received-picker aria-labelledby="terminal-received-picker-title">
    <form method="dialog">
      <header class="modal-head">
        <h2 class="modal-title" id="terminal-received-picker-title">Привязать рейс</h2>
        <button class="modal-close" type="submit" value="cancel" aria-label="Закрыть">×</button>
      </header>
      <div class="modal-body">
        <label><span class="field-label">Номер рейса или контейнер</span>
          <input class="field-input" type="search" maxlength="24" data-terminal-invoice-trip-search></label>
        <div data-terminal-invoice-trip-options></div>
        <span role="status" data-terminal-invoice-trip-hint></span>
      </div>
      <footer class="modal-foot"><div class="modal-foot-actions">
        <button class="btn btn-primary" type="submit" value="confirm" disabled>Сохранить привязку</button>
        <button class="btn btn-secondary" type="submit" value="cancel">Отмена</button>
      </div></footer>
    </form>
  </dialog>
</section>
