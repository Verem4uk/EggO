# EggO analytics — Firebase, existing project

Status: implemented in the local repository. No release build, production tag,
dashboard configuration or server secret has been activated by this change.
The Firebase project is `eggo-dfbed`; its public web config already specifies
`G-9SFVQRPPV2`. This is configuration, not proof that reports are currently working.
The owner provided the existing Firebase Analytics Dashboard with historical data
and its link to the associated Google Analytics property. The service-account
Management API check returned HTTP 403; that limits this account's inspection,
not the already functioning Analytics integration. New events still need DebugView
verification after deployment.

Firebase Analytics uses Google Analytics underneath; an extra product/account
does not need to be created just to use the existing Firebase-linked property.
See [Firebase Analytics](https://firebase.google.com/docs/analytics) and
[Firebase project / Analytics relationship](https://firebase.google.com/docs/projects/learn-more).
The browser sends events through the Firebase JS SDK. The only use of Measurement
Protocol is trusted PHP purchase/refund reporting into that same property.

## Measurement rules

- `development` and `sandbox` never load/send the live Analytics SDK. After consent,
  events can be inspected with `EggoAnalytics.getDebugEvents()` in the browser.
- `live` additionally requires the exact verlema.life/www.verlema.life host and a
  configured measurement ID. Select this explicitly in `analytics-config.js` for
  the reviewed release, after checking the existing Firebase web stream.
- Usage statistics are enabled by default by the owner's 2026-11-29 decision.
  The floating Statistics button and consent panel were removed; future placement
  of statistics information/settings will be designed separately. A previously
  saved opt-out is still honored. Collection never gates sign-in or play.
- Analytics counts exclude opted-out visitors and blocked requests. Stripe and
  Firestore remain the payment truth. Sandbox still never sends real GA reports.
- Strict allowlists omit answers, questions, names, email, Firebase UID, bearer
  tokens and arbitrary error text. URLs are sent without query/fragment. Referrers
  use only their origin. UTM values are restricted to campaign slugs.
- Loading is nonblocking. Browser checkout waits at most one second for optional
  anonymous measurement IDs. Analytics reporting failures cannot withhold access.

## Funnel and events

| Stage | Events | Meaning |
| --- | --- | --- |
| Load | `game_load_start`, `game_loaded`, `game_load_error` | Attempts, successful loads, load time/failure |
| Play | `level_start`, `level_complete`, `level_end`, `level_interrupted`, `level_abandon` | Start, actual completion, finish route, early finish and leaving |
| Register | `registration_view`, `registration_close`, `login_attempt`, `login_cancel`, `login_error`, `sign_up`, `login` | Gate and Google sign-in outcomes |
| Choose | `paywall_view`, `paywall_close`, `view_item_list`, `select_item` | Shown offers and chosen tariff |
| Checkout | `begin_checkout`, `checkout_redirect`, `checkout_error` | Attempt, ready Stripe page and failure; none means payment |
| Money | `purchase`, `refund` | Server-only, verified charges/invoices/refunds |
| Access/support | `access_granted`, `account_error`, `billing_portal_open`, `language_change` | Access changes, sync failures and management entry |

Game play does NOT emit `session_start`: that name belongs to Analytics session
measurement. `play_id` identifies a single local play for matching its start/end;
do not register it as a report dimension (high cardinality). Closing after a
completed result does not also report abandonment. End-of-page delivery remains
best effort, as with browser analytics generally.

Recommended reporting setup in the existing linked Analytics property:

1. Register event dimensions `level`, `offer`, `app_language`, `app_environment`,
   and `entry_point`. Register numeric metrics `duration_seconds`, `elapsed_ms`.
2. Mark verified `purchase` as the revenue/key conversion; optionally mark
   `sign_up` as a secondary conversion. A checkout click is not a purchase.
3. Create a funnel: `game_loaded` → level 1 `level_start` → level 1 `level_complete`
   → `registration_view` → `login` → `paywall_view` → `begin_checkout` → `purchase`
   → level 3+ `level_start`. Branches/replays are expected, so keep steps flexible.
4. Compare by source/medium/campaign, content, device, language and offer.
   Check returning users and repeat play separately from first-play conversion.
5. Review Stripe/billing and Firebase Auth domains as unwanted referrals, and
   verify real events in DebugView before a public advertising launch.

## Campaign links

Use consistent ASCII slugs, with no names/email/free-form answers. Examples:

```text
https://verlema.life/EggO/?utm_source=instagram&utm_medium=organic_social&utm_campaign=launch_ru&utm_content=video_01
https://verlema.life/EggO/?utm_source=instagram&utm_medium=paid_social&utm_campaign=launch_pl&utm_content=video_02
https://verlema.life/EggO/?utm_source=telegram&utm_medium=community&utm_campaign=launch_ru&utm_content=post_01
```

`EggoAnalyticsCore.campaignUrl({...})` builds a fixed EggO URL from supported UTM
keys and rejects invalid values. Initial campaign fields are passed to Firebase
Analytics configuration. Consented Checkout stores its anonymous client/session
IDs so verified purchases can be associated with the same visit. A later monthly
renewal gets a new invoice transaction ID and does not revive an old browsing session.

## Trusted revenue and retries

`AnalyticsContext` accepts only consent + anonymous client/session IDs, then adds
server time. Prices, paid status, level and transaction IDs come from the existing
Stripe/order verification. Checkout's browser-supplied monetary values are ignored.
The IDs are kept in private order binding files, not Stripe metadata or client
entitlement documents.

Each one-off Checkout session and each subscription invoice is a distinct
transaction. Refunds use their own refund IDs for queue deduplication, retain the
original transaction ID, and use the actually refunded amount. Refunds of an old
expired subscription period can be reported without reviving access.

An independent outbox records reporting jobs after the Firestore access commit.
Reporting errors do not roll back access. A new webhook retries pending jobs;
`payment-services/eggo/retry-analytics.php` also supports CLI/hosting scheduler
retry. Configure that scheduler before live revenue reporting, so a failure on
the last webhook cannot remain pending indefinitely. Backoff is capped at one
hour. Entries older than 71 hours are marked expired rather than submitted with
invalid timestamps; monitor failures/expiry and reconcile against Stripe.
Queue deduplication plus purchase transaction IDs protect ordinary retries;
distributed delivery is not an exactly-once accounting system.

The server loads ignored `Server/private/analytics-config.php`. Its API secret
must stay outside www/Git. It is not the Firebase web API key or the Stripe key.
With `enabled=false`, no external reporting occurs. Sandbox configuration uses
only `/debug/mp/collect`: validation never records test revenue in real reports.
The current hosted payment implementation remains sandbox-only.

## Verification

```powershell
node --test Tests/Analytics/*.test.cjs Tests/FirebaseAccount/*.test.cjs
& ./Server/.tools/php/php.exe Tests/Analytics/server.php
& ./Server/.tools/php/php.exe Tests/Analytics/stripe-money.php
dotnet run --project Tests/SessionRules/SessionRules.csproj --no-restore
```

External verification still requires the owner's existing Firebase Analytics
console access, server reporting secret, reviewed deployment/configuration, and
a real browser/DebugView run. Local tests are not proof of report ingestion.

## Accepted release decision

When 24-hour access expires during an active session, let that session finish and
save its completion; deny only starting another session. Before Unity starts a
paid level, an online Firestore transaction records levelStarts/{level} using a
server timestamp. Rules allow this only while the corresponding entitlement is
valid. The receipt allows later progress saving but grants no new play access.
Receipts and progress are scoped to the owner and payment environment. Unsynced
completion retries can use the durable receipt even after expiry or a reload.

## Optional feedback after closing offers

Closing the paywall with its Close button or Escape opens the sad EggO prompt
once per tab session, persisted across reloads in sessionStorage, separately
for each payment environment. Storage failures fall back to the current page's
memory. The user can dismiss it without answering. A verified Stripe cancellation
uses the same prompt; payment success never asks for a review.

Events: exit_feedback_view, exit_feedback_answer, exit_feedback_close. Context
contains only level (3–7), app_language and entry_point (paywall_close,
stripe_cancel, legacy_feedback). Answers use fixed reason codes:

| reason | Russian label |
| --- | --- |
| too_expensive | Дороговато |
| unclear_value | Не понимаю, что получу |
| just_browsing | Просто смотрю |
| other | A submitted custom answer without another selected reason |

A reason is recorded once per displayed prompt. Custom comment content stays
out of Analytics; the existing optional public Firestore review form explains
visibility before submission. All these analytics events follow existing consent
and sandbox isolation rules. Without consent, the answer can still be selected
and the user can continue playing.
