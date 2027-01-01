/* eslint-disable */
/**
 * The paginator (#1072, first half). Runs INSIDE the page, before
 * `page.pdf()` is called.
 *
 * WHY THIS EXISTS AT ALL
 *
 * Chrome paginates a flowing document perfectly well on its own. What it does
 * not do is tell anyone where it put things: it implements no
 * `target-counter()`, and no DOM API reports which printed page an element
 * landed on. So a contents list of the form "Table 34 …… 78" cannot be
 * produced from a document Chrome paginated, because the 78 is not knowable
 * from inside the document.
 *
 * The two ways out are to render twice and recover the numbers from the first
 * pass, or to take pagination away from Chrome so the numbers are known by
 * construction. This file is the second. It measures every unit of content
 * once, packs the units into explicit page boxes itself, and therefore KNOWS
 * which page each anchor is on before a single byte of PDF exists. Chrome
 * then prints one PDF page per box, because each box is exactly the physical
 * page size and carries `break-after: page`.
 *
 * The measured comparison against the two-pass alternative — including how
 * wrong the usual `offsetTop / pageHeight` estimate turns out to be — is in
 * the pull request for #1072 and in docs/wiki/Document-Render-Service.md.
 *
 * WHAT IT GUARANTEES
 *
 *   - `window.__FLOW_RESULT__.pageCount` is the exact number of PDF pages.
 *   - `window.__FLOW_RESULT__.anchors[id]` is the 1-based page each numbered
 *     table, figure and heading is on, in the SAME numbering the front matter
 *     prints — because both are read from the same record.
 *   - `window.__FLOW_RESULT__.overflow` lists any page whose content box was
 *     overrun. It must be empty; a non-empty list means a unit was placed
 *     somewhere it does not fit and the page numbers after it are suspect.
 */
