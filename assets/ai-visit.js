/*
 * RankRush AI visits: count a visit that arrived from an AI assistant
 * (ChatGPT, Perplexity, Claude, Gemini, Copilot and others), so the site owner
 * can see which pages AI sends people to (RankRush › AI visits).
 *
 * Runs in the browser because page caches answer most visits before
 * WordPress runs. Sends one small request to this site's own REST API, and
 * only when the visitor came from an assistant: every other visit sends
 * nothing. What it sends: the assistant's host or utm_source, and the page
 * path. No cookie is set; a sessionStorage flag keeps a reload from counting
 * twice. The server checks everything again (includes/referrals/).
 *
 * Inlined into the page by includes/referrals/beacon.php, with
 * window.rankrushAiVisit = { endpoint, sources: { name: [domain] }, utm: { name: [word] } }.
 * The vitest suite reads window.RankRushAiVisit.aiReferral.
 */
(function (root) {
  'use strict';

  function cleanHost(host) {
    return String(host || '').toLowerCase().replace(/:\d+$/, '').replace(/^www\./, '');
  }

  function hostOf(url) {
    try {
      return cleanHost(new URL(url).hostname);
    } catch (e) {
      return '';
    }
  }

  function sourceFromHost(host, sources) {
    host = cleanHost(host);
    if (!host) return '';
    for (var name in sources) {
      var domains = sources[name] || [];
      for (var i = 0; i < domains.length; i++) {
        var d = domains[i];
        if (host === d || host.slice(-(d.length + 1)) === '.' + d) return name;
      }
    }
    return '';
  }

  function sourceFromUtm(utm, sources, words) {
    utm = String(utm || '').toLowerCase().trim();
    if (!utm || utm.length > 100) return '';
    var byHost = sourceFromHost(utm, sources);
    if (byHost) return byHost;
    for (var name in words) {
      var list = words[name] || [];
      for (var i = 0; i < list.length; i++) {
        if (utm.indexOf(list[i]) !== -1) return name;
      }
    }
    return '';
  }

  /**
   * What to send for this visit, or null when no assistant sent it.
   * referrer: document.referrer; search: location.search; selfHost: location.hostname.
   */
  function aiReferral(referrer, search, selfHost, config) {
    var sources = (config && config.sources) || {};
    var words = (config && config.utm) || {};
    var host = hostOf(referrer);
    if (host && host !== cleanHost(selfHost) && sourceFromHost(host, sources)) {
      return { host: host, utm: '' };
    }
    var utm = '';
    try {
      utm = new URLSearchParams(search || '').get('utm_source') || '';
    } catch (e) {
      utm = '';
    }
    if (utm && sourceFromUtm(utm, sources, words)) {
      return { host: '', utm: String(utm).toLowerCase().trim() };
    }
    return null;
  }

  root.RankRushAiVisit = { aiReferral: aiReferral };

  var config = root.rankrushAiVisit;
  var nav = root.navigator;
  var loc = root.location;
  if (!config || !config.endpoint || !nav || typeof nav.sendBeacon !== 'function' || !loc || typeof document === 'undefined') {
    return;
  }
  var hit = aiReferral(document.referrer, loc.search, loc.hostname, config);
  if (!hit) return;
  var key = 'rankrush_ai_visit:' + loc.pathname;
  try {
    if (root.sessionStorage.getItem(key)) return;
    root.sessionStorage.setItem(key, '1');
  } catch (e) {
    // No sessionStorage (a private window, blocked storage): count it anyway.
  }
  try {
    var body = JSON.stringify({ host: hit.host, utm: hit.utm, path: loc.pathname });
    // text/plain keeps it a simple request: no preflight.
    nav.sendBeacon(config.endpoint, new Blob([body], { type: 'text/plain' }));
  } catch (e) {
    // Counting must never break the page.
  }
})(typeof window !== 'undefined' ? window : globalThis);
