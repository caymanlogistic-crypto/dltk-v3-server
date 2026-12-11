<dialog class="vitrine-catalog-dialog vitrine-trip-history-dialog" data-trip-cell-history aria-labelledby="trip-cell-history-title">
  <header class="modal-head"><h2 class="modal-title" id="trip-cell-history-title">История ячейки</h2></header>
  <div class="modal-body" data-cell-history-body tabindex="0">
    <p data-cell-history-container hidden></p>
    <p data-cell-history-status role="status">Загрузка…</p>
    <div class="ws-scroll" data-cell-history-results hidden>
      <table class="ws-table" aria-label="Изменения ячейки">
        <thead><tr>
          <th scope="col">Когда, МСК</th>
          <th scope="col">Кто</th>
          <th scope="col" data-cell-history-field hidden>Поле</th>
          <th scope="col">Было</th>
          <th scope="col">Стало</th>
        </tr></thead>
        <tbody data-cell-history-events></tbody>
      </table>
    </div>
  </div>
  <form class="modal-foot" method="dialog">
    <button class="btn btn-secondary" type="button" data-cell-history-more hidden>Показать ещё</button>
    <button class="btn btn-secondary" type="submit" data-cell-history-close autofocus>Закрыть</button>
  </form>
</dialog>
