<dialog class="vitrine-catalog-dialog" data-trip-delivered-dialog<?= !empty($data['tripDeliveredOverride']) ? ' data-trip-delivered-override' : '' ?>
        aria-labelledby="trip-delivered-confirm-title">
  <header class="modal-head">
    <h2 class="modal-title" id="trip-delivered-confirm-title">Вы меняете базовые условия завершённого рейса</h2>
  </header>
  <div class="modal-body"><p>Подтвердите изменение, чтобы сохранить правки.</p></div>
  <footer class="modal-foot">
    <button class="btn btn-secondary" type="button" data-trip-delivered-decision="cancel" autofocus>Отмена</button>
    <button class="btn btn-primary" type="button" data-trip-delivered-decision="confirm">Подтвердить</button>
  </footer>
</dialog>
