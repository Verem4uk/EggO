# EggO accounts and sandbox purchases

Google sign-in and highest completed level use Firestore. `Server/` implements
authenticated sandbox Checkout, signed webhooks, purchase/access records,
subscription renewal/cancellation/refunds and the billing portal on OVH.
Merged Firestore rules and the sandbox backend are deployed. The existing public
Unity build has not been replaced. Use `/EggO/api/sandbox.html` for server testing;
final in-game payment presentation and a new build remain separate work.

## Agreed product rules

- Level 1: guest access. Level 2: signed-in users, free.
- PLN 10: access to one selected level for **24 hours from confirmed payment**,
  including unlimited restarts. No card-sequence persistence.
- PLN 50/month: subscription to all seven levels.
- PLN 500: permanent access to all seven levels.
- Completion history survives expiry of paid access.
- Existing completion requirements and closing/reflection routes are unchanged.

Only the highest completed level is stored, matching the existing sequential map.
It is not a count of play sessions or an independent set of completed levels.

## Source and deployment boundary

`Assets/WebGLTemplates/EggOAccount` is the versioned WebGL template selected in
ProjectSettings. Unity copies its JS/CSS/config into the build output. The
previous PHP/HTML files in ignored `Build/` are **not** edited or deleted.
The new bridge does not trust `EGGO_TOKEN`, `EGGO_LEVEL` or `EGGO_TRIAL`.

Before publishing, build into a new directory and test it separately. Deploy the
complete new output, not just `index.html`. The Apache `DirectoryIndex` for that
directory must serve `index.html`, not legacy `access.php`; existing token links
and customers need an explicit migration decision before removing the old site.
Do not put `tokens.json`, service-account keys or Stripe secrets in public output.

The old hosting configuration uses COOP `same-origin` and COEP `require-corp`.
This non-threaded Unity project does not require cross-origin isolation. For the
new build, check Google popup behavior with COOP `same-origin-allow-popups` and
COEP `unsafe-none`. Do not change unrelated server settings. Also check Brotli
Content-Encoding, MIME types and cross-origin Addressables on the actual host.

## Firebase Console setup to review together

The public configuration reuses project `eggo-dfbed` from the existing pages.
No admin credential is required in the Unity player or browser.

1. Authentication → Sign-in method: Google enabled, support email configured.
2. Authentication → Settings → Authorized domains: the actual production and
   staging hostnames. Add localhost explicitly if testing locally requires it.
3. Firestore: confirm the existing database and its current production rules.
4. Merge the **eggoUsers namespace** from `firestore.rules` into current rules.
   Do NOT replace the whole production ruleset: Coffee already writes `reviews`
   and its current permissions have not been inspected. A broad existing
   wildcard allow would also undermine the new rules, since allows are additive.
5. Test rules in the emulator before deployment: owner can read own profile and
   advance free progress; foreign users and guests cannot read it; progress
   cannot regress or exceed 7; clients cannot write purchases or entitlements;
   paid progress requires a valid server-managed entitlement.

The existing pinned Firebase 9.23 compat SDK family is retained to avoid a
separate SDK migration during this step. SDK upgrades can be evaluated later.

## Data model

`eggoUsers/{firebaseUid}`:

```text
schemaVersion: 1
completedLevel: integer 0..7
createdAt: server timestamp
updatedAt: server timestamp
```

Auth stores the Google identity; the profile does not duplicate email/name.
Guest completion is kept only in the running page's memory; reloading without
signing in starts again at level 0. Unity PlayerPrefs is used only for language,
never for completed levels. Firestore owns signed-in progress.
Profile creation imports only guest completion of level 1 from the current page. Progress from old
token-based access is not silently imported into another account.

`eggoUsers/{firebaseUid}/purchases/{orderId}` (future payment backend):

```text
kind: level_24h | subscription | permanent
level: 3..7 (level_24h only)
status: paid | refunded | ...
amountMinor: integer (e.g. 1000 groszy for the level pass)
currency: pln
stripeCheckoutSessionId / stripePaymentIntentId / stripeSubscriptionId
paidAt / expiresAt: timestamps where applicable
```

`eggoUsers/{firebaseUid}/entitlements/current` (future payment backend):

```text
permanent: boolean
subscriptionExpiresAt: Firestore timestamp, or omitted
levelExpiresAt: map of level strings to Firestore timestamps
  "3": timestamp
  "4": timestamp
```

