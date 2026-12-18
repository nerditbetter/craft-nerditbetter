// Run offline with: node --test tests/browser.test.cjs
const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { join } = require("node:path");
const { test } = require("node:test");
const { runInNewContext } = require("node:vm");

const bundle = join(__dirname, "../src/resources/publish/nerditbetter.js");
const source = readFileSync(bundle, "utf8");

function events(target = {}) {
  const handlers = new Map();
  return Object.assign(target, {
    addEventListener(type, handler) {
      if (!handlers.has(type)) handlers.set(type, []);
      handlers.get(type).push(handler);
    },
    dispatch(type, data) {
      for (const handler of handlers.get(type) || []) handler({ type, ...data });
    },
  });
}

function browser({ dataset, styleSheets = [], record, queued = [] } = {}) {
  const location = new URL("https://site.test/example");
  const head = [];
  const hits = [];
  const requests = [];
  const timers = new Map();
  let nextTimer = 0;
  const form = {
    method: "post",
    id: "contact",
    inputs: [],
    appendChild(input) { this.inputs.push(input); input.form = this; },
    querySelector(selector) { return this.querySelectorAll(selector)[0]; },
    querySelectorAll(selector) {
      return this.inputs.filter((input) => selector === `input[name='${input.name}']`);
    },
  };
  const document = events({
    cookie: "",
    currentScript: { dataset: { endpoint: "/pulse", ...dataset } },
    documentElement: { lang: "de", scrollHeight: 2000 },
    readyState: "complete",
    visibilityState: "visible",
    forms: [form],
    styleSheets,
    head: { appendChild(element) { head.push(element); } },
    createElement(tagName) {
      return {
        tagName,
        remove() { this.form.inputs.splice(this.form.inputs.indexOf(this), 1); },
      };
    },
    getElementById(id) { return head.find((element) => element.id === id); },
    hasFocus() { return true; },
    querySelectorAll(selector) { return form.querySelectorAll(selector); },
  });
  const setTimeout = (handler) => {
    timers.set(++nextTimer, handler);
    return nextTimer;
  };
  const window = events({
    location,
    innerWidth: 1024,
    innerHeight: 400,
    requestAnimationFrame: setTimeout,
    nb: { q: queued },
    nbReplay: record ? { record } : undefined,
  });
  runInNewContext(source, {
    window, document, location, URL, btoa,
    performance: { getEntriesByType: () => [] },
    navigator: {},
    sessionStorage: { getItem: () => null, setItem() {} },
    setTimeout,
    clearTimeout(id) { timers.delete(id); },
    async fetch(url, options) {
      requests.push({ url, options });
      if (url === "/pulse") hits.push(...JSON.parse(options.body).hits);
      if (url === "https://site.test/fonts/example.woff2") {
        return {
          ok: true,
          headers: { get: () => "3" },
          arrayBuffer: async () => Uint8Array.of(1, 2, 3).buffer,
        };
      }
      return { ok: true, json: async () => ({}) };
    },
  }, { filename: bundle });
  return {
    window, document, form, head, hits, requests,
    runTimers() {
      while (timers.size) {
        const [id, handler] = timers.entries().next().value;
        timers.delete(id);
        handler();
      }
    },
  };
}

function video(src) {
  return {
    tagName: "VIDEO", src, currentTime: 0, duration: 100,
    getAttribute: () => "",
  };
}

test("video milestones keep separate props across seeks and ended", () => {
  const { window, document, hits, runTimers } = browser();
  const track = window.nb.track;
  const propsByEvent = [];
  window.nb.track = (name, props) => {
    propsByEvent.push(props);
    track(name, props);
  };

  const seek = video("/seek.mp4");
  document.dispatch("play", { target: seek });
  seek.currentTime = 24.9;
  document.dispatch("timeupdate", { target: seek });
  assert.equal(propsByEvent.length, 1, "24.9% has not reached 25%");
  seek.currentTime = 99;
  document.dispatch("timeupdate", { target: seek });
  seek.currentTime = 50;
  document.dispatch("timeupdate", { target: seek });
  assert.equal(propsByEvent.length, 4, "seeking backward neither repeats nor completes");
  document.dispatch("ended", { target: seek });
  document.dispatch("ended", { target: seek });

  const ended = video("/ended.mp4");
  document.dispatch("play", { target: ended });
  document.dispatch("ended", { target: ended });

  assert.equal(new Set(propsByEvent).size, 10);
  assert.deepEqual(propsByEvent.map((props) => props.video_percent), [
    undefined, 25, 50, 75, 100, undefined, 25, 50, 75, 100,
  ]);
  runTimers();
  for (const path of ["/seek.mp4", "/ended.mp4"]) {
    assert.deepEqual(
      hits.filter((hit) => hit.props?.video_url === path)
        .map((hit) => [hit.type, hit.props.video_percent]),
      [
        ["video_start", undefined],
        ["video_progress", 25],
        ["video_progress", 50],
        ["video_progress", 75],
        ["video_complete", 100],
      ],
    );
  }
});

const replayConfig = {
  replayHost: "https://replay.test",
  replayToken: "offline-test-token",
  replaySample: "100",
  vitals: "/vitals.js",
};
const fontStyles = [{
  cssRules: [{ cssText: '@font-face { font-family: Example; src: url("/fonts/example.woff2"); }' }],
}];

