(function () {
  "use strict";
  const config = window.EGGO_PAYMENTS_CONFIG || { enabled: false };
  const paidUntilCopy = {
    ru: "Подписка активна. Доступ оплачен до {date}.",
    en: "Your subscription is active. Access is paid through {date}.",
    pl: "Subskrypcja jest aktywna. Dostęp jest opłacony do {date}."
  };
  const copy = {
    ru: {
      success: "Все семь уровней открыты", successLevel: "Уровень {level} открыт на 24 часа", successForever: "EggO теперь твой — навсегда", successBody: "Спасибо за поддержку EggO! Желаем удачи в исследовании своего подсознания и построении здоровых отношений с собой и близкими!",
      cancelled: "Пока не готов? Всё хорошо", cancelledBody: "Подскажи, что остановило тебя — это поможет сделать EggO лучше.", too_expensive: "Дороговато", unclear_value: "Не понимаю, что получу", just_browsing: "Просто смотрю", reasonThanks: "Спасибо за ответ!",
      waiting: "Ещё один маленький шаг…", waitingBody: "Проверяем оплату и ждём сохранения доступа. Обычно это занимает несколько секунд.",
      error: "Пока не удалось проверить оплату", errorBody: "Не оплачивай повторно. Проверь соединение и повтори проверку — покупка привязана к твоему аккаунту.",
      unavailable: "Проверим твою покупку", unavailableBody: "Эта покупка сейчас не даёт активного доступа. Посмотри статус в «Мой EggO» или свяжись с поддержкой.",
      login: "Продолжить с Google", loginBody: "Войди в тот же Google-аккаунт, с которым ты открывал оплату, чтобы проверить покупку.",
      continue: "К игре", close: "Закрыть", back: "Вернуться к игре", choose: "Посмотреть варианты", retry: "Проверить ещё раз",
      feedback: "Написать свой вариант", label: "Что можно улучшить?", placeholder: "Напиши, если хочется поделиться…", privacy: "Отзыв будет публичным. Не указывай личные данные или ответы на вопросы игры.",
      send: "Отправить отзыв", sending: "Отправляем…", sent: "Спасибо! Твой отзыв сохранён.", failed: "Не удалось отправить. Текст сохранён здесь — попробуй ещё раз.", loadingGame: "Игра ещё загружается. Подожди немного и нажми снова.", level: "Уровень", hours: "Доступ на 24 часа", subscription: "Все уровни · подписка", annual: "Все уровни · годовая подписка", permanent: "Все уровни · навсегда"
    },
    en: {
      success: "All seven levels are open", successLevel: "Level {level} is open for 24 hours", successForever: "EggO is yours — forever", successBody: "Thank you for supporting EggO! Wishing you rewarding discoveries in your subconscious and healthy relationships with yourself and those close to you!",
      cancelled: "Not ready yet? That's okay", cancelledBody: "Tell us what held you back — it will help make EggO better.", too_expensive: "Too expensive", unclear_value: "Not sure what I get", just_browsing: "Just looking", reasonThanks: "Thank you for your answer!",
      waiting: "One little step to go…", waitingBody: "Checking your payment and waiting for access to be saved. This usually takes a few seconds.",
      error: "We couldn't verify payment yet", errorBody: "Please don't pay again. Check your connection and retry — your purchase is linked to your account.",
      unavailable: "Let's check your purchase", unavailableBody: "This purchase does not currently provide active access. Check My EggO or contact support.",
      login: "Continue with Google", loginBody: "Sign in with the same Google account you used to open checkout so we can verify your purchase.",
      continue: "Play", close: "Close", back: "Back to the game", choose: "View options", retry: "Check again",
      feedback: "Write my own answer", label: "What could we improve?", placeholder: "Share a thought if you'd like…", privacy: "Feedback will be public. Please leave out personal details and your answers to game questions.",
      send: "Send feedback", sending: "Sending…", sent: "Thank you! Your feedback is saved.", failed: "Couldn't send. Your text is still here — please try again.", loadingGame: "The game is still loading. Wait a moment and try again.", level: "Level", hours: "24-hour access", subscription: "All levels · subscription", annual: "All levels · annual subscription", permanent: "All levels · forever"
    },
    pl: {
      success: "Wszystkie siedem poziomów jest otwartych", successLevel: "Poziom {level} jest otwarty na 24 godziny", successForever: "EggO jest teraz Twoje — na zawsze", successBody: "Dziękujemy za wsparcie EggO! Życzymy powodzenia w odkrywaniu swojej podświadomości i budowaniu zdrowych relacji ze sobą i bliskimi!",
      cancelled: "Jeszcze nie teraz? W porządku", cancelledBody: "Powiedz, co Cię powstrzymało — pomożesz nam ulepszyć EggO.", too_expensive: "Za drogo", unclear_value: "Nie wiem, co otrzymam", just_browsing: "Tylko się rozglądam", reasonThanks: "Dziękujemy za odpowiedź!",
      waiting: "Jeszcze jeden mały krok…", waitingBody: "Sprawdzamy płatność i czekamy na zapis dostępu. Zwykle trwa to kilka sekund.",
      error: "Nie udało się jeszcze sprawdzić płatności", errorBody: "Nie płać ponownie. Sprawdź połączenie i spróbuj jeszcze raz — zakup jest powiązany z Twoim kontem.",
      unavailable: "Sprawdźmy Twój zakup", unavailableBody: "Ten zakup nie zapewnia obecnie aktywnego dostępu. Sprawdź Moje EggO lub skontaktuj się z pomocą.",
      login: "Kontynuuj z Google", loginBody: "Zaloguj się na to samo konto Google, z którego otwarto płatność, aby sprawdzić zakup.",
      continue: "Graj dalej", close: "Zamknij", back: "Wróć do gry", choose: "Zobacz opcje", retry: "Sprawdź ponownie",
      feedback: "Napisz własną odpowiedź", label: "Co możemy poprawić?", placeholder: "Napisz, jeśli chcesz się podzielić…", privacy: "Opinia będzie publiczna. Nie podawaj danych osobowych ani odpowiedzi na pytania gry.",
      send: "Wyślij opinię", sending: "Wysyłanie…", sent: "Dziękujemy! Twoja opinia została zapisana.", failed: "Nie udało się wysłać. Tekst pozostał tutaj — spróbuj ponownie.", loadingGame: "Gra jeszcze się ładuje. Zaczekaj chwilę i spróbuj ponownie.", level: "Poziom", hours: "Dostęp na 24 godziny", subscription: "Wszystkie poziomy · subskrypcja", annual: "Wszystkie poziomy · subskrypcja roczna", permanent: "Wszystkie poziomy · na zawsze"
    }
  };
  const read = key => { try { return JSON.parse(sessionStorage.getItem(key)); } catch (_) { return null; } };
  const save = (key, value) => { try { if (value === null) sessionStorage.removeItem(key); else sessionStorage.setItem(key, JSON.stringify(value)); } catch (_) {} };
  const params = new URLSearchParams(location.search);
  const outcome = params.get("eggo_checkout");
  let handoff = read("eggo-payment-return");
  if (["returned", "cancelled"].includes(outcome)) {
    handoff = { result: outcome, orderId: params.get("eggo_order") || "", sessionId: params.get("session_id") || "", locale: params.get("eggo_lang"), environment: config.environment };
    save("eggo-payment-return", handoff);
    const clean = new URL(location.href);
    for (const key of ["eggo_checkout", "eggo_order", "eggo_lang", "session_id"]) clean.searchParams.delete(key);
    try { history.replaceState(history.state, "", clean.href); } catch (_) {}
  }
  if (handoff && handoff.environment !== config.environment) { handoff = null; save("eggo-payment-return", null); }
  let language = copy[handoff && handoff.locale] ? handoff.locale : window.EggoAccount.getLanguage();
  let state = "cancelled", purchase = null, epoch = 0, pollTimer, frameTimer, requestController;
  let attempts = 0, checking = false, feedbackOpen = false, sending = false, sent = false, reviewMessage = "", audio;
  const reportedReturns = new Set();
  let coffeeReady = typeof Image !== "function", animationStarted = false, coffeePreparation;
  let feedbackEntry = "stripe_cancel", feedbackLevel = 3, selectedReason = "";
  const exposureKey = "eggo-exit-feedback:" + (config.environment || "disabled");
  let exitFeedbackShown = read(exposureKey) === true;
  const track = (name, fields = {}) => { try { if (window.EggoAnalytics) window.EggoAnalytics.track(name, fields); } catch (_) {} };
  const feedbackFields = () => ({ entry_point: feedbackEntry, level: feedbackLevel });
  const make = (tag, id) => { const el = document.createElement(tag); if (id) el.id = id; return el; };
  const dialog = make("dialog", "eggo-result-dialog");
  dialog.setAttribute("aria-labelledby", "eggo-result-title"); dialog.setAttribute("aria-describedby", "eggo-result-description");
  const image = make("img", "eggo-result-character"), badge = make("p", "eggo-result-badge"), title = make("h2", "eggo-result-title"), description = make("p", "eggo-result-description");
  const accessDetail = make("p", "eggo-result-access");
  image.alt = ""; title.tabIndex = -1; title.setAttribute("autofocus", "");
  const buttons = {};
  for (const key of ["login", "retry", "continue", "feedback", "back"]) {
    const b = make("button", "eggo-result-" + key); b.type = "button"; buttons[key] = b;
  }
  const reasons = make("div", "eggo-result-reasons"), reasonButtons = {};
  reasons.setAttribute("role", "group");
  const reasonStatus = make("p", "eggo-result-reason-status"); reasonStatus.setAttribute("role", "status");
  for (const reason of ["too_expensive", "unclear_value", "just_browsing"]) {
    const b = make("button", "eggo-reason-" + reason); b.type = "button"; reasons.append(b); reasonButtons[reason] = b;
    b.addEventListener("click", () => {
      if (selectedReason || sending) return;
      selectedReason = reason;
      track("exit_feedback_answer", { ...feedbackFields(), reason }); render();
    });
  }
  const form = make("form", "eggo-result-review"), label = make("label"), textarea = make("textarea", "eggo-result-text"), privacy = make("p"), submit = make("button", "eggo-result-send"), reviewStatus = make("p", "eggo-result-review-status");
  label.htmlFor = textarea.id; textarea.maxLength = 2000; textarea.rows = 3; textarea.required = true;
  submit.type = "submit"; privacy.className = "eggo-review-privacy";
  reviewStatus.setAttribute("role", "status"); form.append(label, textarea, privacy, submit, reviewStatus);
  const status = make("p", "eggo-result-status"); status.setAttribute("role", "status");
  description.setAttribute("aria-live", "polite");
  dialog.append(image, badge, title, description, accessDetail, buttons.login, buttons.retry, buttons.continue, reasons, reasonStatus, buttons.feedback, form, status, buttons.back);
  (document.getElementById("unity-container") || document.body).append(dialog);
  const asset = name => "coffee-assets/" + name;
  function sync() { window.EggoAccount.syncModal(); }
  function stop() {
    clearTimeout(pollTimer); clearInterval(frameTimer); frameTimer = null;
    if (requestController) requestController.abort();
    if (audio) { audio.pause(); audio.currentTime = 0; }
  }
  function render() {
    const t = copy[language]; dialog.lang = language; dialog.dataset.state = state;
    dialog.dataset.feedback = String(feedbackOpen);
    title.textContent = t[state] || t.waiting;
    if (state === "success" && purchase) {
      if (purchase.offer === "level_24h") title.textContent = t.successLevel.replace("{level}", purchase.level);
      if (purchase.offer === "permanent") title.textContent = t.successForever;
    }
    description.textContent = state === "login" ? t.loginBody : t[state + "Body"] || t.waitingBody;
    badge.textContent = state === "success" && purchase ? (purchase.offer === "level_24h" ? t.level + " " + purchase.level + " · " + t.hours : t[purchase.offer]) : "EggO";
    accessDetail.textContent = "";
    if (state === "success" && purchase && ["subscription", "annual"].includes(purchase.offer) && Number.isSafeInteger(purchase.expiresAt) && purchase.expiresAt > 0) {
      const date = new Date(purchase.expiresAt * 1000).toLocaleString(language, {
        year: "numeric", month: "short", day: "numeric", hour: "2-digit", minute: "2-digit", timeZoneName: "short"
      });
      accessDetail.textContent = paidUntilCopy[language].replace("{date}", date);
    }
    for (const [key, b] of Object.entries(buttons)) b.textContent = t[key];
    buttons.back.textContent = state === "success" ? t.close : t.back;
    buttons.login.hidden = state !== "login";
    buttons.retry.hidden = !["error", "unavailable"].includes(state);
    buttons.continue.hidden = state !== "success";
    reasons.hidden = state !== "cancelled";
    reasons.setAttribute("aria-label", t.cancelledBody);
    reasonStatus.textContent = state === "cancelled" && selectedReason ? t.reasonThanks : "";
    for (const [reason, b] of Object.entries(reasonButtons)) {
      b.textContent = t[reason]; b.disabled = !!selectedReason || sending;
      b.setAttribute("aria-pressed", String(selectedReason === reason));
    }
    buttons.feedback.hidden = state !== "cancelled" || feedbackOpen;
    buttons.back.hidden = false;
    label.textContent = t.label; textarea.placeholder = t.placeholder; privacy.textContent = t.privacy;
    form.hidden = state !== "cancelled" || !feedbackOpen; textarea.hidden = submit.hidden = privacy.hidden = label.hidden = sent;
    textarea.disabled = submit.disabled = sending;
    submit.textContent = sending ? t.sending : t.send;
    reviewStatus.textContent = reviewMessage ? t[reviewMessage] : "";
  }
  function display(next) {
    // Assign artwork only for a requested screen, never during background renders.
    state = next; image.src = asset(next === "cancelled" ? "sad.png" : "coffee1.png"); render();
    if (!dialog.open) dialog.showModal();
    sync();
    if (next === "cancelled") {
      exitFeedbackShown = true; save(exposureKey, true);
      track("exit_feedback_view", feedbackFields());
    }
    if (next === "success") {
      if (coffeeReady) playCoffee();
      else {
        // Preload only after payment verification so every frame can be shown.
        coffeePreparation ||= Promise.all([1, 2, 3, 4, 5].map(index => new Promise((resolve, reject) => {
          const frame = new Image(); frame.onload = resolve; frame.onerror = reject; frame.src = asset("coffee" + index + ".png");
        })));
        coffeePreparation.then(() => { coffeeReady = true; playCoffee(); }).catch(() => {});
      }
    }
  }
  function playCoffee() {
    if (state !== "success" || !dialog.open || animationStarted || !coffeeReady) return;
    animationStarted = true;
    const frames = ["coffee1.png", "coffee2.png", "coffee3.png", "coffee3.png", "coffee4.png", "coffee4.png", "coffee5.png"];
    // Attempt sound automatically. Autoplay denial must never block the frames.
    try {
      const coffeeAudio = new Audio(asset("Coffee.mp3")); audio = coffeeAudio;
      coffeeAudio.play().catch(() => { coffeeAudio.pause(); });
    } catch (_) {}
    let index = 1;
    frameTimer = setInterval(() => {
      image.src = asset(frames[index++]);
      if (index >= frames.length) { clearInterval(frameTimer); frameTimer = null; }
    }, 500);
  }

  function dismiss() {
    if (state === "cancelled" && dialog.open) track("exit_feedback_close", { ...feedbackFields(), ...(selectedReason ? { reason: selectedReason } : {}) });
    epoch++; checking = false; stop(); handoff = null; save("eggo-payment-return", null);
    dialog.close(); sync();
  }
  function clearCheckoutKey() {
    const previous = read("eggo-last-checkout");
    if (previous && previous.environment === config.environment && previous.uid === window.EggoAccount.getState().uid &&
        purchase && purchase.sessionId === previous.sessionId) {
      try { sessionStorage.removeItem(previous.key); } catch (_) {}
    }
  }
  async function check() {
    if (!handoff || checking || !dialog.open) return;
    const account = window.EggoAccount.getState();
    if (!account.ready) { display("waiting"); return; }
    if (!account.uid) { display("login"); return; }
    const previous = read("eggo-last-checkout");
    const sessionId = handoff.sessionId || (previous && previous.environment === config.environment && previous.uid === account.uid ? previous.sessionId : "");
    if (!handoff.orderId && !sessionId) { display("error"); return; }
    if (!config.enabled) { display("error"); return; }
    checking = true;
    clearTimeout(pollTimer);
    const generation = epoch, uid = account.uid;
    requestController = new AbortController();
    const controller = requestController;
    const timeout = setTimeout(() => controller.abort(), 25000);
    try {
      const user = window.firebase && firebase.auth().currentUser;
      if (!user || user.uid !== uid) throw new Error("identity_changed");
      const token = await user.getIdToken();
      const response = await fetch("/EggO/api/checkout-status.php", { method: "POST", cache: "no-store", signal: requestController.signal,
        headers: { Authorization: "Bearer " + token, "Content-Type": "application/json" },
        body: JSON.stringify({ ...(handoff.orderId ? { orderId: handoff.orderId } : { sessionId }), cancel: handoff.result === "cancelled" }) });
      const result = await response.json();
      if (generation !== epoch || !dialog.open || window.EggoAccount.getState().uid !== uid) return;
      if (!response.ok || result.environment !== config.environment || !["success", "cancelled", "pending", "unavailable"].includes(result.state)) throw new Error("verification_failed");
      purchase = result;
      if (!reportedReturns.has(result.state)) {
        reportedReturns.add(result.state);
        track(({ success: "checkout_return_verified", cancelled: "checkout_return_cancelled", pending: "checkout_return_pending", unavailable: "checkout_return_error" })[result.state]);
      }
      if (["success", "cancelled", "unavailable"].includes(result.state)) {
        clearCheckoutKey();
        if (result.state === "cancelled") { feedbackEntry = "stripe_cancel"; feedbackLevel = result.level || previous && previous.level || 3; selectedReason = ""; }
        display(result.state); return;
      }
      if (++attempts >= 8) { display("error"); return; }
      display("waiting"); pollTimer = setTimeout(check, 5000);
    } catch (_) {
      if (generation === epoch && dialog.open) { track("checkout_return_error"); display("error"); }
    } finally { clearTimeout(timeout); if (generation === epoch) checking = false; }
  }
  buttons.retry.addEventListener("click", () => { attempts = 0; display("waiting"); void check(); });
  buttons.login.addEventListener("click", () => window.EggoAccount.requestRegistration());
  buttons.back.addEventListener("click", dismiss);
  buttons.continue.addEventListener("click", () => {
    if (!window.EggoAccount.returnToRoadMap()) { status.textContent = copy[language].loadingGame; return; }
    dismiss();
  });
  buttons.feedback.addEventListener("click", () => { feedbackOpen = true; track("feedback_open", feedbackFields()); render(); textarea.focus(); });
  form.addEventListener("submit", async event => {
    event.preventDefault();
    const value = textarea.value.trim();
    if (!value || value.length > 2000 || sending || sent) return;
    sending = true; reviewMessage = ""; render();
    const generation = epoch;
    const fields = feedbackFields(), hadReason = !!selectedReason;
    try {
      // Existing reviews are public. Never include Auth IDs, order IDs or game answers.
      await firebase.firestore().collection("reviews").add({ text: value, lang: language,
        source: state === "success" ? "coffee" : "no coffee", createdAt: firebase.firestore.FieldValue.serverTimestamp() });
      track("feedback_sent", fields);
      if (!hadReason) {
        track("exit_feedback_answer", { ...fields, reason: "other" });
        if (generation === epoch) selectedReason = "other";
      }
      if (generation === epoch) { sent = true; textarea.value = ""; reviewMessage = "sent"; }
    } catch (_) { track("feedback_error", fields); if (generation === epoch) reviewMessage = "failed"; }
    finally { sending = false; render(); }
  });
  dialog.addEventListener("cancel", event => { event.preventDefault(); dismiss(); });
  dialog.addEventListener("close", () => { if (!dialog.open) { stop(); sync(); } });
  window.addEventListener("pagehide", stop);
  window.EggoCheckoutReturn = {
    isOpen: () => dialog.open,
    setLanguage: function (index) { language = ["en", "pl", "ru"][index] || "en"; render(); },
    showFeedback: function (level = 3, entry = "legacy_feedback") {
      epoch++; stop(); handoff = null; purchase = null; feedbackOpen = false; sent = false; reviewMessage = "";
      animationStarted = false; feedbackLevel = level; feedbackEntry = entry; selectedReason = "";
      language = window.EggoAccount.getLanguage(); status.textContent = ""; display("cancelled");
    },
    showExitFeedback: function (level) {
      if (exitFeedbackShown || dialog.open || handoff) return false;
      this.showFeedback(level, "paywall_close"); return true;
    }
  };
  let observedUid;
  window.EggoAccount.subscribe(account => {
    if (!handoff) return;
    if (observedUid !== undefined && observedUid !== account.uid) {
      epoch++; stop(); checking = false; attempts = 0; purchase = null; animationStarted = false; display("waiting");
    }
    observedUid = account.uid;
    if (["waiting", "login"].includes(state)) void check();
  });
  if (handoff) { display("waiting"); void check(); }
  else render();
})();
