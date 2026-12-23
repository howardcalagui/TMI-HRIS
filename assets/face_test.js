/* face_test.php: run saved-photo, camera and upload tests; the server compares and ranks. */
(() => {
  "use strict";
  const panel = document.getElementById("ftPanel");
  if (!panel || !document.getElementById("ftEngine")) return;
  const $ = (id) => document.getElementById(id);
  const csrf = panel.dataset.csrf, employeeId = Number(panel.dataset.employee), name = panel.dataset.name;
  const engine = $("ftEngine"), engineText = $("ftEngineText");
  const setEngine = (state, text) => { engine.dataset.state = state; engineText.textContent = text; };
  const log = [];
  let busy = false, stream = null;

  async function ensureEngine() {
    setEngine("loading", "Loading the face engine…");
    const b = await FaceKit.load((t) => setEngine("loading", t));
    setEngine("ready", "Face engine ready (" + ({ webgl: "graphics card", wasm: "WebAssembly", cpu: "processor" }[b] || b) + ")");
  }

  // ---- Tabs
  panel.querySelectorAll(".seg__btn").forEach((b) => b.addEventListener("click", () => {
    panel.querySelectorAll(".seg__btn").forEach((x) => x.setAttribute("aria-selected", String(x === b)));
    panel.querySelectorAll(".ft-mode").forEach((m) => { m.hidden = m.dataset.mode !== b.dataset.mode; });
    if (b.dataset.mode !== "camera") stopCamera();
  }));

  // ---- One test: analyze the input, ask the server
  async function runTest(input, source, label) {
    const r = await FaceKit.analyze(input, 0.5);
    if (!r.descriptor) return record({ source, label, error: r.error || "No face found" });
    const res = await fetch("face_test.php?action=compare", {
      method: "POST", credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf, Accept: "application/json" },
      body: JSON.stringify({ employee_id: employeeId, descriptor: r.descriptor, source }),
    });
    const body = await res.json().catch(() => ({ ok: false, message: "Unexpected answer (" + res.status + ")" }));
    if (!body.ok) return record({ source, label, error: body.message });
    return record({ source, label, ...body, faces: r.faces });
  }

  function record(t) {
    t.n = log.length + 1;
    log.push(t);
    showLast(t);
    renderLog();
    return t;
  }

  function el(tag, cls, text) { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }

  function showLast(t) {
    const box = $("ftLast");
    box.hidden = false;
    box.innerHTML = "";
    box.className = "ft-last " + (t.error ? "is-error" : t.match ? "is-match" : "is-nomatch");
    if (t.error) { box.appendChild(el("p", "ft-last__title", t.label + ": " + t.error)); return; }
    const head = el("div", "ft-last__head");
    const ring = el("div", "ft-ring"); ring.style.setProperty("--p", t.score); ring.appendChild(el("span", null, String(t.score)));
    head.appendChild(ring);
    const txt = el("div");
    txt.appendChild(el("p", "ft-last__title", t.match ? "Match — this is " + name : "No match — not recognized as " + name));
    txt.appendChild(el("p", "ft-last__meta", t.label + " · distance " + t.distance.toFixed(3) + " (match ≤ " + t.threshold.toFixed(2) + ")" + (t.faces > 1 ? " · more than one face in the picture" : "")
      + (t.own_photos ? " · own enrollment photos agreeing: " + t.own_photos : "")));
    if (t.why) txt.appendChild(el("p", "ft-last__meta", "Why not: " + t.why));
    head.appendChild(txt);
    box.appendChild(head);
    if (t.ranking && t.ranking.length) {
      const ol = el("ol", "ft-rank");
      t.ranking.slice(0, 3).forEach((r) => {
        const li = el("li", r.match ? "is-match" : "");
        li.appendChild(el("span", null, r.name + " (" + r.employee_no + ")"));
        li.appendChild(el("strong", null, r.score + " · " + r.distance.toFixed(3)));
        ol.appendChild(li);
      });
      box.appendChild(el("p", "ft-last__meta mt-2", "Closest enrolled faces (1:N search):"));
      box.appendChild(ol);
    }
  }

  function renderLog() {
    $("ftLogWrap").hidden = false; $("ftSummary").hidden = false;
    const tb = $("ftLog");
    tb.innerHTML = "";
    log.slice().reverse().forEach((t) => {
      const tr = el("tr");
      tr.appendChild(el("td", null, String(t.n)));
      tr.appendChild(el("td", null, t.label));
      tr.appendChild(el("td", null, t.error ? "—" : String(t.score)));
      tr.appendChild(el("td", null, t.error ? "—" : t.distance.toFixed(3)));
      const res = el("td"); const chip = el("span", "chip " + (t.error ? "chip--muted" : t.match ? "chip--enrolled" : "chip--consent"), t.error ? t.error : t.match ? "Match" : "No match");
      res.appendChild(chip); tr.appendChild(res);
      const top = t.ranking && t.ranking[0];
      tr.appendChild(el("td", "col-opt", t.error || !top ? "—" : top.name + (top.match ? "" : " (below threshold)")));
      tb.appendChild(tr);
    });
    const ok = log.filter((t) => !t.error);
    $("sumN").textContent = String(log.length);
    $("sumMatch").textContent = ok.filter((t) => t.match).length + " of " + ok.length;
    $("sumAvg").textContent = ok.length ? String(Math.round(ok.reduce((a, t) => a + t.score, 0) / ok.length)) : "—";
    if (ok.length) {
      const d = ok.map((t) => t.distance);
      $("sumRange").textContent = Math.min(...d).toFixed(3) + " / " + Math.max(...d).toFixed(3);
    }
  }

  async function guard(fn, button) {
    if (busy) return;
    busy = true; if (button) button.disabled = true;
    try { await ensureEngine(); await fn(); }
    catch (e) { setEngine("error", e.message || "Something went wrong"); }
    finally { busy = false; if (button) button.disabled = false; }
  }

  // ---- Saved photos
  const savedBtn = $("ftSaved");
  if (savedBtn) savedBtn.addEventListener("click", () => guard(async () => {
    const ids = JSON.parse(savedBtn.dataset.photos || "[]");
    for (let i = 0; i < ids.length; i++) {
      const img = await FaceKit.loadImage("private_file.php?doc=" + ids[i]);
      await runTest(img, "saved", "Saved photo " + (i + 1));
    }
  }, savedBtn));

  // ---- Camera
  const video = $("ftVideo"), camMsg = $("ftCamMsg"), camStart = $("ftCamStart"), camTest = $("ftCamTest");
  function stopCamera() {
    if (stream) stream.getTracks().forEach((t) => t.stop());
    stream = null; if (camTest) camTest.disabled = true; if (camMsg) { camMsg.hidden = false; camMsg.textContent = "Camera off"; }
  }
  if (camStart) camStart.addEventListener("click", async () => {
    try {
      camMsg.textContent = "Starting camera…";
      stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "user", width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
      video.srcObject = stream; await video.play();
      camMsg.hidden = true; camTest.disabled = false;
      ensureEngine().catch((e) => setEngine("error", e.message));
    } catch (e) { camMsg.textContent = "Camera not available: allow camera access (needs localhost or https)."; }
  });
  if (camTest) camTest.addEventListener("click", () => guard(async () => {
    const c = document.createElement("canvas");
    c.width = video.videoWidth; c.height = video.videoHeight;
    c.getContext("2d").drawImage(video, 0, 0);
    await runTest(c, "camera", "Camera " + new Date().toLocaleTimeString());
  }, camTest));
  window.addEventListener("pagehide", stopCamera);

  // ---- Upload
  const files = $("ftFiles");
  if (files) files.addEventListener("change", () => guard(async () => {
    for (const f of files.files) {
      const img = new Image();
      img.src = URL.createObjectURL(f);
      try { await img.decode(); } catch (e) { record({ source: "upload", label: f.name, error: "Not an image" }); continue; }
      await runTest(img, "upload", f.name);
    }
    files.value = "";
  }));
  // Load the engine right away (about 12 MB the first time, then cached) so tests start immediately
  if (savedBtn || camStart || files) ensureEngine().catch((e) => setEngine("error", e.message || "The face engine could not start"));
})();
