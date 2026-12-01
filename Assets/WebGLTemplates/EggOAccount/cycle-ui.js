(function () {
  "use strict";
  const copy = {
    ru: { title: "Цикл завершён. Исследование продолжается.",
      body: "Ты прошёл полный цикл EggO.\n\nНо каждый запуск уровня EggO уникален: тебе попадутся новые и знакомые вопросы и картинки в новой последовательности! А к уже пройденным уровням ты вернёшься с новым опытом, чувствами и людьми рядом.\n\nНачни новый круг. Возможно, теперь знакомое откроется с неожиданной стороны!",
      resetTitle: "Начнём новый круг?", resetBody: "Прогресс прохождения сбросится. Первый уровень снова будет доступен с вопросиком, остальные откроются последовательно.",
      purchases: "Сбросится только прогресс прохождения. Все покупки сохранятся. Срок оплаченного доступа не изменится.",
      hint: "Сброс можно выполнить и позже — нажатием на кнопку со стрелкой вверху экрана уровней.",
      reset: "Начать заново", later: "Позже", cancel: "Отмена", saving: "Сохраняем прогресс…", busy: "Начинаем новый круг…", error: "Не удалось сбросить прогресс. Проверь соединение и попробуй снова." },
    en: { title: "The cycle is complete. The exploration continues.",
      body: "You have completed a full EggO cycle.\n\nBut every time you play an EggO level, it is unique: new and familiar questions and images appear in a different order! And you return to completed levels with new experiences, feelings and people beside you.\n\nBegin a new circle. Something familiar may reveal an unexpected side!",
      resetTitle: "Begin a new circle?", resetBody: "Your completed levels will reset. Level 1 will be playable with a question mark; the other levels will unlock in order.",
      purchases: "Only your completed levels reset. All purchases stay yours. Paid access keeps its original expiry date.",
      hint: "You can reset your progress later using the arrow button at the top of the level map.",
      reset: "Start again", later: "Later", cancel: "Cancel", saving: "Saving your progress…", busy: "Beginning a new circle…", error: "Could not reset your progress. Check your connection and try again." },
    pl: { title: "Cykl zakończony. Odkrywanie trwa dalej.",
      body: "Ukończyłeś pełny cykl EggO.\n\nAle każda rozgrywka na danym poziomie EggO jest wyjątkowa: nowe i znajome pytania oraz obrazki pojawią się w innej kolejności! A do ukończonych poziomów wrócisz z nowymi doświadczeniami, uczuciami i ludźmi obok.\n\nRozpocznij nowy krąg. To, co znajome, może ukazać nieoczekiwaną stronę!",
      resetTitle: "Rozpoczynamy nowy krąg?", resetBody: "Postęp zostanie wyzerowany. Poziom 1 będzie dostępny ze znakiem zapytania, a pozostałe odblokujesz kolejno.",
      purchases: "Wyzeruje się tylko postęp. Wszystkie zakupy zostają. Termin ważności opłaconego dostępu się nie zmieni.",
      hint: "Postęp możesz wyzerować również później przyciskiem ze strzałką u góry ekranu poziomów.",
      reset: "Zacznij od nowa", later: "Później", cancel: "Anuluj", saving: "Zapisywanie postępu…", busy: "Rozpoczynamy nowy krąg…", error: "Nie udało się wyzerować postępu. Sprawdź połączenie i spróbuj ponownie." }
  };
  const make = (tag, id) => { const element = document.createElement(tag); element.id = id; return element; };
  const dialog = make("dialog", "eggo-cycle-dialog"), image = make("img", "eggo-cycle-icon");
  const title = make("h2", "eggo-cycle-title"), body = make("p", "eggo-cycle-body"), purchases = make("p", "eggo-cycle-purchases");
  const hint = make("p", "eggo-cycle-hint"), status = make("p", "eggo-cycle-status");
  const reset = make("button", "eggo-cycle-reset"), close = make("button", "eggo-cycle-close");
  image.alt = ""; image.width = image.height = 80;
  reset.type = close.type = "button";
  title.tabIndex = -1; title.setAttribute("autofocus", "");
  dialog.setAttribute("aria-labelledby", title.id); dialog.setAttribute("aria-describedby", body.id);
  status.setAttribute("role", "status");
  dialog.append(image, title, body, purchases, hint, status, reset, close);
  (document.getElementById("unity-container") || document.body).append(dialog);
  let language = window.EggoAccount.getLanguage(), celebration = false, busy = false, failed = false, owner = "", openedCycle = 0;
  const seen = new Set();
  const cycle = () => window.EggoAccount.getState().cycle || 0;
  const key = () => "eggo-cycle-seen:" + (window.EGGO_PAYMENTS_CONFIG || {}).environment + ":" + window.EggoAccount.getState().uid + ":" + cycle();
  const track = name => { try { window.EggoAnalytics?.track(name, { level: 7 }); } catch (_) {} };
  function render() {
    const t = copy[language] || copy.en, state = window.EggoAccount.getState();
    dialog.lang = language; title.textContent = celebration ? t.title : t.resetTitle;
    body.textContent = celebration ? t.body : t.resetBody; purchases.textContent = t.purchases;
    hint.textContent = t.hint; hint.hidden = !celebration;
    reset.textContent = t.reset; close.textContent = celebration ? t.later : t.cancel;
    status.textContent = busy ? t.busy : failed ? t.error : state.syncing ? t.saving : "";
    reset.disabled = busy || !state.ready || !state.uid || state.syncing || state.resetting || state.completedLevel !== 7;
    close.disabled = busy;
  }
  function dismiss() {
    if (busy) return;
    dialog.close(); window.EggoAccount.syncModal();
  }
  function show(isCelebration) {
    const state = window.EggoAccount.getState();
    if (!state.ready || !state.uid || state.completedLevel !== 7 || dialog.open) return false;
    if (isCelebration) {
      let stored = false; try { stored = sessionStorage.getItem(key()) === "1"; } catch (_) {}
      if (seen.has(key()) || stored) return false;
      seen.add(key()); try { sessionStorage.setItem(key(), "1"); } catch (_) {}
    }
    celebration = isCelebration; owner = state.uid; openedCycle = cycle(); failed = false;
    image.src = isCelebration ? "cycle-assets/level7.png" : "cycle-assets/restart.png";
    render(); dialog.showModal(); window.EggoAccount.syncModal();
    track(isCelebration ? "cycle_complete_view" : "cycle_reset_open");
    return true;
  }
  reset.addEventListener("click", async () => {
    if (busy || reset.disabled) return;
    busy = true; failed = false; render(); track("cycle_reset_confirm");
    let success = false;
    try { success = await window.EggoAccount.resetProgress(); } catch (_) {}
    busy = false;
    if (success) { track("cycle_reset_success"); dismiss(); }
    else { failed = true; render(); track("cycle_reset_error"); }
  });
  close.addEventListener("click", dismiss);
  dialog.addEventListener("cancel", event => { event.preventDefault(); dismiss(); });
  dialog.addEventListener("close", () => window.EggoAccount.syncModal());
  window.EggoCycle = { isOpen: () => dialog.open, showCelebration: () => show(true), showReset: () => show(false),
    setLanguage(index) { language = ["en", "pl", "ru"][index] || "en"; render(); } };
  window.EggoAccount.subscribe(state => {
    if (dialog.open && !busy && (state.uid !== owner || cycle() !== openedCycle || state.completedLevel !== 7)) dismiss();
    render();
  });
})();
