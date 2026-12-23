/* face_service.php: analyze each waiting employee's 10 photos in the browser, send the descriptors, show the outcome. */
(() => {
  "use strict";
  const panel = document.getElementById("fsPanel");
  if (!panel) return;
  const csrf = panel.dataset.csrf;
  const engine = document.getElementById("fsEngine"), engineText = document.getElementById("fsEngineText");
  const setEngine = (state, text) => { engine.dataset.state = state; engineText.textContent = text; };
  let busy = false;

  async function ensureEngine() {
    setEngine("loading", "Loading the face engine…");
    const backend = await FaceKit.load((t) => setEngine("loading", t));
    setEngine("ready", "Face engine ready (" + ({ webgl: "graphics card", wasm: "WebAssembly", cpu: "processor — slower" }[backend] || backend) + ").");
  }

  function photoState(li, cls, text) {
    li.classList.remove("is-ok", "is-bad", "is-busy");
    if (cls) li.classList.add(cls);
    li.querySelector(".fs-photo__result").textContent = text;
  }

  async function processItem(item) {
    const btn = item.querySelector(".fs-run");
    const out = item.querySelector(".fs-item__result");
    btn.disabled = true;
    out.className = "fs-item__result";
    out.textContent = "";
    const photos = {};
    try {
      await ensureEngine();
      for (const li of item.querySelectorAll(".fs-photo")) {
        const id = li.dataset.doc;
        photoState(li, "is-busy", "Analyzing…");
        try {
          const img = await FaceKit.loadImage("private_file.php?doc=" + id);
          const r = await FaceKit.analyze(img, 0.5);
          if (!r.descriptor) { photos[id] = { error: r.error || "No face found" }; photoState(li, "is-bad", "No face found"); continue; }
          if (r.faces > 1) { photos[id] = { error: "More than one face in the photo", faces: r.faces }; photoState(li, "is-bad", "2+ faces"); continue; }
          if (r.relSize < 0.12) { photos[id] = { error: "Face too small — move closer to the camera" }; photoState(li, "is-bad", "Too far"); continue; }
          photos[id] = { descriptor: r.descriptor, score: r.score, faces: r.faces };
          photoState(li, "is-busy", "Face " + Math.round(r.score * 100) + "%");
        } catch (e) {
          photos[id] = { error: "Could not read the photo" };
          photoState(li, "is-bad", "Unreadable");
        }
      }
      const send = async (confirmDifferent) => {
        const res = await fetch("face_service.php?action=save", {
          method: "POST", credentials: "same-origin",
          headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf, Accept: "application/json" },
          body: JSON.stringify({ employee_id: Number(item.dataset.employee), photos, confirm_different: !!confirmDifferent }),
        });
        return res.json().catch(() => ({ ok: false, message: "Unexpected answer from the server (" + res.status + ")." }));
      };
      const show = (body) => {
        Object.entries(body.photos || {}).forEach(([id, p]) => {
          const li = item.querySelector('.fs-photo[data-doc="' + id + '"]');
          if (li) photoState(li, p.accepted ? "is-ok" : "is-bad", p.accepted ? "Used" : (p.reason || "Not used"));
        });
        out.className = "fs-item__result " + (body.ok ? "is-ok" : "is-bad");
        out.textContent = body.message || (body.ok ? "Enrolled." : "Not enrolled.");
        const link = (cls, href, text) => {
          const a = document.createElement("a");
          a.className = "btn btn--sm " + cls; a.href = href; a.textContent = text;
          out.appendChild(document.createTextNode(" ")); out.appendChild(a);
          return a;
        };
        if (body.ok) {
          item.classList.add("is-done");
          btn.hidden = true;
          link("btn--primary", "face_test.php?employee=" + item.dataset.employee, "Test accuracy");
        } else if (body.confirm) {
          // Looks like someone already enrolled: show that person's photos so HR can compare, then decide
          btn.hidden = true;
          const dup = body.duplicate || {};
          if (dup.photos && dup.photos.length) {
            const box = document.createElement("div");
            box.className = "fs-compare";
            const lab = document.createElement("span");
            lab.className = "fs-compare__label";
            lab.textContent = "Enrolled photos of " + dup.name + " (" + dup.employee_no + ") — compare with the photos above:";
            box.appendChild(lab);
            dup.photos.forEach((id) => {
              const img = document.createElement("img");
              img.src = "private_file.php?doc=" + encodeURIComponent(id); img.alt = "Enrolled photo of " + dup.name; img.loading = "lazy";
              box.appendChild(img);
            });
            out.appendChild(box);
          }
          const yes = document.createElement("button");
          yes.type = "button"; yes.className = "btn btn--ghost btn--sm"; yes.dataset.noIcon = "";
          yes.textContent = "They are different people — enroll";
          out.appendChild(document.createTextNode(" ")); out.appendChild(yes);
          link("btn--ghost", "enroll.php?employee=" + item.dataset.employee, "Retake instead");
          yes.addEventListener("click", async () => {
            yes.disabled = true;
            show(await send(true).catch(() => ({ ok: false, message: "No connection to the server. Try again." })));
          });
        } else {
          btn.hidden = true;   // the batch is closed; a new enrollment is needed
          link("btn--ghost", "enroll.php?employee=" + item.dataset.employee, "Re-enroll");
        }
      };
      const body = await send(false);
      show(body);
      return body.ok;
    } catch (e) {
      setEngine("error", e.message || "The face engine could not start.");
      out.classList.add("is-bad");
      out.textContent = (e.message || "Processing failed") + " Try again.";
      btn.disabled = false;
      return false;
    }
  }

  panel.querySelectorAll(".fs-item").forEach((item) => {
    item.querySelector(".fs-run").addEventListener("click", async () => {
      if (busy) return;
      busy = true;
      try { await processItem(item); } finally { busy = false; }
    });
  });
  const all = document.getElementById("fsAll");
  if (all) all.addEventListener("click", async () => {
    if (busy) return;
    busy = true; all.disabled = true;
    let ok = 0, n = 0;
    try {
      for (const item of panel.querySelectorAll(".fs-item:not(.is-done)")) {
        if (item.querySelector(".fs-run").hidden) continue;
        n++; if (await processItem(item)) ok++;
      }
      setEngine("ready", "Done: " + ok + " of " + n + " enrolled.");
    } finally { busy = false; all.disabled = false; }
  });
})();

