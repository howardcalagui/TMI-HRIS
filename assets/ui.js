/* Shared UI: sidebar collapse / mobile menu, top-bar clock, DataTables, confirm dialogs. */
(() => {
  "use strict";
  const html = document.documentElement;
  const body = document.body;

  // ---- Sidebar: collapse to icons on desktop (remembered), slide-in on phones and tablets
  const toggle = document.getElementById("sbToggle");
  const openBtn = document.getElementById("sbOpen");
  const closeBtn = document.getElementById("sbClose");
  const backdrop = document.getElementById("sbBackdrop");
  const setCollapsed = (on) => {
    html.classList.toggle("sb-collapsed", on);
    try { localStorage.setItem("sb-collapsed", on ? "1" : "0"); } catch (e) { /* private mode */ }
    if (toggle) toggle.setAttribute("aria-label", on ? "Expand sidebar" : "Collapse sidebar");
  };
  if (toggle) {
    toggle.setAttribute("aria-label", html.classList.contains("sb-collapsed") ? "Expand sidebar" : "Collapse sidebar");
    toggle.addEventListener("click", () => setCollapsed(!html.classList.contains("sb-collapsed")));
  }
  const openMenu = () => { body.classList.add("sb-open"); if (backdrop) backdrop.hidden = false; if (openBtn) openBtn.setAttribute("aria-expanded", "true"); };
  const closeMenu = () => { body.classList.remove("sb-open"); if (backdrop) backdrop.hidden = true; if (openBtn) openBtn.setAttribute("aria-expanded", "false"); };
  if (openBtn) openBtn.addEventListener("click", openMenu);
  if (closeBtn) closeBtn.addEventListener("click", closeMenu);
  if (backdrop) backdrop.addEventListener("click", closeMenu);
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") closeMenu(); });

  // ---- Sidebar modules: dropdowns. The module of the current page is open; others remember the user's choice.
  let openGroups = [];
  try { openGroups = JSON.parse(localStorage.getItem("sb-groups") || "[]"); } catch (e) { openGroups = []; }
  document.querySelectorAll(".sb__group").forEach((g) => {
    const head = g.querySelector(".sb__grouphead"), sub = g.querySelector(".sb__sub"), id = g.dataset.group;
    const set = (open) => { head.setAttribute("aria-expanded", String(open)); sub.hidden = !open; g.classList.toggle("is-open", open); };
    if (g.classList.contains("has-current") || openGroups.includes(id)) set(true);
    head.addEventListener("click", () => {
      if (html.classList.contains("sb-collapsed") && window.matchMedia("(min-width: 1025px)").matches) { setCollapsed(false); set(true); }
      else set(head.getAttribute("aria-expanded") !== "true");
      openGroups = [...document.querySelectorAll(".sb__group.is-open")].map((x) => x.dataset.group);
      try { localStorage.setItem("sb-groups", JSON.stringify(openGroups)); } catch (e) { /* ignore */ }
    });
  });
  // ---- Top Tabs layout (desktop): groups are dropdown menus — start closed, one open at a time, close on outside click / Escape
  const tabs = () => html.getAttribute("data-layout") === "tabs" && window.matchMedia("(min-width: 1025px)").matches;
  const closeAll = (except) => document.querySelectorAll(".sb__group").forEach((g) => {
    if (g === except || g.parentElement.closest(".sb__more")) return;   // groups listed inside "More" stay expanded
    const h = g.querySelector(".sb__grouphead"), s = g.querySelector(".sb__sub");
    h.setAttribute("aria-expanded", "false"); s.hidden = true; g.classList.remove("is-open");
  });
  if (tabs()) closeAll(null);
  document.addEventListener("click", (e) => {
    if (!tabs()) return;
    const g = e.target.closest(".sb__group");
    closeAll(g);
  }, true);
  document.addEventListener("keydown", (e) => { if (e.key === "Escape" && tabs()) closeAll(null); });

  // One row of tabs: what does not fit moves into a "More" menu (groups shown there as titled lists, in columns)
  const nav = document.querySelector(".sb__nav");
  let more = null;
  const moreMenu = () => {
    if (more) return more;
    more = document.createElement("div");
    more.className = "sb__group sb__more"; more.hidden = true;
    more.innerHTML = '<button type="button" class="sb__link sb__grouphead" aria-expanded="false" aria-controls="sbg-more" data-no-icon>'
      + '<span class="sb__text">More</span><svg class="sb__chev" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>'
      + '<div class="sb__sub" id="sbg-more" hidden></div>';
    nav.appendChild(more);
    const head = more.querySelector(".sb__grouphead"), sub = more.querySelector(".sb__sub");
    head.addEventListener("click", () => { const open = head.getAttribute("aria-expanded") !== "true"; head.setAttribute("aria-expanded", String(open)); sub.hidden = !open; more.classList.toggle("is-open", open); });
    return more;
  };
  const fitTabs = () => {
    if (!nav) return;
    const m = moreMenu(), box = m.querySelector(".sb__sub");
    const show = (c, on) => c.querySelectorAll(".sb__sub").forEach((x) => { x.hidden = !on; });
    [...box.children].forEach((c) => { show(c, false); nav.insertBefore(c, m); });   // put everything back first (closed)
    m.hidden = true; m.classList.remove("has-current");
    if (!tabs()) return;
    const items = () => [...nav.children].filter((c) => c !== m && c.offsetParent !== null);
    if (!items().length) return;
    const wraps = () => nav.scrollWidth > nav.clientWidth + 1;              // the row is wider than its space
    if (!wraps()) return;
    m.hidden = false;
    while (wraps() && items().length > 1) { const c = items().at(-1); box.insertBefore(c, box.firstChild); show(c, true); }
    if (box.querySelector('[aria-current="page"]')) m.classList.add("has-current");
  };
  if (nav) {
    fitTabs();
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(fitTabs);
    let rt; window.addEventListener("resize", () => { clearTimeout(rt); rt = setTimeout(fitTabs, 120); });
  }
  const current = document.querySelector('.sb [aria-current="page"]');
  if (current && current.scrollIntoView) current.scrollIntoView({ block: "nearest" });

  // ---- Appearance: quick light/dark switch in the top bar (full settings in settings.php)
  const readAppearance = () => { try { return JSON.parse(localStorage.getItem("hris-appearance") || "{}"); } catch (e) { return {}; } };
  window.HRIS = window.HRIS || {};
  window.HRIS.applyAppearance = (s) => {
    let mode = s.mode || "light";
    if (mode === "system") mode = window.matchMedia && matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";
    html.setAttribute("data-theme", mode);
    html.setAttribute("data-accent", s.accent || "blue");
    html.setAttribute("data-sidebar", s.sidebar || "dark");
    html.setAttribute("data-density", s.density || "comfortable");
    html.setAttribute("data-text", s.text || "normal");
    try { localStorage.setItem("hris-appearance", JSON.stringify(s)); } catch (e) { /* ignore */ }
    if (window.Chart && Chart.instances) {
      const ink = getComputedStyle(html).getPropertyValue("--ink-soft").trim();
      Object.values(Chart.instances).forEach((c) => { c.options.color = ink; c.update(); });
    }
    document.dispatchEvent(new CustomEvent("hris:appearance", { detail: s }));
  };
  const quick = document.getElementById("themeQuick");
  if (quick) quick.addEventListener("click", () => {
    const s = readAppearance();
    s.mode = html.getAttribute("data-theme") === "dark" ? "light" : "dark";
    window.HRIS.applyAppearance(s);
  });
  if (window.matchMedia) matchMedia("(prefers-color-scheme: dark)").addEventListener("change", () => {
    const s = readAppearance(); if (s.mode === "system") window.HRIS.applyAppearance(s);
  });

  // ---- Top-bar clock
  const clock = document.getElementById("topClock");
  if (clock) {
    const fmt = new Intl.DateTimeFormat("en-PH", { weekday: "short", month: "short", day: "numeric", year: "numeric",
      hour: "numeric", minute: "2-digit", second: "2-digit", timeZone: "Asia/Manila" });
    const tick = () => { clock.textContent = fmt.format(new Date()).replace(/,(?=[^,]*$)/, " ·"); };
    tick(); setInterval(tick, 1000);
  }

  // ---- DataTables on <table data-datatable>
  //   data-order='[[1,"desc"]]'  default sort · data-page-length="25" · <th class="no-sort"> not sortable
  if (window.DataTable) {
    document.querySelectorAll("table[data-datatable]").forEach((t) => {
      if (!t.tBodies[0] || !t.tBodies[0].rows.length) return;
      let order = [];
      try { if (t.dataset.order) order = JSON.parse(t.dataset.order); } catch (e) { order = []; }
      // The table sits inside .table-wrap for scrolling; DataTables adds its own wrapper around it
      new window.DataTable(t, {
        order,
        pageLength: Number(t.dataset.pageLength || 10),
        lengthMenu: [10, 25, 50, 100],
        autoWidth: false,
        columnDefs: [{ orderable: false, targets: "no-sort" }],
        language: {
          search: "", searchPlaceholder: "Search…", lengthMenu: "_MENU_ per page",
          info: "Showing _START_–_END_ of _TOTAL_", infoEmpty: "No records", infoFiltered: "(filtered from _MAX_)",
          zeroRecords: "No matching records", emptyTable: t.dataset.empty || "No records yet",
          paginate: { previous: "‹", next: "›", first: "«", last: "»" },
        },
        layout: { topStart: "search", topEnd: "pageLength", bottomStart: "info", bottomEnd: "paging" },
      });
    });
  }

  // ---- Confirm before submitting forms with data-confirm (works on every page)
  document.addEventListener("submit", (e) => {
    const f = e.target.closest("form.js-confirm");
    if (f && f.dataset.confirm && !f.dataset.confirmed && !window.confirm(f.dataset.confirm)) { e.preventDefault(); e.stopImmediatePropagation(); }
  }, true);
})();

