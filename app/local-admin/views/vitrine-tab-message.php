<main class="content ui-detail-card" data-vitrine-tab-message>
  <section class="vitrine-message" aria-labelledby="vitrine-tab-message-title">
    <?php if (isset($tabRetryUrl)): ?>
    <h2 id="vitrine-tab-message-title"><?= $escape($tabMessageTitle) ?></h2>
    <p><?= $tabIssue === 'session-changed' ? 'Нажмите «Повторить», чтобы открыть Витрину с текущим входом.'
        : 'Нажмите «Повторить», чтобы загрузить страницу снова.' ?></p>
    <a class="btn btn-secondary" href="<?= $escape($tabRetryUrl) ?>">Повторить</a>
    <?php else: ?>
    <h2 id="vitrine-tab-message-title" role="status">Подключение к Витрине</h2>
    <p data-vitrine-tab-description>Если Витрина не открылась, нажмите «Повторить».</p>
    <noscript><p>Разрешите JavaScript и повторите загрузку.</p></noscript>
    <a class="btn btn-secondary" href="" data-vitrine-tab-retry>Повторить</a>
    <?php endif; ?>
  </section>
</main>