/* Clickable filters for the Enrollment check: chips above the table and the stat cards (data-check-filter).
   all | ok | similar | reenroll | clash | working (ok + similar) | flagged (clash + re-enroll). */
(() => {
  const table = document.getElementById("checkTable");
  const chips = document.querySelectorAll("#checkFilters [data-check-filter]");
  const apply = (f) => {
    chips.forEach((c) => c.classList.toggle("is-active", c.dataset.checkFilter === f
      || (f === "working" && ["ok", "similar"].includes(c.dataset.checkFilter))
      || (f === "flagged" && ["clash", "reenroll"].includes(c.dataset.checkFilter))));
    if (!table) return;
    const term = f === "all" ? "" : "st-" + f;
    try {
      const api = new window.DataTable.Api(table);
      api.column(1).search(term).draw();
      return;
    } catch (e) { /* plain table (no DataTables): filter rows directly */ }
    table.querySelectorAll("tbody tr").forEach((tr) => {
      const cell = tr.cells[1];
      tr.hidden = !!term && !(cell && (cell.dataset.search || "").split(" ").includes(term));
    });
  };
  document.addEventListener("click", (e) => {
    const t = e.target.closest("[data-check-filter]");
    if (!t) return;
    apply(t.dataset.checkFilter);
    if (t.tagName === "A") {   // stat card: scroll to the table
      e.preventDefault();
      document.getElementById("check")?.scrollIntoView({ behavior: "smooth", block: "start" });
      history.replaceState(null, "", "#check");
    }
  });
  // Opening a "Need a retake" or audit item from a link (#retake) scrolls there; stat cards are plain anchors
})();
