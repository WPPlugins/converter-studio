(() => {
  // src/lib/api.js
  var config = () => window.converterStudioConfig;
  function api(path, options = {}) {
    return wp.apiFetch({ path: `/${config().rest}${path}`, ...options });
  }
  var getStatus = () => api("/status");
  var claim = (tasks2, limit, hevc, leftover = []) => api("/claim", { method: "POST", data: { tasks: tasks2, limit, hevc, leftover } });
  var failJob = (job, code) => api(`/jobs/${job.id}/${job.task}/fail`, {
    method: "POST",
    data: { code, claim: job.claim || "" }
  });
  var renewJob = (job) => api(`/jobs/${job.id}/${job.task}/renew`, { method: "POST", data: { claim: job.claim || "" } });
  var releaseJob = (job) => api(`/jobs/${job.id}/${job.task}/release`, { method: "POST", data: { claim: job.claim || "" } });
  function completeJob(id, task, parts) {
    const body = new FormData();
    for (const [name, value] of Object.entries(parts)) {
      if (Array.isArray(value)) body.append(name, value[0], value[1]);
      else body.append(name, value);
    }
    return api(`/jobs/${id}/${task}`, { method: "POST", body });
  }
  var enqueue = (task, data) => api("/enqueue", { method: "POST", data: { task, ...data } });
  var restore = (data) => api("/restore", { method: "POST", data });
  var stopQueue = () => api("/stop", { method: "POST" });
  var scanBatch = (after) => api(`/scan?after=${after}&limit=200`);
  var unresize = (id) => api(`/unresize/${id}`, { method: "POST" });
  var uncompress = (id) => api(`/uncompress/${id}`, { method: "POST" });
  var compressAll = (action, after) => api(`/compress/${action}`, { method: "POST", data: { after } });
  var serverWork = (engine) => api("/server/work", { method: "POST", data: { engine } });
  var desktopCode = () => api("/desktop/code", { method: "POST" });

  // src/lib/dom.js
  function h(tag, attributes = {}, ...children) {
    const element = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes || {})) {
      if (value === false || value === null || value === void 0) continue;
      if (name.startsWith("on") && typeof value === "function") {
        element.addEventListener(name.slice(2), value);
      } else if (value === true) {
        element.setAttribute(name, "");
      } else {
        element.setAttribute(name, String(value));
      }
    }
    append(element, children);
    return element;
  }
  function append(element, children) {
    for (const child of children) {
      if (child === null || child === void 0 || child === false) continue;
      if (Array.isArray(child)) append(element, child);
      else element.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }
  }
  function render(target, ...children) {
    if (!target) return;
    target.replaceChildren();
    append(target, children);
  }
  function notice(message, type = "warning", id = "") {
    const container = document.getElementById("cvs-notices");
    if (!container) return null;
    if (id) document.getElementById(id)?.remove();
    const element = h(
      "div",
      { class: `notice notice-${type} inline`, id: id || false },
      h("p", {}, message)
    );
    container.append(element);
    return element;
  }

  // src/lib/engine.js
  var CONCURRENCY = 2;
  var RECYCLE_AFTER = 50;
  var EngineError = class extends Error {
    constructor(code, message) {
      super(message || code);
      this.code = code;
    }
  };
  var BLOCKING_CODES = ["worker_blocked", "wasm_blocked", "wasm_missing", "low_memory"];
  function startWorker(url) {
    try {
      if (new URL(url, location.href).origin === location.origin) {
        return { worker: new Worker(url), blobUrl: "" };
      }
    } catch {
    }
    const wrapper = new Blob([`importScripts(${JSON.stringify(url)});`], {
      type: "text/javascript"
    });
    const blobUrl = URL.createObjectURL(wrapper);
    try {
      return { worker: new Worker(blobUrl), blobUrl };
    } catch (error) {
      URL.revokeObjectURL(blobUrl);
      throw error;
    }
  }
  var PooledWorker = class {
    constructor(url) {
      this.url = url;
      this.worker = null;
      this.blobUrl = "";
      this.used = 0;
      this.busy = false;
      this.calls = /* @__PURE__ */ new Map();
      this.next = 1;
    }
    ensure() {
      if (this.worker && this.used < RECYCLE_AFTER) return;
      this.terminate();
      let worker;
      try {
        ({ worker, blobUrl: this.blobUrl } = startWorker(this.url));
      } catch (error) {
        throw new EngineError("worker_blocked", String(error && error.message));
      }
      worker.onmessage = (event) => {
        const call = this.calls.get(event.data.id);
        if (!call) return;
        this.calls.delete(event.data.id);
        if (event.data.ok) call.resolve(event.data);
        else call.reject(new EngineError(event.data.code || "encode", event.data.message));
      };
      worker.onerror = (event) => {
        event.preventDefault();
        const error = new EngineError("worker_blocked", event.message || "worker error");
        for (const call of this.calls.values()) call.reject(error);
        this.calls.clear();
        this.terminate();
      };
      this.worker = worker;
      this.used = 0;
    }
    call(message, transfer = []) {
      this.ensure();
      const id = this.next++;
      this.used += message.op === "convert" ? 1 : 0;
      return new Promise((resolve, reject) => {
        this.calls.set(id, { resolve, reject });
        this.worker.postMessage({ ...message, id }, transfer);
      });
    }
    terminate() {
      if (this.worker) this.worker.terminate();
      this.worker = null;
      if (this.blobUrl) URL.revokeObjectURL(this.blobUrl);
      this.blobUrl = "";
      for (const call of this.calls.values()) call.reject(new EngineError("timeout"));
      this.calls.clear();
    }
  };
  var ImagePool = class {
    constructor(url, wasm) {
      this.wasm = wasm;
      this.workers = Array.from({ length: CONCURRENCY }, () => new PooledWorker(url));
      this.waiting = [];
      this.idleTimer = 0;
    }
    async acquire() {
      clearTimeout(this.idleTimer);
      const free = this.workers.find((w) => !w.busy);
      if (free) {
        free.busy = true;
        return free;
      }
      return new Promise((resolve) => this.waiting.push(resolve));
    }
    release(worker) {
      const next = this.waiting.shift();
      if (next) {
        next(worker);
        return;
      }
      worker.busy = false;
      clearTimeout(this.idleTimer);
      this.idleTimer = setTimeout(() => {
        for (const w of this.workers) if (!w.busy) w.terminate();
      }, 3e4);
    }
    /** Checks that a worker starts and answers (a CSP without worker-src for this site fails here). */
    async ping() {
      const worker = await this.acquire();
      try {
        await Promise.race([
          worker.call({ op: "ping" }),
          new Promise(
            (_, reject) => setTimeout(() => reject(new EngineError("worker_blocked", "timeout")), 15e3)
          )
        ]);
      } finally {
        this.release(worker);
      }
    }
    /**
     * Decodes, scales and encodes one image in a worker.
     *
     * @param {ArrayBuffer} buffer Source bytes (transferred).
     * @param {{mime: string, to: string, quality: number, maxSide?: number}} options
     */
    async convert(buffer, options) {
      const worker = await this.acquire();
      try {
        return await worker.call({ op: "convert", buffer, maxSide: 0, wasm: this.wasm, ...options }, [
          buffer
        ]);
      } finally {
        this.release(worker);
      }
    }
    /**
     * Makes a JPEG or PNG smaller in its own format, in a worker.
     *
     * @param {ArrayBuffer} buffer Source bytes (transferred).
     * @param {{mime: string, quality: number, strip: boolean, profile: string, gray: boolean}} options
     */
    async compress(buffer, options) {
      const worker = await this.acquire();
      try {
        return await worker.call({ op: "compress", buffer, wasm: this.wasm, ...options }, [buffer]);
      } finally {
        this.release(worker);
      }
    }
    terminate() {
      for (const w of this.workers) w.terminate();
    }
  };
  var mediaEngine = null;
  function loadMedia(url) {
    if (window.converterStudioMedia) return Promise.resolve(window.converterStudioMedia);
    if (!mediaEngine) {
      mediaEngine = new Promise((resolve, reject) => {
        const script = document.createElement("script");
        script.src = url;
        script.async = true;
        script.onload = () => window.converterStudioMedia ? resolve(window.converterStudioMedia) : reject(new EngineError("worker_blocked"));
        script.onerror = () => {
          mediaEngine = null;
          reject(new EngineError("worker_blocked", "media.js did not load"));
        };
        document.head.appendChild(script);
      });
    }
    return mediaEngine;
  }
  function browser() {
    const ua = navigator.userAgent || "";
    const brands = navigator.userAgentData && navigator.userAgentData.brands || [];
    const platform = navigator.userAgentData && navigator.userAgentData.platform || ua;
    let family = "other";
    if (brands.some((b) => /Chromium/i.test(b.brand)) || /Chrome|Chromium|Edg|OPR/i.test(ua)) {
      family = "chromium";
    } else if (/Firefox|FxiOS/i.test(ua)) {
      family = "firefox";
    } else if (/Safari/i.test(ua)) {
      family = "safari";
    }
    let os = "other";
    if (/iPhone|iPad|iPod/i.test(platform)) os = "ios";
    else if (/Mac/i.test(platform)) os = "mac";
    else if (/Win/i.test(platform)) os = "windows";
    else if (/Android|CrOS/i.test(platform)) os = "other";
    else if (/Linux|X11/i.test(platform)) os = "linux";
    return { family, os };
  }
  async function capabilities() {
    const caps2 = {
      lowMemory: typeof navigator.deviceMemory === "number" && navigator.deviceMemory <= 2,
      offscreen: typeof OffscreenCanvas !== "undefined" && typeof createImageBitmap === "function",
      wasm: typeof WebAssembly === "object",
      worker: typeof Worker === "function",
      hevc: false,
      videoDecode: typeof VideoDecoder === "function"
    };
    if (typeof VideoDecoder === "function") {
      try {
        caps2.hevc = (await VideoDecoder.isConfigSupported({
          codec: "hvc1.1.6.L93.B0",
          codedWidth: 1280,
          codedHeight: 720
        })).supported === true;
      } catch {
        caps2.hevc = false;
      }
    }
    const { family } = browser();
    caps2.heic = family === "safari" || caps2.hevc;
    return caps2;
  }

  // src/lib/extensions.js
  var tasks = /* @__PURE__ */ new Map();
  var converters = [];
  var sections = [];
  var messages = /* @__PURE__ */ new Map();
  var listeners = /* @__PURE__ */ new Set();
  var changed = () => {
    for (const listener of listeners) listener();
  };
  function registerMessages(map) {
    if (!map || typeof map !== "object") return;
    for (const [code, text] of Object.entries(map)) {
      if (typeof text === "string" || typeof text === "function") messages.set(code, text);
    }
  }
  function registerTask(name, handler) {
    if (typeof name !== "string" || !handler || typeof handler.run !== "function") return;
    tasks.set(name, handler);
    if (handler.messages) registerMessages(handler.messages);
    changed();
  }
  function registerUploadConverter(converter) {
    if (!converter || typeof converter.test !== "function" || typeof converter.convert !== "function")
      return;
    converters.push(converter);
  }
  function registerScanSection(section) {
    if (!section || typeof section.type !== "string" || typeof section.title !== "string") return;
    const index = sections.findIndex((known) => known.type === section.type);
    if (index >= 0) sections.splice(index, 1, section);
    else sections.push(section);
    changed();
  }
  var extraTasks = () => tasks;
  function taskLabel(name) {
    const handler = tasks.get(name);
    return handler && typeof handler.label === "string" ? handler.label : "";
  }
  function extraMessage(code, context) {
    const text = messages.get(code);
    if (typeof text === "function") {
      try {
        return String(text(context || {}) || "");
      } catch {
        return "";
      }
    }
    return text || "";
  }
  function withScanSections(builtIn) {
    const out = builtIn.slice();
    for (const section of sections) {
      const same = out.findIndex((known) => known.type === section.type);
      if (same >= 0) {
        out.splice(same, 1, section);
        continue;
      }
      const after = section.after ? out.findIndex((known) => known.type === section.after) : -1;
      if (after >= 0) out.splice(after + 1, 0, section);
      else out.push(section);
    }
    return out;
  }
  function converterFor(file) {
    return converters.find((converter) => {
      try {
        return converter.test(file);
      } catch {
        return false;
      }
    });
  }
  function onExtension(listener) {
    listeners.add(listener);
  }
  function installExtensions(api2) {
    const full = {
      ...api2,
      registerTask,
      registerUploadConverter,
      registerScanSection,
      registerMessages
    };
    const queued = Array.isArray(window.converterStudioExtensions) ? window.converterStudioExtensions : [];
    const run = (extension) => {
      try {
        if (typeof extension === "function") extension(full);
      } catch (error) {
        console.error("Converter Studio extension:", error);
      }
    };
    window.converterStudioExtensions = { push: run };
    queued.forEach(run);
  }

  // src/lib/messages.js
  var { __ } = wp.i18n;
  function hevcAdvice() {
    const { family, os } = browser();
    if (os === "linux") {
      return __(
        "Linux browsers cannot decode it. Use Chrome, Edge or Safari on Windows or Mac.",
        "converter-studio"
      );
    }
    if (family === "firefox") {
      return __("Firefox cannot decode it. Use Chrome, Edge or Safari.", "converter-studio");
    }
    if (os === "windows") {
      return __(
        "Windows needs the HEVC Video Extensions from the Microsoft Store for Chrome and Edge to decode it.",
        "converter-studio"
      );
    }
    return __("Use Chrome, Edge or Safari on Windows or Mac.", "converter-studio");
  }
  function messageFor(code, context = {}) {
    switch (code) {
      case "fetch":
        return __(
          "The file could not be downloaded from your site. Files kept on another domain (a CDN or cloud storage) cannot be converted in the browser.",
          "converter-studio"
        );
      case "decode":
        return __("This browser could not read the image.", "converter-studio");
      case "encode":
        return __("The encoder failed on this file.", "converter-studio");
      case "heic_unsupported":
        return `${__("This browser can’t decode HEIC photos.", "converter-studio")} ${hevcAdvice()}`;
      case "hevc_unsupported":
        return `${__("This browser can’t decode HEVC video.", "converter-studio")} ${hevcAdvice()}`;
      case "video_decode":
        return __("This browser could not decode the video.", "converter-studio");
      case "no_video":
        return __("The file has no video track.", "converter-studio");
      case "upload":
        return __("The result could not be saved on your site.", "converter-studio");
      case "memory":
        return __(
          "The converter ran out of memory on this file. Retry with another engine (the desktop app has the most room).",
          "converter-studio"
        );
      case "missing":
        return __("The file is missing from the uploads folder.", "converter-studio");
      case "timeout":
        return __(
          "The conversion took too long and stopped. Retry, or use a faster engine for this file (the desktop app).",
          "converter-studio"
        );
      case "desktop_limit":
        return __(
          "This file is larger than the desktop app converts for free (500 MB per file, plus a few larger files each month). A converter.studio plan removes the limit.",
          "converter-studio"
        );
      case "office_missing":
        return __(
          "The desktop app needs LibreOffice to make PDFs. Install it from the app (it offers to), then click Retry.",
          "converter-studio"
        );
      case "office_convert":
        return __("LibreOffice could not convert this document.", "converter-studio");
      case "server_too_long":
        return __(
          "Too long to convert on this server within one request. The browser or the desktop app converts it.",
          "converter-studio"
        );
      case "needs_desktop":
        return __(
          "Needs the desktop app: browsers and web servers cannot make PDFs from Office documents.",
          "converter-studio"
        );
      case "attempts":
        return __(
          "Tried three times without a result: each time the page was closed or the browser stopped. Retry with this page open.",
          "converter-studio"
        );
      case "worker_blocked":
        return __(
          "This page could not start the converter. Your site’s Content Security Policy may block web workers: allow worker-src 'self' blob: in wp-admin.",
          "converter-studio"
        );
      case "wasm_blocked":
        return __(
          "Your site’s Content Security Policy blocks WebAssembly, which the AVIF and WebP encoders need: add 'wasm-unsafe-eval' to script-src in wp-admin.",
          "converter-studio"
        );
      case "wasm_missing":
        return __(
          "The encoder files could not be loaded from the plugin folder. Reinstall the plugin.",
          "converter-studio"
        );
      case "low_memory":
        return __(
          "This device has too little memory to convert images in the browser. Use a computer with more memory.",
          "converter-studio"
        );
      case "unsupported_browser":
        return __(
          "This browser is too old to convert images. Use a current version of Chrome, Edge, Firefox or Safari.",
          "converter-studio"
        );
      default:
        return extraMessage(code, context) || __("Something went wrong.", "converter-studio");
    }
  }
  function formatBytes(bytes) {
    const units = ["B", "KB", "MB", "GB", "TB"];
    let value = Math.max(0, bytes);
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
      value /= 1024;
      unit += 1;
    }
    const digits = unit === 0 || value >= 100 ? 0 : 1;
    return `${value.toFixed(digits)} ${units[unit]}`;
  }

  // src/lib/animated.js
  function isAnimated(buffer) {
    const bytes = new Uint8Array(buffer);
    const ascii = (start, length) => String.fromCharCode(...bytes.subarray(start, start + length));
    if (bytes.length < 16) return false;
    if (ascii(0, 3) === "GIF") return gifFrames(bytes) > 1;
    if (bytes[0] === 137 && ascii(1, 3) === "PNG") return pngHasAnimation(bytes, ascii);
    if (ascii(0, 4) === "RIFF" && ascii(8, 4) === "WEBP") return webpHasAnimation(bytes, ascii);
    return false;
  }
  function gifFrames(bytes) {
    let pos = 13;
    const flags = bytes[10];
    if (flags & 128) pos += 3 * (1 << (flags & 7) + 1);
    let frames = 0;
    const skipSubBlocks = () => {
      while (pos < bytes.length) {
        const size = bytes[pos];
        pos += 1;
        if (size === 0) return;
        pos += size;
      }
    };
    while (pos < bytes.length) {
      const block = bytes[pos];
      pos += 1;
      if (block === 44) {
        frames += 1;
        if (frames > 1) return frames;
        const local = bytes[pos + 8];
        pos += 9;
        if (local & 128) pos += 3 * (1 << (local & 7) + 1);
        pos += 1;
        skipSubBlocks();
      } else if (block === 33) {
        pos += 1;
        skipSubBlocks();
      } else {
        break;
      }
    }
    return frames;
  }
  function pngHasAnimation(bytes, ascii) {
    let pos = 8;
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    while (pos + 8 <= bytes.length) {
      const length = view.getUint32(pos);
      const type = ascii(pos + 4, 4);
      if (type === "acTL") return true;
      if (type === "IDAT") return false;
      pos += 12 + length;
    }
    return false;
  }
  function webpHasAnimation(bytes, ascii) {
    if (ascii(12, 4) === "VP8X" && bytes.length > 20) return (bytes[20] & 2) !== 0;
    return false;
  }

  // src/lib/tasks.js
  var JPEG_QUALITY = 82;
  async function download(url, signal) {
    let response;
    try {
      response = await fetch(url, { credentials: "same-origin", cache: "no-store", signal });
    } catch {
      throw new EngineError(signal && signal.aborted ? "timeout" : "fetch");
    }
    if (!response.ok) throw new EngineError(response.status === 404 ? "missing" : "fetch");
    return response;
  }
  async function upload(job, parts, signal) {
    if (signal && signal.aborted) throw new EngineError("timeout");
    try {
      return await completeJob(job.id, job.task, { ...parts, claim: job.claim || "" });
    } catch (error) {
      throw new EngineError("upload", error && error.message);
    }
  }
  var baseName = (title, fallback) => (title || fallback || "file").replace(/[\\/:*?"<>|]+/g, "-").slice(0, 80);
  var batchSize = (config3) => Math.max(1, Math.min(10, (config3.maxFiles || 20) - 1));
  async function modern(job, ctx) {
    const extension = job.format === "image/webp" ? "webp" : "avif";
    if (["image/gif", "image/png", "image/webp"].includes(job.mime)) {
      const full = await (await download(job.url, ctx.signal)).arrayBuffer();
      if (isAnimated(full)) {
        await upload(job, { manifest: JSON.stringify({ animated: true }) }, ctx.signal);
        return { animated: true };
      }
    }
    const made = [];
    const skipped = {};
    let saved = 0;
    await Promise.all(
      job.files.map(async (file) => {
        const response = await download(file.url, ctx.signal);
        const mime = response.headers.get("content-type") || job.mime;
        const buffer = await response.arrayBuffer();
        const original = buffer.byteLength;
        let result;
        try {
          result = await ctx.pool.convert(buffer, { mime, to: job.format, quality: job.quality });
        } catch (error) {
          if (error.code === "decode" || error.code === "encode") {
            skipped[file.key] = error.code;
            return;
          }
          throw error;
        }
        ctx.onImage?.();
        if (result.buffer.byteLength >= original) {
          skipped[file.key] = "larger";
          return;
        }
        made.push([file.key, new Blob([result.buffer], { type: job.format })]);
        saved += original - result.buffer.byteLength;
      })
    );
    const errors = Object.values(skipped).filter((reason) => reason !== "larger");
    if (!made.length && errors.length === job.files.length) {
      throw new EngineError(errors[0]);
    }
    const size = batchSize(ctx.config);
    const batches = [];
    for (let i = 0; i < made.length; i += size) batches.push(made.slice(i, i + size));
    if (!batches.length) batches.push([]);
    for (const [index, batch] of batches.entries()) {
      const last = index === batches.length - 1;
      const parts = {};
      const files = {};
      batch.forEach(([key, blob], n) => {
        files[key] = `f${n}`;
        parts[`f${n}`] = [blob, `${key}.${extension}`];
      });
      await upload(
        job,
        {
          ...parts,
          manifest: JSON.stringify({ format: job.format, files, skipped: last ? skipped : {} }),
          partial: last ? "0" : "1"
        },
        ctx.signal
      );
    }
    return { saved };
  }
  async function compress(job, ctx) {
    const made = [];
    const skipped = {};
    let saved = 0;
    await Promise.all(
      job.files.map(async (file) => {
        const buffer = await (await download(file.url, ctx.signal)).arrayBuffer();
        const original = buffer.byteLength;
        let result;
        try {
          result = await ctx.pool.compress(buffer, {
            mime: file.mime,
            quality: job.quality,
            strip: Boolean(job.strip),
            profile: file.profile || "none",
            gray: Boolean(file.gray)
          });
        } catch (error) {
          if (["decode", "encode", "profile"].includes(error.code)) {
            skipped[file.key] = error.code;
            return;
          }
          throw error;
        }
        ctx.onImage?.();
        if (result.buffer.byteLength > Math.floor(original * 0.95)) {
          skipped[file.key] = "larger";
          return;
        }
        made.push([file.key, new Blob([result.buffer], { type: file.mime })]);
        saved += original - result.buffer.byteLength;
      })
    );
    const errors = Object.values(skipped).filter(
      (reason) => reason === "decode" || reason === "encode"
    );
    if (!made.length && errors.length === job.files.length) {
      throw new EngineError(errors[0]);
    }
    const size = batchSize(ctx.config);
    const batches = [];
    for (let i = 0; i < made.length; i += size) batches.push(made.slice(i, i + size));
    if (!batches.length) batches.push([]);
    for (const [index, batch] of batches.entries()) {
      const last = index === batches.length - 1;
      const parts = {};
      const files = {};
      batch.forEach(([key, blob], n) => {
        files[key] = `f${n}`;
        parts[`f${n}`] = [blob, key];
      });
      await upload(
        job,
        {
          ...parts,
          manifest: JSON.stringify({ files, skipped: last ? skipped : {} }),
          partial: last ? "0" : "1"
        },
        ctx.signal
      );
    }
    return { saved };
  }
  async function heic(job, ctx) {
    const media = await loadMedia(ctx.config.dist + "media.js");
    const blob = await (await download(job.url, ctx.signal)).blob();
    let jpeg;
    try {
      jpeg = await media.heicToJpeg(blob, { max: job.max || 0, quality: 0.9 });
    } catch (error) {
      throw new EngineError(error.code || "decode", error.message);
    }
    ctx.onImage?.();
    await upload(
      job,
      { image: [jpeg.blob, `${baseName(job.title, "photo")}.jpg`], scaled: jpeg.scaled ? "1" : "0" },
      ctx.signal
    );
    return {};
  }
  async function resize(job, ctx) {
    const buffer = await (await download(job.url, ctx.signal)).arrayBuffer();
    if (isAnimated(buffer)) {
      await upload(job, { animated: "1" }, ctx.signal);
      return {};
    }
    const result = await ctx.pool.convert(buffer, {
      mime: job.mime,
      to: job.mime,
      quality: job.mime === "image/png" ? 100 : JPEG_QUALITY,
      maxSide: job.max
    });
    ctx.onImage?.();
    const extension = { "image/jpeg": "jpg", "image/png": "png", "image/webp": "webp" }[job.mime];
    await upload(
      job,
      { image: [new Blob([result.buffer], { type: job.mime }), `resized.${extension}`] },
      ctx.signal
    );
    return {};
  }
  async function poster(job, ctx) {
    const media = await loadMedia(ctx.config.dist + "media.js");
    const blob = await (await download(job.url, ctx.signal)).blob();
    let jpeg;
    try {
      jpeg = await media.posterFrom(blob);
    } catch (error) {
      throw new EngineError(error.code || "video_decode", error.message);
    }
    return upload(job, { poster: [jpeg, `${baseName(job.title, "video")}-poster.jpg`] }, ctx.signal);
  }
  var TASKS = { modern, heic, resize, compress, poster };
  var taskApi = { download, upload, baseName, loadMedia, EngineError };

  // src/lib/runner.js
  var MINUTE = 60 * 1e3;
  var DESKTOP_WAIT = 3 * MINUTE;
  function timeLimit(job) {
    const extra = extraTasks().get(job.task);
    if (extra && typeof extra.timeLimit === "function") return extra.timeLimit(job);
    return job.task === "modern" || job.task === "compress" ? 10 * MINUTE : 5 * MINUTE;
  }
  var Runner = class {
    constructor(config3, { onChange } = {}) {
      this.config = config3;
      this.onChange = onChange || (() => {
      });
      this.state = "starting";
      this.engine = config3.engine || "auto";
      this.server = config3.server || { tasks: [] };
      this.engines = config3.engines || {};
      this.blockedCode = "";
      this.current = null;
      this.serverBusy = false;
      this.desktopActive = false;
      this.desktopAsked = 0;
      this.done = 0;
      this.failed = 0;
      this.images = 0;
      this.queued = 0;
      this.lastError = null;
      this.caps = null;
      this.pool = null;
      this.poolReady = false;
      this.loop = null;
      this.serverLoop = null;
    }
    /**
     * Checks the browser, then starts working. The server works whatever this browser can do. No worker
     * starts until a task that needs one is taken: a page with nothing to convert loads none.
     */
    async start() {
      this.caps = await capabilities();
      if (!this.caps.offscreen || !this.caps.wasm || !this.caps.worker) {
        this.block("unsupported_browser");
        return;
      }
      if (this.caps.lowMemory) {
        this.block("low_memory");
        return;
      }
      const dist = this.config.dist;
      this.pool = new ImagePool(dist + "image-worker.js", {
        avif: dist + "avif_enc.wasm",
        webp: dist + "webp_enc.wasm",
        jpeg: dist + "mozjpeg_enc.wasm",
        oxipng: dist + "squoosh_oxipng_bg.wasm"
      });
      this.setState("idle");
      window.addEventListener("pagehide", () => this.leave());
      this.kick();
    }
    /** Releases the task this page holds (the page is going away). */
    leave() {
      const job = this.current && this.current.job;
      const nonce = wp.apiFetch && wp.apiFetch.nonceMiddleware && wp.apiFetch.nonceMiddleware.nonce;
      if (!job || !job.claim || !nonce || !this.config.restRoot || !navigator.sendBeacon) return;
      const root = this.config.restRoot;
      const url = new URL(root.includes("rest_route=") ? root : `${root}/`, location.href);
      if (root.includes("rest_route=")) {
        url.searchParams.set(
          "rest_route",
          `${url.searchParams.get("rest_route")}/jobs/${job.id}/${job.task}/release`
        );
      } else {
        url.pathname = `${url.pathname}jobs/${job.id}/${job.task}/release`;
      }
      url.searchParams.set("_wpnonce", nonce);
      const body = new FormData();
      body.append("claim", job.claim);
      navigator.sendBeacon(url.toString(), body);
    }
    /**
     * The first image task checks that a worker starts and answers (a CSP without worker-src for this site
     * fails here). When it does not, the task goes back to the queue and the page says why.
     */
    async ready(job) {
      if (this.poolReady || !["modern", "resize", "compress"].includes(job.task)) return true;
      try {
        await this.pool.ping();
        this.poolReady = true;
        return true;
      } catch (error) {
        await releaseJob(job).catch(() => {
        });
        this.block(error.code || "worker_blocked");
        return false;
      }
    }
    /** Whether the desktop app has the queue now: it reported a running run, or was just asked to. */
    leftToDesktop() {
      return this.engine === "desktop" || this.desktopActive || Date.now() - this.desktopAsked < DESKTOP_WAIT;
    }
    /** The tasks the server takes on this page (or an engine another plugin added, through the server). */
    serverTasks() {
      if (this.leftToDesktop()) return [];
      if (this.engines[this.engine]) return this.engines[this.engine].tasks || [];
      if (!["auto", "server"].includes(this.engine)) return [];
      return this.server.tasks || [];
    }
    /** What the page says while the server works: this server, or an added engine's own words. */
    serverWorking() {
      const extra = this.engines[this.engine];
      return extra && extra.working ? extra.working : "";
    }
    /**
     * The tasks this browser takes. HEIC and HEVC wait in the queue for a browser that can; Office
     * documents for the desktop app.
     */
    tasks() {
      if (!this.caps || !["auto", "browser"].includes(this.engine) || this.leftToDesktop()) return [];
      const tasks2 = ["resize", "modern", "compress"];
      if (this.caps.heic) tasks2.unshift("heic");
      if (this.caps.videoDecode) tasks2.push("poster");
      for (const [name, handler] of extraTasks()) {
        if (typeof handler.available !== "function" || handler.available(this.caps)) tasks2.push(name);
      }
      return tasks2;
    }
    /** With Automatic, what the server does is left to it, unless it gave up on a task (a long one). */
    leftover() {
      const server = this.engine === "auto" ? this.server.tasks || [] : [];
      return this.tasks().filter((task) => server.includes(task));
    }
    /** The page's engine (its picker): auto, browser, server, desktop or one another plugin added. */
    setEngine(engine) {
      this.engine = engine;
      this.onChange(this);
      this.kick();
    }
    /** "Do it with the desktop app": the page leaves the queue alone for a while. */
    askDesktop() {
      this.desktopAsked = Date.now();
      this.onChange(this);
    }
    /** The page works again (the app did not open, or it finished). */
    cancelDesktop() {
      this.desktopAsked = 0;
      this.onChange(this);
      this.kick();
    }
    /** From the site: whether a desktop app is working through the queue now. */
    setDesktopActive(active) {
      if (active === this.desktopActive) return;
      this.desktopActive = active;
      if (!active) this.desktopAsked = 0;
      this.onChange(this);
      if (!active) this.kick();
    }
    block(code) {
      this.blockedCode = code;
      this.setState("blocked");
      this.kick();
    }
    setState(state) {
      this.state = state;
      this.onChange(this);
    }
    pause() {
      if (this.state === "blocked") return;
      this.setState("paused");
    }
    resume() {
      if (this.state !== "paused") return;
      this.setState("idle");
      this.kick();
    }
    /** Looks for work now (after an upload, a "Convert" click, or a heartbeat). */
    kick() {
      if (this.state === "paused" || this.state === "starting") return;
      if (!this.serverLoop && this.serverTasks().length) {
        this.serverLoop = this.workOnServer().finally(() => {
          this.serverLoop = null;
        });
      }
      if (this.loop || !["idle", "running"].includes(this.state) || !this.tasks().length) return;
      this.loop = this.work().finally(() => {
        this.loop = null;
      });
    }
    /** The web server works in steps of about 20 seconds, one task at a time, while the page is open. */
    async workOnServer() {
      this.serverBusy = true;
      this.onChange(this);
      let errors = 0;
      try {
        for (; ; ) {
          if (this.state === "paused" || !this.serverTasks().length) return;
          let step;
          try {
            step = await serverWork(
              this.engines[this.engine] ? this.engine : this.engine === "auto" ? "auto" : "server"
            );
            errors = 0;
          } catch (error) {
            this.lastError = { code: "other", message: error && error.message };
            errors += 1;
            if (errors >= 3) return;
            await new Promise((resolve) => setTimeout(resolve, 3e3));
            continue;
          }
          if (step.busy) {
            await new Promise((resolve) => setTimeout(resolve, 5e3));
            continue;
          }
          this.done += step.done;
          this.failed += step.failed;
          this.queued = step.left;
          for (const item of step.items || []) {
            if (!["done", "partial", "released"].includes(item.outcome)) {
              this.lastError = { job: item, code: item.outcome };
            }
          }
          this.onChange(this);
          if (!step.more) return;
        }
      } finally {
        this.serverBusy = false;
        this.onChange(this);
      }
    }
    async work() {
      this.setState("running");
      for (; ; ) {
        if (this.state !== "running") return;
        const tasks2 = this.tasks();
        if (!tasks2.length) break;
        let response;
        try {
          response = await claim(tasks2, 1, this.caps.hevc, this.leftover());
        } catch (error) {
          this.lastError = error;
          break;
        }
        this.queued = sumQueue(response.queue);
        if (!response.jobs.length) break;
        for (const job of response.jobs) {
          if (!await this.ready(job)) return;
          await this.run(job);
        }
      }
      if (this.state === "running") this.setState("idle");
    }
    async run(job) {
      this.current = { job, progress: 0 };
      this.onChange(this);
      const abort = new AbortController();
      const renew = setInterval(() => {
        renewJob(job).catch(() => {
        });
      }, 2 * MINUTE);
      let timer = 0;
      const timeout = new Promise((_, reject) => {
        timer = setTimeout(() => {
          abort.abort();
          reject(new EngineError("timeout"));
        }, timeLimit(job));
      });
      try {
        await Promise.race([
          (TASKS[job.task] || extraTasks().get(job.task).run)(job, {
            api: taskApi,
            config: this.config,
            pool: this.pool,
            signal: abort.signal,
            onImage: () => {
              this.images += 1;
            },
            onProgress: (fraction) => {
              this.current.progress = fraction;
              this.onChange(this);
            }
          }),
          timeout
        ]);
        this.done += 1;
      } catch (error) {
        const code = error instanceof EngineError ? error.code : "other";
        if (code === "timeout") {
          this.pool.terminate();
        }
        if (BLOCKING_CODES.includes(code)) {
          await releaseJob(job).catch(() => {
          });
          this.block(code);
        } else {
          this.failed += 1;
          this.lastError = { job, code };
          try {
            await failJob(job, code);
          } catch {
          }
        }
      } finally {
        clearInterval(renew);
        clearTimeout(timer);
        this.current = null;
        this.onChange(this);
      }
    }
  };
  function sumQueue(queue) {
    if (!queue || !queue.queued) return 0;
    return Object.values(queue.queued).reduce((sum, n) => sum + n, 0);
  }
  function watchHeartbeat(runner) {
    if (window.jQuery) {
      const $ = window.jQuery;
      $(document).on("heartbeat-send", (_event, data) => {
        data.converter_studio_queue = 1;
      });
      $(document).on("heartbeat-tick", (_event, data) => {
        if (typeof data.converter_studio_desktop === "boolean") {
          runner.setDesktopActive(data.converter_studio_desktop);
        }
        if (typeof data.converter_studio_queue === "number") {
          runner.queued = data.converter_studio_queue;
          if (data.converter_studio_queue > 0) runner.kick();
          runner.onChange(runner);
        }
      });
    }
    const fallback = () => {
      if (!(window.wp && window.wp.heartbeat)) setInterval(() => runner.kick(), MINUTE);
    };
    if (document.readyState === "complete") fallback();
    else window.addEventListener("load", fallback, { once: true });
  }

  // src/lib/desktop.js
  var { __: __2, _n, sprintf } = wp.i18n;
  function launch(link) {
    if (browser().family === "firefox") {
      const frame = h("iframe", { src: link, hidden: true, title: "" });
      document.body.append(frame);
      setTimeout(() => frame.remove(), 1e4);
      return;
    }
    window.location.href = link;
  }
  var ago = (seconds) => seconds < 60 ? sprintf(
    /* translators: %d: seconds. */
    _n(
      "%d second ago",
      "%d seconds ago",
      seconds,
      "converter-studio"
    ),
    seconds
  ) : sprintf(
    /* translators: %d: minutes. */
    _n(
      "%d minute ago",
      "%d minutes ago",
      Math.round(seconds / 60),
      "converter-studio"
    ),
    Math.round(seconds / 60)
  );
  function desktopPanel(config3, runner, { onStatus } = {}) {
    const box = document.getElementById("cvs-desktop-status");
    let runs = [];
    let left = 0;
    let hint = false;
    let timer = 0;
    const draw = () => {
      if (!box) return;
      const waiting = runner.desktopAsked && !runs.some((run) => run.active);
      render(
        box,
        runs.map(
          (run) => h(
            "p",
            { class: "cvs-desktop-run", "data-state": run.state },
            h("strong", {}, run.name),
            " ",
            run.state === "running" && run.active ? __2("is converting your media.", "converter-studio") : run.state === "paused" && run.active ? __2("is paused.", "converter-studio") : run.state === "finished" ? __2("finished.", "converter-studio") : __2("stopped.", "converter-studio"),
            " ",
            sprintf(
              /* translators: 1: files converted, 2: files that failed. */
              __2("%1$d done, %2$d failed.", "converter-studio"),
              run.done,
              run.failed
            ),
            " ",
            run.active ? sprintf(
              /* translators: %d: tasks still queued. */
              _n("%d task left.", "%d tasks left.", left, "converter-studio"),
              left
            ) : "",
            " ",
            h(
              "span",
              { class: "cvs-muted" },
              sprintf(
                /* translators: %s: "5 seconds ago". */
                __2("Last seen %s.", "converter-studio"),
                ago(run.seen)
              )
            )
          )
        ),
        waiting ? h(
          "p",
          { class: "cvs-muted" },
          __2(
            "Waiting for the desktop app. It asks on your computer before it starts; this page leaves the work to it.",
            "converter-studio"
          )
        ) : null,
        waiting && hint ? h(
          "p",
          { class: "cvs-desktop-hint" },
          __2("Didn’t open?", "converter-studio"),
          " ",
          h(
            "a",
            { href: config3.download, target: "_blank", rel: "noopener" },
            __2("Download Converter Studio", "converter-studio")
          ),
          " ",
          __2(
            "(free, for Windows, macOS and Linux), then click the button again.",
            "converter-studio"
          ),
          " ",
          h(
            "button",
            {
              type: "button",
              class: "button-link",
              onclick: () => {
                hint = false;
                runner.cancelDesktop();
                draw();
              }
            },
            __2("Convert on this page instead", "converter-studio")
          )
        ) : null
      );
    };
    const poll = async () => {
      let status;
      try {
        status = await getStatus();
      } catch {
        return;
      }
      runs = status.desktop || [];
      left = sumQueue(status.queue);
      runner.setDesktopActive(runs.some((run) => run.active && run.state === "running"));
      draw();
      if (onStatus) onStatus(status);
    };
    const watch = () => {
      clearTimeout(timer);
      const busy = runner.desktopAsked || runs.some((run) => run.active);
      if (!busy) return;
      timer = setTimeout(() => poll().finally(watch), 5e3);
    };
    const open = async (prepare) => {
      runner.askDesktop();
      hint = false;
      draw();
      try {
        if (prepare) await prepare();
        const { link } = await desktopCode();
        launch(link);
      } catch (error) {
        runner.cancelDesktop();
        draw();
        notice(error && error.message || messageFor("other"), "error", "cvs-desktop-error");
        return;
      }
      setTimeout(() => {
        if (document.visibilityState === "visible" && document.hasFocus() && !runs.some((run) => run.active)) {
          hint = true;
          draw();
        }
      }, 3e3);
      watch();
    };
    document.getElementById("cvs-desktop-start")?.addEventListener("click", (event) => {
      event.target.disabled = true;
      open().finally(() => {
        event.target.disabled = false;
      });
    });
    const update = (status) => {
      runs = status.desktop || [];
      left = sumQueue(status.queue);
      runner.setDesktopActive(runs.some((run) => run.active && run.state === "running"));
      draw();
      watch();
    };
    poll().finally(watch);
    return { open, update };
  }

  // src/lib/engines.js
  function enginePicker(runner) {
    const card = document.getElementById("cvs-engine-card");
    if (!card) return { update() {
    } };
    for (const input of card.querySelectorAll('input[name="cvs-engine"]')) {
      input.addEventListener("change", () => {
        if (input.checked) runner.setEngine(input.value);
      });
    }
    const update = () => {
      const option = card.querySelector('.cvs-engine[data-engine="browser"]');
      if (!option || runner.state !== "blocked" || option.classList.contains("cvs-engine-off"))
        return;
      option.classList.add("cvs-engine-off");
      const input = option.querySelector("input");
      if (input) input.disabled = true;
      const reason = option.querySelector(".cvs-engine-reason");
      if (reason) {
        reason.textContent = messageFor(runner.blockedCode);
        reason.hidden = false;
      }
    };
    return { update };
  }

  // src/lib/overview.js
  var { __: __3, _n: _n2, sprintf: sprintf2 } = wp.i18n;
  var TASK_LABELS = () => ({
    heic: __3("HEIC photos to JPEG", "converter-studio"),
    resize: __3("Oversized originals to shrink", "converter-studio"),
    modern: __3("Images to get AVIF/WebP copies", "converter-studio"),
    compress: __3("Images to compress", "converter-studio"),
    poster: __3("Videos needing a poster image", "converter-studio"),
    office: __3("Office documents to PDF (desktop app)", "converter-studio")
  });
  function overview(config3, runner, desktop) {
    const queueBox = document.getElementById("cvs-queue");
    const savingsBox = document.getElementById("cvs-savings");
    const compressBox = document.getElementById("cvs-compress-totals");
    let status = null;
    let checkedSample = false;
    const refresh = async () => {
      try {
        status = await getStatus();
      } catch {
        return;
      }
      runner.queued = sumQueue(status.queue);
      if (desktop) desktop.update(status);
      draw();
      checkSample(status.sample);
    };
    const draw = () => {
      if (!status) return;
      drawQueue();
      drawSavings();
      drawCompress();
    };
    const drawCompress = () => {
      const t = status.compress;
      if (!compressBox || !t) return;
      if (!t.images) {
        render(compressBox, h("p", {}, __3("No compressed versions yet.", "converter-studio")));
        return;
      }
      const percent = t.before ? Math.round(t.saved / t.before * 100) : 0;
      render(
        compressBox,
        h(
          "p",
          { class: "cvs-big" },
          sprintf2(
            /* translators: 1: bytes saved, 2: percent. */
            __3("%1$s saved (%2$d%%)", "converter-studio"),
            formatBytes(t.saved),
            percent
          )
        ),
        h(
          "p",
          {},
          sprintf2(
            /* translators: 1: number of images, 2: size before, 3: size after. */
            _n2(
              "%1$d image: %2$s before, %3$s now.",
              "%1$d images: %2$s before, %3$s now.",
              t.images,
              "converter-studio"
            ),
            t.images,
            formatBytes(t.before),
            formatBytes(t.after)
          )
        ),
        h(
          "p",
          { class: "cvs-muted" },
          __3(
            "Visitors get the compressed versions; your original files are kept as they are.",
            "converter-studio"
          )
        )
      );
    };
    const drawQueue = () => {
      const labels = TASK_LABELS();
      const queued = status.queue.queued;
      const total = sumQueue(status.queue);
      const rows = Object.keys(queued).filter((task) => queued[task] > 0).map((task) => h("li", {}, `${labels[task] || taskLabel(task) || task}: ${queued[task]}`));
      let state;
      const engine = runner.leftToDesktop() ? "desktop" : runner.serverBusy && !runner.current ? "server" : "";
      switch (engine || runner.state) {
        case "desktop":
          state = h(
            "p",
            {},
            __3(
              "The desktop app does the work on this page: “Do it with the desktop app” starts it, and its progress shows below.",
              "converter-studio"
            )
          );
          break;
        case "server":
          state = h(
            "p",
            {},
            runner.serverWorking() || __3("Converting on your server…", "converter-studio")
          );
          break;
        case "blocked":
          state = h("p", { class: "cvs-error" }, messageFor(runner.blockedCode));
          break;
        case "paused":
          state = h("p", {}, __3("Paused on this page.", "converter-studio"));
          break;
        case "running":
          state = runner.current ? h(
            "p",
            {},
            sprintf2(
              /* translators: %s: file title. */
              __3("Converting “%s”…", "converter-studio"),
              runner.current.job.title
            ),
            runner.current.progress ? ` ${Math.round(runner.current.progress * 100)}%` : ""
          ) : h("p", {}, __3("Looking for work…", "converter-studio"));
          break;
        case "starting":
          state = h("p", {}, __3("Checking this browser…", "converter-studio"));
          break;
        default:
          state = h(
            "p",
            {},
            total ? __3(
              "Waiting. The queued files need a browser that can decode them, or another engine (see the health scan).",
              "converter-studio"
            ) : __3(
              "Nothing to convert. New uploads are picked up automatically.",
              "converter-studio"
            )
          );
      }
      const session = runner.done || runner.failed ? h(
        "p",
        { class: "cvs-muted" },
        sprintf2(
          /* translators: 1: files converted, 2: files that failed. */
          __3("On this page: %1$d done, %2$d failed.", "converter-studio"),
          runner.done,
          runner.failed
        ),
        runner.lastError && runner.lastError.code ? ` ${messageFor(runner.lastError.code, config3)}` : ""
      ) : null;
      const buttons = h(
        "p",
        { class: "cvs-actions" },
        runner.state === "paused" ? h(
          "button",
          { type: "button", class: "button", onclick: () => runner.resume() },
          __3("Resume", "converter-studio")
        ) : runner.state !== "blocked" ? h(
          "button",
          { type: "button", class: "button", onclick: () => runner.pause() },
          __3("Pause", "converter-studio")
        ) : null,
        config3.canManage && total ? h(
          "button",
          {
            type: "button",
            class: "button-link cvs-link-danger",
            onclick: () => {
              if (!window.confirm(
                __3("Empty the queue? Work already done is kept.", "converter-studio")
              ))
                return;
              runner.pause();
              stopQueue().then(refresh).catch(
                (error) => notice(
                  error && error.message || messageFor("other"),
                  "error",
                  "cvs-action-error"
                )
              ).finally(() => runner.resume());
            }
          },
          __3("Empty the queue", "converter-studio")
        ) : null
      );
      render(
        queueBox,
        h(
          "p",
          { class: "cvs-big" },
          sprintf2(
            /* translators: %d: number of queued tasks. */
            _n2("%d file queued", "%d files queued", total, "converter-studio"),
            total
          )
        ),
        rows.length ? h("ul", { class: "cvs-list" }, rows) : null,
        state,
        status.queue.failed ? h(
          "p",
          {},
          sprintf2(
            /* translators: %d: number of files. */
            _n2(
              "%d file could not be converted.",
              "%d files could not be converted.",
              status.queue.failed,
              "converter-studio"
            ),
            status.queue.failed
          ),
          " ",
          h(
            "a",
            { href: `${config3.mediaUrl}?page=converter-studio&tab=scan` },
            __3("See the health scan", "converter-studio")
          )
        ) : null,
        session,
        buttons
      );
    };
    const drawSavings = () => {
      const t = status.totals;
      if (!t.images) {
        render(savingsBox, h("p", {}, __3("No copies yet.", "converter-studio")));
        return;
      }
      const percent = t.original ? Math.round(t.saved / t.original * 100) : 0;
      render(
        savingsBox,
        h(
          "p",
          { class: "cvs-big" },
          sprintf2(
            /* translators: 1: bytes saved, 2: percent. */
            __3(
              "%1$s saved (%2$d%%)",
              "converter-studio"
            ),
            formatBytes(t.saved),
            percent
          )
        ),
        h(
          "p",
          {},
          sprintf2(
            /* translators: 1: number of images, 2: size of the originals, 3: size of the copies. */
            _n2(
              "%1$d image: originals %2$s, copies %3$s. Visitors whose browsers show AVIF or WebP download the copies.",
              "%1$d images: originals %2$s, copies %3$s. Visitors whose browsers show AVIF or WebP download the copies.",
              t.images,
              "converter-studio"
            ),
            t.images,
            formatBytes(t.original),
            formatBytes(t.copies)
          )
        )
      );
    };
    const checkSample = async (url) => {
      if (!url || checkedSample) return;
      checkedSample = true;
      try {
        const response = await fetch(url, { method: "HEAD", cache: "no-store" });
        const type = response.headers.get("content-type") || "";
        if (response.ok && !/^image\/(avif|webp)/.test(type)) {
          notice(
            sprintf2(
              /* translators: %s: the content type the server sent. */
              __3(
                "Your web server sends the copies as “%s” instead of image/avif or image/webp. Add the types to its configuration: for Apache, “AddType image/avif .avif” and “AddType image/webp .webp” in .htaccess; for nginx, “image/avif avif;” and “image/webp webp;” in mime.types.",
                "converter-studio"
              ),
              type || "?"
            ),
            "warning",
            "cvs-mime-notice"
          );
        }
      } catch {
      }
    };
    const showError = (error) => notice(error && error.message || messageFor("other"), "error", "cvs-action-error");
    const enqueueAll = async (task) => {
      let after = 0;
      let added = 0;
      do {
        const result = await enqueue(task, { all: true, after });
        added += result.added;
        after = result.next;
        render(
          queueBox,
          h(
            "p",
            {},
            sprintf2(
              /* translators: %d: number of images. */
              __3(
                "Queuing images… %d so far",
                "converter-studio"
              ),
              added
            )
          )
        );
      } while (after);
      return added;
    };
    const queuedNotice = (added) => notice(
      sprintf2(
        /* translators: %d: number of images. */
        _n2(
          "%d image queued. Keep this page open while it converts.",
          "%d images queued. Keep this page open while they convert.",
          added,
          "converter-studio"
        ),
        added
      ),
      "info",
      "cvs-bulk-notice"
    );
    const bulkStart = document.getElementById("cvs-bulk-start");
    const startBulk = async () => {
      bulkStart.disabled = true;
      let added;
      try {
        added = await enqueueAll("modern");
        if (config3.settings && config3.settings.resize) await enqueueAll("resize");
        if (config3.settings && config3.settings.compress) await enqueueAll("compress");
      } finally {
        bulkStart.disabled = false;
      }
      queuedNotice(added);
      await refresh();
      runner.kick();
    };
    bulkStart?.addEventListener("click", () => startBulk().catch(showError));
    const compressStart = document.getElementById("cvs-compress-start");
    compressStart?.addEventListener("click", () => {
      compressStart.disabled = true;
      enqueueAll("compress").then(async (added) => {
        queuedNotice(added);
        await refresh();
        runner.kick();
      }).catch(showError).finally(() => {
        compressStart.disabled = false;
      });
    });
    const compressRestore = document.getElementById("cvs-compress-restore");
    compressRestore?.addEventListener(
      "click",
      () => (async () => {
        if (!window.confirm(
          __3(
            "Use the originals of every compressed image again? Their compressed versions are deleted, and the images are not compressed again unless you ask for it.",
            "converter-studio"
          )
        )) {
          return;
        }
        compressRestore.disabled = true;
        runner.pause();
        let after = 0;
        let done = 0;
        try {
          do {
            const result = await compressAll("restore", after);
            done += result.done;
            after = result.next;
          } while (after);
        } finally {
          compressRestore.disabled = false;
          runner.resume();
        }
        notice(
          sprintf2(
            /* translators: %d: number of images. */
            _n2(
              "The originals of %d image are served again. If you use a page cache or a CDN, clear it.",
              "The originals of %d images are served again. If you use a page cache or a CDN, clear it.",
              done,
              "converter-studio"
            ),
            done
          ),
          "success",
          "cvs-compress-notice"
        );
        await refresh();
      })().catch(showError)
    );
    if (config3.start && config3.start.length) {
      (async () => {
        let added = 0;
        for (const task of config3.start) added += await enqueueAll(task);
        queuedNotice(added);
        await refresh();
        runner.kick();
      })().catch(showError);
    }
    const restoreAll = document.getElementById("cvs-restore-all");
    const removeAll = async () => {
      if (!window.confirm(
        __3(
          "Delete all AVIF and WebP copies made by Converter Studio? Your originals are not touched. Pages that a page cache or CDN saved earlier will show broken images until you clear that cache.",
          "converter-studio"
        )
      ))
        return;
      restoreAll.disabled = true;
      runner.pause();
      let after = 0;
      let deleted = 0;
      try {
        do {
          const result = await restore({ all: true, after });
          deleted += result.deleted;
          after = result.next;
        } while (after);
      } finally {
        restoreAll.disabled = false;
        runner.resume();
      }
      notice(
        sprintf2(
          /* translators: %d: number of files. */
          _n2(
            "%d copy deleted.",
            "%d copies deleted.",
            deleted,
            "converter-studio"
          ),
          deleted
        ),
        "success",
        "cvs-restore-notice"
      );
      notice(
        __3(
          "Clear your page cache and CDN now: pages they saved earlier still point at the deleted copies.",
          "converter-studio"
        ),
        "warning",
        "cvs-cache-notice"
      );
      await refresh();
    };
    restoreAll?.addEventListener("click", () => removeAll().catch(showError));
    let timer = 0;
    const onRunnerChange = () => {
      draw();
      if (!timer) {
        timer = setTimeout(
          () => {
            timer = 0;
            refresh();
          },
          runner.state === "running" || runner.serverBusy ? 3e3 : 500
        );
      }
    };
    refresh();
    onExtension(draw);
    const show = (next) => {
      status = next;
      runner.queued = sumQueue(status.queue);
      draw();
    };
    return { onRunnerChange, refresh, show };
  }

  // src/lib/scan.js
  var { __: __4, _n: _n3, sprintf: sprintf3 } = wp.i18n;
  var SHOWN = 100;
  var SECTIONS = () => [
    {
      type: "heic",
      title: __4("HEIC photos", "converter-studio"),
      about: __4(
        "iPhone photos most browsers cannot show. They become JPEGs; the HEIC stays as the original image.",
        "converter-studio"
      ),
      fix: __4("Convert to JPEG", "converter-studio")
    },
    {
      type: "video",
      title: __4("iPhone videos (MOV, HEVC)", "converter-studio"),
      about: __4(
        "Chrome and Firefox often cannot play them. Converter Studio Pro turns each into an H.264 MP4 with a poster image that plays in every browser: in this browser, with the desktop app, on your server or on converter.studio.",
        "converter-studio"
      ),
      pro: true
    },
    {
      type: "oversized",
      title: __4("Oversized images", "converter-studio"),
      about: __4(
        "Originals larger than the big image threshold. Shrinking makes a smaller file, as WordPress does for big uploads; the original is kept as it is.",
        "converter-studio"
      ),
      fix: __4("Shrink", "converter-studio")
    },
    {
      type: "resized",
      title: __4("Shrunk originals", "converter-studio"),
      about: __4(
        "Images this plugin shrank. Their originals are kept and can be their files again.",
        "converter-studio"
      )
    },
    {
      type: "gif",
      title: __4("Big GIFs", "converter-studio"),
      about: __4(
        "GIFs over 1 MB. Still GIFs get AVIF or WebP copies; animated GIFs are kept as they are in this version.",
        "converter-studio"
      ),
      fix: __4("Make copies", "converter-studio")
    },
    {
      type: "copies",
      title: __4("Images without AVIF or WebP copies", "converter-studio"),
      about: __4(
        "Copies are made for the full size and every sub-size and served with <picture>; the originals are kept.",
        "converter-studio"
      ),
      fix: __4("Make copies", "converter-studio")
    },
    {
      type: "compress",
      title: __4("Images that can be compressed", "converter-studio"),
      about: __4(
        "JPEG and PNG images, with all their sizes, without compressed versions yet. The original files are not changed; JPEGs already at or below the quality setting are left as they are.",
        "converter-studio"
      ),
      fix: __4("Compress", "converter-studio")
    },
    {
      type: "poster",
      title: __4("Videos without a poster image", "converter-studio"),
      about: __4(
        "A frame at about one second becomes the video’s featured image, which the video block uses as its poster.",
        "converter-studio"
      ),
      fix: __4("Make poster", "converter-studio")
    },
    {
      type: "office",
      title: __4("Office documents without a PDF", "converter-studio"),
      about: __4(
        "Word, Excel, PowerPoint and OpenDocument files. The desktop app makes a PDF of each as a new Media Library item, with LibreOffice; the document stays.",
        "converter-studio"
      ),
      fix: __4("Make PDF with the desktop app", "converter-studio"),
      desktopOnly: true
    }
  ];
  function scan(config3, runner, desktop) {
    const button = document.getElementById("cvs-scan-start");
    const progress = document.getElementById("cvs-scan-progress");
    const results = document.getElementById("cvs-scan-results");
    let items = [];
    const run = async () => {
      button.disabled = true;
      items = [];
      let after = 0;
      let scanned = 0;
      try {
        do {
          const batch = await scanBatch(after);
          items.push(...batch.items);
          scanned += batch.scanned;
          after = batch.next;
          render(
            progress,
            h(
              "p",
              {},
              sprintf3(
                /* translators: %d: number of files. */
                __4("Scanned %d files…", "converter-studio"),
                scanned
              )
            )
          );
        } while (after);
        render(
          progress,
          h(
            "p",
            {},
            sprintf3(
              /* translators: 1: files scanned, 2: findings. */
              __4("Scanned %1$d files. %2$d findings.", "converter-studio"),
              scanned,
              items.length
            )
          )
        );
        draw();
      } catch (error) {
        render(
          progress,
          h("p", { class: "cvs-error" }, error && error.message || messageFor("other"))
        );
      } finally {
        button.disabled = false;
      }
    };
    const guard = (action) => (event) => {
      Promise.resolve(action(event)).catch((error) => {
        notice(error && error.message || messageFor("other"), "error", "cvs-action-error");
        if (event && event.target) event.target.disabled = false;
      });
    };
    const queue = async (task, ids) => {
      let added = 0;
      for (let i = 0; i < ids.length; i += 500) {
        added += (await enqueue(task, { ids: ids.slice(i, i + 500) })).added;
      }
      for (const item of items) if (item.task === task && ids.includes(item.id)) item.queued = true;
      draw();
      runner.kick();
      return added;
    };
    const statusCell = (item) => {
      if (item.type === "gif" && item.animated) {
        return h("span", { class: "cvs-muted" }, __4("Animated: kept as GIF", "converter-studio"));
      }
      if (item.queued && item.task === "office") {
        return h("span", { class: "cvs-muted" }, messageFor("needs_desktop"));
      }
      if (item.queued && item.tooLong) {
        return h("span", { class: "cvs-muted" }, messageFor("server_too_long"));
      }
      if (item.failed === "desktop_limit") {
        return h(
          "span",
          { class: "cvs-error" },
          messageFor(item.failed, config3),
          " ",
          h(
            "a",
            { href: config3.pricingUrl, target: "_blank", rel: "noopener" },
            __4("See the plans", "converter-studio")
          )
        );
      }
      if (item.queued) {
        if (item.task === "heic" && !runner.caps?.heic || item.hevc && !runner.caps?.hevc) {
          return h(
            "span",
            { class: "cvs-muted" },
            __4(
              "Queued. If this browser cannot decode it, it waits for one that can.",
              "converter-studio"
            )
          );
        }
        return h("span", { class: "cvs-muted" }, __4("Queued", "converter-studio"));
      }
      if (item.failed) return h("span", { class: "cvs-error" }, messageFor(item.failed, config3));
      return "";
    };
    const helpers = {
      h,
      guard,
      notice,
      messageFor,
      api,
      apiFetch: (options) => wp.apiFetch(options),
      queue,
      /** Takes rows off the list: those of an attachment ID, or those a function picks (then draw()). */
      removeItem: (which) => {
        items = items.filter(
          (item) => typeof which === "function" ? !which(item) : item.id !== Number(which)
        );
      },
      draw: () => draw()
    };
    const actionCell = (item, section) => {
      if (typeof section.actions === "function") {
        try {
          return section.actions(item, helpers) || "";
        } catch (error) {
          console.error("Converter Studio extension:", error);
          return "";
        }
      }
      if (item.type === "resized") {
        return h(
          "button",
          {
            type: "button",
            class: "button button-small",
            onclick: async (event) => {
              event.target.disabled = true;
              try {
                await unresize(item.id);
                items = items.filter((i) => !(i.id === item.id && i.type === "resized"));
                draw();
                notice(
                  __4(
                    "The original is the image’s file again. If you use a page cache, clear it.",
                    "converter-studio"
                  ),
                  "success"
                );
              } catch (error) {
                notice(error.message || messageFor("other"), "error");
                event.target.disabled = false;
              }
            }
          },
          __4("Put the original back", "converter-studio")
        );
      }
      if (!section.fix || item.type === "gif" && item.animated) return "";
      const withDesktop = desktop ? h(
        "button",
        {
          type: "button",
          class: section.desktopOnly ? "button button-small" : "button-link cvs-desktop-row",
          onclick: guard((event) => {
            event.target.disabled = true;
            return desktop.open(() => item.queued ? null : queue(item.task, [item.id]));
          })
        },
        section.desktopOnly ? item.failed ? __4("Retry with the desktop app", "converter-studio") : section.fix : __4("Desktop app", "converter-studio")
      ) : null;
      if (section.desktopOnly) return item.queued && !desktop ? "" : withDesktop;
      return h(
        "span",
        { class: "cvs-row-actions" },
        item.queued ? null : h(
          "button",
          {
            type: "button",
            class: "button button-small",
            onclick: guard((event) => {
              event.target.disabled = true;
              return queue(item.task, [item.id]);
            })
          },
          item.failed ? __4("Retry", "converter-studio") : section.fix
        ),
        withDesktop
      );
    };
    const draw = () => {
      if (!items.length) {
        render(
          results,
          h("p", {}, __4("Nothing to fix. Your Media Library is in good shape.", "converter-studio"))
        );
        return;
      }
      const sections2 = withScanSections(SECTIONS()).map((section) => ({ section, rows: items.filter((item) => item.type === section.type) })).filter(({ rows }) => rows.length);
      render(
        results,
        sections2.map(({ section, rows }) => {
          const fixable = rows.filter(
            (item) => !item.queued && !(item.type === "gif" && item.animated)
          );
          const workable = rows.filter((item) => !(item.type === "gif" && item.animated));
          return h(
            "div",
            { class: "cvs-section", "data-type": section.type },
            h("h3", {}, `${section.title} (${rows.length})`),
            h("p", { class: "cvs-muted" }, section.about),
            section.pro && config3.proUrl ? h(
              "p",
              { class: "cvs-actions" },
              h(
                "a",
                {
                  class: "button button-primary",
                  href: config3.proUrl,
                  target: "_blank",
                  rel: "noopener"
                },
                __4("Get Converter Studio Pro", "converter-studio")
              )
            ) : null,
            section.fix && (fixable.length || desktop && workable.length) ? h(
              "p",
              { class: "cvs-actions" },
              section.desktopOnly || !fixable.length ? null : h(
                "button",
                {
                  type: "button",
                  class: "button",
                  onclick: guard(async (event) => {
                    event.target.disabled = true;
                    const added = await queue(
                      rows[0].task,
                      fixable.map((item) => item.id)
                    );
                    notice(
                      sprintf3(
                        /* translators: %d: number of files. */
                        _n3(
                          "%d file queued.",
                          "%d files queued.",
                          added,
                          "converter-studio"
                        ),
                        added
                      ),
                      "info",
                      "cvs-fix-notice"
                    );
                  })
                },
                sprintf3(
                  /* translators: %d: number of files. */
                  __4(
                    "Fix all (%d)",
                    "converter-studio"
                  ),
                  fixable.length
                )
              ),
              desktop && workable.length ? h(
                "button",
                {
                  type: "button",
                  class: section.desktopOnly ? "button" : "button cvs-desktop-all",
                  onclick: guard((event) => {
                    event.target.disabled = true;
                    return desktop.open(
                      () => fixable.length ? queue(
                        rows[0].task,
                        fixable.map((item) => item.id)
                      ) : null
                    );
                  })
                },
                sprintf3(
                  /* translators: %d: number of files. */
                  __4(
                    "Do it with the desktop app (%d)",
                    "converter-studio"
                  ),
                  workable.length
                )
              ) : null
            ) : null,
            h(
              "table",
              { class: "widefat striped cvs-table" },
              h(
                "thead",
                {},
                h(
                  "tr",
                  {},
                  h(
                    "th",
                    { class: "cvs-col-thumb" },
                    h("span", { class: "screen-reader-text" }, __4("Preview", "converter-studio"))
                  ),
                  h("th", {}, __4("File", "converter-studio")),
                  h("th", {}, __4("Details", "converter-studio")),
                  h("th", {}, __4("Status", "converter-studio")),
                  h(
                    "th",
                    {},
                    h("span", { class: "screen-reader-text" }, __4("Actions", "converter-studio"))
                  )
                )
              ),
              h(
                "tbody",
                {},
                rows.slice(0, SHOWN).map(
                  (item) => h(
                    "tr",
                    { "data-id": item.id },
                    h(
                      "td",
                      { class: "cvs-col-thumb" },
                      h("img", {
                        src: item.thumb,
                        alt: "",
                        width: 40,
                        height: 40,
                        loading: "lazy"
                      })
                    ),
                    h("td", {}, h("a", { href: item.edit }, item.title || `#${item.id}`)),
                    h("td", {}, item.detail),
                    h("td", {}, statusCell(item)),
                    h("td", {}, actionCell(item, section))
                  )
                )
              )
            ),
            rows.length > SHOWN ? h(
              "p",
              { class: "cvs-muted" },
              sprintf3(
                /* translators: %d: number of files. */
                __4("And %d more.", "converter-studio"),
                rows.length - SHOWN
              )
            ) : null
          );
        })
      );
    };
    button?.addEventListener("click", run);
    onExtension(() => {
      if (items.length) draw();
    });
    return { run };
  }

  // src/lib/status-panel.js
  var { __: __5, _n: _n4, sprintf: sprintf4 } = wp.i18n;
  function createStatusPanel(config3) {
    let panel = null;
    const items = /* @__PURE__ */ new Set();
    let runnerLine = null;
    const ensure = () => {
      if (panel) return panel;
      panel = h("div", {
        class: "cvs-panel",
        role: "status",
        "aria-live": "polite"
      });
      document.body.append(panel);
      return panel;
    };
    const redraw = () => {
      if (!items.size && !runnerLine) {
        panel?.remove();
        panel = null;
        return;
      }
      const working = [...items].some((item) => !item.finished) || Boolean(runnerLine);
      render(
        ensure(),
        h(
          "strong",
          { class: "cvs-panel-title" },
          working ? h("span", { class: "spinner is-active cvs-panel-spinner" }) : null,
          __5("Converter Studio", "converter-studio")
        ),
        runnerLine,
        [...items].map((item) => item.element)
      );
    };
    return {
      add(text) {
        const item = { element: h("p", {}, text), text, finished: false };
        items.add(item);
        redraw();
        return item;
      },
      update(item, percent) {
        render(
          item.element,
          `${item.text} ${percent}%`,
          h(
            "span",
            { class: "cvs-panel-bar" },
            h("span", { style: `width: ${Math.max(0, Math.min(100, percent))}%` })
          )
        );
      },
      done(item, text, warning = false) {
        item.finished = true;
        render(item.element, text);
        item.element.className = warning ? "cvs-panel-warning" : "";
        redraw();
        setTimeout(
          () => {
            items.delete(item);
            redraw();
          },
          warning ? 2e4 : 6e3
        );
      },
      /** A message with a link (what an add-on would do here), shown for half a minute. */
      note(text, url, linkText) {
        const item = {
          element: h(
            "p",
            { class: "cvs-panel-note" },
            text,
            url ? " " : null,
            url ? h("a", { href: url, target: "_blank", rel: "noopener" }, linkText) : null
          ),
          text,
          finished: true
        };
        items.add(item);
        redraw();
        setTimeout(() => {
          items.delete(item);
          redraw();
        }, 3e4);
      },
      /** One line for the queue runner on this page. */
      runner(runner) {
        if (runner.state === "blocked") {
          runnerLine = h("p", { class: "cvs-panel-warning" }, messageFor(runner.blockedCode));
        } else if (runner.state === "running" && runner.current) {
          const { job, progress } = runner.current;
          runnerLine = h(
            "p",
            {},
            sprintf4(
              /* translators: 1: file title, 2: files still queued. */
              _n4(
                "Converting “%1$s” in this browser. %2$d more queued. Keep this page open.",
                "Converting “%1$s” in this browser. %2$d more queued. Keep this page open.",
                runner.queued,
                "converter-studio"
              ),
              job.title,
              Math.max(0, runner.queued - 1)
            ) + (progress ? ` ${Math.round(progress * 100)}%` : ""),
            " ",
            h(
              "a",
              { href: `${config3.mediaUrl}?page=converter-studio` },
              __5("Details", "converter-studio")
            )
          );
        } else if (runner.serverBusy) {
          runnerLine = h(
            "p",
            {},
            __5("Converting on your server. Keep this page open.", "converter-studio"),
            " ",
            h(
              "a",
              { href: `${config3.mediaUrl}?page=converter-studio` },
              __5("Details", "converter-studio")
            )
          );
        } else {
          runnerLine = null;
        }
        redraw();
      }
    };
  }

  // src/lib/uploader.js
  var HEIC = /\.(heic|heif)$/i;
  var MOV = /\.(mov|qt)$/i;
  var VIDEO = /\.(mp4|m4v|mov|qt|webm)$/i;
  var PRIORITY = 200;
  var { __: __6, sprintf: sprintf5 } = wp.i18n;
  var passThrough = /* @__PURE__ */ new Set();
  var keyOf = (file) => `${file.name}:${file.size}`;
  var posters = /* @__PURE__ */ new Map();
  var POSTER_KEEP = 30 * 60 * 1e3;
  function keepPoster(name, pending) {
    const entry = { pending, timer: setTimeout(() => dropPoster(name, entry), POSTER_KEEP) };
    dropPoster(name);
    posters.set(name, entry);
  }
  function dropPoster(name, only) {
    const entry = posters.get(name);
    if (!entry || only && entry !== only) return;
    clearTimeout(entry.timer);
    posters.delete(name);
  }
  var capsPromise = null;
  var caps = () => capsPromise ||= capabilities();
  function hookUploaders(config3, status, onUploaded) {
    const bind = (up) => {
      if (!up || up.__converterStudioBound) return;
      up.__converterStudioBound = true;
      up.bind(
        "FilesAdded",
        (uploader, files) => onFilesAdded(uploader, files, config3, status),
        null,
        PRIORITY
      );
      up.bind(
        "Error",
        (uploader, error) => {
          if (!error || error.code !== window.plupload?.FILE_SIZE_ERROR || !error.file)
            return void 0;
          const native = nativeOf(error.file);
          const converter = native && converterFor(native);
          if (!converter || !enabled(converter, config3) || passThrough.has(keyOf(native)))
            return void 0;
          convertThenAdd(uploader, native, converter, config3, status);
          return false;
        },
        null,
        PRIORITY
      );
      up.bind("FileUploaded", (uploader, file, response) => {
        onFileUploaded(file, response);
        onUploaded();
      });
      up.bind("UploadComplete", (uploader, files) => {
        for (const file of files || []) dropPoster(file.name);
      });
    };
    if (window.wp && wp.Uploader && !wp.Uploader.prototype.__converterStudioWrapped) {
      const original = wp.Uploader.prototype.init;
      wp.Uploader.prototype.init = function(...args) {
        original.apply(this, args);
        bind(this.uploader);
      };
      wp.Uploader.prototype.__converterStudioWrapped = true;
    }
    if (typeof window.wpUploaderInit === "object" && window.wpUploaderInit) {
      const settings = window.wpUploaderInit;
      const init = settings.init;
      if (typeof init === "function") {
        settings.init = function(up) {
          init(up);
          bind(up);
        };
      } else {
        const postInit = init && init.PostInit;
        settings.init = Object.assign({}, init, {
          PostInit(up, ...args) {
            if (typeof postInit === "function") postInit.call(this, up, ...args);
            bind(up);
          }
        });
      }
    }
  }
  function nativeOf(file) {
    if (typeof file.getNative === "function") return file.getNative();
    if (typeof file.getSource === "function") {
      const source = file.getSource();
      return source instanceof Blob ? source : null;
    }
    return file instanceof Blob ? file : null;
  }
  function coreTakesHeic() {
    return window.crossOriginIsolated === true && typeof window._wpMediaUploadPipelineSettings === "object";
  }
  function listRow(native, kind, text = "") {
    const list = document.getElementById("media-items");
    if (list) {
      const row = document.createElement("div");
      row.className = "media-item cvs-converting";
      const progress = document.createElement("div");
      progress.className = "progress";
      const percent = document.createElement("div");
      percent.className = "percent";
      percent.textContent = kind === "heic" ? "…" : "0%";
      const bar = document.createElement("div");
      bar.className = "bar";
      bar.style.width = "0";
      progress.append(percent, bar);
      const name = document.createElement("div");
      name.className = "filename original";
      const note = document.createElement("span");
      note.className = "cvs-converting-note";
      note.textContent = kind === "heic" ? __6("Converting to JPEG in this browser before it uploads", "converter-studio") : text || __6("Converting in this browser before it uploads", "converter-studio");
      name.append(`${native.name} `, note);
      row.append(name, progress);
      list.append(row);
      return {
        update(value) {
          percent.textContent = `${value}%`;
          bar.style.width = `${value * 2}px`;
        },
        remove: () => row.remove()
      };
    }
    const model = window.wp && wp.media && wp.media.model;
    if (model && model.Attachment && wp.Uploader && wp.Uploader.queue) {
      const [type, subtype = ""] = kind === "heic" ? ["image", "heic"] : (native.type || "application/octet-stream").split("/");
      const placeholder = model.Attachment.create({
        uploading: true,
        date: /* @__PURE__ */ new Date(),
        filename: native.name,
        menuOrder: 0,
        uploadedTo: model.settings && model.settings.post && model.settings.post.id || 0,
        type,
        subtype,
        percent: 0,
        loaded: 0,
        size: native.size
      });
      wp.Uploader.queue.add(placeholder);
      return {
        update: (value) => placeholder.set({ percent: value }),
        // A model never saved: destroy() only takes it out of the uploads and the library.
        remove: () => placeholder.destroy()
      };
    }
    return { update() {
    }, remove() {
    } };
  }
  function enabled(converter, config3) {
    try {
      return typeof converter.enabled !== "function" || Boolean(converter.enabled(config3));
    } catch {
      return false;
    }
  }
  var toldAboutPro = false;
  function onFilesAdded(up, files, config3, status) {
    const settings = config3.settings;
    for (const file of [...files]) {
      const native = nativeOf(file);
      if (!native || passThrough.has(keyOf(native))) continue;
      const heic2 = (HEIC.test(file.name) || /image\/hei[cf]/.test(file.type || "")) && !coreTakesHeic();
      const mov = MOV.test(file.name) || file.type === "video/quicktime";
      const converter = !heic2 && converterFor(native);
      if (heic2 && settings.autoHeic || converter && enabled(converter, config3)) {
        files.splice(files.indexOf(file), 1);
        up.removeFile(file);
        convertThenAdd(up, native, heic2 ? "heic" : converter, config3, status);
      } else {
        if (mov && !converter && !toldAboutPro) {
          toldAboutPro = true;
          status.note(
            sprintf5(
              /* translators: %s: file name. */
              __6(
                "%s uploads as it is. Converter Studio Pro turns iPhone videos into MP4s that play in every browser, before they upload.",
                "converter-studio"
              ),
              native.name
            ),
            config3.proUrl,
            __6("Get Converter Studio Pro", "converter-studio")
          );
        }
        if (VIDEO.test(file.name) && settings.autoPoster) preparePoster(native, file.name, config3);
      }
    }
  }
  async function convertThenAdd(up, native, how, config3, status) {
    const label = native.name;
    const heic2 = how === "heic";
    const kind = heic2 ? "heic" : how.kind || "file";
    const item = status.add(
      heic2 ? sprintf5(
        /* translators: %s: file name. */
        __6("Converting %s to JPEG…", "converter-studio"),
        label
      ) : typeof how.label === "function" ? how.label(label) : sprintf5(
        /* translators: %s: file name. */
        __6("Converting %s…", "converter-studio"),
        label
      )
    );
    const row = listRow(native, kind, heic2 ? "" : how.note);
    try {
      const media = await loadMedia(config3.dist + "media.js");
      const stem = native.name.replace(/\.[^.]+$/, "");
      let converted;
      if (heic2) {
        const available = await caps();
        if (!available.heic) throw Object.assign(new Error(), { code: "heic_unsupported" });
        const jpeg = await media.heicToJpeg(native, { max: 0, quality: 0.9 });
        converted = new File([jpeg.blob], `${stem}.jpg`, {
          type: "image/jpeg",
          lastModified: native.lastModified
        });
      } else {
        converted = await how.convert(native, {
          maxBytes: config3.maxUpload,
          capabilities: caps,
          onProgress: (fraction) => {
            status.update(item, Math.round(fraction * 100));
            row.update(Math.round(fraction * 100));
          }
        });
        if (/^video\//.test(converted.type) && config3.settings.autoPoster) {
          keepPoster(
            converted.name,
            media.posterFrom(converted).catch(() => null)
          );
        }
      }
      passThrough.add(keyOf(converted));
      row.remove();
      status.done(
        item,
        sprintf5(
          /* translators: 1: original file name, 2: new file name. */
          __6(
            "%1$s → %2$s, uploading.",
            "converter-studio"
          ),
          label,
          converted.name
        )
      );
      up.addFile(converted);
    } catch (error) {
      status.done(
        item,
        sprintf5(
          /* translators: 1: file name, 2: reason. */
          __6("%1$s uploads unconverted. %2$s", "converter-studio"),
          label,
          messageFor(error.code, { maxUpload: config3.maxUpload })
        ),
        true
      );
      passThrough.add(keyOf(native));
      row.remove();
      up.addFile(native);
    }
  }
  function preparePoster(native, name, config3) {
    keepPoster(
      name,
      loadMedia(config3.dist + "media.js").then((media) => media.posterFrom(native)).catch(() => null)
    );
  }
  function attachmentId(response) {
    const text = response && response.response || "";
    try {
      const json = JSON.parse(text);
      if (json && json.data && json.data.id) return Number(json.data.id);
    } catch {
    }
    const id = parseInt(text, 10);
    return Number.isFinite(id) && id > 0 ? id : 0;
  }
  async function onFileUploaded(file, response) {
    const entry = posters.get(file.name);
    if (!entry) return;
    dropPoster(file.name);
    const id = attachmentId(response);
    const jpeg = await entry.pending;
    if (!id || !jpeg) return;
    const stem = file.name.replace(/\.[^.]+$/, "");
    try {
      await completeJob(id, "poster", { poster: [jpeg, `${stem}-poster.jpg`] });
    } catch {
    }
  }

  // src/admin.js
  var config2 = window.converterStudioConfig;
  installExtensions({
    config: config2,
    capabilities,
    loadMedia: () => loadMedia(config2.dist + "media.js"),
    messageFor
  });
  function main() {
    const panel = createStatusPanel(config2);
    let runner = null;
    if (config2.mode === "page" || config2.mode === "media") {
      let view = null;
      let picker = null;
      runner = new Runner(config2, {
        onChange: (r) => {
          if (view) view.onRunnerChange(r);
          if (picker) picker.update();
          if (config2.mode === "media") panel.runner(r);
          if (r.state === "blocked" && ["browser", "auto"].includes(r.engine) && !r.serverTasks().length) {
            notice(messageFor(r.blockedCode), "error", "cvs-blocked-notice");
          }
        }
      });
      if (config2.mode === "page") {
        picker = enginePicker(runner);
        const desktop = desktopPanel(config2, runner, {
          onStatus: (status) => view && view.show && view.show(status)
        });
        if (config2.tab === "overview") view = overview(config2, runner, desktop);
        if (config2.tab === "scan") scan(config2, runner, desktop);
      }
      watchHeartbeat(runner);
      runner.start();
      onExtension(() => runner.kick());
    }
    document.addEventListener("click", (event) => {
      const button = event.target.closest && event.target.closest(".cvs-uncompress");
      if (!button) return;
      event.preventDefault();
      button.disabled = true;
      uncompress(Number(button.dataset.id)).then(() => {
        const done = document.createElement("span");
        done.textContent = wp.i18n.__(
          "The originals are served again. If you use a page cache, clear it.",
          "converter-studio"
        );
        button.replaceWith(done);
      }).catch((error) => {
        button.disabled = false;
        window.alert(error && error.message || messageFor("other"));
      });
    });
    let wake = 0;
    hookUploaders(config2, panel, () => {
      clearTimeout(wake);
      wake = setTimeout(() => runner && runner.kick(), 12e3);
    });
  }
  main();
})();
