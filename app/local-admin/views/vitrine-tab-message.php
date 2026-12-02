<main class="content ui-detail-card" data-vitrine-tab-message<?= isset($tabRetryUrl) ? '' : ' hidden' ?>>
  <section class="vitrine-message" aria-labelledby="vitrine-tab-message-title">
    <?php if (isset($tabRetryUrl)): ?>
    <h2 id="vitrine-tab-message-title"><?= $escape($tabMessageTitle) ?></h2>
    <p><?= $tabIssue === 'session-changed' ? 'Нажмите «Повторить», чтобы открыть Витрину с текущим входом.'
        : 'Нажмите «Повторить», чтобы загрузить страницу снова.' ?></p>
    <a class="btn btn-secondary" href="<?= $escape($tabRetryUrl) ?>">Повторить</a>
    <?php else: ?>
    <h2 id="vitrine-tab-message-title" role="status"></h2>
    <p data-vitrine-tab-description></p>
    <button class="btn btn-secondary" type="button" data-vitrine-tab-retry>Повторить</button>
    <?php endif; ?>
  </section>
</main>
<?php if (!isset($tabRetryUrl)): ?>
<noscript><main class="content ui-detail-card"><section class="vitrine-message" role="alert">
  <h2>Витрина недоступна</h2><p>Разрешите JavaScript и откройте страницу снова.</p>
</section></main></noscript>
<?php endif; ?>
