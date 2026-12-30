<?php
/* Guided tours: definitions (used by guides.php for the list, and by tour_footer() for the steps)
 * and the footer hook that runs the active one. js/tour.js does the work in the browser.
 *
 * Step keys:
 *   page     basename the step runs on
 *   el       jQuery selector to highlight; '' = a centred bubble with no highlight
 *   title, text, do   bubble text; "do" is the action box. %1$s, %2$s… are filled from "vars". [[Name]] marks
 *            a button's name (shown as a chip that looks like a button). Title Case labels, menu items and
 *            links stay plain; "quotes" are for sentence-case text that isn't a button.
 *   vars     each a selector (its text is used) or ['sel'=>…, 'match'=>regex, 'fallback'=>…]
 *   advance  next (Next button) | click | change (on "on" or "el") | navigate (the action leaves the page)
 *   newtab   with navigate: the form opens its page in a new tab, and the guide moves to that tab
 *   on       selector the click/change/navigate listener goes on, if not "el"
 *   delegate with click/change: listen through the document, for elements the page may redraw (a chart)
 *   allow    CSS selector for elements outside the highlight that must stay clickable
 *   free     the whole page stays usable during the step (for "make your edits now" steps)
 *   setup    ['click' => …, 'when' => …]: before the step shows, click "click" if "when" matches, so the page
 *            is in the state the step describes (e.g. a panel that Previous would otherwise leave open)
 *   saves    the step can save something other users will see; the bubble starts with a notice saying so
 *   optional skip the step if its element isn't on the page
 *   aside    a side trip from the step before (reached by its "loop"): it shares that step's number
 *   loop     ['on' => selector, 'to' => offset]: clicking "on" jumps to step i+offset (e.g. edit another arrangement)
 *   goto     offset of the step that follows, after Next or the action (default 1; -1 returns to the step before)
 *   anchor   a reload of this page resumes here instead of at the page's first step
 *   again    ['label' => …, 'to' => step index, 'url' => …]: an extra button that jumps back, e.g. to pick another song
 *   then     guide ids: links that start another guide, for those the user's access allows
 *   need, needText   for a "next" step: Next only works once "need" matches something; otherwise needText
 *            (test state such as :checked, not visibility: on phones flextable folds columns away)
 *   url      where "Resume" goes if the user wandered off (resumes at that page's first step)
 *   side, align   bubble position (Driver.js)
 *   scroll   how Driver brings the element into view: scrollIntoView options, or false. Its default centres
 *            it, which can scroll a wide element sideways inside a scrolling box.
 */

/* Groups on the Guides page, in display order. */
function tour_groups() {
  return [
    'migration' => _('New with the migration'),
    'planning'  => _('Planning a song session'),
  ];
}

