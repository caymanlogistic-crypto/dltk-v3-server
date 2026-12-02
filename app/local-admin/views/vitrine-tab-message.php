<main class="content ui-detail-card" data-vitrine-tab-message<?= isset($tabSessionRetryUrl) ? '' : ' hidden' ?>>
  <section class="vitrine-message" aria-labelledby="vitrine-tab-message-title">
    <?php if (isset($tabSessionRetryUrl)): ?>
    <h2 id="vitrine-tab-message-title">Сеанс Витрины изменился</h2>
    <p>Нажмите «Повторить», чтобы открыть Витрину с текущим входом.</p>
    <a class="btn btn-secondary" href="<?= $escape($tabSessionRetryUrl) ?>">Повторить</a>
    <?php else: ?>
    <h2 id="vitrine-tab-message-title" role="status"></h2>
    <p data-vitrine-tab-description></p>
    <button class="btn btn-secondary" type="button" data-vitrine-tab-retry>Повторить</button>
    <?php endif; ?>
  </section>
</main>
<?php if (!isset($tabSessionRetryUrl)): ?>
<noscript><main class="content ui-detail-card"><section class="vitrine-message" role="alert">
  <h2>Витрина недоступна</h2><p>Разрешите JavaScript и откройте страницу снова.</p>
</section></main></noscript>
<?php endif; ?>
