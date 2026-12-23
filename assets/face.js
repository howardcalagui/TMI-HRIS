/*
 * FaceKit — loads the face model once and turns an image / video / canvas into a face descriptor.
 * Uses assets/vendor/face-api (MIT). Runs on the GPU (WebGL) when available, otherwise WebAssembly, otherwise CPU.
 * The descriptor (128 numbers) is sent to the server, which compares it with the encrypted template.
 */
window.FaceKit = (() => {
  "use strict";
  const BASE = "assets/vendor/face-api/";
  let loading = null;

  /** Loads the models (about 12 MB the first time, then cached). Resolves to the backend name. */
  function load(onStatus) {
    if (loading) return loading;
    loading = (async () => {
      if (!window.faceapi) throw new Error("The face library did not load.");
      const tf = faceapi.tf;
      if (tf.setWasmPaths) tf.setWasmPaths(BASE + "wasm/");
      onStatus && onStatus("Starting the face engine…");
      let backend = null;
      for (const b of ["webgl", "wasm", "cpu"]) {
        try { if (await tf.setBackend(b)) { await tf.ready(); backend = b; break; } } catch (e) { /* try the next one */ }
      }
      if (!backend) throw new Error("This browser cannot run the face engine.");
      onStatus && onStatus("Loading the face model…");
      await Promise.all([
        faceapi.nets.ssdMobilenetv1.loadFromUri(BASE + "model"),
        faceapi.nets.faceLandmark68Net.loadFromUri(BASE + "model"),
        faceapi.nets.faceRecognitionNet.loadFromUri(BASE + "model"),
      ]);
      return backend;
    })();
    loading.catch(() => { loading = null; });   // allow a retry after a failure
    return loading;
  }

  const sizeOf = (input) => ({
    w: input.videoWidth || input.naturalWidth || input.width,
    h: input.videoHeight || input.naturalHeight || input.height,
  });

  /**
   * Finds faces in the input. Returns
   *   { faces: n, score, descriptor: number[128] | null, box: {x,y,w,h} | null, relSize, error }
   * The largest face is used; more than one face is reported so callers can reject it.
   */
  async function analyze(input, minConfidence = 0.5) {
    const opts = new faceapi.SsdMobilenetv1Options({ minConfidence, maxResults: 5 });
    const all = await faceapi.detectAllFaces(input, opts).withFaceLandmarks().withFaceDescriptors();
    const { w } = sizeOf(input);
    if (!all.length) return { faces: 0, score: 0, descriptor: null, box: null, relSize: 0, error: "No face found" };
    all.sort((a, b) => b.detection.box.area - a.detection.box.area);
    const best = all[0], box = best.detection.box;
    // A second face counts only if it is a real face of comparable size (not a poster in the background)
    const others = all.slice(1).filter((f) => f.detection.score >= 0.8 && f.detection.box.width >= box.width * 0.6).length;
    return {
      faces: 1 + others,
      score: Math.round(best.detection.score * 10000) / 10000,
      descriptor: Array.from(best.descriptor, (x) => Math.round(x * 1e6) / 1e6),
      box: { x: Math.round(box.x), y: Math.round(box.y), w: Math.round(box.width), h: Math.round(box.height) },
      relSize: w ? Math.round((box.width / w) * 1000) / 1000 : 0,
      error: others ? "More than one face" : null,
    };
  }

  /** Same-origin image (sends the session cookie, so protected photos work). */
  async function loadImage(url) {
    const res = await fetch(url, { credentials: "same-origin" });
    if (!res.ok) throw new Error("Could not open the photo (" + res.status + ")");
    const blob = await res.blob();
    const img = new Image();
    img.decoding = "async";
    img.src = URL.createObjectURL(blob);
    await img.decode();
    return img;
  }

  /**
   * Liveness challenge on a live <video>: ch = {nonce, type: "blink"|"turn", prompt, seconds} from the server.
   * Follows the face (68 landmarks) and measures per frame the eye ratio (ear) and the head-turn ratio (yaw);
   * stops as soon as the action is seen (rules slightly stricter than the server's, which re-checks them).
   * onTick(prompt, secondsLeft) updates the screen. Returns { payload: {nonce, type, samples, passed}, frame: Blob }.
   */
  async function liveness(video, ch, onTick) {
    await load();
    const dist = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);
    const centre = (ps) => ({ x: ps.reduce((t, p) => t + p.x, 0) / ps.length, y: ps.reduce((t, p) => t + p.y, 0) / ps.length });
    const measure = (pts) => {
      const eye = (e) => (dist(e[1], e[5]) + dist(e[2], e[4])) / (2 * dist(e[0], e[3]));
      const L = pts.slice(36, 42), R = pts.slice(42, 48), cL = centre(L), cR = centre(R);
      const mid = { x: (cL.x + cR.x) / 2, y: (cL.y + cR.y) / 2 }, span = dist(cL, cR) || 1;
      return { ear: +((eye(L) + eye(R)) / 2).toFixed(4), yaw: +((pts[30].x - mid.x) / span).toFixed(4) };
    };
    const median = (v) => { const a = [...v].sort((x, y) => x - y), n = a.length; return n ? (n % 2 ? a[(n - 1) / 2] : (a[n / 2 - 1] + a[n / 2]) / 2) : 0; };
    const seen = (type, smp) => {
      if (smp.length < 5) return false;
      if (type === "blink") {
        const ears = smp.map((x) => x.ear), open = median(ears), min = Math.min(...ears), at = ears.indexOf(min);
        return open >= 0.21 && min <= open * 0.6 && ears.slice(at + 1).some((e) => e >= open * 0.85);
      }
      const yaws = smp.map((x) => x.yaw), base = median(yaws.slice(0, 3));
      return yaws.some((y) => Math.abs(y - base) >= 0.2);
    };
    const grab = () => {
      const c = document.createElement("canvas"), w = Math.min(480, video.videoWidth || 480);
      c.width = w; c.height = Math.round(w * (video.videoHeight || 360) / (video.videoWidth || 480));
      c.getContext("2d").drawImage(video, 0, 0, c.width, c.height);
      return new Promise((res) => c.toBlob(res, "image/jpeg", 0.8));
    };
    const opts = new faceapi.SsdMobilenetv1Options({ minConfidence: 0.5, maxResults: 1 });
    const smp = [], t0 = performance.now(), limit = (ch.seconds || 7) * 1000;
    let frame = null, passed = false;
    while (performance.now() - t0 < limit) {
      if (onTick) onTick(ch.prompt, Math.max(0, Math.ceil((limit - (performance.now() - t0)) / 1000)));
      const d = await faceapi.detectSingleFace(video, opts).withFaceLandmarks();
      if (d) {
        smp.push({ t: Math.round(performance.now() - t0), ...measure(d.landmarks.positions) });
        if (seen(ch.type, smp)) { frame = await grab(); passed = true; break; }
      }
    }
    if (!frame) frame = await grab();
    return { payload: { nonce: ch.nonce, type: ch.type, samples: smp.slice(-100), passed }, frame };
  }

  return { load, analyze, loadImage, liveness };
})();
