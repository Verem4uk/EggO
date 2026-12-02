(function () {
  "use strict";
  const copy = {
    en: { account: "My EggO", title: "Your EggO", greeting: "Let's get to know each other",
      loginHint: "To sign in later or on another device, tap the meditating EggO.",
      invitation: "Great, the first level is behind us! Now sign in with Google so I can save your progress and we can continue our adventure through the subconscious.",
      signIn: "Continue with Google", signOut: "Sign out", close: "Close", loading: "Loading your account…", progress: "Completed levels: ",
      saved: "Progress saved", syncing: "Progress has not synced yet. Keep this browser's data until it is saved.",
      retry: "Try again", error: "Could not load or save your account. Check your connection and try again.",
      loginError: "Sign-in did not finish. Allow the Google sign-in window and try again.", unavailable: "Sign-in is not available. You can still play level 1.",
      noAccess: "No paid access yet", permanent: "Permanent access", subscription: "Full access until ", dayPass: "Level access until ",
      unsavedLogout: "Some progress has not synced. Try again before signing out." },
    pl: { account: "Moje EggO", title: "Twoje EggO", greeting: "Poznajmy się bliżej",
      loginHint: "Aby zalogować się później lub na innym urządzeniu, kliknij medytującego EggO.",
      invitation: "Świetnie, pierwszy poziom już za nami! Teraz zaloguj się przez Google, abym mógł zapisywać Twoje postępy i żebyśmy mogli kontynuować naszą przygodę w podświadomości.",
      signIn: "Kontynuuj z Google", signOut: "Wyloguj się", close: "Zamknij", loading: "Wczytywanie konta…", progress: "Ukończone poziomy: ",
      saved: "Postęp zapisany", syncing: "Postęp nie został jeszcze zsynchronizowany. Zachowaj dane tej przeglądarki do czasu zapisu.",
      retry: "Spróbuj ponownie", error: "Nie udało się wczytać lub zapisać konta. Sprawdź połączenie i spróbuj ponownie.",
      loginError: "Logowanie nie zostało zakończone. Zezwól na okno logowania Google i spróbuj ponownie.", unavailable: "Logowanie jest niedostępne. Nadal możesz grać na poziomie 1.",
      noAccess: "Brak płatnego dostępu", permanent: "Stały dostęp", subscription: "Pełny dostęp do ", dayPass: "Dostęp do poziomu do ",
      unsavedLogout: "Część postępu nie została zsynchronizowana. Spróbuj ponownie przed wylogowaniem." },
    ru: { account: "Мой EggO", title: "Твой EggO", greeting: "Давай познакомимся поближе",
      loginHint: "Чтобы войти позже или с другого устройства, нажми на медитирующего EggO.",
      invitation: "Отлично, первый уровень позади! Теперь нужно зайти через Google, чтобы я мог сохранять твой прогресс и мы смогли продолжить наше приключение по подсознанию.",
      signIn: "Продолжить с Google", signOut: "Выйти", close: "Закрыть", loading: "Загружаем аккаунт…", progress: "Пройдено уровней: ",
      saved: "Прогресс сохранён", syncing: "Прогресс ещё не синхронизирован. Не очищай данные этого браузера до сохранения.",
      retry: "Повторить", error: "Не удалось загрузить или сохранить аккаунт. Проверь соединение и попробуй снова.",
      loginError: "Вход не завершён. Разреши окно входа Google и попробуй снова.", unavailable: "Вход пока недоступен. Первый уровень можно пройти без регистрации.",
      noAccess: "Платного доступа пока нет", permanent: "Постоянный доступ", subscription: "Полный доступ до ", dayPass: "Доступ к уровню до ",
      unsavedLogout: "Часть прогресса ещё не синхронизирована. Повтори сохранение перед выходом." }
  };
  let language = "en";
  try { language = ["en", "pl", "ru"][Number(window.localStorage.getItem("eggo.language"))] || "en"; } catch (_) {}
  let unity;
  let receiver;
  let store;
  const observers = new Set();
  let requestedRegistration = false;
  let busy = false;
  let signInError = "";
  let previousFocus;
  let lastState = { ready: false, uid: "", name: "", completedLevel: 0, access: {}, syncing: false, error: "" };
  const text = () => copy[language];
  const button = document.getElementById("eggo-account-button");
  const dialog = document.getElementById("eggo-account-dialog");
  const title = document.getElementById("eggo-account-title");
  title.tabIndex = -1;
  const character = document.getElementById("eggo-account-character");
  const description = document.getElementById("eggo-account-description");
  const loginHint = document.getElementById("eggo-account-login-hint");
  const status = document.getElementById("eggo-account-status");
  const access = document.getElementById("eggo-account-access");
  const error = document.getElementById("eggo-account-error");
  const signIn = document.getElementById("eggo-sign-in");
  const signOut = document.getElementById("eggo-sign-out");
  const retry = document.getElementById("eggo-account-retry");
  const close = document.getElementById("eggo-account-close");
  const track = (name, fields) => { try { if (window.EggoAnalytics) window.EggoAnalytics.track(name, fields); } catch (_) {} };

  function notify() {
    if (!unity || !receiver) return;
    unity.SendMessage(receiver, "ReceiveAccountState", JSON.stringify({
      ready: lastState.ready, uid: lastState.uid, completedLevel: lastState.completedLevel, cycle: lastState.cycle || 0
    }));
  }
  function notifyModal() {
    const paymentOpen = window.EggoPayments && window.EggoPayments.isOpen && window.EggoPayments.isOpen();
    const resultOpen = window.EggoCheckoutReturn && window.EggoCheckoutReturn.isOpen();
    const cycleOpen = window.EggoCycle && window.EggoCycle.isOpen();
    if (unity && receiver) unity.SendMessage(receiver, "SetAccountModalOpen", dialog.open || paymentOpen || resultOpen || cycleOpen ? "1" : "0");
  }
  function cancelPendingRegistration() {
    if (requestedRegistration) track("registration_close", { entry_point: "level_gate" });
    if (requestedRegistration && unity && receiver) unity.SendMessage(receiver, "CancelAccountRegistration");
    requestedRegistration = false;
  }
  function render() {
    const t = text();
    if (button) button.textContent = t.account;
    title.textContent = lastState.uid ? t.title : t.greeting;
    dialog.dataset.mode = lastState.uid ? "account" : "guest";
    dialog.lang = language;
    if (character) character.hidden = false;
    description.textContent = lastState.uid ? lastState.name : t.invitation;
    if (loginHint) {
      loginHint.textContent = t.loginHint;
      loginHint.hidden = !!lastState.uid;
    }
    status.textContent = !store ? t.unavailable : !lastState.ready ? t.loading : !lastState.uid ? "" :
      t.progress + lastState.completedLevel + "/7. " + (lastState.syncing ? t.syncing : t.saved);
    const lines = [];
    const grants = lastState.access || {};
    const format = value => new Date(value).toLocaleString(language);
    if (lastState.uid && lastState.ready) {
      if (grants.permanent) lines.push(t.permanent);
      else {
        if (grants.subscriptionExpiresAt > Date.now()) lines.push(t.subscription + format(grants.subscriptionExpiresAt));
        for (const [level, expiry] of Object.entries(grants.levelExpiresAt || {})) {
          if (expiry > Date.now()) lines.push(level + ": " + t.dayPass + format(expiry));
        }
      }
      if (!lines.length) lines.push(t.noAccess);
    }
    access.textContent = lines.join("\n");
    error.textContent = signInError || (lastState.error ? t.error : "");
    signIn.textContent = t.signIn;
    signIn.hidden = !!lastState.uid;
    signIn.disabled = busy || !store;
    signOut.textContent = t.signOut;
    signOut.hidden = !lastState.uid;
    signOut.disabled = busy || lastState.syncing;
    retry.textContent = t.retry;
    retry.hidden = !store || !(lastState.error || lastState.syncing);
    retry.disabled = busy;
    close.textContent = t.close;
    if (button) button.dataset.sync = lastState.error || lastState.syncing ? "pending" : "saved";
  }
  function open() {
    if (!dialog.open) {
      previousFocus = document.activeElement;
      dialog.showModal();
      title.focus();
      if (requestedRegistration) track("registration_view", { entry_point: "level_gate" });
    }
    notifyModal();
    render();
  }
  function dismiss(cancelRegistration) {
    if (cancelRegistration) cancelPendingRegistration();
    requestedRegistration = false;
    dialog.close();
    notifyModal();
    if (previousFocus) previousFocus.focus();
  }

  // The bridge exists even if a CDN is blocked: guest play remains available,
  // while paid access and registration fail closed.
  window.EggoAccount = {
    attachUnity: function (instance) { unity = instance; notify(); notifyModal(); },
    registerUnity: function (objectName) { receiver = objectName; notify(); notifyModal(); },
    getState: () => lastState,
    subscribe: function (fn) { observers.add(fn); fn(lastState); return () => observers.delete(fn); },
    returnToRoadMap: function () {
      if (!unity || !receiver) return false;
      unity.SendMessage(receiver, "ContinueAfterCheckout");
      return true;
    },
    getLanguage: () => language,
    open,
    syncModal: notifyModal,
    hasAccess: level => store ? store.hasAccess(level) : level === 1,
    beginSession: async function (level, requestId) {
      const uid = lastState.uid;
      const allowed = store ? await store.beginSession(level) : false;
      if (uid === lastState.uid && !allowed) {
        if (store && !store.hasAccess(level) && window.EggoPayments) window.EggoPayments.show(level);
        else open();
      }
      if (unity && receiver) unity.SendMessage(receiver, "ReceiveLevelStart", JSON.stringify({
        uid, level, requestId, allowed: allowed && uid === lastState.uid
      }));
    },
    saveProgress: level => store ? store.saveProgress(level) : Promise.resolve(false),
    resetProgress: () => store ? store.resetProgress() : Promise.resolve(false),
    requestRegistration: function () { requestedRegistration = true; open(); },
    setLanguage: function (index) {
      const previous = language;
      language = ["en", "pl", "ru"][index] || "en";
      try { window.localStorage.setItem("eggo.language", String(["en", "pl", "ru"].indexOf(language))); } catch (_) {}
      if (window.EggoAnalytics) {
        window.EggoAnalytics.setLanguage(index);
        if (previous !== language) track("language_change");
      }
      if (window.EggoPayments) window.EggoPayments.setLanguage(index);
      if (window.EggoCheckoutReturn) window.EggoCheckoutReturn.setLanguage(index);
      if (window.EggoCycle) window.EggoCycle.setLanguage(index);
      render();
    }
  };
  if (button) button.addEventListener("click", open);
  close.addEventListener("click", () => dismiss(true));
  dialog.addEventListener("cancel", event => { event.preventDefault(); dismiss(true); });
  dialog.addEventListener("close", () => {
    // A queued close event from the previous opening must not cancel a new one.
    if (dialog.open) return;
    cancelPendingRegistration();
    notifyModal();
  });
  signIn.addEventListener("click", async function () {
    if (!store || busy) return;
    busy = true;
    signInError = "";
    render();
    track("login_attempt", { method: "Google", entry_point: requestedRegistration ? "level_gate" : "account" });
    try {
      const credential = await store.signIn();
      track("login", { method: "Google" });
      if (credential && credential.additionalUserInfo && credential.additionalUserInfo.isNewUser) track("sign_up", { method: "Google" });
    }
    catch (failure) {
      const cancelled = failure.code === "auth/popup-closed-by-user" || failure.code === "auth/cancelled-popup-request";
      track(cancelled ? "login_cancel" : "login_error", { method: "Google", reason: cancelled ? "popup_closed" :
        failure.code === "auth/popup-blocked" ? "popup_blocked" : failure.code === "auth/network-request-failed" ? "network" : "unknown" });
      if (failure.code !== "auth/popup-closed-by-user" && failure.code !== "auth/cancelled-popup-request") {
        signInError = text().loginError;
        console.error("EggO sign-in failed:", failure.code || "unknown");
      }
    } finally { busy = false; render(); }
  });
  signOut.addEventListener("click", async function () {
    if (!store || busy) return;
    if (lastState.syncing) { signInError = text().unsavedLogout; render(); return; }
    busy = true;
    render();
    try { await store.signOut(); }
    catch (_) { signInError = text().error; }
    finally { busy = false; render(); }
  });
  retry.addEventListener("click", async function () {
    if (!store || busy) return;
    busy = true;
    signInError = "";
    render();
    try { await store.retry(); } finally { busy = false; render(); }
  });
  window.addEventListener("online", () => { if (store) void store.retry(); });

  try {
    const app = firebase.initializeApp(window.EGGO_FIREBASE_CONFIG);
    const backend = EggoFirebaseBackend.createBackend(firebase, app, window.EGGO_PAYMENTS_CONFIG || {});
    // No sign-in credentials are stored by our code; Firebase manages Auth.
    let storage;
    try { storage = window.localStorage; } catch (_) { storage = { getItem: () => null, setItem: () => {} }; }
    if ((window.EGGO_PAYMENTS_CONFIG || {}).environment === "sandbox") {
      const baseStorage = storage;
      storage = { getItem: key => baseStorage.getItem("eggo.sandbox." + key),
        setItem: (key, value) => baseStorage.setItem("eggo.sandbox." + key, value) };
    }
    store = EggoAccountStore.createStore(backend, storage);
    store.subscribe(function (state) {
      if (state.error && state.error !== lastState.error) track("account_error", { reason: "unavailable" });
      if (state.uid && state.uid === lastState.uid && state.ready && lastState.ready) {
        const paid = access => access.permanent === true || Number(access.subscriptionExpiresAt) > Date.now() ||
          Object.values(access.levelExpiresAt || {}).some(expiry => Number(expiry) > Date.now());
        if (paid(state.access || {}) && !paid(lastState.access || {})) track("access_granted");
      }
      lastState = state;
      render();
      notify();
      if (requestedRegistration && state.uid && state.ready) {
        // Preserve the original level click before releasing Unity's modal input lock.
        if (unity && receiver) unity.SendMessage(receiver, "CompleteAccountRegistration");
        dismiss(false);
      }
      for (const observer of observers) { try { observer(state); } catch (_) {} }
    });
    store.start();
  } catch (failure) {
    console.error("EggO account setup failed:", failure.code || failure.name);
    lastState.ready = true;
    render();
  }
  window.sendAnalyticsEvent = function (eventName, level, duration) {
    try {
      if (window.EggoAnalytics) window.EggoAnalytics.levelEvent(eventName, level, duration);
    } catch (_) { /* Analytics never gates play or saving. */ }
  };
  render();
})();