The player can read its access and purchase records but cannot write them.
Sandbox fulfillment is implemented in `Server/`, using `eggoSandboxUsers` and
server-only event receipts. The live namespace above remains a release step.
Entitlements are UI gating, not DRM: publicly shipped Unity content cannot be
made confidential by disabling a button. Any future paid server endpoint must
validate identity and access server-side as well.

## Stripe sandbox catalogue

`stripe-products.sandbox.json` records the sandbox product IDs supplied by the
owner, together with the agreed PLN prices and durations. It contains no secret
keys and is used by the new server Checkout implementation. The IDs have not been queried against
Stripe; their existence, environment and price settings still need validation.

The future payment backend must retrieve each product's `default_price`, verify
the product/price are active and `livemode == false`, check currency, amount and
one-time/monthly billing against this catalogue, and use the validated Price ID
to create Checkout. Never silently pick another price or accept an arbitrary
price/amount from the browser. The selected level is separate from the product:
one shared level-pass product covers levels 3–7, bound to the requested level
and authenticated user by the backend. Do not use this sandbox catalogue in live
checkout. Test fulfillment must not grant production paid access.

## Payment backend decision: existing OVH hosting, no Blaze

The owner has chosen to keep Firebase on Spark. Do not introduce Cloud
Functions, a Blaze upgrade or another paid hosting service for payments.
The payment backend is PHP on the existing OVH hosting account. The owner has
confirmed PHP 8.5 / Stable64 and checked that the site still opens. Deployment
directories are `payment-services/eggo` (private) and `www/EggO/api` (public).

The PHP backend verifies Firebase identity for Checkout requests, validates
the server-side product catalogue, and receive signature-verified Stripe
webhooks. It writes purchases/access through the Firestore REST API using
a server-only Google service account with appropriate IAM permissions. Private
credentials must live outside every site's public document root. Client
Firestore rules must continue to deny purchase/entitlement writes.

`Server/` includes locked Stripe/JWT dependencies. Sandbox fulfillment writes only
`eggoSandboxUsers/{uid}/purchases` and `entitlements/current`; event receipts live
in server-only `eggoSandboxEvents`. The test page selects this namespace explicitly.
Live `eggoUsers` access is not granted by sandbox payments. Preserve legacy token
records until their owners are explicitly mapped to Firebase UIDs. See the server
README for verification scripts, deployment and remaining live-launch work.

## Progress synchronization

Analytics events, consent, campaign links and verified server purchase reporting
are documented in [the analytics guide](../Analytics/README.md). The existing
Firebase Analytics project is reused; no new analytics account or Blaze plan is required.

- Unity reports only already completed levels, using existing completion rules.
- Firestore transaction takes max(remote, reported), so another device cannot
  lower progress. A failed save keeps a per-user local pending value and a visible
  sync warning; Retry, reconnect and the next sign-in retry it.
- Pending work captures the UID; a late response cannot credit a different user.
- Switching accounts closes an active game, preventing cross-account completion.
- Guest progress is scoped separately; no paid progress is imported as guest data.
- A save not yet synced may be lost if browser storage is cleared. This is not
  an offline-first synchronization guarantee. Paid sessions record an authorized-start receipt before Unity begins play,
  so their completion can sync after entitlement expiry.

## Local checks

```powershell
node --test Tests/FirebaseAccount/*.test.cjs
dotnet run --project Tests/SessionRules/SessionRules.csproj
```

These checks do not replace live Auth, deployed Firestore rules, or browser QA.
Player-only C# compilation can also be checked in batch Unity with
`-executeMethod FirebaseAccountCompileCheck.Run` (without `-quit`). It compiles
WebGL scripts into `Library/FirebaseAccountCompile` and exits with a status code;
it does not build or publish a complete WebGL player.
Before calling the step complete on the website, test a fresh Google sign-in,
level 1 guest completion → registration, level 2 completion → reload, a second
device, switching two accounts, rejected/closed popup, blocked storage and a
temporary network failure. Test EN/PL/RU and mobile Safari/Chrome.

## Authorized paid starts and expiry

The client waits for beginSession to commit levelStarts/{level} before creating
the Unity session. Firestore rules require owner identity, the exact level ID,
server startedAt timestamp and currently active access. A receipt permits saving
completion later, including after expiry, but cannot authorize replay or another
level. New starts always require a new transaction and valid access. The store
keeps start acknowledgement scoped to the current identity; late callbacks are
matched by UID and request ID in Unity. Free levels keep their existing flow.

Server/tools/test-paid-start.php exercises real Auth/Firestore on a temporary
fixture identity and cleans its documents/account afterward. It uses no Stripe
transactions. On 2026-11-29, all 29 checks passed against the published rules,
covering both namespaces, expiry completion, rejected new starts, forged start
timestamps, next-level denials and cross-account reads.

