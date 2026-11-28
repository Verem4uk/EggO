(function () {
  "use strict";
  const config = window.EGGO_PAYMENTS_CONFIG || { enabled: false };
  const copy = {
    ru: { title: "Открой свой EggO", level: "Один уровень на 24 часа — 10 zł", month: "Все уровни — 50 zł / месяц", forever: "Все уровни навсегда — 500 zł",
      note: "Подписка продлевается автоматически. Автопродление можно отменить в управлении подпиской; доступ сохранится до конца оплаченного срока.",
      sandbox: "Тестовый режим Stripe — используй только тестовую карту.", disabled: "Покупки ещё готовятся к запуску.", manage: "Управлять подпиской", close: "Закрыть",
      login: "Сначала войди через Google в «Мой EggO», затем выбери покупку.", busy: "Открываем Stripe…", error: "Не удалось открыть оплату. Попробуй ещё раз.",
      owned: "Этот доступ у тебя уже есть.", existing: "Подписка уже существует. Открой управление подпиской.", pending: "У тебя уже открыта другая оплата. Заверши её или подожди, пока она истечёт (до часа).", choose: "Уровень" },
    en: { title: "Open your EggO", level: "One level for 24 hours — 10 zł", month: "All levels — 50 zł / month", forever: "All levels forever — 500 zł",
      note: "Subscriptions renew automatically. Cancel renewal in subscription management; access remains until the paid period ends.",
      sandbox: "Stripe test mode — use a test card only.", disabled: "Purchases are being prepared.", manage: "Manage subscription", close: "Close",
      login: "Sign in with Google in My EggO first, then select a purchase.", busy: "Opening Stripe…", error: "Could not open payment. Please try again.",
      owned: "You already own this access.", existing: "A subscription already exists. Open subscription management.", pending: "Another checkout is already open. Complete it or wait for it to expire (up to one hour).", choose: "Level" },
    pl: { title: "Otwórz swoje EggO", level: "Jeden poziom na 24 godziny — 10 zł", month: "Wszystkie poziomy — 50 zł / miesiąc", forever: "Wszystkie poziomy na zawsze — 500 zł",
      note: "Subskrypcja odnawia się automatycznie. Możesz wyłączyć odnawianie w zarządzaniu subskrypcją; dostęp pozostanie do końca opłaconego okresu.",
      sandbox: "Tryb testowy Stripe — używaj tylko karty testowej.", disabled: "Płatności są w przygotowaniu.", manage: "Zarządzaj subskrypcją", close: "Zamknij",
      login: "Najpierw zaloguj się przez Google w Moje EggO, a potem wybierz zakup.", busy: "Otwieranie Stripe…", error: "Nie udało się otworzyć płatności. Spróbuj ponownie.",
      owned: "Masz już ten dostęp.", existing: "Subskrypcja już istnieje. Otwórz zarządzanie subskrypcją.", pending: "Inna płatność jest już otwarta. Dokończ ją lub poczekaj na wygaśnięcie (do godziny).", choose: "Poziom" }
  };
  let language = "ru", busy = false;
  const dialog = document.createElement("dialog");
  dialog.id = "eggo-payment-dialog";
  const title = document.createElement("h2"), note = document.createElement("p"), mode = document.createElement("p");
  const select = document.createElement("select");
  for (let i = 3; i <= 7; i++) { const option = document.createElement("option"); option.value = String(i); option.textContent = String(i); select.append(option); }
  const status = document.createElement("p"); status.setAttribute("role", "status");
  const buttons = {};
  for (const offer of ["level_24h", "subscription", "permanent", "portal", "close"]) {
    buttons[offer] = document.createElement("button"); buttons[offer].type = "button";
  }
  dialog.append(title, mode, select, buttons.level_24h, buttons.subscription, buttons.permanent, note, buttons.portal, status, buttons.close);
  document.body.append(dialog);
  function render() {
    const t = copy[language]; title.textContent = t.title; note.textContent = t.note;
    mode.textContent = !config.enabled ? t.disabled : config.environment === "sandbox" ? t.sandbox : "";
    select.setAttribute("aria-label", t.choose);
    buttons.level_24h.textContent = t.level; buttons.subscription.textContent = t.month; buttons.permanent.textContent = t.forever;
    buttons.portal.textContent = t.manage; buttons.close.textContent = t.close;
    for (const [key, button] of Object.entries(buttons)) button.disabled = busy || (key !== "close" && !config.enabled);
    select.disabled = busy;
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
    if (busy || !config.enabled) return;
    const t = copy[language];
    const user = window.firebase && firebase.auth().currentUser;
    if (!user) { status.textContent = t.login; return; }
    busy = true; status.textContent = t.busy; render();
    try {
      let result, destination;
      if (offer === "portal") {
        result = await send("account", { action: "portal" }); destination = result.portalUrl;
      } else {
        const level = offer === "level_24h" ? Number(select.value) : null;
        const key = "eggo-checkout:" + config.environment + ":" + user.uid + ":" + offer + ":" + level;
        let requestId;
        try { requestId = sessionStorage.getItem(key); } catch (_) { /* Optional persistence. */ }
        if (!requestId) {
          requestId = crypto.randomUUID();
          try { sessionStorage.setItem(key, requestId); } catch (_) { /* Optional persistence. */ }
        }
        try { result = await send("checkout", { offer, level, requestId, locale: language }); }
        catch (failure) {
          if (failure.message === "checkout_expired") { try { sessionStorage.removeItem(key); } catch (_) {} }
          throw failure;
        }
        destination = result.checkoutUrl;
      }
      const url = new URL(destination);
      if (url.protocol !== "https:" || !["checkout.stripe.com", "billing.stripe.com"].includes(url.hostname)) throw new Error("invalid_destination");
      window.location.assign(url.href);
    } catch (failure) {
      status.textContent = ({sign_in_required:t.login, access_already_owned:t.owned, subscription_already_exists:t.existing,
        cancel_renewal_before_permanent:language === "ru" ? "Сначала отключи автопродление в управлении подпиской, затем купи доступ навсегда." :
          language === "pl" ? "Najpierw wyłącz odnawianie subskrypcji, a następnie kup stały dostęp." : "Cancel subscription renewal first, then purchase permanent access.",
        checkout_already_open:t.pending, checkout_not_enabled:t.disabled})[failure.message] || t.error;
    } finally { busy = false; render(); }
  }
  for (const offer of ["level_24h", "subscription", "permanent", "portal"]) buttons[offer].addEventListener("click", () => void purchase(offer));
  buttons.close.addEventListener("click", () => dialog.close());
  window.EggoPayments = {
    show: function (level) { select.value = String(Number.isInteger(level) && level >= 3 && level <= 7 ? level : 3); status.textContent = ""; render(); if (!dialog.open) dialog.showModal(); },
    setLanguage: function (index) { language = ["en", "pl", "ru"][index] || "en"; render(); }
  };
})();
