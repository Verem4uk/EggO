const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createTracker, campaignFromUrl, campaignUrl } = require('../../Assets/WebGLTemplates/EggOAccount/analytics.js');

test('default-on analytics still respects a previously saved opt-out', async () => {
  let starts = 0, sends = 0;
  const tracker = createTracker({ enabled:true, environment:'live', measurementId:'G-TEST123', requireConsent:false }, {
    storage:{getItem:()=> 'denied',setItem(){}}, location:{hostname:'verlema.life'},
    start(){starts++},emit(){sends++}
  });
  tracker.track('game_loaded');
  assert.equal(tracker.getConsent(),'denied'); assert.equal(starts,0); assert.equal(sends,0);
  assert.equal(await tracker.checkoutContext(),null);
});

test('exit feedback reports only approved reasons and context, never the comment text', () => {
  const app = setup(); app.tracker.setConsent('granted');
  app.tracker.track('exit_feedback_view', {entry_point:'paywall_close',level:5});
  for (const reason of ['too_expensive','unclear_value','just_browsing','other']) {
    app.tracker.track('exit_feedback_answer', {reason,entry_point:'paywall_close',level:5,text:'private answer',comment:'private answer',uid:'private user'});
  }
  app.tracker.track('exit_feedback_close', {entry_point:'paywall_close',level:5});
  assert.equal(app.emitted.length,6);
  assert.deepEqual(app.emitted.filter(e=>e.name==='exit_feedback_answer').map(e=>e.params.reason), ['too_expensive','unclear_value','just_browsing','other']);
  assert.ok(app.emitted.every(e=>e.params.entry_point==='paywall_close' && e.params.level===5));
  assert.ok(!JSON.stringify(app.emitted).includes('private'));
});

function setup(options = {}) {
  const emitted = [], starts = [], stored = new Map(); let clock = 1000000000, stops = 0;
  const tracker = createTracker({ enabled: true, environment: options.environment || 'live', measurementId: 'G-TEST123', requireConsent: true }, {
    now: () => clock, storage: { getItem: key => stored.get(key), setItem: (key, value) => stored.set(key, value) },
    location: { hostname: options.hostname || 'verlema.life', origin: 'https://verlema.life', pathname: '/EggO/',
      href: 'https://verlema.life/EggO/?utm_source=instagram&utm_medium=paid_social&utm_campaign=launch_ru&token=secret&email=alice@example.com' },
    referrer: 'https://example.com/private?token=secret', start: value => starts.push(value), emit: (name, params) => emitted.push({ name, params }),
    stop: () => { stops++; }, get: async name => name === 'client_id' ? '123.456' : '123456'
  });
  return { tracker, emitted, starts, stored, stops: () => stops, setTime: value => { clock = value; } };
}

test('no network analytics before consent; consent flushes only sanitized queued events', () => {
  const app = setup(); app.tracker.track('game_load_start'); app.tracker.track('registration_view', { entry_point: 'level_gate', email: 'private' });
  assert.equal(app.starts.length, 0); assert.equal(app.emitted.length, 0);
  app.tracker.setConsent('granted');
  assert.equal(app.starts.length, 1); assert.equal(app.emitted.length, 2);
  assert.equal(app.starts[0].page_location, 'https://verlema.life/EggO/');
  assert.equal(app.starts[0].page_referrer, 'https://example.com');
  assert.equal(app.emitted[1].params.campaign_source, 'instagram');
  assert.ok(!JSON.stringify([app.starts, app.emitted]).includes('secret'));
  assert.ok(!JSON.stringify(app.emitted).includes('email'));
});

test('decline clears queued events, disables reporting and cannot block payment context', async () => {
  const app = setup(); app.tracker.track('game_load_start'); app.tracker.setConsent('denied'); app.tracker.track('begin_checkout', { offer: 'permanent' });
  assert.equal(app.emitted.length, 0); assert.equal(app.stops(), 1);
  assert.equal(await app.tracker.checkoutContext(), null);
  app.tracker.setConsent('granted'); app.tracker.track('game_loaded');
  assert.deepEqual(app.emitted.map(e => e.name), ['game_loaded']);
  app.tracker.setConsent('denied');
  assert.deepEqual(app.tracker.getDebugEvents(), []);
});

