// Public preset for the upcoming TEST build. Contains no credentials.
// Live payments require a separate reviewed server/client release.
window.EGGO_PAYMENTS_CONFIG = Object.freeze({
  enabled: true,
  environment: "sandbox"
});
window.EGGO_ANALYTICS_CONFIG = Object.freeze({
  enabled: true,
  environment: "sandbox",
  requireConsent: false
});
