/*!
 * nerditbetter® for Craft CMS
 *
 * nerditbetter® integration for Craft CMS
 *
 * @author    Markus Antoni
 * @copyright Copyright (c) 2026 Markus Antoni
 * @license   Proprietary
 * @link      https://github.com/nerditbetter/craft-nerditbetter
 * @link      https://nerditbetter.com
 */
(function () {
  if (window.nb && window.nb.booted) {
    return;
  }

  var config = configFrom(document.currentScript);
  var endpoint = config.endpoint || "";
  var CONSENT_SECONDS = 395 * 86400;

  var pageId = config.capturePageviews ? mint() : "";
  var requestId = config.requestId || "";
  var pageStarted = Date.now();
  var vitals = {};
  var lastSentScroll = -1;
  var lastSentEngaged = -1;
  var lastSentVitals = "";
  var cachedTimezone = null;
  var formsStamped = false;
  var pageLeft = false;
  var pageSent = false;
  var pageTimer = 0;
  var pendingConsent = null;
  var analyticsGranted = false;
  var lastConsent = "";
  var maxScroll = 0;
  var scrollMarks = [25, 50, 75, 90];
  var scrollSent = {};
  var engagedMs = 0;
  var visibleSince = 0;

  var catalog = {
    form_start: true,
    form_submit: true,
    click: true,
    phone_click: true,
    email_click: true,
    file_download: true,
    outbound_click: true,
    site_search: true,
    video_start: true,
    video_progress: true,
    video_complete: true,
    sign_up: true,
    sign_in: true,
    purchase: true,
  };

  function configFrom(el) {
    var data = (el && el.dataset) || {};
    return {
      endpoint: data.endpoint || "",
      consentCookie: data.consentCookie || "nb_consent",
      cookiePath: data.cookiePath || "/",
      capturePageviews: data.pageviews !== "off",
      captureWebVitals: !!data.vitals,
      requestId: data.requestId || "",
      vitalsUrl: data.vitals || "",
      replayHost: data.replayHost || "",
      replayToken: data.replayToken || "",
      replayMouse: data.replayMouse || "off",
      replaySample: data.replaySample || "",
    };
  }

  function pageStatus() {
    var nav = performance.getEntriesByType && performance.getEntriesByType("navigation")[0];
    var status = nav && nav.responseStatus;
    return status > 0 ? status : 200;
  }

  function mint() {
    var alphabet = "0123456789abcdefghijklmnopqrstuvwxyz";
    var bytes = new Uint8Array(12);
    var i;
    if (window.crypto && crypto.getRandomValues) {
      crypto.getRandomValues(bytes);
    } else {
      for (i = 0; i < bytes.length; i++) {
        bytes[i] = Math.floor(Math.random() * 256);
      }
    }
    var id = "";
    for (i = 0; i < bytes.length; i++) {
      id += alphabet[bytes[i] % 36];
    }
    return id;
  }

  function clean(raw, max) {
    var value = String(raw || "").replace(/[\u0000-\u001f\u007f]/g, "").trim();
    if (!value) {
      return "";
    }
    return value.length > max ? value.slice(0, max) : value;
  }

  var batch = [];
  var batchTimer = 0;

  function postBody(body, beacon) {
    if (!endpoint || !body) {
      return;
    }
    if (beacon && navigator.sendBeacon) {
      navigator.sendBeacon(endpoint, new Blob([body], { type: "application/json" }));
      return;
    }
    fetch(endpoint, {
      method: "POST",
      credentials: "same-origin",
      keepalive: true,
      headers: { "Content-Type": "application/json" },
      body: body,
    }).catch(function () {});
  }

  function flush(beacon) {
    if (batchTimer) {
      clearTimeout(batchTimer);
      batchTimer = 0;
    }
    if (!batch.length) {
      return;
    }
    var hits = batch.splice(0, 10);
    postBody(JSON.stringify({ hits: hits }), beacon);
    if (batch.length) {
      flush(beacon);
    }
  }

  function enqueue(hits) {
    if (!hits || !hits.length || !endpoint) {
      return;
    }
    var i;
    for (i = 0; i < hits.length; i++) {
      batch.push(hits[i]);
    }
    if (!batchTimer) {
      batchTimer = setTimeout(function () {
        flush(false);
      }, 0);
    }
  }

  function isSignal(value) {
    return value === "granted" || value === "denied";
  }

  function analyticsOf(consent) {
    if (!consent) {
      return "unset";
    }
    var own = consent.vendors && consent.vendors.nerditbetter;
    if (isSignal(own)) {
      return own;
    }
    return isSignal(consent.analytics_storage) ? consent.analytics_storage : "unset";
  }

  function cleanVendors(raw) {
    var out = {};
    var count = 0;
    var key;
    if (!raw || typeof raw !== "object") {
      return out;
    }
    for (key in raw) {
      if (!Object.prototype.hasOwnProperty.call(raw, key) || count >= 32) {
        continue;
      }
      if (/^[a-z0-9_]{1,32}$/.test(key) && isSignal(raw[key])) {
        out[key] = raw[key];
        count++;
      }
    }
    return out;
  }

  function cleanConsent(raw) {
    if (!raw || typeof raw !== "object") {
      return null;
    }
    var consent = {};
    var names = ["analytics_storage", "ad_storage", "ad_user_data", "ad_personalization"];
    var known = false;
    var i;
    for (i = 0; i < names.length; i++) {
      if (isSignal(raw[names[i]])) {
        consent[names[i]] = raw[names[i]];
        known = true;
      }
    }
    var vendors = cleanVendors(raw.vendors);
    for (i in vendors) {
      if (Object.prototype.hasOwnProperty.call(vendors, i)) {
        consent.vendors = vendors;
        known = true;
        break;
      }
    }
    if (!known) {
      return null;
    }
    if (raw.source) {
      consent.source = clean(raw.source, 64);
    }
    if (typeof raw.version === "number" && raw.version >= 0) {
      consent.version = Math.floor(raw.version);
    }
    return consent;
  }

  function consentStamp(consent) {
    if (!consent) {
      return "";
    }
    var vendors = consent.vendors || {};
    var keys = Object.keys(vendors).sort();
    var parts = [
      consent.analytics_storage || "",
      consent.ad_storage || "",
      consent.ad_user_data || "",
      consent.ad_personalization || "",
    ];
    var i;
    for (i = 0; i < keys.length; i++) {
      parts.push(keys[i] + "=" + vendors[keys[i]]);
    }
    return parts.join(":");
  }

  function readConsentCookie() {
    var name = config.consentCookie.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
    var match = document.cookie.match(new RegExp("(?:^|;\\s*)" + name + "=([^;]*)"));
    if (!match) {
      return null;
    }
    try {
      return cleanConsent(JSON.parse(decodeURIComponent(match[1])));
    } catch (error) {
      return null;
    }
  }

  function writeConsentCookie(consent) {
    var secure = window.location.protocol === "https:" ? "; Secure" : "";
    var path = String(config.cookiePath || "/").replace(/[;\s]/g, "") || "/";
    document.cookie =
      config.consentCookie + "=" + encodeURIComponent(JSON.stringify(consent)) +
      "; Max-Age=" + CONSENT_SECONDS + "; Path=" + path + "; SameSite=Lax" + secure;
  }

  var SIGNAL_NAMES = ["analytics_storage", "ad_storage", "ad_user_data", "ad_personalization"];

  function signalsFrom(values) {
    var consent = {};
    var known = false;
    var i;
    if (!values || typeof values !== "object") {
      return null;
    }
    for (i = 0; i < SIGNAL_NAMES.length; i++) {
      if (isSignal(values[SIGNAL_NAMES[i]])) {
        consent[SIGNAL_NAMES[i]] = values[SIGNAL_NAMES[i]];
        known = true;
      }
    }
    return known ? consent : null;
  }

  function consentCommand(entry) {
    var signals;
    if (!entry || typeof entry !== "object" || entry[0] !== "consent") {
      return null;
    }
    if (entry[1] !== "default" && entry[1] !== "update") {
      return null;
    }
    signals = signalsFrom(entry[2]);
    if (!signals) {
      return null;
    }
    return { mode: entry[1], signals: signals };
  }

  function mergeConsent(base, command) {
    var raw = {};
    var i;
    for (i = 0; i < SIGNAL_NAMES.length; i++) {
      if (base && isSignal(base[SIGNAL_NAMES[i]])) {
        raw[SIGNAL_NAMES[i]] = base[SIGNAL_NAMES[i]];
      }
    }
    for (i = 0; i < SIGNAL_NAMES.length; i++) {
      if (isSignal(command.signals[SIGNAL_NAMES[i]])) {
        raw[SIGNAL_NAMES[i]] = command.signals[SIGNAL_NAMES[i]];
      }
    }
    raw.source = command.mode === "default" ? "default" : "update";
    return cleanConsent(raw);
  }

  function readDataLayer() {
    var layer = window.dataLayer;
    var out = [];
    var i;
    if (!layer || typeof layer.length !== "number") {
      return out;
    }
    for (i = 0; i < layer.length; i++) {
      out.push(layer[i]);
    }
    return out;
  }

  function replayConsent(entries) {
    var sawUpdate = false;
    var current = null;
    var i;
    var command;
    var next;
    for (i = 0; i < entries.length; i++) {
      command = consentCommand(entries[i]);
      if (!command) {
        continue;
      }
      next = mergeConsent(current, command);
      if (!next) {
        continue;
      }
      if (command.mode === "update") {
        sawUpdate = true;
      }
      current = next;
    }
    if (!current) {
      current = cleanConsent({
        analytics_storage: "denied",
        ad_storage: "denied",
        ad_user_data: "denied",
        ad_personalization: "denied",
        source: "default",
      });
    }
    return { sawUpdate: sawUpdate, current: current };
  }

  function browserFacts() {
    var screen = window.screen || {};
    var width = screen.width || 0;
    var height = screen.height || 0;
    var facts = {};
    if (width && height) {
      facts.screen = clean(width + "x" + height, 16);
    }
    if (window.innerWidth && window.innerHeight) {
      facts.viewport = clean(window.innerWidth + "x" + window.innerHeight, 16);
    }
    if (cachedTimezone === null) {
      try {
        cachedTimezone = clean(Intl.DateTimeFormat().resolvedOptions().timeZone || "", 64);
      } catch (error) {
        cachedTimezone = "";
      }
    }
    facts.timezone = cachedTimezone;
    return facts;
  }

  function withFacts(hit) {
    var facts = browserFacts();
    if (facts.screen) {
      hit.screen = facts.screen;
    }
    if (facts.viewport) {
      hit.viewport = facts.viewport;
    }
    if (facts.timezone) {
      hit.timezone = facts.timezone;
    }
    if (navigator.webdriver) {
      hit.webdriver = true;
    }
    return hit;
  }

  function withConsent(hit) {
    if (pendingConsent && !hit.consent) {
      hit.consent = pendingConsent;
    }
    return withFacts(hit);
  }

  function withEventContext(hit) {
    if (pageId) {
      hit.page_id = pageId;
    }
    var url = clean(window.location.href, 4096);
    if (url) {
      hit.url = url;
    }
    return withConsent(hit);
  }

  function sendPage(resend) {
    pageSent = true;
    if (pageTimer) {
      clearTimeout(pageTimer);
      pageTimer = 0;
    }
    var hit = {
      kind: "page",
      page_id: pageId,
      url: clean(window.location.href, 4096),
      title: clean(document.title, 512),
      referrer: clean(document.referrer || "", 2048),
      status: pageStatus(),
      language: clean(document.documentElement.lang || "", 16),
      scroll_percent: maxScroll,
      engaged_ms: engagedTotal(),
    };
    if (!resend && requestId) {
      hit.request_id = requestId;
    }
    if (resend) {
      hit.age_ms = Math.max(0, Date.now() - pageStarted);
      if (requestId) {
        hit.request_id = requestId;
      }
    }
    attachVitals(hit);
    rememberSent();
    enqueue([withConsent(hit)]);
  }

  function ensurePage() {
    if (config.capturePageviews && !pageSent) {
      sendPage(false);
    }
  }

  function engagedTotal() {
    var open = visibleSince ? Date.now() - visibleSince : 0;
    var total = Math.round(engagedMs + open);
    if (total < 0) {
      return 0;
    }
    return total > 86400000 ? 86400000 : total;
  }

  function sendPageUpdate() {
    if (!pageSent) {
      return;
    }
    var hit = {
      kind: "page",
      page_id: pageId,
      update: true,
      url: clean(window.location.href, 4096),
      scroll_percent: maxScroll,
      engaged_ms: engagedTotal(),
    };
    attachVitals(hit);
    rememberSent();
    enqueue([withConsent(hit)]);
  }

  function attachVitals(hit) {
    if (typeof vitals.lcp_ms === "number") {
      hit.lcp_ms = vitals.lcp_ms;
    }
    if (typeof vitals.inp_ms === "number") {
      hit.inp_ms = vitals.inp_ms;
    }
    if (typeof vitals.cls === "number") {
      hit.cls = vitals.cls;
    }
  }

  function rememberSent() {
    lastSentScroll = maxScroll;
    lastSentEngaged = engagedTotal();
    lastSentVitals = [vitals.lcp_ms, vitals.inp_ms, vitals.cls].join(":");
  }

  function finalChanged() {
    var engaged = engagedTotal();
    var vitalNow = [vitals.lcp_ms, vitals.inp_ms, vitals.cls].join(":");
    return maxScroll > lastSentScroll || engaged - lastSentEngaged >= 1000 || vitalNow !== lastSentVitals;
  }

  function eventName(raw) {
    return clean(raw, 64);
  }

  function propValue(raw) {
    var value = clean(raw, 1024);
    if (value === "") {
      return "";
    }
    if (/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(value)) {
      var number = Number(value);
      if (Number.isFinite(number)) {
        return number;
      }
    }
    return value;
  }

  function propsFrom(el) {
    var props = {};
    var attrs = el.attributes;
    var i;
    var name;
    var key;
    var value;
    for (i = 0; i < attrs.length; i++) {
      name = attrs[i].name;
      if (name.indexOf("data-nb-prop-") !== 0) {
        continue;
      }
      key = name.slice(13);
      if (!/^[a-z0-9_-]{1,64}$/.test(key)) {
        continue;
      }
      value = propValue(attrs[i].value);
      if (value === "") {
        continue;
      }
      props[key] = value;
    }
    return props;
  }

  function idInForm(form) {
    if (!form) {
      return "";
    }
    var input = form.querySelector("input[name='nbEventId']");
    return input ? input.value : "";
  }

  function formLabel(props) {
    return clean(props && (props.form_name || props.form_id), 64);
  }

  function formEventId(props) {
    var handle = props && props.form_id;
    var inputs = document.querySelectorAll("input[name='nbEventId']");
    var activeForm = document.activeElement && document.activeElement.form;
    var activeId = idInForm(activeForm);
    var activeHandle = activeForm && activeForm.querySelector("input[name='handle']");
    if (activeId && (!handle || (activeHandle && activeHandle.value === handle))) {
      return activeId;
    }
    var i;
    var matched = "";
    if (handle) {
      for (i = 0; i < inputs.length; i++) {
        var form = inputs[i].form;
        var handleInput = form && form.querySelector("input[name='handle']");
        if (handleInput && handleInput.value === handle) {
          if (matched) {
            return "";
          }
          matched = inputs[i].value;
        }
      }
      return matched;
    }
    if (inputs.length === 1) {
      return inputs[0].value;
    }
    return "";
  }

  function valueName(type, props) {
    var name = "";
    if (type === "form_start" || type === "form_submit") {
      name = formLabel(props);
    } else if (type === "site_search") {
      name = clean(props.search_term, 64);
    } else if (type === "file_download") {
      name = clean(props.file_name, 64);
    } else if (props.link_url) {
      name = clean(props.link_url, 64);
    }
    return name === type ? "" : name;
  }

  function foreground() {
    return document.visibilityState !== "hidden" && document.hasFocus();
  }

  function pauseEngagement() {
    if (!visibleSince) {
      return;
    }
    engagedMs += Date.now() - visibleSince;
    visibleSince = 0;
  }

  function resumeEngagement() {
    if (foreground() && !visibleSince) {
      visibleSince = Date.now();
    }
  }

  function scrollPercent() {
    var doc = document.documentElement;
    var total = doc.scrollHeight || 0;
    if (total <= 0) {
      return 0;
    }
    var seen = (window.scrollY || doc.scrollTop || 0) + window.innerHeight;
    var percent = Math.round((seen / total) * 100);
    if (percent < 0) {
      return 0;
    }
    return percent > 100 ? 100 : percent;
  }

  function noteScroll(send) {
    var depth = scrollPercent();
    if (depth > maxScroll) {
      maxScroll = depth;
    }
    var i;
    var crossed = false;
    for (i = 0; i < scrollMarks.length; i++) {
      if (maxScroll >= scrollMarks[i] && !scrollSent[scrollMarks[i]]) {
        scrollSent[scrollMarks[i]] = true;
        if (send) {
          crossed = true;
        }
      }
    }
    if (crossed) {
      sendPageUpdate();
    }
  }

  function hidden(form, name, value) {
    var input = form.querySelector("input[name='" + name + "']");
    if (input && input.value) {
      return;
    }
    if (!input) {
      input = document.createElement("input");
      input.type = "hidden";
      input.name = name;
      form.appendChild(input);
    }
    input.value = value;
  }

  function stampForms() {
    var forms = document.forms;
    var i;
    var j;
    for (i = 0; i < forms.length; i++) {
      if (pageId) {
        hidden(forms[i], "nbPageId", pageId);
      } else {
        var pageInputs = forms[i].querySelectorAll("input[name='nbPageId']");
        for (j = 0; j < pageInputs.length; j++) {
          pageInputs[j].remove();
        }
      }
      if (!forms[i].querySelector("input[name='nbEventId']")) {
        hidden(forms[i], "nbEventId", mint());
      }
    }
  }

  var queued = window.nb && window.nb.q ? window.nb.q.slice() : [];

  window.nb = {
    q: [],
    pageViewId: pageId,
    track: function (name, props, eventId) {
      var fields = props || {};
      var sentName = eventName(name);
      if (!sentName) {
        return;
      }
      if (sentName === "scroll" || sentName === "engagement") {
        if (!config.capturePageviews) {
          return;
        }
        ensurePage();
        if (fields.scroll_percent != null) {
          var depth = Number(fields.scroll_percent);
          if (depth > maxScroll && depth <= 100) {
            maxScroll = depth;
          }
        }
        sendPageUpdate();
        return;
      }
      ensurePage();
      var type = catalog[sentName] ? sentName : "event";
      var id = eventId || "";
      if (type === "form_submit" && !id) {
        id = formEventId(fields);
      }
      var named = clean(fields.text, 64);
      if (named) {
        fields = copyFields(fields);
        delete fields.text;
      }
      var hit = {
        kind: "event",
        event_id: id || mint(),
        type: type,
        props: fields,
      };
      var label = named || (type === "event" ? sentName : valueName(type, fields));
      if (label) {
        hit.event_name = label;
      }
      if (type === "form_submit") {
        hit.conversion_key = "form_submit";
      }
      if (typeof fields.value === "number") {
        hit.value = fields.value;
      }
      if (fields.currency) {
        hit.currency = clean(fields.currency, 3);
      }
      if (fields.transaction_id) {
        hit.transaction_id = clean(fields.transaction_id, 128);
      }
      enqueue([withEventContext(hit)]);
    },
    consent: function (consent) {
      var next = cleanConsent(consent);
      if (!next) {
        return;
      }
      pendingConsent = next;
      lastConsent = consentStamp(next);
      writeConsentCookie(next);
      ensurePage();
      var hit = {
        kind: "event",
        event_id: mint(),
        type: "consent",
        consent: next,
      };
      enqueue([withEventContext(hit)]);
      var state = analyticsOf(next);
      if (state === "granted" && !analyticsGranted) {
        analyticsGranted = true;
        if (pageSent) {
          sendPage(true);
        }
      } else if (state !== "granted") {
        analyticsGranted = false;
      }
      syncReplay();
    },
    identify: function (user) {
      ensurePage();
      enqueue([withEventContext({
        kind: "event",
        event_id: mint(),
        type: "identify",
        user: user && typeof user === "object" ? user : {},
      })]);
    },
    vitals: function (name, value) {
      if (!config.capturePageviews) {
        return;
      }
      if (name === "LCP" && typeof value === "number") {
        vitals.lcp_ms = Math.round(value);
      } else if (name === "INP" && typeof value === "number") {
        vitals.inp_ms = Math.round(value);
      } else if (name === "CLS" && typeof value === "number") {
        vitals.cls = Math.round(value * 1000) / 1000;
      }
    },
    booted: true,
  };

  function publishConsent(consent) {
    var next = cleanConsent(consent);
    if (!next) {
      return;
    }
    if (consentStamp(next) === lastConsent) {
      if (!pendingConsent) {
        pendingConsent = next;
      }
      return;
    }
    window.nb.consent(next);
  }

  function watchConsentUpdates() {
    var layer = window.dataLayer || (window.dataLayer = []);
    var original = layer.push;
    layer.push = function () {
      var result = original.apply(layer, arguments);
      var i;
      var command;
      for (i = 0; i < arguments.length; i++) {
        command = consentCommand(arguments[i]);
        if (!command || command.mode === "default") {
          continue;
        }
        publishConsent(mergeConsent(pendingConsent, command));
      }
      return result;
    };
  }

  function beginPage() {
    pendingConsent = readConsentCookie();
    if (pendingConsent) {
      lastConsent = consentStamp(pendingConsent);
      analyticsGranted = analyticsOf(pendingConsent) === "granted";
    }

    var replayed = replayConsent(readDataLayer());
    watchConsentUpdates();
    // The default is denied on every page. It is only the decision when nothing
    // is stored yet and Usercentrics has not sent an update. A later load keeps
    // the stored decision until an update actually changes it.
    if (replayed.sawUpdate || !pendingConsent) {
      publishConsent(replayed.current);
    }

    if (config.capturePageviews && !pageSent) {
      pageTimer = setTimeout(function () {
        sendPage(false);
      }, 400);
    }
    syncReplay();
  }

  var replayStop = null;
  var replayEvents = [];
  var replayBatch = "";
  var replaySending = false;
  var replayStopped = false;
  var replayTimer = 0;
  var replayLoading = false;
  var replayStarting = false;
  var replayEpoch = 0;

  function replayChosen() {
    var stored = "";
    try {
      stored = sessionStorage.getItem("nb-replay-sampled") || "";
    } catch (error) {
      stored = "";
    }
    if (stored === "1" || stored === "0") {
      return stored === "1";
    }
    var rate = Number(config.replaySample);
    if (config.replaySample === "" || !isFinite(rate)) {
      rate = 10;
    }
    if (rate > 100) {
      rate = 100;
    }
    if (rate < 0) {
      rate = 0;
    }
    var chosen = rate >= 100 || (rate > 0 && Math.random() * 100 < rate);
    try {
      sessionStorage.setItem("nb-replay-sampled", chosen ? "1" : "0");
    } catch (error) {}
    return chosen;
  }

  function syncReplay() {
    if (!config.capturePageviews || replayStopped) {
      return;
    }
    if (analyticsGranted && config.replayHost && config.replayToken && replayChosen()) {
      ensureReplay();
      return;
    }
    pauseReplay();
  }

  function pauseReplay() {
    replayEpoch += 1;
    replayStarting = false;
    if (replayStop) {
      try {
        replayStop();
      } catch (error) {}
      replayStop = null;
    }
    replayEvents = [];
    replayBatch = "";
    if (replayTimer) {
      clearTimeout(replayTimer);
      replayTimer = 0;
    }
  }

  function ensureReplay() {
    if (replayStop || replayLoading || replayStarting || replayStopped) {
      return;
    }
    var api = window.nbReplay;
    if (api && typeof api.record === "function") {
      startReplay(api.record);
      return;
    }
    replayLoading = true;
    var script = document.createElement("script");
    script.async = true;
    script.src = config.replayHost.replace(/\/$/, "") + "/replay.js";
    script.onload = function () {
      replayLoading = false;
      if (!replayStopped && analyticsGranted && window.nbReplay && typeof window.nbReplay.record === "function") {
        startReplay(window.nbReplay.record);
      }
    };
    script.onerror = function () {
      replayLoading = false;
    };
    document.head.appendChild(script);
  }

  function replayFontBytes(buffer) {
    var bytes = new Uint8Array(buffer);
    var binary = "";
    for (var i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
    return btoa(binary);
  }

  function replayFontMime(url) {
    var path = url.toLowerCase();
    if (path.indexOf(".woff2") !== -1) return "font/woff2";
    if (path.indexOf(".woff") !== -1) return "font/woff";
    if (path.indexOf(".ttf") !== -1) return "font/ttf";
    return "font/otf";
  }

  /**
   * Copies same-origin font files into a style tag before recording.
   * Playback runs on another origin, and the font host usually sends no CORS header.
   *
   * @param epoch - Recording generation. A newer pause drops the result.
   * @returns Resolves when the fonts are in the page, or after a short wait.
   */
  function embedReplayFonts(epoch) {
    return new Promise(function (resolve) {
      var settled = false;
      function finish() {
        if (settled) return;
        settled = true;
        resolve();
      }
      setTimeout(finish, 1500);
      var faces = [];
      var sheets;
      try {
        sheets = document.styleSheets;
      } catch (error) {
        finish();
        return;
      }
      for (var i = 0; i < sheets.length; i++) {
        var sheet = sheets[i];
        try {
          if (sheet.ownerNode && sheet.ownerNode.id === "nb-replay-fonts") continue;
        } catch (error) {}
        var rules = null;
        var base = location.href;
        try {
          rules = sheet.cssRules;
          if (sheet.href) base = sheet.href;
        } catch (error) {
          continue;
        }
        collectReplayFaces(rules, base, faces);
      }
      var seen = {};
      var urls = [];
      faces.forEach(function (face) {
        face.urls.forEach(function (url) {
          if (seen[url]) return;
          seen[url] = true;
          urls.push(url);
        });
      });
      if (!urls.length || epoch !== replayEpoch) {
        finish();
        return;
      }
      var budget = 96 * 1024;
      var fileCap = 48 * 1024;
      var data = {};
      var index = 0;
      function next() {
        if (epoch !== replayEpoch || index >= urls.length || budget <= 0) {
          injectReplayFonts(faces, data, epoch);
          finish();
          return;
        }
        var url = urls[index++];
        fetch(url, { credentials: "same-origin" })
          .then(function (response) {
            if (!response.ok) return null;
            var length = Number(response.headers.get("content-length") || 0);
            if (length > fileCap) return null;
            return response.arrayBuffer();
          })
          .then(function (buffer) {
            if (!buffer || buffer.byteLength > fileCap || buffer.byteLength > budget) return;
            budget -= buffer.byteLength;
            data[url] = "data:" + replayFontMime(url) + ";base64," + replayFontBytes(buffer);
          })
          .catch(function () {})
          .then(next);
      }
      next();
    });
  }

  function collectReplayFaces(rules, base, faces) {
    if (!rules) return;
    for (var i = 0; i < rules.length; i++) {
      var rule = rules[i];
      var text = "";
      try {
        text = rule.cssText || "";
      } catch (error) {
        continue;
      }
      if (text.indexOf("@font-face") === 0) {
        faces.push({ css: text, base: base, urls: replayFaceUrls(text, base) });
        continue;
      }
      var nested = null;
      var nestedBase = base;
      try {
        if (rule.styleSheet) {
          nested = rule.styleSheet.cssRules;
          if (rule.styleSheet.href) nestedBase = rule.styleSheet.href;
        } else if (rule.cssRules) {
          nested = rule.cssRules;
          if (rule.href) nestedBase = rule.href;
        }
      } catch (error) {
        nested = null;
      }
      if (nested && nested.length) collectReplayFaces(nested, nestedBase, faces);
    }
  }

  function replayFaceUrls(css, base) {
    var urls = [];
    var pattern = /url\(\s*(['"]?)([^)'"]+)\1\s*\)/gi;
    var match;
    while ((match = pattern.exec(css))) {
      var raw = (match[2] || "").trim();
      if (!raw || raw.indexOf("data:") === 0) continue;
      if (!/\.(?:woff2|woff|ttf|otf)(?:[?#]|$)/i.test(raw)) continue;
      try {
        urls.push(new URL(raw, base).href);
      } catch (error) {}
    }
    return urls;
  }

  function injectReplayFonts(faces, data, epoch) {
    if (epoch !== replayEpoch) return;
    var css = "";
    faces.forEach(function (face) {
      var out = face.css.replace(/url\(\s*(['"]?)([^)'"]+)\1\s*\)/gi, function (full, quote, raw) {
        var abs = "";
        try {
          abs = new URL((raw || "").trim(), face.base).href;
        } catch (error) {
          return full;
        }
        if (!data[abs]) return full;
        var mark = quote || '"';
        return "url(" + mark + data[abs] + mark + ")";
      });
      if (out.indexOf("data:font/") !== -1) css += out + "\n";
    });
    if (!css) return;
    var style = document.getElementById("nb-replay-fonts");
    if (!style) {
      style = document.createElement("style");
      style.id = "nb-replay-fonts";
      document.head.appendChild(style);
    }
    style.textContent = css;
  }

  function startReplay(record) {
    if (replayStop || replayStopped || replayStarting) {
      return;
    }
    var epoch = replayEpoch;
    replayStarting = true;
    embedReplayFonts(epoch).then(function () {
      if (epoch !== replayEpoch) {
        replayStarting = false;
        return;
      }
      replayStarting = false;
      if (replayStopped || replayStop) return;
      openReplay(record);
    });
  }

  function openReplay(record) {
    if (replayStop || replayStopped) {
      return;
    }
    var mouse = config.replayMouse === "high" ? 50 : config.replayMouse === "low" ? 500 : false;
    try {
      replayStop = record({
        emit: function (event) {
          if (!event || typeof event.type !== "number" || typeof event.timestamp !== "number") {
            return;
          }
          replayEvents.push({ type: event.type, data: event.data, timestamp: event.timestamp });
          if (replayEvents.length >= 250) {
            flushReplay(false);
          } else {
            scheduleReplay();
          }
        },
        checkoutEveryNms: 60000,
        checkoutEveryNth: 500,
        maskAllInputs: true,
        recordCanvas: false,
        collectFonts: true,
        blockClass: "rr-block",
        sampling: {
          mousemove: mouse,
          mouseInteraction: {
            MouseUp: false,
            MouseDown: false,
            Click: true,
            ContextMenu: false,
            DblClick: true,
            Focus: true,
            Blur: true,
            TouchStart: false,
            TouchEnd: false,
            TouchCancel: false,
          },
          scroll: 500,
          input: "last",
          media: 800,
        },
      });
    } catch (error) {
      replayStopped = true;
      pauseReplay();
    }
  }

  function scheduleReplay() {
    if (replayTimer || replaySending) {
      return;
    }
    replayTimer = setTimeout(function () {
      replayTimer = 0;
      flushReplay(false);
    }, 5000);
  }

  function flushReplay(leaving) {
    if (replaySending || replayEvents.length === 0 || !config.replayHost || !config.replayToken) {
      return;
    }
    if (!replayBatch) {
      replayBatch = mint();
    }
    var sentPage = pageId;
    var batchId = replayBatch;
    var events = replayEvents.splice(0, replayEvents.length);
    var body = JSON.stringify({
      pageId: sentPage,
      batchId: batchId,
      pageUrl: location.href,
      events: events,
    });
    replaySending = true;
    fetch(config.replayHost.replace(/\/$/, "") + "/v1/replay", {
      method: "POST",
      headers: {
        "content-type": "application/json",
        authorization: "Bearer " + config.replayToken,
      },
      body: body,
      keepalive: leaving && body.length < 60000,
    })
      .then(function (response) {
        if (response.status === 401 || response.status === 403 || response.status === 413 || response.status === 400) {
          replayStopped = true;
          pauseReplay();
          replaySending = false;
          return null;
        }
        if (!response.ok) {
          replaySending = false;
          restoreReplay(sentPage, events);
          return null;
        }
        return response.json();
      })
      .then(function (payload) {
        if (payload === null || replayStopped) {
          return;
        }
        replaySending = false;
        if (payload && payload.stop) {
          replayStopped = true;
          pauseReplay();
          return;
        }
        if (sentPage === pageId) {
          replayBatch = "";
        }
        if (replayEvents.length > 0) {
          scheduleReplay();
        }
      })
      .catch(function () {
        replaySending = false;
        restoreReplay(sentPage, events);
      });
  }

  function restoreReplay(sentPage, events) {
    if (sentPage !== pageId || replayStopped) {
      return;
    }
    replayEvents = events.concat(replayEvents);
    if (replayEvents.length > 1000) {
      replayStopped = true;
      pauseReplay();
      return;
    }
    scheduleReplay();
  }

  function copyFields(fields) {
    var copy = {};
    var key;
    for (key in fields) {
      if (Object.prototype.hasOwnProperty.call(fields, key)) {
        copy[key] = fields[key];
      }
    }
    return copy;
  }

  function elementText(el) {
    if (!el) {
      return "";
    }
    var text = clean((el.innerText || el.textContent || "").replace(/\s+/g, " "), 1024);
    if (text) {
      return text;
    }
    return clean(el.getAttribute("aria-label") || el.getAttribute("title") || "", 1024);
  }

  function linkTarget(href) {
    var url;
    var path;
    var file;
    try {
      url = new URL(href, window.location.href);
    } catch (error) {
      return { type: "click", link: clean(href, 2048), file: "" };
    }
    if (url.protocol === "tel:") {
      return { type: "phone_click", link: clean(url.href, 2048), file: "" };
    }
    if (url.protocol === "mailto:") {
      return { type: "email_click", link: clean(url.href, 2048), file: "" };
    }
    path = url.pathname || "";
    file = path.split("/").pop() || "";
    if (/\.(pdf|zip|rar|7z|docx?|xlsx?|pptx?|csv|gz|tgz)$/i.test(file)) {
      return {
        type: "file_download",
        link: clean(path + url.search, 2048),
        file: clean(file, 512),
      };
    }
    if (url.host && url.host !== window.location.host) {
      return { type: "outbound_click", link: clean(url.href, 2048), file: "" };
    }
    if (url.hash && url.pathname === window.location.pathname) {
      return { type: "click", link: clean(url.hash, 2048), file: "" };
    }
    return null;
  }

  function sectionOf(el) {
    var node = el;
    var heading;
    var text;
    var depth = 0;
    while (node && node !== document.body && depth < 6) {
      heading = node.previousElementSibling;
      var siblings = 0;
      while (heading && siblings < 4) {
        if (/^H[1-4]$/.test(heading.tagName)) {
          text = elementText(heading);
        } else {
          text = elementText(heading.querySelector("h1, h2, h3, h4"));
        }
        if (text) {
          return clean(text, 120);
        }
        heading = heading.previousElementSibling;
        siblings++;
      }
      node = node.parentElement;
      depth++;
    }
    return "";
  }

  function isSubmit(el) {
    if (!el) {
      return false;
    }
    if (el.tagName === "INPUT") {
      return el.type === "submit" || el.type === "image";
    }
    if (el.tagName !== "BUTTON") {
      return false;
    }
    if (el.type === "button") {
      return false;
    }
    return el.type === "submit" || !!el.form;
  }

  function sendClick(el) {
    var href;
    var target;
    var text;
    var section;
    var props;
    var link;
    if (!el || (el.closest && el.closest("[data-nb-event]"))) {
      return;
    }
    text = elementText(el);
    href = "";
    if (el.tagName === "A") {
      href = el.getAttribute("href") || "";
    } else if (el.closest) {
      link = el.closest("a[href]");
      href = link ? link.getAttribute("href") || "" : "";
    }
    target = href ? linkTarget(href) : { type: "click", link: "", file: "" };
    if (!target || (!text && !target.link)) {
      return;
    }
    props = {};
    if (text) {
      props.text = text;
    }
    if (target.link) {
      props.link_url = target.link;
    }
    if (target.file) {
      props.file_name = target.file;
    }
    section = sectionOf(el);
    if (section && section !== text) {
      props.section = section;
    }
    window.nb.track(target.type, props);
  }

  document.addEventListener("click", function (event) {
    var node = event.target;
    var marked;
    var name;
    var el;
    if (!node) {
      return;
    }
    if (node.nodeType !== 1) {
      node = node.parentElement;
    }
    if (!node || !node.closest) {
      return;
    }
    marked = node.closest("[data-nb-event]");
    if (marked) {
      name = eventName(marked.getAttribute("data-nb-event"));
      if (name) {
        window.nb.track(name, propsFrom(marked));
      }
      return;
    }
    if (event.button && event.button !== 0) {
      return;
    }
    el = node.closest("a[href], button, summary, [role='button'], [aria-expanded]");
    if (!el || el.tagName === "SUMMARY" || el.closest("summary") || isSubmit(el)) {
      return;
    }
    if (el.getAttribute("aria-expanded") === "true") {
      return;
    }
    sendClick(el);
  }, true);

  document.addEventListener("toggle", function (event) {
    var details = event.target;
    var summary;
    if (!details || details.tagName !== "DETAILS" || !details.open) {
      return;
    }
    summary = details.querySelector("summary");
    sendClick(summary || details);
  }, true);

  var scrollFrame = 0;

  function onScroll() {
    if (scrollFrame) {
      return;
    }
    scrollFrame = window.requestAnimationFrame(function () {
      scrollFrame = 0;
      noteScroll(true);
    });
  }

  function onResize() {
    if (scrollFrame) {
      return;
    }
    scrollFrame = window.requestAnimationFrame(function () {
      scrollFrame = 0;
      noteScroll(false);
    });
  }

  function stampOnce() {
    if (formsStamped) {
      return;
    }
    formsStamped = true;
    stampForms();
  }

  function leavePage() {
    if (!config.capturePageviews) {
      flush(true);
      return;
    }
    flushReplay(true);
    if (pageLeft) {
      flush(true);
      return;
    }
    pageLeft = true;
    pauseEngagement();
    noteScroll(false);
    ensurePage();
    if (finalChanged()) {
      sendPageUpdate();
    }
    flush(true);
  }

  function resetFormEvents() {
    formsStamped = false;
    var eventInputs = document.querySelectorAll("input[name='nbEventId']");
    for (var i = 0; i < eventInputs.length; i++) {
      eventInputs[i].value = mint();
    }
  }

  function resetPage() {
    if (!config.capturePageviews) {
      resetFormEvents();
      flush(true);
      return;
    }
    flushReplay(true);
    pauseReplay();
    pageId = mint();
    requestId = "";
    pageStarted = Date.now();
    pageSent = false;
    maxScroll = 0;
    scrollSent = {};
    engagedMs = 0;
    visibleSince = 0;
    vitals = {};
    lastSentScroll = -1;
    lastSentEngaged = -1;
    lastSentVitals = "";
    pageLeft = false;
    window.nb.pageViewId = pageId;
    var inputs = document.querySelectorAll("input[name='nbPageId']");
    var i;
    for (i = 0; i < inputs.length; i++) {
      inputs[i].value = pageId;
    }
    resetFormEvents();
    resumeEngagement();
    sendPage(false);
    flush(true);
    syncReplay();
  }

  function listen() {
    if (config.capturePageviews) {
      window.addEventListener("scroll", onScroll, { passive: true });
      window.addEventListener("resize", onResize);
      window.addEventListener("load", function () {
        noteScroll(false);
      });
      resumeEngagement();
      window.addEventListener("blur", function () {
        setTimeout(function () {
          if (!document.hasFocus()) {
            pauseEngagement();
          }
        }, 0);
      });
      window.addEventListener("focus", resumeEngagement);
    }
    document.addEventListener("visibilitychange", function () {
      if (document.visibilityState === "hidden") {
        leavePage();
      } else if (config.capturePageviews) {
        pageLeft = false;
        resumeEngagement();
      }
    });
    window.addEventListener("pagehide", leavePage);
    window.addEventListener("pageshow", function (event) {
      if (event.persisted) {
        resetPage();
      } else if (config.capturePageviews) {
        resumeEngagement();
      }
    });
    document.addEventListener("pointerdown", stampOnce, true);
    document.addEventListener("focusin", stampOnce, true);
    document.addEventListener("submit", function () {
      stampOnce();
      stampForms();
    }, true);
    document.addEventListener("input", onFormStart, true);
    document.addEventListener("change", onFormStart, true);
    document.addEventListener("play", onVideo, true);
    document.addEventListener("timeupdate", onVideo, true);
    document.addEventListener("ended", onVideo, true);
  }

  var startedForms = {};

  function onFormStart(event) {
    var field = event.target;
    var form = field && field.form;
    if (!form || (form.method || "").toLowerCase() !== "post" || startedForms[form]) {
      return;
    }
    startedForms[form] = true;
    var handle = form.querySelector("input[name='handle']");
    var formId = handle && handle.value ? handle.value : (form.id || form.getAttribute("name") || "");
    window.nb.track("form_start", { form_id: clean(formId, 64) });
  }

  function trackVideoMilestone(name, props, percent) {
    var milestone = copyFields(props);
    milestone.video_percent = percent;
    window.nb.track(name, milestone);
  }

  function onVideo(event) {
    var video = event.target;
    if (!video || video.tagName !== "VIDEO") {
      return;
    }
    if (video.muted && video.autoplay) {
      return;
    }
    if (video.loop) {
      return;
    }
    var marks = video.__nbMarks || (video.__nbMarks = {});
    var url;
    try {
      url = new URL(video.currentSrc || video.src, window.location.href);
    } catch (error) {
      url = null;
    }
    var path = url ? url.pathname : "";
    var file = path.split("/").pop() || "";
    var title = video.getAttribute("title") || video.getAttribute("aria-label") || file;
    var duration = Number(video.duration);
    var props = {
      video_url: clean(path, 2048),
      video_title: clean(title, 256),
    };
    if (Number.isFinite(duration) && duration > 0) {
      props.video_duration = Math.round(duration);
    }
    if (event.type === "play" && !marks.start) {
      marks.start = true;
      window.nb.track("video_start", copyFields(props));
    }
    if (!Number.isFinite(duration) || duration <= 0) {
      return;
    }
    var percent = event.type === "ended" ? 100 : (video.currentTime / duration) * 100;
    var steps = [25, 50, 75];
    var i;
    for (i = 0; i < steps.length; i++) {
      if (percent >= steps[i] && !marks[steps[i]]) {
        marks[steps[i]] = true;
        trackVideoMilestone("video_progress", props, steps[i]);
      }
    }
    if (event.type === "ended" && !marks.ended) {
      marks.ended = true;
      trackVideoMilestone("video_complete", props, 100);
    }
  }

  function loadVitals() {
    if (!config.capturePageviews || !config.captureWebVitals || !config.vitalsUrl) {
      return;
    }
    var run = function () {
      var script = document.createElement("script");
      script.src = config.vitalsUrl;
      script.async = true;
      document.head.appendChild(script);
    };
    var after = function () {
      if (window.requestIdleCallback) {
        window.requestIdleCallback(run);
      } else {
        setTimeout(run, 1);
      }
    };
    if (document.readyState === "complete") {
      after();
    } else {
      window.addEventListener("load", after);
    }
  }

  function start() {
    pageStarted = Date.now();
    var queuedIndex;
    for (queuedIndex = 0; queuedIndex < queued.length; queuedIndex++) {
      var item = queued[queuedIndex];
      if (!item || !item.length || typeof window.nb[item[0]] !== "function" || item[0] === "q") {
        continue;
      }
      window.nb[item[0]].apply(window.nb, item.slice(1));
    }
    beginPage();
    listen();
    loadVitals();
  }

  if (document.prerendering) {
    document.addEventListener("prerenderingchange", start, { once: true });
  } else {
    start();
  }
})();
