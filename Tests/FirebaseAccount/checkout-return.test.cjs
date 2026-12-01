const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../Assets/WebGLTemplates/EggOAccount/checkout-return.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
function setup(options = {}) {
  const elements = new Map(), requests = [], writes = [], timers = new Map(), intervals = new Map(), storage = options.storage || new Map(), locks = [], audio = [], events = [];
  const make = tag => {
    const handlers = {};
    const e = { tag, hidden: false, value: '', dataset: {}, open: false, children: [],
      append(...items) { this.children.push(...items); }, setAttribute(k, v) { this[k] = v; },
      addEventListener(k, fn) { handlers[k] = fn; }, focus() {},
      showModal() { this.open = true; }, close() { this.open = false; },
      async dispatch(k) { await handlers[k]?.({ preventDefault() {} }); },
      async click() { if (!this.disabled && !this.hidden) await this.dispatch('click'); }
    };
    Object.defineProperty(e, 'id', { get() { return this.identifier; }, set(v) { this.identifier = v; elements.set(v, this); } });
    return e;
  };
  const container = make('main'); container.id = 'unity-container';
  let account = options.account || { ready: true, uid: 'alice' }, observer, timer = 0, reviewFailure = options.reviewFailure;
  let result = { environment: 'sandbox', state: options.state || 'success', offer: options.offer || 'level_24h', level: 4, sessionId: 'cs_test_one', expiresAt: options.expiresAt };
  const loc = new URL('https://verlema.life/EggO/' + (options.noReturn ? '' : '?eggo_checkout=returned&eggo_order=' + 'a'.repeat(64)));
  const ctx = { console, URL, URLSearchParams, AbortController,
    document: { createElement: make, getElementById: id => elements.get(id), body: make('body') }, location: loc,
    history: { state: null, replaceState(_a, _b, value) { ctx.location = new URL(value); } },
    EGGO_PAYMENTS_CONFIG: { environment: 'sandbox', enabled: true },
    sessionStorage: { getItem: k => storage.get(k), setItem: (k, v) => storage.set(k, v), removeItem: k => storage.delete(k) },
    setTimeout(fn, ms) { const id = ++timer; timers.set(id, { fn, ms }); return id; }, clearTimeout(id) { timers.delete(id); },
    setInterval(fn) { const id = ++timer; intervals.set(id, fn); return id; }, clearInterval(id) { intervals.delete(id); },
    Audio: function (src) { const a = { src, plays: 0, pauses: 0, play() { this.plays++; return options.blockAudio ? Promise.reject(new Error("NotAllowedError")) : Promise.resolve(); }, pause() { this.pauses++; } }; audio.push(a); return a; },
    addEventListener() {},
    async fetch(url, request) { requests.push({ url, request }); if (options.deferred) return options.deferred; return { ok: true, json: async () => result }; }
  };
  const firestore = () => ({ collection(name) { assert.equal(name, 'reviews'); return { async add(value) { writes.push(value); if (reviewFailure) throw new Error('offline'); } }; } });
  firestore.FieldValue = { serverTimestamp: () => 'server-timestamp' };
  ctx.firebase = { auth: () => ({ currentUser: account.uid ? { uid: account.uid, getIdToken: async () => 'test-token' } : null }), firestore };
  ctx.EggoAccount = { getState: () => account, getLanguage: () => options.lang || 'ru', syncModal: () => locks.push(ctx.EggoCheckoutReturn?.isOpen() || false),
    subscribe(fn) { observer = fn; fn(account); }, returnToRoadMap() { ctx.continued = true; return true; }, requestRegistration() { ctx.registration = true; } };
  ctx.EggoPayments = { show(level) { ctx.selectedLevel = level; } };
  ctx.EggoAnalytics = { track(name, fields) { events.push({ name, fields }); } };
  ctx.window = ctx;
  if (options.frames) ctx.Image = function () { options.frames.push(this); };
  vm.runInNewContext(source, ctx);
  if (options.payments) vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../../Assets/WebGLTemplates/EggOAccount/payments.js'), 'utf8'), ctx);
  return { ctx, elements, requests, writes, timers, intervals, audio, locks, storage, events,
    el: id => elements.get('eggo-result-' + id),
    account(value) { account = value; observer(value); }, result(value) { result = { ...result, ...value }; },
    reviewFailure(value) { reviewFailure = value; } };
}
test('cold game startup and background renders do not request purchase artwork or animation media', async () => {
  const frames = [];
  const app = setup({ noReturn: true, payments: true, frames });
  for (const language of [0, 1, 2]) {
    app.ctx.EggoPayments.setLanguage(language);
    app.ctx.EggoCheckoutReturn.setLanguage(language);
  }
  app.account({ ready: true, uid: 'bob' });
  await flush();
  assert.equal(app.elements.get('eggo-payment-character').src, undefined);
  assert.equal(app.el('character').src, undefined);
  assert.equal(frames.length, 0);
  assert.equal(app.audio.length, 0);
  assert.equal(app.requests.length, 0);

  app.ctx.EggoPayments.show(3);
  assert.equal(app.elements.get('eggo-payment-character').src, 'coffee-assets/coffee1.png');
  assert.equal(app.el('character').src, undefined);
  await app.elements.get('eggo-payment-close').click();
  assert.equal(app.el('character').src, 'coffee-assets/sad.png');
  assert.equal(frames.length, 0);
  assert.equal(app.audio.length, 0);
});

