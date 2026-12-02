/* =====================================================================
   Joust client portal — assets.js  (Assets phase; extends window.App)

   App.viewer  — full-screen media viewer (partials/components/media-viewer.php)
     .open(items, index, {mode:'review'|'browse', onClose})
     .close() .next() .prev() .goTo(i) .current()
     .approve() .deny(note) .decide(status, comment)
     items[] = {id, kind:'library'|'tire', status, src, type:'image'|'video',
                mime, label, download, endpoint, manage, tile?}
     Events on the viewer root (bubble): 'viewer:decision' {item, status, prev,
       optimistic|ok|rolledBack, error}, 'viewer:navigate' {item, index},
       'viewer:replaced' {item, src}, 'viewer:close'.
     Swipe / ← → to navigate, pinch or double-tap to zoom, Esc to close.
     Comments panel ("Comments (N)" under the actions, both seats, any status):
       .openComments() .closeComments() .toggleComments() .loadThread(item)
       .postComment(text) — thread fetched lazily (assets.php?partial=comments
       &kind=&id= → {count, html}) when the panel opens or the image changes;
       posting is optimistic (bubble + count, rollback + toast on failure) and
       goes to the item's endpoint as action=comment {id, comment}. Enter sends
       on desktop, the button on touch. Event 'viewer:comments' {item, count,
       optimistic|ok|rolledBack} keeps the tile bubble in sync.
     After Approve or Deny the viewer auto-advances to the next pending item
     (review mode) or the next remaining item (browse mode); at the end it
     shows "All caught up" and closes on tap. Deny requires a note >= 3 chars,
     sent in ONE request (status=denied + comment) to the item's endpoint.

   Redo queue + Move to tire (admin; redo-lib.php / library-move.php):
     viewer ⋯ "Mark for redo…" / "Remove from redo" and the select bar's "Mark for redo" → the action sheet
     (#asActionSheet, above the viewer) with an optional "what to fix" note → redo.php action=mark / unmark;
     queued tiles carry data-redo + a "Redo" pill (the client's read "Being reworked", never the note).
     Replace on a queued image (tire or library) takes it off the queue and back to To Review (reply redo_cleared).
     Library: viewer ⋯ "Move to tire…" and the select bar → the sheet (tire, series or "New series…") →
     library-move.php; the tiles leave and a toast links to the series.

   App.assets  — the Assets page: grid → viewer, optimistic tile updates with
     rollback, denied tiles leave on the spot (scale .9 + fade, FLIP reflow
     with a spring; reduced motion → crossfade), live filter/badge counts,
     multi-select batch Approve (sequential queue with progress), deep links
     (?asset=&kind= / ?image= or #lib-<id> / #image-<id>).
     Paging: "Load more" fetches assets.php?…&partial=1&offset=N (tile markup
     only) and appends; an open viewer gets the new items too (viewer.append)
     and asks for the next page itself when it nears the end of the list.
     Series (tire-series-lib.php): switcher pending badges follow decisions,
     admin "…" menu → Rename / Delete sheets posting series_rename /
     series_delete to tire-status.php; "Approve all remaining" is a plain
     App.actions button (approve_series [+ type] + reload).
     Photos · Videos (AssetsPage.series.type): the grid holds ONE media type;
     the control's counts follow decisions; video tiles are never probed
     (data-video-noprobe) and the viewer unloads a video the moment you leave
     it, so one <video> at most streams from the server.

     Previews: tiles carry data-src = the lg preview (what the viewer shows),
     data-original = the file (Download, the viewer's "View original" row) and
     data-thumb = the sm preview; Replace swaps to the reply's large / thumb.
     Reference strip (open tire, [data-ref-strip]): tap a tile → the viewer over
     the strip's own tiles (opts.source 'strip': no grid paging / counts).

   Loads with `defer` before app.js, so nothing here touches App.* until
   'app:ready' (or immediately if App has already initialised).
   ===================================================================== */
