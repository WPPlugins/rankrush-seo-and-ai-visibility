/*
 * The RankRush box: keeps the Google preview, length meters and checks live
 * while the page is edited, in the block editor and the classic editor alike.
 *
 * Block editor: our fields are also written into the editor's own state
 * (post meta + slug), which marks the post as changed so "Update" lights up,
 * and saves them through REST with the rest of the post. Classic editor: the
 * fields are plain form inputs saved with the post form.
 *
 * Category / tag / product category edit screens (config.screen === 'term')
 * get the same box: the name, slug and description come from the term form
 * (#name, #slug, #description or its visual editor), and the box's own fields
 * are saved with that form.
 */
(function () {
  'use strict';

  var box = document.querySelector('.rankrush[data-config]');
  if (!box || !window.RankRushChecks) return;

  var Checks = window.RankRushChecks;
  var config = JSON.parse(box.getAttribute('data-config') || '{}');
  var $ = function (sel) { return box.querySelector(sel); };

  var termScreen = config.screen === 'term';
  var fields = {
    keyword: $('#rankrush-keyword'),
    keywords: $('#rankrush-keywords'),
    title: $('#rankrush-title'),
    // A term form has its own Slug field; the box checks it and Apply writes into it.
    slug: termScreen ? document.getElementById('slug') : $('#rankrush-slug'),
    description: $('#rankrush-description'),
  };
  if (!fields.slug) return;
  var metaKeys = {
    keyword: '_rankrush_focus_keyword',
    keywords: '_rankrush_keywords',
    title: '_rankrush_title',
    description: '_rankrush_description',
  };

  var data = window.wp && window.wp.data;
  var blockEditor = !!(data && data.select('core/editor') && document.body.classList.contains('block-editor-page'));

  // ---- what the editor currently holds -------------------------------------

  /** The live text of a classic editor: its visual editor when that is showing, else the textarea. */
  function classicContent(id) {
    var mce = window.tinymce && window.tinymce.get(id || 'content');
    if (mce && !mce.isHidden()) return mce.getContent();
    var textarea = document.getElementById(id || 'content');
    if (!textarea) return '';
    // The Text tab holds unwrapped paragraphs: wrap blank-line blocks so the
    // paragraph checks see what wpautop() will print.
    return textarea.value.split(/\n\s*\n/).map(function (block) {
      return /^\s*<(p|h\d|ul|ol|table|div|blockquote|figure)/i.test(block) ? block : '<p>' + block + '</p>';
    }).join('\n');
  }

  function editorState() {
    if (termScreen) {
      // WordPress makes the slug from the name when the Slug field is left empty.
      var name = document.getElementById('name');
      var nameValue = name ? name.value : '';
      return {
        title: nameValue,
        slug: fields.slug.value || Checks.slugify(nameValue),
        content: classicContent('description'),
      };
    }
    if (blockEditor) {
      var editor = data.select('core/editor');
      return {
        title: editor.getEditedPostAttribute('title') || '',
        // A new post has no slug until it is saved; the editor's suggestion stands in.
        slug: editor.getEditedPostAttribute('slug') || ((editor.getPermalinkParts && editor.getPermalinkParts()) || {}).postName || '',
        content: editor.getEditedPostContent() || '',
      };
    }
    var titleInput = document.getElementById('title');
    // The permalink editor ("Edit" next to the permalink) shows the full slug here; the Slug box keeps #post_name.
    var shown = document.getElementById('editable-post-name-full');
    var slugInput = document.getElementById('post_name');
    return {
      title: titleInput ? titleInput.value : '',
      slug: (shown && shown.textContent.trim()) || (slugInput ? slugInput.value : ''),
      content: classicContent(),
    };
  }

  // ---- rendering -----------------------------------------------------------

  function truncate(text, max) {
    return text.length > max ? text.slice(0, max - 1).replace(/\s+\S*$/, '') + ' …' : text;
  }

  function effectiveTitle(state) {
    return fields.title.value.trim() || config.inheritedTitle ||
      [state.title, config.separator, config.siteName].filter(Boolean).join(' ');
  }

  function effectiveDescription() {
    return fields.description.value.trim() || config.inheritedDesc || '';
  }

  function renderSerp(state) {
    var slug = fields.slug.value.trim() || state.slug || '';
    var url = (config.permalink || '').replace('%postname%', slug);
    var crumbs = url.replace(/^https?:\/\//, '').replace(/\/$/, '').split('/').join(' › ');
    $('.rankrush-serp-name').textContent = config.siteName || '';
    $('.rankrush-serp-url').textContent = crumbs;
    $('.rankrush-serp-title').textContent = truncate(effectiveTitle(state), Checks.limits.TITLE_MAX);
    var desc = effectiveDescription();
    var descEl = $('.rankrush-serp-desc');
    descEl.textContent = desc ? truncate(desc, Checks.limits.DESC_MAX) : 'Google will pick a sentence from the page.';
    descEl.classList.toggle('is-empty', !desc);
  }

  function renderMeter(id, length, min, max) {
    var meter = box.querySelector('.rankrush-meter[data-for="' + id + '"]');
    var status = !length ? 'bad' : length < min ? 'ok' : length <= max ? 'good' : length <= max + 15 ? 'ok' : 'bad';
    meter.setAttribute('data-status', status);
    meter.firstElementChild.style.width = Math.min(100, (length / max) * 100) + '%';
    meter.title = length + ' / ' + max;
  }

  var ORDER = { bad: 0, ok: 1, good: 2 };

  /** Write a suggested value into a box field, as if typed: the editor and the checks follow. */
  function applyFix(field, value) {
    var input = fields[field];
    if (!input) return;
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function copyText(value, button) {
    var done = function () {
      button.textContent = 'Copied';
      setTimeout(function () { button.textContent = 'Copy'; }, 1500);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(value).then(done, function () {});
  }

  /** "SEO title: <value> [Apply]" under a failing check; content text gets [Copy] instead. */
  function fixLine(fix) {
    var line = document.createElement('span');
    line.className = 'rankrush-fix';
    var label = document.createElement('span');
    label.className = 'rankrush-fix-label';
    label.textContent = fix.label + ':';
    var value = document.createElement('code');
    value.textContent = fix.value;
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'button button-small';
    button.textContent = fix.apply ? 'Apply' : 'Copy';
    button.addEventListener('click', function () {
      if (fix.apply) applyFix(fix.apply, fix.value);
      else copyText(fix.value, button);
    });
    line.appendChild(label);
    line.appendChild(value);
    line.appendChild(button);
    return line;
  }

  function renderChecks(panel, results) {
    var list = box.querySelector('.rankrush-checks[data-panel="' + panel + '"]');
    list.textContent = '';
    results.slice().sort(function (a, b) { return ORDER[a.status] - ORDER[b.status]; }).forEach(function (r) {
      var li = document.createElement('li');
      li.setAttribute('data-status', r.status);
      var dot = document.createElement('span');
      dot.className = 'rankrush-dot';
      dot.setAttribute('data-status', r.status);
      li.appendChild(dot);
      var body = document.createElement('span');
      body.className = 'rankrush-check-body';
      body.appendChild(document.createTextNode(r.text));
      if (r.fix) body.appendChild(fixLine(r.fix));
      li.appendChild(body);
      list.appendChild(li);
    });
  }

  // The slug WordPress itself holds (its URL panel / permalink editor). When it changes, the box's Slug
  // field follows, unless the owner is typing in it: the checks read that field.
  var lastEditorSlug = '';

  function render() {
    var state = editorState();
    if (state.slug && state.slug !== lastEditorSlug) {
      if (document.activeElement !== fields.slug) fields.slug.value = state.slug;
      lastEditorSlug = state.slug;
    }
    renderSerp(state);
    renderMeter('rankrush-title', effectiveTitle(state).length, Checks.limits.TITLE_MIN, Checks.limits.TITLE_MAX);
    renderMeter('rankrush-description', effectiveDescription().length, Checks.limits.DESC_MIN, Checks.limits.DESC_MAX);

    var result = Checks.analyze({
      keyword: fields.keyword.value,
      title: effectiveTitle(state),
      description: effectiveDescription(),
      slug: fields.slug.value || state.slug,
      contentHtml: state.content,
      siteHost: config.siteHost,
      brand: config.siteName,
      separator: config.separator,
      seoPlugin: config.seoPlugin,
      builder: config.builder,
      // 'archive' on a term screen, 'shop' on the WooCommerce shop page (assets/checks.js).
      mode: config.mode,
      modifiedDaysAgo: config.modifiedDaysAgo,
    });
    renderChecks('seo', result.seo);
    renderChecks('geo', result.geo);
    box.querySelector('.rankrush-dot[data-score="seo"]').setAttribute('data-status', result.seoScore);
    box.querySelector('.rankrush-dot[data-score="geo"]').setAttribute('data-status', result.geoScore);
  }

  var timer = null;
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(render, 400);
  }

  // ---- wiring --------------------------------------------------------------

  Object.keys(fields).forEach(function (name) {
    fields[name].addEventListener('input', function () {
      if (blockEditor) {
        var edit = data.dispatch('core/editor');
        if (name === 'slug') {
          edit.editPost({ slug: fields.slug.value });
        } else {
          var meta = {};
          meta[metaKeys[name]] = fields[name].value;
          edit.editPost({ meta: meta });
        }
      }
      schedule();
    });
  });

  // The slug field turns whatever was typed into a real slug on leaving it.
  // (Not the term form's own Slug field: WordPress cleans that one itself on save.)
  if (!termScreen) fields.slug.addEventListener('change', function () {
    fields.slug.value = Checks.slugify(fields.slug.value);
    if (blockEditor) data.dispatch('core/editor').editPost({ slug: fields.slug.value });
    schedule();
  });

  box.querySelectorAll('.rankrush-tab').forEach(function (tab) {
    tab.addEventListener('click', function () {
      var name = tab.getAttribute('data-tab');
      box.querySelectorAll('.rankrush-tab').forEach(function (t) {
        var active = t === tab;
        t.classList.toggle('is-active', active);
        t.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      box.querySelectorAll('.rankrush-checks').forEach(function (panel) {
        panel.hidden = panel.getAttribute('data-panel') !== name;
      });
    });
  });

  if (blockEditor) {
    // Re-run when the content, title or slug changes, and pick up a slug
    // edited in the editor's own URL panel.
    var last = '';
    var lastBlocks = null;
    data.subscribe(function () {
      var editor = data.select('core/editor');
      var slug = editor.getEditedPostAttribute('slug') || '';
      // getBlocks() returns a new array on every content edit, so a reference
      // check is enough; serializing the content on every store change is not cheap.
      var blocks = data.select('core/block-editor').getBlocks();
      var key = editor.getEditedPostAttribute('title') + '\u0000' + slug;
      if (key === last && blocks === lastBlocks) return;
      last = key;
      lastBlocks = blocks;
      if (document.activeElement !== fields.slug && slug && slug !== fields.slug.value) {
        fields.slug.value = slug;
      }
      schedule();
    });
  } else {
    // Classic editor: TinyMCE and the Text tab don't share one change event, so poll.
    var snapshot = '';
    setInterval(function () {
      var state = editorState();
      var key = state.title + '\u0000' + state.slug + '\u0000' + state.content.length + '\u0000' + state.content.slice(-200);
      if (key !== snapshot) {
        snapshot = key;
        render();
      }
    }, 1500);
  }

  // ---- RankRush revision copies (includes/revisions/revision.php) --------------------

  var notices = blockEditor && data.dispatch('core/notices');
  if (config.revisionOf && blockEditor) {
    notices.createWarningNotice(
      'This is a RankRush revision of "' + config.revisionOf.title + '". Publish puts it over that page (same address); this copy then goes to the trash.',
      { id: 'rankrush-revision', isDismissible: false, actions: [{ label: 'Open the original', url: config.revisionOf.editLink }] }
    );
    // After a successful Publish the server has put this copy over the original and trashed it (the save
    // response still says "publish": WordPress reads the post before that hook runs). Continue on the original.
    var wasSaving = false;
    data.subscribe(function () {
      var editor = data.select('core/editor');
      var saving = editor.isSavingPost() && !editor.isAutosavingPost();
      var status = editor.getCurrentPostAttribute('status');
      if (wasSaving && !saving && editor.didPostSaveRequestSucceed() && (status === 'publish' || status === 'trash' || status === 'future')) {
        window.location.href = config.revisionOf.editLink + '&rankrush_published=1';
      }
      wasSaving = saving;
    });
  }
  if (blockEditor && /[?&]rankrush_published=1\b/.test(window.location.search)) {
    notices.createSuccessNotice('RankRush revision published over this page. RankRush is tracking whether it lands.', { id: 'rankrush-published' });
  }

  // ---- Redirect the competing pages here (includes/redirects/redirects.php) ----------

  function redirectsCall(method, body) {
    var url = config.redirects.url + (method === 'DELETE' ? '?target=' + encodeURIComponent(config.postId) : '');
    return fetch(url, { // structure-ok: the site's own REST API, as the logged-in editor, with a nonce.
      method: method,
      credentials: 'same-origin',
      headers: { 'X-WP-Nonce': config.redirects.nonce, 'Content-Type': 'application/json' },
      body: body ? JSON.stringify(body) : undefined,
    }).then(function (res) {
      return res.json().then(function (json) {
        if (!res.ok) throw new Error(json && json.message ? json.message : 'WordPress refused the redirects.');
        return json;
      });
    });
  }

  box.querySelectorAll('.rankrush-redirect-actions').forEach(function (bar) {
    var urls = JSON.parse(bar.getAttribute('data-urls') || '[]');
    var add = bar.querySelector('.rankrush-redirect');
    var undo = bar.querySelector('.rankrush-unredirect');
    var status = bar.querySelector('.rankrush-redirect-status');
    var list = bar.previousElementSibling;
    var mark = function (keys, on) {
      list.querySelectorAll('li[data-redirect-key]').forEach(function (li) {
        if (keys === null || keys.indexOf(li.getAttribute('data-redirect-key')) !== -1) {
          li.querySelector('.rankrush-redirected').hidden = !on;
        }
      });
    };
    var keyOf = function (u) {
      try {
        return decodeURIComponent(new URL(u).pathname).replace(/^\/+|\/+$/g, '').toLowerCase();
      } catch (e) {
        return '';
      }
    };

    add.addEventListener('click', function () {
      var ok = window.confirm(
        'Redirect ' + urls.length + ' competing page' + (urls.length === 1 ? '' : 's') + ' here?\n\n' +
        'Each one is set back to draft (its content stays) and its address sends visitors and search engines to this page (301). You can undo it.'
      );
      if (!ok) return;
      add.disabled = true;
      status.textContent = 'Redirecting…';
      redirectsCall('POST', { target: config.postId, sources: urls }).then(function (res) {
        mark((res.redirected || []).map(function (r) { return keyOf(r.url); }), true);
        var skipped = (res.skipped || []).length;
        status.textContent = (res.redirected || []).length + ' redirected' + (skipped ? ', ' + skipped + ' skipped (not a page of this site)' : '') + '.';
        add.hidden = true;
        undo.hidden = false;
      }).catch(function (e) {
        status.textContent = e.message;
      }).then(function () {
        add.disabled = false;
      });
    });

    undo.addEventListener('click', function () {
      if (!window.confirm('Undo every redirect to this page? The competing pages are published again.')) return;
      undo.disabled = true;
      redirectsCall('DELETE').then(function () {
        mark(null, false);
        status.textContent = 'Redirects removed; the pages are published again.';
        undo.hidden = true;
        add.hidden = false;
      }).catch(function (e) {
        status.textContent = e.message;
      }).then(function () {
        undo.disabled = false;
      });
    });
  });

  render();
})();
