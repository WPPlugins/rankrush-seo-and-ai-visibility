/*
 * RankRush checks: the SEO and GEO analysis behind the editor box.
 *
 * Pure and deterministic: an input object in, a list of results out. No
 * network, no model. The box re-runs it on every edit, so it must stay cheap.
 * Loaded in wp-admin as a plain script (window.RankRushChecks) and by the
 * vitest suite in tests/ (globalThis.RankRushChecks).
 */
(function (root) {
  'use strict';

  var TITLE_MIN = 30;
  var TITLE_MAX = 60;
  var TITLE_HARD_MAX = 70;
  var DESC_MIN = 120;
  var DESC_MAX = 156;
  var DESC_HARD_MAX = 175;

  // Lowercase, strip diacritics, so "Zubar Zagreb" matches "zubara u Zagrebu".
  // NFD splits č/ć/š/ž into base + mark; đ has no decomposition, so map it.
  function fold(text) {
    return String(text || '')
      .toLowerCase()
      .replace(/đ/g, 'd')
      .normalize('NFD')
      .replace(/[̀-ͯ]/g, '');
  }

  function words(text) {
    return fold(text).match(/[\p{L}\p{N}]+/gu) || [];
  }

  // Inflected languages (Croatian, German, …) change word endings, so a word
  // matches on its stem: everything but the last two letters, never under four.
  function stem(word) {
    return word.length <= 4 ? word : word.slice(0, Math.max(4, word.length - 2));
  }

  function escapeRe(s) {
    return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  }

  // The keyword as a phrase: each word in order, any ending, any separator.
  function phraseRe(keyword) {
    var parts = words(keyword).map(function (w) {
      return w.length <= 2 ? escapeRe(w) : escapeRe(stem(w)) + '[\\p{L}\\p{N}]*';
    });
    if (!parts.length) return null;
    return new RegExp('(?:^|[^\\p{L}\\p{N}])' + parts.join('[^\\p{L}\\p{N}]+') + '(?![\\p{L}\\p{N}])', 'gu');
  }

  /** True when `text` carries the keyword: as a phrase, or every word of three letters or more. */
  function hasKeyword(text, keyword) {
    var re = phraseRe(keyword);
    if (!re) return false;
    var folded = fold(text);
    if (re.test(folded)) return true;
    var significant = words(keyword).filter(function (w) { return w.length > 2; });
    if (!significant.length) return false;
    var textWords = words(text);
    return significant.every(function (w) {
      var s = stem(w);
      return textWords.some(function (t) { return t.indexOf(s) === 0; });
    });
  }

  function countPhrase(text, keyword) {
    var re = phraseRe(keyword);
    if (!re) return 0;
    var m = fold(text).match(re);
    return m ? m.length : 0;
  }

  function slugify(text) {
    return words(text).join('-');
  }

  function parse(html) {
    var doc = new DOMParser().parseFromString('<body>' + (html || '') + '</body>', 'text/html');
    var body = doc.body;
    var text = (body.textContent || '').replace(/\s+/g, ' ').trim();
    var paragraphs = Array.prototype.map.call(body.querySelectorAll('p'), function (p) {
      return (p.textContent || '').replace(/\s+/g, ' ').trim();
    }).filter(Boolean);
    var headings = Array.prototype.map.call(body.querySelectorAll('h2, h3'), function (h) {
      return (h.textContent || '').trim();
    });
    var links = Array.prototype.map.call(body.querySelectorAll('a[href]'), function (a) {
      return a.getAttribute('href') || '';
    });
    var images = Array.prototype.slice.call(body.querySelectorAll('img'));
    return {
      text: text,
      wordCount: words(text).length,
      paragraphs: paragraphs,
      headings: headings,
      h1Count: body.querySelectorAll('h1').length,
      links: links,
      images: images.length,
      imagesWithoutAlt: images.filter(function (img) { return !(img.getAttribute('alt') || '').trim(); }).length,
      lists: body.querySelectorAll('ul, ol').length,
      tables: body.querySelectorAll('table').length,
      jsonLd: /application\/ld\+json/i.test(html || ''),
    };
  }

  function hostOf(href) {
    try {
      return new URL(href, 'https://relative.invalid').hostname.replace(/^www\./, '');
    } catch (e) {
      return '';
    }
  }

  function splitLinks(links, siteHost) {
    var own = (siteHost || '').replace(/^www\./, '');
    var internal = 0;
    var external = 0;
    links.forEach(function (href) {
      if (/^(#|mailto:|tel:|javascript:)/i.test(href)) return;
      var host = hostOf(href);
      if (host === 'relative.invalid' || host === own) internal++;
      else if (host) external++;
    });
    return { internal: internal, external: external };
  }

  /**
   * One check. `fix` is the concrete answer to a failing check:
   * { label, value, apply? }. `apply` names a box field ('title' | 'slug' | 'description') the value can be
   * written into with one click; without it the value is text to copy into the content.
   */
  function result(id, status, text, fix) {
    var r = { id: id, status: status, text: text };
    if (fix && fix.value) r.fix = fix;
    return r;
  }

  // ---- suggestions: built from the focus keyword, deterministic ------------

  /** The keyword as words to write with: trimmed, no trailing question mark, single spaces. */
  function cleanKeyword(kw) {
    return String(kw || '').replace(/\s+/g, ' ').trim().replace(/\s*\?+$/, '');
  }

  function upperFirst(s) {
    return s ? s.charAt(0).toLocaleUpperCase() + s.slice(1) : s;
  }

  /** "<Keyword> - <Site>", or the keyword alone when that runs past Google's cut; null when even that is too long. */
  function suggestTitle(kw, brand, separator) {
    var head = upperFirst(cleanKeyword(kw));
    if (!head) return null;
    var full = brand ? head + ' ' + (separator || '-') + ' ' + brand : head;
    if (full.length <= TITLE_MAX) return full;
    return head.length <= TITLE_MAX ? head : null;
  }

  /** The current description led by the keyword, when that still fits; else null. */
  function suggestDescription(kw, desc) {
    var head = upperFirst(cleanKeyword(kw));
    if (!head || !desc) return null;
    var out = head + '. ' + desc;
    return out.length <= DESC_MAX ? out : null;
  }

  /** A subheading that answers the search: the keyword itself, as a question when it was asked as one. */
  function suggestHeading(kw) {
    var clean = upperFirst(cleanKeyword(kw));
    return /\?\s*$/.test(String(kw || '')) ? clean + '?' : clean;
  }

  /**
   * What the checks look at:
   *   page     a post, page or product: the content is the page body (default)
   *   archive  a category / tag / product category: the content is its description,
   *            which sits above the list the theme prints, so it is judged as a shorter text
   *   shop     the WooCommerce shop page: WooCommerce prints the body (the product grid),
   *            so there is no content of the owner's to check, only title, description, slug
   */
  function modeOf(input) {
    return input.mode === 'archive' || input.mode === 'shop' ? input.mode : 'page';
  }

  /** False when the page body is not the owner's text: a page builder, or the shop page. */
  function checksContent(input) {
    return !input.builder && modeOf(input) !== 'shop';
  }

  function seoChecks(input, page) {
    var out = [];
    var archive = modeOf(input) === 'archive';
    var kw = (input.keyword || '').trim();
    var title = (input.title || '').trim();
    var desc = (input.description || '').trim();

    if (!kw) {
      out.push(result('keyword_set', 'bad', 'Set a focus keyword to check this page against it.'));
    } else {
      var titleHit = hasKeyword(title, kw);
      out.push(result('title_keyword', titleHit ? 'good' : 'bad',
        titleHit ? 'The SEO title contains the focus keyword.' : 'Put the focus keyword in the SEO title, ideally near the start.',
        titleHit ? null : { label: 'SEO title', value: suggestTitle(kw, input.brand, input.separator), apply: 'title' }));
      var descHit = hasKeyword(desc, kw);
      out.push(result('description_keyword', descHit ? 'good' : 'bad',
        descHit ? 'The meta description contains the focus keyword.' : 'Use the focus keyword in the meta description.',
        descHit ? null : { label: 'Meta description', value: suggestDescription(kw, desc), apply: 'description' }));
      var slugHit = hasKeyword((input.slug || '').replace(/-/g, ' '), kw);
      out.push(result('slug_keyword', slugHit ? 'good' : 'ok',
        slugHit ? 'The slug contains the focus keyword.' : 'The slug does not contain the focus keyword.',
        slugHit ? null : { label: 'Slug', value: slugify(cleanKeyword(kw)), apply: 'slug' }));
      if (checksContent(input)) {
        var intro = page.paragraphs[0] || '';
        var introHit = hasKeyword(intro, kw);
        out.push(result('intro_keyword', introHit ? 'good' : 'bad',
          introHit ? 'The first paragraph mentions the focus keyword.' : 'Mention the focus keyword in the first paragraph.',
          introHit ? null : { label: 'Work this into the first paragraph', value: upperFirst(cleanKeyword(kw)) }));
        var inHeading = page.headings.some(function (h) { return hasKeyword(h, kw); });
        out.push(result('subheading_keyword', inHeading ? 'good' : 'ok',
          inHeading ? 'A subheading (H2/H3) uses the focus keyword.' : 'No H2 or H3 uses the focus keyword yet.',
          inHeading ? null : { label: 'Add an H2 such as', value: suggestHeading(kw) }));
        if (page.wordCount >= 100) {
          var density = (countPhrase(page.text, kw) * words(kw).length * 100) / page.wordCount;
          var d = density.toFixed(1) + '%';
          if (density > 3) out.push(result('keyword_density', 'bad', 'Keyword density is ' + d + '. Above 3% reads as stuffing; use it less.'));
          else if (density < 0.5) {
            out.push(result('keyword_density', 'ok', 'Keyword density is ' + d + '. Use the exact phrase a few more times.',
              { label: 'The exact phrase', value: cleanKeyword(kw) }));
          } else out.push(result('keyword_density', 'good', 'Keyword density is ' + d + '.'));
        }
      }
    }

    if (!title) out.push(result('title_length', 'bad', 'Write an SEO title.', kw ? { label: 'SEO title', value: suggestTitle(kw, input.brand, input.separator), apply: 'title' } : null));
    else if (title.length > TITLE_HARD_MAX) out.push(result('title_length', 'bad', 'The SEO title is ' + title.length + ' characters. Google cuts it at about ' + TITLE_MAX + '.'));
    else if (title.length < TITLE_MIN || title.length > TITLE_MAX) out.push(result('title_length', 'ok', 'The SEO title is ' + title.length + ' characters. Aim for ' + TITLE_MIN + ' to ' + TITLE_MAX + '.'));
    else out.push(result('title_length', 'good', 'The SEO title length is good (' + title.length + ' characters).'));

    if (!desc) out.push(result('description_length', 'bad', 'Write a meta description, or Google picks a sentence for you.'));
    else if (desc.length > DESC_HARD_MAX) out.push(result('description_length', 'bad', 'The meta description is ' + desc.length + ' characters. Google cuts it at about ' + DESC_MAX + '.'));
    else if (desc.length < DESC_MIN || desc.length > DESC_MAX) out.push(result('description_length', 'ok', 'The meta description is ' + desc.length + ' characters. Aim for ' + DESC_MIN + ' to ' + DESC_MAX + '.'));
    else out.push(result('description_length', 'good', 'The meta description length is good (' + desc.length + ' characters).'));

    if (checksContent(input)) {
      if (archive) {
        // A category description introduces the list below it: 100 words already gives search engines and AI something to read.
        if (page.wordCount >= 100) out.push(result('text_length', 'good', 'The description has ' + page.wordCount + ' words.'));
        else if (page.wordCount >= 50) out.push(result('text_length', 'ok', 'The description has ' + page.wordCount + ' words. Category pages that rank usually say 100 or more about what they list.'));
        else out.push(result('text_length', 'bad', 'The description has ' + page.wordCount + ' words. Under 50 leaves this category page thin: say what it lists, for whom, and why here.'));
      } else if (page.wordCount >= 600) out.push(result('text_length', 'good', 'The text has ' + page.wordCount + ' words.'));
      else if (page.wordCount >= 300) out.push(result('text_length', 'ok', 'The text has ' + page.wordCount + ' words. Pages that rank usually have 600 or more.'));
      else out.push(result('text_length', 'bad', 'The text has ' + page.wordCount + ' words. Under 300 is thin for a page you want found.'));

      var links = splitLinks(page.links, input.siteHost);
      out.push(result('internal_links', links.internal ? 'good' : 'bad',
        links.internal ? 'Links to ' + links.internal + ' other page' + (links.internal === 1 ? '' : 's') + ' on your site.'
          : archive ? 'Link the description to at least one other page on your site (a related category, a guide).' : 'Link to at least one other page on your site.'));

      if (!page.images) out.push(result('image_alt', 'ok', 'No images. A relevant image with alt text helps.'));
      else if (page.imagesWithoutAlt) out.push(result('image_alt', 'bad', page.imagesWithoutAlt + ' of ' + page.images + ' images have no alt text.'));
      else out.push(result('image_alt', 'good', 'Every image has alt text.'));

      if (page.h1Count) {
        out.push(result('single_h1', 'bad', archive
          ? 'The description has its own H1. Your theme already prints the category name as the H1; use H2 instead.'
          : 'The content has its own H1. Your theme already prints the title as the H1; use H2 instead.'));
      }
    }
    return out;
  }

  function geoChecks(input, page) {
    var out = [];
    if (!checksContent(input)) return out;
    var archive = modeOf(input) === 'archive';

    var first = page.paragraphs[0] || '';
    var firstWords = words(first).length;
    if (!first) {
      out.push(result('answer_first', 'bad', archive
        ? 'Open the description with a paragraph that says what this category offers, in words an AI can quote.'
        : 'Open with a paragraph that answers the page\'s question directly.'));
    }
    else if (firstWords > 80) out.push(result('answer_first', 'ok', 'The first paragraph is ' + firstWords + ' words. AI answers quote short passages; lead with a 40 to 60 word answer.'));
    else if (firstWords < 15) out.push(result('answer_first', 'ok', 'The first paragraph is ' + firstWords + ' words. Make it a complete answer an AI can quote on its own.'));
    else out.push(result('answer_first', 'good', archive ? 'The description opens with a short, quotable answer.' : 'The page opens with a short, quotable answer.'));

    var questions = page.headings.filter(function (h) { return /\?\s*$/.test(h); }).length;
    out.push(result('question_headings', questions >= 2 ? 'good' : 'ok',
      questions >= 2 ? questions + ' subheadings are phrased as questions people ask.' : 'Phrase some H2s as the questions people type into ChatGPT or Google.'));

    var hasFaq = page.headings.some(function (h) {
      return /\b(faq|frequently asked|cesta pitanja|pitanja i odgovori|haufige fragen)\b/.test(fold(h));
    }) || questions >= 3;
    out.push(result('faq', hasFaq ? 'good' : 'ok',
      hasFaq ? 'Has a questions-and-answers section.' : 'Add an FAQ section: AI engines lift question-and-answer pairs almost verbatim.'));

    var structured = page.lists + page.tables;
    out.push(result('lists_tables', structured ? 'good' : 'ok',
      structured ? 'Uses lists or tables, which AI answers reuse.' : 'Add a list or a table. Steps, options and comparisons get quoted more often than prose.'));

    var facts = (page.text.match(/\d+(?:[.,]\d+)?\s?(?:%|€|\$|eur|kn|km|m2|kg|h|min)?/gi) || []).length;
    if (facts >= 5) out.push(result('facts', 'good', 'Gives concrete numbers (' + facts + ').'));
    else if (facts) out.push(result('facts', 'ok', 'Only ' + facts + ' concrete number' + (facts === 1 ? '' : 's') + '. Prices, timings and quantities make a page worth citing.'));
    else out.push(result('facts', 'bad', 'No concrete numbers. Add prices, timings, sizes or results an AI can cite.'));

    var external = splitLinks(page.links, input.siteHost).external;
    out.push(result('sources', external ? 'good' : 'ok',
      external ? 'Cites ' + external + ' outside source' + (external === 1 ? '' : 's') + '.' : 'Cite an outside source for your claims. Pages that back up facts get cited more.'));

    if (input.brand) {
      var named = hasKeyword(page.text, input.brand);
      out.push(result('brand_named', named ? 'good' : 'ok',
        named ? 'Names ' + input.brand + ' in the text.' : 'Name ' + input.brand + ' in the text, so an answer that quotes this page credits you.'));
    }

    var long = page.paragraphs.filter(function (p) { return words(p).length > 150; }).length;
    out.push(result('passage_length', long ? 'ok' : 'good',
      long ? long + ' paragraph' + (long === 1 ? ' is' : 's are') + ' over 150 words. Split them so each one answers one thing.' : 'Paragraphs are short enough to quote on their own.'));

    var schema = page.jsonLd || !!input.seoPlugin;
    out.push(result('structured_data', schema ? 'good' : 'ok',
      schema ? 'The page carries structured data.' : 'No structured data. Add FAQ or Article schema so engines read the page\'s facts reliably.'));

    if (input.modifiedDaysAgo != null) {
      var days = input.modifiedDaysAgo;
      out.push(result('freshness', days <= 365 ? 'good' : 'ok',
        days <= 365 ? 'Updated within the last year.' : 'Last updated ' + days + ' days ago. AI engines favour pages that are kept current.'));
    }
    return out;
  }

  /** 'good' | 'ok' | 'bad' for a list of results: good scores 2, ok 1, bad 0. */
  function score(results) {
    if (!results.length) return 'none';
    var points = results.reduce(function (sum, r) {
      return sum + (r.status === 'good' ? 2 : r.status === 'ok' ? 1 : 0);
    }, 0);
    var ratio = points / (results.length * 2);
    return ratio >= 0.8 ? 'good' : ratio >= 0.5 ? 'ok' : 'bad';
  }

  /**
   * Run every check.
   * input: { keyword, title, description, slug, contentHtml, siteHost, brand,
   *          seoPlugin, builder, modifiedDaysAgo, mode: 'page' | 'archive' | 'shop' }
   */
  function analyze(input) {
    var page = parse(input.contentHtml || '');
    var seo = seoChecks(input, page);
    var geo = geoChecks(input, page);
    return { seo: seo, geo: geo, seoScore: score(seo), geoScore: score(geo), wordCount: page.wordCount };
  }

  root.RankRushChecks = {
    analyze: analyze,
    hasKeyword: hasKeyword,
    countPhrase: countPhrase,
    slugify: slugify,
    suggestTitle: suggestTitle,
    score: score,
    limits: { TITLE_MIN: TITLE_MIN, TITLE_MAX: TITLE_MAX, DESC_MIN: DESC_MIN, DESC_MAX: DESC_MAX },
  };
})(typeof window !== 'undefined' ? window : globalThis);
