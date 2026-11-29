const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

test('real progress is monotonic, bounded, and reaches 100 only when Unity is ready', () => {
  const properties = {};
  const overlay = { clientWidth: 280, clientHeight: 507, hidden: false,
    style: { setProperty: (key, value) => properties[key] = value },
    classList: { add: name => overlay.className = name } };
  const percent = { setAttribute(key, value) { this[key] = value; } };
  const timers = [];
  const window = { addEventListener() {}, removeEventListener() {}, setTimeout: callback => timers.push(callback) };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../Assets/WebGLTemplates/EggOAccount/loading.js'), 'utf8'), {
    window, document: { getElementById: id => id === 'unity-loading' ? overlay : percent }
  });
  assert.equal(percent.textContent, '0%');
  window.EggoLoading.progress(.5);
  assert.equal(percent.textContent, '50%');
  window.EggoLoading.progress(.1);
  window.EggoLoading.progress(NaN);
  assert.equal(percent.textContent, '50%');
  window.EggoLoading.progress(5);
  assert.equal(percent.textContent, '99%');
  assert.equal(overlay.hidden, false);
  window.EggoLoading.complete();
  assert.equal(percent.textContent, '100%');
  assert.equal(properties['--egg-growth'], '1');
  window.EggoLoading.progress(0);
  window.EggoLoading.complete();
  assert.equal(timers.length, 1);
  timers.shift()();
  assert.equal(overlay.className, 'is-ready');
  timers.shift()();
  assert.equal(overlay.hidden, true);
});
