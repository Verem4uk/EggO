const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function setup(options = {}) {
  const elements = new Map(), messages = [], closeEvents = [];
  function element(id) {
    if (!elements.has(id)) {
      const handlers = new Map();
      elements.set(id, { dataset: {}, hidden: false, disabled: false, open: false, textContent: '',
        addEventListener(type, fn) { if (!handlers.has(type)) handlers.set(type, []); handlers.get(type).push(fn); },
        async dispatch(type) { for (const fn of handlers.get(type) || []) await fn({ preventDefault() {} }); },
        async click() { if (!this.disabled) await this.dispatch('click'); },
        showModal() { assert.equal(this.open, false); this.open = true; },
        close() { this.open = false; closeEvents.push(() => this.dispatch('close')); },
        focus() {}
      });
    }
    return elements.get(id);
  }
  let state = { ready: true, uid: '', name: '', completedLevel: 1, access: {}, syncing: false, error: '' };
  let subscriber, signIns = 0;
  const store = {
    subscribe(next) { subscriber = next; next(state); }, start() {},
    hasAccess(level) { return level === 1 || (state.ready && !!state.uid && level === 2); },
    beginSession: options.beginSession || (async () => true),
    async signIn() { signIns++; }, async retry() {}, async saveProgress() {}, async signOut() {}
  };
  const context = {
    console, document: { getElementById: id => options.noLauncher && id === 'eggo-account-button' ? null : element(id), activeElement: { focus() {} } },
    addEventListener() {}, localStorage: { getItem(key) { return options.storage?.get(key) ?? null; }, setItem(key, value) { options.storage?.set(key, value); } },
    firebase: { initializeApp() { return {}; } },
    EggoFirebaseBackend: { createBackend() { return {}; } }, EggoAccountStore: { createStore() { return store; } }
  };
  context.window = context;
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../Assets/WebGLTemplates/EggOAccount/account-ui.js'), 'utf8'), context);
  context.EggoAccount.attachUnity({ SendMessage(...args) { messages.push(args); } });
  context.EggoAccount.registerUnity('Controller');
  return { account: context.EggoAccount, element, messages,
    paymentOpen(value) { context.EggoPayments = { isOpen: () => value }; context.EggoAccount.syncModal(); },
    resultOpen(value) { context.EggoCheckoutReturn = { isOpen: () => value }; context.EggoAccount.syncModal(); },
    emit(value) { state = { ...state, ...value }; subscriber(state); },
    signIns: () => signIns,
    async flushClose() { for (const dispatch of closeEvents.splice(0)) await dispatch(); }
  };
}

test('registration follows all three selected game languages, including changing while open', () => {
  const app = setup();
  for (const [index, lang, title, button, close] of [
    [0, 'en', "Let's get to know each other", 'Continue with Google', 'Close'],
    [1, 'pl', 'Poznajmy się bliżej', 'Kontynuuj z Google', 'Zamknij'],
    [2, 'ru', 'Давай познакомимся поближе', 'Продолжить с Google', 'Закрыть']
  ]) {
    app.account.setLanguage(index);
    if (!app.element('eggo-account-dialog').open) app.account.requestRegistration();
    assert.equal(app.element('eggo-account-dialog').lang, lang);
    assert.equal(app.element('eggo-account-title').textContent, title);
    assert.equal(app.element('eggo-sign-in').textContent, button);
    assert.equal(app.element('eggo-account-close').textContent, close);
    assert.ok(app.element('eggo-account-description').textContent.includes('Google'));
    assert.equal(app.element('eggo-account-character').hidden, false);
    assert.ok(app.element('eggo-account-login-hint').textContent.length > 20);
    assert.equal(app.element('eggo-account-login-hint').hidden, false);
  }
});

test('closing and requesting registration repeatedly reopens it without signing in or losing level 1', async () => {
  const app = setup();
  for (let attempt = 0; attempt < 3; attempt++) {
    app.account.requestRegistration();
    assert.equal(app.element('eggo-account-dialog').open, true);
    assert.equal(app.account.hasAccess(1), true);
    assert.equal(app.account.hasAccess(2), false);
    await app.element('eggo-account-close').click();
    await app.flushClose();
    assert.equal(app.element('eggo-account-dialog').open, false);
    assert.equal(app.account.hasAccess(1), true);
  }
  assert.equal(app.signIns(), 0);
  assert.equal(app.messages.filter(x => x[1] === 'CancelAccountRegistration').length, 3);
  assert.equal(app.messages.at(-1)[1], 'SetAccountModalOpen');
  assert.equal(app.messages.at(-1)[2], '0');
});

test('Escape cancels registration, and a queued old close cannot cancel the next opening', async () => {
  const app = setup();
  app.account.requestRegistration();
  await app.element('eggo-account-dialog').dispatch('cancel');
  assert.equal(app.messages.filter(x => x[1] === 'CancelAccountRegistration').length, 1);
  app.account.requestRegistration();
  await app.flushClose();
  assert.equal(app.element('eggo-account-dialog').open, true);
  assert.equal(app.messages.filter(x => x[1] === 'CancelAccountRegistration').length, 1);
  assert.deepEqual(app.messages.at(-1).slice(1), ['SetAccountModalOpen', '1']);
});