test('return URL never confirms payment; pending response polls and keeps Unity blocked', async () => {
  const app = setup({ state: 'pending' }); await flush();
  assert.equal(app.el('dialog').dataset.state, 'waiting');
  assert.equal(app.el('drink'), undefined); assert.equal(app.audio.length, 0);
  assert.equal(app.requests.length, 1); assert.equal(app.requests[0].request.headers.Authorization, 'Bearer test-token');
  assert.equal(app.ctx.location.search, '', 'Remove transaction parameters from address/history');
  assert.equal(app.locks.at(-1), true);
  await app.el('back').click(); assert.equal(app.locks.at(-1), false);
  assert.equal(app.timers.size, 0); assert.equal(app.requests[0].request.signal.aborted, true);
});
test('verified success automatically starts the original animation and attempts audio without a button', async () => {
  const app = setup(); await flush();
  assert.equal(app.el('dialog').dataset.state, 'success'); assert.equal(app.el('drink'), undefined);
  assert.equal(app.audio[0].plays, 1);
  const frames = [];
  const tick = [...app.intervals.values()][0];
  for (let i = 0; i < 6; i++) { tick(); frames.push(app.el('character').src); }
  assert.deepEqual(frames.map(x => x.split('/').pop()), ['coffee2.png', 'coffee3.png', 'coffee3.png', 'coffee4.png', 'coffee4.png', 'coffee5.png']);
  assert.equal(app.intervals.size, 0);
  await app.el('continue').click(); assert.equal(app.ctx.continued, true); assert.equal(app.audio[0].pauses, 1);
});
test('cancelled checkout offers optional reasons and returns to game without requiring a review', async () => {
  const app = setup({ state: 'cancelled' }); await flush();
  assert.ok(app.el('character').src.endsWith('sad.png')); assert.equal(app.el('review').hidden, true);
  await app.el('back').click(); assert.equal(app.el('dialog').open, false); assert.equal(app.writes.length, 0);
});
test('review keeps text on failure and writes only once after successful retry', async () => {
  const app = setup({ state: 'cancelled', reviewFailure: true }); await flush();
  await app.el('feedback').click(); app.el('text').value = '  Удобнее с кофе  ';
  await app.el('review').dispatch('submit'); assert.equal(app.el('text').value, '  Удобнее с кофе  ');
  assert.match(app.el('review-status').textContent, /Не удалось/);
  app.reviewFailure(false); await app.el('review').dispatch('submit');
  assert.equal(app.el('text').value, ''); assert.match(app.el('review-status').textContent, /Спасибо/);
  assert.deepEqual(Object.keys(app.writes[1]).sort(), ['createdAt', 'lang', 'source', 'text']);
  assert.equal(app.writes[1].source, 'no coffee'); assert.equal(app.writes[1].text, 'Удобнее с кофе');
  await app.el('review').dispatch('submit'); assert.equal(app.writes.length, 2);
});
test('Auth restoration waits; guest can sign in and account switch hides previous success', async () => {
  const app = setup({ account: { ready: false, uid: '' } }); await flush(); assert.equal(app.requests.length, 0);
  app.account({ ready: true, uid: '' }); assert.equal(app.el('dialog').dataset.state, 'login');
  await app.el('login').click(); assert.equal(app.ctx.registration, true);
  app.account({ ready: true, uid: 'alice' }); await flush(); assert.equal(app.el('dialog').dataset.state, 'success');
  app.account({ ready: true, uid: '' }); assert.equal(app.el('dialog').dataset.state, 'login');
  assert.equal(app.el('drink'), undefined);
});
test('feedback can open inside game, close and reopen in all three languages without API traffic', async () => {
  const app = setup({ noReturn: true }); assert.equal(app.el('dialog').open, false);
  for (const [index, lang, title] of [[2, 'ru', 'Пока не готов? Всё хорошо'], [0, 'en', "Not ready yet? That's okay"], [1, 'pl', 'Jeszcze nie teraz? W porządku']]) {
    app.ctx.EggoAccount.getLanguage = () => lang; app.ctx.EggoCheckoutReturn.setLanguage(index); app.ctx.EggoCheckoutReturn.showFeedback();
    assert.equal(app.el('dialog').lang, lang); assert.equal(app.el('title').textContent, title);
    await app.el('dialog').dispatch('cancel'); assert.equal(app.el('dialog').open, false);
  }
  assert.equal(app.requests.length, 0);
});

