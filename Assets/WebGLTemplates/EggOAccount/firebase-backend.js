(function (root) {
  "use strict";

  function createBackend(firebase, app, options = {}) {
    const auth = app.auth();
    const db = app.firestore();
    const timestamp = () => firebase.firestore.FieldValue.serverTimestamp();
    const collection = options.environment === "sandbox" ? "eggoSandboxUsers" : "eggoUsers";
    const profile = uid => db.collection(collection).doc(uid);
    const normalLevel = value => Number.isInteger(value) && value >= 0 && value <= 7 ? value : 0;
    const cycle = value => Number.isSafeInteger(value) && value >= 0 ? value : 0;
    const millis = value => value && typeof value.toMillis === "function" ? value.toMillis() : 0;

    async function updateProgress(uid, requestedLevel, expectedCycle) {
      return db.runTransaction(async function (transaction) {
        const ref = profile(uid);
        const snapshot = await transaction.get(ref);
        if (!snapshot.exists) {
          const completedLevel = Math.min(1, normalLevel(requestedLevel));
          transaction.set(ref, { schemaVersion: 1, completedLevel, cycle: 0, progressRevision: 0, createdAt: timestamp(), updatedAt: timestamp() });
          return completedLevel;
        }
        const current = normalLevel(snapshot.data().completedLevel);
        if (expectedCycle !== undefined && cycle(snapshot.data().cycle) !== expectedCycle) throw new Error("cycle-changed");
        const completedLevel = Math.max(current, normalLevel(requestedLevel));
        if (completedLevel !== current) transaction.update(ref, { completedLevel,
          cycle: cycle(snapshot.data().cycle), progressRevision: cycle(snapshot.data().progressRevision) + 1, updatedAt: timestamp() });
        return completedLevel;
      });
    }

    return {
      observeAuth: callback => auth.onAuthStateChanged(callback),
      currentUser: () => auth.currentUser,
      signIn: () => auth.signInWithPopup(new firebase.auth.GoogleAuthProvider()),
      signOut: () => auth.signOut(),
      ensureProfile: updateProgress,
      saveProgress: (uid, requestedLevel, expectedCycle = 0) => updateProgress(uid, requestedLevel, expectedCycle),
      resetProgress: (uid, expectedCycle) => db.runTransaction(async transaction => {
        const ref = profile(uid), snapshot = await transaction.get(ref);
        if (!snapshot.exists || normalLevel(snapshot.data().completedLevel) !== 7 || cycle(snapshot.data().cycle) !== expectedCycle)
          throw new Error("cycle-not-complete");
        const next = expectedCycle + 1;
        transaction.update(ref, { completedLevel: 0, cycle: next,
          progressRevision: cycle(snapshot.data().progressRevision) + 1, updatedAt: timestamp() });
        return next;
      }),
      beginSession: async function (uid, requestedLevel, expectedCycle = 0) {
        if (!Number.isInteger(requestedLevel) || requestedLevel < 3 || requestedLevel > 7) throw new Error("invalid-level");
        const user = profile(uid);
        return db.runTransaction(async transaction => {
          const snapshot = await transaction.get(user);
          if (!snapshot.exists || cycle(snapshot.data().cycle) !== expectedCycle) throw new Error("cycle-changed");
          // Transactions require an online read. Rules check the entitlement at
          // commit time, so an old cached grant cannot authorize a new start.
          await transaction.get(user.collection("entitlements").doc("current"));
          transaction.set(user.collection("levelStarts").doc(String(requestedLevel)), {
            level: requestedLevel, cycle: expectedCycle, startedAt: timestamp()
          });
          return true;
        });
      },
      watchProgress: (uid, next, error) => profile(uid).onSnapshot(snapshot => {
        if (!snapshot.exists) { error(new Error("Profile is missing")); return; }
        next(normalLevel(snapshot.data().completedLevel), { cycle: cycle(snapshot.data().cycle) });
      }, error),
      watchAccess: (uid, next, error) => profile(uid).collection("entitlements").doc("current")
        .onSnapshot(snapshot => {
          const data = snapshot.exists ? snapshot.data() : {};
          const levelExpiresAt = {};
          for (let level = 3; level <= 7; level++) {
            levelExpiresAt[String(level)] = millis((data.levelExpiresAt || {})[String(level)]);
          }
          next({ permanent: data.permanent === true,
            subscriptionExpiresAt: millis(data.subscriptionExpiresAt), levelExpiresAt });
        }, error)
    };
  }

  root.EggoFirebaseBackend = { createBackend };
})(typeof globalThis !== "undefined" ? globalThis : this);
