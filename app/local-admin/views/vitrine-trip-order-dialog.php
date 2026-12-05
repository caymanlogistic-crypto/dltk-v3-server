<dialog class="vitrine-catalog-dialog" data-trip-order-dialog aria-labelledby="trip-order-title" aria-describedby="trip-order-message">
  <form method="dialog">
    <header class="modal-head">
      <h2 class="modal-title" id="trip-order-title"></h2>
    </header>
    <div class="modal-body">
      <div id="trip-order-message">
        <p data-trip-order-message></p>
        <ul data-trip-order-effects hidden></ul>
        <ol data-trip-order-steps hidden>
          <li>Назначьте и сохраните перевозчика.</li>
          <li>Внесите и сохраните расход.</li>
          <li>Укажите водителя, тягач и прицеп.</li>
        </ol>
      </div>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="submit" formnovalidate value="cancel" data-trip-order-cancel autofocus></button>
      <button class="btn btn-primary" type="submit" value="confirm" data-trip-order-confirm hidden></button>
    </footer>
  </form>
</dialog>
