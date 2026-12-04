<button type="button" class="btn btn-primary vitrine-ticket-tab" data-ticket-open
        data-ticket-account="<?= (int)workspace_current_user()['id'] ?>"
        aria-haspopup="dialog" aria-controls="vitrine-ticket-form" hidden>Тикеты</button>
<dialog id="vitrine-ticket-form" class="vitrine-catalog-dialog vitrine-ticket-drawer"
        aria-labelledby="vitrine-ticket-title">
  <form data-ticket-create>
    <header class="modal-head"><h2 class="modal-title" id="vitrine-ticket-title">Тикеты</h2></header>
    <div class="modal-body">
      <label class="field-label" for="vitrine-ticket-description">Что произошло и как должно быть?</label>
      <textarea class="field-input" id="vitrine-ticket-description" name="description"
                rows="7" maxlength="4000" required autofocus aria-describedby="vitrine-ticket-context"></textarea>
      <p id="vitrine-ticket-context">К тикету приложатся страница и краткая история действий в ЛК.</p>
    </div>
    <footer class="modal-foot">
      <button type="button" class="btn btn-secondary" data-ticket-close>Закрыть</button>
      <button type="submit" class="btn btn-primary">Отправить</button>
    </footer>
  </form>
</dialog>
