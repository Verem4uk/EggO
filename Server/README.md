# EggO payment backend — OVH, PHP 8.5, Stripe sandbox

Authenticated Checkout, signed Stripe webhooks and Firestore purchase/access
records run on the existing OVH PHP 8.5 / Stable64 hosting. No Firebase Cloud
Functions, Blaze plan or extra paid hosting is used. Server OAuth uses the private
Firebase service-account JSON; this credential must never enter www or Git.

The production WebGL preset uses **live** payments and analytics. Backend mode
is explicit in the private `config.php`; credentials, catalogue, Stripe object
`livemode`, local storage and Firestore paths must agree. Sandbox remains available
with separate test keys/configuration. Creating or returning from Checkout does
not record a purchase and does not grant game access.

Live activation: `Deployment/Payments/Activate-Live.ps1` uploads source, verifies
non-secret files by SHA256, installs private runtime configuration, then switches
only `payments.js` and `build-config.js`. Keys are staged in ignored
`Server/private/config.live.php` / `Server/private/var/deploy/live`, never Git or www.
The same non-secret release files must stay synchronized in VerLemaWeb so future
GitHub deploys retain the production mode. No Unity rebuild is required for this switch.
The old `/EggO/api/sandbox.html` diagnostic page is not the production entry point.

## What is implemented

