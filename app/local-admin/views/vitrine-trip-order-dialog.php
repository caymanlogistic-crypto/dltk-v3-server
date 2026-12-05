<dialog class="vitrine-catalog-dialog" data-trip-order-dialog aria-labelledby="trip-order-title" aria-describedby="trip-order-message">
  <form method="dialog">
    <header class="modal-head">
      <h2 class="modal-title" id="trip-order-title"></h2>
    </header>
    <div class="modal-body">
      <p id="trip-order-message" data-trip-order-message></p>
      <p data-trip-order-steps hidden>Сначала перевозчик, потом расход. После этого можно указать водителя, тягач и прицеп.</p>
    </div>
    <footer class="modal-foot">
      <button class="btn btn-secondary" type="submit" formnovalidate value="cancel" data-trip-order-cancel autofocus></button>
      <button class="btn btn-primary" type="submit" value="confirm" data-trip-order-confirm hidden></button>
    </footer>
  </form>
</dialog>
