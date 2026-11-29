const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../../Assets/WebGLTemplates/EggOAccount');

test('the actual WebGL template enables sandbox payments before account and analytics initialization', () => {
  const html = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
  const scripts = [...html.matchAll(/<script\s+src="([^"]+)"/g)].map(match => match[1]);
  const configIndex = scripts.indexOf('build-config.js');
  assert.ok(configIndex >= 0);
  assert.equal(scripts.includes('analytics-ui.js'), false);
  assert.equal(html.includes('id="eggo-account-button"'), false);
  for (const file of ['analytics-config.js', 'analytics.js', 'firebase-backend.js', 'account-ui.js', 'payments.js', 'checkout-return.js']) {
    assert.ok(scripts.indexOf(file) > configIndex, file + ' must load after the build preset');
  }
  for (const file of scripts.filter(file => !file.startsWith('https://'))) assert.ok(fs.existsSync(path.join(root, file)), file);
});

test('the shipped preset uses sandbox profiles and never sends analytics into production', () => {
  let network = 0, selectedCollection;
  const context = {
    console, URL, location: { href:'https://verlema.life/EggO/',hostname:'verlema.life',origin:'https://verlema.life',pathname:'/EggO/' },
    document: { referrer:'', cookie:'' }, addEventListener() {},
    localStorage: { getItem() { return null; }, setItem() {} },
    fetch() { network++; throw new Error('No production requests allowed'); }
  };
  context.window = context;
  for (const file of ['build-config.js', 'analytics-config.js', 'analytics.js', 'firebase-backend.js']) {
    vm.runInNewContext(fs.readFileSync(path.join(root, file), 'utf8'), context, { filename:file });
  }
  assert.equal(context.EGGO_PAYMENTS_CONFIG.enabled, true);
  assert.equal(context.EGGO_PAYMENTS_CONFIG.environment, 'sandbox');
  assert.equal(context.EGGO_ANALYTICS_CONFIG.environment, 'sandbox');
  assert.equal(context.EGGO_ANALYTICS_CONFIG.requireConsent, false);
  assert.equal(context.EggoAnalytics.getConsent(), 'granted');
  const backend = context.EggoFirebaseBackend.createBackend({ firestore: { FieldValue: {} } }, {
    auth: () => ({}), firestore: () => ({ collection(name) {
      selectedCollection = name; return {doc:() => ({onSnapshot(){}})};
    } })
  }, context.EGGO_PAYMENTS_CONFIG);
  backend.watchProgress('test-user', () => {}, () => {});
  assert.equal(selectedCollection, 'eggoSandboxUsers');
  context.EggoAnalytics.setLanguage(2);
  context.EggoAnalytics.track('game_loaded');
  assert.equal(context.EggoAnalytics.getDebugEvents().at(-1).params.app_environment, 'sandbox');
  assert.equal(network, 0);
});