(function () {
  'use strict';

  var doc = window.__FLOW_DOC__;
  var bidi = window.__flowBidi;

  /* Vertical slack, in px, tolerated when deciding whether a unit fits.
   * Sub-pixel layout rounding routinely leaves a unit 0.02px over the line;
   * treating that as an overflow would move the last line of most pages. */
  var FIT_EPSILON = 0.75;

  /* Minimum space that must remain below a heading for it to stay on the
   * page: roughly two body lines. A heading alone at the foot of a page is
   * the single most obvious sign of a document nobody paginated on purpose. */
  var HEADING_KEEP_MM = 14;

  /* The room a row that may break across pages needs to start on one: its
   * padding and two lines of an 11pt answer (WHIT-1708). */
  var SPLIT_START_MM = 13;

  /* Orphan/widow control for split paragraphs, in lines. */
  var MIN_LINES = 2;

  /* The front-matter length depends on the page numbers it prints, and those
   * page numbers depend on the front-matter length. The loop converges in two
   * or three passes; this is the guard against a pathological oscillation
   * (a list that is exactly one line from a page boundary). */
  var MAX_FRONT_MATTER_PASSES = 8;

  var state = {
    pxPerMm: 96 / 25.4,
    contentWidthPx: 0,
    contentHeightPx: 0,
    anchorPage: Object.create(null),
    problems: [],
    /** Body pages before the first pageBreak (`coverPages`). */
    coverEnd: null,
    frontMatterPasses: 0,
  };

  /* ---------------------------------------------------------------- utils */

  function bottomOf(el) {
    return el.getBoundingClientRect().bottom;
  }

  function mmToPx(value) {
    return value * state.pxPerMm;
  }

  function measurePxPerMm() {
    var probe = document.createElement('div');
    probe.style.cssText = 'position:absolute;visibility:hidden;width:100mm;height:0';
    document.body.appendChild(probe);
    var width = probe.getBoundingClientRect().width;
    probe.parentNode.removeChild(probe);
    return width > 0 ? width / 100 : 96 / 25.4;
  }

  function fillTokens(template, values) {
    return String(template === null || template === undefined ? '' : template).replace(
      /\{\{\s*([a-zA-Z]+)\s*\}\}/g,
      function (_all, key) {
        // Own keys only: `{{constructor}}` must not print Object's source.
        if (!Object.prototype.hasOwnProperty.call(values, key)) {
          return '';
        }
        return values[key] === undefined || values[key] === null ? '' : String(values[key]);
      }
    );
  }

  /* --------------------------------------------------------- page factory */

  var pagesRoot = document.getElementById('flow-pages');

  /** The height of a page's content box: the cover may have its own margins. */
  function heightPx(cover) {
    return cover && doc.coverMargin
      ? mmToPx(doc.page.heightMm - doc.coverMargin.top - doc.coverMargin.bottom)
      : state.contentHeightPx;
  }

  function createPage(cover) {
    var page = document.createElement('div');
    page.className = 'flow-page';
    var content = document.createElement('div');
    content.className = 'flow-page-content';
    if (cover && doc.coverMargin) {
      content.style.top = doc.coverMargin.top + 'mm';
      content.style.height = heightPx(true) + 'px';
    }
    page.appendChild(content);
    return { el: page, content: content };
  }

  /* --------------------------------------------------------- fragmenting */

  /**
   * Pack `units` (an ordered array of already-laid-out top-level elements)
   * into page boxes appended to `host`.
   *
   * Every element is MOVED, never cloned, so the measurement made in the
   * off-screen source column — which is exactly the content-box width — is the
   * measurement that applies once the element is in a page.
   *
   * @returns {Array} the page records created.
   */
  function paginate(units, host) {
    var pages = [];
    var current = null;
    var contentTop = 0;
    var limit = 0;

    /** Still on the cover: before the body's first page break. */
    function onCover() {
      return doc.coverPages > 0 && host.id === 'flow-body-pages' && state.coverEnd === null;
    }

    /** The first body page can start higher than the others (page.firstTopMm). */
    function startsHigher() {
      return doc.page.firstTop !== undefined && host.id === 'flow-body-pages' && pages.length === 1 && !(onCover() && doc.coverMargin);
    }

    function pageHeightPx() {
      return startsHigher() ? mmToPx(doc.page.heightMm - doc.page.firstTop - doc.page.margin.bottom) : heightPx(onCover());
    }

    function openPage() {
      current = createPage(onCover());
      host.appendChild(current.el);
      pages.push(current);
      if (startsHigher()) {
        current.content.style.top = doc.page.firstTop + 'mm';
        current.content.style.height = pageHeightPx() + 'px';
      }
      contentTop = current.content.getBoundingClientRect().top;
      limit = contentTop + pageHeightPx();
    }

    /* A per-block layout hint (#1186), read off the unit the HTML emitted.
     * Attributes rather than CSS because THIS function decides pages: it
     * measures every unit and packs the boxes itself, so `break-inside: avoid`
     * is advice Chromium is never asked for. */
    function hint(el, name) {
      return !!(el && el.getAttribute && el.getAttribute(name) === '1');
    }

    /** Whether a unit just placed fits, or can start here and go on overleaf. */
    function fitsHere(el) {
      if (bottomOf(el) <= limit + FIT_EPSILON) {
        return true;
      }
      if (!hint(el, 'data-flow-splits') || el.getBoundingClientRect().top + mmToPx(SPLIT_START_MM) > limit) {
        return false;
      }
      // Whether enough of it stays here is only known by trying it on a copy.
      var parent = el.parentNode;
      var copy = el.cloneNode(true);
      parent.removeChild(el);
      var starts = splitRow(copy, parent, limit, false) !== null;
      if (starts) {
        parent.removeChild(copy);
      }
      parent.appendChild(el);
      return starts;
    }

    openPage();

    var queue = units.slice();
    var index = 0;

    /* A heading of a `keepChain` never stays behind alone (WHIT-1827). A chain
     * taller than a page is placed unit by unit, and the unit under its
     * heading may then ask for the next page on its own. */
    function chainHeading(el) {
      return hint(el, 'data-keep-chain') && el.getAttribute('data-flow-unit') === 'heading';
    }

    /** Whether nothing but such headings is on the page above `el` (null: at all). */
    function leadsPage(el) {
      for (var n = current.content.firstChild; n && n !== el; n = n.nextSibling) {
        if (!chainHeading(n)) {
          return false;
        }
      }
      return true;
    }

    /** The next page, for the unit at `index`, with the headings right above it. */
    function openPageWithHeadings() {
      while (index > 0 && queue[index - 1] === current.content.lastChild && chainHeading(queue[index - 1])) {
        index -= 1;
        current.content.removeChild(queue[index]);
      }
      openPage();
    }
    /* Units of a `keepChain` whose place is decided, with its first one. */
    var settled = [];
    var guard = 0;
    var guardCeiling = queue.length * 40 + 20000;

    while (index < queue.length) {
      guard += 1;
      if (guard > guardCeiling) {
        // Something is not shrinking. Stop rather than hang the render: the
        // overflow report below turns this into a loud failure upstream.
        state.problems.push({ page: pages.length, reason: 'fragmentation did not converge' });
        break;
      }

      var node = queue[index];

      if (node.getAttribute && node.getAttribute('data-flow-unit') === 'pageBreak') {
        index += 1;
        // Where the cover ends: the pages filled before the first break.
        if (host.id === 'flow-body-pages' && state.coverEnd === null) {
          state.coverEnd = current.content.firstChild ? pages.length : pages.length - 1;
        }
        if (current.content.firstChild) {
          openPage();
        }
        continue;
      }

      /* "Start this block on a new page." No `continue`: the page is opened
       * and the SAME unit is then placed on it. Opening a page that is already
       * empty would emit a blank one, so a block asking to start a page it is
       * already starting costs nothing. */
      if (hint(node, 'data-break-before') && current.content.firstChild) {
        openPage();
      }

      /* FP.8: a long answer that runs onto a new page repeats its question's
       * number and text with "continued" above it (engine need 6). The line
       * was built in html.js and rides on each of the answer's paragraphs. */
      if (!current.content.firstChild && node.getAttribute && node.getAttribute('data-flow-continued')) {
        var carry = document.createElement('div');
        carry.className = 'ff ff-q-carry';
        carry.setAttribute('data-flow-unit', 'formContinued');
        carry.innerHTML = node.getAttribute('data-flow-continued');
        // A word the caller did not send: the document's own (labels.continued).
        Array.prototype.forEach.call(carry.querySelectorAll('[data-flow-label]'), function (el) {
          el.textContent = (doc.labels && doc.labels[el.getAttribute('data-flow-label')]) || '';
        });
        current.content.appendChild(carry);
      }

      current.content.appendChild(node);
      var overflows = bottomOf(node) > limit + FIT_EPSILON;
      /* Taller than a whole page (WHIT-1370): moving it to the next page
       * cannot help, so "keep together" gives way and it is split where it
       * stands. Measured now, while it is in a page box. */
      var tallerThanPage = overflows && node.getBoundingClientRect().height > pageHeightPx() + FIT_EPSILON;

      if (!overflows) {
        if (node.getAttribute && node.getAttribute('data-flow-unit') === 'heading') {
          var remaining = limit - bottomOf(node);
          var isLastUnit = index === queue.length - 1;
          if (!isLastUnit && remaining < mmToPx(HEADING_KEEP_MM) && current.content.firstChild !== node) {
            // A heading that fits but leaves no room for anything under it
            // belongs at the top of the next page, with its section.
            current.content.removeChild(node);
            openPage();
            continue;
          }
        }
        /* WHIT-1826: "these print together" (keepChain). keepWithNext below
         * ties two units, so in a chain of three the first could stay behind.
         * Here the first one asks for the whole chain: it goes on one page,
         * or, when no page holds it, each unit falls back to the rules below. */
        if (hint(node, 'data-keep-chain') && settled.indexOf(node) === -1) {
          var chain = [];
          for (var k = index; hint(queue[k], 'data-keep-chain') && k + 1 < queue.length; k += 1) {
            if (queue[k + 1].getAttribute('data-flow-unit') === 'pageBreak') {
              break;
            }
            chain.push(queue[k + 1]);
          }
          chain.forEach(function (el) {
            current.content.appendChild(el);
          });
          var chainEnd = chain.length > 0 ? bottomOf(chain[chain.length - 1]) : bottomOf(node);
          var chainHeight = chainEnd - node.getBoundingClientRect().top;
          chain.forEach(function (el) {
            current.content.removeChild(el);
          });
          if (chainEnd > limit + FIT_EPSILON && chainHeight <= pageHeightPx() + FIT_EPSILON && !leadsPage(node)) {
            current.content.removeChild(node);
            openPageWithHeadings();
            continue;
          }
          settled = settled.concat(node, chain);
        }

        /* "Keep this with what follows." The heading rule above is the fixed
         * version of this — two body lines of room — and this is the authored
         * one: the NEXT unit is measured for real rather than approximated,
         * because "keep this heading with its table" is a promise about a
         * table, whose height nothing can guess.
         *
         * The unit is only moved when it is not alone on the page. A block that
         * is first and whose successor still will not fit cannot be helped by
         * another page break, and moving it would loop forever. */
        if (hint(node, 'data-keep-with-next') && index + 1 < queue.length) {
          var follower = queue[index + 1];
          var followerIsBreak =
            follower.getAttribute && follower.getAttribute('data-flow-unit') === 'pageBreak';
          if (!followerIsBreak) {
            current.content.appendChild(follower);
            var followerFits = fitsHere(follower);
            /* WHIT-1708: on a paper form a section, its question and the
             * answer chain: the whole chain has to have a place here, or its
             * first link moves and takes the rest along. */
            var chained = [follower];
            for (var c = index + 1; hint(node, 'data-flow-chain') && followerFits && c + 1 < queue.length && hint(queue[c], 'data-flow-chain'); c += 1) {
              current.content.appendChild(queue[c + 1]);
              chained.push(queue[c + 1]);
              followerFits = fitsHere(queue[c + 1]);
            }
            chained.forEach(function (el) {
              current.content.removeChild(el);
            });
            if (!followerFits && !leadsPage(node)) {
              current.content.removeChild(node);
              openPageWithHeadings();
              continue;
            }
          }
        }

        index += 1;
        continue;
      }

      current.content.removeChild(node);

      /* "Only if there is room" (onlyIfFits): a closing line such as "End of
       * questions" is worth printing under the last block and never worth a
       * page of its own, so what does not fit is left out. */
      if (hint(node, 'data-only-if-fits') && current.content.firstChild) {
        index += 1;
        continue;
      }

      // A "continued" line alone on the page counts as an empty page.
      var only = current.content.firstChild;
      var isFirstOnPage = !only || (only === current.content.lastChild && only.getAttribute && only.getAttribute('data-flow-unit') === 'formContinued');
      var tail = null;

      /* "Do not let a page break fall inside this." The unit moves whole to the
       * next page instead of being split. If it is already alone on the page
       * and still does not fit, the block below places it anyway and records
       * the overflow — a promise that cannot be kept is reported rather than
       * quietly broken. */
      var unitType = node.getAttribute ? node.getAttribute('data-flow-unit') : null;
      /* A unit that cannot be placed whole on ANY page is never refused for
       * its height alone (WHIT-1370): it splits between its items, or, when a
       * single item is taller than what is left, inside that item's text. */
      var underHeadings = !isFirstOnPage && leadsPage(null);
      var mustSplit = tallerThanPage || isFirstOnPage || underHeadings;
      if (!hint(node, 'data-keep-together') || mustSplit) {
        if (unitType === 'columns') {
          tail = splitColumns(node, current.content, limit, isFirstOnPage || underHeadings);
        } else if (hint(node, 'data-flow-splits')) {
          tail = splitRow(node, current.content, limit, isFirstOnPage);
        } else if (unitType === 'paragraph') {
          tail = splitParagraph(node, current.content, limit, mustSplit);
        } else if (unitType === 'table') {
          tail = splitTable(node, current.content, limit, mustSplit);
        } else if (mustSplit) {
          tail = splitItems(node, current.content, limit, isFirstOnPage);
        }
      }

      if (tail) {
        // `node` (the head) is now placed on the current page; continue with
        // the tail on a fresh page.
        queue[index] = tail;
        openPage();
        continue;
      }

      if (isFirstOnPage) {
        // Taller than a whole content box and not splittable: place it anyway
        // and record the overflow rather than looping forever. The caller
        // treats a non-empty overflow list as a failed render.
        current.content.appendChild(node);
        scaleFigureToFit(node, limit - contentTop);
        scaleImagesToFit(node, limit);
        if (bottomOf(node) > limit + FIT_EPSILON) {
          state.problems.push({
            page: pages.length,
            reason: 'unit taller than the content box',
            // The document's to fix (WHIT-674): shorten or split this unit.
            kind: 'content',
            unit: node.getAttribute ? node.getAttribute('data-flow-unit') : null,
            anchor: node.getAttribute ? node.getAttribute('data-anchor') : null,
          });
        }
        index += 1;
        continue;
      }

      if (underHeadings) {
        openPage();
      } else {
        openPageWithHeadings();
      }
    }

    return pages;
  }

  /**
   * Split a paragraph at a LINE boundary so that the head fits above `limit`.
   *
   * The head is left appended to `container`; the tail (a clone of the same
   * element carrying the remaining inline content) is returned, or null when
   * the paragraph cannot be split usefully — too few lines fit, or too few
   * would be left over, which is the orphan/widow rule.
   */
  function splitParagraph(node, container, limit, mustSplit) {
    container.appendChild(node);

    var probe = document.createRange();
    probe.selectNodeContents(node);
    var lines = Array.prototype.filter.call(probe.getClientRects(), function (r) {
      return r.height > 0.5;
    });
    /* Orphan and widow control is a nicety; a paragraph that has to split
     * (it fits no page whole) keeps one line rather than none (WHIT-1370). */
    var minLines = mustSplit ? 1 : MIN_LINES;

    if (lines.length < minLines * 2) {
      container.removeChild(node);
      return null;
    }

    var kept = 0;
    for (var i = 0; i < lines.length; i += 1) {
      if (lines[i].bottom <= limit + FIT_EPSILON) {
        kept = i + 1;
      } else {
        break;
      }
    }

    if (kept < minLines || lines.length - kept < minLines) {
      container.removeChild(node);
      return null;
    }

    var cut = findOffsetForLine(node, kept, limit);
    if (cut === null) {
      container.removeChild(node);
      return null;
    }

    var range = document.createRange();
    range.setStart(node, 0);
    range.setEnd(cut.node, cut.offset);
    var headContent = range.extractContents();

    var head = node.cloneNode(false);
    head.appendChild(headContent);
    head.setAttribute('data-flow-split', 'head');
    node.setAttribute('data-flow-split', 'tail');
    container.replaceChild(head, node);

    if (head.getBoundingClientRect().bottom > limit + FIT_EPSILON) {
      // The split did not actually help (it can't normally happen, but a
      // float or a tall inline could). Put the paragraph back whole.
      container.replaceChild(node, head);
      while (head.firstChild) {
        node.insertBefore(head.firstChild, node.firstChild);
      }
      node.removeAttribute('data-flow-split');
      container.removeChild(node);
      return null;
    }

    if (!node.textContent.replace(/\s+/g, '')) {
      return null;
    }
    return node;
  }

  /**
   * Find the (text node, offset) at which line `lineCount` ends.
   *
   * Binary search over the paragraph's flattened character offsets: the
   * bounding rectangle of the prefix range ends at the bottom of whatever
   * line the prefix currently reaches, so the largest prefix whose bottom is
   * still above `limit` ends on the last line that fits.
   */
  function findOffsetForLine(node, lineCount, limit) {
    var texts = [];
    var total = 0;
    var walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT, null);
    var textNode = walker.nextNode();
    while (textNode) {
      texts.push({ node: textNode, start: total, length: textNode.data.length });
      total += textNode.data.length;
      textNode = walker.nextNode();
    }
    if (total === 0) {
      return null;
    }

    function locate(globalOffset) {
      for (var i = 0; i < texts.length; i += 1) {
        if (globalOffset <= texts[i].start + texts[i].length) {
          return { node: texts[i].node, offset: globalOffset - texts[i].start };
        }
      }
      var last = texts[texts.length - 1];
      return { node: last.node, offset: last.length };
    }

    var range = document.createRange();
    function prefixBottom(globalOffset) {
      var at = locate(globalOffset);
      range.setStart(node, 0);
      range.setEnd(at.node, at.offset);
      var rect = range.getBoundingClientRect();
      return rect.height === 0 ? -Infinity : rect.bottom;
    }

    var low = 1;
    var high = total;
    var best = 0;
    while (low <= high) {
      var mid = (low + high) >> 1;
      if (prefixBottom(mid) <= limit + FIT_EPSILON) {
        best = mid;
        low = mid + 1;
      } else {
        high = mid - 1;
      }
    }
    if (best <= 0 || best >= total) {
      return null;
    }

    // Prefer a whitespace boundary so the break does not fall mid-word. Only
    // look back a short distance: a single unbroken token longer than that is
    // better broken than pushed to the next page.
    var flat = texts
      .map(function (t) {
        return t.node.data;
      })
      .join('');
    var cut = best;
    for (var back = 0; back < 40 && cut > 1; back += 1) {
      if (/\s/.test(flat.charAt(cut - 1))) {
        break;
      }
      cut -= 1;
    }
    if (cut <= 1) {
      cut = best;
    }

    return locate(cut);
  }

  /**
   * Split a table figure between rows, repeating the header row on the
   * continuation and marking its caption as continued. The anchor stays on
   * the head, which is where the front-matter entry should point.
   */
  function splitTable(node, container, limit, mustSplit) {
    container.appendChild(node);
    var snapshot = node.cloneNode(true);
    // A row cut at the limit can still run over by its cells' padding and
    // rules; the cut is made again that much higher (WHIT-1370).
    var shrink = 0;
    for (var attempt = 0; attempt < 4; attempt += 1) {
      var outcome = trySplitTable(node, limit, mustSplit, limit - shrink);
      if (outcome && outcome.tail) {
        return outcome.tail;
      }
      restoreFrom(node, snapshot);
      if (!outcome || !mustSplit || !outcome.rowSplit) {
        break;
      }
      shrink += outcome.over + 1;
    }
    container.removeChild(node);
    return null;
  }

  /** One try at splitTable. {tail} on success, {over, rowSplit} when the head
   * still runs over, null when there is no place to split. */
  function trySplitTable(node, limit, mustSplit, cellLimit) {
    var table = node.querySelector('table');
    var tbody = table ? table.querySelector('tbody') : null;
    if (!tbody || tbody.rows.length < (mustSplit ? 1 : 2)) {
      return null;
    }

    var rows = Array.prototype.slice.call(tbody.rows);
    var kept = 0;
    for (var i = 0; i < rows.length; i += 1) {
      if (rows[i].getBoundingClientRect().bottom <= limit + FIT_EPSILON) {
        kept = i + 1;
      } else {
        break;
      }
    }

    /* One row taller than what is left of a page that has to take it: the
     * row's cells split at a line, each cell's rest continuing in a copy of
     * the row on the next page (WHIT-1370). */
    var rowSplit = false;
    if (kept < rows.length && mustSplit) {
      var rowTail = splitTextCells(rows[kept], cellLimit);
      if (rowTail) {
        rows[kept].parentNode.insertBefore(rowTail, rows[kept].nextSibling);
        rows = Array.prototype.slice.call(tbody.rows);
        kept += 1;
        rowSplit = true;
      }
    }

    if (kept < 1 || kept >= rows.length) {
      return null;
    }

    var tail = node.cloneNode(false);
    tail.removeAttribute('data-anchor');
    tail.setAttribute('data-flow-split', 'tail');

    var caption = node.querySelector('figcaption');
    if (caption) {
      var contCaption = document.createElement('figcaption');
      contCaption.className = caption.className;
      var label = caption.querySelector('.flow-caption-label');
      contCaption.innerHTML =
        '<span class="flow-caption-label">' +
        (label ? label.innerHTML : '') +
        '</span> <span class="flow-caption-continued">' +
        bidi.escapeHtml(doc.labels.continued || '') +
        '</span>';
      tail.appendChild(contCaption);
    }

    var tailTable = document.createElement('table');
    var thead = table.querySelector('thead');
    if (thead) {
      tailTable.appendChild(thead.cloneNode(true));
    }
    var tailBody = document.createElement('tbody');
    for (var j = kept; j < rows.length; j += 1) {
      tailBody.appendChild(rows[j]);
    }
    tailTable.appendChild(tailBody);
    tail.appendChild(tailTable);

    var over = bottomOf(node) - limit;
    if (over > FIT_EPSILON) {
      // Removing the rows was not enough (an enormous caption, say): the
      // caller puts the table back as it was.
      return { over: over, rowSplit: rowSplit };
    }

    return { tail: tail };
  }

  /** Put `node` back exactly as `snapshot` (a deep copy) was, keeping the
   * element itself: the caller still holds it. */
  function restoreFrom(node, snapshot) {
    var copy = snapshot.cloneNode(true);
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
    while (copy.firstChild) {
      node.appendChild(copy.firstChild);
    }
    Array.prototype.slice.call(node.attributes).forEach(function (a) {
      node.removeAttribute(a.name);
    });
    Array.prototype.forEach.call(copy.attributes, function (a) {
      node.setAttribute(a.name, a.value);
    });
  }

  /* ----------------------------------------------- splitting any unit */

  /** The unit's own split points (`data-flow-item`), in document order: not
   * those of a unit nested inside it. */
  function ownItems(node) {
    return Array.prototype.filter.call(node.querySelectorAll('[data-flow-item]'), function (el) {
      var owner = el.parentNode;
      while (owner && owner !== node) {
        if (owner.getAttribute && owner.getAttribute('data-flow-unit')) {
          return false;
        }
        owner = owner.parentNode;
      }
      return owner === node;
    });
  }

  /** The child-index path from `root` down to `el`. */
  function pathTo(root, el) {
    var path = [];
    while (el && el !== root) {
      path.unshift(Array.prototype.indexOf.call(el.parentNode.childNodes, el));
      el = el.parentNode;
    }
    return path;
  }

  function follow(root, path) {
    var el = root;
    for (var i = 0; i < path.length; i += 1) {
      el = el.childNodes[path[i]];
    }
    return el;
  }

  /**
   * Cut `node` just before `item`: `node` keeps everything above it and a copy
   * of `node` (returned) takes the item and everything after it. Whatever sits
   * before the item in the copy is dropped, except a part marked
   * `data-flow-repeat` (a table's header row, a grid's column heads), which
   * prints again, and a part marked `data-flow-slot`, which is kept empty so a
   * two-column row keeps its columns.
   */
  function cutBefore(node, item) {
    var path = pathTo(node, item);
    var tail = node.cloneNode(true);
    var el = item;
    while (el !== node) {
      while (el.nextSibling) {
        el.parentNode.removeChild(el.nextSibling);
      }
      var up = el.parentNode;
      if (el === item) {
        up.removeChild(el);
      }
      el = up;
    }
    var copy = follow(tail, path);
    while (copy !== tail) {
      var sibling = copy.previousSibling;
      while (sibling) {
        var before = sibling.previousSibling;
        if (sibling.nodeType === 1 && sibling.getAttribute('data-flow-repeat') === '1') {
          // printed again on the continuation
        } else if (sibling.nodeType === 1 && sibling.getAttribute('data-flow-slot') === '1') {
          sibling.innerHTML = '';
        } else {
          sibling.parentNode.removeChild(sibling);
        }
        sibling = before;
      }
      copy = copy.parentNode;
    }
    tail.removeAttribute('data-anchor');
    tail.setAttribute('data-flow-split', 'tail');
    node.setAttribute('data-flow-split', 'head');
    // The question's "continued" line rides on the continuation only (FP.8).
    var carry = node.getAttribute('data-flow-tail-continued');
    if (carry) {
      tail.setAttribute('data-flow-continued', carry);
    }
    return tail;
  }

  /**
   * Split a unit that cannot be placed whole (WHIT-1370) between its items:
   * a question's Yes / No rows, options, facts or table rows, a list's items,
   * a fields panel's fields, approvals. The head, with as many items as fit,
   * is left in `container`; the rest is returned as a copy of the unit.
   *
   * When not even the first item fits and the unit is the first thing on its
   * page (there is no better page to wait for), that item's own text splits.
   *
   * Null when nothing useful fits here: the caller then moves the unit to a
   * fresh page, or, if it is already on one, places it and reports it.
   */
  function splitItems(node, container, limit, firstOnPage) {
    container.appendChild(node);
    var items = ownItems(node);
    if (items.length === 0) {
      container.removeChild(node);
      return null;
    }

    var over = items.length;
    for (var i = 0; i < items.length; i += 1) {
      if (items[i].getBoundingClientRect().bottom > limit + FIT_EPSILON) {
        over = i;
        break;
      }
    }

    // Cut before the first item that does not fit, or, when the items all fit
    // and only what follows them does not, before the last one; step back an
    // item at a time while the head (with its padding and rules) still runs over.
    var snapshot = node.cloneNode(true);
    for (var k = Math.min(over, items.length - 1); k >= 1; k -= 1) {
      var tail = cutBefore(node, ownItems(node)[k]);
      if (bottomOf(node) <= limit + FIT_EPSILON) {
        return tail;
      }
      restoreFrom(node, snapshot);
    }

    if (firstOnPage || node.getBoundingClientRect().height > state.contentHeightPx + FIT_EPSILON) {
      // Not even the first item fits under the unit's head: its text splits,
      // the cut moved up by however much padding and rules still ran over.
      var shrink = 0;
      for (var attempt = 0; attempt < 4; attempt += 1) {
        var first = ownItems(node)[0];
        var rest = first ? splitTextCells(first, limit - shrink) : null;
        if (!rest) {
          break;
        }
        rest.setAttribute('data-flow-item', '1');
        first.parentNode.insertBefore(rest, first.nextSibling);
        var tail2 = cutBefore(node, rest);
        var overBy = bottomOf(node) - limit;
        if (overBy <= FIT_EPSILON) {
          return tail2;
        }
        restoreFrom(node, snapshot);
        shrink += overBy + 1;
      }
    }

    container.removeChild(node);
    return null;
  }

  /**
   * Split two columns where the page ends: each keeps the blocks and lines that
   * fit, and its rest goes to the same column of a copy, returned. The inner
   * blocks split by the rules they have on a page of their own.
   *
   * `alone`: no page holds more of it than this one, so every column keeps
   * something. Otherwise, when one of them can keep nothing here, null: the
   * columns start together on the next page.
   */
  function splitColumns(node, container, limit, alone) {
    container.appendChild(node);
    var snapshot = node.cloneNode(true);
    var tail = node.cloneNode(false);
    tail.setAttribute('data-flow-split', 'tail');
    var moved = false;
    var stuck = false;

    Array.prototype.slice.call(node.children).forEach(function (column) {
      var rest = column.cloneNode(false);
      tail.appendChild(rest);
      var units = Array.prototype.slice.call(column.children);
      units.forEach(function (unit) {
        column.removeChild(unit);
      });
      var over = false;
      units.forEach(function (unit) {
        if (over) {
          rest.appendChild(unit);
          return;
        }
        column.appendChild(unit);
        var only = alone && column.firstElementChild === unit;
        if (bottomOf(unit) > limit + FIT_EPSILON && only) {
          scaleFigureToFit(unit, limit - unit.getBoundingClientRect().top);
          if (!unit.querySelector('[data-flow-item], table')) {
            scaleImagesToFit(unit, limit);
          }
        }
        if (bottomOf(unit) <= limit + FIT_EPSILON) {
          return;
        }
        column.removeChild(unit);
        over = true;
        var cut = splitInColumn(unit, column, limit, alone);
        if (cut) {
          rest.appendChild(cut);
        } else if (only) {
          // Nothing can shorten it: it stays, and the page reports it.
          column.appendChild(unit);
        } else {
          rest.appendChild(unit);
        }
      });
      // A heading stays with the text under it.
      var last = column.lastElementChild;
      while (rest.firstChild && last && !(alone && column.children.length === 1)
        && (last.getAttribute('data-flow-unit') === 'heading' || last.getAttribute('data-keep-with-next') === '1')) {
        rest.insertBefore(last, rest.firstChild);
        last = column.lastElementChild;
      }
      if (rest.firstChild) {
        moved = true;
        stuck = stuck || !column.firstElementChild;
      }
    });

    if (moved && (alone || !stuck)) {
      node.setAttribute('data-flow-split', 'head');
      return tail;
    }
    if (moved) {
      restoreFrom(node, snapshot);
    }
    container.removeChild(node);
    return null;
  }

  function splitInColumn(unit, column, limit, alone) {
    var type = unit.getAttribute('data-flow-unit');
    if (type === 'paragraph') {
      return splitParagraph(unit, column, limit, false) || (alone ? splitParagraph(unit, column, limit, true) : null);
    }
    if (type === 'table') {
      return splitTable(unit, column, limit, false) || (alone ? splitTable(unit, column, limit, true) : null);
    }
    return alone ? splitItems(unit, column, limit, true) : null;
  }

  /** How many lines of text an element shows. */
  function lineCount(el) {
    var range = document.createRange();
    range.selectNodeContents(el);
    var tops = [];
    Array.prototype.forEach.call(range.getClientRects(), function (r) {
      var seen = tops.some(function (top) {
        return Math.abs(top - r.top) < r.height / 2;
      });
      if (r.height > 0.5 && !seen) {
        tops.push(r.top);
      }
    });
    return tops.length;
  }

  /**
   * Split a grid row (WHIT-1708) where the page ends, cell by cell: each cell
   * keeps the paragraphs and lines that fit and the rest goes to the same
   * column of a copy of the row, returned. A label is not printed twice.
   * Two lines at least stay on each side, unless the row has a page to itself.
   */
  function splitRow(node, container, limit, alone) {
    container.appendChild(node);
    var snapshot = node.cloneNode(true);
    var minLines = alone ? 1 : MIN_LINES;
    // The row's own padding and border sit under its last line.
    var shrink = 6;
    for (var attempt = 0; attempt < 5; attempt += 1) {
      var tail = node.cloneNode(false);
      var kept = false;
      var moved = false;
      Array.prototype.slice.call(node.children).forEach(function (cell) {
        var copy = cell.cloneNode(false);
        tail.appendChild(copy);
        var items = Array.prototype.slice.call(cell.querySelectorAll('[data-flow-item]'));
        if (items.length === 0) {
          return;
        }
        var host = items[0].parentNode;
        var target = host === cell ? copy : copy.appendChild(host.cloneNode(false));
        var over = false;
        items.forEach(function (item) {
          if (over) {
            target.appendChild(item);
          } else if (item.getBoundingClientRect().bottom <= limit - shrink) {
            kept = true;
          } else {
            over = true;
            moved = true;
            var lines = lineCount(item);
            var whole = item.cloneNode(true);
            var rest = lines >= minLines * 2 ? splitTextCells(item, limit - shrink) : null;
            if (rest && lineCount(item) >= minLines && lines - lineCount(item) >= minLines) {
              rest.setAttribute('data-flow-item', '1');
              target.appendChild(rest);
              kept = true;
            } else {
              item.parentNode.removeChild(item);
              target.appendChild(whole);
            }
          }
        });
      });
      var overBy = bottomOf(node) - limit;
      if (kept && moved && overBy <= FIT_EPSILON) {
        tail.setAttribute('data-flow-split', 'tail');
        node.setAttribute('data-flow-split', 'head');
        var carry = node.getAttribute('data-flow-tail-continued');
        if (carry) {
          tail.setAttribute('data-flow-continued', carry);
        }
        return tail;
      }
      restoreFrom(node, snapshot);
      if (!kept) {
        break;
      }
      shrink += Math.max(overBy, 0) + 1;
    }
    container.removeChild(node);
    return null;
  }

  /**
   * Where the text of `cell` crosses `limit`: {all: true} when it all fits,
   * null when none of it does, else the (text node, offset) to cut at,
   * moved back to a space so a word is not broken.
   */
  function textCut(cell, limit) {
    var texts = [];
    var total = 0;
    var walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT, null);
    var textNode = walker.nextNode();
    while (textNode) {
      texts.push({ node: textNode, start: total, length: textNode.data.length });
      total += textNode.data.length;
      textNode = walker.nextNode();
    }
    if (total === 0) {
      return { all: true };
    }
    function locate(offset) {
      for (var i = 0; i < texts.length; i += 1) {
        if (offset <= texts[i].start + texts[i].length) {
          return { node: texts[i].node, offset: offset - texts[i].start };
        }
      }
      var last = texts[texts.length - 1];
      return { node: last.node, offset: last.length };
    }
    var range = document.createRange();
    function fits(offset) {
      var at = locate(offset);
      range.setStart(cell, 0);
      range.setEnd(at.node, at.offset);
      var rects = Array.prototype.filter.call(range.getClientRects(), function (r) {
        return r.height > 0.5;
      });
      if (rects.length === 0) {
        return true;
      }
      return rects[rects.length - 1].bottom <= limit + FIT_EPSILON;
    }
    if (fits(total)) {
      return { all: true };
    }
    var low = 1;
    var high = total;
    var best = 0;
    while (low <= high) {
      var mid = (low + high) >> 1;
      if (fits(mid)) {
        best = mid;
        low = mid + 1;
      } else {
        high = mid - 1;
      }
    }
    if (best <= 0) {
      return null;
    }
    var flat = texts
      .map(function (t) {
        return t.node.data;
      })
      .join('');
    var cut = best;
    for (var back = 0; back < 40 && cut > 1; back += 1) {
      if (/\s/.test(flat.charAt(cut - 1))) {
        break;
      }
      cut -= 1;
    }
    if (cut <= 1) {
      cut = best;
    }
    return locate(cut);
  }

  /**
   * Split one item's text at `limit`: a table row cell by cell (each cell
   * keeps what fits and its rest goes to the same column of a copy of the
   * row), anything else as one cell. The item keeps the head; the copy with
   * the rest is returned, or null when no cell has anything that fits.
   */
  function splitTextCells(item, limit) {
    var cells = item.tagName === 'TR' ? Array.prototype.slice.call(item.cells) : [item];
    var cuts = [];
    var anyKept = false;
    var anyRest = false;
    for (var i = 0; i < cells.length; i += 1) {
      var cut = textCut(cells[i], limit);
      cuts.push(cut);
      if (cut === null) {
        anyRest = true;
      } else if (cut.all) {
        anyKept = true;
      } else {
        anyKept = true;
        anyRest = true;
      }
    }
    if (!anyKept || !anyRest) {
      return null;
    }
    var rest = item.cloneNode(false);
    rest.setAttribute('data-flow-split', 'tail');
    for (var j = 0; j < cells.length; j += 1) {
      var target = item.tagName === 'TR' ? cells[j].cloneNode(false) : rest;
      var range = document.createRange();
      if (cuts[j] === null) {
        range.selectNodeContents(cells[j]);
      } else if (!cuts[j].all) {
        range.setStart(cuts[j].node, cuts[j].offset);
        range.setEnd(cells[j], cells[j].childNodes.length);
      } else {
        range = null;
      }
      if (range) {
        target.appendChild(range.extractContents());
      }
      if (target !== rest) {
        rest.appendChild(target);
      }
    }
    return rest;
  }

  /** Shrink the tallest image in a unit placed alone on a page and still too
   * tall (a signature, a logo, an embedded picture) so the unit fits. */
  function scaleImagesToFit(node, limit) {
    var excess = bottomOf(node) - limit;
    if (excess <= FIT_EPSILON || !node.querySelectorAll) {
      return;
    }
    var tallest = null;
    var tallestHeight = 0;
    Array.prototype.forEach.call(node.querySelectorAll('img, svg'), function (el) {
      var h = el.getBoundingClientRect().height;
      if (h > tallestHeight) {
        tallest = el;
        tallestHeight = h;
      }
    });
    if (!tallest || tallestHeight - excess < 20) {
      return;
    }
    var target = tallestHeight - excess - 2;
    tallest.style.height = target + 'px';
    tallest.style.maxHeight = target + 'px';
    tallest.style.width = 'auto';
    tallest.style.maxWidth = '100%';
    tallest.style.objectFit = 'contain';
  }

  /** Shrink an oversized figure so it fits one content box, rather than
   * letting it be clipped by the page box. */
  function scaleFigureToFit(node, availablePx) {
    if (!node.getAttribute || node.getAttribute('data-flow-unit') !== 'figure') {
      return;
    }
    var frame = node.querySelector('.flow-figure-image');
    if (!frame) {
      return;
    }
    var excess = node.getBoundingClientRect().height - availablePx;
    if (excess <= 0) {
      return;
    }
    var frameHeight = frame.getBoundingClientRect().height;
    var target = Math.max(20, frameHeight - excess - 2);
    frame.style.height = target + 'px';
  }

  /* ----------------------------------------------------- cross-references */

  /** Record, for every anchored element now inside `pages`, which page it is
   * on. `offset` is how many pages precede this run. */
  function recordAnchors(pages, offset) {
    for (var i = 0; i < pages.length; i += 1) {
      var anchored = pages[i].el.querySelectorAll('[data-anchor]');
      for (var j = 0; j < anchored.length; j += 1) {
        var id = anchored[j].getAttribute('data-anchor');
        if (state.anchorPage[id] === undefined) {
          state.anchorPage[id] = offset + i + 1;
        }
      }
    }
  }

  function tocEntryHtml(entry, pageNumber, level) {
    var labelHtml = entry.label
      ? '<span class="flow-caption-label">' +
        bidi.isolateForeignRuns(entry.label, doc.direction) +
        '</span> ' +
        bidi.isolateForeignRuns(entry.text, doc.direction)
      : (entry.number ? '<bdi>' + bidi.escapeHtml(entry.number) + '</bdi> ' : '') +
        bidi.isolateForeignRuns(entry.text, doc.direction);

    return (
      '<div class="flow-toc-entry flow-toc-level-' +
      level +
      '" data-toc-for="' +
      bidi.escapeHtml(entry.anchorId) +
      '">' +
      '<span class="flow-toc-label">' +
      labelHtml +
      '</span>' +
      '<span class="flow-toc-leader"></span>' +
      '<span class="flow-toc-page"><bdi>' +
      bidi.escapeHtml(String(pageNumber)) +
      '</bdi></span>' +
      '</div>'
    );
  }

  /**
   * Build the front-matter units for a given assumed front-matter length.
   *
   * `offset` is how many pages the front matter itself occupies, which is
   * what turns a body page INDEX into the page number a reader will see.
   */
  function buildFrontMatterUnits(offset, host) {
    host.innerHTML = '';
    var units = [];

    for (var s = 0; s < doc.frontMatter.length; s += 1) {
      var section = doc.frontMatter[s];
      if (s > 0) {
        var brk = document.createElement('div');
        brk.className = 'flow-page-break';
        brk.setAttribute('data-flow-unit', 'pageBreak');
        host.appendChild(brk);
        units.push(brk);
      }

      var title = document.createElement('h1');
      title.className = 'flow-frontmatter-title';
      title.setAttribute('data-flow-unit', 'heading');
      title.setAttribute('data-front-matter-title', section.kind);
      title.innerHTML = bidi.isolateForeignRuns(section.title, doc.direction);
      host.appendChild(title);
      units.push(title);

      var entries =
        section.kind === 'contents'
          ? doc.index.headings.filter(function (h) {
              return h.level <= section.maxLevel;
            })
          : section.kind === 'tables'
            ? doc.index.tables
            : doc.index.figures;

      for (var e = 0; e < entries.length; e += 1) {
        var entry = entries[e];
        var pageNumber = (state.anchorPage[entry.anchorId] || 0) + offset;
        var wrapper = document.createElement('div');
        wrapper.setAttribute('data-flow-unit', 'paragraph');
        wrapper.className = 'flow-toc-wrapper';
        wrapper.innerHTML = tocEntryHtml(entry, pageNumber, entry.level || 1);
        // The wrapper would add a level of nesting the paginator does not
        // need; hoist the entry itself.
        var node = wrapper.firstChild;
        node.setAttribute('data-flow-unit', 'atomic');
        host.appendChild(node);
        units.push(node);
      }
    }

    return units;
  }

  /* --------------------------------------------------- running head/foot */

  function sectionForPage(pageNumber, sectionMarks, fallback) {
    var current = fallback;
    for (var i = 0; i < sectionMarks.length; i += 1) {
      if (sectionMarks[i].page <= pageNumber) {
        current = sectionMarks[i];
      } else {
        break;
      }
    }
    return current;
  }

  /**
   * A slot given as parts (WHIT-673): an embedded image, a line of text with an
   * optional smaller second line, and a boxed label. Built with DOM calls, and
   * every string still goes through the same isolation as a plain slot; the
   * image src was checked to be a data:image URI before it got here.
   */
  function richSlot(slot, part, values) {
    var any = false;
    slot.className += ' flow-running-rich';
    if (part.image && part.image.src) {
      var img = document.createElement('img');
      img.className = 'flow-running-image';
      img.src = part.image.src;
      img.alt = part.image.alt || '';
      img.style.height = mmToPx(part.image.heightMm || 10) + 'px';
      slot.appendChild(img);
      any = true;
    }
    var text = fillTokens(part.text || '', values);
    var subtext = fillTokens(part.subtext || '', values);
    if (text || subtext) {
      var words = document.createElement('div');
      words.className = 'flow-running-words' + (subtext ? ' flow-running-has-sub' : '');
      if (text) {
        var main = document.createElement('span');
        main.className = 'flow-running-text';
        main.innerHTML = bidi.isolateForeignRuns(text, doc.direction);
        words.appendChild(main);
      }
      if (subtext) {
        var sub = document.createElement('span');
        sub.className = 'flow-running-subtext';
        sub.innerHTML = bidi.isolateForeignRuns(subtext, doc.direction);
        words.appendChild(sub);
      }
      slot.appendChild(words);
      any = true;
    }
    if (part.marks && part.marks.length) {
      var marks = document.createElement('div');
      marks.className = 'flow-running-marks';
      for (var m = 0; m < part.marks.length; m += 1) {
        if (part.marks[m].image) {
          var mi = document.createElement('img');
          mi.src = part.marks[m].image.src;
          mi.alt = part.marks[m].image.alt || '';
          marks.appendChild(mi);
        } else {
          var mt = document.createElement('span');
          mt.innerHTML = bidi.isolateForeignRuns(part.marks[m].text, doc.direction);
          marks.appendChild(mt);
        }
      }
      slot.appendChild(marks);
      any = true;
    }
    if (part.qr && part.qr.svg) {
      // Encoded on the server (html.js), never from page content.
      var qr = document.createElement('div');
      qr.className = 'flow-running-qr';
      qr.innerHTML = part.qr.svg;
      slot.appendChild(qr);
      any = true;
    }
    if (part.badge && part.badge.value) {
      var badge = document.createElement('div');
      badge.className = 'flow-running-badge';
      if (part.badge.label) {
        var label = document.createElement('span');
        label.className = 'flow-running-badge-label';
        label.innerHTML = bidi.isolateForeignRuns(fillTokens(part.badge.label, values), doc.direction);
        badge.appendChild(label);
      }
      var value = document.createElement('span');
      value.className = 'flow-running-badge-value';
      value.innerHTML = bidi.isolateForeignRuns(fillTokens(part.badge.value, values), doc.direction);
      badge.appendChild(value);
      slot.appendChild(badge);
      any = true;
    }
    return any;
  }

  function runningBand(spec, className, values) {
    var band = document.createElement('div');
    band.className = 'flow-running ' + className;
    if (spec && spec.html) {
      // An official form's band (paper.js): markup built on the server from
      // checked parts; only the page numbers are filled in here.
      band.className += ' pf-band';
      band.innerHTML = fillTokens(spec.html, { page: values.page, pages: values.pages });
      return { el: band, any: true };
    }
    // slotWidths "content": the slots share the band by what they hold, so a
    // long code at one side is not cut to a third of the width.
    if (spec && spec.slotWidths === 'content') {
      band.className += ' flow-running-fit-content';
    }
    var slots = ['start', 'center', 'end'];
    var any = false;
    for (var i = 0; i < slots.length; i += 1) {
      var slot = document.createElement('div');
      slot.className = 'flow-running-slot flow-running-slot-' + slots[i];
      var template = spec ? spec[slots[i]] : '';
      if (template && typeof template === 'object') {
        if (richSlot(slot, template, values)) {
          any = true;
        }
        band.appendChild(slot);
        continue;
      }
      var text = fillTokens(template, values);
      if (text) {
        any = true;
      }
      slot.innerHTML = bidi.isolateForeignRuns(text, doc.direction);
      band.appendChild(slot);
    }
    if (!any) {
      band.className += ' flow-running-empty';
    }
    return { el: band, any: any };
  }

  function applyRunningFurniture(pages, sectionMarks) {
    // A cover carries no bands but its own (`coverHeader`, `coverFooter`) and is
    // not counted: the pages after it number
    // from 1, and fromPage counts from there too.
    var cover = Math.min(doc.coverPages || 0, pages.length);
    var total = pages.length - cover;
    for (var c = 0; c < cover; c += 1) {
      var count = { page: c + 1, pages: cover };
      if (doc.coverHeader) {
        pages[c].el.appendChild(runningBand(doc.coverHeader, 'flow-running-header', count).el);
      }
      if (doc.coverFooter) {
        pages[c].el.appendChild(runningBand(doc.coverFooter, 'flow-running-footer', count).el);
      }
    }
    for (var i = cover; i < pages.length; i += 1) {
      var pageNumber = i + 1 - cover;
      var section = sectionForPage(i + 1, sectionMarks, null);
      var values = {
        page: pageNumber,
        pages: total,
        title: doc.title || '',
        section: section ? (section.number ? section.number + ' ' + section.text : section.text) : '',
        sectionNumber: section ? section.number || '' : '',
        sectionTitle: section ? section.text : '',
      };
      var header = runningBand(doc.header, 'flow-running-header', values);
      var footer = runningBand(doc.footer, 'flow-running-footer', values);
      // A band with fromPage starts there (a letter's header begins on page 2).
      if (header.any && pageNumber >= ((doc.header && doc.header.fromPage) || 1)) {
        pages[i].el.appendChild(header.el);
      }
      if (footer.any && pageNumber >= ((doc.footer && doc.footer.fromPage) || 1)) {
        pages[i].el.appendChild(footer.el);
      }
    }
  }

  /** The credit: small and grey at the very foot of every page. A footer that
   * reaches down there pushes it closer to the edge, never the other way. */
  function applyCredit(pages) {
    if (!doc.credit) return;
    for (var i = 0; i < pages.length; i += 1) {
      var el = document.createElement('div');
      el.className = 'flow-credit';
      el.textContent = doc.credit;
      pages[i].el.appendChild(el);
      var band = pages[i].el.querySelector('.flow-running-footer');
      if (band && band.getBoundingClientRect().bottom > el.getBoundingClientRect().top) {
        el.className += ' flow-credit-low';
      }
    }
  }

  /* ------------------------------------------------------------- verify */

  /** Independent of the packing decisions: re-measure every placed page and
   * confirm nothing sticks out of its content box. */
  function verifyPages(pages) {
    for (var i = 0; i < pages.length; i += 1) {
      var content = pages[i].content;
      var box = content.getBoundingClientRect();
      var children = content.children;
      for (var j = 0; j < children.length; j += 1) {
        var rect = children[j].getBoundingClientRect();
        if (rect.bottom > box.bottom + FIT_EPSILON + 1) {
          state.problems.push({
            page: i + 1,
            reason: 'content overruns the page box by ' + Math.round(rect.bottom - box.bottom) + 'px',
            kind: 'content',
            unit: children[j].getAttribute ? children[j].getAttribute('data-flow-unit') : null,
            anchor: children[j].getAttribute ? children[j].getAttribute('data-anchor') : null,
          });
        }
      }
    }
  }

  /**
   * Every printed front-matter number must equal the page recorded for the
   * same anchor.
   *
   * The two are produced at DIFFERENT times: the number is printed while the
   * front matter is being built, against whatever front-matter length that
   * pass assumed, and the recorded page is fixed afterwards, once the length
   * is known. A generated list changes the page numbers it prints, because the
   * list itself occupies pages — so if that loop ever failed to converge, the
   * list would be printed against a length the document does not have and
   * every number in it would be stale by the difference. That is the failure
   * mode of every implementation of this, it is invisible in a small fixture
   * (where the list is one page and the numbers happen to survive), and
   * nothing about the output looks wrong.
   *
   * This is the cheap check that the two agree. It is not a substitute for
   * reading the numbers back out of the finished PDF — that is what
   * scripts/verify-flow-pdf.js does, and it is the only check that does not
   * take this file's word for anything — but it catches a stale list before a
   * PDF is ever produced.
   */
  function verifyPrintedNumbers(pages) {
    var checked = 0;
    for (var i = 0; i < pages.length; i += 1) {
      var entries = pages[i].el.querySelectorAll('.flow-toc-entry[data-toc-for]');
      for (var j = 0; j < entries.length; j += 1) {
        var anchorId = entries[j].getAttribute('data-toc-for');
        var slot = entries[j].querySelector('.flow-toc-page');
        var printed = slot ? parseInt(slot.textContent.replace(/[^0-9]/g, ''), 10) : NaN;
        var recorded = state.anchorPage[anchorId];
        checked += 1;
        if (!(recorded > 0)) {
          state.problems.push({
            page: i + 1,
            reason: 'front-matter entry points at an anchor with no recorded page',
            anchor: anchorId,
          });
        } else if (printed !== recorded) {
          state.problems.push({
            page: i + 1,
            reason: 'front-matter entry prints page ' + printed + ' but the anchor is recorded on ' + recorded,
            anchor: anchorId,
          });
        }
      }
    }
    return checked;
  }

  /* --------------------------------------------------------- signed cover */

  /**
   * A cover with a place to sign by hand (`signByHand`) must keep both its one
   * page and the room to sign, whatever was typed above. Only such a cover is
   * touched, so every other document prints as before. When it would run over:
   * smaller type and spacing first, then the oldest approvals go, down to one.
   * One still too long is refused like any other cover.
   */
  function fitSignedCover(units) {
    var certificate = units.filter(function (unit) { return unit.getAttribute('data-flow-unit') === 'certificate'; })[0];
    if (certificate) {
      fitCertificate(units.slice(0, units.indexOf(certificate) + 1), certificate);
      return;
    }
    if (doc.coverPages !== 1) {
      return;
    }
    var cover = [];
    for (var i = 0; i < units.length && units[i].getAttribute('data-flow-unit') !== 'pageBreak'; i += 1) {
      cover.push(units[i]);
    }
    if (!cover.some(function (unit) { return unit.getAttribute('data-flow-unit') === 'signByHand'; })) {
      return;
    }

    // Measured as paginate() does, in a page box, on copies.
    function runsOver() {
      var page = createPage(true);
      pagesRoot.appendChild(page.el);
      cover.forEach(function (unit) { page.content.appendChild(unit.cloneNode(true)); });
      var over = bottomOf(page.content.lastChild) > page.content.getBoundingClientRect().top + heightPx(true);
      pagesRoot.removeChild(page.el);
      return over;
    }
    function mark(name) {
      cover.forEach(function (unit) { unit.classList.add(name); });
    }

    mark('ff-signed');
    if (!runsOver()) {
      return;
    }
    mark('ff-tight');
    var rows = [];
    cover.forEach(function (unit) {
      rows = rows.concat(Array.prototype.slice.call(unit.querySelectorAll('.ff-appr')));
    });
    while (rows.length > 1 && runsOver()) {
      var oldest = rows.shift();
      oldest.parentNode.removeChild(oldest);
    }
  }

  /** A certificate is one page, whatever was typed: all of it is set smaller until it fits. */
  function fitCertificate(units, certificate) {
    for (var scale = 100; scale >= 50; scale -= 4) {
      certificate.style.zoom = scale / 100;
      var page = createPage(doc.coverPages === 1);
      pagesRoot.appendChild(page.el);
      units.forEach(function (unit) { page.content.appendChild(unit.cloneNode(true)); });
      var over = bottomOf(page.content.lastChild) > page.content.getBoundingClientRect().top + heightPx(doc.coverPages === 1);
      pagesRoot.removeChild(page.el);
      if (!over) {
        return;
      }
    }
  }

  /* --------------------------------------------------------------- main */

  function run() {
    var started = Date.now();
    state.pxPerMm = measurePxPerMm();

    var contentWidthMm = doc.page.widthMm - doc.page.margin.left - doc.page.margin.right;
    var contentHeightMm = doc.page.heightMm - doc.page.margin.top - doc.page.margin.bottom;
    state.contentWidthPx = mmToPx(contentWidthMm);
    state.contentHeightPx = mmToPx(contentHeightMm);

    var root = document.documentElement;
    root.style.setProperty('--flow-content-width', contentWidthMm + 'mm');
    root.style.setProperty('--flow-content-height', contentHeightMm + 'mm');
    root.style.setProperty(
      '--flow-margin-inline-start',
      (doc.direction === 'rtl' ? doc.page.margin.right : doc.page.margin.left) + 'mm'
    );

    var source = document.getElementById('flow-source');
    var bodyUnits = Array.prototype.slice.call(source.children);
    fitSignedCover(bodyUnits);

    // Pass 1: the body. Its internal pagination does not depend on the front
    // matter at all, so it is computed once and never redone.
    var bodyHost = document.createElement('div');
    bodyHost.id = 'flow-body-pages';
    pagesRoot.appendChild(bodyHost);
    var bodyPages = paginate(bodyUnits, bodyHost);
    recordAnchors(bodyPages, 0);
    if (doc.coverPages > 0 && state.coverEnd !== null && state.coverEnd > doc.coverPages) {
      state.problems.push({
        page: doc.coverPages + 1,
        reason: 'the cover runs over ' + doc.coverPages + (doc.coverPages === 1 ? ' page' : ' pages'),
        kind: 'content',
      });
    }
    source.className = 'flow-consumed';

    // Pass 2..n: the front matter, whose LENGTH changes the page numbers it
    // prints, which can change its length. Iterate to a fixed point.
    var frontHost = document.createElement('div');
    frontHost.id = 'flow-front-pages';
    pagesRoot.insertBefore(frontHost, bodyHost);

    var frontSource = document.createElement('div');
    frontSource.id = 'flow-front-source';
    frontSource.style.cssText =
      'position:absolute;top:0;left:-100000px;visibility:hidden;width:' + contentWidthMm + 'mm';
    document.body.appendChild(frontSource);

    var frontPages = [];
    var offset = 0;
    if (doc.frontMatter.length > 0) {
      for (var pass = 0; pass < MAX_FRONT_MATTER_PASSES; pass += 1) {
        state.frontMatterPasses = pass + 1;
        frontHost.innerHTML = '';
        var units = buildFrontMatterUnits(offset, frontSource);
        frontPages = paginate(units, frontHost);
        if (frontPages.length === offset) {
          break;
        }
        offset = frontPages.length;
      }
      // One final build at the converged offset, so the printed numbers match
      // the length that was actually produced even if the loop hit its
      // ceiling on an oscillating document.
      if (frontPages.length !== offset) {
        frontHost.innerHTML = '';
        var finalUnits = buildFrontMatterUnits(frontPages.length, frontSource);
        frontPages = paginate(finalUnits, frontHost);
        offset = frontPages.length;
      }
    }
    frontSource.parentNode.removeChild(frontSource);

    // The body's anchors were recorded before the front matter existed; shift
    // them by the front matter's final length so every recorded page number
    // is a real, 1-based page of the finished document.
    var shifted = Object.create(null);
    for (var id in state.anchorPage) {
      shifted[id] = state.anchorPage[id] + offset;
    }
    state.anchorPage = shifted;

    var allPages = frontPages.concat(bodyPages);

    // Running heads name the section a page belongs to, which is the last
    // level-1 heading at or before it.
    var sectionMarks = [];
    for (var h = 0; h < doc.index.headings.length; h += 1) {
      var heading = doc.index.headings[h];
      if (heading.level === 1 && state.anchorPage[heading.anchorId]) {
        sectionMarks.push({
          page: state.anchorPage[heading.anchorId],
          number: heading.number,
          text: heading.text,
        });
      }
    }
    applyRunningFurniture(allPages, sectionMarks);
    applyCredit(allPages);

    verifyPages(allPages);
    var entriesChecked = verifyPrintedNumbers(allPages);

    window.__FLOW_RESULT__ = {
      frontMatterEntriesChecked: entriesChecked,
      pageCount: allPages.length,
      frontMatterPages: frontPages.length,
      coverPages: Math.min(doc.coverPages || 0, state.coverEnd === null ? 0 : state.coverEnd),
      bodyPages: bodyPages.length,
      frontMatterPasses: state.frontMatterPasses,
      anchors: state.anchorPage,
      problems: state.problems,
      paginateMs: Date.now() - started,
    };
    window.__FLOW_READY__ = true;
  }

  /** Fonts and images must have settled before anything is measured: a
   * paragraph measured in a fallback font wraps differently, and an <img>
   * with no intrinsic size yet measures as zero. */
  function whenSettled(callback) {
    var images = Array.prototype.slice.call(document.querySelectorAll('#flow-source img'));
    var pending = images.filter(function (img) {
      return !img.complete;
    });
    var waits = [document.fonts ? document.fonts.ready : Promise.resolve()];
    for (var i = 0; i < pending.length; i += 1) {
      waits.push(
        new Promise(function (resolve) {
          var img = pending[i];
          img.addEventListener('load', resolve, { once: true });
          img.addEventListener('error', resolve, { once: true });
        })
      );
    }
    Promise.all(waits).then(function () {
      requestAnimationFrame(function () {
        requestAnimationFrame(callback);
      });
    });
  }

  whenSettled(function () {
    try {
      run();
    } catch (err) {
      window.__FLOW_ERROR__ = String((err && err.stack) || err);
      window.__FLOW_READY__ = true;
    }
  });
})();