function tour_definitions() {
  /* Tour keys: title, desc, group, access (minimum level), start (URL; with start_sql, a sprintf pattern
   * for the value it returns), start_sql, show_sql (the tour is listed only if this returns a
   * truthy value), basket (starts only with songs in the Basket), steps. The SQL runs only on guides.php. */
  $t = [];

  $t['gather'] = [
    'title'  => _('Find songs and gather them in your Basket'),
    'desc'   => _('Several ways to find songs, and how to collect them in your Basket for planning.'),
    'group'  => 'planning',
    'access' => 0,
    'start'  => 'index.php',
    'steps'  => [
      ['page' => 'index.php', 'el' => '',
       'title' => _('Find songs'),
       'text' => _('This guide shows several ways to find songs and gather them in your Basket, ready to plan a worship service or other event. Use whichever methods fit what you\'re looking for. Only your Basket changes.'),
       'advance' => 'next'],
      ['page' => 'index.php', 'el' => '#nav-main input[name="title"]',
       'title' => _('Know the title?'),
       'text' => _('Type part of a title in this box, on any page, and press Enter. It searches both titles and ignores punctuation. Try it after this guide, though: searching now would skip past the next step.'),
       'advance' => 'next'],
      ['page' => 'index.php', 'el' => '#searchform fieldset', 'on' => '#searchbutton', 'free' => true,
       'title' => _('The Search page'),
       'text' => _('Fill in one or more boxes. Lyrics finds a song from a line you remember, ignoring chords and punctuation. Tags finds songs that have any of the tags you tick. You can also search by Tempo, Key, Remarks or Composer/Copyright. A song has to match every box you fill in.'),
       'do' => _('Fill in a box or two, broad enough to find several songs, then click [[Search!]].'),
       'advance' => 'navigate'],
      ['page' => 'list.php', 'el' => '#event-selector', 'url' => 'index.php',
       'title' => _('Which event?'),
       'text' => _('The Last Use and Uses columns are only for the event chosen here. It is now "%1$s". Change it if you are planning for a different one.'),
       'vars' => ['#event option:selected'],
       'advance' => 'next'],
      ['page' => 'list.php', 'el' => '#songlist-colsel-toggle', 'url' => 'index.php',
       'setup' => ['click' => '#songlist-colsel-toggle', 'when' => '#songlist-colsel:visible'],
       'title' => _('Choose your columns'),
       'text' => _('The [[Column Selector]] lets you show or hide columns in this list.'),
       'do' => _('Click [[Column Selector]].'),
       'advance' => 'click'],
      ['page' => 'list.php', 'el' => '#songlist-colsel', 'url' => 'index.php',
       'setup' => ['click' => '#songlist-colsel-toggle', 'when' => '#songlist-colsel:hidden'],
       'title' => _('Columns worth knowing'),
       'text' => _('Last Use and Uses show when and how often each song was sung for that event. Audio puts a player beside each song that has a recording. First Line and Translated Title help you recognize a song. Tick any you want; your choices last until you leave this list. Click [[Column Selector]] again to put these choices away.'),
       'advance' => 'next', 'allow' => '#songlist-colsel-toggle', 'loop' => ['on' => '#songlist-colsel-toggle', 'to' => 1]],
      ['page' => 'list.php', 'el' => '#songlist-table thead', 'url' => 'index.php',
       'title' => _('Sorting'),
       'text' => _('Click any heading to sort by it, and click it again to reverse the order. Last Use puts the songs never sung for this event first, then the ones sung longest ago. Uses sorts by how often each song has been sung. To sort by a second column as well, hold Shift while you click its heading.'),
       'advance' => 'next'],
      ['page' => 'list.php', 'el' => '#songlist-table tbody tr:first td.basket', 'url' => 'index.php',
       'setup' => ['click' => '#songlist-col-basket', 'when' => '#songlist-col-basket:not(:checked)'],
       'title' => _('Pick some songs'),
       'text' => _('Tick the Basket box for a few songs you might use, such as "%1$s".'),
       'vars' => [['sel' => '#songlist-table tbody tr:first td.title', 'fallback' => _('the first one')]],
       'do' => _('Tick a few boxes, then click [[Next]].'),
       'advance' => 'next', 'allow' => '#songlist-table td.basket', 'side' => 'right',
       'need' => '#update-basket:enabled', 'needText' => _('Tick at least one box first.')],
      ['page' => 'list.php', 'el' => '#update-basket', 'url' => 'index.php',
       'title' => _('Put them in your Basket'),
       'text' => _('Ticking only marks them. This button puts them in your Basket, and the count in the menu goes up.'),
       'do' => _('Click [[Update basket according to checkboxes]].'),
       'advance' => 'click'],
      ['page' => 'list.php', 'el' => '', 'url' => 'index.php',
       'title' => _('Other ways to the Basket'),
       'text' => _('You can also add a song to the Basket from its own page, with the button at the top, or take songs from a past song session: in the Song Use Chart, click a date and tick the songs you want. Search again as often as you like; the Basket keeps updating.'),
       'advance' => 'next'],
      ['page' => 'list.php', 'el' => '#nav-main li.hassub:has(.basketcount)', 'url' => 'index.php',
       'title' => _('Your Basket goes with you'),
       'text' => _('The Basket keeps its songs while you search again, open songs, or come back another day.'),
       'do' => _('Hover over (or tap) Basket/Tasks, then click Tasks.'),
       'advance' => 'navigate', 'on' => '#nav-main a.basket-tasks', 'allow' => '#nav-main ul.nav-sub', 'side' => 'left'],
      ['page' => 'task.php', 'el' => '#task-container',
       'title' => _('Ready to plan'),
       'text' => _('These are the songs in your Basket, ready for planning: putting them in order, choosing arrangements, and making a PDF or slides.'),
       'then' => ['record'],
       'advance' => 'next'],
    ],
  ];

  $t['record'] = [
    'title'  => _('Plan the song session and save it'),
    'desc'   => _('Put the songs in your Basket in order, choose arrangements, adjust the sections, and save the plan as song usage.'),
    'group'  => 'planning',
    'access' => 1,
    'basket' => true,
    'start'  => 'task.php',
    'steps'  => [
      ['page' => 'task.php', 'el' => '',
       'title' => _('Plan the song session'),
       'text' => _('You\'ll put the songs in your Basket in order, choose an arrangement for each, adjust the sections, and record the plan as song usage. Once it\'s recorded, you or another user can make the PDF or slides from it later.'),
       'advance' => 'next'],
      ['page' => 'task.php', 'el' => '#tagged', 'side' => 'right',
       'title' => _('Put the songs in order'),
       'text' => _('Drag ☰ to put the songs in the order you\'ll sing them. Duplicate (the copy icon) is for a song sung twice, and Remove (✕) takes a song out of this list; it stays in your Basket.'),
       'advance' => 'next'],
      ['page' => 'task.php', 'el' => '#task-actions p:has(.action-btn[data-action="pdf"])', 'on' => '#task-actions .action-btn[data-action="pdf"]',
       'title' => _('On to the song plan'),
       'do' => _('Click [[Prepare Song Plan]].'),
       'advance' => 'click'],
      ['page' => 'task.php', 'el' => '#ResultFrame:has(form)', 'on' => '#ResultFrame form', 'side' => 'top', 'newtab' => true,
       'title' => _('Choose arrangements'),
       'text' => _('Each song starts with its default arrangement, the one marked ★ on the song\'s page. Pick another if you\'ll sing it differently, such as English only. A song with no arrangements yet offers each section once.'),
       'do' => _('Click [[Go to Song Plan]]. It opens in a new tab, and the guide goes with it.'),
       'advance' => 'navigate'],
      ['page' => 'pdflayout.php', 'el' => '#layout', 'side' => 'left',
       'title' => _('The song plan'),
       'text' => _('Each song is listed with its sections, in the order of the arrangement you chose. The code that starts each line is the section\'s type, with its language when the song has more than one. Point to a line to see the whole section. Drag ☰ to move a section, or a whole song.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#layout li.stanza:first > div.right', 'side' => 'left', 'allow' => '#layout',
       'title' => _('Repeat or remove'),
       'text' => _('Duplicate (the copy icon) repeats a section, and Remove (✕) takes it out.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#layout li.song:first', 'side' => 'left',
       'title' => _('Bring sections back'),
       'text' => _('Removed something by mistake, or want a section the arrangement leaves out, such as the other language? The + on the song adds the missing sections at the end of its list; drag them where they belong. It shows only while something is missing.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#layout:has(select.add-cue)', 'side' => 'left', 'optional' => true,
       'title' => _('Prayer, message and more'),
       'text' => _('A cue marks where something else happens in the session. It\'s a reminder for the worship team in the PDF, and a title slide of its own in the slides. Choose one from a song\'s Cue menu, and it goes at the end of that song. If it belongs in the middle of the song, drag it up.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#usage-controls', 'side' => 'right', 'allow' => '#ui-datepicker-div', 'saves' => true,
       'title' => _('Record the plan'),
       'text' => _('The plan goes into the Song Use Chart and each song\'s history. If a session is already recorded for that event and date, you\'ll be asked before it\'s replaced. Just practicing? Skip this, or save and then remove it in the Song Use Chart: click the date, then click [[Remove this session from usage history]] at the bottom of the popup.'),
       'do' => _('Choose the event and the date, then click [[Save as song usage]].'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '',
       'title' => _('Your plan is safe'),
       'text' => _('Once it\'s recorded, the PDF or slides can be made here now, or later from the Song Use Chart, by you or another user.'),
       'then' => ['chordsheets', 'slides'],
       'advance' => 'next'],
    ],
  ];

  // The start of both output guides: open a recorded session from the Song Use Chart.
  $from_chart = [
    ['page' => 'event_use.php', 'el' => '',
     'title' => _('Start from the Song Use Chart'),
     'text' => _('If you\'re already on the Song Plan page, you can make the PDF or slides right there. This guide starts from the Song Use Chart to show that it can be a separate step: later, on another device, or by another user.'),
     'advance' => 'next'],
    ['page' => 'event_use.php', 'el' => 'form[name="eform"]',
     'title' => _('Which event?'),
     'text' => _('Make sure the right event is chosen. Each column in the chart is a date it was held.'),
     'advance' => 'next', 'need' => '#chart-container:visible', 'needText' => _('Choose an event first.')],
    ['page' => 'event_use.php', 'el' => '#date-header-row', 'on' => '#date-header-row a', 'delegate' => true,
     'scroll' => ['inline' => 'nearest', 'block' => 'nearest'],
     'title' => _('Pick the date'),
     'text' => _('The newest date is first.'),
     'do' => _('Click the date at the top of the session\'s column.'),
     'advance' => 'click'],
    ['page' => 'event_use.php', 'el' => '.ui-dialog:has(#session-table) .ui-dialog-buttonpane', 'on' => '#session-plan-btn', 'side' => 'bottom',
     'title' => _('The session\'s songs'),
     'text' => _('If the title says "(section detail included)", the song plan will be exactly what was prepared. "(songs/languages only)" means it was recorded without section detail, so each song comes with all its sections once, in the languages sung. From 2027 on, please record song usage from the Song Plan page, so the detail is included.'),
     'do' => _('Click [[Open as a song plan]].'),
     'advance' => 'navigate'],
  ];

  $t['chordsheets'] = [
    'title'  => _('Make chord sheets and song sheets'),
    'desc'   => _('Open a recorded session from the Song Use Chart, choose a layout preset and options, and make the PDF.'),
    'group'  => 'planning',
    'access' => 0,
    'start'  => 'event_use.php',
    'steps'  => array_merge($from_chart, [
      ['page' => 'pdflayout.php', 'el' => '#formatname', 'url' => 'event_use.php',
       'title' => _('Choose a preset'),
       'text' => _('A preset is a set of layout choices made for your church, such as chord sheets for the band or words only for the congregation.'),
       'do' => _('Choose a PDF Layout Preset.'),
       'advance' => 'change'],
      ['page' => 'pdflayout.php', 'el' => '#pdf-controls .accordion h3', 'url' => 'event_use.php',
       'setup' => ['click' => '#pdf-controls .accordion h3', 'when' => '#pdf-controls .adjustments:visible'],
       'title' => _('Optional overrides'),
       'text' => _('The preset decides how the PDF looks. If this PDF needs something different, PDF Layout Options lets you change any of its settings for this PDF only; the preset itself stays as it is.'),
       'do' => _('Click PDF Layout Options.'),
       'advance' => 'click'],
      ['page' => 'pdflayout.php', 'el' => '#pdf-controls .accordion', 'url' => 'event_use.php', 'allow' => '#layout',
       'side' => 'right', 'align' => 'end',
       'setup' => ['click' => '#pdf-controls .accordion h3', 'when' => '#pdf-controls .adjustments:hidden'],
       'title' => _('PDF Layout Options'),
       'text' => _('Everything here starts from the preset. Watch the song list as you change things: numbers, [key] after titles, copyright lines and chord icons appear and disappear.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#layout li.song:has(select.capo):first > div.left', 'url' => 'event_use.php',
       'optional' => true, 'side' => 'left',
       'title' => _('Title, key and capo'),
       'text' => _('Choose which title to print for each song. Capo writes the chords for a guitarist using a capo. These are for this PDF only; the song itself doesn\'t change. The Key menu can transpose a song just for this PDF too, though for a lasting change of key, transposing the song in its editor is the better way.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#layout li.stanza:first', 'url' => 'event_use.php', 'side' => 'left',
       'title' => _('Section by section'),
       'text' => _('Each section has two switches of its own. The guitar icon turns its chords on or off. The printer icon leaves the section out of this PDF, handy for skipping repeats on a short song sheet.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#pdfgenerate', 'url' => 'event_use.php',
       'title' => _('Make the PDF'),
       'do' => _('Click [[Generate PDF]], and open the file once it has downloaded.'),
       'advance' => 'click'],
      ['page' => 'pdflayout.php', 'el' => '#layout', 'url' => 'event_use.php', 'side' => 'left', 'allow' => '#pdfgenerate',
       'title' => _('Column and page breaks'),
       'text' => _('If a column or page breaks in an awkward place, double-click the section that should start the next column or page. A black line marks the break; double-click again to remove it. Then click [[Generate PDF]] again. When you print, choose "actual size", not "fit to page", in your PDF viewer\'s print settings.'),
       'advance' => 'next'],
    ]),
  ];

  $t['slides'] = [
    'title'  => _('Make presentation slides'),
    'desc'   => _('Open a recorded session from the Song Use Chart and make a .pptx file for PowerPoint or Keynote.'),
    'group'  => 'planning',
    'access' => 0,
    'start'  => 'event_use.php',
    'steps'  => array_merge($from_chart, [
      ['page' => 'pdflayout.php', 'el' => '#pp-help-btn', 'url' => 'event_use.php',
       'title' => _('A short how-to'),
       'text' => _('Help for making slides is always available on this page. Let\'s take a look at it.'),
       'do' => _('Click [[Help for Slides]].'),
       'advance' => 'click'],
      ['page' => 'pdflayout.php', 'el' => '.ui-dialog:has(#pp-help)', 'url' => 'event_use.php',
       'setup' => ['click' => '#pp-help-btn', 'when' => '#pp-help:hidden'],
       'title' => _('Keep it handy'),
       'text' => _('It stays open while you work. Drag its title bar to move it aside.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#pp-help details', 'url' => 'event_use.php',
       'setup' => ['click' => '#pp-help-btn', 'when' => '#pp-help:hidden'],
       'title' => _('Your theme'),
       'text' => _('At the bottom of the help panel: how to set up your church\'s SambiDB theme, with starter files. Someone may have made one already.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '.ui-dialog:has(#pp-help)', 'on' => '.ui-dialog:has(#pp-help) .ui-dialog-titlebar-close',
       'url' => 'event_use.php', 'optional' => true,
       'title' => _('Close it for now'),
       'text' => _('The next steps need the room. The same button opens the help panel again whenever you want it.'),
       'do' => _('Click ✕ at the top right of the help panel.'),
       'advance' => 'click'],
      ['page' => 'pdflayout.php', 'el' => '#powerpoint-controls .accordion h3', 'url' => 'event_use.php',
       'setup' => ['click' => '#powerpoint-controls .accordion h3', 'when' => '#powerpoint-controls .adjustments:visible'],
       'title' => _('Slide Options'),
       'text' => _('The slides follow settings made for your church. Slide Options lets you change them for this file only.'),
       'do' => _('Click Slide Options.'),
       'advance' => 'click'],
      ['page' => 'pdflayout.php', 'el' => '#powerpoint-controls .accordion', 'url' => 'event_use.php',
       'setup' => ['click' => '#powerpoint-controls .accordion h3', 'when' => '#powerpoint-controls .adjustments:hidden'],
       'title' => _('One-time changes'),
       'text' => _('Change anything this file needs; your church\'s settings stay as they are.'),
       'advance' => 'next'],
      ['page' => 'pdflayout.php', 'el' => '#powerpoint', 'url' => 'event_use.php',
       'title' => _('Make the slides'),
       'do' => _('Click [[Generate slides (.pptx)]].'),
       'advance' => 'click'],
      ['page' => 'pdflayout.php', 'el' => '#pp-help-btn', 'url' => 'event_use.php', 'allow' => '.ui-dialog[aria-describedby="pp-help"]',
       'title' => _('Apply your theme'),
       'text' => _('Open the file in PowerPoint or Keynote and apply your SambiDB theme. The steps are under "How to use" in the help panel, which also explains the Slide Options: click [[Help for Slides]] to open it.'),
       'advance' => 'next'],
    ]),
  ];

  // The example song: a chorus in both languages and an arrangement, so it shows sections off well.
  // Preferred: sung in the last two years (familiar), then a pre-chorus or bridge, then the most and
  // latest recent use. Section types by ID (10 pre-chorus, 12 chorus, 15 bridge: fixed by
  // migrations/phase0_sections.sql, so renaming a type in DB Settings doesn't matter).
  $has_type = fn($types, $lang = '') => "EXISTS (SELECT 1 FROM section x WHERE x.SongID=s.SongID"
    . " AND x.SectionTypeID IN ($types)" . ($lang ? " AND x.Language='$lang'" : '') . ")";
  $recent_uses = "(SELECT COUNT(*) FROM history h WHERE h.SongID=s.SongID AND h.UseDate >= CURDATE() - INTERVAL 2 YEAR)";
  $example_song = "SELECT s.SongID FROM song s"
    . " WHERE " . $has_type('12', 'en') . " AND " . $has_type('12', 'jp')
    . " AND EXISTS (SELECT 1 FROM pattern p WHERE p.SongID=s.SongID)"
    . " ORDER BY $recent_uses > 0 DESC, " . $has_type('10,15') . " DESC,"
    . " $recent_uses DESC, (SELECT MAX(h.UseDate) FROM history h WHERE h.SongID=s.SongID) DESC LIMIT 1";
  $arr_dialog = '.ui-dialog:has(#arr-dialog)';
  $arr_dialog_close = "$arr_dialog .ui-dialog-buttonpane button, $arr_dialog .ui-dialog-titlebar-close";

  $t['whatsnew'] = [
    'title'     => _('What\'s new: sections, arrangements and section types'),
    'desc'      => _('A tour of the new way songs are built, using one of your own bilingual songs.'),
    'group'     => 'migration',
    'access'    => 1,
    'start'     => 'song.php?sid=%d',
    'start_sql' => $example_song,
    'show_sql'  => $example_song,
    'steps'     => [
      ['page' => 'song.php', 'el' => '',
       'title' => _('What\'s new'),
       'text' => _('Songs are now built from sections, and a song and its translation are one song instead of two. This guide shows what that means, using "%1$s". Nothing changes unless you save something.'),
       'vars' => ['.song-header h1'],
       'advance' => 'next'],
      ['page' => 'song.php', 'el' => '.lyrics-panel .song-section:first', 'side' => 'right',
       'title' => _('Sections'),
       'text' => _('Each block of the song is a section, labelled with its type and language, such as "%1$s". Sections are what you put in order, repeat or leave out when you plan and print.'),
       'vars' => [['sel' => '.lyrics-panel .section-label', 'fallback' => _('Verse 1 (EN)')]],
       'advance' => 'next'],
      ['page' => 'song.php', 'el' => '#show-options', 'optional' => true,
       'title' => _('Show options'),
       'text' => _('Show or hide chords, romaji lines, alternates, and each language of a bilingual song. An alternate is a second set of words or chords for the same song, such as a different translation.'),
       'advance' => 'next'],
      // Edit opens the same dialog as New arrangement; a loop (delegated) catches it, as script draws the list.
      ['page' => 'song.php', 'el' => '#arrangements', 'side' => 'left', 'on' => '#arr-new',
       'loop' => ['on' => '#arr-list .arr-edit', 'to' => 1],
       'title' => _('Arrangements'),
       'text' => _('An arrangement is a named order of sections, with repeats as applicable: English only, Japanese only, or bilingual, for example. A song can have as many as you need. The one marked ★ is the default: it\'s chosen first when you are planning a session. Arrangements don\'t change the order of the lyrics shown on this page; that order comes from the song editor.'),
       'do' => _('Click [[New arrangement]] (or [[Edit]] on one of them).'),
       'advance' => 'click'],
      ['page' => 'song.php', 'el' => $arr_dialog, 'side' => 'left', 'saves' => true,
       'title' => _('The arrangement editor'),
       'text' => _('Drag ☰ to put the sections in the order you sing them. Duplicate (the copy icon) repeats a section, and Remove (✕) leaves it out. [[Add omitted sections]] brings back anything left out, including sections in the other language.'),
       'do' => _('Click [[Cancel]] to close it, or name and save an arrangement.'),
       'advance' => 'click', 'on' => $arr_dialog_close, 'optional' => true],
      ['page' => 'song.php', 'el' => '#edit-song', 'side' => 'left',
       'title' => _('The editor'),
       'text' => _('Sections are edited on the song editor page.'),
       'do' => _('Click [[Edit This Song]].'),
       'advance' => 'navigate'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first', 'side' => 'left',
       'title' => _('A box for each section'),
       'text' => _('In the editor, each section has its own box. [[Add Section]], below the last box, adds a new one.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first .sec-controls', 'side' => 'top',
       'title' => _('Type, Language and Alternate'),
       'text' => _('Type and Language say what the section is. Alternate… marks it as another version of a section that\'s already there, with the same type and language: a different translation or set of chords, for example.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first', 'side' => 'left', 'free' => true,
       'title' => _('Visual and Text views'),
       'text' => _('[[Visual]] view shows the chords above the words. Click a chord to change it, delete it or move it a letter at a time. Click ✎ to fix a line\'s words without disturbing the chords, and [[R]] to mark a line as romaji. [[Text]] view is for typing or pasting, with chords in [brackets]. "Switch all to", above the first box, changes every box at once. Try it: nothing is stored until you save.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first .sec-btns', 'side' => 'top', 'align' => 'end',
       'title' => _('Moving, splitting and combining'),
       'text' => _('▲ and ▼ move the section up or down. [[Split at cursor]] divides it in two where the cursor is (in [[Text]] view). [[Combine with Previous]] joins it to the section above, and [[Remove]] takes it out of the song.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '.form-group:has(> div > #targetkey)', 'optional' => true, 'side' => 'right',
       'title' => _('Transpose'),
       'text' => _('Transpose the whole song to another key here. It rewrites the chords and key in the display, so you can look it over before you save.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#remarks', 'side' => 'right',
       'title' => _('Remarks'),
       'text' => _('Remarks now holds the notes and references that used to be spread over several fields: albums, videos, sheet music and notes about the audio files. Links in it can be clicked on the song page.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#nav-main a[href="db_settings.php"]',
       'title' => _('Section types'),
       'text' => _('The section types (verse, chorus, bridge and so on) are kept in DB Settings. Let\'s go take a look. (If you changed something on this edit page, the browser will ask before leaving.)'),
       'do' => _('Click DB Settings.'),
       'advance' => 'navigate'],
      ['page' => 'db_settings.php', 'el' => '#types', 'side' => 'right',
       'title' => _('Section Types'),
       'text' => _('Edit the English and Japanese labels and the abbreviations used in arrangements, drag ☰ to change the order of the Type menu, add a type, or delete one that no song uses. The number beside each type opens a list of the songs that use it. Nothing changes until you click [[Save]].'),
       'advance' => 'next'],
      ['page' => 'db_settings.php', 'el' => '',
       'title' => _('That\'s the tour'),
       'text' => _('One more thing: when you plan a song session, the Tasks page asks which arrangement to use for each song, and the Song Plan page starts from it. The guide "Clean up a song after the migration" walks you through reviewing a song.'),
       'advance' => 'next'],
    ],
  ];

  $t['cleanup'] = [
    'title'    => _('Clean up a song after the migration'),
    'desc'     => _('Review one song for real: its sections and other details, then its arrangements and tags. Run it again on the next song until it feels routine.'),
    'group'    => 'migration',
    'access'   => 1,
    'start'    => 'list.php?freesql=song.NeedsWork%3D1',
    'show_sql' => 'SELECT COUNT(*) FROM song WHERE NeedsWork=1',
    'steps'    => [
      ['page' => 'list.php', 'el' => '',
       'title' => _('Clean up a song'),
       'text' => _('When songs were rebuilt from sections and languages merged, the work was done automatically, so every song was marked for review. This guide takes you through reviewing one song and marking it done. The changes you make are real. You can clean up other songs on your own or run this guide again if you want continued guidance.'),
       'advance' => 'next'],
      ['page' => 'list.php', 'el' => '#nav-main a.nav-cleanup', 'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('How many are left'),
       'text' => _('This count has to reach zero, rarely sung songs included: the old song data can\'t be retired until every song has been reviewed. Click it any time to come back to this list.'),
       'advance' => 'next'],
      ['page' => 'list.php', 'el' => '#songlist-table tbody tr:first td.title', 'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Pick a song'),
       'text' => _('Start with a song you know well.'),
       'do' => _('Click a song\'s title.'),
       'advance' => 'navigate', 'on' => '#songlist-table td.title a', 'allow' => '#songlist-table td.title', 'side' => 'right',
       'anchor' => true],
      ['page' => 'song.php', 'el' => '.lyrics-panel', 'side' => 'right', 'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Look it over'),
       'text' => _('Read through the song as it is now. Each block is a section, labelled with its type and language. The type was guessed based on indents made of spaces, so songs with no indents will just be verses with no chorus, bridge, etc. So check carefully - is anything missing, out of order or labeled wrongly?'),
       'advance' => 'next'],
      ['page' => 'song.php', 'el' => '#edit-song', 'side' => 'left', 'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Fix it in the editor'),
       'text' => _('The ⚠ on the button means the song still needs review.'),
       'do' => _('Click [[Edit This Song]].'),
       'advance' => 'navigate'],
      ['page' => 'edit.php', 'el' => '.edit-form-grid:first', 'side' => 'bottom', 'free' => true,
       'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Titles'),
       'text' => _('Check the Original Title, Translated Title, and Original Language. A song that used to be two copies, English and Japanese, took its titles from both.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first .sec-typelang', 'side' => 'left', 'free' => true,
       'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Type and Language'),
       'text' => _('Each section\'s Type and Language were guessed. Correct any that are wrong, in any section.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first .sec-btns', 'side' => 'top', 'align' => 'end', 'free' => true,
       'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('One part per box, in the right order'),
       'text' => _('If a box holds two parts, such as a verse and the chorus, split it: switch that box to [[Text]], put the cursor where the second part starts, and click [[Split at cursor]]. If one part was cut in two, [[Combine with Previous]] joins them again. ▲ and ▼ fix the order, and [[Remove]] takes out anything that isn\'t part of the song.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first .sec-alt-link:visible, #sections-list .sec-row:first .sec-variant:visible',
       'side' => 'top', 'free' => true, 'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Alternates'),
       'text' => _('Alternate… marks a section as another version of one that\'s already there, with the same type and language: a different translation or set of chords, for example. If the song had an alternate before you started, it came from a second copy of the song in the old data, so check that it belongs.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#sections-list .sec-row:first', 'side' => 'left', 'free' => true,
       'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Chords and words'),
       'text' => _('Look over the chords and words in [[Visual]] view. Click a chord to fix it, ✎ to fix a line\'s words, and [[R]] to mark a romaji line.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => '#remarks-audio', 'side' => 'right', 'free' => true,
       'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Remarks and audio'),
       'text' => _('Remarks now holds what used to be in several separate fields. Tidy it up if it reads oddly. Audio files now have a slot for each language, under Upload Audio.'),
       'advance' => 'next'],
      ['page' => 'edit.php', 'el' => 'div:has(> #save-reviewed), .edit-save-btn:first', 'on' => '.edit-save-btn',
       'url' => 'list.php?freesql=song.NeedsWork%3D1', 'saves' => true,
       'title' => _('Save'),
       'text' => _('If everything on this page is right, click [[Save & Mark Reviewed]]: the song leaves the Cleanup list. If you\'re not finished with this song\'s cleanup and want to find it again later, click [[Save Changes]] instead. Either way, arrangements come next, on the song page.'),
       'do' => _('Click one of these two buttons (or end the guide if you\'re just practicing).'),
       'advance' => 'navigate'],
      ['page' => 'song.php', 'el' => '#arrangements', 'side' => 'left', 'url' => 'list.php?freesql=song.NeedsWork%3D1',
       'title' => _('Arrangements'),
       'text' => _('An arrangement is the order you actually sing the sections in, with repeats. Songs that used to be two copies got "EN auto" and "JP auto": each section once, in order. Make sure they match how you sing the song. Add one or more bilingual arrangements if you sing it in both languages. Mark the one you use most with ★. To change one, click [[Edit]]; to add one, click [[New arrangement]]. When you\'re all done, click [[Next]].'),
       'advance' => 'next', 'goto' => 2, 'loop' => ['on' => '#arr-new, #arr-list .arr-edit', 'to' => 1]],
      ['page' => 'song.php', 'el' => $arr_dialog, 'side' => 'left', 'url' => 'list.php?freesql=song.NeedsWork%3D1', 'saves' => true, 'aside' => true,
       'title' => _('The arrangement editor'),
       'text' => _('Give it a name, then drag ☰ to put the sections in the order you sing them. Duplicate (the copy icon) repeats a section, and Remove (✕) leaves it out. [[Add omitted sections]] brings back anything missing, including the other language\'s sections.'),
       'do' => _('Click [[Save arrangement]] when it\'s right, or [[Cancel]].'),
       'advance' => 'click', 'on' => $arr_dialog_close, 'goto' => -1, 'optional' => true],
      ['page' => 'song.php', 'el' => '#tags', 'side' => 'top', 'url' => 'list.php?freesql=song.NeedsWork%3D1', 'saves' => true,
       'title' => _('Tags'),
       'text' => _('Tags help people find songs. A song that used to be two copies kept the tags of both, but some songs have none at all, which makes them hard to find by tag. Click [[Show unassigned tags]] to see the rest, tick any that fit, and click [[Save Tag Changes]].'),
       'advance' => 'next'],
      ['page' => 'song.php', 'el' => '',
       'title' => _('Done with this song?'),
       'text' => _('If you used [[Save & Mark Reviewed]], the song is off the Cleanup list and the count in the menu has gone down by one. If you used [[Save Changes]], it stays on the list, with ⚠ on its [[Edit This Song]] button, until you mark it reviewed.'),
       'again' => ['label' => _('Clean up another song'), 'to' => 2, 'url' => 'list.php?freesql=song.NeedsWork%3D1'],
       'advance' => 'next'],
    ],
  ];

  return $t;
}

/* Emits the active tour (from $_SESSION['tour']) and the scripts that run it. Called by footer(). */
function tour_footer() {
  $tours = tour_definitions();
  $id = $_SESSION['tour']['id'] ?? '';
  if (!isset($tours[$id]) || $_SESSION['access'] < $tours[$id]['access']) {
    unset($_SESSION['tour']);
    return;
  }
  $tour = $tours[$id];
  // The run is taken by the first page after Start, or by a tab that a "newtab" step opened (it brings the token).
  $claim = !empty($_SESSION['tour']['claim']) || ($_GET['tour_run'] ?? '') === $_SESSION['tour']['run'];
  unset($_SESSION['tour']['claim']);
  $steps = $tour['steps'];
  foreach ($steps as $i => $step) {
    if (empty($step['then'])) continue;
    $links = [];
    foreach ($step['then'] as $gid) {
      if (isset($tours[$gid]) && $_SESSION['access'] >= $tours[$gid]['access'])
        $links[] = ['url' => 'guides.php?start='.$gid, 'label' => $tours[$gid]['title']];
    }
    $steps[$i]['then'] = $links;
  }
  $js = [
    'id'     => $id,
    'run'    => $_SESSION['tour']['run'],
    'claim'  => $claim,
    'title'  => $tour['title'],
    'steps'  => $steps,
    'labels' => [
      'next'     => _('Next'),
      'previous' => _('Previous'),
      'done'     => _('Done'),
      'end'      => _('End guide'),
      'progress' => _('%1$s of %2$s'),
      'missing'  => _('(I can\'t find this on the page. You can end the guide and start it again from Guides.)'),
      'then'     => _('Continue with:'),
      'saves'    => _('Heads-up: saving here changes data that other users see.'),
    ],
  ];
?>
<style>
  .driver-popover.sambi-tour { font-family: arial, helvetica, sans-serif; max-width: 340px; }
  .sambi-tour .driver-popover-title { font-size: 17px; padding-right: 30px; }
  .sambi-tour .driver-popover-close-btn { width: 40px; height: 40px; font-size: 26px; line-height: 40px; color: #666; }
  .sambi-tour .tour-saves { margin-bottom: 8px; padding: 4px 8px; border-left: 4px solid var(--caution-medium); background: var(--caution-light); font-weight: bold; }
  .sambi-tour .driver-popover-next-btn { background-color: var(--guide-medium); border-color: var(--guide-medium); color: white; }
  .sambi-tour .driver-popover-next-btn:hover, .sambi-tour .driver-popover-next-btn:focus-visible { background-color: color-mix(in srgb, var(--guide-medium) 80%, black); }
  .sambi-tour .driver-popover-instruction { font-weight: bold; }
  .sambi-tour .tour-label { font-weight: normal; background: var(--input-bg); border: 1px solid var(--input-border); border-radius: 3px;
                            padding: 0 4px; -webkit-box-decoration-break: clone; box-decoration-break: clone; }
  /* Driver.js raises allowed elements above the overlay with z-index, which needs positioning and must
     beat an inline z-index (the jQuery UI datepicker sets one) */
  .driver-active td.driver-allowed-element, .driver-active th.driver-allowed-element,
  .driver-active button.driver-allowed-element { position: relative; }
  .driver-active .driver-allowed-element { z-index: var(--driver-allowed-z-index, 10001) !important; }
  .sambi-tour .tour-links { margin-top: 10px; padding-top: 2px; border-top: 1px solid #ddd; display: flex; gap: 18px; font-size: 14px; }
  .sambi-tour .tour-links a { color: var(--guide-medium); padding: 6px 0; }
  .sambi-tour .tour-again { margin-inline-end: 4px; }
  .sambi-tour .tour-then { margin-top: 10px; }
  .sambi-tour .tour-then a { color: var(--guide-medium); font-weight: bold; }
  #tour-paused, #tour-hidden, #tour-moved { position: fixed; right: 15px; bottom: 15px; z-index: 9000; background: white; padding: 10px 14px;
                 border-radius: 5px; box-shadow: 0 1px 10px #0006; max-width: 300px; font-size: 14px; }
  #tour-paused .buttons, #tour-hidden .buttons, #tour-moved .buttons { margin-top: 8px; display: flex; gap: 8px; }
  .tour-fly { position: fixed; z-index: 9001; border: 2px solid var(--guide-medium); border-radius: 5px; background: #fff8; pointer-events: none; }
  .tour-flash { animation: tour-flash 0.6s ease-in-out 2; }
  @keyframes tour-flash { 50% { box-shadow: 0 0 0 4px var(--guide-medium), 0 1px 10px #0006; } }
</style>
<div id="tour-paused" style="display:none">
  <div><?=sprintf(_('Guide paused: %s'), $tour['title'])?></div>
  <div class="buttons">
    <a id="tour-paused-resume" class="ui-button ui-corner-all" href="#"><?=_('Resume')?></a>
    <button type="button" id="tour-paused-end" class="ui-button ui-corner-all"><?=_('End guide')?></button>
  </div>
</div>
<div id="tour-hidden" style="display:none">
  <div><?=sprintf(_('Guide hidden: %s'), $tour['title'])?></div>
  <div class="buttons">
    <button type="button" id="tour-hidden-show" class="ui-button ui-corner-all"><?=_('Show guide')?></button>
    <button type="button" id="tour-hidden-end" class="ui-button ui-corner-all"><?=_('End guide')?></button>
  </div>
</div>
<div id="tour-moved" style="display:none">
  <div><?=_('The guide continues in the new tab.')?></div>
  <div class="buttons">
    <button type="button" id="tour-moved-ok" class="ui-button ui-corner-all"><?=_('OK')?></button>
  </div>
</div>
<div id="tour-links-template" style="display:none">
  <div class="tour-links"><a href="#" class="tour-hide"><?=_('Hide guide')?></a><a href="#" class="tour-restart"><?=_('Start over')?></a></div>
</div>
<script>window.sambiTour = <?=json_encode($js)?>;</script>
<?php
  load_scripts(['driver']);
  echo '<script src="js/tour.js?v='.filemtime('js/tour.js').'"></script>'."\n";
}
