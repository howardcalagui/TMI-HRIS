/*
 * Attendance kiosk (kiosk.php): camera → face found → who is it (server, 1:N) → show the next step →
 * confirm (automatic after 3 s, a tap for overtime) → fresh face capture → saved (server re-checks 1:1).
 */
(() => {
  "use strict";
  const $ = (id) => document.getElementById(id);
  const root = $("kiosk");
  if (!root) return;
  const video = $("kVideo"), canvas = $("kCanvas"), camMsg = $("kCamMsg"), ring = $("kRing"), engine = $("kEngine");
  const panes = { idle: $("kIdle"), match: $("kMatch"), result: $("kResult") };
  const MIN_SIZE = 0.16;      // face width / frame width: close enough to the kiosk
  const MIN_SCORE = 0.8;
  const AUTO_SECONDS = 3;
  let state = "loading";      // loading | idle | busy | match | saving | result
  const FRAMES = 3;           // consecutive good frames sent together; the server needs them all to agree
  let frames = [];
  let cooldownUntil = 0, match = null, countdown = null, matchTimer = null, resultTimer = null, wakeLock = null;
  const recent = [];

  const show = (name) => Object.entries(panes).forEach(([k, el]) => { el.hidden = k !== name; });
  // Scanning screen: one call sets the status pill, the circle colour, the big title and the hint line
  const cam = $("kCam"), titleEl = $("kTitle"), hintEl = $("kHint");
  const SCAN = {   // ring class → [data-scan state, title, hint]
    "":             ["idle",      "Face scanning",        "Please position your face in front of the camera"],
    "is-seeing":    ["seeing",    "Face scanning",        "Please position your face in front of the camera"],
    "is-busy":      ["busy",      "Verifying",            "Checking your face — please hold still"],
    "is-challenge": ["challenge", "Liveness check",       "Follow the instruction so we know it is really you"],
    "is-ok":        ["ok",        "Identity confirmed",   "Confirm your time record on the screen"],
    "is-warn":      ["warn",      "Please try again",     "Please position your face in front of the camera"],
  };
  const setCam = (text, cls, title, hint) => {
    const s = SCAN[cls || ""] || SCAN[""];
    camMsg.textContent = text;
    ring.className = "kiosk__ring" + (cls ? " " + cls : "");
    root.dataset.scan = s[0];
    titleEl.textContent = title || s[1];
    hintEl.textContent = hint || s[2];
  };
  const setProgress = (n) => cam.style.setProperty("--p", String(Math.max(0, Math.min(1, n))));
  const setEngine = (text, ok) => { $("kEngineTxt").textContent = text; engine.classList.toggle("is-ok", !!ok); engine.classList.toggle("is-bad", ok === false); };
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

  /* ---------- clock, full screen, keep the screen on ---------- */
  // The server's clock and time zone are the official time (the kiosk PC's clock may be wrong)
  const offset = (Number(root.dataset.now) || Date.now()) - Date.now();
  const tz = root.dataset.tz || undefined;
  const now = () => new Date(Date.now() + offset);
  const hourNow = () => Number(new Intl.DateTimeFormat("en-US", { hour: "numeric", hourCycle: "h23", timeZone: tz }).format(now()));
  const tickClock = () => {
    const d = now();
    const t = d.toLocaleTimeString("en-US", { hour: "2-digit", minute: "2-digit", second: "2-digit", hour12: true, timeZone: tz });
    $("kClock").textContent = t.replace(/\s?[AP]M$/, "");
    $("kAmPm").textContent = /PM$/.test(t) ? "PM" : "AM";
    $("kDate").textContent = d.toLocaleDateString("en-US", { weekday: "long", month: "long", day: "numeric", year: "numeric", timeZone: tz });
  };
  tickClock(); setInterval(tickClock, 1000);
  $("kFull").addEventListener("click", () => {
    if (document.fullscreenElement) document.exitFullscreen(); else document.documentElement.requestFullscreen?.().catch(() => {});
  });
  const keepAwake = async () => { try { if ("wakeLock" in navigator && !wakeLock) { wakeLock = await navigator.wakeLock.request("screen"); wakeLock.addEventListener("release", () => { wakeLock = null; }); } } catch (e) { /* not supported */ } };
  document.addEventListener("visibilitychange", () => { if (!document.hidden) keepAwake(); });

  /* ---------- server calls ---------- */
  async function api(action, body, json) {
    const res = await fetch("kiosk_api.php?action=" + action, {
      method: "POST", credentials: "same-origin", body,
      headers: json ? { "X-Kiosk": "1", "Content-Type": "application/json" } : { "X-Kiosk": "1" },
    });
    let data = {};
    try { data = await res.json(); } catch (e) { data = { ok: false, message: "The server did not answer properly (" + res.status + ")." }; }
    if (res.status === 401 && data.code === "unregistered") { location.reload(); }
    return data;
  }

  /* ---------- heartbeat: tells Kiosk devices this screen is on, even when nobody punches ---------- */
  const HEARTBEAT_MS = 120000;
  setInterval(() => { if (navigator.onLine !== false) api("ping", "", false).catch(() => {}); }, HEARTBEAT_MS);

  /* ---------- idle: watch for a face ---------- */
  async function loop() {
    if (state === "idle" && !document.hidden && video.readyState >= 2 && Date.now() >= cooldownUntil) {
      state = "busy";
      try {
        const r = await FaceKit.analyze(video, 0.6);
        if (!r.faces) { frames = []; setProgress(0); setCam("Waiting for employee"); }
        else if (r.faces > 1) { frames = []; setProgress(0); setCam("One person at a time, please", "is-warn"); }
        else if (r.relSize < MIN_SIZE) { frames = []; setProgress(0); setCam("Come a little closer", "is-seeing"); }
        else if (r.score < MIN_SCORE) { frames = []; setProgress(0); setCam("Face the camera directly", "is-seeing"); }
        else if (frames.push(r.descriptor) >= FRAMES) { const send = frames; frames = []; setProgress(1); setCam("Checking…", "is-busy"); await identify(send); }
        else { setProgress(frames.length / FRAMES); setCam("Hold still…", "is-seeing"); }
      } catch (e) { setCam("Camera problem — " + e.message, "is-warn"); }
      if (state === "busy") state = "idle";
    }
    setTimeout(loop, state === "idle" ? 300 : 500);
  }

  async function identify(descriptors) {
    const data = await api("identify", JSON.stringify({ descriptors }), true).catch(() => ({ ok: false, message: "No connection to the server." }));
    if (!data.ok) {
      setProgress(0);
      setCam(data.message || "Not recognized.", "is-warn", "Not recognized");
      cooldownUntil = Date.now() + 2500;
      return;
    }
    showMatch(data);
  }

  /* ---------- identified ---------- */
  function showMatch(data) {
    match = data;
    const p = data.person;
    state = "match";
    setCam("Recognized", "is-ok", "Hello, " + (p.first_name || p.name) + "!");
    const av = $("kAvatar");
    // The photo URL needs the X-Kiosk header (an <img> cannot send it), so it is fetched and shown from memory
    av.textContent = p.initial;
    match.photoUrl = null;
    if (data.photo) {
      fetch(data.photo, { credentials: "same-origin", headers: { "X-Kiosk": "1" } })
        .then((r) => (r.ok ? r.blob() : null))
        .then((b) => {
          if (!b || match !== data) return;                 // another person in the meantime
          match.photoUrl = URL.createObjectURL(b);
          av.innerHTML = '<img src="' + match.photoUrl + '" alt="">';
        })
        .catch(() => {});
    }
    const h = hourNow();
    $("kHello").textContent = (h < 12 ? "Good morning" : h < 18 ? "Good afternoon" : "Good evening") + ",";
    $("kName").textContent = p.name;
    $("kMeta").textContent = p.employee_no + " · " + p.state;
    $("kSched").textContent = "Schedule: " + p.schedule + (p.late ? " · late today " + p.late : "");
    $("kToday").innerHTML = p.today.map((t) => "<li><span>" + esc(t.short) + "</span><strong>" + esc(t.time) + "</strong></li>").join("");
    const actions = $("kActions");
    actions.innerHTML = "";
    $("kCount").hidden = true;
    if (!p.steps.length) {
      result(true, "All done for today", p.first_name + ", your time record is complete. Total today: " + p.total + ".", "done");
      return;
    }
    p.steps.forEach((s, i) => {
      const b = document.createElement("button");
      b.type = "button";
      b.className = "btn btn--xl btn--block " + (s.optional ? "btn--outline-in" : s.dir === "in" ? "btn--in" : "btn--out");
      b.dataset.noIcon = "";
      b.innerHTML = '<span class="btn__label">' + esc(s.label) + "</span>";
      b.addEventListener("click", () => confirmStep(s.step));
      actions.appendChild(b);
      if (i === 0 && s.optional) {
        const note = document.createElement("p");
        note.className = "kactions__note";
        note.textContent = "Your regular day is complete (" + p.total + "). Tap only if you are starting overtime.";
        actions.prepend(note);
      }
    });
    show("match");
    revealPanel();
    clearTimeout(matchTimer);
    matchTimer = setTimeout(() => backToIdle(1500), 20000);
    const first = p.steps[0];
    if (p.steps.length === 1 && !first.optional) startCountdown(first.step);
  }

  function startCountdown(step) {
    let n = AUTO_SECONDS;
    $("kCountN").textContent = n;
    $("kCount").hidden = false;
    clearInterval(countdown);
    countdown = setInterval(() => {
      n -= 1;
      $("kCountN").textContent = n;
      if (n <= 0) { clearInterval(countdown); confirmStep(step); }
    }, 1000);
  }

  $("kNotMe").addEventListener("click", () => backToIdle(5000));

  async function confirmStep(step) {
    if (state !== "match" || !match) return;
    state = "saving";
    clearInterval(countdown); clearTimeout(matchTimer);
    $("kCount").hidden = true;
    $("kActions").querySelectorAll("button").forEach((b) => { b.disabled = true; });
    try {
      // Liveness (anti-photo): the challenge the server issued with the identification
      let live = null, liveFrame = null;
      if (match.liveness && match.liveness.nonce) {
        const r = await FaceKit.liveness(video, match.liveness, (prompt, left) => setCam(prompt + " · " + left + " s", "is-challenge"));
        live = r.payload; liveFrame = r.frame;
      }
      setCam("Saving…", "is-busy", "Saving your record");
      // A fresh picture: the person confirming must still be the person identified
      const w = video.videoWidth, h = video.videoHeight, scale = Math.min(1, 960 / w);
      canvas.width = Math.round(w * scale); canvas.height = Math.round(h * scale);
      canvas.getContext("2d").drawImage(video, 0, 0, canvas.width, canvas.height);
      const r = await FaceKit.analyze(canvas, 0.5);
      if (!r.descriptor || r.faces !== 1) { result(false, "Please look at the camera", "Your face was not clear on the photo. Try again.", "retry"); return; }
      const blob = await new Promise((ok) => canvas.toBlob(ok, "image/jpeg", 0.85));
      const fd = new FormData();
      fd.append("token", match.token);
      fd.append("step", String(step));
      fd.append("face", JSON.stringify({ descriptor: r.descriptor, score: r.score }));
      fd.append("photo", blob, "kiosk.jpg");
      if (live) fd.append("liveness", JSON.stringify(live));
      if (liveFrame) fd.append("live_frame", liveFrame, "live.jpg");
      const data = await api("punch", fd, false);
      if (data.ok) {
        recent.unshift({ name: match.person.name, label: data.label, time: data.time, dir: data.dir });
        recent.length = Math.min(recent.length, 6);
        drawRecent();
        result(true, data.label + " · " + data.time, data.message, data.dir, {
          name: match.person.name, first: match.person.first_name, initial: match.person.initial,
          photo: match.photoUrl || null, dir: data.dir, step: data.step, date: data.date, time: data.time,
        });
      } else {
        result(false, "Not recorded", data.message || "Please try again.", "retry");
      }
    } catch (e) {
      result(false, "Not recorded", "No connection to the server. Please try again.", "retry");
    }
  }

  function drawRecent() {
    $("kRecentWrap").hidden = !recent.length;
    $("kRecent").innerHTML = recent.map((x) => '<li class="is-' + esc(x.dir) + '"><strong>' + esc(x.name) + "</strong><span>" + esc(x.label) + "</span><em>" + esc(x.time) + "</em></li>").join("");
  }

  /* ---------- result ---------- */
  // A short personal line for each attendance step (1 AM in, 2 AM out, 3 PM in, 4 PM out, 5 OT in, 6 OT out)
  function greeting(step, first) {
    const lines = {
      1: "Good morning, " + first + "! Have a great day at work.",
      2: "Enjoy your lunch break, " + first + ".",
      3: "Welcome back, " + first + "!",
      4: "Thank you for today, " + first + ". Take care going home!",
      5: "Thank you for the extra time, " + first + ".",
      6: "Great work today, " + first + ". Get some rest!",
    };
    return lines[step] || "Thank you, " + first + "!";
  }

  function result(ok, title, msg, kind, who) {
    state = "result";
    // Employee photo, name, TIME IN / TIME OUT, recorded date and time, personal message — success only
    $("kResWho").hidden = !(ok && who);
    $("kResWhen").hidden = !(ok && who);
    $("kResGreet").hidden = !(ok && who);
    if (ok && who) {
      $("kResAvatar").innerHTML = who.photo ? '<img src="' + esc(who.photo) + '" alt="">' : esc(who.initial || "");
      $("kResName").textContent = who.name;
      const isIn = who.dir === "in";
      const badge = $("kResBadge");
      badge.textContent = isIn ? "TIME IN" : "TIME OUT";
      badge.className = "kresult__badge " + (isIn ? "is-in" : "is-out");
      $("kResWhen").textContent = (who.date || "") + " · " + (who.time || "");
      $("kResGreet").textContent = greeting(Number(who.step), who.first || who.name);
    }
    clearInterval(countdown); clearTimeout(matchTimer);
    const icon = $("kResIcon");
    icon.className = "kresult__icon " + (ok ? "is-ok" : "is-bad");
    icon.innerHTML = ok
      ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>'
      : '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
    $("kResTitle").textContent = title;
    $("kResMsg").textContent = msg;
    panes.result.dataset.kind = kind || "";
    show("result");
    setCam(ok ? "Thank you!" : "Try again", ok ? "is-ok" : "is-warn", ok ? "Attendance recorded" : "Not recorded",
           ok ? "Your time record has been saved" : "Please look at the camera and try again");
    revealPanel();
    clearTimeout(resultTimer);
    resultTimer = setTimeout(() => backToIdle(ok ? 4000 : 1000), ok ? 4500 : 3500);
  }

  function backToIdle(pause) {
    clearInterval(countdown); clearTimeout(matchTimer); clearTimeout(resultTimer);
    if (match && match.photoUrl) { const u = match.photoUrl; setTimeout(() => URL.revokeObjectURL(u), 1000); }
    match = null;
    frames = [];
    cooldownUntil = Date.now() + (pause || 0);
    show("idle");
    setProgress(0);
    setCam("Waiting for employee");
    state = "idle";
  }

  /* ---------- touch & keyboard ---------- */
  // Phones / portrait tablets: the panel sits under the camera, so bring it into view when it changes
  function revealPanel() {
    if (window.matchMedia("(max-width: 960px), (orientation: portrait) and (max-width: 1100px)").matches) {
      document.querySelector(".kiosk__panel")?.scrollIntoView({ behavior: "smooth", block: "nearest" });
    }
  }
  // Esc = "Not me / cancel" while a match is shown
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && state === "match") $("kNotMe")?.click();
  });
  // Tap the circle after "Not recognized" to scan again right away
  cam.addEventListener("click", () => {
    if (state === "idle" && Date.now() < cooldownUntil) { cooldownUntil = 0; frames = []; setProgress(0); setCam("Scanning again…", "is-seeing"); }
  });

  /* ---------- start ---------- */
  async function start() {
    show("idle");
    keepAwake();
    if (!navigator.mediaDevices?.getUserMedia) {
      setCam("This browser cannot use the camera. Open the kiosk on http://localhost or https://.", "is-warn");
      return;
    }
    try {
      video.srcObject = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "user", width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
      await video.play().catch(() => {});
      setEngine("Camera on · loading the face engine…");
    } catch (e) {
      setCam("Camera blocked — allow the camera for this site and reload.", "is-warn");
      setEngine("Camera not available", false);
      return;
    }
    try {
      const backend = await FaceKit.load((t) => setEngine(t));
      setEngine("Camera ready", true);
      engine.title = "Face engine ready" + (backend === "webgl" ? "" : " (" + backend + ")");
      setCam("Waiting for employee");
      state = "idle";
      loop();
    } catch (e) {
      setEngine("Face engine failed: " + e.message, false);
      setCam("The face engine could not start. Reload the page.", "is-warn");
    }
  }
  start();
})();
