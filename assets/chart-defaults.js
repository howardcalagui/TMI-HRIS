/*
 * Chart standard for the whole HRIS (loaded automatically right after Chart.js on every page that draws charts):
 *   - large, readable text: 14 px (16 px with Display & accessibility → Text size: Large), 1 px less on narrow phones
 *     for axes, legend, tooltips and titles; theme colours (light / dark)
 *   - responsive: charts fill their box and redraw when the window or phone rotates
 *   - text size, dark mode and colour changes update every chart at once, without reloading the page
 */
(() => {
  if (!window.Chart) return;
  const html = document.documentElement;
  const narrowQ = window.matchMedia("(max-width: 600px)");
  const css = (v, f) => getComputedStyle(html).getPropertyValue(v).trim() || f;
  const size = () => (html.getAttribute("data-text") === "large" ? 16 : 14) - (narrowQ.matches ? 1 : 0);
  const fonts = (base) => ({
    tick: { size: base }, legend: { size: base }, title: { size: base + 3, weight: "600" },
    tipTitle: { size: base, weight: "600" }, tipBody: { size: base },
  });
  function applyDefaults() {
    const base = size(), f = fonts(base), d = Chart.defaults;
    d.font.family = getComputedStyle(document.body).fontFamily;
    d.font.size = base;
    d.color = css("--ink-soft", "#52606d");
    d.borderColor = css("--line", "#e5e9f2");
    d.responsive = true;
    d.maintainAspectRatio = false;
    d.resizeDelay = 100;
    d.plugins.legend.labels.font = f.legend;
    d.plugins.legend.labels.padding = 14;
    d.plugins.title.font = f.title;
    d.plugins.tooltip.titleFont = f.tipTitle;
    d.plugins.tooltip.bodyFont = f.tipBody;
    d.plugins.tooltip.padding = 10;
    if (d.scale && d.scale.ticks) d.scale.ticks.font = f.tick;
    return f;
  }
  // existing charts: put the new sizes on each chart's own options (they may set their own) and redraw
  function refresh() {
    const f = applyDefaults(), ink = css("--ink-soft", "#52606d"), line = css("--line", "#e5e9f2");
    Object.values(Chart.instances || {}).forEach((c) => {
      const o = c.options; o.color = ink; o.font = Object.assign({}, o.font, { size: f.tick.size });
      if (o.plugins) {
        if (o.plugins.legend && o.plugins.legend.labels) o.plugins.legend.labels.font = f.legend;
        if (o.plugins.title) o.plugins.title.font = f.title;
        if (o.plugins.tooltip) { o.plugins.tooltip.titleFont = f.tipTitle; o.plugins.tooltip.bodyFont = f.tipBody; }
      }
      Object.values(o.scales || {}).forEach((s) => { s.ticks = Object.assign({}, s.ticks, { font: f.tick, color: ink }); if (s.grid && s.grid.display !== false) s.grid.color = line; });
      c.update("none");
    });
  }
  applyDefaults();
  document.addEventListener("hris:appearance", () => requestAnimationFrame(refresh));
  if (narrowQ.addEventListener) narrowQ.addEventListener("change", refresh);
  window.HRIS = window.HRIS || {};
  window.HRIS.chartRefresh = refresh;
})();
