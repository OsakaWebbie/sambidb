/* Runs the active guided tour (window.sambiTour, emitted by tour_footer() in tours.php) with Driver.js.
 * A tour can cross pages: the current step is kept in sessionStorage, and each page shows the steps
 * that belong to it. */
$(function() {
  var T = window.sambiTour;
  if (!T || !window.driver || !window.driver.js) return;

  var STORE = 'sambiTour';
  var page = location.pathname.split('/').pop() || 'index.php';
  var bound = $();   // elements carrying this step's listeners
  var watchTimer;    // checks that the highlighted element is still on the page
  var current = 0;   // the step on screen
  var tour = window.driver.js.driver({
    overlayClickBehavior: 'none',
    overlayOpacity: 0.5,
    allowKeyboardControl: false,   // Esc also closes dialogs, so only the ✕ ends a guide
    popoverClass: 'sambi-tour',
    stagePadding: 6,
    closeBtnLabel: T.labels.end,
    onDestroyStarted: finish       // the ✕ button
  });

  // in: nothing; out: the saved step for this run of the tour (0 if it's a new run)
  function savedStep() {
    var s = null;
    try { s = JSON.parse(sessionStorage.getItem(STORE)); } catch (e) {}
    return (s && s.id === T.id && s.run === T.run) ? s.step : 0;
  }

  // in: nothing; out: whether this tab is running this guide (true if the browser blocks storage)
  function ownsRun() {
    try {
      var s = JSON.parse(sessionStorage.getItem(STORE));
      return !!s && s.id === T.id && s.run === T.run;
    } catch (e) {
      return true;
    }
  }

  // in: step index; out: nothing (remembers it across pages)
  function saveStep(i) {
    try { sessionStorage.setItem(STORE, JSON.stringify({id: T.id, run: T.run, step: i})); } catch (e) {}
  }

  // in: plain text; out: the same text, safe to insert as HTML
  function esc(s) {
    return $('<div>').text(s).html();
  }

  // in: a string with %1$s, %2$s…, and the values; out: the string filled in, each [[name]] of something on
  // the page shown as a label chip (before the values go in, so page text can't make one)
  function fill(str, vals) {
    return (str || '').replace(/\[\[(.+?)\]\]/g, '<span class="tour-label">$1</span>')
      .replace(/%(\d+)\$s/g, function(m, n) {
        return vals[n - 1] !== undefined ? vals[n - 1] : m;
      });
  }

  // in: a step; out: its "vars" read from the page, HTML-escaped
  function stepVars(step) {
    return $.map(step.vars || [], function(v) {
      if (typeof v === 'string') v = {sel: v};
      var re = v.match ? new RegExp(v.match, 'i') : null;
      var el = $(v.sel).filter(function() {
        return !re || re.test($(this).text());
      })[0];
      var text = el ? el.innerText.replace(/\s*\n\s*/g, ' ').trim() : '';   // innerText keeps <br> as a line break
      return esc(text || v.fallback || '');
    });
  }

  // in: selector, callback; out: nothing (calls back with the first visible match, or an empty set after 2.5 s)
  function whenVisible(sel, callback) {
    var tries = 0;
    (function look() {
      var $el = $(sel).filter(':visible').first();
      if ($el.length || ++tries > 25) callback($el);
      else setTimeout(look, 100);
    })();
  }

  // in: step index; out: its number for the progress count ("aside" steps share the number of the step before)
  function stepNumber(i) {
    var n = 0;
    for (var k = 0; k <= i; k++) if (!T.steps[k].aside) n++;
    return n;
  }
  var stepTotal = stepNumber(T.steps.length - 1);

  // in: step index; out: the step a Next button or completed action leads to
  function nextStep(i) {
    return i + (T.steps[i]['goto'] || 1);
  }

  // in: step index; out: the nearest earlier step on this page that can be shown, or -1
  function prevStep(i) {
    for (var k = i - 1; k >= 0 && T.steps[k].page === page; k--) {
      var s = T.steps[k];
      if (!s.optional || !s.el || $(s.el).filter(':visible').length) return k;
    }
    return -1;
  }

  // in: nothing; out: nothing (drops the current step's listeners and its watch on the highlighted element)
  function unbind() {
    bound.off('.tour');
    bound = $();
    clearInterval(watchTimer);
  }

  function show(i) {
    var step = T.steps[i];
    unbind();
    saveStep(i);
    current = i;
    if (!step) {   // an optional last step was skipped
      finish();
      return;
    }
    if (step.page !== page) {   // the next step is on another page
      tour.destroy();
      return;
    }
    var go = function($el) {
      var missing = step.el && !$el.length;
      if (missing && step.optional) {   // e.g. a Transpose box that only some songs have
        show(i + 1);
        return;
      }
      var vals = stepVars(step);
      var isLast = (i === T.steps.length - 1);
      var text = fill(step.text, vals);
      if (step.saves) text = '<div class="tour-saves">' + T.labels.saves + '</div>' + text;
      if (missing) text += '<p>' + T.labels.missing + '</p>';
      var buttons = ['close'];
      if (prevStep(i) >= 0) buttons.push('previous');   // none on a page's first step, where it would do nothing
      if (step.advance === 'next' || missing) buttons.push('next');
      tour.highlight({
        element: $el.length ? $el[0] : undefined,
        allowedElements: step.allow || undefined,
        allowPageInteraction: !!step.free,
        scrollIntoView: step.scroll,
        popover: {
          title: fill(step.title, vals),
          description: text,
          instruction: step['do'] ? fill(step['do'], vals) : undefined,
          side: step.side || 'bottom',
          align: step.align || 'start',
          showButtons: buttons,
          showProgress: true,
          progressText: fill(T.labels.progress, [String(stepNumber(i)), String(stepTotal)]),
          prevBtnText: T.labels.previous,
          nextBtnText: isLast ? T.labels.done : T.labels.next,
          onNextClick: function() { pressNext(i); },
          onPrevClick: function() {
            var k = prevStep(i);
            if (k >= 0) show(k);
          },
          onPopoverRender: function(pop) { addLinks(pop, step); }
        }
      });
      if (!missing) listen(step, i);
      // If the page redraws the highlighted element (a chart reloading), find it again.
      if ($el.length) watchTimer = setInterval(function() {
        if (!document.contains($el[0])) show(i);
      }, 500);
    };
    var find = function() {
      if (step.el) whenVisible(step.el, go);
      else go($());
    };
    // Put the page in the state the step describes (e.g. a panel open or shut), then let it settle.
    if (step.setup && $(step.setup.when).length) {
      $(step.setup.click).first().trigger('click');
      setTimeout(find, 500);
    } else {
      find();
    }
  }

  // in: Driver's popover parts, the step; out: nothing (adds links to other guides, Hide guide / Start over,
  // and the step's extra button)
  function addLinks(pop, step) {
    if (step.then && step.then.length) {
      var $then = $('<div class="tour-then">').text(T.labels.then);
      $.each(step.then, function(k, guide) {
        $('<div>').append($('<a>').attr('href', guide.url).text(guide.label)).appendTo($then);
      });
      $(pop.description).after($then);
    }
    $(pop.wrapper).append($('#tour-links-template .tour-links').clone());
    if (step.again) {
      $('<button type="button" class="driver-popover-footer-btn tour-again">').text(step.again.label)
        .prependTo(pop.footerButtons);
    }
  }

  // in: index of a step with a Next button; out: nothing (moves on, or nudges if its condition isn't met)
  function pressNext(i) {
    var step = T.steps[i];
    if (step.need && !$(step.need).length) {
      tour.nudge(step.needText || '');
      return;
    }
    if (i === T.steps.length - 1) finish();
    else show(nextStep(i));
  }

  // in: step, index; out: nothing (binds the listeners that complete an action step or jump to another)
  function listen(step, i) {
    if (step.loop) {   // delegated: the arrangement list is redrawn after every save
      $(document).on('click.tour', step.loop.on, function() {
        unbind();
        setTimeout(function() { show(i + step.loop.to); }, 400);
      });
      bound = bound.add(document);
    }
    var $on = $(step.on || step.el);
    if (step.advance === 'click' || step.advance === 'change') {
      var done = function() {
        unbind();
        setTimeout(function() { show(nextStep(i)); }, 400);   // let the page react first (menus, sorting)
      };
      if (step.delegate) bound = bound.add($(document).on(step.advance + '.tour', step.on || step.el, done));
      else bound = bound.add($on.on(step.advance + '.tour', done));
    } else if (step.advance === 'navigate' && step.newtab) {
      // The token lets the new tab take the guide over (tour_footer); this tab then lets go of it.
      bound = bound.add($on.closest('form').on('submit.tour', function() {
        $('<input type="hidden" name="tour_run">').val(T.run).appendTo(this);
        unbind();
        try { sessionStorage.removeItem(STORE); } catch (e) {}
        tour.destroy();
        $('#tour-moved').show();
      }));
    } else if (step.advance === 'navigate') {
      var arm = function() { armLeave(i + 1); };
      bound = bound.add($on.on('click.tour', arm)).add($on.closest('form').on('submit.tour', arm));
    }
  }

  // in: index of the step to continue at on the next page; out: nothing (it's saved only if the page
  // really unloads soon, so a save that fails validation and stays put doesn't move the tour on)
  var leaveTo = null, leaveTimer;
  function armLeave(next) {
    leaveTo = next;
    clearTimeout(leaveTimer);
    leaveTimer = setTimeout(function() { leaveTo = null; }, 15000);
  }
  $(window).on('pagehide', function() {
    if (leaveTo !== null) saveStep(leaveTo);
  });

  // in: nothing; out: nothing (ends the tour here and on the server)
  function finish() {
    unbind();
    try { sessionStorage.removeItem(STORE); } catch (e) {}
    $('#tour-paused, #tour-hidden').hide();
    $.post('ajax_request.php', {action: 'TourEnd'});
    tour.destroy();
  }

  // in: nothing; out: nothing (takes the guide off the page until "Show guide"; an outline of the bubble
  // flies to the corner chip, so the chip gets noticed)
  function hideGuide() {
    var $pop = $('.driver-popover');
    var from = $pop.length ? $pop[0].getBoundingClientRect() : null;
    unbind();
    tour.destroy();
    var $chip = $('#tour-hidden').css('visibility', 'hidden').show();
    var arrive = function() { $chip.css('visibility', '').addClass('tour-flash'); };
    if (!from || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      arrive();
      return;
    }
    var to = $chip[0].getBoundingClientRect();
    $('<div class="tour-fly">').css({left: from.left, top: from.top, width: from.width, height: from.height})
      .appendTo('body')
      .animate({left: to.left, top: to.top, width: to.width, height: to.height}, 900, function() {
        $(this).remove();
        arrive();
      });
  }

  $(document).on('click', '.driver-popover .tour-hide', function(e) {
    e.preventDefault();
    hideGuide();
  });
  $(document).on('click', '.driver-popover .tour-restart', function(e) {
    e.preventDefault();
    location.href = 'guides.php?start=' + T.id;
  });
  $(document).on('click', '.driver-popover .tour-again', function() {
    var again = T.steps[current].again;
    saveStep(again.to);
    location.href = again.url;
  });
  $('#tour-hidden-show').on('click', function() {
    $('#tour-hidden').hide().removeClass('tour-flash');
    show(current);
  });
  $('#tour-hidden-end').on('click', finish);
  // Driver follows a highlighted element that changes size, but not one that moves, such as a dragged dialog.
  $(document).on('dialogdrag dialogdragstop', function() {
    if (tour.isActive()) tour.refresh();
  });
  $('#tour-moved-ok').on('click', function() { $('#tour-moved').hide(); });

  // in: index of the step the user left off at; out: nothing (offers Resume / End)
  function showPaused(i) {
    var step = T.steps[i];
    var target = step.url || step.page;
    $('#tour-paused-resume').attr('href', target).off('click').on('click', function() {
      var resumeAt = i;
      $.each(T.steps, function(k, s) {   // resume at the first step on the target page
        if (s.page === target.split('?')[0]) { resumeAt = k; return false; }
      });
      saveStep(resumeAt);
    });
    $('#tour-paused-end').off('click').on('click', finish);
    $('#tour-paused').show();
  }

  // A guide belongs to the tab it was started in; other tabs of the same login stay quiet.
  if (T.claim) saveStep(0);
  else if (!ownsRun()) return;

  var start = savedStep();
  if (!T.steps[start]) start = 0;
  if (T.steps[start].page === page) {
    // A reload resets what the user did on this page, so go back to this page's first step,
    // or to an "anchor" step such as picking a song.
    while (start > 0 && T.steps[start - 1].page === page && !T.steps[start].anchor) start--;
    show(start);
  } else {
    var later = -1;
    $.each(T.steps, function(k, s) {
      if (k > start && s.page === page) { later = k; return false; }
    });
    if (later >= 0) show(later);
    else showPaused(start);
  }
});
