<button type="button" class="btn btn-primary vitrine-ticket-tab" data-ticket-open
        data-ticket-account="<?= (int)workspace_current_user()['id'] ?>"
        aria-haspopup="dialog" aria-controls="vitrine-ticket-form" hidden>
  <span>Тикеты</span>
  <span class="ws-ticket-count" data-ticket-status="review" aria-hidden="true" hidden></span>
  <span class="ws-ticket-count" data-ticket-status="awaiting_reply" aria-hidden="true" hidden></span>
</button>
<dialog id="vitrine-ticket-form" class="vitrine-catalog-dialog vitrine-ticket-drawer"
        aria-labelledby="vitrine-ticket-title">
  <header class="modal-head">
    <h2 class="modal-title" id="vitrine-ticket-title">Тикеты</h2>
    <button type="button" class="btn btn-secondary" data-ticket-close>Закрыть</button>
  </header>
  <form data-ticket-create hidden>
    <div class="modal-body">
      <label class="field-label" for="vitrine-ticket-description">Что произошло и как должно быть?</label>
      <textarea class="field-input" id="vitrine-ticket-description" name="description"
                rows="6" maxlength="4000"></textarea>
      <div class="vitrine-import-file">
        <input name="attachments" type="file" accept=".png,.jpg,.jpeg,.webp,.pdf,.docx,.xlsx,.csv,.txt" multiple hidden>
        <button class="btn btn-secondary" type="button" data-ticket-file-pick aria-describedby="vitrine-ticket-file-limit">Прикрепить файлы</button>
        <button class="btn btn-secondary" type="button" data-ticket-file-clear hidden>Убрать файлы</button>
      </div>
      <p id="vitrine-ticket-file-limit">До 3 файлов, суммарно до 1,8 МБ.</p>
      <p data-ticket-file-names role="status" hidden></p>
    </div>
    <footer class="modal-foot">
      <button type="button" class="btn btn-secondary" data-ticket-back>К списку</button>
      <button type="submit" class="btn btn-primary">Отправить</button>
    </footer>
  </form>
  <section class="ws-tickets-mine" data-ticket-list-panel aria-labelledby="vitrine-my-tickets-title">
    <div class="ws-ticket-mine-header">
      <h3 id="vitrine-my-tickets-title">Мои тикеты</h3>
      <button class="btn btn-primary" type="button" data-ticket-new>Новый тикет</button>
    </div>
    <div data-ticket-mine aria-live="polite">
      <p data-ticket-mine-message></p>
      <ul class="ws-tickets-mine-list" data-ticket-mine-list></ul>
    </div>
    <button class="btn btn-secondary" type="button" data-ticket-mine-more hidden>Показать ещё</button>
  </section>
  <section class="ws-tickets-mine" data-ticket-detail-panel hidden>
    <button class="btn btn-secondary" type="button" data-ticket-back>К списку</button>
    <div data-ticket-detail></div>
  </section>
</dialog>