test('a response arriving after dismissal cannot reopen the result or celebrate payment', async () => {
  let resolve;
  const app = setup({ deferred: new Promise(r => { resolve = r; }) }); await flush();
  await app.el('back').click();
  resolve({ ok: true, json: async () => ({ environment: 'sandbox', state: 'success', offer: 'permanent', level: null }) });
  await flush();
  assert.equal(app.el('dialog').open, false); assert.equal(app.el('dialog').dataset.state, 'waiting');
  assert.equal(app.el('drink'), undefined); assert.equal(app.audio.length, 0);
});

test('browser autoplay denial leaves the automatic animation running and Continue available', async () => {
  const app = setup({ blockAudio: true }); await flush();
  assert.equal(app.audio[0].plays, 1); assert.equal(app.intervals.size, 1);
  const tick = [...app.intervals.values()][0];
  for (let i = 0; i < 6; i++) tick();
  assert.ok(app.el('character').src.endsWith('coffee5.png'));
  app.ctx.EggoCheckoutReturn.setLanguage(0);
  assert.ok(app.el('character').src.endsWith('coffee5.png'), 'Rerender must preserve final animation frame');
  assert.equal(app.audio[0].plays, 1, 'Language changes must not replay the animation');
  await app.el('continue').click(); assert.equal(app.ctx.continued, true);
});

test('automatic animation waits for frame preloading and does not start after closing the dialog', async () => {
  for (const close of [false, true]) {
    const frames = [], app = setup({ frames }); await flush();
    assert.equal(frames.length, 5); assert.equal(app.audio.length, 0); assert.equal(app.intervals.size, 0);
    if (close) await app.el('back').click();
    frames.forEach(frame => frame.onload()); await flush();
    assert.equal(app.audio.length, close ? 0 : 1); assert.equal(app.intervals.size, close ? 0 : 1);
  }
});

test('real paywall close shows exit feedback once per tab, including Escape and reload', async () => {
  const app = setup({ noReturn: true, payments: true });
  app.ctx.EggoPayments.show(5); await app.elements.get('eggo-payment-close').click();
  assert.equal(app.el('dialog').open, true); assert.equal(app.locks.at(-1), true);
  assert.deepEqual(JSON.parse(JSON.stringify(app.events.find(e=>e.name==='exit_feedback_view').fields)), {entry_point:'paywall_close',level:5});
  await app.el('back').click();
  app.ctx.EggoPayments.show(5); await app.elements.get('eggo-payment-dialog').dispatch('cancel');
  assert.equal(app.el('dialog').open, false); assert.equal(app.locks.at(-1), false);
  assert.equal(app.events.filter(e=>e.name==='exit_feedback_view').length, 1);
  const reloaded = setup({ noReturn: true, storage: app.storage });
  assert.equal(reloaded.ctx.EggoCheckoutReturn.showExitFeedback(5), false);
  assert.equal(reloaded.el('dialog').open, false);
});
test('each reason is recorded once without writing a public comment or private text', async () => {
  for (const reason of ['too_expensive','unclear_value','just_browsing']) {
    const app=setup({noReturn:true}); app.ctx.EggoCheckoutReturn.showExitFeedback(6);
    await app.elements.get('eggo-reason-'+reason).click(); await app.elements.get('eggo-reason-'+reason).click();
    const answers=app.events.filter(e=>e.name==='exit_feedback_answer'); assert.equal(answers.length,1);
    assert.equal(answers[0].fields.reason,reason); assert.equal(answers[0].fields.level,6);
    assert.equal(app.writes.length,0); assert.equal(app.requests.length,0);
    assert.match(app.el('reason-status').textContent,/Спасибо/);
  }
});
test('success has the agreed purchase-specific heading and no feedback prompt', async () => {
  const app=setup(); await flush();
  assert.equal(app.el('title').textContent,'Уровень 4 открыт на 24 часа');
  assert.equal(app.el('feedback').hidden,true); assert.equal(app.el('reasons').hidden,true);
  assert.equal(app.events.filter(e=>e.name==='exit_feedback_view').length,0);
});

test('subscription success renders the actual server paid-through date in all game languages', async () => {
  const expiresAt = 1800000123;
  const app = setup({ offer: 'subscription', expiresAt }); await flush();
  for (const [index, lang, prefix] of [[2, 'ru', 'Доступ оплачен до'], [0, 'en', 'Access is paid through'], [1, 'pl', 'Dostęp jest opłacony do']]) {
    app.ctx.EggoCheckoutReturn.setLanguage(index);
    const expected = new Date(expiresAt * 1000).toLocaleString(lang, { year:'numeric',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit',timeZoneName:'short' });
    assert.ok(app.el('access').textContent.includes(prefix));
    assert.ok(app.el('access').textContent.includes(expected));
  }
  const forever = setup({ offer: 'permanent' }); await flush();
  assert.equal(forever.el('title').textContent, 'EggO теперь твой — навсегда');
  assert.equal(forever.el('access').textContent, '');
});