(function (window, document) {
  'use strict';

  var App = window.App = window.App || {};

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function reduced() {
    if (App.reducedMotion) return App.reducedMotion();
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }
  function toast(msg, opts) { if (App.toast) App.toast(msg, opts); }
  function emit(el, name, detail) { el.dispatchEvent(new CustomEvent(name, { bubbles: true, detail: detail || {} })); }
  function clamp(v, lo, hi) { return Math.min(hi, Math.max(lo, v)); }
  function afterMs(ms, fn) { return setTimeout(fn, reduced() ? Math.min(ms, 160) : ms); }
  function escapeHtml(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function finePointer() { return !!(window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches); }
  /** Cache-bust a URL that may already carry a query (preview URLs can). */
  function bust(url) { return url ? url + (url.indexOf('?') < 0 ? '?' : '&') + 't=' + Date.now() : url; }
  /** Point an <img> at one URL: drop srcset/sizes first, or the browser keeps picking from the old candidates. */
  function swapImg(img, url) { if (!img || !url) return; img.removeAttribute('srcset'); img.removeAttribute('sizes'); img.src = url; }

  /* ================================================================ */
  /* Viewer                                                            */
  /* ================================================================ */
  var viewer = App.viewer = {
    root: null, refs: {}, items: [], index: -1, opts: {},
    isOpen: false, _closing: false, _slide: null, _lastFocus: null,
    _zoom: { scale: 1, tx: 0, ty: 0 },
    _commentsOpen: false, _threads: {}, _threadReq: 0, _posting: false,

    init: function (root) {
      root = root || $('[data-viewer]');
      if (!root || root._viewerInit) return this;
      root._viewerInit = true;
      this.root = root;
      root.tabIndex = -1;
      var r = this.refs = {
        stage: $('[data-viewer-stage]', root), track: $('[data-viewer-track]', root),
        title: $('[data-viewer-title]', root), count: $('[data-viewer-count]', root), status: $('[data-viewer-status]', root),
        prev: $('[data-viewer-prev]', root), next: $('[data-viewer-next]', root),
        done: $('[data-viewer-done]', root), bar: $('[data-viewer-bar]', root), actions: $('[data-viewer-actions]', root),
        deny: $('[data-viewer-deny]', root), denyLabel: $('[data-viewer-deny-label]', root),
        approve: $('[data-viewer-approve]', root), approveLabel: $('[data-viewer-approve-label]', root),
        more: $('[data-viewer-more]', root), menu: $('[data-viewer-menu]', root),
        note: $('[data-viewer-note]', root), noteInput: $('[data-viewer-note-input]', root),
        noteHint: $('[data-viewer-note-hint]', root), noteSend: $('[data-viewer-note-send]', root), noteCancel: $('[data-viewer-note-cancel]', root),
        download: $('[data-viewer-download]', root), downloadLink: $('[data-viewer-download-link]', root), original: $('[data-viewer-original]', root),
        replace: $('[data-viewer-replace]', root), replaceInput: $('[data-viewer-replace-input]', root), manage: $('[data-viewer-manage]', root),
        setRef: $('[data-viewer-set-reference]', root), unsetRef: $('[data-viewer-unset-reference]', root), del: $('[data-viewer-delete]', root), useInPost: $('[data-viewer-use-in-post]', root),
        redoPill: $('[data-viewer-redo-pill]', root), redo: $('[data-viewer-redo]', root), unredo: $('[data-viewer-unredo]', root), move: $('[data-viewer-move]', root),
        trash: $('[data-viewer-trash]', root),
        sentback: $('[data-viewer-sentback]', root), confirm: $('[data-viewer-confirm]', root),   // client seat only (media-viewer.php)
        confirmOk: $('[data-viewer-confirm-ok]', root), confirmCancel: $('[data-viewer-confirm-cancel]', root),
        comments: $('[data-viewer-comments]', root), commentsToggle: $('[data-viewer-comments-toggle]', root),
        commentsCount: $('[data-viewer-comments-count]', root), commentsPanel: $('[data-viewer-comments-panel]', root),
        thread: $('[data-viewer-thread]', root), commentForm: $('[data-viewer-comment-form]', root),
        commentInput: $('[data-viewer-comment-input]', root), commentSend: $('[data-viewer-comment-send]', root)
      };
      var self = this;

      // Comments panel: toggle, composer (Enter sends on desktop, the button on touch), autosize
      if (r.comments && r.commentsToggle && r.commentForm) {
        r.commentsToggle.addEventListener('click', function () { self.toggleComments(); });
        r.commentForm.addEventListener('submit', function (e) { e.preventDefault(); self.postComment(r.commentInput.value); });
        r.commentInput.addEventListener('input', function () { self._autosize(); r.commentSend.disabled = !r.commentInput.value.trim() || self._posting; });
        r.commentInput.addEventListener('keydown', function (e) {
          if (e.key !== 'Enter' || e.shiftKey || e.isComposing || !finePointer()) return;
          e.preventDefault();
          if (r.commentInput.value.trim()) self.postComment(r.commentInput.value);
        });
      }

      $('[data-viewer-close]', root).addEventListener('click', function () { self.close(); });
      if (r.prev) r.prev.addEventListener('click', function () { self.prev(); });
      if (r.next) r.next.addEventListener('click', function () { self.next(); });
      // The client's own sent-back image: Approve instead asks first; the other button adds a comment (sentback-lib.php)
      r.approve.addEventListener('click', function () { if (self.isSentBack()) self.showConfirm(); else self.approve(); });
      r.deny.addEventListener('click', function () { if (self.isSentBack()) self.commentInstead(); else self.showNote(); });
      if (r.confirm) {
        r.confirmOk.addEventListener('click', function () { self.hideConfirm(); self.approve(); });
        r.confirmCancel.addEventListener('click', function () { self.hideConfirm(); try { r.approve.focus({ preventScroll: true }); } catch (e) {} });
      }
      r.more.addEventListener('click', function (e) { e.stopPropagation(); self.toggleMenu(); });
      r.done.addEventListener('click', function () { self.close(); });

      // Deny note: required, >= 3 characters (the server enforces the same rule)
      r.noteInput.addEventListener('input', function () { self._validateNote(); });
      r.noteCancel.addEventListener('click', function () { self.hideNote(); });
      r.note.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = r.noteInput.value.trim();
        if (text.length < 3) { self._validateNote(true); r.noteInput.focus(); return; }
        self.deny(text);
      });

      // More menu
      $$('[data-viewer-download]', root).forEach(function (b) { b.addEventListener('click', function () { self.closeMenu(); self.download(); }); });
      if (r.downloadLink) r.downloadLink.addEventListener('click', function () { self.closeMenu(); });   // videos: a plain <a download> — the browser streams the file
      if (r.original) r.original.addEventListener('click', function () { self.closeMenu(); });           // images: the untouched file in a new tab (the slide shows the lg preview)
      if (r.replace && r.replaceInput) {
        r.replace.addEventListener('click', function () { self.closeMenu(); r.replaceInput.value = ''; r.replaceInput.click(); });
        r.replaceInput.addEventListener('change', function () { if (r.replaceInput.files && r.replaceInput.files[0]) self.replace(r.replaceInput.files[0]); });
      }
      if (r.manage) r.manage.addEventListener('click', function () { self.closeMenu(); });
      if (r.setRef) r.setRef.addEventListener('click', function () { self.closeMenu(); self.setReference(); });
      if (r.unsetRef) r.unsetRef.addEventListener('click', function () { var it = self.current(); self.closeMenu(); if (it) assets.unrefSheet(it); });
      if (r.del) r.del.addEventListener('click', function () { self.closeMenu(); self.deleteImage(); });
      // admin: the Redo queue and Library → tire (the sheet opens above the viewer)
      if (r.redo) r.redo.addEventListener('click', function () { var it = self.current(); self.closeMenu(); if (it) assets.redoSheet([it]); });
      if (r.unredo) r.unredo.addEventListener('click', function () { var it = self.current(); self.closeMenu(); if (it) assets.unredo([it]); });
      if (r.move) r.move.addEventListener('click', function () { var it = self.current(); self.closeMenu(); if (it) assets.moveSheet([it]); });
      // admin: Joust's Trash (trash.php) — kept, out of every list; the sheet asks for an optional reason
      if (r.trash) r.trash.addEventListener('click', function () { var it = self.current(); self.closeMenu(); if (it) assets.trashSheet([it]); });
      // admin: "Use in post" (approved items) → the New post pop-up (newpost.js) with this image as slide 1
      if (r.useInPost) r.useInPost.addEventListener('click', function () {
        var it = self.current(); self.closeMenu();
        if (!it || !App.newPost) return;
        var ref = it.kind + ':' + it.id;
        self.close();
        setTimeout(function () { App.newPost.open({ preselect: [ref] }); }, 60);
      });
      document.addEventListener('click', function (e) { if (self.isOpen && !r.menu.hidden && !e.target.closest('[data-viewer-menu]')) self.closeMenu(); });
      // A comment edited / deleted in the open thread (App.comments): the cached thread is stale; a delete drops the count.
      document.addEventListener('comment:changed', function (e) {
        var d = e.detail || {}, item = self.current();
        if (!item || !d.el || !root.contains(d.el)) return;
        delete self._threads[self._commentKey(item)];
        if (d.deleted) { self._setCommentCount(item, (item.comments || 0) - 1); emit(root, 'viewer:comments', { item: item, count: item.comments, ok: true }); }
      });

      this._bindGestures();
      this._onKey = this._onKey.bind(this);
      return this;
    },

    /* ---------------- open / close ---------------- */
    open: function (items, index, opts) {
      this.init();
      if (!this.root || !items || !items.length) return null;
      this.items = items.slice();
      this.opts = opts || {};
      this.isOpen = true; this._closing = false;
      this._lastFocus = document.activeElement;
      if (App.lockScroll) App.lockScroll();
      var root = this.root;
      root.hidden = false;
      root.setAttribute('aria-hidden', 'false');
      this.hideDone(); this.hideNote(); this.hideConfirm(); this.closeMenu(); this.hideFallback();
      this.closeComments(); this._threads = {};   // panel starts folded; threads are fetched fresh per open
      this.refs.bar.hidden = false;
      this.goTo(clamp(index || 0, 0, this.items.length - 1));
      requestAnimationFrame(function () { requestAnimationFrame(function () { root.classList.add('is-visible'); }); });
      document.addEventListener('keydown', this._onKey);
      try { root.focus({ preventScroll: true }); } catch (e) { root.focus(); }
      return root;
    },

    close: function () {
      if (!this.isOpen || this._closing) return;
      this._closing = true;
      var self = this, root = this.root;
      this._pauseVideo();
      root.classList.remove('is-visible');
      afterMs(230, function () {
        root.hidden = true;
        root.setAttribute('aria-hidden', 'true');
        self.refs.track.innerHTML = '';
        self._slide = null;
        self.isOpen = false; self._closing = false;
        document.removeEventListener('keydown', self._onKey);
        if (App.unlockScroll) App.unlockScroll();
        var back = self._lastFocus; self._lastFocus = null;
        if (back && back.focus && document.contains(back)) { try { back.focus({ preventScroll: true }); } catch (e) {} }
        emit(root, 'viewer:close', {});
        if (self.opts.onClose) self.opts.onClose();
      });
    },

    current: function () { return this.items[this.index] || null; },
    hasNext: function () { return this.index < this.items.length - 1; },
    hasPrev: function () { return this.index > 0; },
    next: function () { if (this.hasNext()) this.goTo(this.index + 1, 1); },
    prev: function () { if (this.hasPrev()) this.goTo(this.index - 1, -1); },

    /* ---------------- rendering ---------------- */
    goTo: function (i, dir) {
      if (i < 0 || i >= this.items.length) return;
      var item = this.items[i], r = this.refs, self = this;
      this.hideNote(); this.hideConfirm(); this.closeMenu(); this.hideFallback(); this.hideDone();
      r.bar.hidden = false;
      var old = this._slide;
      this._pauseVideo();
      var slide = this._buildSlide(item);
      this._slide = slide; this.index = i;
      this._resetZoom(false);

      if (old && dir) slide.classList.add(dir > 0 ? 'ui-viewer-slide--enter-next' : 'ui-viewer-slide--enter-prev');
      r.track.appendChild(slide);
      if (old) {
        void slide.offsetWidth;   // commit the start position, then animate in
        slide.classList.remove('ui-viewer-slide--enter-next', 'ui-viewer-slide--enter-prev');
        old.classList.remove('is-dragging');
        old.classList.add(dir < 0 ? 'ui-viewer-slide--leave-prev' : 'ui-viewer-slide--leave-next');
        afterMs(380, function () { if (old.parentNode) old.parentNode.removeChild(old); });
      }
      this.updateChrome();
      if (this._commentsOpen) this.loadThread(item);   // lazy: only an open panel fetches the thread
      this._preload(i + 1); this._preload(i - 1);
      emit(this.root, 'viewer:navigate', { item: item, index: i });
    },

    _buildSlide: function (item) {
      var slide = document.createElement('div');
      slide.className = 'ui-viewer-slide';
      var media, self = this;
      if (item.type === 'video') {
        // spec §6 via App.video.build(): autoplay muted + tap-to-unmute pill, and the
        // "Open video / Download" card inside the slide when the browser can't decode it.
        var box = App.video
          ? App.video.build(item.src, { mime: item.mime, poster: item.poster || App.video.getPoster(item.src), autoplay: true, unmute: true,
                                        cls: 'ui-viewer-video', download: item.download, label: item.label, twin: item.twin || '' })
          : null;
        if (box) {
          media = $('video', box);
          media.classList.add('ui-viewer-media');
          media.addEventListener('loadedmetadata', function () { item.duration = media.duration; });
          box.addEventListener('video:fallback', function () { self.showFallback(item); });
          slide.appendChild(box);
          slide._media = media;
          return slide;
        }
        media = document.createElement('video');
        media.className = 'ui-viewer-media';
        media.setAttribute('playsinline', ''); media.muted = true; media.controls = true; media.preload = 'metadata';
        var source = document.createElement('source');
        source.src = item.src; if (item.mime) source.type = item.mime;
        media.appendChild(source);
      } else {
        var spinner = document.createElement('div');
        spinner.className = 'ui-viewer-loading';
        slide.appendChild(spinner);
        media = document.createElement('img');
        media.className = 'ui-viewer-media';
        media.alt = item.label || ''; media.draggable = false; media.decoding = 'async';
        var clear = function () { if (spinner.parentNode) spinner.parentNode.removeChild(spinner); };
        media.addEventListener('load', clear); media.addEventListener('error', clear);
        media.src = item.src;
        if (media.complete && media.naturalWidth) clear();
      }
      slide.appendChild(media);
      slide._media = media;
      return slide;
    },

    _preload: function (i) {
      var it = this.items[i];
      if (!it || it.type !== 'image' || it._preloaded) return;
      it._preloaded = true;
      var im = new Image(); im.decoding = 'async'; im.src = it.src;
    },

    /** Pause AND unload the current slide's video (src dropped, load() → the browser closes its connection):
     *  at most one <video> holds a stream at any time — the one on screen. */
    _pauseVideo: function () {
      var m = this._slide && this._slide._media;
      if (m && m.tagName === 'VIDEO') {
        try { m.pause(); } catch (e) {}
        if (!this._slide._released) {
          this._slide._released = true;
          try {
            m.removeAttribute('src');
            $$('source', m).forEach(function (s) { s.removeAttribute('src'); m.removeChild(s); });
            m.load();
          } catch (e2) {}
        }
      }
    },

    /** Append items (e.g. the next page of a series) without touching the current slide. */
    append: function (items) {
      if (!this.isOpen || !items || !items.length) return;
      this.items = this.items.concat(items);
      this.updateChrome();
      this._preload(this.index + 1);
    },

    updateChrome: function () {
      var item = this.current(), r = this.refs;
      if (!item) return;
      r.title.textContent = item.label || '';
      // "<tire> · <series> · n of N" when the page gave us a context, else "n of N"
      var ctx = this.opts.context ? this.opts.context + ' · ' : '';
      r.count.textContent = ctx + (this.index + 1) + ' of ' + (this.opts.total > this.items.length ? this.opts.total : this.items.length);
      if (App.status) App.status.applyPill(r.status, item.status, false);
      var approved = item.status === 'approved', denied = item.status === 'denied';
      var sb = denied && App.role !== 'admin';   // the client's Sent back: Add a comment · Approve instead
      r.approve.classList.toggle('is-done', approved);
      r.approveLabel.textContent = approved ? 'Approved' : (sb ? 'Approve instead' : 'Approve');
      r.approve.setAttribute('aria-pressed', approved ? 'true' : 'false');
      r.deny.classList.toggle('is-done', denied && !sb);
      r.deny.classList.toggle('is-comment', sb);   // a gray "Add a comment" (components.css), not the red Needs changes
      r.denyLabel.textContent = sb ? 'Add a comment' : 'Needs changes';   // the button and the state read the same (is-done fills it)
      r.deny.setAttribute('aria-pressed', denied && !sb ? 'true' : 'false');
      if (r.sentback) {
        r.sentback.hidden = !sb;
        if (sb) r.sentback.textContent = (App.status && App.status.sentBack ? App.status.sentBack : 'Sent back') + ' · '
          + (item.redo ? (assets.cfg.redo && assets.cfg.redo.label ? assets.cfg.redo.label : 'Being reworked') : 'Joust is reworking this');
      }
      if (r.prev) r.prev.disabled = !this.hasPrev();
      if (r.next) r.next.disabled = !this.hasNext();
      $$('[data-tire-only]', r.menu).forEach(function (el) { el.hidden = item.kind !== 'tire'; });
      if (r.replace) r.replace.hidden = item.kind !== 'tire' && item.kind !== 'library';
      // Redo queue: the pill (admin "Redo"; the client "Being reworked", not on a Needs changes image — it says so) + the admin rows
      if (r.redoPill) r.redoPill.hidden = !item.redo || (App.role !== 'admin' && item.status === 'denied');
      var redoOn = !!(assets.cfg.redo && assets.cfg.redo.on && assets.cfg.endpoints && assets.cfg.endpoints.redo);
      if (r.redo) r.redo.hidden = !redoOn || !!item.redo;
      if (r.unredo) r.unredo.hidden = !redoOn || !item.redo;
      if (r.move) r.move.hidden = !(item.kind === 'library' && assets.cfg.move && assets.cfg.move.on && !item.strip);
      if (r.trash) r.trash.hidden = !(assets.cfg.endpoints && assets.cfg.endpoints.trash) || (item.kind !== 'tire' && item.kind !== 'library');
      if (r.useInPost) r.useInPost.hidden = !(item.status === 'approved' && (item.kind === 'tire' || item.kind === 'library') && App.newPost);
      // Download: images go through the blob save (download()), videos through a direct <a download> link
      if (r.downloadLink) {
        var isVideo = item.type === 'video';
        r.downloadLink.hidden = !isVideo;
        if (isVideo) { r.downloadLink.href = item.src; r.downloadLink.setAttribute('download', item.download || 'video'); }
        if (r.download) r.download.hidden = isVideo;
      }
      if (r.original) {
        var orig = item.original || item.src;
        r.original.hidden = item.type === 'video' || !orig;
        if (!r.original.hidden) r.original.href = orig;
      }
      if (r.manage) { r.manage.href = item.manage || '#'; if (!item.manage) r.manage.hidden = true; }
      if (r.setRef && item.kind === 'tire') r.setRef.hidden = item.type === 'video' || item.isReference === true;   // the reference header is an <img>
      // "Not a reference image…": a reference image of a tire that has series (it goes back into one of them)
      if (r.unsetRef) {
        var sl = assets.cfg.series && assets.cfg.series.list;
        r.unsetRef.hidden = !(App.role === 'admin' && item.kind === 'tire' && (item.inRef || item.isReference) && sl && sl.length && item.endpoint);
      }
      this._setCommentCount(item, item.comments);
    },

    /* ---------------- comments panel (both seats, every status) ---------------- */
    _commentKey: function (item) { return item.kind + ':' + item.id; },
    _commentsUrl: function (item) {
      var base = this.opts.commentsEndpoint || this.root.getAttribute('data-comments-endpoint') || '';
      if (!base) return '';
      return base + (base.indexOf('?') >= 0 ? '&' : '?') + 'kind=' + encodeURIComponent(item.kind) + '&id=' + encodeURIComponent(item.id);
    },
    toggleComments: function () { if (this._commentsOpen) this.closeComments(); else this.openComments(); },
    openComments: function () {
      var r = this.refs;
      if (!r.comments || this._commentsOpen) return;
      this._commentsOpen = true;
      r.commentsPanel.hidden = false;
      r.commentsToggle.setAttribute('aria-expanded', 'true');
      this.root.classList.add('is-comments-open');
      this.closeMenu();
      this.loadThread(this.current());
      if (finePointer()) setTimeout(function () { try { r.commentInput.focus({ preventScroll: true }); } catch (e) {} }, 30);   // no keyboard pop on touch
    },
    closeComments: function () {
      var r = this.refs;
      if (!r.comments || !this._commentsOpen) return;
      this._commentsOpen = false;
      r.commentsPanel.hidden = true;
      r.commentsToggle.setAttribute('aria-expanded', 'false');
      this.root.classList.remove('is-comments-open');
      if (r.commentsPanel.contains(document.activeElement)) { try { r.commentsToggle.focus({ preventScroll: true }); } catch (e) {} }
    },
    /** "Comments (N)" on the toggle (+ the item's own count, which the grid tile mirrors). */
    _setCommentCount: function (item, n) {
      if (!item) return;
      n = Math.max(0, parseInt(n, 10) || 0);
      item.comments = n;
      var r = this.refs;
      if (r.commentsCount && this.current() === item) {
        r.commentsCount.textContent = String(n);
        r.commentsCount.hidden = n === 0;
        r.commentsToggle.setAttribute('aria-label', n === 1 ? 'Comments, 1 comment' : 'Comments, ' + n + ' comments');
      }
    },
    /** Fetch (or reuse) the thread of `item`: GET <comments endpoint>&kind=&id= → {ok, count, html}. Stale answers are dropped. */
    loadThread: function (item, force) {
      var r = this.refs, self = this;
      if (!item || !r.thread) return Promise.resolve(null);
      var key = this._commentKey(item), cached = this._threads[key];
      if (cached && !force) {
        r.thread.innerHTML = cached.html;
        this._setCommentCount(item, cached.count);
        this._scrollThread();
        return Promise.resolve(cached);
      }
      var url = this._commentsUrl(item);
      if (!url) return Promise.resolve(null);
      r.thread.innerHTML = '<p class="ui-viewer-thread-loading">Loading comments…</p>';
      var token = ++this._threadReq;
      return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (res) { return res.json().then(function (d) { return { ok: res.ok && !!d && d.ok === true, data: d }; }); })
        .catch(function () { return { ok: false, data: null }; })
        .then(function (res) {
          if (token !== self._threadReq || self.current() !== item || !self._commentsOpen) return null;   // navigated on / folded meanwhile
          if (!res.ok) { r.thread.innerHTML = '<p class="ui-viewer-thread-error">Could not load comments.</p>'; return null; }
          var entry = { html: String(res.data.html || ''), count: parseInt(res.data.count, 10) || 0 };
          self._threads[key] = entry;
          r.thread.innerHTML = entry.html;
          self._setCommentCount(item, entry.count);
          emit(self.root, 'viewer:comments', { item: item, count: entry.count });
          self._scrollThread();
          return entry;
        });
    },
    _scrollThread: function () { var t = this.refs.thread; if (t) t.scrollTop = t.scrollHeight; },
    _autosize: function () {
      var ta = this.refs.commentInput; if (!ta) return;
      ta.style.height = 'auto';
      ta.style.height = Math.min(120, ta.scrollHeight) + 'px';
    },
    /** Append one bubble to the visible thread (same markup as commentBubble() / posts.js). */
    _appendBubble: function (text, actor) {
      var r = this.refs, list = $('[data-thread]', r.thread);
      if (!list) {
        r.thread.innerHTML = '<div class="ui-thread pd-thread ui-viewer-thread-list" data-thread data-count="0"></div>';
        list = $('[data-thread]', r.thread);
      }
      var bw = App.bubbleWho ? App.bubbleWho(actor) : { side: 'mine', who: 'You' };   // drawn from the viewer's seat
      var side = bw.side, who = escapeHtml(bw.who);
      var msg  = document.createElement('div');
      msg.className = 'pd-msg pd-msg--' + side + ' ui-enter';
      msg.setAttribute('data-actor', actor);
      msg.innerHTML = '<div class="ui-bubble ui-bubble--' + side + '">' + escapeHtml(text).replace(/\n/g, '<br>') + '</div>'
                    + '<div class="ui-bubble-meta">' + (App.actorAvatar ? App.actorAvatar(actor) : '') + who + ' · just now</div>';
      var empty = $('[data-thread-empty]', list); if (empty) empty.hidden = true;
      list.appendChild(msg);
      list.setAttribute('data-count', String((parseInt(list.getAttribute('data-count'), 10) || 0) + 1));
      this._scrollThread();
      return msg;
    },
    _removeBubble: function (msg) {
      if (!msg || !msg.parentNode) return;
      var list = msg.parentNode;
      list.removeChild(msg);
      var n = Math.max(0, (parseInt(list.getAttribute('data-count'), 10) || 0) - 1);
      list.setAttribute('data-count', String(n));
      var empty = $('[data-thread-empty]', list); if (empty && n === 0) empty.hidden = false;
    },
    /** A deny note is a comment too: mirror it into the count / open thread (decide() calls this optimistically). */
    _noteToThread: function (item, text, undo) {
      if (!item) return;
      var prev = item.comments || 0;
      delete this._threads[this._commentKey(item)];
      if (undo) { this._setCommentCount(item, prev - 1); emit(this.root, 'viewer:comments', { item: item, count: item.comments, rolledBack: true }); return; }
      if (this._commentsOpen && this.current() === item) this._appendBubble(text, App.actor || 'client');
      this._setCommentCount(item, prev + 1);
      emit(this.root, 'viewer:comments', { item: item, count: item.comments, optimistic: true });
    },
    /** Optimistic: bubble + count now, POST action=comment, remove + restore the text + toast on failure. */
    postComment: function (text) {
      var item = this.current(), r = this.refs, self = this, root = this.root;
      text = (text || '').trim();
      if (!item || !text || !item.endpoint || this._posting || !r.commentForm) return Promise.resolve(null);
      if (text.length > 2000) { toast('Comments are limited to 2000 characters', { kind: 'error' }); return Promise.resolve(null); }
      this._posting = true;
      var actor = App.actor || 'client', prevCount = item.comments || 0, key = this._commentKey(item);
      var msg = this._appendBubble(text, actor);
      this._setCommentCount(item, prevCount + 1);
      emit(root, 'viewer:comments', { item: item, count: prevCount + 1, optimistic: true });
      r.commentInput.value = ''; this._autosize(); r.commentSend.disabled = true;
      delete this._threads[key];   // the next visit refetches (server timestamps)
      return App.post(item.endpoint, { action: 'comment', id: item.id, comment: text, actor: actor }).then(function (res) {
        self._posting = false;
        if (!res.ok) {
          self._removeBubble(msg);
          self._setCommentCount(item, prevCount);
          emit(root, 'viewer:comments', { item: item, count: prevCount, rolledBack: true, error: res.error });
          if (self.current() === item && !r.commentInput.value.trim()) { r.commentInput.value = text; self._autosize(); r.commentSend.disabled = false; }
          toast(res.error || 'Could not send', { kind: 'error' });
        } else {
          if (App.comments && res.data && res.data.comment_id) App.comments.adopt(msg, res.data.comment_id, text);   // editable in place
          emit(root, 'viewer:comments', { item: item, count: prevCount + 1, ok: true, text: text });
        }
        return res;
      });
    },

    /* ---------------- admin: set as reference / delete (tire images; the menu items exist only for admin) ---------------- */
    /** Drop the current item from the viewer (after a delete or a move out of this series) and move on or close. */
    removeCurrent: function (reason) {
      var item = this.current(), root = this.root;
      if (!item) return;
      var idx = this.index;
      this.items.splice(idx, 1);
      if (this.opts.total > 0) this.opts.total--;
      emit(root, 'viewer:removed', { item: item, reason: reason || 'deleted' });
      if (!this.items.length) { this.close(); return; }
      this.goTo(clamp(idx, 0, this.items.length - 1), idx < this.items.length ? 1 : -1);
    },

    /** tire-status.php action=set_reference: the image becomes the tire's reference (sort_order 0, no series). */
    setReference: function () {
      var item = this.current(), self = this;
      if (!item || item.kind !== 'tire' || item._busy || !item.endpoint) return;
      if (item.type === 'video') { toast('A video cannot be the reference image', { kind: 'error' }); return; }
      item._busy = true;
      App.post(item.endpoint, { action: 'set_reference', id: item.id, actor: App.actor }).then(function (res) {
        item._busy = false;
        if (!res.ok) { toast(res.error || 'Could not set the reference', { kind: 'error' }); return; }
        var ref = $('.as-reference-media img');
        if (ref) swapImg(ref, (res.data && res.data.thumb) || item.thumb || item.src);   // the 96 px header shows the sm preview
        assets.promoteRef(item, res.data || {});                                         // …and the Reference strip leads with it
        toast('Set as reference image', { kind: 'success' });
        var grid = $('#assetsGrid'), key = grid ? grid.dataset.series : '';
        if (!item.strip && key && key !== 'ref') self.removeCurrent('moved');   // it left this series for the Reference set
        else { item.isReference = true; self.updateChrome(); }
      });
    },

    /** tire-status.php action=delete_image: row + file + thumb are gone for good (confirm first). */
    deleteImage: function () {
      var item = this.current(), self = this;
      if (!item || item.kind !== 'tire' || item._busy || !item.endpoint) return;
      var name = item.label || 'this image';
      if (!window.confirm('Delete “' + name + '”? The file is removed from the server and its review history is lost.')) return;
      item._busy = true;
      App.post(item.endpoint, { action: 'delete_image', id: item.id, actor: App.actor }).then(function (res) {
        item._busy = false;
        if (!res.ok) { toast(res.error || 'Could not delete', { kind: 'error' }); return; }
        toast('Image deleted', { kind: 'success' });
        self.removeCurrent('deleted');
      });
    },

    /* ---------------- decisions ---------------- */
    approve: function () { return this.decide('approved'); },

    /* ---------------- the client's Sent back: Approve instead (asks first) · Add a comment ---------------- */
    isSentBack: function () { var it = this.current(); return !!it && it.status === 'denied' && App.role !== 'admin'; },
    showConfirm: function () {
      var r = this.refs;
      if (!r.confirm) { this.approve(); return; }
      this.closeMenu(); this.hideNote();
      r.actions.hidden = true;
      r.confirm.hidden = false;
      setTimeout(function () { try { r.confirmOk.focus({ preventScroll: true }); } catch (e) {} }, 30);
    },
    hideConfirm: function () {
      var r = this.refs;
      if (!r.confirm || r.confirm.hidden) return;
      r.confirm.hidden = true;
      r.actions.hidden = false;
    },
    commentInstead: function () {
      var r = this.refs;
      this.openComments();
      if (r.commentInput) setTimeout(function () { try { r.commentInput.focus({ preventScroll: true }); } catch (e) {} }, 40);
    },

    deny: function (note) {
      note = (note || '').trim();
      if (note.length < 3) { this.showNote(); this._validateNote(true); return Promise.resolve(null); }
      this.hideNote();
      return this.decide('denied', note);
    },

    /** Optimistic: flip the item now, POST, roll back + toast on any non-2xx / ok:false. */
    decide: function (status, comment) {
      var item = this.current(), self = this, root = this.root;
      if (!item || item._busy || !item.endpoint) return Promise.resolve(null);
      var prev = item.status;
      item.status = status; item._busy = true;
      this.updateChrome();
      emit(root, 'viewer:decision', { item: item, status: status, prev: prev, optimistic: true });

      var params = { id: item.id, status: status, actor: App.actor };
      if (comment) { params.comment = comment; this._noteToThread(item, comment); }   // the deny note is a comment in the thread too
      var p = App.post(item.endpoint, params).then(function (res) {
        item._busy = false;
        if (!res.ok) {
          item.status = prev;
          if (comment) self._noteToThread(item, comment, true);
          if (self.current() === item) self.updateChrome();
          toast(res.error || 'Something went wrong', { kind: 'error' });
          emit(root, 'viewer:decision', { item: item, status: prev, prev: status, rolledBack: true, error: res.error });
        } else {
          // Approve instead on a sent-back image: off Joust's Redo queue when the client's Needs changes had put it there
          if (res.data && res.data.redo_cleared) { item.redo = false; if (item.tile) item.tile.removeAttribute('data-redo'); }
          emit(root, 'viewer:decision', { item: item, status: status, prev: prev, ok: true, data: res.data });
        }
        return res;
      });

      var idx = this.index;
      afterMs(180, function () { if (self.isOpen && self.index === idx) self.advance(); });   // a beat so the state flip is seen
      return p;
    },

    /** Next pending item (review), else next remaining item (browse), else "All caught up". */
    advance: function () {
      var items = this.items, idx = this.index, mode = this.opts.mode || 'review', n = -1, i;
      var isTarget = mode === 'review'
        ? function (it) { return it.status === 'pending'; }
        : (mode === 'sentback'   // the client's Sent back list: the next one still sent back; none left → back to the list
          ? function (it) { return it.status === 'denied'; }
          : function (it) { return it.status !== 'denied'; });
      for (i = idx + 1; i < items.length; i++) if (isTarget(items[i])) { n = i; break; }
      if (n < 0 && (mode === 'review' || mode === 'sentback')) for (i = 0; i < idx; i++) if (isTarget(items[i])) { n = i; break; }
      if (n < 0 && mode === 'sentback') { this.close(); return; }
      if (n < 0) { this.showDone(); return; }
      this.goTo(n, n > idx ? 1 : -1);
    },

    showDone: function () {
      this._pauseVideo();
      this.hideNote(); this.closeMenu();
      this.refs.bar.hidden = true;
      this.refs.done.hidden = false;
      try { this.refs.done.focus({ preventScroll: true }); } catch (e) {}
    },
    hideDone: function () { this.refs.done.hidden = true; },

    /* ---------------- deny note ---------------- */
    showNote: function () {
      var r = this.refs;
      this.closeMenu();
      r.actions.hidden = true;
      r.note.hidden = false;
      r.noteInput.value = '';
      this._validateNote();
      setTimeout(function () { r.noteInput.focus(); }, 30);
    },
    hideNote: function () {
      var r = this.refs;
      if (r.note.hidden) return;
      r.note.hidden = true;
      r.actions.hidden = false;
    },
    _validateNote: function (showError) {
      var r = this.refs, len = r.noteInput.value.trim().length, ok = len >= 3;
      r.noteSend.disabled = !ok;
      r.noteInput.classList.toggle('is-invalid', !!showError && !ok);
      r.noteHint.textContent = ok
        ? 'Sent to Joust with your decision.'
        : (showError ? 'Please write at least 3 characters.' : 'A short note is required (at least 3 characters).');
    },

    /* ---------------- more menu ---------------- */
    toggleMenu: function () { if (this.refs.menu.hidden) this.openMenu(); else this.closeMenu(); },
    openMenu: function () {
      var r = this.refs;
      r.menu.hidden = false;
      r.more.setAttribute('aria-expanded', 'true');
      var first = $('[role="menuitem"]:not([hidden])', r.menu);
      if (first) { try { first.focus({ preventScroll: true }); } catch (e) {} }
    },
    closeMenu: function () {
      var r = this.refs;
      if (!r.menu || r.menu.hidden) return;
      r.menu.hidden = true;
      r.more.setAttribute('aria-expanded', 'false');
    },

    download: function () {
      var item = this.current();
      if (!item) return;
      var name = item.download || 'image', url0 = item.original || item.src;   // always the original file, never the preview on screen
      fetch(url0, { credentials: 'same-origin' })
        .then(function (res) { if (!res.ok) throw new Error('fetch'); return res.blob(); })
        .then(function (blob) {
          var url = URL.createObjectURL(blob), a = document.createElement('a');
          a.href = url; a.download = name; a.rel = 'noopener';
          document.body.appendChild(a); a.click(); document.body.removeChild(a);
          setTimeout(function () { URL.revokeObjectURL(url); }, 3000);
          toast('Saved to downloads', { kind: 'success' });
        })
        .catch(function () { window.open(url0, '_blank', 'noopener'); });
    },

    /** Admin only (the input exists only when the server rendered it). With chunk-upload.js the file goes to
     *  upload-chunk.php purpose=replace (one request when small, pieces when large — a multi-GB video works);
     *  otherwise the replace-image.php contract: image_id, image, type=tire. Same reply either way. */
    replace: function (file) {
      var item = this.current(), self = this, root = this.root;
      if (!item || (item.kind !== 'tire' && item.kind !== 'library') || !file) return;
      var endpoint = root.getAttribute('data-replace-endpoint') || (window.App && App.urls ? App.urls.abs('replace-image.php') : 'replace-image.php');
      var uploadEp = root.getAttribute('data-upload-endpoint') || '';
      var chunk = App.chunkUpload && App.chunkUpload.upload ? App.chunkUpload : null;
      var done = function (res) {
        if (!res.ok) throw new Error((res.data && res.data.error) || ('Replace failed (' + res.status + ')'));
        var o = item.original || item.src;
        var base = o.indexOf('/uploads/') > 0 ? o.slice(0, o.indexOf('/uploads/')) : '';
        var url = bust(res.data.src || (base + '/' + res.data.image_url));   // src: ready-to-use (series renders live under /media/tires/)
        var meta = /\.(mp4|webm|mov|m4v)(\?|$)/i.test(res.data.image_url);
        item.type = (res.data.media_type === 'video' || meta) ? 'video' : 'image';
        // Previews of the new file (reply thumb / large, preview-ui.php pvReplyFields); a video has only its one URL
        item.original = url;
        item.src = item.type === 'image' && res.data.large ? bust(res.data.large) : url;
        item.thumb = item.type === 'image' && res.data.thumb ? bust(res.data.thumb) : url;
        item._preloaded = false;
        if (res.data.filename) item.download = res.data.filename;   // a library image keeps its stem; the extension may change
        // A queued Redo image: off the queue and back to To Review for the client (redo-lib.php redoAfterReplace)
        var redone = !!res.data.redo_cleared, prev = item.status;
        if (redone) { item.redo = false; item.status = res.data.status || 'pending'; }
        if (self.current() === item) self.goTo(self.index);
        emit(root, 'viewer:replaced', { item: item, src: item.src, thumb: item.thumb, original: url });
        if (redone) emit(root, 'viewer:redo', { item: item, redo: false, status: item.status, prev: prev });
        toast(redone ? 'Replaced — back to To Review for the client' : (item.type === 'video' ? 'Video replaced' : 'Image replaced'), { kind: 'success' });
      };
      var fail = function (err) { toast((err && (err.error || err.message)) || 'Replace failed', { kind: 'error' }); };
      toast('Replacing…');
      if (chunk && uploadEp) {
        var lastPct = -1;
        chunk.upload({
          endpoint: uploadEp, file: file, previews: true,   // an image: the browser makes its sm / lg previews (no server decode)
          fields: { purpose: 'replace', replace_kind: item.kind, replace_id: item.id, client: (document.body && document.body.dataset.client) || '', actor: App.actor || 'admin' },
          onProgress: function (p) { if (p.converting) { if (p.pct !== lastPct && p.pct % 5 === 0) { lastPct = p.pct; toast(p.text); } return; } if (p.pct !== lastPct && (p.count > 1 || p.pct === 100)) { lastPct = p.pct; toast('Replacing… ' + p.text); } }
        }).promise.then(function (data) {
          if (data.previews && data.previews.ok) { data.thumb = data.previews.thumb || data.thumb; data.large = data.previews.large || data.large; }
          done({ ok: true, data: data, status: 200 });
        }).catch(fail);
        return;
      }
      var fd = new FormData();
      fd.append('image_id', item.id); fd.append('image', file); fd.append('type', item.kind); fd.append('actor', App.actor || 'admin');
      fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (res) { return res.text().then(function (t) { var d = null; try { d = JSON.parse(t); } catch (e) {} return { ok: res.ok && !!d && d.ok !== false, data: d, status: res.status }; }); })
        .then(done)
        .catch(fail);
    },

    /* ---------------- video fallback (§6) — the card lives inside the slide (App.video) ---------------- */
    showFallback: function (item) {
      if (item) item.fallback = true;
      emit(this.root, 'viewer:fallback', { item: item });
    },
    hideFallback: function () {},

    /* ---------------- keyboard ---------------- */
    _onKey: function (e) {
      if (!this.isOpen) return;
      var inField = e.target && (e.target.tagName === 'TEXTAREA' || e.target.tagName === 'INPUT');
      if (e.key === 'Escape') {
        e.preventDefault();
        if (!this.refs.menu.hidden) this.closeMenu();
        else if (!this.refs.note.hidden) this.hideNote();
        else if (this.refs.confirm && !this.refs.confirm.hidden) this.hideConfirm();
        else if (this._commentsOpen) this.closeComments();
        else this.close();
        return;
      }
      if (inField) return;   // typing in the composer / note: ←/→ stay in the text
      if (e.key === 'ArrowRight') { e.preventDefault(); this.next(); }
      else if (e.key === 'ArrowLeft') { e.preventDefault(); this.prev(); }
      else if (e.key === 'Tab') this._trapFocus(e);
    },
    _trapFocus: function (e) {
      var items = $$('a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])', this.root)
        .filter(function (el) { return !el.hidden && el.offsetParent !== null; });
      if (!items.length) { e.preventDefault(); return; }
      var first = items[0], last = items[items.length - 1];
      if (e.shiftKey && (document.activeElement === first || !this.root.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    },

    /* ---------------- gestures: swipe, pull-down, pinch, double-tap ---------------- */
    _resetZoom: function (animate) {
      var z = this._zoom; z.scale = 1; z.tx = 0; z.ty = 0;
      var m = this._slide && this._slide._media;
      if (m) { m.classList.toggle('is-zooming', animate === false); m.classList.remove('is-zoomed'); m.style.transform = ''; if (animate === false) requestAnimationFrame(function () { m.classList.remove('is-zooming'); }); }
    },
    _applyZoom: function (immediate) {
      var z = this._zoom, m = this._slide && this._slide._media;
      if (!m) return;
      m.classList.toggle('is-zooming', !!immediate);
      m.classList.toggle('is-zoomed', z.scale > 1);
      m.style.transform = z.scale > 1 ? 'translate(' + z.tx + 'px, ' + z.ty + 'px) scale(' + z.scale + ')' : '';
    },
    _clampPan: function () {
      var z = this._zoom, m = this._slide && this._slide._media;
      if (!m || z.scale <= 1) return;
      var stage = this.refs.stage.getBoundingClientRect(), rect = m.getBoundingClientRect();
      var baseW = rect.width / z.scale, baseH = rect.height / z.scale;
      var baseLeft = rect.left - z.tx - stage.left, baseTop = rect.top - z.ty - stage.top;
      var W = baseW * z.scale, H = baseH * z.scale;
      z.tx = W <= stage.width ? (stage.width - W) / 2 - baseLeft : clamp(z.tx, stage.width - W - baseLeft, -baseLeft);
      z.ty = H <= stage.height ? (stage.height - H) / 2 - baseTop : clamp(z.ty, stage.height - H - baseTop, -baseTop);
    },
    _zoomAt: function (scale, cx, cy) {
      var z = this._zoom, m = this._slide && this._slide._media;
      if (!m) return;
      var rect = m.getBoundingClientRect();
      var baseLeft = rect.left - z.tx, baseTop = rect.top - z.ty;
      var px = (cx - rect.left) / z.scale, py = (cy - rect.top) / z.scale;   // point under the finger, in media units
      z.scale = clamp(scale, 1, 4);
      z.tx = cx - baseLeft - px * z.scale;
      z.ty = cy - baseTop - py * z.scale;
      if (z.scale === 1) { z.tx = 0; z.ty = 0; }
      this._clampPan();
      this._applyZoom(false);
    },

    _bindGestures: function () {
      var self = this, r = this.refs, stage = r.stage;
      var pointers = {}, count = 0, swipe = null, pinch = null, pan = null, lastTap = 0, tapPos = null;

      function keys() { return Object.keys(pointers); }
      function mid() { var k = keys(), a = pointers[k[0]], b = pointers[k[1]]; return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2, d: Math.hypot(a.x - b.x, a.y - b.y) }; }

      stage.addEventListener('pointerdown', function (e) {
        if (!self.isOpen) return;
        if (e.target.closest('button, a, video, [data-viewer-done], [data-video-fallback]')) return;
        if (!r.menu.hidden) self.closeMenu();
        pointers[e.pointerId] = { x: e.clientX, y: e.clientY }; count = keys().length;
        try { stage.setPointerCapture(e.pointerId); } catch (err) {}
        var media = self._slide && self._slide._media;
        if (count === 2) {
          swipe = null; pan = null;
          var m = mid();
          pinch = { d0: m.d, s0: self._zoom.scale, x: m.x, y: m.y };
          if (media) media.classList.add('is-zooming');
          if (self._slide) self._slide.classList.remove('is-dragging');
          if (self._slide) self._slide.style.transform = '';
        } else if (self._zoom.scale > 1) {
          pan = { x: e.clientX, y: e.clientY, tx: self._zoom.tx, ty: self._zoom.ty };
          if (media) media.classList.add('is-zooming');
        } else {
          swipe = { x0: e.clientX, y0: e.clientY, t0: Date.now(), dx: 0, dy: 0, axis: null };
        }
        tapPos = { x: e.clientX, y: e.clientY, t: Date.now() };
      });

      stage.addEventListener('pointermove', function (e) {
        if (!pointers[e.pointerId]) return;
        pointers[e.pointerId] = { x: e.clientX, y: e.clientY };
        if (pinch && count >= 2) {
          var m = mid();
          self._zoomAt(pinch.s0 * (m.d / (pinch.d0 || 1)), m.x, m.y);
          self._applyZoom(true);
          return;
        }
        if (pan) {
          self._zoom.tx = pan.tx + (e.clientX - pan.x);
          self._zoom.ty = pan.ty + (e.clientY - pan.y);
          self._applyZoom(true);
          return;
        }
        if (swipe && self._slide) {
          swipe.dx = e.clientX - swipe.x0; swipe.dy = e.clientY - swipe.y0;
          if (!swipe.axis && (Math.abs(swipe.dx) > 8 || Math.abs(swipe.dy) > 8)) swipe.axis = Math.abs(swipe.dx) >= Math.abs(swipe.dy) ? 'x' : 'y';
          if (!swipe.axis) return;
          self._slide.classList.add('is-dragging');
          if (swipe.axis === 'x') {
            var dx = swipe.dx;
            if ((dx < 0 && !self.hasNext()) || (dx > 0 && !self.hasPrev())) dx *= 0.32;   // rubber-band at the ends
            self._slide.style.transform = 'translateX(' + dx + 'px)';
          } else if (swipe.dy > 0) {
            self._slide.style.transform = 'translateY(' + swipe.dy * 0.85 + 'px) scale(' + (1 - Math.min(swipe.dy, 300) / 1500) + ')';
            self._slide.style.opacity = String(1 - Math.min(swipe.dy, 300) / 600);
          }
        }
      });

      function end(e) {
        if (!pointers[e.pointerId]) return;
        delete pointers[e.pointerId]; count = keys().length;
        try { stage.releasePointerCapture(e.pointerId); } catch (err) {}
        var media = self._slide && self._slide._media;
        if (pinch) {
          if (count < 2) {
            pinch = null;
            if (media) media.classList.remove('is-zooming');
            if (self._zoom.scale < 1.05) self._resetZoom(true); else { self._clampPan(); self._applyZoom(false); }
          }
          return;
        }
        if (pan) { pan = null; if (media) media.classList.remove('is-zooming'); self._clampPan(); self._applyZoom(false); return; }
        if (swipe) {
          var s = swipe; swipe = null;
          var slide = self._slide;
          if (!slide) return;
          var dt = Math.max(1, Date.now() - s.t0), vx = s.dx / dt, moved = Math.abs(s.dx) > 6 || Math.abs(s.dy) > 6;
          if (s.axis === 'x' && ((s.dx < -60 || vx < -0.45) && self.hasNext())) { self.next(); return; }
          if (s.axis === 'x' && ((s.dx > 60 || vx > 0.45) && self.hasPrev())) { self.prev(); return; }
          if (s.axis === 'y' && s.dy > 140) { self.close(); return; }
          slide.classList.remove('is-dragging');
          slide.style.transform = ''; slide.style.opacity = '';
          // double-tap to zoom (images only)
          if (!moved && tapPos && media && media.tagName === 'IMG') {
            var now = Date.now();
            if (now - lastTap < 320) {
              lastTap = 0;
              if (self._zoom.scale > 1) self._resetZoom(true); else self._zoomAt(2.5, e.clientX, e.clientY);
            } else lastTap = now;
          }
        }
      }
      stage.addEventListener('pointerup', end);
      stage.addEventListener('pointercancel', end);

      // Trackpad / mouse wheel with ctrl (browser pinch) zooms; plain horizontal wheel navigates.
      stage.addEventListener('wheel', function (e) {
        if (!self.isOpen) return;
        if (e.ctrlKey) { e.preventDefault(); self._zoomAt(self._zoom.scale * (e.deltaY < 0 ? 1.12 : 0.9), e.clientX, e.clientY); }
      }, { passive: false });
    }
  };

  /* ================================================================ */
  /* Assets page controller                                            */
  /* ================================================================ */
  var assets = App.assets = {
    cfg: {}, grid: null, selecting: false, _busyBatch: false,

    init: function () {
      this.cfg = window.AssetsPage || {};
      this.grid = $('#assetsGrid');
      var self = this, cfg = this.cfg;
      if (cfg.notice) toast(cfg.notice);
      this.initRefStrip();   // the Reference strip works with or without a grid under it
      if (!this.grid) return;

      // Tap → viewer (or toggle selection in select mode)
      this.grid.addEventListener('click', function (e) {
        var tile = e.target.closest('[data-asset]');
        if (!tile || !self.grid.contains(tile)) return;
        e.preventDefault();
        if (self.selecting) self.toggleTile(tile); else self.openAt(tile);
      });

      // Viewer decisions → tiles, counts, removal
      document.addEventListener('viewer:decision', function (e) { self.onDecision(e.detail); });
      document.addEventListener('viewer:replaced', function (e) {
        var d = e.detail, tiles = [d.item.tile || self.findTile(d.item.kind, d.item.id)].concat(self.stripTiles(d.item.id));
        tiles.forEach(function (tile) {
          if (!tile) return;
          tile.dataset.src = d.src; tile.dataset.original = d.original || d.src; tile.dataset.thumb = d.thumb || d.src;
          var img = tile.querySelector('img:not([data-video-poster])'); if (img) swapImg(img, d.thumb || d.src);   // the tile keeps showing the sm preview
        });
      });
      // Comment count (thread loaded / comment sent / deny note / rollback) → the tile's bubble
      document.addEventListener('viewer:comments', function (e) {
        var it = e.detail.item, tile = it.tile || self.findTile(it.kind, it.id);
        if (tile) self.applyComments(tile, e.detail.count);
      });
      // Admin deleted the image (or moved it to the Reference set): the tile leaves and the counts drop by one.
      document.addEventListener('viewer:removed', function (e) {
        var it = e.detail.item;
        if (it.strip) return;   // opened from the Reference strip: initRefStrip() drops its tile; the grid counts are another list
        var tile = it.tile || self.findTile(it.kind, it.id);
        self.adjustCounts(it.status, null);
        if (self.cfg.page && self.cfg.page.total > 0) self.cfg.page.total--;
        if (tile) self.leaveTile(tile);
        self.syncMore();
      });

      // Select mode (batch Approve only — denials always need a note)
      var selBtn = $('[data-assets-select]');
      if (selBtn) selBtn.addEventListener('click', function () { self.setSelecting(!self.selecting); });
      var approveBtn = $('[data-select-approve]');
      if (approveBtn) approveBtn.addEventListener('click', function () { self.approveSelected(); });
      var postBtn = $('[data-select-post]');   // admin only (assets.php)
      if (postBtn) postBtn.addEventListener('click', function () { self.postSelected(); });
      var redoBtn = $('[data-select-redo]'), moveBtn = $('[data-select-move]');   // admin only: Redo queue / Library → tire
      if (redoBtn) redoBtn.addEventListener('click', function () { self.redoSheet(self.selectedTiles().map(function (t) { return self.tileToItem(t); })); });
      if (moveBtn) moveBtn.addEventListener('click', function () { self.moveSheet(self.selectedTiles().map(function (t) { return self.tileToItem(t); })); });
      var trashBtn = $('[data-select-trash]');   // admin only: Joust's Trash (trash.php)
      if (trashBtn) trashBtn.addEventListener('click', function () { self.trashSheet(self.selectedTiles().map(function (t) { return self.tileToItem(t); })); });
      // A replacement took a queued image off the Redo queue → To Review (the tile follows, the counts move)
      document.addEventListener('viewer:redo', function (e) {
        var d = e.detail, tile = d.item.tile || self.findTile(d.item.kind, d.item.id);
        if (tile) { self.applyRedo(tile, !!d.redo); if (d.status && d.prev && d.status !== d.prev) { self.applyStatus(tile, d.status); self.adjustCounts(d.prev, d.status); if (self.grid.dataset.filter !== d.status) self.leaveTile(tile); } }
        if (!d.redo && d.prev) self.bumpRedoChip(-1);
      });
      var dlBtn = $('[data-select-download]'), exBtn = $('[data-select-export]');   // admin only: zip / manifest CSV of the approved selection
      if (dlBtn) dlBtn.addEventListener('click', function () { self.downloadSelected(dlBtn); });
      if (exBtn) exBtn.addEventListener('click', function () { self.exportSelected(exBtn); });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && self.selecting && !viewer.isOpen) self.setSelecting(false); });

      // Video tiles: posters + duration badges are filled by App.video (video.js) from its probe/cache.

      // Paging ("Load more") + series controls (switcher counts, admin menu, rename / delete sheets)
      var moreBtn = $('[data-assets-more]');
      if (moreBtn) moreBtn.addEventListener('click', function () { self.loadMore(); });
      // The viewer walks past the loaded page → fetch the next one so "next" never runs dry mid-series.
      document.addEventListener('viewer:navigate', function (e) {
        if (viewer.opts.source === 'strip') return;   // the Reference strip is its own list
        if (self.hasMore() && e.detail.index >= viewer.items.length - 3) self.loadMore();
      });
      this.initSeries();

      // Deep link: ?asset=&kind= (resolved server-side into cfg.open) or the legacy #lib-<id> / #image-<id> anchors
      var open = cfg.open;
      if (!open && location.hash) {
        var m = /^#(lib|image)-(\d+)$/.exec(location.hash);
        if (m) open = { kind: m[1] === 'lib' ? 'library' : 'tire', id: parseInt(m[2], 10) };
      }
      if (open) {
        var tile = this.findTile(open.kind, open.id);
        if (tile) setTimeout(function () { self.openAt(tile); }, 60);
        else if (cfg.open) toast('That image is not in this list.');
      }
    },

    tiles: function () { return $$('[data-asset]', this.grid); },
    findTile: function (kind, id) { return this.grid ? $('[data-asset][data-kind="' + kind + '"][data-id="' + id + '"]', this.grid) : null; },
    tileToItem: function (tile) {
      var d = tile.dataset;
      return { id: parseInt(d.id, 10), kind: d.kind, status: d.status, src: d.src, original: d.original || d.src, thumb: d.thumb || '', type: d.type || 'image', mime: d.mime || '',
               label: d.label || '', download: d.download || '', endpoint: d.endpoint, manage: d.manage || '', twin: d.twin || '',
               comments: parseInt(d.comments, 10) || 0, redo: d.redo === '1', inRef: d.series === 'ref', tile: tile };
    },
    openAt: function (tile) {
      var self = this, items = this.tiles().map(function (t) { return self.tileToItem(t); });
      var idx = items.findIndex(function (it) { return it.tile === tile; });
      var page = this.cfg.page || {};
      viewer.open(items, idx < 0 ? 0 : idx, { mode: this.cfg.mode || 'review', context: this.cfg.context || '', total: page.total || items.length, source: 'grid' });
      if (this.cfg.mode === 'sentback') viewer.openComments();   // the client's Sent back: its note + Joust's replies on screen
    },

    /* ---------------- Reference strip (open tire): tap → the viewer over the strip's own tiles ---------------- */
    /** After "Set as reference": the image leads the strip (moved when it is there, added when it is approved and the strip shows approved ones). */
    promoteRef: function (item, data) {
      var row = $('[data-ref-row]'), strip = $('[data-ref-strip]');
      if (!row || !strip || item.type === 'video') return;
      var tile = this.stripTiles(item.id)[0];
      if (!tile && item.status === (strip.getAttribute('data-ref-strip') || '')) {
        tile = document.createElement('button');
        tile.type = 'button'; tile.className = 'as-refstrip-tile' + (item.status === 'approved' ? ' is-approved' : '');
        tile.setAttribute('role', 'listitem'); tile.setAttribute('data-ref-tile', '');
        var d = { id: item.id, kind: 'tire', status: item.status, src: item.src, original: item.original || item.src, thumb: data.thumb || item.thumb || item.src,
                  type: 'image', label: item.label || '', download: item.download || '', endpoint: item.endpoint || '', series: 'ref' };
        Object.keys(d).forEach(function (k) { tile.dataset[k] = String(d[k]); });
        if (item.manage) tile.dataset.manage = item.manage;
        tile.setAttribute('aria-label', 'Open reference image: ' + (item.label || ''));
        var img = document.createElement('img'); img.alt = ''; img.decoding = 'async'; img.src = d.thumb; tile.appendChild(img);
        var n = $('[data-ref-count]', strip); if (n && item.status === 'approved') n.textContent = String((parseInt(n.textContent, 10) || 0) + 1);
      }
      if (tile) { row.insertBefore(tile, row.firstChild); row.scrollLeft = 0; }
    },
    stripTiles: function (id) { return $$('[data-ref-tile]' + (id != null ? '[data-id="' + id + '"]' : '')); },
    initRefStrip: function () {
      var self = this, strip = $('[data-ref-strip]');
      if (!strip) return;
      strip.addEventListener('click', function (e) {
        var tile = e.target.closest('[data-ref-tile]');
        if (!tile || !strip.contains(tile)) return;
        e.preventDefault();
        var tiles = self.stripTiles(), items = tiles.map(function (t) { var it = self.tileToItem(t); it.tile = null; it.strip = t; return it; });
        var s = self.cfg.series || {};
        viewer.open(items, Math.max(0, tiles.indexOf(tile)), { mode: 'browse', context: (s.tire ? s.tire + ' · ' : '') + 'Reference', total: items.length, source: 'strip' });
      });
      // Decisions / comments / deletes made from either list keep the strip tiles honest
      document.addEventListener('viewer:decision', function (e) {
        self.stripTiles(e.detail.item.id).forEach(function (t) { t.dataset.status = e.detail.status; t.classList.toggle('is-approved', e.detail.status === 'approved'); });
      });
      document.addEventListener('viewer:removed', function (e) {
        if (e.detail.reason !== 'deleted' && e.detail.reason !== 'trashed') return;
        self.stripTiles(e.detail.item.id).forEach(function (t) { t.remove(); });
        var n = $('[data-ref-count]', strip); if (n) n.textContent = String(self.stripTiles().filter(function (t) { return t.dataset.status === 'approved'; }).length);
      });
    },

    /* ---------------- paging: "Load more" appends the next ASSETS_PAGE tiles (and extends an open viewer) ---------------- */
    hasMore: function () {
      var page = this.cfg.page;
      return !!(page && page.partial && this.grid && this.tiles().length + (page.offset || 0) < (page.total || 0));
    },
    loadMore: function () {
      var self = this, page = this.cfg.page, btn = $('[data-assets-more]');
      if (!this.hasMore() || this._loading) return Promise.resolve([]);
      this._loading = true;
      var offset = (page.offset || 0) + this.tiles().length;
      if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
      var url = page.partial.replace('__OFFSET__', String(offset));
      return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
        .then(function (res) { if (!res.ok) throw new Error('Load failed (' + res.status + ')'); return res.text(); })
        .then(function (html) {
          var tpl = document.createElement('template');
          tpl.innerHTML = html.trim();
          var added = $$('[data-asset]', tpl.content);
          var frag = document.createDocumentFragment();
          added.forEach(function (t) { t.classList.add('ui-enter'); frag.appendChild(t); });
          self.grid.appendChild(frag);
          if (App.video && App.video.enhance) App.video.enhance(self.grid);   // posters / durations for new video tiles
          if (!added.length) page.total = self.tiles().length + (page.offset || 0);   // the server ran dry: stop asking
          if (viewer.opts.source !== 'strip') viewer.append(added.map(function (t) { return self.tileToItem(t); }));
          self.syncMore();
          return added;
        })
        .catch(function (err) { toast(err.message || 'Could not load more', { kind: 'error' }); return []; })
        .then(function (added) {
          self._loading = false;
          if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
          return added;
        });
    },
    syncMore: function () {
      var page = this.cfg.page || {}, wrap = $('[data-assets-more-wrap]'), count = $('[data-assets-more-count]');
      var remaining = Math.max(0, (page.total || 0) - (page.offset || 0) - this.tiles().length);
      if (count) count.textContent = remaining + ' remaining';
      if (wrap) wrap.hidden = remaining <= 0;
      if (viewer.isOpen && viewer.opts.source !== 'strip') { viewer.opts.total = page.total || viewer.items.length; viewer.updateChrome(); }
    },

    /* ---------------- series: admin menu, rename / delete sheets ---------------- */
    initSeries: function () {
      var self = this, cfg = this.cfg, s = cfg.series;
      var menuBtn = $('[data-series-menu]'), menu = $('[data-series-menu-list]');
      if (menuBtn && menu) {
        menuBtn.addEventListener('click', function (e) {
          e.stopPropagation();
          var open = menu.hidden;
          menu.hidden = !open;
          menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
          if (open) { var first = $('[role="menuitem"]', menu); if (first) { try { first.focus({ preventScroll: true }); } catch (err) {} } }
        });
        document.addEventListener('click', function (e) { if (!menu.hidden && !e.target.closest('[data-series-menu-root]')) { menu.hidden = true; menuBtn.setAttribute('aria-expanded', 'false'); } });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !menu.hidden) { menu.hidden = true; menuBtn.setAttribute('aria-expanded', 'false'); menuBtn.focus(); } });
      }
      var rename = $('[data-series-rename]'), del = $('[data-series-delete]'), driveEdit = $('[data-series-drive-edit]');
      if (rename) rename.addEventListener('click', function () { if (menu) menu.hidden = true; self.seriesSheet('rename'); });
      if (driveEdit) driveEdit.addEventListener('click', function () { if (menu) menu.hidden = true; self.seriesSheet('rename', { focus: 'drive' }); });
      if (del) del.addEventListener('click', function () { if (menu) menu.hidden = true; self.seriesSheet('delete'); });
      if (!s) return;
      // Viewer "…" menu: "Open series in Google Drive" for the series the grid shows (tire_series.drive_url)
      this.applyDrive(s.driveUrl || null);
    },
    /** Show / hide the header "Open in Google Drive" button, the switcher chip glyph, the viewer menu row and the admin menu label for the current series. */
    applyDrive: function (url) {
      var s = this.cfg.series; if (!s) return;
      s.driveUrl = url || null;
      var actions = $('[data-series-actions]'), btn = $('[data-series-drive]', actions || document), tpl = $('[data-series-drive-template]');
      if (url) {
        if (!btn && actions && tpl) { actions.insertAdjacentHTML('afterbegin', tpl.innerHTML); btn = $('[data-series-drive]', actions); }
        if (btn) { btn.href = url; btn.hidden = false; btn.title = 'Open ' + (s.name || 'series') + ' in Google Drive (new tab)'; }
      } else if (btn) { btn.remove(); }
      var chip = $('[data-series-chip="' + s.key + '"]');
      if (chip) {
        var glyph = $('[data-series-drive-chip]', chip), svg = tpl && tpl.content ? tpl.content.querySelector('svg') : null;
        if (url && !glyph && svg) {
          glyph = document.createElement('span');
          glyph.className = 'as-chip-drive'; glyph.setAttribute('data-series-drive-chip', s.key);
          glyph.title = 'Also in Google Drive'; glyph.setAttribute('aria-label', 'Also in Google Drive');
          glyph.appendChild(svg.cloneNode(true)); chip.appendChild(glyph);
        } else if (!url && glyph) glyph.remove();
      }
      var row = $('[data-viewer-drive]');
      if (row) { row.hidden = !url; if (url) row.href = url; }
      var edit = $('[data-series-drive-edit]');
      if (edit) { var icon = edit.querySelector('svg'); edit.textContent = url ? 'Edit Google Drive link…' : 'Add Google Drive link…'; if (icon) edit.insertBefore(icon, edit.firstChild); }
    },
    /** Open the admin Rename / Delete form (templates rendered by assets.php for admin only) in the generic sheet. opts.focus = 'drive' lands on the Drive field. */
    seriesSheet: function (kind, opts) {
      var self = this, s = this.cfg.series, tpl = $('[data-series-form="' + kind + '"]');
      opts = opts || {};
      if (!s || !s.id || !tpl || !App.sheet) return;
      var title = kind === 'rename' ? (opts.focus === 'drive' ? 'Google Drive link' : 'Rename series') : 'Delete series';
      var root = App.sheet.open('#uiSheet', { title: title, html: tpl.innerHTML, footer: '' });
      if (!root) return;
      var form = $('[data-series-form-el]', root);
      if (!form) return;
      var driveInput = $('[data-series-drive-input]', form);
      if (driveInput) { driveInput.value = s.driveUrl || ''; if (opts.focus === 'drive') { try { driveInput.focus(); driveInput.select(); } catch (err) {} } }
      if (form._bound) return;
      form._bound = true;
      var driveError = function (msg) {
        var help = $('[data-series-drive-help]', form);
        if (driveInput) { driveInput.setAttribute('aria-invalid', msg ? 'true' : 'false'); if (msg) { try { driveInput.focus(); } catch (err) {} } }
        if (help) { if (!help._text) help._text = help.textContent; help.textContent = msg || help._text; help.classList.toggle('is-error', !!msg); }
      };
      if (driveInput) driveInput.addEventListener('input', function () { driveError(''); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = $('[data-series-form-submit]', form), endpoint = (self.cfg.endpoints || {}).tire || (window.App && App.urls ? App.urls.abs('tire-status.php') : 'tire-status.php');
        if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
        var done = function (res) { if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); } return res; };
        if (kind === 'rename') {
          var input = $('[name="name"]', form), name = (input.value || '').trim();
          if (name.length < 1) { input.focus(); done(); return; }
          var params = { action: 'series_rename', series_id: s.id, name: name, actor: App.actor };
          var drive = driveInput ? (driveInput.value || '').trim() : null;
          if (driveInput) {
            if (drive && !/^https:\/\/(www\.)?(drive\.google\.com|docs\.google\.com|photos\.google\.com|photos\.app\.goo\.gl)\//i.test(drive)) { driveError('Enter a Google Drive share link (https://drive.google.com/…)'); done(); return; }
            params.drive_url = drive;   // '' clears the link
          }
          App.post(endpoint, params).then(done).then(function (res) {
            if (!res.ok) {
              if (driveInput && /Drive/i.test(res.error || '')) { driveError(res.error); return; }
              toast(res.error || 'Could not rename', { kind: 'error' }); return;
            }
            var shown = (res.data && res.data.series && res.data.series.name) || name;
            var before = s.driveUrl || null, after = (res.data && res.data.series && res.data.series.drive_url) || (driveInput ? (drive || null) : before);
            s.name = shown;
            $$('[data-series-title]').forEach(function (el) { el.textContent = shown; });
            var chip = $('[data-series-chip="' + s.key + '"]'); if (chip) chip.firstChild.textContent = shown;
            self.cfg.context = (s.tire || '') + ' · ' + shown;
            self.applyDrive(after);
            App.sheet.close();
            toast(after !== before ? (after ? 'Google Drive link saved' : 'Google Drive link removed') : 'Series renamed', { kind: 'success' });
          });
        } else {
          var cb = $('[name="delete_files"]', form);
          App.post(endpoint, { action: 'series_delete', series_id: s.id, delete_files: cb && cb.checked ? 1 : 0, actor: App.actor }).then(done).then(function (res) {
            if (!res.ok) { toast(res.error || 'Could not delete', { kind: 'error' }); return; }
            App.sheet.close(true);
            window.location.href = s.tireUrl || window.location.pathname;
          });
        }
      });
    },

    /* ---------------- Redo queue (admin): mark / remove, the action sheet above the viewer ---------------- */
    /** A tile's Redo flag + pill (the pill reads "Redo" for Joust). */
    applyRedo: function (tile, on) {
      if (!tile) return;
      if (on) tile.dataset.redo = '1'; else delete tile.dataset.redo;
      var pill = tile.querySelector('[data-thumb-redo]'); if (pill) pill.hidden = !on;
    },
    /** The admin's "Redo N" chip on Assets / Tires. */
    bumpRedoChip: function (delta, absolute) {
      $$('[data-redo-chip-count]').forEach(function (el) {
        var v = absolute != null ? absolute : Math.max(0, (parseInt(el.textContent, 10) || 0) + delta);
        el.textContent = String(v);
      });
    },
    /** Items → "tire:12,library:4". */
    refsOf: function (items) { return items.map(function (it) { return it.kind + ':' + it.id; }).join(','); },
    /** Every place an item shows (grid tile, Reference strip, the open viewer's copy) gets the flag. */
    setRedo: function (items, on) {
      var self = this;
      items.forEach(function (it) {
        it.redo = on;
        [it.tile || self.findTile(it.kind, it.id)].concat(it.kind === 'tire' ? self.stripTiles(it.id) : []).forEach(function (t) { self.applyRedo(t, on); });
        viewer.items.forEach(function (v) { if (v.kind === it.kind && v.id === it.id) v.redo = on; });
      });
      if (viewer.isOpen) viewer.updateChrome();
    },
    actionSheet: function (title, html) {
      if (!App.sheet || !$('#asActionSheet')) return null;
      return App.sheet.open('#asActionSheet', { title: title, html: html, footer: '' });
    },
    /** "Mark for redo…": optional note (Joust only) → redo.php action=mark. */
    redoSheet: function (items) {
      var self = this, ep = (this.cfg.endpoints || {}).redo;
      items = (items || []).filter(Boolean);
      if (!items.length || !ep) return;
      var n = items.length, already = items.filter(function (it) { return it.redo; }).length;
      var html = '<form class="as-series-form as-act-form" data-redo-form novalidate>'
        + '<p>' + (n === 1 ? 'This image goes' : n + ' images go') + ' into the Redo queue, ready to export as one pack. '
        + (already ? (already === n ? 'Already queued — this updates the note.' : already + ' already queued.') + ' ' : '')
        + 'The review status does not change; the client sees “Being reworked”.</p>'
        + '<label class="as-series-label" for="asRedoNote">What to fix <span class="text-tertiary">(optional)</span></label>'
        + '<textarea class="ui-textarea as-act-note" id="asRedoNote" name="note" rows="3" maxlength="500" placeholder="e.g. Sidewall lettering is warped" data-sheet-autofocus data-redo-note></textarea>'
        + '<p class="as-series-help text-secondary">Saved as an internal note on the image — Joust only, the client never sees it.</p>'
        + '<div class="as-series-form-actions"><button type="button" class="ui-btn ui-btn--gray" data-sheet-close>Cancel</button>'
        + '<button type="submit" class="ui-btn ui-btn--filled as-act-redo" data-redo-submit>' + (n === 1 ? 'Mark for redo' : 'Mark ' + n + ' for redo') + '</button></div></form>';
      var root = this.actionSheet(n === 1 ? 'Mark for redo' : 'Mark ' + n + ' for redo', html);
      if (!root) return;
      var form = $('[data-redo-form]', root);
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = $('[data-redo-submit]', form), note = ($('[data-redo-note]', form).value || '').trim();
        btn.disabled = true; btn.setAttribute('aria-busy', 'true');
        App.post(ep, { action: 'mark', items: self.refsOf(items), note: note }).then(function (res) {
          btn.disabled = false; btn.removeAttribute('aria-busy');
          if (!res.ok) { toast(res.error || 'Could not mark for redo', { kind: 'error' }); return; }
          self.setRedo(items, true);
          if (res.data && res.data.count != null) self.bumpRedoChip(0, res.data.count);
          App.sheet.close();
          if (self.selecting) self.setSelecting(false);
          var url = self.cfg.redo && self.cfg.redo.url;
          toast(n === 1 ? 'Marked for redo' : n + ' marked for redo', { kind: 'success', duration: 4000, link: url ? { href: url, label: 'Open Redo' } : null });
        });
      });
    },
    /** "Move to Trash…" (admin): an optional reason (Joust only) → trash.php action=trash; the images leave every grid,
     *  count and queue here (kept in the Trash, restorable — trash-lib.php). */
    trashSheet: function (items) {
      var self = this, ep = (this.cfg.endpoints || {}).trash;
      items = (items || []).filter(Boolean);
      if (!items.length || !ep || !App.trash) return;
      var n = items.length;
      App.trash.sheet({ n: n, noun: items[0].type === 'video' ? 'video' : 'image', nouns: 'images', sheet: '#asActionSheet' }).then(function (note) {
        if (note === null) return;
        App.trash.move(items.map(function (it) { return (it.kind === 'library' ? 'library_image' : 'tire_image') + ':' + it.id; }), note).then(function (res) {
          if (!res.ok) { toast(res.error || 'Could not move to the Trash', { kind: 'error' }); return; }
          if (self.selecting) self.setSelecting(false);
          items.forEach(function (it) {
            if (it.redo) self.bumpRedoChip(-1);   // off the Redo queue while it is in the Trash
            if (viewer.isOpen && viewer.current() && viewer.current().kind === it.kind && viewer.current().id === it.id) viewer.removeCurrent('trashed');
            else {
              var tile = it.tile || self.findTile(it.kind, it.id);
              if (!it.strip) {
                self.adjustCounts(it.status, null);
                if (self.cfg.page && self.cfg.page.total > 0) self.cfg.page.total--;
              }
              if (tile) self.leaveTile(tile);
              viewer.items = viewer.items.filter(function (v) { return !(v.kind === it.kind && v.id === it.id); });
            }
          });
          self.syncMore();
          App.trash.toastDone(res, n);
        });
      });
    },

    /** "Remove from redo" → redo.php action=unmark. */
    unredo: function (items) {
      var self = this, ep = (this.cfg.endpoints || {}).redo;
      if (!items.length || !ep) return;
      App.post(ep, { action: 'unmark', items: this.refsOf(items) }).then(function (res) {
        if (!res.ok) { toast(res.error || 'Could not remove', { kind: 'error' }); return; }
        self.setRedo(items, false);
        if (res.data && res.data.count != null) self.bumpRedoChip(0, res.data.count);
        toast('Removed from redo', { kind: 'success' });
      });
    },

    /* ---------------- "Not a reference image…" (admin): a reference image goes back into a series ---------------- */
    /** tire-status.php action=unset_reference {id, series_id}: the series list of the open tire, the image's own folder
     *  preselected (a render promoted with "Set as reference" keeps its path); then the page reloads with the new tallies. */
    unrefSheet: function (item) {
      var list = (this.cfg.series && this.cfg.series.list) || [];
      if (!item || !list.length || !item.endpoint) return;
      var own = '', m = /\/media\/tires\/[^\/]+\/([^\/]+)\//.exec(item.original || item.src || '');
      if (m) { try { own = decodeURIComponent(m[1]); } catch (e) { own = m[1]; } }
      var opts = list.map(function (sr) {
        return '<option value="' + sr.id + '"' + (own && sr.folder === own ? ' selected' : '') + '>' + escapeHtml(sr.name) + '</option>';
      }).join('');
      var html = '<form class="as-series-form as-act-form" data-unref-form novalidate>'
        + '<p>This image stops being one of the tire’s reference (product) images and is counted with the series renders instead. '
        + 'Its review status, comments and file stay as they are.</p>'
        + '<label class="as-series-label" for="asUnrefSeries">Move it to</label>'
        + '<select class="ui-select" id="asUnrefSeries" data-unref-series>' + opts + '</select>'
        + '<div class="as-series-form-actions"><button type="button" class="ui-btn ui-btn--gray" data-sheet-close>Cancel</button>'
        + '<button type="submit" class="ui-btn ui-btn--filled" data-unref-submit>Move to series</button></div></form>';
      var root = this.actionSheet('Not a reference image', html);
      if (!root) return;
      var form = $('[data-unref-form]', root);
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = $('[data-unref-submit]', form), sel = $('[data-unref-series]', form);
        btn.disabled = true; btn.setAttribute('aria-busy', 'true');
        App.post(item.endpoint, { action: 'unset_reference', id: item.id, series_id: sel.value, actor: App.actor }).then(function (res) {
          btn.disabled = false; btn.removeAttribute('aria-busy');
          if (!res.ok) { toast(res.error || 'Could not move the image', { kind: 'error' }); return; }
          App.sheet.close();
          toast('Moved to ' + ((res.data && res.data.series_name) || 'the series'), { kind: 'success' });
          setTimeout(function () { window.location.reload(); }, 600);   // the Reference / Series tallies and the strip follow
        });
      });
    },

    /* ---------------- Library → tire (admin): the move sheet ---------------- */
    moveSheet: function (items) {
      var self = this, ep = (this.cfg.endpoints || {}).move;
      items = (items || []).filter(function (it) { return it && it.kind === 'library'; });
      if (!items.length || !ep) return;
      var n = items.length, word = (this.cfg.move && this.cfg.move.label) || 'Tires';
      var html = '<form class="as-series-form as-act-form" data-move-form novalidate>'
        + '<p>Move ' + (n === 1 ? 'this image' : n + ' images') + ' from the Library into a ' + escapeHtml(word.toLowerCase().replace(/s$/, '')) + ' series. '
        + 'Approval, comments and previews come along; the file moves to the series folder.</p>'
        + '<label class="as-series-label" for="asMoveTire">' + escapeHtml(word.replace(/s$/, '')) + '</label>'
        + '<select class="ui-select" id="asMoveTire" data-move-tire disabled><option>Loading…</option></select>'
        + '<label class="as-series-label" for="asMoveSeries">Series</label>'
        + '<select class="ui-select" id="asMoveSeries" data-move-series disabled></select>'
        + '<div class="as-act-new" data-move-new hidden><label class="as-series-label" for="asMoveNew">New series name</label>'
        + '<input class="ui-input" type="text" id="asMoveNew" maxlength="80" placeholder="e.g. Series 3" data-move-new-name></div>'
        + '<div class="as-series-form-actions"><button type="button" class="ui-btn ui-btn--gray" data-sheet-close>Cancel</button>'
        + '<button type="submit" class="ui-btn ui-btn--filled" data-move-submit disabled>' + (n === 1 ? 'Move' : 'Move ' + n) + '</button></div></form>';
      var root = this.actionSheet(n === 1 ? 'Move to ' + word.toLowerCase().replace(/s$/, '') : 'Move ' + n + ' to ' + word.toLowerCase().replace(/s$/, ''), html);
      if (!root) return;
      var form = $('[data-move-form]', root), tireSel = $('[data-move-tire]', form), serSel = $('[data-move-series]', form);
      var newWrap = $('[data-move-new]', form), newName = $('[data-move-new-name]', form), submit = $('[data-move-submit]', form);
      var tires = [];
      var fillSeries = function () {
        var t = tires.filter(function (x) { return String(x.id) === tireSel.value; })[0];
        serSel.innerHTML = '';
        (t ? t.series : []).forEach(function (sr) { var o = document.createElement('option'); o.value = String(sr.id); o.textContent = sr.name + ' (' + sr.total + ')'; serSel.appendChild(o); });
        var o = document.createElement('option'); o.value = 'new'; o.textContent = 'New series…'; serSel.appendChild(o);
        serSel.disabled = !t;
        newWrap.hidden = serSel.value !== 'new';
        submit.disabled = !t;
      };
      var slug = (document.body && document.body.dataset.client) || '';
      fetch(App.urls.abs(ep) + (ep.indexOf('?') < 0 ? '?' : '&') + 'action=targets&client=' + encodeURIComponent(slug), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(function (d) {
          if (!d || !d.ok) throw new Error((d && d.error) || 'Could not load the tires');
          tires = d.tires || [];
          tireSel.innerHTML = '';
          if (!tires.length) { var o0 = document.createElement('option'); o0.textContent = 'No ' + word.toLowerCase() + ' yet'; tireSel.appendChild(o0); return; }
          tires.forEach(function (t) { var o = document.createElement('option'); o.value = String(t.id); o.textContent = t.name; tireSel.appendChild(o); });
          tireSel.disabled = false;
          fillSeries();
        })
        .catch(function (err) { toast(err.message || 'Could not load the tires', { kind: 'error' }); });
      tireSel.addEventListener('change', fillSeries);
      serSel.addEventListener('change', function () { newWrap.hidden = serSel.value !== 'new'; if (!newWrap.hidden) { try { newName.focus(); } catch (e) {} } });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!tireSel.value || submit.disabled) return;
        var params = { action: 'move', ids: items.map(function (it) { return it.id; }).join(','), tire_id: tireSel.value };
        if (serSel.value === 'new') {
          var nm = (newName.value || '').trim();
          if (!nm) { try { newName.focus(); } catch (err) {} newName.setAttribute('aria-invalid', 'true'); return; }
          params.new_series = nm;
        } else params.series_id = serSel.value;
        submit.disabled = true; submit.setAttribute('aria-busy', 'true');
        App.post(ep, params).then(function (res) {
          submit.disabled = false; submit.removeAttribute('aria-busy');
          if (!res.ok) { toast(res.error || 'Could not move', { kind: 'error' }); return; }
          App.sheet.close();
          if (self.selecting) self.setSelecting(false);
          var d = res.data, moved = {};
          (d.items || []).forEach(function (m) { moved[m.from_id] = true; });
          items.forEach(function (it) {
            if (!moved[it.id]) return;
            if (it.redo) self.bumpRedoChip(0);   // the image stays queued — as a tire image now
            if (viewer.isOpen && viewer.current() && viewer.current().kind === 'library' && viewer.current().id === it.id) viewer.removeCurrent('moved');
            else {
              var tile = it.tile || self.findTile('library', it.id);
              self.adjustCounts(it.status, null);
              if (self.cfg.page && self.cfg.page.total > 0) self.cfg.page.total--;
              if (tile) self.leaveTile(tile);
              viewer.items = viewer.items.filter(function (v) { return !(v.kind === 'library' && v.id === it.id); });
            }
          });
          self.syncMore();
          toast((d.moved === 1 ? 'Moved to ' : d.moved + ' moved to ') + d.tire.name + ' · ' + d.series.name, { kind: 'success', duration: 6000, link: { href: d.url, label: 'Open series' } });
        });
      });
    },

    /* ---------------- tile state ---------------- */
    applyStatus: function (tile, status) {
      tile.dataset.status = status;
      tile.classList.toggle('ui-thumb--approved', status === 'approved');
      var dot = tile.querySelector('[data-status-dot]');
      if (dot) dot.className = 'ui-dot ui-dot--' + status;
    },
    /** Comment-count bubble on a tile (hidden at 0). */
    applyComments: function (tile, n) {
      n = Math.max(0, parseInt(n, 10) || 0);
      tile.dataset.comments = String(n);
      var b = tile.querySelector('[data-thumb-comments]');
      if (!b) return;
      b.hidden = n === 0;
      var c = b.querySelector('[data-thumb-comments-count]'); if (c) c.textContent = String(n);
    },
    shouldLeave: function (status) {
      var filter = this.grid.dataset.filter;
      if (status === 'denied') return filter !== 'denied';      // gone from the client's view on the spot
      if (status === 'approved') return filter === 'denied';    // admin re-approving from "Needs changes"
      return false;
    },
    onDecision: function (d) {
      var tile = d.item.tile || this.findTile(d.item.kind, d.item.id);
      if (!tile) return;
      if (d.rolledBack) { this.restoreTile(tile, d.status); this.adjustCounts(d.prev, d.status); return; }
      if (d.optimistic) {
        this.applyStatus(tile, d.status);
        this.adjustCounts(d.prev, d.status);
        if (this.shouldLeave(d.status)) this.leaveTile(tile);
      }
    },

    /** Scale .9 + fade (motion.css .ui-leave, 220ms), then remove and FLIP the neighbours into place with a spring. */
    leaveTile: function (tile) {
      var self = this;
      if (!tile.isConnected || tile._leaving) return;
      tile._leaving = true;
      tile._restore = { parent: tile.parentNode, next: tile.nextElementSibling };
      tile.classList.add('ui-leave');
      var done = false;
      var finish = function () {
        if (done) return; done = true;
        if (!tile.isConnected || !tile._leaving) return;   // rolled back (restoreTile) before the animation ended
        var siblings = self.tiles().filter(function (t) { return t !== tile; });
        var before = siblings.map(function (t) { return t.getBoundingClientRect(); });
        tile.parentNode.removeChild(tile);
        tile._leaving = false;
        if (reduced()) return;
        siblings.forEach(function (t, i) {
          var a = t.getBoundingClientRect(), dx = before[i].left - a.left, dy = before[i].top - a.top;
          if (!dx && !dy) return;
          t.style.transition = 'none';
          t.style.transform = 'translate(' + dx + 'px, ' + dy + 'px)';
          t._flip = true;
        });
        void self.grid.offsetWidth;
        siblings.forEach(function (t) {
          if (!t._flip) return; t._flip = false;
          t.style.transition = '';
          t.classList.add('is-flipping');
          t.style.transform = '';
          var clear = function () { t.classList.remove('is-flipping'); t.removeEventListener('transitionend', clear); };
          t.addEventListener('transitionend', clear);
          setTimeout(clear, 500);
        });
        if (!self.tiles().length) self.showEmpty();
      };
      tile.addEventListener('animationend', finish, { once: true });
      setTimeout(finish, reduced() ? 200 : 320);
    },
    restoreTile: function (tile, status) {
      this.applyStatus(tile, status);
      tile.classList.remove('ui-leave'); tile._leaving = false;
      if (!tile.isConnected && tile._restore) {
        var p = tile._restore.parent, n = tile._restore.next;
        if (n && n.parentNode === p) p.insertBefore(tile, n); else p.appendChild(tile);
        tile.classList.add('ui-enter');
        var empty = $('[data-assets-empty]'); if (empty) empty.remove();
      }
    },
    showEmpty: function () {
      if ($('[data-assets-empty]')) return;
      var filter = this.grid.dataset.filter, el = document.createElement('div');
      el.className = 'ui-empty as-empty ui-enter'; el.setAttribute('data-assets-empty', '');
      el.innerHTML = filter === 'pending'
        ? '<p class="as-empty-title">All caught up</p><p>Nothing to review here right now.</p>'
        : (filter === 'approved' ? '<p>No approved images yet.</p>'
        : (App.role !== 'admin' ? '<p class="as-empty-title">Nothing sent back</p><p>Images you mark Needs changes wait here while Joust reworks them.</p>' : '<p>Nothing needs changes.</p>'));
      this.grid.parentNode.insertBefore(el, this.grid.nextSibling);
    },

    /* ---------------- live counts (filter chips, series switcher, tab badge) ---------------- */
    adjustCounts: function (from, to) {
      if (from === to) return;
      var bump = function (sel, delta) {
        $$(sel).forEach(function (el) { el.textContent = String(Math.max(0, (parseInt(el.textContent, 10) || 0) + delta)); });
      };
      if (from) bump('[data-count="' + from + '"]', -1);
      if (to)   bump('[data-count="' + to + '"]', 1);
      // Counts that follow the active status filter (Photos · Videos, the series chips) move by "in / out of this filter"
      var type = this.grid && this.grid.dataset.type, filter = this.grid && this.grid.dataset.filter;
      var td = (to === filter ? 1 : 0) - (from === filter ? 1 : 0);
      if (td && (type === 'photos' || type === 'videos')) bump('[data-type-count="' + type + '"]', td);
      // Series switcher: the chip of the series the grid shows counts its images in the active filter
      var key = this.grid && this.grid.dataset.series;
      if (key && td) {
        $$('[data-series-count="' + key + '"]').forEach(function (el) {
          var v = Math.max(0, (parseInt(el.textContent, 10) || 0) + td);
          el.textContent = String(v);
          el.classList.toggle('as-chip-count--pending', filter === 'pending' && v > 0);
        });
      }
      var delta = (to === 'pending' ? 1 : 0) - (from === 'pending' ? 1 : 0);
      if (delta && key) {
        var approveAll = $('[data-action="approve_series"]');
        if (approveAll && (parseInt(($('[data-count="pending"]') || {}).textContent, 10) || 0) === 0) approveAll.hidden = true;
      }
      // (No Library · Tires segment any more — Library and Tires are separate tabs — so only the tab badge below moves.)
      // Tab-bar badge = the viewer's own queue (client: To Review · admin: Needs changes; partials/tabbar.php):
      // the Tires tab (data-tab="tires", collections view) when the company has one, else Assets
      var q = App.queueStatus ? App.queueStatus() : 'pending';
      var qd = (to === q ? 1 : 0) - (from === q ? 1 : 0);
      if (!qd) return;
      var tab = (this.cfg.view === 'collections' && $('.ui-tab[data-tab="tires"]')) || $('.ui-tab[data-tab="assets"]') || $('.ui-tab--assets');
      if (tab && App.bumpTabBadge) App.bumpTabBadge(tab, qd);
    },

    /* ---------------- multi-select: batch Approve (pending / needs changes) + admin "Create post with N" (approved) ---------------- */
    setSelecting: function (on) {
      if (this._busyBatch) return;
      this.selecting = !!on;
      var grid = this.grid, bar = $('[data-assets-selectbar]'), btn = $('[data-assets-select]');
      grid.classList.toggle('is-selecting', this.selecting);
      if (btn) { btn.textContent = this.selecting ? 'Cancel' : 'Select'; btn.setAttribute('aria-pressed', this.selecting ? 'true' : 'false'); }
      if (!this.selecting) this.tiles().forEach(function (t) { t.removeAttribute('aria-pressed'); });
      if (bar) {
        if (this.selecting) { bar.hidden = false; requestAnimationFrame(function () { bar.classList.add('is-visible'); }); }
        else { bar.classList.remove('is-visible'); afterMs(230, function () { if (!assets.selecting) bar.hidden = true; }); }
      }
      this.updateSelection();
    },
    toggleTile: function (tile) {
      // Approved tiles are selectable only where "Create post with N" exists (admin); the client seat selects to approve.
      if (tile.dataset.status === 'approved' && !$('[data-select-post]')) return;
      tile.setAttribute('aria-pressed', tile.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
      this.updateSelection();
    },
    selectedTiles: function () { return this.tiles().filter(function (t) { return t.getAttribute('aria-pressed') === 'true'; }); },
    /** Selected tiles that can still be approved (To Review / Needs changes) and the approved ones (post material). */
    selectedToApprove: function () { return this.selectedTiles().filter(function (t) { return t.dataset.status !== 'approved'; }); },
    selectedApproved: function () { return this.selectedTiles().filter(function (t) { return t.dataset.status === 'approved'; }); },
    updateSelection: function () {
      var n = this.selectedTiles().length, count = $('[data-select-count]'), btn = $('[data-select-approve]'), post = $('[data-select-post]');
      var dl = $('[data-select-download]'), ex = $('[data-select-export]');
      var k = this.selectedToApprove().length, m = this.selectedApproved().length;
      if (count) count.textContent = n === 1 ? '1 selected' : n + ' selected';
      if (btn && !this._busyBatch) { btn.disabled = k === 0; btn.textContent = k > 0 ? 'Approve ' + k : 'Approve'; }
      if (post) { post.disabled = m === 0 || this._busyBatch; post.innerHTML = 'Create post' + (m > 0 ? '<span class="as-sel-n"> with ' + m + '</span>' : ''); post.title = m === 0 ? 'Select approved images to build a post' : ''; }
      if (dl && !this._busyZip) { dl.disabled = m === 0 || dl.getAttribute('data-zip') === '0'; if (dl.getAttribute('data-zip') === '0') dl.title = 'This server can only export the CSV list (32-bit PHP)'; }
      if (ex) ex.disabled = m === 0;
      var rb = $('[data-select-redo]'), mb = $('[data-select-move]'), tb = $('[data-select-trash]');
      if (rb) rb.disabled = n === 0 || this._busyBatch;
      if (mb) mb.disabled = n === 0 || this._busyBatch;
      if (tb) tb.disabled = n === 0 || this._busyBatch;
      // One bar, the actions the grid can use: approved grids offer post / Download / Export, the others Approve
      // (both when the selection mixes them). The client seat only ever has Approve.
      if (post) {
        var approvedGrid = this.grid && this.grid.dataset.filter === 'approved';
        [post, dl, ex].forEach(function (b) { if (b) b.hidden = !(approvedGrid || m > 0); });
        if (btn) btn.hidden = approvedGrid && k === 0;
      }
    },
    /** The approved selection as export refs (tire:<id> / library:<id>), grid order. */
    selectedRefs: function () { return this.selectedApproved().map(function (t) { return t.dataset.kind + ':' + t.dataset.id; }); },
    /** Admin "Download": a zip of the approved selection — export.php scope=selection (start, step until done, then the download). */
    downloadSelected: function (btn) {
      var self = this, refs = this.selectedRefs(), ep = btn.getAttribute('data-endpoint');
      if (!refs.length || this._busyZip || !ep) return;
      this._busyZip = true; btn.disabled = true; btn.setAttribute('aria-busy', 'true');
      var label = $('span', btn), was = label ? label.textContent : '';
      var say = function (t) { if (label) label.textContent = t; };
      var done = function (msg, kind) {
        self._busyZip = false; btn.removeAttribute('aria-busy'); say(was); self.updateSelection();
        if (msg) toast(msg, { kind: kind || 'success', duration: 4000 });
      };
      say('Zipping…');
      App.post(ep, { action: 'start', scope: 'selection', items: refs.join(',') }).then(function (res) {
        if (!res.ok) { done(res.error || 'Could not start the zip', 'error'); return; }
        var job = res.data.job, tries = 0;
        var step = function () {
          App.post(ep, { action: 'step', job: job }).then(function (r) {
            if (!r.ok) { if (r.status === 409 && tries++ < 5) { afterMs(800, step); return; } done(r.error || 'The zip failed', 'error'); return; }
            var d = r.data || {};
            if (d.bytes) say('Zipping… ' + Math.min(99, Math.floor((d.bytes_done || 0) / d.bytes * 100)) + '%');
            if (!d.done) { step(); return; }
            window.location.href = ep + '&action=download&job=' + encodeURIComponent(job);
            done(refs.length === 1 ? 'Downloading 1 file' : 'Downloading ' + refs.length + ' files as one zip');
          });
        };
        step();
      });
    },
    /** Admin "Export": the selection's manifest CSV (tire, series, file name, approval date, comments, Drive link). */
    exportSelected: function (btn) {
      var refs = this.selectedRefs(), ep = btn.getAttribute('data-endpoint');
      if (!refs.length || !ep) return;
      window.location.href = ep + '&action=manifest&scope=selection&items=' + encodeURIComponent(refs.join(','));
      toast('Exporting the list of ' + refs.length + (refs.length === 1 ? ' file' : ' files') + ' (CSV)', { kind: 'success' });
    },
    /** Admin: the approved selection → the New post pop-up (newpost.js), in tap order of the grid. */
    postSelected: function () {
      var refs = this.selectedApproved().map(function (t) { return t.dataset.kind + ':' + t.dataset.id; });
      if (!refs.length || !App.newPost) return;
      this.setSelecting(false);
      App.newPost.open({ preselect: refs.slice(0, 20) });
      if (refs.length > 20) toast('Up to 20 slides per post — the first 20 were added', { kind: 'error' });
    },
    /** One request per item, sequentially, with progress; optimistic per tile with rollback. */
    approveSelected: function () {
      var self = this, tiles = this.selectedToApprove(), btn = $('[data-select-approve]');
      if (!tiles.length || this._busyBatch) return;
      this._busyBatch = true;
      if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
      var i = 0, ok = 0, fail = 0;
      var step = function () {
        if (i >= tiles.length) { finish(); return; }
        var tile = tiles[i++], item = self.tileToItem(tile), prev = item.status;
        if (btn) btn.textContent = 'Approving ' + i + ' of ' + tiles.length + '…';
        tile.setAttribute('aria-pressed', 'false');
        tile.classList.add('is-queued');
        self.applyStatus(tile, 'approved');
        App.post(item.endpoint, { id: item.id, status: 'approved', actor: App.actor }).then(function (res) {
          tile.classList.remove('is-queued');
          if (res.ok) { ok++; self.adjustCounts(prev, 'approved'); if (self.shouldLeave('approved')) self.leaveTile(tile); }
          else { fail++; self.applyStatus(tile, prev); }
          step();
        });
      };
      var finish = function () {
        self._busyBatch = false;
        if (btn) btn.removeAttribute('aria-busy');
        toast(ok + ' approved' + (fail ? ' · ' + fail + ' failed' : ''), { kind: fail ? 'error' : 'success' });
        self.setSelecting(false);
      };
      step();
    }
  };

  /* ================================================================ */
  /* Boot — after app.js (defer order puts this file first)            */
  /* ================================================================ */
  function boot() {
    if (boot._done) return; boot._done = true;
    viewer.init();
    assets.init();
  }
  if (App._inited) boot();
  else document.addEventListener('app:ready', boot);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { if (App._inited) boot(); });
  else if (App._inited) boot();

})(window, document);
