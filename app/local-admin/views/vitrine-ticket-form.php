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
    <button type="button" class="btn btn-ghost ws-ticket-compact" data-ticket-close>Закрыть</button>
  </header>
  <div data-ticket-overview>
    <form data-ticket-create data-max-files="<?= WORKSPACE_TICKET_FILE_LIMIT ?>" data-max-file-bytes="<?= WORKSPACE_TICKET_BYTES_LIMIT ?>">
      <div class="modal-body">
        <label class="field-label" for="vitrine-ticket-description">Что произошло и как должно быть?</label>
        <textarea class="field-input" id="vitrine-ticket-description" name="description"
                  rows="3" maxlength="4000"></textarea>
        <div class="file-dropzone text-center" data-ticket-dropzone>
          <strong>Перетащите файлы сюда</strong>
          <span class="field-msg" id="vitrine-ticket-file-limit">Ctrl+V для картинки. До <?= WORKSPACE_TICKET_FILE_LIMIT ?> файлов, суммарно до <?= intdiv(WORKSPACE_TICKET_BYTES_LIMIT, 1_000_000) ?> МБ.</span>
        </div>
        <div class="ws-ticket-form-actions">
          <div class="vitrine-import-file">
            <input name="attachments" type="file" accept=".png,.jpg,.jpeg,.webp,.pdf,.docx,.xlsx,.csv,.txt" multiple hidden>
            <button class="btn btn-ghost ws-ticket-compact" type="button" data-ticket-file-pick aria-describedby="vitrine-ticket-file-limit">Прикрепить файлы</button>
            <button class="btn btn-ghost ws-ticket-compact" type="button" data-ticket-file-clear hidden>Убрать файлы</button>
          </div>
          <button type="submit" class="btn btn-primary ws-ticket-compact">Отправить</button>
        </div>
        <p data-ticket-file-names role="status" hidden></p>
      </div>
    </form>
    <section class="ws-tickets-mine" aria-labelledby="vitrine-my-tickets-title">
      <h3 id="vitrine-my-tickets-title">Мои тикеты</h3>
      <div data-ticket-mine aria-live="polite">
        <p data-ticket-mine-message></p>
        <ul class="ws-tickets-mine-list" data-ticket-mine-list></ul>
      </div>
      <button class="btn btn-ghost ws-ticket-compact" type="button" data-ticket-mine-more hidden>Показать ещё</button>
    </section>
  </div>
  <section class="ws-tickets-mine" data-ticket-detail-panel hidden>
    <button class="btn btn-ghost ws-ticket-compact" type="button" data-ticket-back>К списку</button>
    <div data-ticket-detail></div>
  </section>
</dialog>
