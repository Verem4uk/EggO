// Public settings. A Measurement Protocol secret belongs ONLY on the PHP server.
window.EGGO_ANALYTICS_CONFIG = Object.assign({
  enabled: true,
  environment: "development", // Explicitly set live only for the reviewed release.
  measurementId: "G-9SFVQRPPV2",
  requireConsent: false
}, window.EGGO_ANALYTICS_CONFIG || {});
