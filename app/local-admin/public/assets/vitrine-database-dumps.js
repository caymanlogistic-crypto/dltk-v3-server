(() => {
  if (document.querySelector('[data-database-dump-unavailable]')) {
    window.PlanexNotifications.show({
      tone: 'danger',
      title: 'Архив недоступен',
      message: 'Выберите другой архив из списка.',
    });
  }
})();