test("pageviews=off disables page, replay and vitals but keeps unlinked events", async () => {
  let recordings = 0;
  const { window, document, form, head, hits, requests, runTimers } = browser({
    dataset: { pageviews: "off", ...replayConfig },
    styleSheets: fontStyles,
    record: () => { recordings++; return () => {}; },
    queued: [["track", "queued", {}, "queued-id"]],
  });
  assert.equal(window.nb.pageViewId, "");
  const stalePageInput = document.createElement("input");
  stalePageInput.name = "nbPageId";
  stalePageInput.value = "stale-page-id";
  form.appendChild(stalePageInput);
  document.dispatch("pointerdown");
  document.dispatch("input", { target: { form } });
  document.dispatch("submit", { target: form });
  assert.equal(form.querySelector("input[name='nbPageId']"), undefined);
  const formId = form.querySelector("input[name='nbEventId']").value;
  assert.ok(formId);
  window.nb.track("form_submit");
  window.nb.track("custom", { count: 2 }, "custom-id");
  window.nb.identify({ id: "person" });
  window.nb.consent({ analytics_storage: "granted" });
  window.dataLayer.push(["consent", "update", { analytics_storage: "denied" }]);
  // Exercise replay with and without a preloaded recorder.
  delete window.nbReplay;
  window.dataLayer.push(["consent", "update", { analytics_storage: "granted" }]);
  window.nb.track("scroll", { scroll_percent: 100 });
  window.nb.track("engagement");
  window.nb.vitals("LCP", 300);
  window.dispatch("load");
  window.dispatch("scroll");
  window.dispatch("resize");
  document.visibilityState = "hidden";
  document.dispatch("visibilitychange");
  window.nb.track("leaving");
  window.dispatch("pagehide");
  assert.ok(hits.some((hit) => hit.event_name === "leaving"), "pagehide flushes queued events");
  document.visibilityState = "visible";
  window.dispatch("pageshow", { persisted: true });
  assert.equal(window.nb.pageViewId, "");
  const restoredFormId = form.querySelector("input[name='nbEventId']").value;
  assert.ok(restoredFormId);
  assert.notEqual(restoredFormId, formId);
  window.nb.track("form_submit");
  await new Promise(setImmediate);
  runTimers();

  assert.deepEqual(head, []);
  assert.equal(recordings, 0);
  assert.ok(requests.every(({ url }) => url === "/pulse"));
  assert.ok(hits.every((hit) => hit.kind === "event" && !Object.hasOwn(hit, "page_id")));
  assert.ok(hits.every((hit) => hit.url === "https://site.test/example"));
  assert.ok(hits.some((hit) => hit.type === "form_start"));
  assert.deepEqual(
    hits.filter((hit) => hit.type === "form_submit").map((hit) => hit.event_id),
    [formId, restoredFormId],
  );
  assert.ok(hits.some((hit) => hit.event_name === "queued" && hit.event_id === "queued-id"));
  assert.ok(hits.some((hit) => hit.event_name === "custom" && hit.event_id === "custom-id"));
  assert.ok(hits.some((hit) => hit.type === "identify" && hit.user.id === "person"));
  assert.deepEqual(hits.filter((hit) => hit.type === "consent")
    .map((hit) => hit.consent.analytics_storage), ["denied", "granted", "denied", "granted"]);
  assert.match(document.cookie, /nb_consent=/);
});

test("without the switch, page tracking and replay run and fonts are embedded before recording", async () => {
  let recordedCSS;
  let recorderOptions;
  const { window, document, form, head, hits, requests, runTimers } = browser({
    dataset: replayConfig,
    styleSheets: fontStyles,
    record(options) {
      recordedCSS = document.getElementById("nb-replay-fonts")?.textContent;
      recorderOptions = options;
      return () => {};
    },
  });
  const id = window.nb.pageViewId;
  assert.ok(id);
  window.nb.consent({ analytics_storage: "granted" });
  window.nb.vitals("LCP", 331);
  window.nb.track("scroll", { scroll_percent: 50 });
  document.dispatch("pointerdown");
  await new Promise(setImmediate);
  assert.match(recordedCSS, /data:font\/woff2;base64,AQID/);
  assert.equal(recorderOptions.collectFonts, true);
  recorderOptions.emit({ type: 2, timestamp: 123, data: {} });
  runTimers();

  assert.equal(form.querySelector("input[name='nbPageId']").value, id);
  assert.ok(hits.some((hit) => hit.kind === "page" && hit.page_id === id));
  assert.ok(hits.some((hit) => hit.kind === "page" && hit.update && hit.lcp_ms === 331 && hit.url === "https://site.test/example"));
  assert.ok(hits.filter((hit) => hit.kind === "event").every((hit) => hit.url === "https://site.test/example"));
  assert.ok(hits.some((hit) => hit.type === "consent" && hit.page_id === id));
  assert.ok(head.some((element) => element.src === "/vitals.js"));
  const replay = requests.find(({ url }) => url === "https://replay.test/v1/replay");
  assert.equal(JSON.parse(replay.options.body).pageId, id);
});
