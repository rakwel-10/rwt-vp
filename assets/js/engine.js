/* ==================================================================
   RWT-iDecide - engine

   Loads a funnel definition, walks a visitor through it, and keeps a
   record of how they were sorted. Nothing leaves the browser until
   the visitor submits a capture form; then the whole record goes to
   the CRM in one payload.

   Public surface:
     IDecide.start()            boot from config
     IDecide.record             the live record (also on window for debugging)
   ================================================================== */

(function (window, document) {
  'use strict';

  var CFG = window.IDECIDE_CONFIG || {};
  var B = window.IDecideBlocks;
  var el = B.el;

  var QS = new URLSearchParams(window.location.search);
  var DEBUG_ON = QS.get('debug') === '1';
  var debug = {
    showBuildNotes: DEBUG_ON || !!(CFG.debug && CFG.debug.showBuildNotes),
    showSlideIds: DEBUG_ON || !!(CFG.debug && CFG.debug.showSlideIds),
    validateOnLoad: !!(CFG.debug && CFG.debug.validateOnLoad)
  };

  var funnel = null;
  var root = null;
  var back = null;
  var bg = null;

  /* ==================================================================
     THE RECORD
     Everything the funnel learns about one visitor, in one object.
     Survives a refresh via sessionStorage; cleared when the tab closes.
     ================================================================== */

  var Record = {
    state: null,

    init: function (funnelId) {
      this.key = 'idecide:' + funnelId;
      var saved = null;
      try { saved = JSON.parse(sessionStorage.getItem(this.key)); } catch (e) { /* private mode */ }

      this.state = saved || {
        funnel: funnelId,
        startedAt: new Date().toISOString(),
        identity: {},
        fields: {},
        tags: [],
        path: [],
        choices: [],
        notes: [],
        offer: null,
        entry: {
          referrer: document.referrer || null,
          landing: window.location.href,
          utm: utm()
        }
      };
      this.save();
      return this;
    },

    save: function () {
      try { sessionStorage.setItem(this.key, JSON.stringify(this.state)); } catch (e) { /* ignore */ }
    },

    /* --- path ---------------------------------------------------- */
    visit: function (slideId) {
      var p = this.state.path;
      if (p[p.length - 1] !== slideId) p.push(slideId);
      this.save();
    },

    /* --- tags ---------------------------------------------------- */
    hasTag: function (tag) { return this.state.tags.indexOf(tag) !== -1; },

    addTag: function (tag) {
      if (tag && !this.hasTag(tag)) { this.state.tags.push(tag); this.save(); }
    },

    toggleTag: function (tag) {
      var i = this.state.tags.indexOf(tag);
      if (i === -1) this.state.tags.push(tag); else this.state.tags.splice(i, 1);
      this.save();
      return i === -1;
    },

    /* --- choices ------------------------------------------------- */
    choose: function (slideId, choice) {
      this.state.choices.push({
        slide: slideId,
        label: B.plainText(choice.label),
        to: choice.to || null,
        tag: choice.tag || null,
        at: new Date().toISOString()
      });
      if (choice.tag) this.addTag(choice.tag);
      /* A choice can also record a value, so a later slide knows which
         system or payment path the visitor picked without asking again. */
      if (choice.set) this.fill(choice.set);
      this.save();
    },

    note: function (kind, detail) {
      this.state.notes.push({ kind: kind, detail: detail, at: new Date().toISOString() });
      this.save();
    },

    setOffer: function (offer) {
      this.state.offer = offer;
      this.save();
      /* Anything on screen that names the offer has to follow it. */
      if (this.onChange) this.onChange();
    },

    /* --- identity ------------------------------------------------ */
    fill: function (values) {
      var idKeys = ['firstName', 'lastName', 'email', 'phone', 'mobile'];
      var self = this;
      Object.keys(values).forEach(function (k) {
        if (idKeys.indexOf(k) !== -1) self.state.identity[k] = values[k];
        else self.state.fields[k] = values[k];
      });
      this.save();
    },

    known: function (name) {
      return this.state.identity[name] || this.state.fields[name] || '';
    },

    /* --- handoff ------------------------------------------------- */
    payload: function () {
      var s = this.state;
      var started = new Date(s.startedAt).getTime();
      return {
        funnel: s.funnel,
        funnelName: funnel.meta.name,
        submittedAt: new Date().toISOString(),
        startedAt: s.startedAt,
        durationSeconds: Math.round((Date.now() - started) / 1000),
        identity: s.identity,
        tags: s.tags.slice(),
        offer: s.offer,
        fields: s.fields,
        /* How they were sorted, in order. This is the part a slide
           deck cannot give you and a booking desk actually reads. */
        path: s.path.slice(),
        choices: s.choices.slice(),
        notes: s.notes.slice(),
        entry: s.entry
      };
    },

    handoff: function (formBlock) {
      var body = this.payload();
      body.capturedAt = formBlock.role;
      body.capturedOn = currentId;
      if (formBlock.redirectTo) body.redirectTo = formBlock.redirectTo;

      /* The same facts again as flat text fields, because a GHL
         inbound-webhook workflow maps plain top-level values far more
         reliably than nested objects and arrays. Snake_case so they
         read like GHL's own field names. */
      var id = body.identity || {}, f = body.fields || {}, tags = body.tags || [];
      var PATHS = ['OWNER', 'URGENT', 'INSIDER', 'CURIOUS', 'COLD'];
      var focus = tags.filter(function (t) { return t.indexOf('FOCUS_') === 0; });
      body.first_name = id.firstName || '';
      body.last_name = id.lastName || '';
      body.email = id.email || '';
      body.phone = id.mobile || id.phone || '';
      body.lead_type = tags.filter(function (t) { return PATHS.indexOf(t) !== -1; })[0] || '';
      body.focus = focus.map(function (t) {
        var w = t.slice(6).toLowerCase(); return w.charAt(0).toUpperCase() + w.slice(1);
      }).join(', ');
      body.tags_csv = tags.join(',');
      body.event = formBlock.role === 'redirect' ? 'left_for_ghl'
        : formBlock.role === 'terminal' ? 'exited' : 'form_submitted';
      body.form_slide = currentId || '';
      body.product = (body.offer && (body.offer.name || body.offer.id)) || '';
      body.system = f.system || '';
      body.going_to = formBlock.redirectTo || '';
      body.path_text = (body.path || []).join(' > ');

      var url = (CFG.handoff && CFG.handoff.webhookUrl) || '';

      if (!url) {
        console.groupCollapsed('%c[iDecide] lead ready - no webhook configured', 'color:#9A5527');
        console.log(body);
        console.info('Paste the GoHighLevel webhook URL into config.js -> handoff.webhookUrl to send this.');
        console.groupEnd();
        showPayload(body);
        /* A form marked "requireDelivery" promises the visitor their
           request was received, so with nowhere to send it, it says it
           was not. ?debug=1 lets a reviewer see the confirmation anyway. */
        if (formBlock.requireDelivery && !DEBUG_ON) {
          return Promise.resolve({
            ok: false,
            message: 'Your request could not be sent from this page yet. Please try again later.'
          });
        }
        return Promise.resolve({ ok: true, delivered: false });
      }

      return post(url, body)
        .then(function () { return { ok: true, delivered: true }; })
        .catch(function (err) {
          console.error('[iDecide] handoff failed', err);
          try { sessionStorage.setItem('idecide:pending', JSON.stringify(body)); } catch (e) { /* ignore */ }
          return {
            ok: false,
            message: 'That did not go through. Check your connection and send it again.'
          };
        });
    }
  };

  function post(url, body) {
    var ctrl = new AbortController();
    var ms = (CFG.handoff && CFG.handoff.timeoutMs) || 8000;
    var t = setTimeout(function () { ctrl.abort(); }, ms);

    return fetch(url, {
      method: (CFG.handoff && CFG.handoff.method) || 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
      /* lets the request finish even when the page is leaving for a
         GoHighLevel checkout or calendar */
      keepalive: true,
      signal: ctrl.signal
    }).then(function (res) {
      clearTimeout(t);
      if (!res.ok) throw new Error('HTTP ' + res.status);
      return res;
    }).catch(function (err) {
      clearTimeout(t);
      if (CFG.handoff && CFG.handoff.retry && !post._retried) {
        post._retried = true;
        return post(url, body);
      }
      throw err;
    });
  }

  function utm() {
    var out = {};
    ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'].forEach(function (k) {
      if (QS.get(k)) out[k.replace('utm_', '')] = QS.get(k);
    });
    return out;
  }

  /* ==================================================================
     ROUTING
     Hash routing so the funnel runs from any static host, and so a
     visitor can be sent straight to a branch with a link.
     ================================================================== */

  var currentId = null;

  function idFromHash() {
    var h = window.location.hash.replace(/^#\/?/, '');
    return h || null;
  }

  function navigate(slideId) {
    if (!slideId) return;
    if (idFromHash() === slideId) { render(slideId); return; }
    window.location.hash = '/' + slideId;
  }

  /* ==================================================================
     RENDER
     ================================================================== */

  /* ==================================================================
     REGISTRATION GATE
     Set when the welcome form is submitted; every slide past the
     entry checks it, so a shared or bookmarked #/S5 link still goes
     through the welcome first. Lives in the browser, so it stops
     casual skipping, not someone editing localStorage.
     ================================================================== */
  var REG_KEY = 'idecide:registered';
  var registeredThisPage = false;

  function markRegistered() {
    registeredThisPage = true;
    try { localStorage.setItem(REG_KEY, new Date().toISOString()); } catch (e) { /* private mode */ }
    /* GHL can store the contact a moment after the submit signal, so
       look for it once now and once shortly after. */
    adoptGhlIdentity();
    setTimeout(adoptGhlIdentity, 1500);
  }

  function isRegistered() {
    if (registeredThisPage) return true;
    try { return !!localStorage.getItem(REG_KEY); } catch (e) { return false; }
  }

  function ctx() {
    return { record: Record, navigate: navigate, debug: debug, funnel: funnel, register: markRegistered,
             leave: leaveFor, go: runAction, markDone: markDone, slideId: currentId };
  }

  /* ==================================================================
     SLIDE TRANSITION
     The outgoing slide fades before the incoming one is built, so a
     change of screen reads as a dissolve rather than a cut. The
     surface changes at the top of the fade, so the ground and the
     content cross over together instead of the page snapping from
     cream to dark after the words have gone.
     ================================================================== */
  var LEAVE_MS = 200;
  var renderToken = 0;

  function render(slideId) {
    var slide = funnel.slides[slideId];
    if (!slide) {
      console.warn('[iDecide] no slide "' + slideId + '", falling back to start');
      navigate(funnel.meta.start);
      return;
    }

    if (slide.kind !== 'entry' && slideId !== funnel.meta.start && !isRegistered()) {
      navigate(funnel.meta.start);
      return;
    }

    /* A confirmation screen ("requires": the form slide's id) only shows
       once that form has actually been delivered in this browser tab -
       a bookmarked #/S13r can't claim a request that was never sent. */
    if (slide.requires && !isDone(slide.requires)) {
      navigate(slide.requires);
      return;
    }

    var stage = root.querySelector('.stage');
    var leaving = stage.querySelector('.slide');
    var token = ++renderToken;

    if (!leaving || reduceMotion()) { paint(slideId, slide); return; }

    /* Silence the old slide the instant the visitor moves, not after
       the fade. */
    stopFilms(stage);
    document.body.classList.toggle('is-dark', slide.surface === 'dark');
    stage.classList.add('is-leaving');

    setTimeout(function () {
      /* A faster click started another transition; that one wins. */
      if (token !== renderToken) return;
      stage.classList.remove('is-leaving');
      paint(slideId, slide);
    }, LEAVE_MS);
  }

  /* Stop every film on the slide being left: pause it, and drop its
     source so it stops downloading too. Leaving a film part-way also
     hands the music back - the next film, if any, quiets it again
     when it actually starts. */
  function stopFilms(stage) {
    Array.prototype.forEach.call(stage.querySelectorAll('.slide video'), function (v) {
      try {
        v.pause();
        v.removeAttribute('src');
        v.load();
      } catch (e) { /* already gone */ }
    });
    if (window.Music) window.Music.duck(false);
  }

  function paint(slideId, slide) {
    currentId = slideId;
    Record.visit(slideId);
    document.title = slide.name
      ? slide.name + ' - ' + funnel.meta.name
      : funnel.meta.name;

    var stage = root.querySelector('.stage');
    /* A film plays only while its slide is on screen: stop and unload
       anything still running before the slide is torn down. */
    stopFilms(stage);
    stage.innerHTML = '';
    /* Cleared before blocks render, because a ladder's default selection
       fires an offer change while the new slide is still being built. */
    liveChoices = [];
    outChoices = [];

    /* surface:dark takes the whole page, not just a panel. */
    document.body.classList.toggle('is-dark', slide.surface === 'dark');
    /* the end card's full-screen waves belong to the film that ended */
    Array.prototype.forEach.call(document.querySelectorAll('.endwaves--stage'), function (n) { n.remove(); });

    /* Default layout is two columns: the heading holds the left, and
       everything the visitor reads or touches runs down the right.
       A single stacked column wastes most of a desktop screen. */
    var layout = slide.layout || 'editorial';

    /* hero keeps its film in its own card panel rather than behind
       the whole page, so the page-level background sits this one
       out. */
    if (layout === 'hero') {
      if (bg) { bg.remove(); bg = null; }
      document.body.classList.remove('has-bg');
    } else {
      setBackground(slide.background);
    }

    var article = el('article', 'slide slide--' + layout +
      (slide.wide ? ' slide--wide' : '') +
      (slide.split ? ' slide--split-' + slide.split : '') +
      (slide.display ? ' slide--display' : '') +
      (slide.choicesRow ? ' slide--choices-row' : '') +
      (slide.tilesAcross ? ' slide--tiles-across' : '') +
      (slide.kind === 'entry' ? ' slide--entry' : ''));
    article.setAttribute('aria-labelledby', 'slide-head');
    /* lets the stylesheet adjust one slide without touching its siblings */
    article.dataset.slide = slideId;

    if (debug.showSlideIds) {
      article.appendChild(el('p', 'slideid', slideId + '  ' + (slide.zone || '')));
    }
    if (debug.showBuildNotes && slide.note) {
      var bn = el('div', 'buildnote');
      bn.appendChild(el('b', null, 'Build note'));
      bn.appendChild(document.createTextNode(slide.note));
      article.appendChild(bn);
    }

    /* The room is dark; the page is daylight. Slides that are the room
       wrap their editorial content in the dark surface. */
    var host = article;
    var choiceHost = null;
    var film = null;
    var titleCard = null;
    if (slide.tone === 'room') {
      host = el('div', 'room');
      article.appendChild(host);
    }

    if (slide.eyebrow) {
      var eb = el('p', 'eyebrow' + (slide.eyebrowMark ? ' eyebrow--mark' : ''));
      if (slide.eyebrowMark === 'check') {
        var mk = el('span', 'eyebrow__mark');
        mk.setAttribute('aria-hidden', 'true');
        mk.innerHTML = '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10.5"/><path d="M7.5 12.4l3 3 6-6.4"/></svg>';
        eb.appendChild(mk);
      }
      String(slide.eyebrow).split('\n').forEach(function (line, i) {
        if (i === 0) eb.appendChild(document.createTextNode(line));
        else eb.appendChild(el('span', null, line));
      });
      host.appendChild(eb);
    }

    if (slide.heading) {
      var h = el(slide.kind === 'entry' ? 'h1' : 'h2', 'head');
      /* A heading with a "\n" gets a small kicker line above the full
         size one - the same split the eyebrow uses. The kicker is its
         own block, so only the lines after it need a <br> between them. */
      var headLines = String(slide.heading).split('\n');
      var bodyLines = headLines;
      if (headLines.length > 1 && slide.kicker !== false) {
        var lead = el('span', 'head__lead');
        lead.appendChild(B.richText(headLines[0]));
        h.appendChild(lead);
        bodyLines = headLines.slice(1);
      }
      bodyLines.forEach(function (line, i) {
        if (i > 0) h.appendChild(document.createElement('br'));
        h.appendChild(B.richText(line));
      });
      /* a headline with a long line steps down a size so each line holds */
      var longest = bodyLines.reduce(function (n, line) {
        return Math.max(n, B.plainText(line).length);
      }, 0);
      if (slide.display && longest > 21) h.classList.add('head--long');
      if (slide.display && longest > 26) h.classList.add('head--xlong');
      h.id = 'slide-head';
      host.appendChild(h);
    }

    if (layout === 'hero') {
      /* A card with two panels: the sign-in on one side, the room's
         own photograph filling the other with a caption over it. */
      var content = el('div', 'hero__content');
      var media = el('div', 'hero__media');
      while (host.firstChild) media.appendChild(host.firstChild);
      if (slide.background) media.insertBefore(buildFilm(slide.background), media.firstChild);

      (slide.blocks || []).forEach(function (block) {
        content.appendChild(B.render(block, ctx()));
      });
      liftLogo(content);
      host.appendChild(content);
      host.appendChild(media);

    } else if (layout === 'cinema') {
      /* The film is the whole composition: a title card on black,
         which dissolves into the picture, and the way onward appears
         in the middle once it has played. */
      film = el('div', 'film');
      var eb = host.querySelector('.eyebrow');
      if (eb) {
        titleCard = el('div', 'titlecard');
        titleCard.appendChild(eb);
        if (slide.countdown) {
          var cd = el('div', 'countdown');
          cd.appendChild(el('span', 'countdown__n'));
          titleCard.appendChild(cd);
        }
        film.appendChild(titleCard);
      }
      (slide.blocks || []).forEach(function (block) {
        film.appendChild(B.render(block, ctx()));
      });
      host.appendChild(film);
      choiceHost = film;

    } else {
      /* Editorial: the heading takes the left column and holds it,
         everything else runs down the right. */
      var cols = el('div', 'cols');
      var head = el('div', 'cols__head');
      var body = el('div', 'cols__body');
      while (host.firstChild) head.appendChild(host.firstChild);

      /* "side":"head" keeps a block under the heading in the left
         column - the reassurance under a question, the story beside
         a form - instead of sending it down the right. */
      (slide.blocks || []).forEach(function (block) {
        (block.side === 'head' ? head : body).appendChild(B.render(block, ctx()));
      });

      liftLogo(body);
      cols.appendChild(head);
      cols.appendChild(body);
      host.appendChild(cols);
      /* Actions belong at the foot of the column the visitor is
         reading, not stranded under an empty half of the screen -
         unless "choicesRow" asks for one row across the whole page. */
      choiceHost = slide.choicesRow ? host : body;
    }

    /* Choices sit on whichever surface the slide is using, so a room
       slide keeps its buttons inside the dark panel. */
    if (slide.choices && slide.choices.length) {
      var choices = renderChoices(slideId, slide);
      (choiceHost || host).appendChild(choices);

      /* A film slide holds its choices back until the video finishes,
         so the only thing on screen while it plays is the room. */
      var held = (slide.blocks || []).some(function (b) {
        return b.type === 'video' && b.hold;
      });
      if (held) {
        choices.hidden = true;
        /* Announced rather than focused: stealing focus onto the button
           puts a ring on it that reads as a rendering fault. */
        choices.setAttribute('aria-live', 'polite');
        article.addEventListener('film:end', function () {
          if (window.Music) window.Music.duck(false);
          if (film) {
            film.classList.add('is-ended');
            var screenEl = film.querySelector('.reel__screen') || film;
            if (!screenEl.querySelector('.endwaves')) screenEl.appendChild(endWaves());
            if (!document.querySelector('.endwaves--stage')) {
              var wide = endWaves();
              wide.classList.add('endwaves--stage');
              document.body.insertBefore(wide, document.body.firstChild);
            }
          }
          choices.hidden = false;
          choices.classList.add('choices--revealed');
        }, { once: true });

        /* Skip is the same as pressing the slide's main button: the
           film stops and the visitor moves straight on. */
        var next = slide.choices.filter(function (c) { return c.to && c.weight === 'primary'; })[0] ||
                   slide.choices.filter(function (c) { return c.to; })[0];
        if (next) {
          article.addEventListener('film:skip', function (e) {
            e.preventDefault();
            Record.note('skipped', slideId + ' film');
            Record.choose(slideId, next);
            navigate(next.to);
          }, { once: true });
        }
      }
    }

    /* The company disclaimer the compliance team requires, set once
       and reused rather than a block type - it always sits under
       whatever the visitor just pressed, never among the content
       above it. */
    if (slide.disclaimer) {
      (choiceHost || host).appendChild(el('p', 'disclaimer', slide.disclaimer));
    }
    /* a closing line under everything - the Lounge's address */
    if (slide.footer) {
      (choiceHost || host).appendChild(el('p', 'slide__footer', slide.footer));
    }

    stage.appendChild(article);
    if (back) back.hidden = Record.state.path.length < 2;

    /* Nothing plays until the title card has had its moment. Run this
       after the slide is in the document, so the browser has a
       starting style to fade from. */
    var reel = article.querySelector('.reel');
    if (reel) rollFilm(film, titleCard, reel, slide.countdown || 0);
    window.scrollTo(0, 0);

    var focusTarget = article.querySelector('.head') || article;
    focusTarget.setAttribute('tabindex', '-1');
    focusTarget.focus({ preventScroll: true });
  }

  /* Choice labels may reference what the visitor has already picked:
     "Start {offer}" becomes "Start Vita Restore". Unresolved tokens
     fall back to a neutral word rather than printing braces. */
  function fill(text) {
    if (!text || text.indexOf('{') === -1) return text;
    var s = Record.state;
    return text
      .replace(/\{offer\}/g, s.offer ? s.offer.name : 'your membership')
      .replace(/\{offerPrice\}/g, s.offer ? '$' + s.offer.price.toLocaleString('en-US') : '')
      .replace(/\{system\}/g, s.fields.system || 'your system')
      .replace(/\{firstName\}/g, s.identity.firstName || 'there');
  }

  /* Choices whose text references a token are re-filled whenever the
     thing they reference changes, so a CTA never names a stale offer. */
  var liveChoices = [];
  var outChoices = [];

  Record.onChange = function () {
    liveChoices.forEach(function (o) {
      o.text.firstChild.nodeValue = fill(o.choice.label);
      if (o.note) o.note.textContent = fill(o.choice.note);
    });
    outChoices.forEach(markOut);
  };

  function markOut(o) {
    var live = !!ghlUrl(o.choice.link);
    o.btn.classList.toggle('choice--out', live);
    o.arrow.hidden = !live;
  }

  /* The end card's ground: wide, slow light waves drifting across the
     frame behind the button. Each wave is drawn twice its visible
     width with a period that divides the visible width, so sliding it
     left by half loops without a seam. */
  function endWaves() {
    var NS = 'http://www.w3.org/2000/svg';
    var host = document.createElement('div');
    host.className = 'endwaves';
    host.setAttribute('aria-hidden', 'true');
    var waves = [
      // [amplitude, period, second amplitude, second period, y, stroke width, class]
      [46, 1200, 14, 400, 50, 1.4, 'w1'],
      [34, 600, 18, 1200, 46, 1, 'w2'],
      [58, 1200, 10, 300, 55, 2.2, 'w3'],
      [26, 400, 22, 1200, 52, .8, 'w4'],
      [70, 1200, 16, 600, 48, 14, 'w5']
    ];
    waves.forEach(function (w, i) {
      var svg = document.createElementNS(NS, 'svg');
      svg.setAttribute('viewBox', '0 0 2400 200');
      svg.setAttribute('preserveAspectRatio', 'none');
      svg.setAttribute('class', 'endwave endwave--' + w[6]);
      var d = '', phase = i * 1.3;
      for (var x = 0; x <= 2400; x += 12) {
        var y = 100 + w[0] * Math.sin(2 * Math.PI * x / w[1] + phase) +
                      w[2] * Math.sin(2 * Math.PI * x / w[3] + phase * 2);
        d += (x ? 'L' : 'M') + x + ' ' + y.toFixed(1);
      }
      var path = document.createElementNS(NS, 'path');
      path.setAttribute('d', d);
      path.setAttribute('fill', 'none');
      path.setAttribute('stroke-width', w[5]);
      path.setAttribute('vector-effect', 'non-scaling-stroke');
      svg.appendChild(path);
      svg.style.top = (w[4] - 22) + '%';
      host.appendChild(svg);
    });
    host.appendChild(Object.assign(document.createElement('span'), { className: 'endwaves__halo' }));
    return host;
  }

  function renderChoices(slideId, slide) {
    var wrap = el('div', 'choices');
    /* How many there are decides whether they sit two, three or four
       across. Exits are pulled out of the count - they always get
       their own line. */
    /* "quiet" and "link" are text links, not plates - they never count
       toward the row and always take a line of their own. */
    var acting = slide.choices.filter(function (c) {
      var w = c.weight || 'secondary';
      return w !== 'quiet' && w !== 'link';
    });
    wrap.dataset.count = acting.length;
    wrap.dataset.longest = acting.reduce(function (n, c) {
      return Math.max(n, B.plainText(c.label).length);
    }, 0) > 42 ? 'long' : 'short';

    slide.choices.forEach(function (c, i) {
      var weight = c.weight || 'secondary';
      var terminal = !c.to;
      var btn = el('button', 'choice choice--' + weight + (terminal ? ' choice--end' : ''));
      btn.type = 'button';
      /* drives the staggered entrance */
      btn.style.setProperty('--i', i);

      var text = el('span', 'choice__text');
      text.appendChild(B.richText(fill(c.label)));
      var note = c.note ? el('span', 'choice__note', fill(c.note)) : null;
      if (note) text.appendChild(note);
      if (/\{/.test(c.label) || (c.note && /\{/.test(c.note))) {
        liveChoices.push({ choice: c, text: text, note: note });
      }
      btn.appendChild(text);

      /* A choice that goes on to another slide gets a trailing arrow
         plate - the out-link ones already carry their own mark below. */
      if (weight !== 'quiet' && c.to && !c.link) {
        var onward = el('span', 'choice__arrow' + (weight === 'link' ? ' choice__arrow--bare' : ''), '→');
        onward.setAttribute('aria-hidden', 'true');
        btn.appendChild(onward);
      }

      /* Number keys still select, but nothing on the button says so -
         the keycaps were clutter on a page that is mostly buttons. */
      if (weight !== 'quiet' && i < 9) {
        btn.setAttribute('aria-keyshortcuts', String(i + 1));
      }

      /* A button that leaves for GoHighLevel says so - but only once its
         link is actually filled in; until then it is an ordinary button. */
      if (c.link) {
        var arrow = el('span', 'choice__out', '↗');
        arrow.setAttribute('aria-hidden', 'true');
        text.insertBefore(arrow, note);
        var out = { choice: c, btn: btn, arrow: arrow };
        markOut(out);
        /* "offer" follows the price ladder, so re-check on every pick */
        if (c.link === 'offer') outChoices.push(out);
      }

      btn.addEventListener('click', function () {
        commit(wrap, btn, function () {
          Record.choose(slideId, c);
          if (c.link && goToGhl(c)) return;
          if (c.to) navigate(c.to);
          else endHere(btn, c);
        });
      });

      wrap.appendChild(btn);
    });

    return wrap;
  }

  /* A mark belongs above the words, whatever order the JSON put the
     blocks in - it is a letterhead, not a paragraph. */
  function liftLogo(column) {
    var mark = column.querySelector('.logo');
    if (mark && column.firstChild !== mark) column.insertBefore(mark, column.firstChild);
  }

  /* ==================================================================
     BACKGROUND FILM
     A slide can put a film behind the whole page - the sign-in does.
     Muted and looping, because that is the only kind of autoplay a
     browser allows unasked, and it carries no sound worth hearing.
     ================================================================== */
  /* A background is either a film or a still, built as a free-standing
     node - the caller decides whether it sits fixed behind the whole
     page or inside a card panel of its own, like hero's media side
     does. Both kinds sit under the same scrim, so a slide can swap
     one for the other without anything else knowing the difference. */
  function buildFilm(spec) {
    var src = (spec && (spec.video || spec.image)) || null;
    if (!src) return null;
    var isFilm = !!(spec && spec.video);

    var node = el('div', 'bg' + (isFilm ? '' : ' bg--still'));
    node.dataset.src = src;
    node.setAttribute('aria-hidden', 'true');

    var media;
    if (isFilm) {
      media = document.createElement('video');
      media.className = 'bg__video';
      media.muted = true;
      media.loop = true;
      media.autoplay = true;
      media.playsInline = true;
      media.preload = 'auto';
      media.addEventListener('loadeddata', function () { node.classList.add('is-ready'); });
    } else {
      media = document.createElement('img');
      media.className = 'bg__still';
      media.alt = '';
      media.decoding = 'async';
      media.addEventListener('load', function () { node.classList.add('is-ready'); });
    }
    /* Fade it up only once there is something to show, so the page
       never flashes an empty black rectangle. */
    media.src = src;

    node.appendChild(media);
    node.appendChild(el('span', 'bg__scrim'));

    if (isFilm) {
      var p = media.play();
      if (p && p.catch) p.catch(function () { /* a still frame is fine */ });
    } else if (media.complete) {
      /* Served from cache: the load event already went by. */
      node.classList.add('is-ready');
    }
    return node;
  }

  function setBackground(spec) {
    var src = (spec && (spec.video || spec.image)) || null;

    if (!src) {
      if (bg) { bg.remove(); bg = null; }
      document.body.classList.remove('has-bg');
      return;
    }
    /* Consecutive slides often share a background. Leaving it alone
       means no reload and no flash between them. */
    if (bg && bg.dataset.src === src) return;
    if (bg) bg.remove();

    bg = buildFilm(spec);
    document.body.insertBefore(bg, document.body.firstChild);
    document.body.classList.add('has-bg');
  }

  /* ==================================================================
     THE TITLE CARD
     Black, then a line of type in the middle of it, then a slow
     dissolve into the picture. The card is the slide's eyebrow at
     display size - the same words, given the screen.
     ================================================================== */
  function rollFilm(film, card, reel, count) {
    var rolled = false;
    var timers = [];

    function roll() {
      if (rolled) return;
      rolled = true;
      timers.forEach(clearTimeout);
      /* The visitor left during the countdown: the slide is gone, so
         its film must not start playing off-screen. */
      if (!reel.isConnected) return;
      if (film) {
        film.classList.remove('is-carding');
        film.classList.add('is-rolling');
      }
      if (window.Music) window.Music.duck(true);
      reel.dispatchEvent(new CustomEvent('film:start'));
    }

    if (!film || !card) { roll(); return; }

    /* A forced reflow rather than requestAnimationFrame: rAF can be
       starved in a headless or background tab, and the card would then
       appear with no fade at all. */
    void film.offsetWidth;
    film.classList.add('is-carding');

    card.addEventListener('click', roll);

    var numeral = card.querySelector('.countdown__n');
    if (!count || !numeral || reduceMotion()) {
      /* No count, or the visitor asked for less motion: read the line,
         then go. */
      timers.push(setTimeout(roll, reduceMotion() ? 1100 : 2400));
      return;
    }

    /* Three, two, one, and the room arrives. 900ms a beat reads as
       seconds without making anyone wait a literal three of them. */
    var n = count;
    function beat() {
      if (n < 1) { roll(); return; }
      numeral.textContent = String(n);
      numeral.classList.remove('is-tick');
      void numeral.offsetWidth;
      numeral.classList.add('is-tick');
      n--;
      timers.push(setTimeout(beat, 900));
    }
    timers.push(setTimeout(beat, 700));
  }

  /* Confirm the pick, then hand over to the slide dissolve. Kept
     short because the fade that follows it is another 200ms, and the
     two together are what the visitor feels as the wait. */
  function commit(wrap, btn, done) {
    if (reduceMotion()) { done(); return; }
    wrap.classList.add('choices--committed');
    btn.classList.add('is-chosen');
    setTimeout(done, 120);
  }

  function reduceMotion() {
    return window.matchMedia &&
      window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  }

  /* ==================================================================
     KEYBOARD
     A sorting funnel is a keyboard product: number keys pick, arrows
     move between plates, Enter commits, Backspace goes back.
     ================================================================== */

  function onKey(e) {
    if (e.metaKey || e.ctrlKey || e.altKey) return;

    var typing = /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName) ||
      e.target.isContentEditable;

    if (e.key === 'Backspace' && !typing) { e.preventDefault(); goBack(); return; }
    if (typing) return;

    var plates = [].slice.call(document.querySelectorAll('.choices:not([hidden]) .choice:not(.choice--end)'));
    if (!plates.length) return;

    if (/^[1-9]$/.test(e.key)) {
      var pick = plates[Number(e.key) - 1];
      if (pick) { e.preventDefault(); pick.click(); }
      return;
    }

    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      var at = plates.indexOf(document.activeElement);
      var next = e.key === 'ArrowDown'
        ? (at + 1) % plates.length
        : (at <= 0 ? plates.length - 1 : at - 1);
      plates[next].focus();
    }
  }

  /* ==================================================================
     GOHIGHLEVEL PAGES
     A choice with "link" leaves the funnel for a GHL checkout or
     calendar (config.js -> ghl). "offer" means whichever product the
     price ladder has selected, "call" the calendar, and anything else
     is a fixed offer id. A blank link resolves to nothing, and the
     button falls back to its "to" - the on-page form it always had.
     ================================================================== */

  function ghlUrl(link) {
    var g = CFG.ghl || {};
    if (link === 'call') return g.call || '';
    var id = link === 'offer' ? (Record.state.offer && Record.state.offer.id) : link;
    return (id && g.checkout && g.checkout[id]) || '';
  }

  /* The welcome form is a GHL iframe, so the funnel never sees what was
     typed into it. But GHL's own form_embed.js, running on this page,
     saves the submitted contact in this page's localStorage under "_ud"
     (it does so on the "set-sticky-contacts" message). Read it back so
     checkouts and the calendar open pre-filled. Key names vary across
     GHL versions, so match loosely; anything unrecognised is ignored. */
  function identityFromGhl() {
    var raw;
    try { raw = localStorage.getItem('_ud'); } catch (e) { return null; }
    if (!raw) return null;
    var d;
    try { d = JSON.parse(raw); } catch (e) { return null; }
    if (d && typeof d.value !== 'undefined' && typeof d.expiry === 'number') d = d.value;
    if (typeof d === 'string') { try { d = JSON.parse(d); } catch (e) { return null; } }
    if (!d || typeof d !== 'object') return null;
    var flat = {};
    Object.keys(d).forEach(function (k) {
      if (typeof d[k] === 'string') flat[k.toLowerCase().replace(/[^a-z]/g, '')] = d[k].trim();
    });
    var pick = function () {
      for (var i = 0; i < arguments.length; i++) if (flat[arguments[i]]) return flat[arguments[i]];
      return '';
    };
    var out = {
      firstName: pick('firstname', 'first'),
      lastName: pick('lastname', 'last'),
      email: pick('email', 'emailaddress'),
      phone: pick('phone', 'phonenumber', 'mobile')
    };
    var full = pick('fullname', 'name');
    if (full && !out.firstName) {
      var parts = full.split(/\s+/);
      out.firstName = parts.shift();
      if (!out.lastName) out.lastName = parts.join(' ');
    }
    Object.keys(out).forEach(function (k) { if (!out[k]) delete out[k]; });
    return Object.keys(out).length ? out : null;
  }

  function adoptGhlIdentity() {
    var g = identityFromGhl();
    if (!g) return;
    var have = Record.state.identity, add = {};
    Object.keys(g).forEach(function (k) { if (!have[k]) add[k] = g[k]; });
    if (Object.keys(add).length) Record.fill(add);
  }

  function withParams(base) {
    var url;
    try { url = new URL(base, window.location.href); } catch (e) { return base; }
    var add = function (k, v) { if (v && !url.searchParams.has(k)) url.searchParams.set(k, v); };

    if (!CFG.ghl || CFG.ghl.prefill !== false) {
      adoptGhlIdentity();
      var id = Record.state.identity;
      add('first_name', id.firstName);
      add('last_name', id.lastName);
      add('email', id.email);
      add('phone', id.mobile || id.phone);
    }
    ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'].forEach(function (k) {
      add(k, QS.get(k));
    });
    return url.toString();
  }

  function goToGhl(choice) {
    var base = ghlUrl(choice.link);
    if (!base) return false;
    var dest = withParams(base);

    /* The lead goes to GHL first, so the path, tags and product are on
       the contact even if they walk away from the checkout. */
    Record.handoff({ role: 'redirect', redirectTo: dest });

    if (DEBUG_ON) {
      /* In debug, stop short so the payload and URL can be read. */
      console.info('[iDecide] would open', dest);
      var panel = document.querySelector('.payload') || el('div', 'payload');
      var go = el('a', null, 'Continue to GoHighLevel: ' + dest);
      go.href = dest;
      panel.insertBefore(go, panel.firstChild);
      if (!panel.parentNode) document.body.appendChild(panel);
      Array.prototype.forEach.call(document.querySelectorAll('.choices--committed'), function (w) {
        w.classList.remove('choices--committed');
        Array.prototype.forEach.call(w.querySelectorAll('.is-chosen'), function (b) {
          b.classList.remove('is-chosen');
        });
      });
      return true;
    }

    window.location.assign(dest);
    return true;
  }

  /* --- completed forms, per tab ---------------------------------- */
  function markDone(slideId) {
    try { sessionStorage.setItem('idecide:done:' + slideId, '1'); } catch (e) { /* private mode */ }
  }
  function isDone(slideId) {
    try { return !!sessionStorage.getItem('idecide:done:' + slideId); } catch (e) { return false; }
  }

  /* A product button inside a block (a membership card, a pass
     column): record which product it is, then leave for that
     product's own page from config.js -> ghl.checkout. Returns false
     when no page is configured, so the caller can fall back. */
  function leaveFor(link, offer) {
    if (offer) Record.setOffer(offer);
    return goToGhl({ link: link });
  }

  /* One shape for every action a block can carry:
       { "to": "S10" }            another slide
       { "link": "pack-3" }       a product page from config.js
       { "href": "https://..." }  a fixed outside address */
  function runAction(a) {
    if (!a) return;
    if (a.link && leaveFor(a.link, a.offer)) return;
    if (a.href) {
      Record.note('left-for', a.href);
      window.location.assign(withParams(a.href));
      return;
    }
    if (a.to) navigate(a.to);
  }

  function goBack() {
    if (Record.state.path.length > 1) window.history.back();
  }

  function endHere(btn, choice) {
    var wrap = btn.closest('.choices');
    var msg = el('div', 'done');
    msg.setAttribute('tabindex', '-1');
    msg.appendChild(el('h2', 'head', choice.endHeading || 'Noted.'));
    msg.appendChild(el('p', 'prose',
      choice.endText || 'Nothing else will arrive from us unless you ask for it.'));
    wrap.replaceWith(msg);
    msg.focus();

    if (choice.handoff !== false) {
      Record.handoff({ role: 'terminal' });
    }
  }

  /* ==================================================================
     VALIDATOR
     A hand-edited JSON file will eventually point somewhere that does
     not exist. This says so in the console at load, with names.
     ================================================================== */

  function validateFunnel(f) {
    var ids = Object.keys(f.slides);
    var problems = [];
    var reached = {};
    reached[f.meta.start] = true;

    ids.forEach(function (id) {
      var s = f.slides[id];
      var outs = (s.choices || []).map(function (c) { return c.to; });

      (s.blocks || []).forEach(function (b) {
        if (b.then) outs.push(b.then);
        if (b.advanceTo) outs.push(b.advanceTo);
        if (b.skip && b.skip.to) outs.push(b.skip.to);
        if (b.done && b.done.to) outs.push(b.done.to);
        if (b.done && b.done.slide) outs.push(b.done.slide);
        if (b.action && b.action.to) outs.push(b.action.to);
      });

      outs.forEach(function (to) {
        if (!to) return;
        reached[to] = true;
        if (!f.slides[to]) problems.push(id + ' points to "' + to + '", which does not exist');
      });

      /* A "link" must name something config.js -> ghl knows about,
         or a typo would quietly fall back to the on-page form forever. */
      (s.choices || []).forEach(function (c) {
        if (!c.link || c.link === 'offer' || c.link === 'call') return;
        var known = CFG.ghl && CFG.ghl.checkout &&
          Object.prototype.hasOwnProperty.call(CFG.ghl.checkout, c.link);
        if (!known) problems.push(id + ' links to "' + c.link + '", which is not in config.js -> ghl.checkout');
      });

      var hasForm = (s.blocks || []).some(function (b) {
        return b.type === 'form' || (b.action && (b.action.href || b.action.link));
      });
      if (!outs.filter(Boolean).length && !(s.choices || []).length && !hasForm) {
        problems.push(id + ' is a dead end: no choices, no form, nowhere to go');
      }
    });

    /* "parked": true marks a slide that is written but deliberately
       not wired up yet. It should not be reported as an orphan. */
    var orphans = ids.filter(function (id) {
      return !reached[id] && !f.slides[id].parked;
    });

    if (problems.length || orphans.length) {
      console.group('%c[iDecide] funnel check', 'color:#9A5527;font-weight:600');
      problems.forEach(function (p) { console.warn(p); });
      if (orphans.length) console.warn('Unreachable: ' + orphans.join(', '));
      console.groupEnd();
    } else {
      console.log('%c[iDecide] funnel check passed - ' + ids.length + ' slides, no dead ends',
        'color:#4E6F66');
    }
  }

  /* ==================================================================
     DEBUG PAYLOAD DRAWER
     ================================================================== */

  function showPayload(body) {
    if (!debug.showBuildNotes && !DEBUG_ON) return;
    var old = document.querySelector('.payload');
    if (old) old.remove();

    var d = el('div', 'payload');
    d.appendChild(el('b', null, 'Payload held in the browser - no webhook set'));
    var close = el('button', null, 'Close');
    close.type = 'button';
    close.addEventListener('click', function () { d.remove(); });
    d.appendChild(close);
    var pre = el('pre', null, JSON.stringify(body, null, 2));
    d.appendChild(pre);
    document.body.appendChild(d);
  }

  /* ==================================================================
     BOOT
     ================================================================== */

  function boot(f) {
    funnel = f;

    if (f.theme) {
      Object.keys(f.theme).forEach(function (k) {
        document.documentElement.style.setProperty('--' + k, f.theme[k]);
      });
    }

    Record.init(f.meta.id);
    if (debug.validateOnLoad) validateFunnel(f);

    /* No rail, no step markers, no progress bar. The visitor is never
       shown where they are in the funnel - only one quiet way back,
       which stays faint until you go looking for it. */
    root = el('div', 'app');

    /* Slow light moving behind the dark screens. Two layers drifting
       at different rates so it never repeats visibly, and it is only
       painted while a dark slide is up. */
    var aurora = el('div', 'aurora');
    aurora.setAttribute('aria-hidden', 'true');
    aurora.appendChild(el('span', 'aurora__a'));
    aurora.appendChild(el('span', 'aurora__b'));

    back = el('button', 'back');
    back.type = 'button';
    back.hidden = true;
    back.setAttribute('aria-label', 'Back one step');
    back.title = 'Back  (Backspace)';
    back.innerHTML = '<svg width="15" height="15" viewBox="0 0 15 15" aria-hidden="true">' +
      '<path d="M9.5 2 4 7.5 9.5 13" fill="none" stroke="currentColor" stroke-width="1.5" ' +
      'stroke-linecap="round" stroke-linejoin="round"/></svg>';
    back.addEventListener('click', goBack);
    root.appendChild(back);

    root.appendChild(el('main', 'stage'));
    document.addEventListener('keydown', onKey);

    document.body.innerHTML = '';
    document.body.appendChild(aurora);
    document.body.appendChild(root);

    /* Music lives outside the stage so it survives every slide
       change; it must never restart when the page moves on. */
    if (window.Music) window.Music.mount(f.music);

    /* The legal line lives outside the stage for the same reason:
       it must read on every slide without being part of any one of
       them. Three static pages, not funnel slides - ad platforms and
       payment processors expect to find them without clicking
       through a quiz first. */
    var legal = el('nav', 'legal');
    legal.setAttribute('aria-label', 'Legal');
    var legalYear = el('span', 'legal__copy', '© ' + new Date().getFullYear() + ' Radiant Wave Lounge');
    legal.appendChild(legalYear);
    [
      ['privacy.html', 'Privacy Policy'],
      ['terms.html', 'Terms & Conditions'],
      ['refund.html', 'Refund Policy']
    ].forEach(function (pair, i) {
      legal.appendChild(el('span', 'legal__sep', '·'));
      var a = el('a', null, pair[1]);
      a.href = pair[0];
      legal.appendChild(a);
    });
    document.body.appendChild(legal);

    window.addEventListener('hashchange', function () {
      render(idFromHash() || f.meta.start);
    });

    /* Back from a GoHighLevel page can restore this page from the
       back-forward cache with its buttons still locked mid-commit.
       Paint the slide fresh so they work again. */
    window.addEventListener('pageshow', function (e) {
      if (e.persisted) render(idFromHash() || f.meta.start);
    });

    /* Resuming a session lands on the last slide, not the welcome. */
    var startAt = idFromHash();
    if (!startAt) {
      var p = Record.state.path;
      startAt = p.length ? p[p.length - 1] : f.meta.start;
    }
    navigate(startAt);
    render(startAt);
  }

  function bootFailed(err) {
    var wrap = el('div', 'boot');
    wrap.appendChild(el('h1', null, 'The funnel did not load'));
    wrap.appendChild(B.paragraphs(
      'index.html loads data/funnel.js, which sets window.FUNNEL. Either that ' +
      'file is missing, or a hand edit left it with a syntax error.\n\n' + err
    ));
    wrap.appendChild(B.paragraphs(
      'Open the browser console for the line number, or run  node --check ' +
      'data/funnel.js  to find it.'
    ));
    document.body.innerHTML = '';
    document.body.appendChild(wrap);
  }

  window.IDecide = {
    record: Record,
    register: markRegistered,
    start: function () {
      /* A GHL form's "redirect after submit" can land the funnel inside
         the form's own iframe. Same site as the parent, so hand the
         destination to the real page and stop. */
      if (window.top !== window.self) {
        try {
          if (window.top.location.origin === window.location.origin) {
            markRegistered();
            if (window.top.IDecide) window.top.IDecide.register();
            window.top.location.hash = window.location.hash || '#/S1';
            return;
          }
        } catch (e) { /* cross-origin parent: carry on as normal */ }
      }

      /* data/funnel.js assigns window.FUNNEL with a plain <script> tag,
         which is what lets the whole thing run from a file:// URL. The
         fetch path stays as a fallback for anyone who would rather keep
         the funnel as a .json file and serve it over http. */
      if (window.FUNNEL) {
        try { boot(window.FUNNEL); }
        catch (err) { bootFailed(err.message || String(err)); }
        return;
      }
      if (!CFG.funnel) {
        bootFailed('No funnel found. data/funnel.js should set window.FUNNEL.');
        return;
      }
      fetch(CFG.funnel, { cache: 'no-store' })
        .then(function (r) {
          if (!r.ok) throw new Error('HTTP ' + r.status);
          return r.json();
        })
        .then(boot)
        .catch(function (err) { bootFailed(err.message || String(err)); });
    }
  };

})(window, document);