## Upcoming sandbox WebGL build

The owner runs the player build in Unity. The selected target is WebGL with the
EggOAccount template and MainScene. build-config.js loads before account/payment/
analytics initialization and explicitly enables sandbox purchases and sandbox
analytics. The sandbox reads eggoSandboxUsers; debug events stay out of real
Analytics reports. Google sign-in and progress remain usable without analytics
consent. Live payment activation is a separate release.

Addressables is explicitly set to BuildWithPlayer, so the normal player build
also builds its content. Publish the generated ServerData/WebGL catalog/bundles
to /EggO/Assets/WebGL along with the full player output. This content is separate
from the PHP package under Server/dist.

Tools → EggO → Check sandbox build validates configuration without building.
The same checks run automatically before WebGL builds. After a successful build,
the postprocessor copies the project-scoped Apache configuration into the output
root and Build/.htaccess, including Brotli/gzip MIME/encoding and popup-compatible
headers for the non-threaded player. Upload these generated hidden files too.
No publishing happens automatically. Actual HTTP headers and Google sign-in are
verified on OVH after deployment; local checks do not establish hosted behavior.

## Session completion navigation

SessionView routes exhausted questions, the finish button and empty finish routes
to Controller.ReturnToRoadMap. The legacy GoToCoffeeScreen callback redirects
to the map too, so old serialized callbacks cannot expose the donation screen.
Completion/save conditions remain in Session and SessionCoordinator. Registration
and purchases are requested only when attempting to start a level. This C# change
requires rebuilding the WebGL player. SessionExitFlowAudit.Run exercises actual
level 1 and level 3 completion through Next, Finish and the legacy callback.

## Floating controls removed

The player no longer renders a floating account button or Statistics button/panel.
The existing EggO0 character on the level map opens EggoAccount.open() through
Controller.OpenAccount and the WebGL bridge, without a separate text button.
The registration dialog uses the same character and explains this entry point in
English, Polish and Russian. `Assets/Graphics/EggOCharacter/EggO0.png` is its only
source image. The WebGL post-build step and server packager export it as
`coffee-assets/account-character.png`; the WebGL template contains no duplicate PNG.
The native character button requires a new player build. Level-gated
Google registration remains functional and can reopen after closing. The standalone
server sandbox diagnostic page retains its account button for testing. Statistics
are default-on in the public preset, with prior explicit opt-outs respected; the
payment and analytics environments remain sandbox. Existing player HTML/CSS/JS
under Build/EggOWeb were updated locally too; no upload was performed.

Purchase and checkout-result dialogs leave their image `src` unset at ordinary
game startup. Payment artwork is assigned when the paywall opens; cancellation
artwork is assigned when feedback opens. Language/account updates do not trigger
these downloads. Success animation frames and sound remain deferred until verified
payment success, so hidden purchase dialogs do not compete with Unity loading.

The WebGL page preloads the player loader/framework as scripts and data/WASM as
anonymous fetches from its head. Unity reuses these responses after the existing
ordered web SDK initialization; account and entitlement gates are unchanged.
`game_loaded.elapsed_ms` includes the whole navigation, including early downloads.

## Completed cycles and reset

A profile has a nonnegative `cycle` (legacy profiles default to 0) and
`progressRevision`. A reset is a Firestore transaction permitted only at
completedLevel 7; it writes completedLevel 0, increments cycle/revision, and leaves
purchases and entitlements untouched. Every progress update increments its revision;
old clients without the revision protocol cannot restore old progress. Session
receipts and pending local save queues are scoped to the cycle. In-flight sessions
are abandoned if a newer cycle arrives from another device.

The native restart arrow is shown only at completedLevel 7. The map reserves space
below its seventh level for the arrow. The completion dialog is requested from the
map transition's completion callback, before input is enabled. Its exposure marker
is per account/cycle/tab in sessionStorage; Later keeps every completed level open.
The reset confirmation remains available from the arrow. All three game languages
are supported. Language is explicitly restored from `eggo.language` in browser
localStorage. Reset never changes that preference.

Publish the entire updated firestore.rules together with the new WebGL deployment.
The previous monotonic rules reject reset/revision fields; older clients cannot
save with the new rules. No Firebase Blaze plan or server purchase change is needed.
After publication, Server/tools/test-cycle-reset.php tests both namespaces with
isolated temporary Auth/Firestore fixtures and cleans them up.
