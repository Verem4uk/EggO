(function () {
  "use strict";
  const config = window.EGGO_PAYMENTS_CONFIG || { enabled: false };
  const copy = {
    ru: {
      welcome: "Скидка 50%", terms: "На первую покупку", remaining: "До конца акции осталось: ", loadingOffer: "Проверяем приветственное предложение…", offerError: "Не удалось проверить цены. Закрой окно и попробуй снова.", days: "дн.",
      title: "Продолжим приключение?", introduction: "", levelLabel: "Уровень",
      annual: "EggO на год", annualPrice: "500 zł / год", annualDetail: "Все 7 уровней на год.",
      subscription: "Подписка на EggO", subscriptionPrice: "50 zł / месяц", subscriptionDetail: "Все 7 уровней на месяц.",
      dayPrice: "10 zł / 24 часа", dayDetail: "Только этот уровень. Другие — отдельно.",
      note: "Автопродление подписки можно отменить в любой момент.",
      sandbox: "Тестовый режим Stripe — используй только тестовую карту.", disabled: "Покупки ещё готовятся к запуску.", manage: "Управлять подпиской", close: "Закрыть",
      login: "Чтобы выбрать покупку, сначала войди через Google в «Мой EggO».", busy: "Открываем Stripe…", error: "Не удалось открыть оплату. Попробуй ещё раз.",
      owned: "Этот доступ у тебя уже есть. Закрой окно и начни игру.", existing: "Подписка уже существует. Открой управление подпиской.",
      pending: "У тебя уже открыта другая оплата. Заверши её или подожди, пока она истечёт (до часа).",
      expired: "Предыдущая оплата истекла. Нажми на выбранный вариант ещё раз.", cancelRenewal: "Сначала отключи автопродление в управлении подпиской, затем купи доступ навсегда."
    },
    en: {
      welcome: "50% off", terms: "Your first purchase", remaining: "Offer ends in: ", loadingOffer: "Checking your welcome offer…", offerError: "Could not verify prices. Close this window and try again.", days: "days",
      title: "Continue the adventure?", introduction: "", levelLabel: "Level",
      annual: "EggO for a year", annualPrice: "500 zł / year", annualDetail: "All 7 levels for a year.",
      subscription: "EggO subscription", subscriptionPrice: "50 zł / month", subscriptionDetail: "All 7 levels for a month.",
      dayPrice: "10 zł / 24 hours", dayDetail: "This level only. Other levels sold separately.",
      note: "Subscriptions renew automatically. Cancel renewal at any time.",
      sandbox: "Stripe test mode — use a test card only.", disabled: "Purchases are being prepared.", manage: "Manage subscription", close: "Close",
      login: "Sign in with Google in My EggO before choosing a purchase.", busy: "Opening Stripe…", error: "Could not open payment. Please try again.",
      owned: "You already own this access. Close this window and start playing.", existing: "A subscription already exists. Open subscription management.",
      pending: "Another checkout is already open. Complete it or wait for it to expire (up to one hour).",
      expired: "Your previous checkout expired. Select your option again.", cancelRenewal: "Cancel subscription renewal first, then purchase annual access."
    },
    pl: {
      welcome: "Rabat 50%", terms: "Na pierwszy zakup", remaining: "Do końca promocji: ", loadingOffer: "Sprawdzanie oferty powitalnej…", offerError: "Nie udało się sprawdzić cen. Zamknij okno i spróbuj ponownie.", days: "dni",
      title: "Kontynuujemy przygodę?", introduction: "", levelLabel: "Poziom",
      annual: "EggO na rok", annualPrice: "500 zł / rok", annualDetail: "Wszystkie 7 poziomów na rok.",
      subscription: "Subskrypcja EggO", subscriptionPrice: "50 zł / miesiąc", subscriptionDetail: "Wszystkie 7 poziomów na miesiąc.",
      dayPrice: "10 zł / 24 godziny", dayDetail: "Tylko ten poziom. Pozostałe kupujesz osobno.",
      note: "Subskrypcja odnawia się automatycznie. Możesz wyłączyć odnawianie w każdej chwili.",
      sandbox: "Tryb testowy Stripe — używaj tylko karty testowej.", disabled: "Płatności są w przygotowaniu.", manage: "Zarządzaj subskrypcją", close: "Zamknij",
      login: "Zaloguj się przez Google w Moje EggO przed wybraniem zakupu.", busy: "Otwieranie Stripe…", error: "Nie udało się otworzyć płatności. Spróbuj ponownie.",
      owned: "Masz już ten dostęp. Zamknij okno i rozpocznij grę.", existing: "Subskrypcja już istnieje. Otwórz zarządzanie subskrypcją.",
      pending: "Inna płatność jest już otwarta. Dokończ ją lub poczekaj na wygaśnięcie (do godziny).",
      expired: "Poprzednia płatność wygasła. Wybierz opcję jeszcze raz.", cancelRenewal: "Najpierw wyłącz odnawianie subskrypcji, a następnie kup stały dostęp."
    }
  };
  let language = "en", busy = false, selectedLevel = 3;
  let quote = null, quoteOwner = "", quoteLoading = false, quoteError = false, quoteEpoch = 0, quoteTimer;
  let serverOffset = 0;
  const track = (name, fields = {}) => { try { if (window.EggoAnalytics) window.EggoAnalytics.track(name, { level: selectedLevel, ...fields }); } catch (_) {} };
  const make = (tag, id) => { const element = document.createElement(tag); if (id) element.id = id; return element; };
  const dialog = make("dialog", "eggo-payment-dialog");
  dialog.setAttribute("aria-labelledby", "eggo-payment-title"); dialog.setAttribute("aria-describedby", "eggo-payment-introduction");
  const character = make("img", "eggo-payment-character");
  character.alt = ""; character.width = 190; character.height = 145;
  const eyebrow = make("p", "eggo-payment-level"), title = make("h2", "eggo-payment-title"), introduction = make("p", "eggo-payment-introduction");
  title.tabIndex = -1; title.setAttribute("autofocus", "");
  const mode = make("p", "eggo-payment-mode"), choices = make("div", "eggo-payment-choices");
  const promotion = make("section", "eggo-welcome-offer"), promotionTitle = make("strong"), promotionTerms = make("p"), countdown = make("p", "eggo-welcome-countdown");
  promotion.append(promotionTitle, promotionTerms, countdown); promotion.hidden = true;
  const cards = {}, buttons = {};
  for (const offer of ["annual", "subscription", "level_24h"]) {
    const button = make("button", "eggo-buy-" + offer); button.type = "button";
    const name = make("span"), price = make("span"), detail = make("span");
    name.className = "eggo-offer-name"; price.className = "eggo-offer-price"; detail.className = "eggo-offer-detail";
    const original = make("s"); original.className = "eggo-offer-original";
    button.append(name, price, detail); choices.append(button); cards[offer] = { name, price, detail, original }; buttons[offer] = button;
  }
  const note = make("p", "eggo-payment-note"), status = make("p", "eggo-payment-status");
  status.setAttribute("role", "status"); status.setAttribute("aria-live", "polite");
  for (const key of ["portal", "close"]) { buttons[key] = make("button", "eggo-payment-" + key); buttons[key].type = "button"; }
  dialog.append(character, eyebrow, title, introduction, mode, promotion, choices, note, status, buttons.portal, buttons.close);
  (document.getElementById("unity-container") || document.body).append(dialog);

  function syncModal() { if (window.EggoAccount && window.EggoAccount.syncModal) window.EggoAccount.syncModal(); }
  function render() {
    const t = copy[language]; dialog.lang = language;
    eyebrow.textContent = t.levelLabel + " " + selectedLevel; title.textContent = t.title; introduction.textContent = t.introduction;
    cards.annual.name.textContent = t.annual; cards.annual.price.textContent = t.annualPrice; cards.annual.detail.textContent = t.annualDetail;
    cards.subscription.name.textContent = t.subscription; cards.subscription.price.textContent = t.subscriptionPrice; cards.subscription.detail.textContent = t.subscriptionDetail;
    cards.level_24h.name.textContent = t.levelLabel + " " + selectedLevel; cards.level_24h.price.textContent = t.dayPrice; cards.level_24h.detail.textContent = t.dayDetail;
    const eligible = quoteOwner === (window.firebase && firebase.auth().currentUser?.uid) && quote?.eligible && quote.expiresAt * 1000 > Date.now() + serverOffset;
    promotion.hidden = !eligible;
    if (eligible) {
      promotionTitle.textContent = t.welcome; promotionTerms.textContent = t.terms;
      const seconds = Math.max(0, Math.ceil((quote.expiresAt * 1000 - Date.now() - serverOffset) / 1000));
      const days = Math.floor(seconds / 86400), hours = Math.floor(seconds / 3600) % 24;
      const minutes = Math.floor(seconds / 60) % 60, rest = seconds % 60;
      countdown.textContent = t.remaining + days + " " + t.days + " " + [hours, minutes, rest].map(n => String(n).padStart(2, "0")).join(":");
      cards.annual.price.textContent = "250 zł / " + ({ru:"год", en:"year", pl:"rok"})[language];
      cards.subscription.price.textContent = "25 zł / " + ({ru:"месяц", en:"month", pl:"miesiąc"})[language];
      cards.level_24h.price.textContent = "5 zł / 24 " + ({ru:"часа", en:"hours", pl:"godziny"})[language];
      for (const [offer, full] of [["annual", t.annualPrice], ["subscription", t.subscriptionPrice], ["level_24h", t.dayPrice]]) {
        cards[offer].original.textContent = full; cards[offer].price.append(cards[offer].original);
      }
      cards.annual.detail.textContent = {ru:"Все 7 уровней. 50% на первый год.", en:"All 7 levels. 50% off the first year.", pl:"Wszystkie 7 poziomów. 50% rabatu na pierwszy rok."}[language];
      cards.subscription.detail.textContent = {ru:"Все 7 уровней. 50% на первый месяц.", en:"All 7 levels. 50% off the first month.", pl:"Wszystkie 7 poziomów. 50% rabatu na pierwszy miesiąc."}[language];
    }
    note.textContent = t.note; buttons.portal.textContent = t.manage; buttons.close.textContent = t.close;
    mode.textContent = quoteLoading ? t.loadingOffer : quoteError ? t.offerError : !config.enabled ? t.disabled : config.environment === "sandbox" ? t.sandbox : "";
    for (const [key, button] of Object.entries(buttons)) button.disabled = busy || (key !== "close" && (!config.enabled || (key !== "portal" && (quoteLoading || quoteError || !quote))));
  }
  async function send(endpoint, body) {
    const user = firebase.auth().currentUser;
    if (!user) throw new Error("sign_in_required");
    const token = await user.getIdToken();
    const response = await fetch("/EggO/api/" + endpoint + ".php", { method: "POST", cache: "no-store",
      headers: { "Authorization": "Bearer " + token, "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || "unavailable");
    if (result.environment !== config.environment) throw new Error("environment_mismatch");
    return result;
  }
  async function purchase(offer) {
    if (busy || !config.enabled || (offer !== "portal" && (quoteLoading || quoteError || !quote))) return;
    const user = window.firebase && firebase.auth().currentUser;
    if (!user) { status.textContent = copy[language].login; track("checkout_error", { reason: "sign_in_required" }); return; }
    if (offer !== "portal") track("select_item", { offer });
    busy = true; status.textContent = copy[language].busy; render();
    try {
      let result, destination;
      if (offer === "portal") {
        track("billing_portal_open");
        result = await send("account", { action: "portal" }); destination = result.portalUrl;
      } else {
        const level = offer === "level_24h" ? selectedLevel : null;
        const key = "eggo-checkout:" + config.environment + ":" + user.uid + ":" + offer + ":" + level;
        let requestId;
        try { requestId = sessionStorage.getItem(key); } catch (_) { /* Optional persistence. */ }
        if (!requestId) {
          requestId = crypto.randomUUID();
          try { sessionStorage.setItem(key, requestId); } catch (_) { /* Optional persistence. */ }
        }
        track("begin_checkout", { offer });
        let analytics = null;
        try { if (window.EggoAnalytics) analytics = await window.EggoAnalytics.checkoutContext(); } catch (_) {}
        const discounted = quoteOwner === user.uid && quote?.eligible && quote.expiresAt * 1000 > Date.now() + serverOffset;
        const expectedAmountMinor = ({annual:50000, subscription:5000, level_24h:1000})[offer] / (discounted ? 2 : 1);
        try { result = await send("checkout", { offer, level, requestId, locale: language, environment: config.environment, expectedAmountMinor, ...(analytics ? { analytics } : {}) }); }
        catch (failure) {
          if (failure.message === "checkout_expired") { try { sessionStorage.removeItem(key); } catch (_) {} }
          if (failure.message === "offer_changed") { try { sessionStorage.removeItem(key); } catch (_) {} await loadQuote(); }
          throw failure;
        }
        destination = result.checkoutUrl;
      }
      const url = new URL(destination);
      const expectedHost = offer === "portal" ? "billing.stripe.com" : "checkout.stripe.com";
      if (url.protocol !== "https:" || url.hostname !== expectedHost || url.username || url.password) throw new Error("invalid_destination");
      if (offer !== "portal") {
        try { sessionStorage.setItem("eggo-last-checkout", JSON.stringify({ environment: config.environment,
          uid: user.uid, sessionId: result.checkoutSessionId, level: selectedLevel, locale: language,
          key: "eggo-checkout:" + config.environment + ":" + user.uid + ":" + offer + ":" + (offer === "level_24h" ? selectedLevel : null) })); } catch (_) {}
      }
      if (offer !== "portal") track("checkout_redirect", { offer });
      window.location.assign(url.href);
    } catch (failure) {
      track("checkout_error", { offer, reason: failure.message });
      const t = copy[language];
      status.textContent = ({ sign_in_required: t.login, access_already_owned: t.owned, subscription_already_exists: t.existing,
        cancel_renewal_before_annual: t.cancelRenewal, checkout_already_open: t.pending, checkout_expired: t.expired,
        checkout_not_enabled: t.disabled })[failure.message] || t.error;
    } finally { busy = false; render(); }
  }
  for (const offer of ["annual", "subscription", "level_24h", "portal"]) buttons[offer].addEventListener("click", () => purchase(offer));
  function closeDialog() {
    if (busy || !dialog.open) return;
    track("paywall_close"); dialog.close(); quoteEpoch++; clearInterval(quoteTimer);
    if (window.EggoCheckoutReturn) window.EggoCheckoutReturn.showExitFeedback(selectedLevel);
    syncModal();
  }
  buttons.close.addEventListener("click", closeDialog);
  dialog.addEventListener("cancel", event => { event.preventDefault(); if (!busy) closeDialog(); });
  dialog.addEventListener("close", () => { clearInterval(quoteTimer); syncModal(); });
  async function loadQuote() {
    const epoch = ++quoteEpoch, owner = window.firebase && firebase.auth().currentUser?.uid;
    quote = null; quoteLoading = !!owner && config.enabled; quoteError = false; quoteOwner = owner || ""; render();
    if (!quoteLoading) return;
    try {
      const result = await send("account", { action: "welcome" });
      if (epoch !== quoteEpoch || firebase.auth().currentUser?.uid !== owner) return;
      const value = result.welcome;
      if (!value || typeof value.eligible !== "boolean" || !Number.isSafeInteger(value.expiresAt) || !Number.isSafeInteger(value.serverTime)) throw new Error("invalid_quote");
      quote = value; serverOffset = value.serverTime * 1000 - Date.now();
    } catch (_) { if (epoch === quoteEpoch) quoteError = true; }
    finally { if (epoch === quoteEpoch) { quoteLoading = false; render(); } }
  }
  window.EggoPayments = {
    show: function (level) {
      if (busy) return;
      selectedLevel = Number.isInteger(level) && level >= 3 && level <= 7 ? level : 3;
      const currentLanguage = window.EggoAccount && window.EggoAccount.getLanguage && window.EggoAccount.getLanguage();
      if (copy[currentLanguage]) language = currentLanguage;
      status.textContent = ""; render();
      // Creating the hidden dialog must not compete with Unity's initial download.
      if (!character.src) character.src = "coffee-assets/coffee1.png";
      if (!dialog.open) { dialog.showModal(); track("paywall_view"); track("view_item_list"); }
      syncModal();
      clearInterval(quoteTimer);
      quoteTimer = setInterval(() => { if (dialog.open) render(); }, 1000);
      return loadQuote();
    },
    isOpen: () => dialog.open,
    setLanguage: function (index) { language = ["en", "pl", "ru"][index] || "en"; render(); }
  };
})();
