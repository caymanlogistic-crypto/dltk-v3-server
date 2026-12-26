<?php declare(strict_types=1); ?>
<?php // Reuse the standard keyboard focus of the party editor for all transport actions. ?>
<dialog class="vitrine-editor vitrine-client-relations-dialog vitrine-consignee-editor" id="carrier-fleet-dialog" data-catalog-id="<?= (int)$catalogGrid['id'] ?>" aria-labelledby="carrier-fleet-title">
  <h2 class="vitrine-editor-title" id="carrier-fleet-title">Транспорт перевозчика</h2>
  <section data-carrier-fleet-list>
    <input class="field-input vitrine-editor-field" type="search" maxlength="160" autocomplete="off"
           data-carrier-fleet-search aria-label="Поиск по технике" placeholder="Госномер, марка или тип">
    <div class="vitrine-client-relations-scroll">
      <table class="vitrine-client-relations-table" aria-label="Транспорт перевозчика">
        <thead><tr><th scope="col" aria-label="Действия"></th><th scope="col">Госномер</th><th scope="col">Марка</th><th scope="col">Тип</th></tr></thead>
        <tbody data-carrier-fleet-rows>
          <tr data-carrier-fleet-empty hidden><td colspan="4" class="vitrine-client-relations-empty">
            <span role="status"></span>
          </td></tr>
        </tbody>
      </table>
    </div>
    <div class="vitrine-editor-actions">
      <button class="btn btn-primary" type="button" data-carrier-fleet-add="tractors" hidden>Добавить тягач</button>
      <button class="btn btn-secondary" type="button" data-carrier-fleet-add="trailers" hidden>Добавить полуприцеп</button>
      <button class="btn btn-secondary" type="button" data-carrier-fleet-close autofocus>Закрыть</button>
    </div>
  </section>
  <form data-carrier-fleet-form hidden>
    <label class="vitrine-editor-field-group"><span class="field-label">Госномер</span><input class="field-input vitrine-editor-field" name="plate" maxlength="40" required></label>
    <label class="vitrine-editor-field-group"><span class="field-label">Марка</span><input class="field-input vitrine-editor-field" name="brand" maxlength="160"></label>
    <div class="vitrine-editor-actions">
      <button class="btn btn-primary" type="submit">Сохранить</button>
      <button class="btn btn-secondary" type="button" data-carrier-fleet-cancel>Отмена</button>
    </div>
  </form>
  <form data-carrier-fleet-delete hidden>
    <p data-carrier-fleet-confirm></p>
    <div class="vitrine-editor-actions">
      <button class="btn btn-primary" type="submit">Удалить</button>
      <button class="btn btn-secondary" type="button" data-carrier-fleet-cancel>Отмена</button>
    </div>
  </form>
  <div class="ctx-menu vitrine-directory-row-menu" data-carrier-fleet-menu role="menu" aria-label="Действия с транспортом" hidden>
    <button class="ctx-item is-danger" type="button" role="menuitem">Удалить строку</button>
  </div>
</dialog>