- POST endpoint with an origin allowlist, Firebase bearer ID-token verification
  (RS256, Google's fixed X509 keys, issuer, project, subject, expiry and times).
- Server-validated catalogue using separate live and sandbox Product IDs.
  It resolves `default_price` and verifies active state, test mode, PLN amount,
  one-time vs monthly/yearly, quantity and billing scheme. A mismatch fails closed.
- 10 PLN for level 3–7 / 24 hours; 50 PLN/month; 500 PLN/year. The old permanent
  offer is no longer sold; historical permanent grants remain readable.
- 50% welcome discount on one first purchase whose Checkout is opened within
  seven days of Firebase Auth registration: 5 / 25 / 250 PLN. Registration is
  looked up server-side with the service account (`firebaseauth.users.get`);
  the private cache stores only its immutable creation timestamp. Successful
  paid EggO Checkout sessions consume eligibility, even if later refunded.
  Abandoned or expired sessions do not consume it. A coupon with `duration=once`
  discounts only the first subscription invoice; renewals use full prices.
- The purchase dialog has RU/EN/PL copy, discounted and original prices, and a
  countdown using server time. Its expected price is only a comparison guard:
  server eligibility and catalogue remain authoritative. If the offer changes,
  Checkout is rejected and prices are refreshed before another purchase attempt.
  Already opened Stripe sessions retain their reserved price until expiry.
  No promotion codes or email reminders are enabled.
- Reused Stripe customer per Firebase UID; metadata on Checkout and the future
  PaymentIntent/Subscription carries UID, project, environment, offer and level.

Welcome-offer validation: `Tests/Payments/welcome.php`,
`Tests/Payments/welcome-fulfillment.php`, and the WebGL payment UI tests.
Opt-in network checks use `Server/tools/test-welcome-registration.php`,
`Server/tools/test-welcome-checkout.php`, and
`Server/tools/test-stripe-subscription.php annual welcome` (or `subscription welcome`).
These create only temporary Auth/sandbox fixtures; subscription tests refund the
test charge and cancel renewal. They do not deploy the local changes to OVH.
- File locks, request limits and idempotent retries. Exact pending parameters
  are persisted before Stripe is called, including expiry, to handle lost replies.
- Private pending records and certificate cache. These are not paid purchases.
- Signed webhooks with five-minute signature tolerance; independently verified
  current Stripe objects and locally bound orders prevent stale deliveries or
  metadata-only payment claims. Events for other apps/projects are ignored.
- Atomic Firestore purchase/access/event writes with optimistic concurrency and
  durable duplicate protection. One refunded grant cannot revoke another valid
  grant. Clients can read only their own records and cannot write purchases.
- Subscription access comes from paid invoices and their periods, not merely
  subscription status. Successful renewals extend access; failed ones grant no
  extra time. Canceling renewal preserves the paid period; immediate cancellation
  caps it at Stripe's ended_at. Full refunds/open disputes remove affected grants;
  partial refunds retain access. No additional grace period is configured.
- Authenticated Stripe billing portal, duplicate-subscription and already-owned
  access guards. An existing open checkout blocks a different new purchase until
  completed/expired; this small initial flow needs a resume/switch UI before launch.
- Test return page makes no payment-success claim and sends no purchase analytics
  event. Only verified server events write paid access.

Live Firestore uses `eggoUsers/{uid}/purchases/{hash}` and
`eggoUsers/{uid}/entitlements/current`, with server-only `eggoEvents` receipts.
Sandbox uses `eggoSandboxUsers` and `eggoSandboxEvents`, and never grants live
access. Test progress/purchases are not migrated to production. Operator permanent
access is independent of purchases and survives refunds and progress resets.

Read-only live account/catalogue check: `Server/tools/check-live-readiness.php`.
`Server/tools/prepare-live-payments.php` provisions the live coupon/webhook and
stages secrets; it creates no charge. `Server/tools/check-hosted-live.php` uses a
temporary Auth/customer and an unpaid 5 PLN Checkout, then expires it and removes
the customer/Auth. It never submits card details or sends a purchase analytics event.

The local files `Firebase/firestore.current.rules` and `Firebase/firestore.rules`
record the owner-provided baseline and the merged/published rules. Reviews retain
their previous create/read permissions. Rules deployment checks for unexpected
changes first and records the previous release for rollback.

The installed libraries are locked by Composer. Google's verification guidance:
https://firebase.google.com/docs/auth/admin/verify-id-tokens
Stripe Checkout: https://docs.stripe.com/api/checkout/sessions/create

## Hosting layout

The owner confirmed the FTP root contains `www`, including `EggO` and
`HealthPlusPlus`. Only EggO is configured here; Health++ remains separate.
The absolute home directory below is illustrative:

```text
/home/FTP_USER/
  payment-services/               PRIVATE, outside all hosted sites
    eggo/
      bootstrap.php
      config.php                  create from config.example.php on the server
      firebase-service-account.json   PRIVATE, mode 600
      stripe-products.sandbox.json
      src/
      vendor/
      var/sandbox/                created by PHP; must be writable
  www/
    EggO/
      api/
        checkout.php
        checkout-return.html
        .htaccess
```

The public endpoint's default loader expects `www/EggO/api` and the private
`payment-services/eggo` private directory shown above. If the root or capitalization differs,
adjust the loader/URLs before uploading. `EGGO_PAYMENT_ROOT` can point to another
private root where environment variables are available. The endpoint refuses
to load its private directory from inside the current site's document root.
Check all multisite roots too. `.htaccess` is defense in depth, not a substitute
for keeping configuration and libraries outside public directories.

1. Confirm FTP layout and PHP extensions cURL, mbstring and OpenSSL. Do not
   overwrite the existing hosting root `.htaccess` or `.ovhconfig`.
2. Upload `payment-services/eggo` privately and `public-api` contents into `www/EggO/api`.
3. Copy private `config.example.php` to private `config.php`. Set the **sandbox**
   secret key belonging to the same sandbox as the supplied products. Do this
   directly on the hosting, never in chat or source control.
4. Confirm allowed origins, project ID and fixed return URLs. Set
   `checkoutEnabled` to true only when ready for the supervised test.
5. Use a real Firebase-signed-in sandbox tester to call the endpoint. No test
   authentication bypass is provided. Requests require an Origin header and
   `Authorization: Bearer <Firebase ID token>`.

Request body (a fresh `crypto.randomUUID()` is suitable for `requestId`):

```json
{"offer":"level_24h","level":3,"requestId":"12345678-1234-4321-9234-123456789abc","locale":"ru"}
```

For subscription/permanent, use `offer: "subscription"` / `"permanent"` and
omit `level`. Successful JSON contains `checkoutUrl`, `checkoutSessionId` and
`environment: "sandbox"`. Reuse requestId when retrying the same attempted
purchase. Use a new one for another attempt after expiry/completion.

PHP warnings and exception details are not returned to the browser. Generic
failures return a reference and log only that reference plus exception class;
credentials, bearer tokens and Stripe response bodies are not logged.

## Local checks and package

No PHP or Composer installation was present on the development machine. A
portable local copy can be prepared with `Server/tools/prepare-dev.ps1`. It
downloads PHP 8.5 and Composer from official hosts, verifies their published
SHA256 hashes, and changes no global system configuration. Tools, vendor,
runtime files, real configuration and packages are excluded from Git.

```powershell
& ./Server/.tools/php/php.exe ./Server/.tools/composer.phar install --working-dir=Server/private --no-interaction --no-plugins --no-scripts
& ./Server/.tools/php/php.exe Tests/Payments/run.php
& ./Server/tools/package.ps1
```

The package includes locked libraries but only the empty config example, not
keys or runtime records. Unit tests use real RSA signing/JWT verification and
a fake Stripe gateway. They do not prove the actual Stripe catalogue, OVH
outbound connectivity, Apache headers, Google popup or webhook fulfillment.

## SFTP connection from this chat

`Deployment/Payments/Deploy-Payments.ps1` provides local `Plan`, read-only
`Check` and initial sandbox `Upload` modes. Its password-free local configuration reuses the already configured
OVH host and pinned SSH fingerprint from Health++ deployment. The password is
read at runtime from the matching saved FileZilla profile or process environment;
it is never copied to the repository, command-line arguments or transport logs.
Health++ scripts, configuration and remote files are not modified.

```powershell
& ./Deployment/Payments/Deploy-Payments.ps1 -Mode Plan
& ./Deployment/Payments/Deploy-Payments.ps1 -Mode Check
& ./Deployment/Payments/Deploy-Payments.ps1 -Mode Upload
& ./Deployment/Payments/Check-HostedPayments.ps1
```

Check downloads only the public homepage through SFTP and HTTPS, compares its
hash and lists the EggO directory. This verifies the intended account without
uploading or changing anything. Plan maps private/public package files to their
separate destinations and rejects secrets, links and path escapes. Upload and
activation are separate work. Upload is limited to the two EggO target roots;
it refuses an existing unmarked/different deployment, supports retrying the same
payload, preserves any existing private config, and verifies every uploaded file
by downloading it and comparing SHA256. On initial setup it creates a private
disabled config from the empty example. It changes no hosting-root settings,
existing WebGL build or Health++ files. This is an initial sandbox deployment,
not a general-purpose atomic updater for an active production payment system.

## Verification and launch follow-up

`Tests/Payments/fulfillment.php` checks signatures, duplicates, out-of-order
delivery, refunds, periods and ownership without external payments.
`Server/tools/test-stripe-checkout.php` creates/expires all three real sandbox
Checkouts. Current Stripe API requires `allowed_payment_method_types`.
`test-stripe-subscription.php` creates a test-card subscription, verifies cancel
at period end and refunds, then cancels it. `test-firestore-ledger.php` checks
actual atomic database writes on an isolated fixture UID. `test-hosted-payments.php`
exercises a temporary Auth identity, hosted Checkout, paid subscription webhooks,
owner reads, security denials, billing portal and refund revocation; it deletes
the temporary Auth identity and cancels the subscription. It pays through Stripe's
test PaymentMethod API because Checkout card entry itself requires a browser.

Use `Update-Sandbox.ps1` with the exact previous package for subsequent updates.
It verifies prior markers/preimages and all changed bytes, preserves config unless
explicitly configured, and touches only EggO API/private files. PHP OPcache on OVH
can briefly retain old code after upload; allow revalidation before judging a test.

Before live launch: agree on final Unity/payment UI with the owner, configure a
separate live catalogue/keys/webhook/ledger namespace, connect verified purchase
analytics, test browser return/cancellation and deploy a new WebGL build. Existing
legacy donor tokens need an explicit UID mapping before any migration. Authorized-start receipts now allow active sessions to finish after expiry;
new starts continue to require valid access.

Pending-order/customer JSON files are server binding evidence, not user access
tokens. KEEP AND BACK UP these records: future subscription/refund events depend
on their order binding. Certificate/token/rate caches can be recreated. Implement
retention for audit records/caches and quota monitoring before a public launch.

## Analytics implementation

See [Analytics/README.md](../Analytics/README.md) for the event funnel, Firebase SDK,
usage statistics, UTM naming and verified purchase/refund reporting. Reporting
starts only after the access commit and has its own retry queue. Its optional
secret lives in ignored private `analytics-config.php`; packages contain only the
example. Sandbox requests use only Google's validation endpoint and never add
test revenue to reports. Production activation and DebugView ingestion checks
remain explicit release steps.

## In-game payment return and Coffee feedback

The EggOAccount template now includes `checkout-return.js` and original Coffee
frames/audio under `coffee-assets/`. Successful payments and cancellations use
dialogs inside the fullscreen game container. Card entry remains on Stripe in
the same tab. A new WebGL build is required; source changes alone do not update
the hosted game. The template still defaults to payments disabled until the
appropriate payment environment is explicitly configured for a release.

New Checkouts add a private order reference and locale to both return URLs.
The existing `api/checkout-return.html` remains a compatibility redirect for
older configured URLs; new example URLs return directly to `/EggO/`. Both paths
open the same in-game flow. Return parameters are removed from the address bar
after capture, and an unfinished verification survives a reload in this tab.

`checkout-status.php` authenticates the owner and checks current Stripe state.
The success dialog requires both a valid paid purchase and matching saved
Firestore access; this endpoint never grants access or reports revenue.
Webhooks remain authoritative. Pending confirmation polls at five-second
intervals, then offers a manual retry without encouraging another payment.
Cancelling expires an open Stripe Checkout, allowing another offer immediately;
a payment completing concurrently is verified instead of treated as cancelled.

The original frame sequence now starts automatically after verified payment and
frame preloading. Sound is attempted automatically; browser autoplay denial
leaves the animation silent and never blocks playing. No drink button is shown. Closing the
dialog stops playback and polling. Reviews are optional, saved to the existing
public `reviews` collection and retain their text on submission failure. Only
feedback outcomes are tracked; review text is excluded from Analytics. The first paywall close in a tab session opens an optional reason prompt;
subsequent closes return directly to play. Payment success no longer offers reviews. The old Unity
NoBuy action now opens feedback in the game instead of another tab.

Local checks: `Tests/Payments/checkout-return.php` and
`Tests/FirebaseAccount/checkout-return.test.cjs`. Before release, exercise all
three offers in a new sandbox WebGL build with real Google sign-in, Stripe
Checkout return/cancel, delayed webhooks, account switching, EN/PL/RU and mobile
browsers. Local previews/mock tests do not replace that browser payment check.

Subscription checkout status now returns expiresAt from the verified Stripe paid
period. The success dialog formats that actual timestamp in the selected game
language and local timezone; it never invents a month from the return date.

## Last verified sandbox deployment — 2026-11-29

OVH API/private code is deployed from `ovh-sandbox-20261129-184217`. Its predecessor
was `ovh-sandbox-20261129-182836`; changed files were read back and SHA256 verified.
Existing Stripe/Firebase runtime credentials were preserved. Private analytics is
enabled for sandbox validation only, using the owner's existing Measurement
Protocol configuration; it never submits sandbox revenue into real reports.

Hosted checks passed for all three Checkout creations/cancellations, actual
test-card subscription invoice webhook fulfillment, account/portal endpoints,
ownership denials and refund revocation. The temporary Auth identity was removed
and the test subscription cancelled. Test-only Stripe/ledger audit records remain.
The test uses Stripe's payment API for the subscription; typing a card into the
hosted Checkout UI and completing the browser return remains a manual check.

The published player loaded in an isolated Chrome profile without runtime errors.
Registration reopened after closing; paywall opened; exit feedback showed its
three choices once per tab; guest level 1 was allowed and level 3 denied. Actual
Google account popup completion still needs the owner's browser check. Production
payments and real Analytics report ingestion remain outside this sandbox release.
