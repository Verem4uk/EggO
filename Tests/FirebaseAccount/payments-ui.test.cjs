const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function setup(options = {}) {
  const elements = new Map(), requests = [], redirects = [], locks = [], stored = new Map();
  function make(tag) {
    const handlers = new Map();
    const element = { tag, children: [], disabled: false, open: false, textContent: '',
      append(...items) { this.children.push(...items); }, setAttribute(key, value) { this[key] = value; },
      addEventListener(type, fn) { if (!handlers.has(type)) handlers.set(type, []); handlers.get(type).push(fn); },
      async dispatch(type) { for (const fn of handlers.get(type) || []) await fn({ preventDefault() {} }); },
      async click() { if (!this.disabled) await this.dispatch('click'); },
      showModal() { assert.equal(this.open, false); this.open = true; }, close() { this.open = false; }
    };
    Object.defineProperty(element, 'id', { set(value) { this.identifier = value; elements.set(value, this); }, get() { return this.identifier; } });
    return element;
  }
  const container = make('main'); container.id = 'unity-container';
  let language = options.language || 'ru';
  const context = { console, URL, crypto: { randomUUID: () => 'request-' + (stored.size + 1) },
    EGGO_PAYMENTS_CONFIG: { enabled: options.enabled !== false, environment: 'sandbox' },
    document: { createElement: make, getElementById: id => elements.get(id), body: make('body') },
    firebase: { auth: () => ({ currentUser: options.guest ? null : { uid: 'alice', getIdToken: async () => 'test-token' } }) },
    sessionStorage: { getItem: key => stored.get(key), setItem: (key, value) => stored.set(key, value), removeItem: key => stored.delete(key) },
    location: { assign: url => redirects.push(url) },
    async fetch(url, request) {
      requests.push({ url, body: JSON.parse(request.body), headers: request.headers });
      return { ok: !options.error, json: async () => options.error ? { error: options.error } : {
        environment: options.wrongEnvironment ? 'live' : 'sandbox', checkoutUrl: 'https://checkout.stripe.com/c/pay/test', portalUrl: 'https://billing.stripe.com/p/session/test'
      } };
    }
  };
  context.window = context;
  context.EggoAccount = { getLanguage: () => language, syncModal: () => locks.push(context.EggoPayments.isOpen()) };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../Assets/WebGLTemplates/EggOAccount/payments.js'), 'utf8'), context);
  return { payments: context.EggoPayments, element: id => elements.get(id), requests, redirects, locks,
    setLanguage(value) { language = value; }, container };
}

test('payment dialog follows current game language and binds the day pass to the clicked level', () => {
  const app = setup();
  for (const [lang, title, day] of [['ru', 'Продолжим наше приключение?', 'Уровень 3'],
    ['en', 'Shall we continue our adventure?', 'Level 3'], ['pl', 'Kontynuujemy naszą przygodę?', 'Poziom 3']]) {
    app.setLanguage(lang); app.payments.show(3);
    assert.equal(app.element('eggo-payment-dialog').lang, lang);
    assert.equal(app.element('eggo-payment-title').textContent, title);
    assert.equal(app.element('eggo-buy-level_24h').children[0].textContent, day);
  }
  assert.equal(app.container.children[0], app.element('eggo-payment-dialog'), 'Dialog must remain inside fullscreen Unity container');
  assert.deepEqual(app.element('eggo-payment-choices').children.map(x => x.id), ['eggo-buy-permanent', 'eggo-buy-subscription', 'eggo-buy-level_24h']);
});

test('closing or Escape releases Unity input and allows opening payment again', async () => {
  const app = setup();
  app.payments.show(3); await app.element('eggo-payment-close').click();
  app.payments.show(3); await app.element('eggo-payment-dialog').dispatch('cancel');
  app.payments.show(4);
  assert.deepEqual(app.locks, [true, false, true, false, true]);
  assert.equal(app.requests.length, 0);
  assert.equal(app.element('eggo-buy-level_24h').children[0].textContent, 'Уровень 4');
});

test('all three choices send the correct authenticated offer, level and locale', async () => {
  for (const [offer, level] of [['permanent', null], ['subscription', null], ['level_24h', 3]]) {
    const app = setup({ language: 'pl' }); app.payments.show(3);
    await app.element('eggo-buy-' + offer).click();
    const request = app.requests[0];
    assert.equal(request.url, '/EggO/api/checkout.php');
    assert.equal(request.body.offer, offer); assert.equal(request.body.level, level); assert.equal(request.body.locale, 'pl');
    assert.equal(request.headers.Authorization, 'Bearer test-token');
    assert.deepEqual(app.redirects, ['https://checkout.stripe.com/c/pay/test']);
  }
});

test('guest, disabled checkout and failed payment never navigate or grant access', async () => {
  for (const options of [{ guest: true }, { enabled: false }, { error: 'checkout_not_enabled' }, { wrongEnvironment: true }]) {
    const app = setup(options); app.payments.show(3);
    await app.element('eggo-buy-level_24h').click();
    assert.equal(app.redirects.length, 0);
    assert.equal(app.payments.isOpen(), true);
  }
});

test('billing portal is a separate authenticated action', async () => {
  const app = setup(); app.payments.show(3);
  await app.element('eggo-payment-portal').click();
  assert.deepEqual(app.requests[0].body, { action: 'portal' });
  assert.deepEqual(app.redirects, ['https://billing.stripe.com/p/session/test']);
});
