<?php $canSendAnnouncements=workspace_announcements_can_send(); ?>
<dialog id="workspace-announcements" class="modal registry-ui-modal registry-ui-modal--confirmation"
        aria-labelledby="workspace-announcement-title"
        data-announcement-endpoint="<?= htmlspecialchars(app_url_path('/api/workspace/announcements'),ENT_QUOTES,'UTF-8') ?>"
        data-announcement-actor="<?= htmlspecialchars(workspace_current_user()['name'],ENT_QUOTES,'UTF-8') ?>">
  <header class="modal-head">
    <h2 class="modal-title" id="workspace-announcement-title">Мои уведомления</h2>
    <button class="btn btn-ghost" type="button" data-announcement-close>Закрыть</button>
  </header>
  <?php if ($canSendAnnouncements): ?>
  <div class="modal-body" data-announcement-navigation hidden>
    <div class="vitrine-catalog-actions">
      <button class="btn btn-secondary" type="button" data-announcement-view="compose">Новое сообщение</button>
      <button class="btn btn-secondary" type="button" data-announcement-view="register">Журнал рассылок</button>
    </div>
  </div>
  <form class="registry-ui-modal-form" data-announcement-compose novalidate hidden>
    <div class="modal-body registry-ui-modal-grid">
      <label class="field-label" for="announcement-subject">Заголовок</label>
      <input id="announcement-subject" class="field-input" name="title" maxlength="120" required>
      <div class="field-label" id="announcement-body-label">Сообщение</div>
      <div class="vitrine-catalog-actions">
        <button class="btn btn-secondary" type="button" data-announcement-format="bold" aria-pressed="false">Жирный</button>
        <button class="btn btn-secondary" type="button" data-announcement-format="list" aria-pressed="false">Список</button>
        <button class="btn btn-secondary" type="button" data-announcement-format="link" aria-expanded="false" aria-controls="announcement-link-fields">Ссылка</button>
      </div>
      <div id="announcement-link-fields" class="registry-ui-modal-grid" hidden>
        <label class="field-label" for="announcement-link-caption">Текст ссылки</label>
        <input id="announcement-link-caption" class="field-input" maxlength="160">
        <label class="field-label" for="announcement-link-url">Адрес ссылки</label>
        <input id="announcement-link-url" class="field-input" inputmode="url" maxlength="500">
        <button class="btn btn-secondary" type="button" data-announcement-link-insert>Вставить ссылку</button>
      </div>
      <div id="announcement-body" class="field-textarea ws-tickets-description" contenteditable="true"
           role="textbox" aria-labelledby="announcement-body-label" aria-multiline="true"
           aria-required="true"></div>
      <fieldset class="ws-checks">
        <legend class="field-label">Получатели</legend>
        <label><input class="ui-checkbox" type="checkbox" name="audience" value="all"> Все активные сотрудники</label>
        <label><input class="ui-checkbox" type="checkbox" name="audience" value="managers"> Менеджеры</label>
        <label><input class="ui-checkbox" type="checkbox" name="audience" value="logists"> Логисты</label>
        <label><input class="ui-checkbox" type="checkbox" name="audience" value="dispatchers"> Диспетчеры</label>
      </fieldset>
      <div class="field">
        <div class="field-label" id="announcement-tone-label">Цвет уведомления</div>
        <div data-announcement-tone></div>
      </div>
      <label class="checkbox-inline"><input class="ui-checkbox" type="checkbox" name="requiresAck"> Требуется подтверждение ознакомления</label>
      <fieldset class="ws-checks">
        <legend class="field-label">Отправка</legend>
        <label class="radio-item"><input type="radio" name="timing" value="now" checked><span class="radio-mark" aria-hidden="true"></span><span class="radio-label">Сейчас</span></label>
        <label class="radio-item"><input type="radio" name="timing" value="later"><span class="radio-mark" aria-hidden="true"></span><span class="radio-label">По расписанию</span></label>
      </fieldset>
      <div class="form-grid-2" data-announcement-datetime hidden>
        <div class="field">
          <label class="field-label" for="announcement-schedule-date">Дата отправки</label>
          <input id="announcement-schedule-date" class="field-input" type="text" name="scheduleDate" autocomplete="off">
        </div>
        <div class="field">
          <label class="field-label" for="announcement-schedule-time">Время (МСК)</label>
          <input id="announcement-schedule-time" class="field-input" type="text" name="scheduleTime" autocomplete="off">
        </div>
      </div>
      <div class="field-msg" data-announcement-author></div>
    </div>
    <footer class="modal-foot">
      <div class="modal-foot-actions">
        <button class="btn btn-primary" type="submit" data-announcement-submit>Отправить</button>
        <button class="btn btn-secondary" type="button" data-announcement-preview>Предпросмотр</button>
        <button class="btn btn-secondary" type="button" data-announcement-edit-cancel hidden>Выйти из редактирования</button>
      </div>
    </footer>
  </form>
  <?php endif; ?>
  <section class="modal-body" data-announcement-list-view hidden>
    <p data-announcement-list-status role="status"></p>
    <div data-announcement-list></div>
    <button class="btn btn-secondary" type="button" data-announcement-more hidden>Показать ещё</button>
  </section>
</dialog>
<?php if ($canSendAnnouncements): ?>
<dialog id="workspace-announcement-confirm" class="modal registry-ui-modal registry-ui-modal--confirmation"
        aria-labelledby="workspace-announcement-confirm-title">
  <header class="modal-head"><h2 class="modal-title" id="workspace-announcement-confirm-title"></h2></header>
  <div class="modal-body" data-announcement-confirm-body></div>
  <footer class="modal-foot">
    <button class="btn btn-primary" type="button" data-announcement-confirm-submit></button>
    <button class="btn btn-secondary" type="button" data-announcement-confirm-cancel autofocus>Назад</button>
  </footer>
</dialog>
<?php endif; ?>
