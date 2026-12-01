/* Account state is kept outside Unity so Auth and Firestore use the web SDK. */
(function (root, factory) {
  if (typeof module === "object" && module.exports) module.exports = factory();
  else root.EggoAccountStore = factory();
})(typeof globalThis !== "undefined" ? globalThis : this, function () {
  "use strict";

  function level(value) {
    return Number.isInteger(value) && value >= 0 && value <= 7 ? value : 0;
  }

  function createStore(backend, storage, clock) {
    const now = clock || Date.now;
    const listeners = new Set();
    const memory = new Map();
    let generation = 0;
    let subscriptions = [];
    let saveQueue = Promise.resolve();
    let authSubscription;
    const startedLevels = new Set();
    let guestCompletedLevel = 0;
    let state = { ready: false, uid: "", name: "", completedLevel: 0,
      access: {}, error: "", syncing: false, cycle: 0, resetting: false };

    function read(key) {
      if (memory.has(key)) return memory.get(key);
      try { return level(Number(storage.getItem(key))); } catch (_) { return 0; }
    }
    function write(key, value) {
      memory.set(key, value);
      try { storage.setItem(key, String(value)); } catch (_) { /* Storage may be disabled. */ }
    }
    function guestLevel() { return guestCompletedLevel; }
    function pendingKey(uid, cycle = state.cycle) { return "eggo.pending.completedLevel." + uid + (cycle ? ".cycle." + cycle : ""); }
    function emit() { for (const listener of listeners) listener(getState()); }
    function getState() { return { ...state, access: { ...state.access } }; }
    function active(epoch, uid) { return epoch === generation && uid === state.uid; }

    function hasAccess(requestedLevel) {
      if (!Number.isInteger(requestedLevel) || requestedLevel < 1 || requestedLevel > 7) return false;
      if (requestedLevel === 1) return true;
      if (!state.ready || !state.uid) return false;
      if (requestedLevel === 2) return true;
      const access = state.access;
      return access.permanent === true || Number(access.subscriptionExpiresAt) > now() ||
        Number((access.levelExpiresAt || {})[String(requestedLevel)]) > now();
    }

    // Capture the owner when scheduling. An outstanding save must never be
    // redirected to a newly signed-in account.
    function flushPending() {
      const uid = state.uid;
      const epoch = generation;
      const cycle = state.cycle, key = pendingKey(uid, cycle);
      if (!state.ready || !uid) return Promise.resolve(false);
      const target = read(key);
      if (!target) return Promise.resolve(true);
      state.syncing = true;
      emit();
      const operation = saveQueue.catch(() => {}).then(async function () {
        if (!active(epoch, uid) || state.cycle !== cycle) return false;
        try {
          const saved = level(await backend.saveProgress(uid, target, cycle));
          if (!active(epoch, uid) || state.cycle !== cycle) return false;
          if (read(key) <= saved) write(key, 0);
          state.completedLevel = Math.max(state.completedLevel, saved);
          state.error = "";
          return true;
        } catch (_) {
          if (active(epoch, uid) && state.cycle === cycle) state.error = "progress-save";
          return false;
        } finally {
          if (active(epoch, uid)) {
            state.syncing = read(pendingKey(uid)) > 0;
            emit();
          }
        }
      });
      saveQueue = operation;
      return operation;
    }

    async function switchUser(user) {
      const epoch = ++generation;
      startedLevels.clear();
      subscriptions.forEach(unsubscribe => unsubscribe());
      subscriptions = [];
      state = { ready: !user, uid: user ? user.uid : "", name: user ? user.displayName || "" : "",
        completedLevel: user ? 0 : guestLevel(), access: {}, error: "", syncing: false, cycle: 0, resetting: false };
      emit();
      if (!user) return;
      const uid = user.uid;
      try {
        // Import only guest level 1, never progress belonging to another account.
        const saved = level(await backend.ensureProfile(uid, guestLevel()));
        if (!active(epoch, uid)) return;
        state.completedLevel = Math.max(saved, read(pendingKey(uid)));
        let profileReady = false;
        let accessReady = false;
        let initiallyReady = false;
        function publish() {
          state.ready = profileReady && accessReady;
          emit();
          if (state.ready && !initiallyReady) {
            initiallyReady = true;
            void flushPending();
          }
        }
        function failed() {
          if (!active(epoch, uid)) return;
          state.ready = false;
          state.access = {};
          state.error = "account-load";
          emit();
        }
        subscriptions.push(backend.watchProgress(uid, function (completedLevel, details = {}) {
          if (!active(epoch, uid)) return;
          const nextCycle = Number.isSafeInteger(details.cycle) && details.cycle >= 0 ? details.cycle : 0;
          if (nextCycle !== state.cycle) startedLevels.clear();
          state.cycle = nextCycle;
          state.syncing = read(pendingKey(uid)) > 0;
          state.completedLevel = Math.max(level(completedLevel), read(pendingKey(uid)));
          profileReady = true;
          publish();
        }, failed));
        subscriptions.push(backend.watchAccess(uid, function (access) {
          if (!active(epoch, uid)) return;
          state.access = access || {};
          accessReady = true;
          publish();
        }, failed));
      } catch (_) {
        if (!active(epoch, uid)) return;
        state.error = "account-load";
        emit();
      }
    }

    return {
      start: function () {
        if (!authSubscription) authSubscription = backend.observeAuth(user => { void switchUser(user); });
      },
      subscribe: function (listener) {
        listeners.add(listener);
        listener(getState());
        return () => listeners.delete(listener);
      },
      getState,
      hasAccess,
      beginSession: async function (requestedLevel) {
        if (state.resetting || !hasAccess(requestedLevel)) return false;
        if (requestedLevel <= 2) return true;
        const uid = state.uid, epoch = generation, cycle = state.cycle;
        try {
          const allowed = await backend.beginSession(uid, requestedLevel, cycle);
          if (!active(epoch, uid) || state.cycle !== cycle || allowed !== true) return false;
          startedLevels.add(requestedLevel);
          state.error = ""; emit();
          return true;
        } catch (_) {
          if (active(epoch, uid) && state.cycle === cycle) { state.error = "session-start"; emit(); }
          return false;
        }
      },
      saveProgress: function (completedLevel) {
        if (state.resetting) return Promise.resolve(false);
        const value = level(completedLevel);
        if (!value) return Promise.resolve(false);
        if (!state.uid) {
          state.completedLevel = Math.max(guestLevel(), Math.min(value, 1));
          guestCompletedLevel = state.completedLevel;
          emit();
          return Promise.resolve(true);
        }
        if (!state.ready) return Promise.resolve(false);
        // An acknowledged start remains eligible for completion after expiry.
        // This does not grant another start: beginSession always checks access.
        if (value > state.completedLevel && !hasAccess(value) && !startedLevels.has(value)) return Promise.resolve(false);
        state.completedLevel = Math.max(state.completedLevel, value);
        write(pendingKey(state.uid), Math.max(read(pendingKey(state.uid)), value));
        emit();
        return flushPending();
      },
      resetProgress: async function () {
        if (!state.ready || !state.uid || state.completedLevel !== 7 || state.resetting) return false;
        const uid = state.uid, epoch = generation, cycle = state.cycle;
        state.resetting = true; emit();
        try {
          await saveQueue.catch(() => {});
          if (!active(epoch, uid) || state.cycle !== cycle) return false;
          const next = await backend.resetProgress(uid, cycle);
          if (!active(epoch, uid) || next !== cycle + 1 || (state.cycle !== cycle && state.cycle !== next)) return false;
          write(pendingKey(uid, cycle), 0);
          state.cycle = next; state.completedLevel = 0; state.syncing = false; state.error = "";
          guestCompletedLevel = 0; startedLevels.clear(); emit();
          return true;
        } catch (_) {
          if (active(epoch, uid) && state.cycle === cycle) state.error = "progress-reset";
          return false;
        } finally {
          if (active(epoch, uid)) { state.resetting = false; emit(); }
        }
      },
      retry: function () {
        if (!state.ready) return switchUser(backend.currentUser());
        return flushPending();
      },
      signIn: () => backend.signIn(),
      signOut: () => backend.signOut(),
      dispose: function () {
        generation++;
        startedLevels.clear();
        if (authSubscription) authSubscription();
        subscriptions.forEach(unsubscribe => unsubscribe());
        listeners.clear();
      }
    };
  }

  return { createStore };
});
