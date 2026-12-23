/* Employees → Dashboard tab (register_employee.php?tab=dashboard): charts from #empDashData.
 * Click a bar or a slice to open the employee list with that filter. Colours follow the theme (light / dark). */
(() => {
  const el = document.getElementById("empDashData");
  if (!el || !window.Chart) return;
  const d = JSON.parse(el.textContent);
  const css = (n, f) => getComputedStyle(document.documentElement).getPropertyValue(n).trim() || f;
  const grid = css("--line", "#e5e9f2");
  const palette = [css("--accent", "#2563eb"), "#0d9488", "#8b5cf6", "#f59e0b", "#ef4444", "#16a34a", "#0ea5e9", "#db2777", "#64748b", "#a16207"];
  const statusColor = { active: "#16a34a", on_leave: "#0ea5e9", inactive: "#f59e0b", separated: "#ef4444" };
  const legend = { position: "bottom", labels: { usePointStyle: true, boxWidth: 8, padding: 14 } };

  // employee list with filters (the dashboard's Branch filter is kept unless the click sets a branch)
  const go = (f) => {
    const p = new URLSearchParams();
    if (d.branch && !("branch" in f)) p.set("branch", d.branch);
    Object.entries(f).forEach(([k, v]) => { if (v !== "" && v != null) p.set(k, v); });
    location.href = "register_employee.php?" + p.toString();
  };
  const branchKey = (k) => (k === "0" ? "none" : k);
  const pointer = (evt, els) => { evt.native.target.style.cursor = els.length ? "pointer" : "default"; };
  const make = (id, cfg) => { const c = document.getElementById(id); if (c) new Chart(c, cfg); };

  // 1. Current employees by branch, stacked by employment type
  make("empBranch", {
    type: "bar",
    data: { labels: d.branches.map((b) => b.label),
            datasets: d.branchTypes.map((t, i) => ({ label: t.label, data: t.data, backgroundColor: palette[i % palette.length], borderRadius: 4, maxBarThickness: 48, stack: "s" })) },
    options: { maintainAspectRatio: false, onHover: pointer,
               onClick: (e, els) => { if (!els.length) return; const b = d.branches[els[0].index], t = d.branchTypes[els[0].datasetIndex];
                                       go({ branch: branchKey(b.key), type: t.key, status: "current" }); },
               plugins: { legend },
               scales: { x: { stacked: true, grid: { display: false } }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 }, grid: { color: grid } } } },
  });

  // 2. Employment type (current) and 3. status (all records)
  const donut = (id, rows, colors, click) => make(id, {
    type: "doughnut",
    data: { labels: rows.map((r) => r.label), datasets: [{ data: rows.map((r) => r.n), backgroundColor: colors, borderWidth: 0 }] },
    options: { cutout: "64%", maintainAspectRatio: false, onHover: pointer,
               onClick: (e, els) => { if (els.length) click(rows[els[0].index]); },
               plugins: { legend, tooltip: { callbacks: { label: (i) => {
                 const total = i.dataset.data.reduce((a, b) => a + b, 0);
                 return " " + i.label + ": " + i.raw + " (" + (total ? Math.round(i.raw * 100 / total) : 0) + "%)"; } } } } },
  });
  donut("empType", d.types, d.types.map((_, i) => palette[i % palette.length]), (r) => go({ type: r.key, status: "current" }));
  donut("empStatus", d.statuses, d.statuses.map((s) => statusColor[s.key] || "#64748b"), (r) => go({ status: r.key }));

  // 4. Top positions (current)
  make("empPos", {
    type: "bar",
    data: { labels: d.positions.map((p) => p.label), datasets: [{ label: "Employees", data: d.positions.map((p) => p.n), backgroundColor: "#0d9488", borderRadius: 4, maxBarThickness: 22 }] },
    options: { indexAxis: "y", maintainAspectRatio: false, onHover: pointer,
               onClick: (e, els) => { if (els.length) go({ position: d.positions[els[0].index].key === "0" ? "none" : d.positions[els[0].index].key, status: "current" }); },
               plugins: { legend: { display: false } },
               scales: { x: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: grid } }, y: { grid: { display: false } } } },
  });

  // 5. Hires and separations per month
  make("empTrend", {
    type: "bar",
    data: { labels: d.months.map((m) => m.label), datasets: [
      { label: "Hires", data: d.months.map((m) => m.hires), backgroundColor: css("--accent", "#2563eb"), borderRadius: 4, maxBarThickness: 28 },
      { label: "Separations", data: d.months.map((m) => m.separations), backgroundColor: "#ef4444", borderRadius: 4, maxBarThickness: 28 } ] },
    options: { maintainAspectRatio: false, plugins: { legend },
               scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: grid } } } },
  });
})();
