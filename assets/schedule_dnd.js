// Roster drag and drop (schedules.php): drag a shift / Rest / Clear chip, or a day, onto a day.
// Each drop is saved at once (POST op=cell_set with the page's CSRF token); the server re-renders the cell.
// Keyboard: focus a cell or chip and press C to pick its value, then focus other cells and press V (or Enter) to set it.
(() => {
  const table = document.getElementById("roster");
  if (!table) return;
  const csrf = table.dataset.csrf, company = table.dataset.company;
  let picked = null;
  const note = (msg, bad) => {
    let n = document.getElementById("rosterNote");
    if (!n) { n = document.createElement("p"); n.id = "rosterNote"; n.setAttribute("role", "status"); table.parentElement.before(n); }
    n.className = "note " + (bad ? "note--warn" : "note--ok"); n.textContent = msg;
    clearTimeout(n._t); n._t = setTimeout(() => n.remove(), 4000);
  };
  const save = async (cell, value) => {
    if (value === "" || value === undefined || value === null) { note("That day has no assigned schedule to copy.", true); return; }
    cell.classList.add("is-saving");
    const body = new URLSearchParams({ op: "cell_set", csrf_token: csrf, company_id: company, employee_id: cell.dataset.emp, date: cell.dataset.date, value: String(value) });
    try {
      const r = await fetch("schedules.php", { method: "POST", body, credentials: "same-origin", headers: { "X-Requested-With": "fetch" } });
      const j = await r.json();
      if (!j.ok) { note(j.error || "Not saved.", true); return; }
      cell.innerHTML = j.html;                       // server-rendered, escaped markup
      cell.dataset.value = value === "clear" ? "" : String(value);
      cell.classList.add("is-saved"); setTimeout(() => cell.classList.remove("is-saved"), 900);
    } catch (e) { note("Not saved — check the connection.", true); }
    finally { cell.classList.remove("is-saving"); }
  };
  const valueOf = (el) => el.dataset.value;
  document.querySelectorAll(".roster-chip, #roster .roster__cell").forEach((el) => {
    el.tabIndex = 0;
    el.addEventListener("dragstart", (e) => { e.dataTransfer.setData("text/plain", valueOf(el) || ""); e.dataTransfer.effectAllowed = "copy"; });
    el.addEventListener("keydown", (e) => {
      if (e.key === "c" || e.key === "C") { picked = valueOf(el); note(picked ? "Picked — focus a day and press V to set it." : "Nothing to pick on this day.", !picked); }
      if ((e.key === "v" || e.key === "V" || e.key === "Enter") && el.matches(".roster__cell") && picked) { e.preventDefault(); save(el, picked); }
    });
  });
  table.querySelectorAll(".roster__cell").forEach((cell) => {
    cell.addEventListener("dragover", (e) => { e.preventDefault(); cell.classList.add("is-over"); });
    cell.addEventListener("dragleave", () => cell.classList.remove("is-over"));
    cell.addEventListener("drop", (e) => { e.preventDefault(); cell.classList.remove("is-over"); save(cell, e.dataTransfer.getData("text/plain")); });
  });
})();