// Copy buttons: <button data-copy-prev> copies the value of the input / textarea just before it
document.addEventListener("click", async (ev) => {
  const b = ev.target.closest("[data-copy-prev]");
  if (!b) return;
  let el = b.previousElementSibling;
  while (el && !("value" in el)) el = el.previousElementSibling;
  if (!el) el = b.closest("details, .note, span")?.querySelector("textarea, input");
  if (!el) return;
  try { await navigator.clipboard.writeText(el.value); } catch (e) { el.select(); document.execCommand("copy"); }
  const t = b.textContent; b.textContent = "Copied"; setTimeout(() => { b.textContent = t; }, 1500);
});

// ---- Account menu (top bar): apps grid, account panel with sliding sub-menus, Report a problem, shortcuts
(() => {
  const $ = (id) => document.getElementById(id);
  const acctBtn = $("acctBtn"), acct = $("acctPanel"), appsBtn = $("appsBtn"), apps = $("appsPanel");
  if (!acctBtn || !acct) return;
  const pairs = [[acctBtn, acct], [appsBtn, apps]];
  const closeAll = () => pairs.forEach(([b, p]) => { if (p) { p.hidden = true; b.setAttribute("aria-expanded", "false"); } });
  const view = (name) => {
    acct.querySelectorAll(".acct-view").forEach((v) => { v.hidden = v.dataset.view !== name; });
    if (name === "display") fillDisplay();
    const first = acct.querySelector('.acct-view[data-view="' + name + '"] button, .acct-view[data-view="' + name + '"] a, .acct-view[data-view="' + name + '"] input');
    if (first) first.focus({ preventScroll: true });
  };
  const open = (b, p) => {
    const was = !p.hidden; closeAll(); if (was) return;
    p.hidden = false; b.setAttribute("aria-expanded", "true");
    if (p === acct) view("main");
    if (p === apps) { const s = $("appsSearch"); if (s) { s.value = ""; filterApps(""); s.focus(); } }
  };
  acctBtn.addEventListener("click", (e) => { e.stopPropagation(); open(acctBtn, acct); });
  if (appsBtn) appsBtn.addEventListener("click", (e) => { e.stopPropagation(); open(appsBtn, apps); });
  document.addEventListener("click", (e) => { if (!e.target.closest(".acct-panel") && !e.target.closest("#acctBtn,#appsBtn")) closeAll(); });
  acct.addEventListener("click", (e) => { const g = e.target.closest("[data-go]"); if (g) { e.preventDefault(); view(g.dataset.go); } });

  // Apps search
  const filterApps = (q) => {
    q = q.trim().toLowerCase(); let n = 0;
    document.querySelectorAll("#appsGrid .acct-app").forEach((a) => { const ok = !q || a.dataset.search.includes(q); a.hidden = !ok; if (ok) n++; });
    const none = $("appsNone"); if (none) none.hidden = n > 0;
  };
  const search = $("appsSearch");
  if (search) {
    search.addEventListener("input", () => filterApps(search.value));
    search.addEventListener("keydown", (e) => { if (e.key === "Enter") { const a = document.querySelector("#appsGrid .acct-app:not([hidden])"); if (a) location.href = a.href; } });
  }

  // Display & accessibility: the same settings as Settings → Appearance (this browser) and Layout (profile)
  const defaults = { mode: "light", accent: "blue", sidebar: "dark", density: "comfortable", text: "normal" };
  const readApp = () => { try { return Object.assign({}, defaults, JSON.parse(localStorage.getItem("hris-appearance") || "{}")); } catch (e) { return { ...defaults }; } };
  function fillDisplay() {
    const s = readApp();
    [["am_mode", s.mode], ["am_density", s.density], ["am_text", s.text], ["am_layout", document.documentElement.getAttribute("data-layout") || "sidebar"]]
      .forEach(([n, v]) => { const i = acct.querySelector('input[name="' + n + '"][value="' + v + '"]'); if (i) i.checked = true; });
  }
  acct.addEventListener("change", async (e) => {
    const t = e.target; if (!t.name || !t.name.startsWith("am_")) return;
    if (t.name === "am_layout") {
      const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || "";
      try { await fetch("settings.php", { method: "POST", credentials: "same-origin", headers: { "X-Requested-With": "fetch" }, body: new URLSearchParams({ op: "ui_prefs", csrf_token: token, layout: t.value }) }); } catch (err) {}
      location.reload(); return;
    }
    const s = readApp(); s[t.name.slice(3)] = t.value;
    if (window.HRIS && window.HRIS.applyAppearance) window.HRIS.applyAppearance(s);
    else { localStorage.setItem("hris-appearance", JSON.stringify(s)); location.reload(); }
  });

  // Report a problem and shortcuts (dialogs)
  const dlg = $("reportDlg"), sc = $("shortcutsDlg"), form = $("reportForm"), msg = $("reportMsg");
  const openReport = () => {
    closeAll(); if (!dlg) return;
    form.reset(); msg.textContent = ""; $("reportPage").value = location.pathname.split("/").pop() + location.search;
    dlg.showModal(); form.querySelector('[name="title"]').focus();
  };
  document.addEventListener("click", (e) => {
    if (e.target.closest("[data-report]")) { e.preventDefault(); openReport(); }
    if (e.target.closest("[data-shortcuts]")) { e.preventDefault(); closeAll(); sc && sc.showModal(); }
    const c = e.target.closest("dialog [data-close]"); if (c) c.closest("dialog").close();
  });
  if (form) form.addEventListener("submit", async (e) => {
    e.preventDefault(); msg.className = "small"; msg.textContent = "Sending…";
    try {
      const r = await fetch("report_problem.php", { method: "POST", credentials: "same-origin", headers: { Accept: "application/json" }, body: new URLSearchParams(new FormData(form)) });
      const j = await r.json(); msg.textContent = j.message || (j.ok ? "Sent." : "Not sent."); msg.className = "small " + (j.ok ? "pos" : "neg");
      if (j.ok) setTimeout(() => dlg.close(), 2200);
    } catch (err) { msg.textContent = "Not sent — check the connection and try again."; msg.className = "small neg"; }
  });

  // Keyboard: Esc closes; Ctrl+B Report a problem; Ctrl+K Apps
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") { const openBtn = pairs.find(([b, p]) => p && !p.hidden); if (openBtn) { closeAll(); openBtn[0].focus(); } }
    if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === "b" || e.key === "B")) { e.preventDefault(); openReport(); }
    if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === "k" || e.key === "K") && appsBtn) { e.preventDefault(); if (apps.hidden) open(appsBtn, apps); }
  });
})();

/* Missing pictures (e.g. a deleted photo file): a neutral placeholder instead of the browser's broken-image icon. */
document.addEventListener("error", (e) => {
  const img = e.target;
  if (!(img instanceof HTMLImageElement) || img.dataset.missing) return;
  img.dataset.missing = "1";
  img.classList.add("img--missing");
  if (!img.alt) img.alt = "Image not available";
  img.title = "Image not available";
  img.src = "data:image/svg+xml," + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#eef2f7"/><path d="M18 44l10-12 7 8 5-6 6 10z" fill="#9aa6bd"/><circle cx="40" cy="24" r="4" fill="#9aa6bd"/></svg>');
}, true);
