(function () {
  "use strict";
  const config = window.EGGO_PAYMENTS_CONFIG || { enabled: false };
  const copy = {
    ru: {
      title: "Продолжим наше приключение?", introduction: "Выбери, как тебе удобнее играть дальше.", levelLabel: "Уровень",
      permanent: "EggO навсегда", permanentPrice: "500 zł", permanentDetail: "Все 7 уровней. Один платёж — доступ навсегда.",
      subscription: "Подписка на EggO", subscriptionPrice: "50 zł / месяц", subscriptionDetail: "Все 7 уровней и неограниченные повторные игры.",
      dayPrice: "10 zł / 24 часа", dayDetail: "Доступ только к этому уровню на 24 часа. Каждый следующий платный уровень покупается отдельно.",
      note: "Подписка продлевается автоматически. Автопродление можно отменить в любой момент — оплаченный срок сохранится.",
      sandbox: "Тестовый режим Stripe — используй только тестовую карту.", disabled: "Покупки ещё готовятся к запуску.", manage: "Управлять подпиской", close: "Закрыть",
      login: "Чтобы выбрать покупку, сначала войди через Google в «Мой EggO».", busy: "Открываем Stripe…", error: "Не удалось открыть оплату. Попробуй ещё раз.",
      owned: "Этот доступ у тебя уже есть. Закрой окно и начни игру.", existing: "Подписка уже существует. Открой управление подпиской.",
      pending: "У тебя уже открыта другая оплата. Заверши её или подожди, пока она истечёт (до часа).",
      expired: "Предыдущая оплата истекла. Нажми на выбранный вариант ещё раз.", cancelRenewal: "Сначала отключи автопродление в управлении подпиской, затем купи доступ навсегда."
    },
    en: {
      title: "Shall we continue our adventure?", introduction: "Choose how you would like to keep playing.", levelLabel: "Level",
      permanent: "EggO forever", permanentPrice: "500 zł", permanentDetail: "All 7 levels. One payment for permanent access.",
      subscription: "EggO subscription", subscriptionPrice: "50 zł / month", subscriptionDetail: "All 7 levels and unlimited replay.",
      dayPrice: "10 zł / 24 hours", dayDetail: "Access to this level only for 24 hours. Each further paid level is purchased separately.",
      note: "Your subscription renews automatically. Cancel renewal at any time — access stays until the paid period ends.",
      sandbox: "Stripe test mode — use a test card only.", disabled: "Purchases are being prepared.", manage: "Manage subscription", close: "Close",
      login: "Sign in with Google in My EggO before choosing a purchase.", busy: "Opening Stripe…", error: "Could not open payment. Please try again.",
      owned: "You already own this access. Close this window and start playing.", existing: "A subscription already exists. Open subscription management.",
      pending: "Another checkout is already open. Complete it or wait for it to expire (up to one hour).",
      expired: "Your previous checkout expired. Select your option again.", cancelRenewal: "Cancel subscription renewal first, then purchase permanent access."
    },
    pl: {
      title: "Kontynuujemy naszą przygodę?", introduction: "Wybierz, jak chcesz grać dalej.", levelLabel: "Poziom",
      permanent: "EggO na zawsze", permanentPrice: "500 zł", permanentDetail: "Wszystkie 7 poziomów. Jeden zakup — stały dostęp.",
      subscription: "Subskrypcja EggO", subscriptionPrice: "50 zł / miesiąc", subscriptionDetail: "Wszystkie 7 poziomów i gra bez limitu powtórzeń.",
      dayPrice: "10 zł / 24 godziny", dayDetail: "Dostęp tylko do tego poziomu na 24 godziny. Każdy kolejny płatny poziom kupujesz osobno.",
      note: "Subskrypcja odnawia się automatycznie. Możesz wyłączyć odnawianie w dowolnym momencie — opłacony okres pozostanie aktywny.",
      sandbox: "Tryb testowy Stripe — używaj tylko karty testowej.", disabled: "Płatności są w przygotowaniu.", manage: "Zarządzaj subskrypcją", close: "Zamknij",
      login: "Zaloguj się przez Google w Moje EggO przed wybraniem zakupu.", busy: "Otwieranie Stripe…", error: "Nie udało się otworzyć płatności. Spróbuj ponownie.",
      owned: "Masz już ten dostęp. Zamknij okno i rozpocznij grę.", existing: "Subskrypcja już istnieje. Otwórz zarządzanie subskrypcją.",
      pending: "Inna płatność jest już otwarta. Dokończ ją lub poczekaj na wygaśnięcie (do godziny).",
      expired: "Poprzednia płatność wygasła. Wybierz opcję jeszcze raz.", cancelRenewal: "Najpierw wyłącz odnawianie subskrypcji, a następnie kup stały dostęp."
    }
  };
  let language = "en", busy = false, selectedLevel = 3;
  const track = (name, fields = {}) => { try { if (window.EggoAnalytics) window.EggoAnalytics.track(name, { level: selectedLevel, ...fields }); } catch (_) {} };
  const make = (tag, id) => { const element = document.createElement(tag); if (id) element.id = id; return element; };
  const dialog = make("dialog", "eggo-payment-dialog");
  dialog.setAttribute("aria-labelledby", "eggo-payment-title"); dialog.setAttribute("aria-describedby", "eggo-payment-introduction");
  const character = make("img", "eggo-payment-character");
  character.alt = ""; character.width = 190; character.height = 145;
  const eyebrow = make("p", "eggo-payment-level"), title = make("h2", "eggo-payment-title"), introduction = make("p", "eggo-payment-introduction");
  title.tabIndex = -1; title.setAttribute("autofocus", "");
  const mode = make("p", "eggo-payment-mode"), choices = make("div", "eggo-payment-choices");
  const cards = {}, buttons = {};
  for (const offer of ["permanent", "subscription", "level_24h"]) {
    const button = make("button", "eggo-buy-" + offer); button.type = "button";
    const name = make("span"), price = make("span"), detail = make("span");
    name.className = "eggo-offer-name"; price.className = "eggo-offer-price"; detail.className = "eggo-offer-detail";
    button.append(name, price, detail); choices.append(button); cards[offer] = { name, price, detail }; buttons[offer] = button;
  }
  const note = make("p", "eggo-payment-note"), status = make("p", "eggo-payment-status");
  status.setAttribute("role", "status"); status.setAttribute("aria-live", "polite");
  for (const key of ["portal", "close"]) { buttons[key] = make("button", "eggo-payment-" + key); buttons[key].type = "button"; }
  dialog.append(character, eyebrow, title, introduction, mode, choices, note, status, buttons.portal, buttons.close);
  (document.getElementById("unity-container") || document.body).append(dialog);

  function syncModal() { if (window.EggoAccount && window.EggoAccount.syncModal) window.EggoAccount.syncModal(); }
  function render() {
    const t = copy[language]; dialog.lang = language;
    eyebrow.textContent = t.levelLabel + " " + selectedLevel; title.textContent = t.title; introduction.textContent = t.introduction;
    cards.permanent.name.textContent = t.permanent; cards.permanent.price.textContent = t.permanentPrice; cards.permanent.detail.textContent = t.permanentDetail;
    cards.subscription.name.textContent = t.subscription; cards.subscription.price.textContent = t.subscriptionPrice; cards.subscription.detail.textContent = t.subscriptionDetail;
    cards.level_24h.name.textContent = t.levelLabel + " " + selectedLevel; cards.level_24h.price.textContent = t.dayPrice; cards.level_24h.detail.textContent = t.dayDetail;
    note.textContent = t.note; buttons.portal.textContent = t.manage; buttons.close.textContent = t.close;
    mode.textContent = !config.enabled ? t.disabled : config.environment === "sandbox" ? t.sandbox : "";
    for (const [key, button] of Object.entries(buttons)) button.disabled = busy || (key !== "close" && !config.enabled);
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
        try { result = await send("checkout", { offer, level, requestId, locale: language, ...(analytics ? { analytics } : {}) }); }
        catch (failure) {
          if (failure.message === "checkout_expired") { try { sessionStorage.removeItem(key); } catch (_) {} }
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
        cancel_renewal_before_permanent: t.cancelRenewal, checkout_already_open: t.pending, checkout_expired: t.expired,
        checkout_not_enabled: t.disabled })[failure.message] || t.error;
    } finally { busy = false; render(); }
  }
  for (const offer of ["permanent", "subscription", "level_24h", "portal"]) buttons[offer].addEventListener("click", () => purchase(offer));
  function closeDialog() {
    if (busy || !dialog.open) return;
    track("paywall_close"); dialog.close();
    if (window.EggoCheckoutReturn) window.EggoCheckoutReturn.showExitFeedback(selectedLevel);
    syncModal();
  }
  buttons.close.addEventListener("click", closeDialog);
  dialog.addEventListener("cancel", event => { event.preventDefault(); if (!busy) closeDialog(); });
  dialog.addEventListener("close", syncModal);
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
    },
    isOpen: () => dialog.open,
    setLanguage: function (index) { language = ["en", "pl", "ru"][index] || "en"; render(); }
  };
})();
