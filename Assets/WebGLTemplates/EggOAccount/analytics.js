(function (root, factory) {
  const api = factory();
  if (typeof module === "object" && module.exports) module.exports = api;
  else {
    root.EggoAnalyticsCore = api;
    const config = root.EGGO_ANALYTICS_CONFIG || {};
    const storage = { getItem: key => { try { return root.localStorage.getItem(key); } catch (_) { return null; } },
      setItem: (key, value) => { try { root.localStorage.setItem(key, value); } catch (_) {} } };
    let sdk, instance, ready, allowed = false, pending = [];
    const tracker = api.createTracker(config, {
      storage, location: root.location, referrer: root.document.referrer,
      start(settings) {
        allowed = true;
        root['ga-disable-' + config.measurementId] = false;
        if (instance) {
          if (root.gtag) root.gtag('consent', 'update', { analytics_storage: 'granted' });
          sdk.setAnalyticsCollectionEnabled(instance, true); return;
        }
        if (ready) return;
        // Use the existing Firebase project. Analytics is loaded only after consent.
        // A named SDK app lets Analytics options be set before any automatic event.
        ready = Promise.all([
          import('https://www.gstatic.com/firebasejs/9.23.0/firebase-app.js'),
          import('https://www.gstatic.com/firebasejs/9.23.0/firebase-analytics.js')
        ]).then(async ([apps, analytics]) => {
          sdk = analytics;
          if (!allowed || !(await sdk.isSupported())) { ready = null; return; }
          const app = apps.getApps().find(app => app.name === 'eggo-measurement') || apps.initializeApp(root.EGGO_FIREBASE_CONFIG, 'eggo-measurement');
          root.dataLayer = root.dataLayer || [];
          root.gtag = root.gtag || function () { root.dataLayer.push(arguments); };
          root.gtag('consent', 'default', { analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' });
          instance = sdk.initializeAnalytics(app, { config: { ...settings, send_page_view: false, cookie_prefix: 'eggo', cookie_domain: 'none',
            allow_google_signals: false, allow_ad_personalization_signals: false } });
          if (!allowed) { sdk.setAnalyticsCollectionEnabled(instance, false); pending = []; return; }
          for (const event of pending.splice(0)) sdk.logEvent(instance, event.name, event.params);
        }).catch(() => { pending = []; ready = null; });
      },
      emit(event, params) {
        if (!allowed) return;
        if (instance) sdk.logEvent(instance, event, params);
        else if (pending.length < 100) pending.push({ name: event, params });
      },
      async get(name) { await ready; if (!allowed || !instance || !root.gtag) return null; return new Promise(resolve => {
        const timeout = setTimeout(() => resolve(null), 800);
        root.gtag('get', config.measurementId, name, value => { clearTimeout(timeout); resolve(value); });
      }); },
      stop() {
        allowed = false; pending = [];
        if (instance) { if (root.gtag) root.gtag('consent', 'update', { analytics_storage: 'denied' }); sdk.setAnalyticsCollectionEnabled(instance, false); }
        root['ga-disable-' + config.measurementId] = true;
        for (const cookie of root.document.cookie.split(';')) {
          const name = cookie.trim().split('=')[0];
          if (/^eggo_ga(?:_|$)/.test(name)) root.document.cookie = name + '=; Max-Age=0; Path=/; SameSite=Lax';
        }
      }
    });
    root.EggoAnalytics = tracker;
    root.addEventListener('pagehide', event => { if (!event.persisted) tracker.abandonCurrent(); });
  }
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';
  const offers = {
    level_24h: { name: 'EggO Level 24h', price: 10 },
    subscription: { name: 'EggO Monthly', price: 50 },
    annual: { name: 'EggO Annual', price: 500 },
    permanent: { name: 'EggO Forever', price: 500 }
  };
  const events = new Set(['game_load_start', 'game_loaded', 'game_load_error', 'level_start', 'level_end', 'level_complete',
    'level_abandon', 'level_interrupted', 'registration_view', 'registration_close', 'login_attempt', 'login_cancel', 'login_error',
    'sign_up', 'login', 'account_error', 'paywall_view', 'paywall_close', 'view_item_list', 'select_item', 'begin_checkout',
    'checkout_error', 'checkout_redirect', 'access_granted', 'access_expired', 'billing_portal_open', 'language_change',
    'checkout_return_verified', 'checkout_return_cancelled', 'checkout_return_pending', 'checkout_return_error',
    'feedback_open', 'feedback_sent', 'feedback_error', 'exit_feedback_view', 'exit_feedback_answer', 'exit_feedback_close',
    'cycle_complete_view', 'cycle_reset_open', 'cycle_reset_confirm', 'cycle_reset_success', 'cycle_reset_error']);
  const reasons = new Set(['unknown', 'network', 'popup_closed', 'popup_blocked', 'cancelled', 'load_error', 'unavailable',
    'permission_denied', 'sign_in_required', 'access_already_owned', 'subscription_already_exists', 'checkout_already_open',
    'checkout_expired', 'checkout_not_enabled', 'cancel_renewal_before_permanent', 'invalid_destination', 'environment_mismatch',
    'too_expensive', 'unclear_value', 'just_browsing', 'other']);
  const campaignNames = { utm_source: 'campaign_source', utm_medium: 'campaign_medium', utm_campaign: 'campaign_name', utm_content: 'campaign_content', utm_id: 'campaign_id' };
  function campaignFromUrl(value) {
    const result = {};
    try {
      const url = new URL(value);
      for (const [query, name] of Object.entries(campaignNames)) {
        const item = url.searchParams.get(query);
        if (item && /^[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}$/.test(item)) result[name] = item;
      }
    } catch (_) {}
    return result;
  }
  function campaignUrl(values) {
    const url = new URL('https://verlema.life/EggO/');
    for (const key of Object.keys(campaignNames)) {
      if (values[key] && /^[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}$/.test(values[key])) url.searchParams.set(key, values[key]);
    }
    return url.href;
  }
  function item(offer, level) {
    return { item_id: 'eggo_' + offer, item_name: offers[offer].name, price: offers[offer].price, quantity: 1,
      ...(offer === 'level_24h' ? { item_variant: 'level_' + level } : {}) };
  }
  function createTracker(config, deps = {}) {
    const now = deps.now || Date.now;
    const environment = ['live', 'sandbox', 'development'].includes(config.environment) ? config.environment : 'development';
    const location = deps.location || { href: '', hostname: '', origin: '', pathname: '' };
    const enabled = config.enabled === true;
    const live = environment === 'live' && ['verlema.life', 'www.verlema.life'].includes(location.hostname) && /^G-[A-Z0-9]+$/.test(config.measurementId || '');
    const key = 'eggo.analytics.' + environment + '.consent.v1';
    let consent = config.requireConsent === false ? 'granted' : 'unknown';
    try { const saved = deps.storage && deps.storage.getItem(key); if (['granted', 'denied'].includes(saved)) consent = saved; } catch (_) {}
    let language = 'unknown', started = false, queue = [], history = [], active = null, sequence = 0;
    const listeners = new Set();
    const campaign = campaignFromUrl(location.href);
    const context = { app_environment: environment, app_language: language, ...campaign };
    const pageLocation = (location.origin && location.origin !== 'null' ? location.origin : '') + (location.pathname || '/');
    let pageReferrer = '';
    try { pageReferrer = new URL(deps.referrer).origin; } catch (_) {}
    const settings = { ...campaign, page_location: pageLocation, page_referrer: pageReferrer, page_title: 'EggO' };
    if (/^https:\/\/(checkout|billing)\.stripe\.com$/.test(pageReferrer)) { settings.ignore_referrer = true; settings.page_referrer = ''; }
    function start() {
      if (!enabled || consent !== 'granted' || started) return;
      started = true;
      if (live && deps.start) { try { deps.start(settings); } catch (_) {} }
      for (const event of queue.splice(0)) deliver(event);
    }
    function deliver(event) {
      if (!enabled || consent !== 'granted') return;
      history.push(event); if (history.length > 100) history.shift();
      if (live && deps.emit) { try { deps.emit(event.name, event.params); } catch (_) {} }
    }
    function track(name, input = {}) {
      if (!enabled || consent === 'denied' || !events.has(name)) return;
      const params = { ...context, app_language: language };
      if (Number.isInteger(input.level) && input.level >= 1 && input.level <= 7) params.level = input.level;
      if (params.level && name.startsWith('level_')) params.level_name = 'level_' + params.level;
      if (name === 'level_end' && active) params.success = active.completed === true;
      for (const field of ['duration_seconds', 'elapsed_ms']) {
        if (Number.isFinite(input[field])) params[field] = Math.max(0, Math.min(86400000, Math.round(input[field])));
      }
      if (offers[input.offer]) params.offer = input.offer;
      if (input.reason) params.reason = reasons.has(input.reason) ? input.reason : 'unknown';
      if (input.method === 'Google') params.method = 'Google';
      if (['account', 'level_gate', 'paywall_close', 'stripe_cancel', 'legacy_feedback'].includes(input.entry_point)) params.entry_point = input.entry_point;
      if (active && input.level === active.level) params.play_id = active.id;
      if (name === 'view_item_list') { params.item_list_id = 'eggo_paywall'; params.items = Object.keys(offers).map(offer => item(offer, params.level)); }
      if (['select_item', 'begin_checkout', 'checkout_redirect'].includes(name) && offers[params.offer]) {
        params.currency = 'PLN'; params.value = offers[params.offer].price; params.items = [item(params.offer, params.level)]; params.item_list_id = 'eggo_paywall';
      }
      const event = { name, params, timestamp: now() };
      if (consent !== 'granted') { if (queue.length < 50) queue.push(event); return; }
      start(); deliver(event);
    }
    function setConsent(value) {
      if (!['granted', 'denied'].includes(value)) return;
      consent = value;
      try { if (deps.storage) deps.storage.setItem(key, value); } catch (_) {}
      if (value === 'denied') { queue = []; history = []; started = false; if (deps.stop) { try { deps.stop(); } catch (_) {} } }
      else start();
      for (const listener of listeners) listener(consent);
    }
    function levelEvent(name, level, duration) {
      if (name === 'level_start') {
        if (active) abandonCurrent();
        active = { id: Math.floor(now() / 1000).toString(36) + '-' + (++sequence), level, at: now() };
      } else if (!active || active.level !== level) return;
      if (name === 'level_complete') active.completed = true;
      track(name, { level, duration_seconds: duration });
      if (['level_end', 'level_abandon'].includes(name)) active = null;
    }
    function abandonCurrent() { if (active) levelEvent('level_abandon', active.level, (now() - active.at) / 1000); }
    async function checkoutContext() {
      if (!enabled || consent !== 'granted') return null;
      if (!live) return { consent: true, clientId: '9999.' + Math.floor(now() / 1000), sessionId: String(Math.floor(now() / 1000)) };
      if (!deps.get) return null;
      let timeout;
      try {
        const [clientId, sessionId] = await Promise.race([
          Promise.all([deps.get('client_id'), deps.get('session_id')]),
          new Promise(resolve => { timeout = setTimeout(() => resolve([null, null]), 1000); })
        ]);
        if (consent !== 'granted' || !/^\d{1,20}\.\d{1,20}$/.test(String(clientId)) || !/^\d{1,20}$/.test(String(sessionId))) return null;
        return { consent: true, clientId: String(clientId), sessionId: String(sessionId) };
      } catch (_) { return null; }
      finally { clearTimeout(timeout); }
    }
    start();
    return { track, levelEvent, abandonCurrent, checkoutContext, setConsent,
      getConsent: () => consent, getEnvironment: () => environment,
      getDebugEvents: () => JSON.parse(JSON.stringify(history)),
      setLanguage(index) {
        language = ['en', 'pl', 'ru'][index] || 'en'; context.app_language = language;
        for (const event of queue) if (event.params.app_language === 'unknown') event.params.app_language = language;
      },
      subscribeConsent(fn) { listeners.add(fn); return () => listeners.delete(fn); } };
  }
  return { createTracker, campaignFromUrl, campaignUrl };
});