test('Google button starts sign-in; only a ready authenticated account completes registration', async () => {
  const app = setup();
  app.account.requestRegistration();
  await app.element('eggo-sign-in').click();
  assert.equal(app.signIns(), 1);
  assert.equal(app.element('eggo-account-dialog').open, true);
  app.emit({ uid: 'alice', name: 'Alice', ready: false });
  assert.equal(app.element('eggo-account-dialog').open, true);
  app.emit({ ready: true });
  await app.flushClose();
  assert.equal(app.element('eggo-account-dialog').open, false);
  assert.equal(app.account.hasAccess(2), true);
  assert.equal(app.messages.some(x => x[1] === 'CancelAccountRegistration'), false);
  const completed = app.messages.findIndex(x => x[1] === 'CompleteAccountRegistration');
  assert.ok(completed >= 0, 'Ready sign-in must explicitly resume the clicked level');
  assert.ok(completed < app.messages.findLastIndex(x => x[1] === 'SetAccountModalOpen' && x[2] === '0'),
    'Resume must be queued before Unity input is unlocked');
  assert.deepEqual(app.messages.at(-1).slice(1), ['SetAccountModalOpen', '0']);
});

test('manual account sign-in and a dismissed registration do not resume a level', async () => {
  const manual = setup(); manual.account.open(); manual.emit({uid:'alice', ready:true});
  assert.equal(manual.messages.some(x => x[1] === 'CompleteAccountRegistration'), false);
  const cancelled = setup(); cancelled.account.requestRegistration();
  await cancelled.element('eggo-account-close').click(); await cancelled.flushClose();
  cancelled.emit({uid:'alice', ready:true});
  assert.equal(cancelled.messages.some(x => x[1] === 'CompleteAccountRegistration'), false);
});

test('signed-in account keeps the meditating character and localized profile content', () => {
  const app = setup(); app.account.setLanguage(2);
  app.emit({uid:'alice', name:'Alice', completedLevel:3, ready:true, access:{permanent:true}});
  app.account.open();
  assert.equal(app.element('eggo-account-dialog').dataset.mode,'account');
  assert.equal(app.element('eggo-account-character').hidden,false);
  assert.equal(app.element('eggo-account-login-hint').hidden,true);
  assert.equal(app.element('eggo-account-title').textContent,'Твой EggO');
  assert.equal(app.element('eggo-account-description').textContent,'Alice');
  assert.match(app.element('eggo-account-status').textContent,/3\/7/);
  assert.equal(app.element('eggo-account-access').textContent,'Постоянный доступ');
});

test('closing registration does not unlock Unity while a payment dialog is still open', async () => {
  const app = setup(); app.account.requestRegistration(); app.paymentOpen(true);
  await app.element('eggo-account-close').click(); await app.flushClose();
  assert.deepEqual(app.messages.at(-1).slice(1), ['SetAccountModalOpen', '1']);
  app.paymentOpen(false);
  assert.deepEqual(app.messages.at(-1).slice(1), ['SetAccountModalOpen', '0']);
});

test('closing Google dialog keeps checkout result modal in control of Unity input', async () => {
  const app = setup(); app.resultOpen(true); app.account.requestRegistration();
  await app.element('eggo-account-close').click(); await app.flushClose();
  assert.deepEqual(app.messages.at(-1).slice(1), ['SetAccountModalOpen', '1']);
  app.resultOpen(false);
  assert.deepEqual(app.messages.at(-1).slice(1), ['SetAccountModalOpen', '0']);
  assert.equal(app.account.returnToRoadMap(), true);
  assert.deepEqual(app.messages.at(-1), ['Controller', 'ContinueAfterCheckout']);
});

test('paid start acknowledgements include request and owner; account changes cannot authorize the next user', async () => {
  const app = setup(); app.emit({ uid: 'alice', ready: true });
  await app.account.beginSession(3, 41);
  assert.equal(app.messages.at(-1)[1], 'ReceiveLevelStart');
  assert.deepEqual(JSON.parse(app.messages.at(-1)[2]), { uid: 'alice', level: 3, requestId: 41, allowed: true });
  let resolve;
  const late = setup({ beginSession: () => new Promise(r => { resolve = r; }) });
  late.emit({ uid: 'alice', ready: true }); const begin = late.account.beginSession(3, 42);
  late.emit({ uid: 'bob', ready: true }); resolve(true); await begin;
  assert.deepEqual(JSON.parse(late.messages.at(-1)[2]), { uid: 'alice', level: 3, requestId: 42, allowed: false });
});

test('registration and account API remain usable without the floating account launcher', async () => {
  const app = setup({ noLauncher: true });
  app.account.requestRegistration(); assert.equal(app.element('eggo-account-dialog').open, true);
  await app.element('eggo-account-close').click();
  app.account.requestRegistration(); assert.equal(app.element('eggo-account-dialog').open, true);
  await app.element('eggo-account-close').click();
  app.account.open(); assert.equal(app.element('eggo-account-dialog').open, true);
  app.emit({ uid: 'alice', ready: true });
  assert.equal(app.element('eggo-account-login-hint').hidden, true);
});


test('selected language restores on the next page and survives progress changes',()=>{
 const storage=new Map([['eggo.language','2']]);
 const app=setup({storage});assert.equal(app.account.getLanguage(),'ru');
 app.account.setLanguage(1);assert.equal(storage.get('eggo.language'),'1');
 app.emit({completedLevel:0,cycle:1});assert.equal(app.account.getLanguage(),'pl');
 const next=setup({storage});assert.equal(next.account.getLanguage(),'pl');
});
