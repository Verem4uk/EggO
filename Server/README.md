# EggO payment backend — OVH, PHP 8.5, Stripe sandbox

This is the first server step: **create an authenticated Stripe Checkout**.
The production site is not changed. No Cloud Functions, Blaze plan, paid extra
hosting, service-account credential or database migration is required by this
step. The owner confirmed OVH was upgraded to PHP 8.5 / Stable64.

The code refuses live Stripe keys and live products/prices. Creating or returning
from Checkout does not record a purchase and does not grant game access.
**Do not publish this as a complete paid product yet.** Webhooks, fulfillment,
subscription lifecycle/duplicate protection and the real payment screen follow.

## What is implemented

- POST endpoint with an origin allowlist, Firebase bearer ID-token verification
  (RS256, Google's fixed X509 keys, issuer, project, subject, expiry and times).
- Server-validated catalogue using the three owner-supplied sandbox Product IDs.
  It resolves `default_price` and verifies active state, test mode, PLN amount,
  one-time vs monthly, quantity and billing scheme. A mismatch fails closed.
- 10 PLN for level 3–7 / 24 hours; 50 PLN/month; 500 PLN permanent. Only the
  selected offer/level/request ID/locale come from the browser, never price or UID.
- Reused Stripe customer per Firebase UID; metadata on Checkout and the future
  PaymentIntent/Subscription carries UID, project, environment, offer and level.
- File locks, request limits and idempotent retries. Exact pending parameters
  are persisted before Stripe is called, including expiry, to handle lost replies.
- Private pending records and certificate cache. These are not paid purchases.
- Test return page that makes no payment-success claim and sends no purchase
  analytics event. Existing Coffee pages and Unity screens are not altered.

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

## Next implementation step

Add signature-verified, idempotent Stripe webhooks, Firestore REST access using
a private service account, isolated sandbox purchase/access records, lifecycle
handling for refunds/renewals/cancellation, duplicate subscription protection,
access-aware Checkout guards and customer portal. Sandbox events must never
grant live access. Decide renewal/grace/refund behavior and a paid game that
finishes after its 24-hour entitlement expires before enabling live purchases.
Then connect the new payment screen and remove donation-success pageview logic.

Transient files need a retention/cleanup policy before a public launch; this
first step targets supervised sandbox testing only.
