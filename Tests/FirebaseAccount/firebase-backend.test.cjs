const { test } = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const path = require("node:path");

function setup(initial, options = {}) {
  const writes = [];
  const permitWrites = [];
  const grantsRef = {};
  const permits = new Map();
  let record = initial;
  let progressCallback, accessCallback;
  const ref = {
    onSnapshot(next) { progressCallback = next; return () => {}; },
    collection(name) {
      if (name === "levelStarts") return { doc(id) {
        if (!permits.has(id)) permits.set(id, { id }); return permits.get(id);
      } };
      assert.equal(name, "entitlements");
      return { doc(name) {
        assert.equal(name, "current");
        return Object.assign(grantsRef, { onSnapshot(next) { accessCallback = next; return () => {}; } });
      } };
    }
  };
  const db = {
    collection(name) { assert.equal(name, options.environment === "sandbox" ? "eggoSandboxUsers" : "eggoUsers"); return { doc: uid => { assert.equal(uid, "alice"); return ref; } }; },
    runTransaction: async callback => callback({
      get: async target => { if (target === grantsRef && options.offline) throw new Error("offline"); return { exists: !!record, data: () => record }; },
      set(target, value) {
        if (target !== ref) { permitWrites.push({ id: target.id, ...value }); return; }
        record = value; writes.push(value);
      },
      update(target, value) { assert.equal(target, ref); record = { ...record, ...value }; writes.push(value); }
    })
  };
  const context = { firebase: {}, console };
  vm.createContext(context);
  vm.runInContext(fs.readFileSync(path.join(__dirname, "../../Assets/WebGLTemplates/EggOAccount/firebase-backend.js"), "utf8"), context);
  const firebase = { firestore: { FieldValue: { serverTimestamp: () => "SERVER_TIME" } } };
  const backend = context.EggoFirebaseBackend.createBackend(firebase, { auth: () => ({}), firestore: () => db }, options);
  return { backend, writes, permitWrites, getRecord: () => record,
    sendAccess: data => accessCallback({ exists: !!data, data: () => data }),
    sendProgress: data => progressCallback({ exists: !!data, data: () => data }) };
}

test("paid start waits for an online transaction and writes a level-scoped server timestamp receipt", async () => {
  for (const environment of ["sandbox", "live"]) {
    const app = setup({ completedLevel: 2 }, { environment });
    assert.equal(await app.backend.beginSession("alice", 3), true);
    assert.equal(app.writes.length, 0, "Starting must not advance progress");
    assert.equal(JSON.stringify(app.permitWrites), JSON.stringify([{ id: "3", level: 3, cycle: 0, startedAt: "SERVER_TIME" }]));
    await assert.rejects(() => app.backend.beginSession("alice", 4.5));
    await assert.rejects(() => app.backend.beginSession("alice", 2));
  }
  const offline = setup({ completedLevel: 2 }, { offline: true });
  await assert.rejects(() => offline.backend.beginSession("alice", 3));
  assert.equal(offline.permitWrites.length, 0);
});

test("sandbox reads and progress writes are isolated from live profiles", async () => {
  const app = setup(undefined, { environment: "sandbox" });
  assert.equal(await app.backend.ensureProfile("alice", 7), 1);
  let access;
  app.backend.watchAccess("alice", value => { access = value; }, assert.fail);
  app.sendAccess(null);
  assert.equal(access.permanent, false);
});

test("new profile cannot import paid progress and uses server timestamps", async () => {
  const app = setup();
  assert.equal(await app.backend.ensureProfile("alice", 7), 1);
  assert.equal(app.getRecord().completedLevel, 1);
  assert.equal(app.getRecord().schemaVersion, 1);
  assert.equal(app.getRecord().createdAt, "SERVER_TIME");
  assert.equal(app.getRecord().updatedAt, "SERVER_TIME");
});

test("transaction retains greater remote progress and avoids unnecessary writes", async () => {
  const app = setup({ completedLevel: 6 });
  assert.equal(await app.backend.saveProgress("alice", 2), 6);
  assert.equal(app.writes.length, 0);
  assert.equal(await app.backend.saveProgress("alice", 7), 7);
  assert.deepEqual(Object.keys(app.writes[0]).sort(), ["completedLevel", "cycle", "progressRevision", "updatedAt"]);
});

test("reset requires a completed cycle, writes only progress, and rejects old-cycle saves and receipts", async () => {
  const app = setup({ completedLevel: 7, cycle: 2, progressRevision: 12, createdAt: 'original' });
  assert.equal(await app.backend.resetProgress('alice', 2), 3);
  assert.equal(app.getRecord().completedLevel, 0);
  assert.equal(app.getRecord().cycle, 3);
  assert.equal(app.getRecord().progressRevision, 13);
  assert.equal(app.getRecord().createdAt, 'original');
  assert.deepEqual(Object.keys(app.writes[0]).sort(), ['completedLevel', 'cycle', 'progressRevision', 'updatedAt']);
  assert.equal(app.permitWrites.length, 0);
  await assert.rejects(() => app.backend.saveProgress('alice', 7, 2), /cycle-changed/);
  await assert.rejects(() => app.backend.beginSession('alice', 7, 2), /cycle-changed/);
  await assert.rejects(() => app.backend.resetProgress('alice', 3), /cycle-not-complete/);
  assert.equal(await app.backend.saveProgress('alice', 1, 3), 1);
  assert.equal(app.getRecord().progressRevision, 14);
  for (const value of [undefined, { completedLevel: 6 }, { completedLevel: 7, cycle: 1 }])
    await assert.rejects(() => setup(value).backend.resetProgress('alice', 0));
});

test("access reader accepts Firestore timestamps and missing access grants nothing", () => {
  const app = setup();
  let access;
  app.backend.watchAccess("alice", data => { access = data; }, assert.fail);
  app.sendAccess(null);
  assert.equal(access.permanent, false);
  assert.equal(access.subscriptionExpiresAt, 0);
  app.sendAccess({ permanent: true, subscriptionExpiresAt: { toMillis: () => 5000 },
    levelExpiresAt: { "3": { toMillis: () => 2000 }, "4": "not a timestamp" } });
  assert.equal(access.subscriptionExpiresAt, 5000);
  assert.equal(access.levelExpiresAt["3"], 2000);
  assert.equal(access.levelExpiresAt["4"], 0);
});

test("a missing profile reports a load error instead of showing false saved progress", () => {
  const app = setup();
  let error;
  app.backend.watchProgress("alice", assert.fail, failure => { error = failure; });
  app.sendProgress(null);
  assert.equal(error.message, "Profile is missing");
});