test('sandbox and unknown hosts never emit into live Firebase Analytics', async () => {
  for (const options of [{ environment: 'sandbox' }, { environment: 'development' }, { hostname: 'localhost' }]) {
    const app = setup(options); app.tracker.setConsent('granted'); app.tracker.track('game_loaded');
    assert.equal(app.starts.length, 0); assert.equal(app.emitted.length, 0);
    assert.equal(app.tracker.getDebugEvents().length, 1);
  }
});

test('client cannot claim purchase/refund revenue or smuggle private parameters', () => {
  const app = setup(); app.tracker.setConsent('granted');
  app.tracker.track('purchase', { value: 10000 }); app.tracker.track('refund');
  app.tracker.track('select_item', { level: 3, offer: 'level_24h', value: 999, email: 'private', answer: 'private', user_id: 'private' });
  assert.equal(app.emitted.length, 1);
  assert.equal(app.emitted[0].params.value, 10);
  assert.equal(app.emitted[0].params.items[0].item_variant, 'level_3');
  assert.ok(!JSON.stringify(app.emitted).includes('private'));
});

test('play sessions distinguish completion and abandonment without duplicate abandon events', () => {
  const app = setup(); app.tracker.setConsent('granted'); app.tracker.setLanguage(2);
  app.tracker.levelEvent('level_start', 1, 0); app.setTime(1000010000);
  app.tracker.levelEvent('level_complete', 1, 10); app.tracker.levelEvent('level_end', 1, 10); app.tracker.abandonCurrent();
  app.tracker.levelEvent('level_start', 2, 0); app.setTime(1000020000); app.tracker.abandonCurrent(); app.tracker.abandonCurrent();
  assert.deepEqual(app.emitted.map(e => e.name), ['level_start', 'level_complete', 'level_end', 'level_start', 'level_abandon']);
  assert.equal(app.emitted[1].params.play_id, app.emitted[0].params.play_id);
  assert.equal(app.emitted[0].params.level_name, 'level_1');
  assert.equal(app.emitted[2].params.success, true);
  assert.notEqual(app.emitted[3].params.play_id, app.emitted[0].params.play_id);
  assert.equal(app.emitted[4].params.duration_seconds, 10);
  assert.equal(app.emitted[4].params.app_language, 'ru');
});

test('only consented anonymous IDs can correlate verified server purchases', async () => {
  const app = setup(); assert.equal(await app.tracker.checkoutContext(), null);
  app.tracker.setConsent('granted');
  assert.deepEqual(await app.tracker.checkoutContext(), { consent: true, clientId: '123.456', sessionId: '123456' });
});

test('UTM helper permits only agreed campaign slugs and a fixed EggO destination', () => {
  const url = campaignUrl({ utm_source: 'instagram', utm_medium: 'paid_social', utm_campaign: 'launch_ru', utm_content: 'video_01',
    utm_id: 'launch_1', email: 'private', token: 'secret' });
  assert.equal(new URL(url).origin, 'https://verlema.life');
  assert.equal(new URL(url).pathname, '/EggO/');
  assert.equal(campaignFromUrl(url).campaign_content, 'video_01');
  assert.equal(campaignFromUrl('https://example.com/?utm_campaign=alice%40example.com').campaign_name, undefined);
  assert.ok(!url.includes('private') && !url.includes('secret'));
});

test('an unavailable Analytics SDK cannot hold checkout indefinitely', async () => {
  const tracker = createTracker({ enabled: true, environment: 'live', measurementId: 'G-TEST123', requireConsent: false }, {
    location: { hostname: 'verlema.life', origin: 'https://verlema.life', pathname: '/EggO/', href: 'https://verlema.life/EggO/' },
    get: () => new Promise(() => {})
  });
  const started = Date.now();
  assert.equal(await tracker.checkoutContext(), null);
  assert.ok(Date.now() - started < 1800);
});
