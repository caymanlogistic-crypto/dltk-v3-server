<main class="content ui-detail-card" data-vitrine-tab-message>
  <section class="vitrine-message" aria-labelledby="vitrine-tab-message-title">
    <?php if (isset($vitrinePageMessage)): ?>
    <h2 id="vitrine-tab-message-title"><?= $escape($vitrinePageMessage['title']) ?></h2>
    <p><?= $escape($vitrinePageMessage['description']) ?></p>
    <a class="btn btn-secondary" href="<?= $escape($vitrinePageMessage['url']) ?>"><?= $escape($vitrinePageMessage['link']) ?></a>
    <?php else: ?>
    <h2 id="vitrine-tab-message-title" role="status">Подключение к Витрине</h2>
    <p data-vitrine-tab-description>Если Витрина не открылась, нажмите «Повторить».</p>
    <noscript><p>Разрешите JavaScript и повторите загрузку.</p></noscript>
    <a class="btn btn-secondary" href="" data-vitrine-tab-retry>Повторить</a>
    <?php endif; ?>
  </section>
</main>
