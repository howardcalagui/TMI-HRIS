/* Employee pages: form helpers and delete confirmation */
(() => {
  "use strict";

  // Delete confirmations (form.js-confirm) are handled by assets/ui.js on every page

  const form = document.querySelector(".emp-form");
  if (!form) return;

  // Only show options that belong to the selected company
  const company = document.getElementById("company_id");
  function filterByCompany() {
    const id = company ? company.value : "";
    form.querySelectorAll("select.js-company-filter").forEach((select) => {
      [...select.options].forEach((opt) => {
        if (!opt.dataset.company) return;           // the "None" option
        const match = opt.dataset.company === id;
        opt.hidden = !match;
        opt.disabled = !match;
        if (!match && opt.selected) select.value = "";
      });
    });
  }
  if (company) {
    company.addEventListener("change", filterByCompany);
    filterByCompany();
  }

  // Permanent address = present address
  const same = document.getElementById("same_address");
  const present = document.getElementById("present_address");
  const permanent = document.getElementById("permanent_address");
  if (same && present && permanent) {
    if (present.value && present.value === permanent.value) same.checked = true;
    const sync = () => {
      if (same.checked) permanent.value = present.value;
      permanent.readOnly = same.checked;
    };
    same.addEventListener("change", sync);
    present.addEventListener("input", sync);
    sync();
  }

  // Suggest the probation end (6 months after hiring) for probationary employees
  const type = document.getElementById("employment_type");
  const hired = document.getElementById("date_hired");
  const probEnd = document.getElementById("probation_end_date");
  if (type && hired && probEnd) {
    const suggest = () => {
      if (type.value !== "probationary" || !hired.value || probEnd.dataset.touched) return;
      const d = new Date(hired.value + "T00:00:00");
      d.setMonth(d.getMonth() + 6);
      d.setDate(d.getDate() - 1);
      probEnd.value = d.toISOString().slice(0, 10);
    };
    probEnd.addEventListener("input", () => { probEnd.dataset.touched = "1"; });
    if (probEnd.value) probEnd.dataset.touched = "1";
    type.addEventListener("change", suggest);
    hired.addEventListener("change", suggest);
    suggest();
  }

  // Consent: show its fields only when ticked, and name the button for what happens next
  const consent = document.getElementById("consent_received");
  const fields = document.getElementById("consent_fields");
  const submit = document.getElementById("submit_btn");
  if (consent && fields) {
    const toggle = () => {
      fields.hidden = !consent.checked;
      if (submit) (submit.querySelector(".btn__label") || submit).textContent = consent.checked ? submit.dataset.withConsent : submit.dataset.withoutConsent;
    };
    consent.addEventListener("change", toggle);
    toggle();
  }

  // ===================== Tabs: Register Employee / Salary Rate / Allowances / Deductions
  const tablist = form.querySelector('[role="tablist"]');
  let selectTab = () => {};
  if (tablist) {
    const tabs = [...tablist.querySelectorAll('[role="tab"]')];
    const panels = tabs.map((t) => document.getElementById(t.getAttribute("aria-controls")));
    selectTab = (i, focus = false) => {
      if (i < 0) return;
      tabs.forEach((t, j) => {
        const on = i === j;
        t.setAttribute("aria-selected", on ? "true" : "false");
        t.tabIndex = on ? 0 : -1;
        panels[j].hidden = !on;
      });
      if (focus) tabs[i].focus();
      history.replaceState(null, "", "#" + tabs[i].id);
    };
    tablist.hidden = false;       // without JavaScript every section simply shows in one long form
    tabs.forEach((t, i) => {
      t.addEventListener("click", () => selectTab(i));
      t.addEventListener("keydown", (e) => {
        const keys = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 };
        if (!(e.key in keys)) return;
        e.preventDefault();
        selectTab((keys[e.key] + tabs.length) % tabs.length, true);
      });
    });
    form.querySelectorAll("[data-go-tab]").forEach((b) => b.addEventListener("click", () => {
      selectTab(tabs.findIndex((t) => t.id === "tab-" + b.dataset.goTab));
      tablist.scrollIntoView({ block: "start", behavior: "smooth" });
    }));
    // Open the tab with errors, else the one in the URL (#tab-salary), else the first
    const errorTab = tabs.findIndex((t) => t.dataset.hasErrors === "1");
    const hashTab = tabs.findIndex((t) => "#" + t.id === location.hash);
    selectTab(errorTab >= 0 ? errorTab : (hashTab >= 0 ? hashTab : 0));
  }

  // ===================== Salary rate calculator
  const field = (id) => document.getElementById(id);
  const basic = field("salary_BasicSalary");
  const rates = { monthly: field("salary_MonthlyRate"), daily: field("salary_DailyRate"), hourly: field("salary_HourlyRate") };
  const basis = field("rate_basis"), factor = field("rate_factor"), hours = field("rate_hours");
  const num = (v) => { const n = parseFloat(String(v).replace(/[,\u20b1\s]/g, "")); return Number.isFinite(n) ? n : NaN; };
  if (basic && rates.monthly) {
    const compute = () => {
      const b = num(basic.value);
      if (!(b > 0)) { basic.focus(); return; }
      const f = Number(factor.value) || 261;
      const h = num(hours.value) > 0 ? num(hours.value) : 8;
      const monthly = basis.value === "monthly" ? b : (b * f) / 12;
      const daily = basis.value === "monthly" ? (b * 12) / f : b;
      rates.monthly.value = monthly.toFixed(2);
      rates.daily.value = daily.toFixed(2);
      rates.hourly.value = (daily / h).toFixed(2);
      Object.values(rates).forEach((r) => { r.dataset.auto = "1"; });
      updateTotal();
    };
    field("rate_compute").addEventListener("click", compute);
    Object.values(rates).forEach((r) => r.addEventListener("input", () => { delete r.dataset.auto; }));
    // Recompute automatically while the rates are empty or were filled by the calculator
    basic.addEventListener("change", () => {
      const untouched = Object.values(rates).every((r) => r.value.trim() === "" || r.dataset.auto === "1");
      if (untouched && num(basic.value) > 0) compute();
    });
    [basis, factor, hours].forEach((el) => el.addEventListener("change", () => {
      if (Object.values(rates).every((r) => r.dataset.auto === "1")) compute();
      updateTotal();
    }));
  }

  // ===================== Add / remove allowance and deduction rows
  const updateEmpty = (kind) => {
    const list = field(kind + "_list"), empty = field(kind + "_empty");
    if (list && empty) empty.hidden = list.children.length > 0;
  };
  form.querySelectorAll("[data-add-row]").forEach((btn) => btn.addEventListener("click", () => {
    const kind = btn.dataset.addRow;
    const list = field(kind + "_list"), tpl = field("tpl_" + kind);
    const idx = Number(list.dataset.nextIndex) || 0;
    list.dataset.nextIndex = String(idx + 1);
    list.insertAdjacentHTML("beforeend", tpl.innerHTML.split("[999999]").join("[" + idx + "]"));
    const first = list.lastElementChild.querySelector("select, input:not([type=hidden])");
    if (first) first.focus();
    updateEmpty(kind);
    updateTotal();
  }));
  form.addEventListener("click", (e) => {
    const btn = e.target.closest("[data-remove-row]");
    if (!btn) return;
    const row = btn.closest("[data-row]");
    const kind = row.parentElement.id.replace("_list", "");
    row.remove();
    updateEmpty(kind);
    updateTotal();
  });

  // ===================== Allowance total (monthly equivalent)
  const peso = new Intl.NumberFormat("en-PH", { style: "currency", currency: "PHP" });
  function updateTotal() {
    const out = field("allow_total"), list = field("allow_list");
    if (!out || !list) return;
    const daysPerMonth = (Number(factor && factor.value) || 261) / 12;
    const perMonth = { "Monthly": 1, "Semi-Monthly": 2, "Daily": daysPerMonth };
    let total = 0, taxable = 0, rows = 0, hasDaily = false;
    list.querySelectorAll("[data-row]").forEach((row) => {
      const amt = num(row.querySelector("[data-allow-amount]").value);
      if (!(amt > 0)) return;
      const freq = row.querySelector("[data-allow-frequency]").value;
      if (freq === "Daily") hasDaily = true;
      const m = amt * (perMonth[freq] || 1);
      total += m; rows++;
      if (row.querySelector("[data-allow-taxable]").checked) taxable += m;
    });
    out.textContent = rows ? "About " + peso.format(total) + " a month" + (taxable ? " (" + peso.format(taxable) + " taxable)" : "") +
      (hasDaily ? ", daily ones counted as " + daysPerMonth.toFixed(2) + " days" : "") : "";
  }
  form.addEventListener("input", (e) => { if (e.target.closest("#allow_list")) updateTotal(); });
  form.addEventListener("change", (e) => { if (e.target.closest("#allow_list")) updateTotal(); });
  updateTotal();

  // ===================== Statutory rows: dim the amounts when a deduction does not apply
  form.querySelectorAll("[data-stat-toggle]").forEach((box) => {
    const row = box.closest("[data-stat-row]");
    const sync = () => {
      row.classList.toggle("is-off", !box.checked);
      row.querySelectorAll('input:not([type="checkbox"])').forEach((i) => { i.readOnly = !box.checked; });
    };
    box.addEventListener("change", sync);
    sync();
  });

  // ===================== Focus the first field with an error (in the open tab)
  const visibleError = [...form.querySelectorAll('[aria-invalid="true"]')].find((el) => !el.closest("[hidden]"));
  if (visibleError) visibleError.focus();
})();
