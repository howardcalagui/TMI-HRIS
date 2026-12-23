/* New HR dashboard (dashboard.php, New view).
 *  - Charts draw only when they scroll into sight (fast first paint); a click on a slice or bar opens the page behind it.
 *  - Cards: collapse / expand (chevron) and show / hide (Customize), remembered in this browser for this user.
 *  - Colours follow the theme; text size and dark mode are handled by assets/chart-defaults.js. */
(() => {
  const root = document.getElementById("hd2");
  if (!root) return;
  const storeKey = "hris.dash2.u" + (root.dataset.user || "0");
  const load = () => { try { return JSON.parse(localStorage.getItem(storeKey) || "{}"); } catch (e) { return {}; } };
  const save = (s) => { try { localStorage.setItem(storeKey, JSON.stringify(s)); } catch (e) { /* private mode: not remembered */ } };
  let state = Object.assign({ hidden: [], collapsed: [] }, load());

  // ---------- cards: collapse and hide
  const cards = [...root.querySelectorAll(".hd2-card[data-card]")];
  const apply = () => {
    cards.forEach((c) => {
      const k = c.dataset.card;
      c.hidden = state.hidden.includes(k);
      const col = state.collapsed.includes(k);
      c.classList.toggle("is-collapsed", col);
      const b = c.querySelector(".hd2-card__toggle");
      if (b) { b.setAttribute("aria-expanded", String(!col)); b.title = col ? "Expand" : "Collapse"; b.setAttribute("aria-label", (col ? "Expand " : "Collapse ") + c.querySelector("h2").textContent.trim()); }
    });
    root.querySelectorAll("#hd2Custom input[type=checkbox]").forEach((i) => { i.checked = !state.hidden.includes(i.value); });
    drawVisible();
  };
  root.addEventListener("click", (e) => {
    const b = e.target.closest(".hd2-card__toggle");
    if (!b) return;
    const k = b.closest(".hd2-card").dataset.card;
    state.collapsed = state.collapsed.includes(k) ? state.collapsed.filter((x) => x !== k) : [...state.collapsed, k];
    save(state); apply();
  });
  const panel = document.getElementById("hd2Custom"), btn = document.getElementById("hd2Customize");
  btn?.addEventListener("click", () => { panel.hidden = !panel.hidden; btn.setAttribute("aria-expanded", String(!panel.hidden)); });
  panel?.addEventListener("change", (e) => {
    const i = e.target.closest("input[type=checkbox]");
    if (!i) return;
    state.hidden = i.checked ? state.hidden.filter((x) => x !== i.value) : [...new Set([...state.hidden, i.value])];
    save(state); apply();
  });
  document.getElementById("hd2Reset")?.addEventListener("click", () => { state = { hidden: [], collapsed: [] }; save(state); apply(); });

  // ---------- charts (drawn when visible)
  const dataEl = document.getElementById("hd2Data");
  const d = dataEl ? JSON.parse(dataEl.textContent) : null;
  const css = (n, f) => getComputedStyle(document.documentElement).getPropertyValue(n).trim() || f;
  const go = (href) => { if (href) location.href = href; };
  const pointer = (rows) => (evt, els) => { evt.native.target.style.cursor = els.length && rows[els[0].index]?.href ? "pointer" : "default"; };
  const drawn = new Set();
  const builders = {
    hd2AttChart: () => donut("hd2AttChart", d.att),
    hd2WfChart: () => donut("hd2WfChart", d.wf),
    hd2TrendChart: () => {
      const c = document.getElementById("hd2TrendChart");
      new Chart(c, {
        type: "bar",
        data: { labels: d.trend.map((t) => t.label), datasets: [
          { label: "Timed in", data: d.trend.map((t) => t.in), backgroundColor: css("--accent", "#2563eb"), borderRadius: 6, maxBarThickness: 34 },
          { label: "Flagged punches", data: d.trend.map((t) => t.flagged), backgroundColor: "#ef4444", borderRadius: 6, maxBarThickness: 34 } ] },
        options: { maintainAspectRatio: false, onHover: pointer(d.trend), onClick: (e, els) => { if (els.length) go(d.trend[els[0].index].href); },
                   plugins: { legend: { position: "bottom", labels: { usePointStyle: true, boxWidth: 8 } } },
                   scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: css("--line", "#e5e9f2") } } } },
      });
    },
  };
  function donut(id, rows) {
    const c = document.getElementById(id);
    const empty = !rows.length;
    new Chart(c, {
      type: "doughnut",
      data: { labels: empty ? ["None"] : rows.map((r) => r.label),
              datasets: [{ data: empty ? [1] : rows.map((r) => r.n), backgroundColor: empty ? [css("--line", "#e5e9f2")] : rows.map((r) => r.color), borderWidth: 0, hoverOffset: 6 }] },
      options: { cutout: "72%", maintainAspectRatio: false, onHover: empty ? undefined : pointer(rows),
                 onClick: (e, els) => { if (!empty && els.length) go(rows[els[0].index].href); },
                 plugins: { legend: { display: false }, tooltip: { enabled: !empty, callbacks: { label: (i) => {
                   const t = i.dataset.data.reduce((a, b) => a + b, 0);
                   return " " + i.label + ": " + i.raw + " (" + (t ? Math.round(i.raw * 100 / t) : 0) + "%)"; } } } } },
    });
  }
  let io = null;
  function drawVisible() {
    if (!d || !window.Chart) return;
    const todo = Object.keys(builders).filter((id) => !drawn.has(id) && document.getElementById(id) && document.getElementById(id).offsetParent !== null);
    if (!("IntersectionObserver" in window)) { todo.forEach((id) => { drawn.add(id); builders[id](); }); return; }
    io = io || new IntersectionObserver((entries) => {
      entries.forEach((en) => {
        if (!en.isIntersecting || drawn.has(en.target.id)) return;
        drawn.add(en.target.id); io.unobserve(en.target); builders[en.target.id]();
      });
    }, { rootMargin: "120px" });
    todo.forEach((id) => io.observe(document.getElementById(id)));
  }
  apply();
})();
