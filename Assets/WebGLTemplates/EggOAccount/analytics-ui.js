(function () {
  'use strict';
  const tracker = window.EggoAnalytics;
  if (!tracker || !(window.EGGO_ANALYTICS_CONFIG || {}).enabled) return;
  const copy = {
    en: { title: 'Help make EggO better?', detail: 'Allow usage statistics so we can improve the game. Your answers to the questions are not included.', yes: 'Allow', no: 'Not now', settings: 'Statistics' },
    pl: { title: 'Pomożesz ulepszyć EggO?', detail: 'Zezwól na statystyki korzystania z gry, aby pomóc nam ją ulepszać. Twoje odpowiedzi na pytania nie są przesyłane.', yes: 'Zezwól', no: 'Nie teraz', settings: 'Statystyki' },
    ru: { title: 'Поможешь сделать EggO лучше?', detail: 'Разрешить статистику использования, чтобы мы могли улучшать игру? Твои ответы на вопросы в неё не включаются.', yes: 'Разрешить', no: 'Не сейчас', settings: 'Статистика' }
  };
  let language = 'en', languageReady = false, editing = false;
  const panel = document.createElement('aside'); panel.id = 'eggo-analytics-consent'; panel.hidden = true;
  const title = document.createElement('strong'), detail = document.createElement('p');
  const allow = document.createElement('button'), decline = document.createElement('button'), settings = document.createElement('button');
  allow.type = decline.type = settings.type = 'button'; settings.id = 'eggo-analytics-settings'; settings.hidden = true;
  panel.append(title, detail, allow, decline);
  (document.getElementById('unity-container') || document.body).append(panel, settings);
  function render() {
    const t = copy[language]; panel.lang = language; title.textContent = t.title; detail.textContent = t.detail;
    allow.textContent = t.yes; decline.textContent = t.no; settings.textContent = t.settings;
    panel.hidden = !languageReady || (!editing && tracker.getConsent() !== 'unknown'); settings.hidden = !languageReady || !panel.hidden;
  }
  allow.addEventListener('click', () => { editing = false; tracker.setConsent('granted'); render(); });
  decline.addEventListener('click', () => { editing = false; tracker.setConsent('denied'); render(); });
  settings.addEventListener('click', () => { editing = true; render(); });
  tracker.subscribeConsent(render);
  window.EggoAnalyticsConsent = { setLanguage(index) { language = ['en', 'pl', 'ru'][index] || 'en'; languageReady = true; render(); } };
})();
