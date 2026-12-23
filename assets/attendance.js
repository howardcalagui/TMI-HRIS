/* attendance.php: live clock and hour counters, charts, and one step of the time cycle (selfie + GPS + face check). */
(() => {
  "use strict";
  const $ = (id) => document.getElementById(id);
  const root = $("att");
  if (!root) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const css = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

  // ---- Live clock (Manila time) and the open segment's running hours
  const clock = $("liveClock");
  const fmtClock = new Intl.DateTimeFormat("en-GB", { hour: "2-digit", minute: "2-digit", second: "2-digit", hour12: false, timeZone: "Asia/Manila" });
  const hm = (m) => (m <= 0 ? "0h" : (Math.floor(m / 60) ? Math.floor(m / 60) + "h " : "") + (m % 60) + "m");
  const running = root.dataset.running, since = root.dataset.openSince ? new Date(root.dataset.openSince) : null;
  const base = JSON.parse(root.dataset.base || "{}");
  const skew = (Number(root.dataset.now) || Date.now()) - Date.now();          // server time is official
  const clipFrom = root.dataset.clipFrom ? new Date(root.dataset.clipFrom).getTime() : null;
  const clipTo = root.dataset.clipTo ? new Date(root.dataset.clipTo).getTime() : null;
  function tick() {
    const now = Date.now() + skew;
    if (clock) clock.textContent = fmtClock.format(new Date(now));
    if (running && since) {
      // Inside the scheduled half only (arriving early or staying late is not regular time), like the server
      const from = clipFrom ? Math.max(since.getTime(), clipFrom) : since.getTime();
      const to = clipTo ? Math.min(now, clipTo) : now;
      const seg = Math.max(0, Math.floor((to - from) / 60000));
      const v = { am: base.am, pm: base.pm, ot: base.ot }; v[running] = seg;
      const reg = v.am + v.pm, tot = reg + v.ot;
      const set = (id, val) => { const e = $(id); if (e) e.textContent = hm(val); };
      set("seg-" + running, seg); set("regNow", reg); set("otNow", v.ot); set("totalNow", tot);
      set("sumReg", reg); set("sumOt", v.ot); set("sumTot", tot);
    }
  }
  tick(); setInterval(tick, 1000);

  // ---- Charts (colors follow the theme)
  const dataEl = $("attData");
  if (dataEl && window.Chart) {
    const d = JSON.parse(dataEl.textContent);
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.defaults.color = css("--ink-soft") || "#64748b";
    const grid = css("--line") || "#e5e9f2";
    const labels = Object.keys(d.dist), values = Object.values(d.dist), empty = values.every((v) => v === 0);
    new Chart($("chartDist"), {
      type: "doughnut",
      data: { labels: empty ? ["No records yet"] : labels,
              datasets: [{ data: empty ? [1] : values, borderWidth: 0, backgroundColor: empty ? [grid] : ["#16a34a", "#f59e0b", "#8b5cf6", "#ef4444"] }] },
      options: { cutout: "70%", maintainAspectRatio: false,
                 plugins: { legend: { position: "bottom", labels: { usePointStyle: true, boxWidth: 8, padding: 14 } }, tooltip: { enabled: !empty } } },
    });
    new Chart($("chartWeek"), {
      type: "bar",
      data: { labels: d.week.map((w) => w.label), datasets: [
        { label: "Regular", data: d.week.map((w) => w.regular), backgroundColor: css("--accent") || "#2563eb", borderRadius: 6, maxBarThickness: 32, stack: "h" },
        { label: "Overtime", data: d.week.map((w) => w.ot), backgroundColor: "#8b5cf6", borderRadius: 6, maxBarThickness: 32, stack: "h" } ] },
      options: { maintainAspectRatio: false,
                 plugins: { legend: { position: "bottom", labels: { usePointStyle: true, boxWidth: 8 } },
                            tooltip: { callbacks: { title: (i) => d.week[i[0].dataIndex].date, label: (i) => i.dataset.label + ": " + i.raw + " h" } } },
                 scales: { y: { stacked: true, beginAtZero: true, suggestedMax: 10, grid: { color: grid } }, x: { stacked: true, grid: { display: false } } } },
    });
  }

  // ---- One step of the cycle
  const start = $("attStart");
  if (!start) return;
  const step = Number(start.dataset.step);
  const enrolled = root.dataset.enrolled === "1" && !!window.FaceKit;
  const panel = $("camPanel"), video = $("camVideo"), shot = $("camShot"), canvas = $("camCanvas"), msg = $("camMsg");
  const btnCapture = $("camCapture"), btnRetake = $("camRetake"), btnConfirm = $("camConfirm"), btnCancel = $("camCancel");
  const geoBox = $("geoMsg"), geoMsg = geoBox.querySelector("span"), faceBox = $("faceMsg"), faceMsg = faceBox ? faceBox.querySelector("span") : null;
  const result = $("attResult");
  let stream = null, blob = null, geo = null, geoWatch = null, busy = false, face = null;

  const show = (el, on) => { if (el) el.hidden = !on; };
  const state = (el, s) => { if (el) el.dataset.state = s; };
  function notice(ok, text) {
    result.innerHTML = "";
    const div = document.createElement("div");
    div.className = "alert " + (ok ? "alert--ok" : "alert--bad") + " mt-4";
    div.textContent = text;
    result.appendChild(div);
  }
  const uuid = () => (crypto.randomUUID ? crypto.randomUUID()
    : "10000000-1000-4000-8000-100000000000".replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4)).toString(16)));

  function stopAll() {
    if (stream) stream.getTracks().forEach((t) => t.stop());
    stream = null;
    if (geoWatch !== null && navigator.geolocation) navigator.geolocation.clearWatch(geoWatch);
    geoWatch = null;
  }

  function watchLocation() {
    if (!navigator.geolocation) { geoMsg.textContent = "Location is not available on this device — the record will be flagged."; state(geoBox, "bad"); return; }
    geoWatch = navigator.geolocation.watchPosition((pos) => {
      if (!geo || pos.coords.accuracy < geo.accuracy) geo = { lat: pos.coords.latitude, lng: pos.coords.longitude, accuracy: pos.coords.accuracy };
      geoMsg.textContent = "Location found · accuracy " + Math.round(geo.accuracy) + " m";
      state(geoBox, geo.accuracy > 100 ? "warn" : "ok");
    }, (err) => {
      geoMsg.textContent = err.code === 1 ? "Location blocked — allow it in the browser, or the record will be flagged." : "Location not available yet…";
      state(geoBox, "bad");
    }, { enableHighAccuracy: true, maximumAge: 0, timeout: 20000 });
  }

  async function openCamera() {
    show(start, false); show(panel, true); result.innerHTML = "";
    show(btnCapture, true); show(btnRetake, false); show(btnConfirm, false); btnCapture.disabled = true;
    show(shot, false); show(video, true); show($("camGuide"), true);
    msg.textContent = "Starting camera…"; show(msg, true);
    watchLocation();
    if (enrolled) {
      faceMsg.textContent = "Loading face check…";
      FaceKit.load().then(() => { if (!face) faceMsg.textContent = "Face check ready"; })
        .catch(() => { faceMsg.textContent = "Face check unavailable — HR will review the selfie"; state(faceBox, "warn"); });
    }
    try {
      stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "user", width: { ideal: 1280 }, height: { ideal: 960 } }, audio: false });
      video.srcObject = stream;
      await video.play();
      show(msg, false);
      btnCapture.disabled = false;
    } catch (e) {
      msg.textContent = location.protocol === "http:" && !["localhost", "127.0.0.1"].includes(location.hostname)
        ? "The camera needs https:// (or localhost)." : "Camera not available. Allow camera access and try again.";
    }
  }

  // ---- Liveness (anti-photo): a challenge chosen by the server — blink, or turn the head — followed on the live video.
  // The server re-checks the measurements; a photo or screen cannot blink, and tilting a flat picture does not change the
  // nose-to-eyes ratio a real head turn changes. Not confirmed → the punch is flagged for HR (or refused in "block" mode).
  let live = null, liveBlob = null, liveMode = "off";
  async function runLiveness() {
    live = null; liveBlob = null;
    let ch;
    try { ch = await (await fetch("attendance_punch.php?liveness=1", { headers: { Accept: "application/json" }, credentials: "same-origin" })).json(); }
    catch (e) { return; }                                         // server unreachable: the punch itself will report it
    liveMode = ch.mode || "off";
    if (!ch.ok || liveMode === "off" || !ch.nonce) return;
    show(msg, true); msg.classList.add("cam__msg--challenge");
    faceMsg.textContent = "Live check: " + ch.prompt.toLowerCase(); state(faceBox, "");
    const r = await FaceKit.liveness(video, ch, (prompt, left) => { msg.textContent = prompt + " · " + left + " s"; });
    msg.classList.remove("cam__msg--challenge"); show(msg, false);
    live = r.payload; liveBlob = r.frame;
  }

  async function capture() {
    if (!video.videoWidth) return;
    btnCapture.disabled = true;
    if (enrolled) {
      try { await runLiveness(); } catch (e) { live = null; }
    }
    const w = Math.min(960, video.videoWidth), h = Math.round(w * video.videoHeight / video.videoWidth);
    canvas.width = w; canvas.height = h;
    canvas.getContext("2d").drawImage(video, 0, 0, w, h);
    blob = await new Promise((res) => canvas.toBlob(res, "image/jpeg", 0.88));
    shot.src = URL.createObjectURL(blob);
    show(shot, true); show(video, false); show($("camGuide"), false);
    show(btnCapture, false); show(btnRetake, true); show(btnConfirm, true);
    face = null;
    if (enrolled) {
      btnConfirm.disabled = true;
      faceMsg.textContent = "Checking your face…"; state(faceBox, "");
      try {
        await FaceKit.load();
        const r = await FaceKit.analyze(canvas, 0.5);
        face = r.descriptor ? { descriptor: r.descriptor, score: r.score, faces: r.faces } : { error: r.error || "No face found" };
        if (!r.descriptor) { faceMsg.textContent = "No face detected — retake facing the camera, or it will be flagged"; state(faceBox, "bad"); }
        else if (r.faces > 1) { faceMsg.textContent = "More than one face — only you should be in the picture"; state(faceBox, "warn"); }
        else { faceMsg.textContent = "Face detected — it is matched when you confirm"; state(faceBox, "ok"); }
        if (live && !live.passed) {
          faceMsg.textContent = liveMode === "block" ? "Live face not confirmed — tap Retake and follow the instruction" : "Live face not confirmed — you can retake, or confirm and HR will review it";
          state(faceBox, liveMode === "block" ? "bad" : "warn");
        } else if (live && live.passed && r.descriptor && r.faces === 1) faceMsg.textContent = "Live face confirmed — it is matched when you confirm";
      } catch (e) {
        face = { error: "Face check unavailable" };
        faceMsg.textContent = "Face check unavailable — HR will review the selfie"; state(faceBox, "warn");
      }
      btnConfirm.disabled = !!(live && !live.passed && liveMode === "block");
    }
  }

  async function confirmPunch() {
    if (busy || !blob) return;
    busy = true; btnConfirm.disabled = true; btnRetake.disabled = true;
    const fd = new FormData();
    fd.append("csrf_token", csrf);
    fd.append("step", String(step));
    fd.append("client_uuid", uuid());
    fd.append("device_time", new Date().toISOString());
    fd.append("photo", blob, "selfie.jpg");
    if (geo) { fd.append("lat", geo.lat); fd.append("lng", geo.lng); fd.append("accuracy", geo.accuracy); }
    if (face) fd.append("face", JSON.stringify(face));
    if (live) fd.append("liveness", JSON.stringify(live));
    if (live && liveBlob) fd.append("live_frame", liveBlob, "live.jpg");
    try {
      const res = await fetch("attendance_punch.php", { method: "POST", body: fd, headers: { Accept: "application/json" } });
      const body = await res.json().catch(() => ({ ok: false, message: "Unexpected answer from the server (" + res.status + ")." }));
      if (!body.ok) throw new Error(body.message || "Not saved.");
      stopAll();
      notice(!(body.punch && body.punch.status === "flagged"), body.message + (body.punch && body.punch.face && enrolled ? " " + body.punch.face + "." : ""));
      show(panel, false);
      setTimeout(() => window.location.reload(), 1800);    // refresh the record, totals and the next step
    } catch (e) {
      notice(false, e.message || "Not saved. Check your connection and try again.");
      btnConfirm.disabled = false; btnRetake.disabled = false; busy = false;
    }
  }

  start.addEventListener("click", openCamera);
  btnCapture.addEventListener("click", capture);
  btnRetake.addEventListener("click", () => {
    blob = null; face = null; live = null; liveBlob = null; show(shot, false); show(video, true); show($("camGuide"), true);
    show(btnRetake, false); show(btnConfirm, false); show(btnCapture, true); btnCapture.disabled = false;
    if (faceMsg) { faceMsg.textContent = "Face check runs when you take the selfie"; state(faceBox, ""); }
  });
  btnConfirm.addEventListener("click", confirmPunch);
  btnCancel.addEventListener("click", () => { stopAll(); show(panel, false); show(start, true); result.innerHTML = ""; });
  window.addEventListener("pagehide", stopAll);
})();
