/* =========================================================
   Face enrollment — client logic
   - Webcam / tablet camera with device picker
   - Live lighting + sharpness meters
   - 5 guided angles (+ optional extra rounds of 5), per-photo quality check, retake
   - Photo files instead of the camera (http:// page, no webcam, camera blocked): the same quality
     check on each file, converted to JPEG; the source is recorded with the enrollment
   - Submits to save_enrollment.php (or a built-in mock)
   ========================================================= */
(() => {
  "use strict";

  // ---------- Configuration (tune these with real test data) ----------
  const params = new URLSearchParams(location.search);
  const SERVER = window.ENROLL_CONFIG || {}; // set by the Laravel Blade view
  const CONFIG = {
    // Test mode is ON unless Laravel turns it off or you open the page with ?live=1
    mockApi: SERVER.mockApi ?? params.get("live") !== "1",
    enrollUrl: SERVER.enrollUrl || "/face/enroll",
    minBrightness: 60,     // mean luma 0-255
    maxBrightness: 200,
    minSharpness: 40,      // Laplacian variance on a 160x120 crop; tune per camera
    jpegQuality: 0.9,
    idealWidth: 1280,
    idealHeight: 720,
  };

  // Employees come from Laravel (window.EMPLOYEES); this sample list is only for test mode.
  const EMPLOYEES = window.EMPLOYEES || [
    { id: 101, no: "EMP-2026-0101", name: "Maria Santos", position: "HR Officer", dept: "Human Resources", branch: "Quezon City", consent: "2026-09-15", enrolled: null },
    { id: 102, no: "EMP-2026-0102", name: "Jose Dela Cruz", position: "Cashier", dept: "Operations", branch: "Makati", consent: "2026-09-20", enrolled: "2026-09-21" },
    { id: 103, no: "EMP-2026-0103", name: "Andrea Reyes", position: "Line Cook", dept: "Kitchen", branch: "Pasig", consent: null, enrolled: null },
  ];

  const BASE_POSES = [
    { name: "Front", text: "Look straight at the camera", dir: null },
    { name: "Slight left", text: "Turn your head slightly to your left", dir: "left" },
    { name: "Slight right", text: "Turn your head slightly to your right", dir: "right" },
    { name: "Chin up", text: "Lift your chin a little", dir: "up" },
    { name: "Chin down", text: "Lower your chin a little", dir: "down" },
  ];
  // Registration: the 5 angles once. Extra rounds of the same 5 angles are optional (up to MAX_ROUNDS) and make
  // the template steadier. `name` is what the server receives; `label` is what people see.
  const ORD = ["", "", "2nd", "3rd", "4th"];
  const MAX_ROUNDS = Math.max(1, Math.min(4, Number((window.ENROLL_CONFIG || {}).maxRounds) || 4));
  const buildPoses = (rounds) => Array.from({ length: rounds }, (_, r) => r + 1).flatMap((round) => BASE_POSES.map((p) => ({
    ...p, round,
    label: round === 1 ? p.name : `${p.name} (${ORD[round]})`,
    text: round === 1 ? p.text : `Round ${round} — ${p.text.charAt(0).toLowerCase()}${p.text.slice(1)}`,
  })));
  let POSES = buildPoses(1);

  // ---------- State ----------
  const state = {
    employee: null,
    stream: null,
    deviceId: null,
    shots: POSES.map(() => null), // { blob, url, brightness, sharpness, status, reason }
    step: 0,
    analyzing: false,
    photoMode: false,  // photos come from files instead of the live camera
    saving: false,
    saved: false,      // true after a successful save until something changes
    lastMeterAt: 0,
  };

  // ---------- Elements ----------
  const $ = (id) => document.getElementById(id);
  /** Changes a button's text but keeps its icon (icons are added by includes/icons.php). */
  const setLabel = (btn, text) => { (btn.querySelector(".btn__label") || btn).textContent = text; };
  const el = {
    employeeSelect: $("employeeSelect"), employeeCard: $("employeeCard"),
    roundsBox: $("roundsBox"), addRoundBtn: $("addRoundBtn"), removeRoundBtn: $("removeRoundBtn"),
    empInitials: $("empInitials"), empName: $("empName"), empMeta: $("empMeta"),
    empNo: $("empNo"), empBranch: $("empBranch"), empEnrolled: $("empEnrolled"),
    consentStatus: $("consentStatus"), cameraSelect: $("cameraSelect"),
    viewer: $("viewer"), video: $("video"), frameCanvas: $("frameCanvas"),
    idleMessage: $("idleMessage"), startCameraBtn: $("startCameraBtn"),
    directionArrow: $("directionArrow"), flash: $("flash"),
    stepLabel: $("stepLabel"), instructionText: $("instructionText"),
    meterLight: $("meterLight"), meterSharp: $("meterSharp"),
    captureBtn: $("captureBtn"), shotList: $("shotList"), shotCount: $("shotCount"),
    resultBox: $("resultBox"), saveBtn: $("saveBtn"), resetBtn: $("resetBtn"),
    toast: $("toast"), modeBadge: $("modeBadge"),
    secureLink: $("secureLink"), photosBtn: $("photosBtn"), idleHint: $("idleHint"),
    photoInput: $("photoInput"), photoPreview: $("photoPreview"), photoEmpty: $("photoEmpty"),
    kbdHint: $("kbdHint"), modeToggle: $("modeToggle"),
  };
  const MAX_PHOTO_BYTES = 15 * 1024 * 1024, MAX_SIDE = 1280, MIN_SIDE = 360;

  // Small canvas used for quality analysis
  const probe = document.createElement("canvas");
  probe.width = 160; probe.height = 120;
  const probeCtx = probe.getContext("2d", { willReadFrequently: true });

  // ---------- Init ----------
  function init() {
    el.modeBadge.hidden = !CONFIG.mockApi;

    EMPLOYEES.forEach((e) => {
      const opt = document.createElement("option");
      opt.value = e.id;
      opt.textContent = `${e.name} (${e.no})`;
      el.employeeSelect.appendChild(opt);
    });

    el.employeeSelect.addEventListener("change", onEmployeeChange);
    el.startCameraBtn.addEventListener("click", () => startCamera());
    el.cameraSelect.addEventListener("change", () => startCamera(el.cameraSelect.value));
    el.captureBtn.addEventListener("click", () => (state.photoMode ? choosePhoto() : capture()));
    el.photosBtn.addEventListener("click", () => { enterPhotoMode(); choosePhoto(); });
    initDragDrop();
    el.addRoundBtn?.addEventListener("click", addRound);
    el.removeRoundBtn?.addEventListener("click", removeRound);
    el.modeToggle.addEventListener("click", () => (state.photoMode ? startCamera() : (enterPhotoMode(), choosePhoto())));
    el.photoInput.addEventListener("change", () => { const f = [...el.photoInput.files]; el.photoInput.value = ""; if (f.length) usePhotos(f); });
    el.saveBtn.addEventListener("click", save);
    el.resetBtn.addEventListener("click", resetShots);
    document.addEventListener("keydown", onKey);
    window.addEventListener("beforeunload", stopCamera);

    renderShots();
    renderInstruction();
    updateButtons();

    // Preselect an employee when the page is opened as enroll.php?employee=ID
    if (SERVER.preselect && EMPLOYEES.some((e) => e.id === SERVER.preselect)) {
      el.employeeSelect.value = String(SERVER.preselect);
      onEmployeeChange();
    }

    if (!window.isSecureContext) {
      // http:// page: browsers block the camera. Offer the secure address and the photo-file option.
      el.idleMessage.textContent = "The camera cannot start because this page was opened with an http:// address. "
        + "Browsers allow cameras only on secure (https://) pages.";
      el.startCameraBtn.hidden = true;
      if (SERVER.secureUrl) {
        el.secureLink.href = SERVER.secureUrl;
        el.secureLink.hidden = false;
        if (SERVER.secureGuess) {
          el.idleHint.textContent = "If the secure page does not open, ask IT for the HRIS https:// address. "
            + "Or use photo files: on a phone you can take each photo with the phone's camera.";
          el.idleHint.hidden = false;
        }
      }
    }
  }

  // ---------- Employee ----------
  function onEmployeeChange() {
    const id = Number(el.employeeSelect.value);
    state.employee = EMPLOYEES.find((e) => e.id === id) || null;
    state.saved = false;
    const e = state.employee;
    el.employeeCard.hidden = !e;
    el.resultBox.hidden = true;
    if (e) {
      el.empInitials.textContent = e.name.split(" ").map((p) => p[0]).slice(0, 2).join("");
      el.empName.textContent = e.name;
      el.empMeta.textContent = `${e.position} · ${e.dept}`;
      el.empNo.textContent = e.no;
      el.empBranch.textContent = e.branch;
      el.empEnrolled.textContent = enrollmentLabel(e);
      if (e.consent) {
        el.consentStatus.className = "consent consent--ok";
        el.consentStatus.innerHTML = `<strong>Biometric consent signed</strong>Signed on ${e.consent}`;
      } else {
        el.consentStatus.className = "consent consent--missing";
        el.consentStatus.innerHTML = "<strong>No biometric consent on file</strong>Upload the signed consent form before enrolling.";
      }
      if (e.enrolled) toast("Saving will replace this employee's current face enrollment.");
    }
    updateButtons();
  }

  function enrollmentLabel(e) {
    if (!e.enrolled) return "Not enrolled";
    return e.pending ? `Photos saved ${e.enrolled}, processing` : `Yes, ${e.enrolled}`;
  }

  // ---------- Camera ----------
  async function startCamera(deviceId) {
    if (!navigator.mediaDevices?.getUserMedia) {
      showCameraError("This browser cannot access a camera. Use a current Chrome, Edge or Safari.");
      return;
    }
    stopCamera();
    const video = deviceId
      ? { deviceId: { exact: deviceId }, width: { ideal: CONFIG.idealWidth }, height: { ideal: CONFIG.idealHeight } }
      : { facingMode: "user", width: { ideal: CONFIG.idealWidth }, height: { ideal: CONFIG.idealHeight } };
    try {
      state.stream = await navigator.mediaDevices.getUserMedia({ video, audio: false });
      leavePhotoMode();
      el.video.srcObject = state.stream;
      await el.video.play();
      state.deviceId = state.stream.getVideoTracks()[0].getSettings().deviceId || deviceId || null;
      el.viewer.dataset.state = "poor";
      await listCameras();
      state.analyzing = true;
      requestAnimationFrame(analyzeLoop);
    } catch (err) {
      const messages = {
        NotAllowedError: "Camera access was blocked. Allow the camera in the browser's address bar, then try again.",
        NotFoundError: "No camera was found. Connect a webcam or use a tablet with a front camera.",
        NotReadableError: "The camera is being used by another app (Zoom, Teams). Close it and try again.",
        OverconstrainedError: "That camera does not support the requested resolution. Pick another camera.",
      };
      showCameraError(messages[err.name] || `Camera could not start: ${err.message}`);
    }
    updateButtons();
  }

  function stopCamera() {
    state.analyzing = false;
    if (state.stream) state.stream.getTracks().forEach((t) => t.stop());
    state.stream = null;
  }

  function showCameraError(msg) {
    leavePhotoMode();
    el.viewer.dataset.state = "idle";
    el.idleMessage.textContent = msg;
    setLabel(el.startCameraBtn, "Try again");
  }

  // ---------- Photo files instead of the camera ----------
  function enterPhotoMode() {
    stopCamera();
    state.photoMode = true;
    el.video.hidden = true;
    el.viewer.dataset.state = "photo";
    renderInstruction(); updateButtons();
  }

  function leavePhotoMode() {
    state.photoMode = false;
    el.video.hidden = false;
    el.photoPreview.hidden = true;
    el.photoEmpty.hidden = true;
  }

  function choosePhoto() {
    if (!state.employee) { toast("Select an employee first."); el.employeeSelect.focus(); return; }
    if (!state.employee.consent) { toast("Biometric consent is required before enrolling."); return; }
    if (state.step === -1) { toast("All photos are chosen. Use Redo on a photo to replace it."); return; }
    el.photoInput.click();
  }

  /** Decodes a photo file (EXIF rotation applied by the browser), scales it to at most 1280 px, returns a canvas. */
  function decodePhoto(file) {
    return new Promise((resolve, reject) => {
      if (!/^image\/(jpeg|png|webp)$/.test(file.type)) {
        reject(new Error("Use a JPG or PNG photo. (iPhone: Settings → Camera → Formats → Most Compatible.)")); return;
      }
      if (file.size > MAX_PHOTO_BYTES) { reject(new Error("This photo is larger than 15 MB.")); return; }
      const url = URL.createObjectURL(file), img = new Image();
      img.onload = () => {
        URL.revokeObjectURL(url);
        const w = img.naturalWidth, h = img.naturalHeight;
        if (Math.min(w, h) < MIN_SIDE) { reject(new Error(`Photo too small (${w}×${h}); use one at least ${MIN_SIDE} pixels on each side.`)); return; }
        const k = Math.min(1, MAX_SIDE / Math.max(w, h));
        const c = el.frameCanvas;
        c.width = Math.round(w * k); c.height = Math.round(h * k);
        const ctx = c.getContext("2d");
        ctx.fillStyle = "#fff"; ctx.fillRect(0, 0, c.width, c.height);   // transparent PNG → white, not black
        ctx.drawImage(img, 0, 0, c.width, c.height);
        resolve(c);
      };
      img.onerror = () => { URL.revokeObjectURL(url); reject(new Error("This file could not be opened as a photo.")); };
      img.src = url;
    });
  }

  /** One or more chosen files fill the current pose (or `start`, e.g. the angle they were dropped on), then the next open poses in order. */
  async function usePhotos(files, start) {
    if (!state.photoMode) enterPhotoMode();
    let index = Number.isInteger(start) ? start : state.step;
    for (const file of files.slice(0, POSES.length)) {
      if (index === -1) break;
      try {
        // Round 2 must be new photos: the same file twice adds nothing to accuracy
        const key = `${file.name}|${file.size}|${file.lastModified}`;
        const dupAt = state.shots.findIndex((s, k) => k !== index && s?.fileKey === key);
        if (dupAt !== -1) { toast(`${POSES[index].label}: this file is already used for ${POSES[dupAt].label}. Choose a different photo.`); break; }
        const c = await decodePhoto(file);
        const q = measure(c, c.width, c.height);
        renderMeters(q);
        const reason = judge(q);
        const blob = await new Promise((r) => c.toBlob(r, "image/jpeg", CONFIG.jpegQuality));
        storeShot(index, blob, q, reason, "photo");
        if (state.shots[index]) state.shots[index].fileKey = key;
        if (reason) { toast(`${POSES[index].label}: ${reason}`); break; }
        index = state.step;
      } catch (err) {
        toast(`${POSES[index].label}: ${err.message}`);
        break;
      }
    }
    if (files.length > 1) toast("Check that each photo matches its pose (front, left, right, chin up, chin down). Extra rounds need different photos.");
  }

  async function listCameras() {
    const devices = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === "videoinput");
    el.cameraSelect.innerHTML = "";
    devices.forEach((d, i) => {
      const opt = document.createElement("option");
      opt.value = d.deviceId;
      opt.textContent = d.label || `Camera ${i + 1}`;
      if (d.deviceId === state.deviceId) opt.selected = true;
      el.cameraSelect.appendChild(opt);
    });
    el.cameraSelect.disabled = devices.length < 2;
  }

  // ---------- Quality analysis ----------
  // Analyzes the centre of the frame (where the oval is), downscaled.
  function measure(source, sw, sh) {
    const cropW = sw * 0.5, cropH = sh * 0.75;
    probeCtx.drawImage(source, (sw - cropW) / 2, (sh - cropH) / 2, cropW, cropH, 0, 0, probe.width, probe.height);
    const { data } = probeCtx.getImageData(0, 0, probe.width, probe.height);
    const w = probe.width, h = probe.height;
    const gray = new Float32Array(w * h);
    let sum = 0;
    for (let i = 0, p = 0; i < data.length; i += 4, p++) {
      const y = 0.299 * data[i] + 0.587 * data[i + 1] + 0.114 * data[i + 2];
      gray[p] = y; sum += y;
    }
    const brightness = sum / gray.length;

    // Variance of the Laplacian = sharpness (low value means blurry)
    let lapSum = 0, lapSq = 0, n = 0;
    for (let y = 1; y < h - 1; y++) {
      for (let x = 1; x < w - 1; x++) {
        const i = y * w + x;
        const lap = gray[i - w] + gray[i + w] + gray[i - 1] + gray[i + 1] - 4 * gray[i];
        lapSum += lap; lapSq += lap * lap; n++;
      }
    }
    const mean = lapSum / n;
    const sharpness = lapSq / n - mean * mean;
    return { brightness, sharpness };
  }

  function judge({ brightness, sharpness }) {
    if (brightness < CONFIG.minBrightness) return "Too dark: add light in front of the face";
    if (brightness > CONFIG.maxBrightness) return "Too bright: move away from direct light";
    if (sharpness < CONFIG.minSharpness) return "Blurry: hold still and clean the lens";
    return null;
  }

  function analyzeLoop(ts) {
    if (!state.analyzing) return;
    if (ts - state.lastMeterAt > 250 && el.video.videoWidth) {
      state.lastMeterAt = ts;
      const q = measure(el.video, el.video.videoWidth, el.video.videoHeight);
      renderMeters(q);
      if (!state.saving) el.viewer.dataset.state = judge(q) ? "poor" : "ready";
    }
    requestAnimationFrame(analyzeLoop);
  }

  function renderMeters({ brightness, sharpness }) {
    const lightOk = brightness >= CONFIG.minBrightness && brightness <= CONFIG.maxBrightness;
    setMeter(el.meterLight, Math.min(100, (brightness / 255) * 100), lightOk,
      brightness < CONFIG.minBrightness ? "Too dark" : brightness > CONFIG.maxBrightness ? "Too bright" : "Good");
    const sharpOk = sharpness >= CONFIG.minSharpness;
    setMeter(el.meterSharp, Math.min(100, (sharpness / (CONFIG.minSharpness * 3)) * 100), sharpOk,
      sharpOk ? "Good" : "Blurry");
  }

  function setMeter(meter, pct, ok, label) {
    meter.dataset.level = ok ? "ok" : "warn";
    meter.querySelector(".meter__fill").style.width = `${pct.toFixed(0)}%`;
    meter.querySelector(".meter__value").textContent = label;
  }

  // ---------- Capture ----------
  function capture() {
    if (el.captureBtn.disabled) return;
    const v = el.video;
    const c = el.frameCanvas;
    c.width = v.videoWidth; c.height = v.videoHeight;
    // Draw un-mirrored: the server must see the real orientation
    c.getContext("2d").drawImage(v, 0, 0, c.width, c.height);

    const q = measure(c, c.width, c.height);
    const reason = judge(q);
    const index = state.step;

    el.flash.classList.remove("is-on"); void el.flash.offsetWidth; el.flash.classList.add("is-on");

    c.toBlob((blob) => {
      storeShot(index, blob, q, reason, "camera");
      if (reason) toast(`${POSES[index].label}: ${reason}`);
    }, "image/jpeg", CONFIG.jpegQuality);
  }

  function storeShot(index, blob, q, reason, source) {
    if (state.shots[index]?.url) URL.revokeObjectURL(state.shots[index].url);
    state.shots[index] = {
      blob, url: URL.createObjectURL(blob), source,
      brightness: q.brightness, sharpness: q.sharpness,
      status: reason ? "retake" : "ok", reason,
    };
    state.saved = false;
    if (!reason) state.step = nextOpenStep(index);
    el.resultBox.hidden = true;
    renderShots(); renderInstruction(); updateButtons();
  }

  function nextOpenStep(from) {
    for (let k = 1; k <= POSES.length; k++) {
      const i = (from + k) % POSES.length;
      if (!state.shots[i] || state.shots[i].status !== "ok") return i;
    }
    return -1; // all done
  }

  function retake(index) {
    state.step = index;
    renderShots(); renderInstruction(); updateButtons();
    el.captureBtn.focus();
  }

  // ---------- Save ----------
  async function save() {
    if (el.saveBtn.disabled) return;
    state.saving = true;
    el.viewer.dataset.state = "busy";
    setLabel(el.saveBtn, "Saving…");
    updateButtons();

    const form = new FormData();
    form.append("employee_id", state.employee.id);
    // Recorded with the enrollment: which camera, or that photo files were used
    const sources = new Set(state.shots.map((s) => s.source));
    const cam = state.stream ? (el.cameraSelect.selectedOptions[0]?.textContent || "Camera") : "Camera";
    form.append("device_label", sources.has("photo") ? (sources.has("camera") ? `${cam} + photo files` : "Photo files (no live camera)") : cam);
    state.shots.forEach((s, i) => {
      form.append("images[]", s.blob, `pose-${i + 1}.jpg`);
      form.append("poses[]", POSES[i].name);
      form.append("brightness[]", s.brightness.toFixed(2));
      form.append("sharpness[]", s.sharpness.toFixed(2));
    });

    try {
      const res = CONFIG.mockApi ? await mockEnroll(form) : await realEnroll(form);
      handleResult(res);
    } catch (err) {
      showResult(false, "Enrollment was not saved", err.message);
    } finally {
      state.saving = false;
      setLabel(el.saveBtn, "Save enrollment");
      updateButtons();
    }
  }

  async function realEnroll(form) {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    const response = await fetch(CONFIG.enrollUrl, {
      method: "POST",
      body: form,
      headers: { Accept: "application/json", ...(token ? { "X-CSRF-TOKEN": token } : {}) },
    });
    if (response.status === 419) {
      throw new Error("Your session expired. Reload the page and take the photos again.");
    }
    let body = null;
    try { body = await response.json(); } catch { /* not JSON */ }
    if (!body) {
      throw new Error(`Server returned ${response.status}. Check the PHP error log (XAMPP: xampp/apache/logs/error.log).`);
    }
    if (response.status === 422 && body.errors) {
      // Laravel validation error: show the first message
      const first = Object.values(body.errors)[0];
      body.message = Array.isArray(first) ? first[0] : body.message;
    }
    return body;
  }

  /* Expected response from Laravel (same shape the mock returns):
     {
       "status": "enrolled" | "rejected",
       "template_quality": 0.91,
       "duplicate_of": null | { "employee_no": "...", "name": "...", "similarity": 0.72 },
       "images": [ { "index": 0, "accepted": true, "reason": null }, ... ]
     } */
  function mockEnroll(form) {
    return new Promise((resolve) => {
      setTimeout(() => {
        const images = state.shots.map((s, i) => ({ index: i, accepted: true, reason: null }));
        if (params.get("mockReject") === "1") {
          images[1] = { index: 1, accepted: false, reason: "No face found" };
        }
        const allOk = images.every((x) => x.accepted);
        const avgSharp = state.shots.reduce((a, s) => a + s.sharpness, 0) / state.shots.length;
        resolve({
          status: allOk ? "enrolled" : "rejected",
          template_quality: Math.min(0.99, 0.6 + avgSharp / 1000),
          duplicate_of: null,
          images,
          _received: form.getAll("images[]").length,
        });
      }, 900);
    });
  }

  function handleResult(res) {
    // Request-level failure (no consent, validation error, server error)
    if (res.status !== "enrolled" && !res.images && !res.duplicate_of) {
      showResult(false, "Enrollment was not saved", res.message || "The server rejected the request.");
      return;
    }
    (res.images || []).forEach((img) => {
      const s = state.shots[img.index];
      if (s && !img.accepted) { s.status = "rejected"; s.reason = img.reason || "Rejected by face check"; }
    });
    if (res.duplicate_of) {
      const d = res.duplicate_of;
      showResult(false, "Possible duplicate enrollment",
        `This face matches ${d.name} (${d.employee_no}) at ${(d.similarity * 100).toFixed(0)}%. HR must review before saving.`);
    } else if (res.status === "enrolled") {
      showResult(true, "Enrollment saved",
        res.template_quality == null
          ? `${state.employee.name}'s photos are saved. Next: open Face service (Face recognition menu) and click Process to create the face template.`
          : `${state.employee.name} can now clock in with face recognition. Template quality: ${(res.template_quality * 100).toFixed(0)}%.`);
      state.employee.enrolled = new Date().toISOString().slice(0, 10);
      state.employee.pending = res.template_quality == null;
      el.empEnrolled.textContent = enrollmentLabel(state.employee);
      state.saved = true;
      toast("Enrollment saved");
    } else {
      const firstBad = state.shots.findIndex((s) => s.status === "rejected");
      if (firstBad >= 0) state.step = firstBad;
      showResult(false, "Some photos need a retake", "Retake the photos marked in red, then save again.");
    }
    renderShots(); renderInstruction();
  }

  function showResult(ok, title, body) {
    el.resultBox.hidden = false;
    el.resultBox.className = `result ${ok ? "result--ok" : "result--bad"}`;
    el.resultBox.innerHTML = "";
    const strong = document.createElement("strong"); strong.textContent = title;
    const p = document.createElement("p"); p.textContent = body;
    el.resultBox.append(strong, p);
  }

  // ---------- Reset ----------
  function resetShots() {
    state.shots.forEach((s) => s?.url && URL.revokeObjectURL(s.url));
    POSES = buildPoses(1);
    state.shots = POSES.map(() => null);
    state.step = 0;
    state.saved = false;
    el.resultBox.hidden = true;
    renderShots(); renderInstruction(); updateButtons();
  }

  // ---------- Optional extra rounds ----------
  function addRound() {
    const rounds = POSES.length / BASE_POSES.length;
    if (rounds >= MAX_ROUNDS || state.saving) return;
    POSES = buildPoses(rounds + 1);
    state.shots = state.shots.concat(BASE_POSES.map(() => null));
    state.saved = false;
    state.step = rounds * BASE_POSES.length;
    el.resultBox.hidden = true;
    renderShots(); renderInstruction(); updateButtons();
    toast(`Round ${rounds + 1}: take the 5 angles again${state.photoMode ? " (different photos)" : ""}.`);
  }

  function removeRound() {
    const rounds = POSES.length / BASE_POSES.length;
    if (rounds <= 1 || state.saving) return;
    state.shots.splice(-BASE_POSES.length).forEach((s) => s?.url && URL.revokeObjectURL(s.url));
    POSES = buildPoses(rounds - 1);
    state.saved = false;
    state.step = nextOpenStep(-1);
    renderShots(); renderInstruction(); updateButtons();
  }

  // ---------- Drag and drop ----------
  // Photo files can be dropped (a) anywhere on the camera area or the photo list → they fill the open angles, and
  // when every file name names an angle ("front", "left", "right", "up", "down") each goes to that angle;
  // (b) onto one angle → that angle first, the rest to the next open angles. Photos already taken can be dragged
  // onto another angle to swap the two (e.g. "left" and "right" mixed up). The same quality check runs as for chosen files.
  const POSE_WORDS = [
    [/\b(front|center|centre|straight|harap)\b/i, 0],
    [/\bleft\b|kaliwa/i, 1],
    [/\bright\b|kanan/i, 2],
    [/\bup\b|\bchin[-_ ]?up\b|taas/i, 3],
    [/\bdown\b|\bchin[-_ ]?down\b|baba/i, 4],
  ];
  const isFileDrag = (e) => [...(e.dataTransfer?.types || [])].includes("Files");
  const isShotDrag = (e) => [...(e.dataTransfer?.types || [])].includes("text/x-hris-shot");
  const imageFiles = (e) => [...(e.dataTransfer?.files || [])].filter((f) => /^image\//.test(f.type) || /\.(jpe?g|png|webp)$/i.test(f.name));

  function canTakePhotos() {
    if (state.saving) return false;
    if (!state.employee) { toast("Select an employee first."); el.employeeSelect.focus(); return false; }
    if (!state.employee.consent) { toast("Biometric consent is required before enrolling."); return false; }
    return true;
  }

  /** Angle for a file name, or -1. "IMG_left.jpg" → Slight left (in the first open round). */
  function poseFromName(name) {
    const base = name.replace(/\.[a-z0-9]+$/i, "").replace(/[_.]+/g, " ");
    const hit = POSE_WORDS.find(([re]) => re.test(base));
    if (!hit) return -1;
    for (let r = 0; r < POSES.length / BASE_POSES.length; r++) {
      const i = r * BASE_POSES.length + hit[1];
      if (!state.shots[i] || state.shots[i].status !== "ok") return i;
    }
    return -1;
  }

  async function dropFiles(files, target) {
    if (!files.length) { toast("Drop JPG or PNG photo files."); return; }
    if (!canTakePhotos()) return;
    files = files.slice(0, POSES.length).sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }));
    if (Number.isInteger(target)) { await usePhotos(files, target); return; }
    // Named files ("front.jpg", "left.jpg"…): each to its own angle when every name is recognized and unique
    const spots = files.map((f) => poseFromName(f.name));
    if (files.length > 1 && spots.every((i) => i !== -1) && new Set(spots).size === spots.length) {
      for (let k = 0; k < files.length; k++) await usePhotos([files[k]], spots[k]);
      toast(`${files.length} photos placed by their file names. Check that each matches its angle.`);
      return;
    }
    if (state.step === -1) { toast("All photos are chosen. Drop a photo onto an angle to replace it."); return; }
    await usePhotos(files);
  }

  function swapShots(from, to) {
    if (from === to || !state.shots[from] || state.saving) return;
    [state.shots[from], state.shots[to]] = [state.shots[to], state.shots[from]];
    state.saved = false;
    state.step = nextOpenStep(-1);
    el.resultBox.hidden = true;
    renderShots(); renderInstruction(); updateButtons();
    toast(`Moved to ${POSES[to].label}` + (state.shots[from] ? ` (swapped with ${POSES[from].label}).` : "."));
  }

  let dragDepth = new WeakMap();   // per drop zone: nested dragenter/dragleave count
  const clearDropZones = () => {
    dragDepth = new WeakMap();
    document.querySelectorAll(".is-dragover").forEach((n) => n.classList.remove("is-dragover"));
  };

  function makeDropZone(node, getTarget) {
    const on = (v) => node.classList.toggle("is-dragover", v);
    node.addEventListener("dragenter", (e) => { if (!isFileDrag(e) && !isShotDrag(e)) return; e.preventDefault(); dragDepth.set(node, (dragDepth.get(node) || 0) + 1); on(true); });
    node.addEventListener("dragover", (e) => {
      if (!isFileDrag(e) && !isShotDrag(e)) return;
      if (isShotDrag(e) && !Number.isInteger(getTarget())) return;   // photos are swapped only onto an angle
      e.preventDefault();
      e.dataTransfer.dropEffect = isShotDrag(e) ? "move" : "copy";
    });
    node.addEventListener("dragleave", () => { const d = Math.max(0, (dragDepth.get(node) || 0) - 1); dragDepth.set(node, d); if (!d) on(false); });
    node.addEventListener("drop", (e) => {
      clearDropZones();   // parents do not get dragleave after a drop on a child
      if (!isFileDrag(e) && !isShotDrag(e)) return;
      e.preventDefault(); e.stopPropagation();
      const target = getTarget();
      if (isShotDrag(e)) swapShots(Number(e.dataTransfer.getData("text/x-hris-shot")), target);
      else dropFiles(imageFiles(e), target);
    });
  }

  function initDragDrop() {
    window.addEventListener("dragend", clearDropZones);
    makeDropZone(el.viewer, () => undefined);
    makeDropZone(el.shotList, () => undefined);
    // Never let a missed drop open the photo in the browser tab (and leave the page)
    window.addEventListener("dragover", (e) => { if (isFileDrag(e)) e.preventDefault(); });
    window.addEventListener("drop", (e) => { clearDropZones(); if (isFileDrag(e)) { e.preventDefault(); toast("Drop the photos on the camera area or on an angle in the list."); } });
  }

  // ---------- Rendering ----------
  function renderShots() {
    el.shotList.innerHTML = "";
    POSES.forEach((pose, i) => {
      const s = state.shots[i];
      const li = document.createElement("li");
      li.className = "shot" + (s ? ` shot--${s.status}` : "");
      if (i === state.step) li.setAttribute("aria-current", "step");

      const thumb = s ? Object.assign(document.createElement("img"), { src: s.url, alt: `${pose.label} photo` })
                      : Object.assign(document.createElement("div"), { textContent: i + 1 });
      thumb.className = "shot__thumb";

      const info = document.createElement("div");
      const name = Object.assign(document.createElement("p"), { className: "shot__name", textContent: pose.label });
      const status = Object.assign(document.createElement("p"), {
        className: "shot__status",
        textContent: !s ? (i === state.step ? "Next" : "Waiting")
          : s.status === "ok" ? "Looks good" : s.reason,
      });
      info.append(name, status);
      li.append(thumb, info);

      if (s) {
        // A good photo needs nothing: a small optional "Redo". Only bad photos get a clear "Retake now".
        const ok = s.status === "ok";
        if (ok) status.textContent = "✓ Looks good";
        const btn = Object.assign(document.createElement("button"), {
          type: "button", className: "shot__retake" + (ok ? " shot__retake--quiet" : " shot__retake--needed"),
          textContent: ok ? "Redo" : "Retake now",
          title: ok ? "Optional: take this photo again" : "This photo must be taken again",
        });
        btn.dataset.noIcon = "";
        btn.setAttribute("aria-label", ok ? `Optional: redo the ${pose.label} photo` : `Retake the ${pose.label} photo`);
        btn.addEventListener("click", () => retake(i));
        li.append(btn);
      }
      // Drop a photo file onto this angle, or drag this photo onto another angle to swap
      li.dataset.index = i;
      makeDropZone(li, () => i);
      if (s) {
        li.draggable = true;
        li.title = "Drag onto another angle to swap";
        li.addEventListener("dragstart", (e) => { e.dataTransfer.setData("text/x-hris-shot", String(i)); e.dataTransfer.effectAllowed = "move"; li.classList.add("is-dragging"); });
        li.addEventListener("dragend", () => li.classList.remove("is-dragging"));
      }
      el.shotList.append(li);
    });
    const done = state.shots.filter((s) => s?.status === "ok").length;
    el.shotCount.textContent = `${done} of ${POSES.length}`;
    if (el.roundsBox) {
      const rounds = POSES.length / BASE_POSES.length;
      el.roundsBox.hidden = !state.employee;
      el.addRoundBtn.hidden = rounds >= MAX_ROUNDS;
      el.addRoundBtn.textContent = rounds === 1 ? "+ Add 5 more photos (optional)" : `+ Add round ${rounds + 1} (optional)`;
      el.removeRoundBtn.hidden = rounds <= 1;
    }
  }

  function renderInstruction() {
    if (state.step === -1) {
      el.stepLabel.textContent = "All photos taken";
      el.instructionText.textContent = POSES.length / BASE_POSES.length < MAX_ROUNDS ? "Review the photos, then save (or add 5 more — optional)" : "Review the photos, then save";
      el.directionArrow.dataset.dir = "";
      if (state.photoMode) { el.photoEmpty.hidden = true; }
      return;
    }
    const pose = POSES[state.step];
    el.stepLabel.textContent = `Step ${state.step + 1} of ${POSES.length}`;
    el.instructionText.textContent = state.photoMode ? `Choose a photo: ${pose.label.toLowerCase()} — ${pose.text.toLowerCase()}` : pose.text;
    el.directionArrow.dataset.dir = pose.dir || "";
    if (state.photoMode) {
      const s = state.shots[state.step];
      el.photoPreview.hidden = !s;
      if (s) el.photoPreview.src = s.url;
      el.photoEmpty.hidden = !!s;
      el.photoEmpty.textContent = `Choose the photo for: ${pose.label}`;
    }
  }

  function updateButtons() {
    const cameraOn = !!state.stream || state.photoMode;
    const hasConsent = !!state.employee?.consent;
    el.captureBtn.disabled = !cameraOn || !hasConsent || state.step === -1 || state.saving;
    setLabel(el.captureBtn, state.photoMode ? "Choose photo" : "Take photo");
    el.kbdHint.hidden = state.photoMode;
    // switch between camera and photo files (the camera only where the browser allows it)
    el.modeToggle.hidden = !(state.stream || (state.photoMode && window.isSecureContext));
    el.modeToggle.textContent = state.photoMode ? "Use the camera instead" : "Use photo files instead";
    const allOk = state.shots.every((s) => s?.status === "ok");
    el.saveBtn.disabled = !hasConsent || !allOk || state.saving || state.saved;
    el.captureBtn.title = !state.employee ? "Select an employee first"
      : !hasConsent ? "Biometric consent is required"
      : !cameraOn ? "Start the camera, or use photo files" : "";
  }

  function onKey(e) {
    if (e.code !== "Space") return;
    const tag = e.target.tagName;
    if (["INPUT", "SELECT", "TEXTAREA", "BUTTON"].includes(tag)) return;
    e.preventDefault();
    capture();
  }

  let toastTimer;
  function toast(msg) {
    el.toast.textContent = msg;
    el.toast.classList.add("is-on");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.toast.classList.remove("is-on"), 3200);
  }

  // Read-only hook for automated tests / debugging in the console
  window.__enrollment = { state, CONFIG };

  init();
})();
