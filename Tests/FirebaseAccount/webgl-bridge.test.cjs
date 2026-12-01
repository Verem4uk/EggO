const { test } = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const path = require("node:path");

function setup(window, module = {}) {
  const functions = {};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, "../../Assets/Plugins/WebGL/WebGLBridge.jslib"), "utf8"), {
    window, Module: module, console, UTF8ToString: value => value, LibraryManager: { library: functions },
    mergeInto: (target, source) => Object.assign(target, source)
  });
  return functions;
}

test("missing account bridge never trusts legacy PHP token parameters", () => {
  const bridge = setup({ EGGO_LEVEL: 7, EGGO_TRIAL: false, EGGO_TOKEN: "legacy" });
  assert.equal(bridge.GetEggoLevel(), 0);
  assert.equal(bridge.IsEggoSignedIn(), 0);
  assert.equal(bridge.CanPlayEggoLevel(1), 1);
  assert.equal(bridge.CanPlayEggoLevel(2), 0);
  assert.equal(bridge.CanPlayEggoLevel(7), 0);
});

test("pointer feedback is scoped to the Unity canvas and can reset after leaving a button", () => {
  const canvas = { style: { cursor: 'default' } };
  const bridge = setup({}, { canvas });
  bridge.SetEggoPointerCursor(1);
  assert.equal(canvas.style.cursor, 'pointer');
  bridge.SetEggoPointerCursor(0);
  assert.equal(canvas.style.cursor, 'default');
  assert.doesNotThrow(() => setup({}).SetEggoPointerCursor(0));
});

test("Unity bridge forwards progress and account events without credentials", () => {
  const calls = [];
  const bridge = setup({ EggoAccount: {
    getState: () => ({ uid: "alice", ready: true, completedLevel: 2 }),
    hasAccess: level => level <= 2,
    beginSession: (level, requestId) => calls.push(["start", level, requestId]),
    registerUnity: name => calls.push(["receiver", name]),
    requestRegistration: () => calls.push(["registration"]),
    open: () => calls.push(["account"]),
    saveProgress: level => calls.push(["save", level]),
    setLanguage: index => calls.push(["language", index])
  } });
  assert.equal(bridge.GetEggoLevel(), 2);
  assert.equal(bridge.IsEggoAccountReady(), 1);
  assert.equal(bridge.IsEggoSignedIn(), 1);
  assert.equal(bridge.CanPlayEggoLevel(3), 0);
  bridge.RegisterEggoAccountReceiver("Controller");
  bridge.SaveEggoLevel(2);
  bridge.RequestEggoRegistration();
  bridge.SetEggoAccountLanguage(2);
  bridge.BeginEggoLevel(3, 17);
  bridge.OpenEggoAccount();
  assert.deepEqual(calls, [["receiver", "Controller"], ["save", 2], ["registration"], ["language", 2], ["start", 3, 17], ["account"]]);
});

test("cycle dialogs and saved language are exposed through the native bridge", () => {
  const calls = [];
  const bridge = setup({ EggoAccount: { getLanguage: () => 'pl' },
    EggoCycle: { showCelebration: () => { calls.push('celebrate'); return true; }, showReset: () => calls.push('reset') } });
  assert.equal(bridge.GetEggoLanguage(), 1);
  assert.equal(bridge.ShowEggoCycleCelebration(), 1);
  bridge.ShowEggoCycleReset();
  assert.deepEqual(calls, ['celebrate', 'reset']);
  assert.equal(setup({}).ShowEggoCycleCelebration(), 0);
});
