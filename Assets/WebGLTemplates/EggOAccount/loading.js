(function () {
  "use strict";
  const overlay = document.getElementById("unity-loading");
  const percent = document.getElementById("unity-progress");
  let value = 0;
  let ready = false;

  function resize() {
    const width = overlay.clientWidth;
    const height = overlay.clientHeight;
    if (!width || !height) return;
    // CanvasScaler Expand, 800 × 1400, and PortraitScreenLayout.Menu.
    const unit = Math.min(width / 800, height / 1400);
    const play = Math.min(600 * unit, width - 80 * unit, height - 440 * unit);
    const eggHeight = play * 620 / 600;
    const center = height / 2 + 150 * unit;
    const style = overlay.style;
    style.setProperty("--logo-top", 42.5 * unit + "px");
    style.setProperty("--logo-width", 518 * unit + "px");
    style.setProperty("--logo-height", 215 * unit + "px");
    style.setProperty("--egg-top", center + "px");
    style.setProperty("--egg-height", eggHeight + "px");
    style.setProperty("--egg-width", eggHeight * 427 / 468 + "px");
    style.setProperty("--percent-top", center + eggHeight / 2 + 45 * unit + "px");
    style.setProperty("--percent-size", Math.max(14, 38 * unit) + "px");
  }

  function render() {
    percent.textContent = value + "%";
    percent.setAttribute("aria-valuenow", String(value));
    overlay.style.setProperty("--egg-growth", String(.55 + .45 * value / 100));
  }

  window.EggoLoading = {
    progress(fraction) {
      if (ready || !Number.isFinite(fraction)) return;
      value = Math.max(value, Math.min(99, Math.max(0, Math.floor(fraction * 100))));
      render();
    },
    complete() {
      if (ready) return;
      ready = true;
      value = 100;
      render();
      // Let the first Unity frames and menu fade-in render behind the overlay.
      window.setTimeout(() => {
        overlay.classList.add("is-ready");
        window.setTimeout(() => {
          overlay.hidden = true;
          window.removeEventListener("resize", resize);
        }, 200);
      }, 650);
    }
  };
  window.addEventListener("resize", resize);
  resize();
  render();
})();
