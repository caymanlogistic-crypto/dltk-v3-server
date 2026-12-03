<?php
declare(strict_types=1);
?>
<dialog class="vitrine-catalog-dialog" id="tariff-discount-editor" data-tariff-discount-dialog
        data-catalog-id="<?= $discountEditor['catalogId'] ?>"
        data-directory="<?= $discountEditor['directory'] ? '1' : '0' ?>"
        data-options="<?= $escape(wjson($discountEditor['options'])) ?>"
        aria-labelledby="tariff-discount-title">
  <form class="vitrine-directory-import-form" data-tariff-discount-editor
        data-endpoint="<?= $escape($viewUrl('/api/vitrine/terminal-tariff-discount')) ?>"
        data-today="<?= $escape($discountEditor['today']) ?>">
    <header class="modal-head">
      <h2 class="modal-title" id="tariff-discount-title">Скидка на терминальную обработку</h2>
    </header>
    <div class="modal-body">
      <p data-discount-context hidden></p>
      <?php if ($discountEditor['directory']): ?>
      <div class="vitrine-editor-field-group" data-discount-terminal-picker hidden>
        <span class="field-label" id="tariff-discount-terminal-label">Терминал</span>
      </div>
      <div class="vitrine-editor-field-group" data-discount-rate-picker hidden>
        <span class="field-label" id="tariff-discount-rate-label">Обработка, режим и размер</span>
      </div>
      <?php endif; ?>
      <div class="vitrine-editor-field-group">
        <label class="field-label" for="terminal-handling-discount">Скидка, %</label>
        <input class="field-input" type="text" name="discount" id="terminal-handling-discount"
               inputmode="decimal" maxlength="6" placeholder="По прайсу" autocomplete="off">
      </div>
      <div class="vitrine-editor-field-group">
        <label class="field-label" for="terminal-handling-discount-date">Действует с</label>
        <input class="field-input" type="text" name="effectiveFrom" id="terminal-handling-discount-date"
               inputmode="numeric" required>
      </div>
      <output class="tariff-discount-total" aria-live="polite"></output>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-primary" type="submit">Сохранить</button>
      <button class="btn btn-secondary" type="button" data-discount-cancel>Отмена</button>
    </footer>
  </form>
</dialog>
