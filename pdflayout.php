<?php
include("functions.php");
include("accesscontrol.php");
include("transpose.php");

if (isset($_GET['action']) && $_GET['action'] === 'PdfFormatData') {
  header('Content-Type: application/json;charset=utf-8');
  $name = mysqli_real_escape_string($db, $_GET['value'] ?? '');
  $sql = "SELECT TitleNumbering, TitleWithKey, Instruction, Credit, Chords, UseCapo, Romaji, Notes, UseColor FROM pdfformat WHERE FormatName = '$name'";
  $result = mysqli_query($db, $sql);
  if (!$result || mysqli_num_rows($result) == 0) {
    echo json_encode(['success' => false]);
  } else {
    echo json_encode(['success' => true, 'data' => mysqli_fetch_assoc($result)]);
  }
  exit;
}

// Record the layout as a usage session. songs = JSON, in order: [{sid, secs:[...]}, ...], where secs holds the
// song's SectionIDs with its cues among them: 123 = that SectionID, "c123" = that CueID.
if (($_POST['action'] ?? '') === 'UsageSave') {
  header('Content-Type: application/json;charset=utf-8');
  if ($_SESSION['access'] < 1) { echo json_encode(['success' => false, 'error' => _('Access denied.')]); exit; }
  $event_id = intval($_POST['event_id'] ?? 0);
  $use_date = $_POST['use_date'] ?? '';
  $songs = json_decode($_POST['songs'] ?? '', true);
  if (!$event_id || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $use_date) || !is_array($songs) || !$songs) {
    echo json_encode(['success' => false, 'error' => 'Missing parameters.']);
    exit;
  }
  if (empty($_POST['confirmed'])) {
    $old = [];
    $res = sqlquery_checked("SELECT song.OrigTitle, song.AltTitle FROM history LEFT JOIN song ON song.SongID=history.SongID ".
                            "WHERE EventID=$event_id AND UseDate='$use_date' ORDER BY UseOrder");
    while ($r = mysqli_fetch_object($res)) $old[] = title_combo($r->OrigTitle, $r->AltTitle);
    if ($old) { echo json_encode(['success' => false, 'exists' => $old]); exit; }
  }
  $cue_ids = array_column(mysqli_fetch_all(sqlquery_checked("SELECT CONCAT('c',CueID) FROM cue")), 0);
  $rows = [];
  foreach ($songs as $s) {
    $sid = intval($s['sid'] ?? 0);
    $song = mysqli_fetch_object(sqlquery_checked("SELECT SongID, OrigTitle, OrigLang FROM song WHERE SongID=$sid"));
    if (!$song) continue;
    $langOf = [];   // SectionID => language, for this song only
    $res = sqlquery_checked("SELECT SectionID, Language FROM section WHERE SongID=$sid");
    while ($r = mysqli_fetch_object($res)) $langOf[(int)$r->SectionID] = $r->Language;
    $list = array_filter(array_map('strval', $s['secs'] ?? []), fn($id) => isset($langOf[$id]) || in_array($id, $cue_ids, true));
    $secs = array_filter($list, 'ctype_digit');
    // No sections listed = the whole song: every language it has, or its original language if it has no sections.
    $sung = $secs ? array_map(fn($id) => $langOf[$id], $secs) : ($langOf ? array_values($langOf) : [$song->OrigLang]);
    $languages = implode(',', array_intersect(['en', 'jp'], $sung));
    $sections = implode(',', $list);
    if ($languages === '' || strlen($sections) > 1000) {
      echo json_encode(['success' => false, 'error' => sprintf(_('This song cannot be recorded as it is: %s'), $song->OrigTitle)]);
      exit;
    }
    $rows[] = [$sid, $sections, $languages];
  }
  save_usage_session($event_id, $use_date, $rows);
  echo json_encode(['success' => true, 'count' => count($rows)]);
  exit;
}

pageheader(_("Song Plan"), 1);


// Two ways in: a list of songs (from task.php), or a recorded usage session (from event_use.php),
// where each history row is one song with the sections and languages it was sung with.
$session_eid = intval($_GET['eid'] ?? 0);
$session_ud = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['ud'] ?? '') ? $_GET['ud'] : '';
$from_session = $session_eid && $session_ud !== '';
if ($from_session) {
  $result = sqlquery_checked("SELECT song.*, history.Sections AS UseSections, history.Languages AS UseLanguages ".
      "FROM history JOIN song ON song.SongID=history.SongID ".
      "WHERE history.EventID=$session_eid AND history.UseDate='$session_ud' ORDER BY history.UseOrder");
  $session_sids = [];
} else {
  $sql = "SELECT * from song WHERE SongID IN ($sid_list) ORDER BY FIELD(SongID,$sid_list)";
  if (!$result = mysqli_query($db,$sql)) die("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b><br><pre>[$sql]</pre>");
}

// One section's row in a song's list; also what "Add omitted sections" copies back in. data-lang and
// data-variant let that button tell which kinds of section (regular / which alternate set) are present.
function section_row($s, $markLang) {
  // Same codes as song.php's arrangement editor: language (and alternate) only when needed to tell rows apart.
  $code = ($s->abbr !== '' ? $s->abbr : '?').
          ($markLang && $s->language !== '' ? '('.strtoupper($s->language[0]).($s->variant ?: '').')' : '');
  $all = explode("\n", $s->lyrics);
  $notes = preg_grep('/^\s*\[n\]/i', $all);
  $sung = array_diff_key($all, $notes);
  $lines = count(preg_grep('/^\s*\[r\]/i', $sung, PREG_GREP_INVERT));   // romaji and notes lines not counted
  // Chords and markers removed, for the tooltip and the (CSS-truncated) snippet; notes go last so the
  // snippet starts with the sung words, and tapping it still shows them.
  $plain = trim(mb_ereg_replace("  ","&nbsp;&nbsp;",htmlspecialchars(preg_replace("#\[[^\[]*\]#","",implode("\n", array_merge($sung, $notes))),ENT_QUOTES)));
  $row = "    <li class='stanza' data-secid='".$s->id."' data-lang='".htmlspecialchars($s->language, ENT_QUOTES)."' data-variant='".(int)$s->variant."' title='".$plain."'>";
  $row .= "<div class=\"left\"><span class=\"drag-handle\">&#9776;</span><img src=\"graphics/print.gif\" class=\"print\" title=\"".htmlspecialchars(_('Turn output on or off'),ENT_QUOTES)."\">";
  $row .= "<img src='graphics/".(preg_match('/\[[^rRnN]/u',$s->lyrics) ? "guitar.gif' title=\"".htmlspecialchars(_('Turn chords on or off'),ENT_QUOTES)."\"" :
  "clear_pixel.gif' width='16'")." class='chords'>";
  $row .= "<span class=\"sec-code\">".htmlspecialchars($code, ENT_QUOTES).":</span><span class=\"sec-snippet\">".$plain."</span><span class=\"sec-lines\">(".$lines.")</span>";
  $row .= "</div><div class=\"right\"><img src=\"graphics/copy.gif\" class=\"copy\" title=\"".htmlspecialchars(_('Duplicate'),ENT_QUOTES)."\"><img src=\"graphics/delete.gif\" class=\"delete\" title=\"".htmlspecialchars(_('Remove'),ENT_QUOTES)."\"></div><div class=\"clear\"></div></li>\n";
  return $row;
}

function cue_row($cue) {
  return "    <li class=\"cue\" data-cue=\"".$cue->CueID."\" title=\"".htmlspecialchars($cue->SlideText,ENT_QUOTES)."\">".
      "<div class=\"left\"><span class=\"drag-handle\">&#9776;</span><img src=\"graphics/print.gif\" class=\"print\" title=\"".htmlspecialchars(_('Turn output on or off'),ENT_QUOTES)."\">".
      "<span class=\"sec-snippet\">".htmlspecialchars($cue->Name,ENT_QUOTES)."</span></div>".
      "<div class=\"right\"><img src=\"graphics/copy.gif\" class=\"copy\" title=\"".htmlspecialchars(_('Duplicate'),ENT_QUOTES)."\"><img src=\"graphics/delete.gif\" class=\"delete\" title=\"".htmlspecialchars(_('Remove'),ENT_QUOTES)."\"></div><div class=\"clear\"></div></li>\n";
}

$cues = [];   // "c123" => the cue with CueID 123
$cue_result = sqlquery_checked("SELECT CueID, Name, SlideText FROM cue ORDER BY ListOrder, CueID");
while ($cue = mysqli_fetch_object($cue_result)) $cues['c'.$cue->CueID] = $cue;
$cue_menu = '';
if ($cues) {
  $cue_menu = "<select class=\"add-cue\" title=\"".htmlspecialchars(_('Add a cue, such as prayer, to this song'),ENT_QUOTES)."\"><option value=\"\">"._('Cue')."</option>";
  foreach ($cues as $cue) $cue_menu .= "<option value=\"".$cue->CueID."\">".htmlspecialchars($cue->Name,ENT_QUOTES)."</option>";
  $cue_menu .= "</select>";
}

?>
<script>
var songs = {};
<?php
$html = '';
while ($song = mysqli_fetch_object($result)) {
  echo "songs['".$song->SongID."']={label:".json_encode(htmlspecialchars(title_combo($song->OrigTitle,$song->AltTitle),ENT_QUOTES)).",".
  "songkey:'".htmlspecialchars($song->SongKey,ENT_QUOTES)."',".
  "composer:'".($song->Composer!="" ? "By ":"").htmlspecialchars($song->Composer,ENT_QUOTES)."',".
  "copyright:'".($song->Copyright!="" && $song->Copyright!="Public Domain"?"©":"").htmlspecialchars($song->Copyright,ENT_QUOTES)."',".
  "instrshort:".json_encode(htmlspecialchars(mb_ereg_replace("\[[^\[]*\]","",$song->Instruction),ENT_QUOTES)).",".
  "instrlong:".json_encode(htmlspecialchars(mb_ereg_replace("\[|]","",$song->Instruction),ENT_QUOTES))."};\n";
  if ($from_session) $session_sids[$song->SongID] = 1;
  $songpat = $_GET['pat'.$song->SongID] ?? ($_GET['pattern'] ?? 'allparts');
  $secById = [];    // SectionID => section, in display order
  foreach (get_song_sections($song) as $s) if ($s->id > 0) $secById[$s->id] = $s;
  $main = array_keys(array_filter($secById, fn($s) => $s->variant == 0));
  $seq = [];        // what to lay out, in order, repeats allowed: SectionIDs, and cues as "c123"
  if ($from_session && preg_match('/(^|,)\d/', $song->UseSections)) {      // as recorded
    $seq = explode(',', $song->UseSections);
  } elseif ($from_session) {                                               // whole-song use: each once, in the languages sung, then any cues
    $sung = explode(',', $song->UseLanguages);
    $seq = array_merge(array_filter($main, fn($id) => in_array($secById[$id]->language, $sung, true)), explode(',', $song->UseSections));
  } elseif (substr($songpat,0,1)=="p" && ctype_digit(substr($songpat,1))) { // a specific stored pattern
    $pid = intval(substr($songpat,1));
    foreach (get_song_patterns($song) as $p) if ($p->id == $pid) { $seq = $p->sections; break; }
  } elseif ($songpat=="pattern") {                                         // the default (first) stored pattern
    $dp = get_song_patterns($song);
    if ($dp) $seq = $dp[0]->sections;
  }
  $seq = array_filter($seq, fn($id) => isset($secById[$id]) || isset($cues[$id]));   // ids since deleted drop out
  $seqSecs = array_filter($seq, fn($id) => isset($secById[$id]));
  if (!$seqSecs) {                                                          // "all"/"allparts"/fallback: each once, no alternates
    $seqSecs = $main;
    $seq = array_merge($main, $seq);
  }
  // Title choice ('o' original / 'a' translated / 'c' both): default to the language of the
  // arrangement's sections when they're all one language, otherwise both.
  $combo = title_combo($song->OrigTitle, $song->AltTitle);
  if ($combo !== $song->OrigTitle) {
    $langs = array_unique(array_map(fn($id) => $secById[$id]->language, $seqSecs));
    $ttDefault = (count($langs) === 1 && $song->OrigLang !== '') ? (reset($langs) === $song->OrigLang ? 'o' : 'a') : 'c';
    $titleHtml = "<select name=\"tt".$song->SongID."\" class=\"title-choice\">";
    foreach (['o' => $song->OrigTitle, 'a' => $song->AltTitle, 'c' => $combo] as $v => $t)
      $titleHtml .= "<option value=\"$v\"".($v === $ttDefault ? " selected" : "").">".htmlspecialchars($t, ENT_QUOTES)."</option>";
    $titleHtml .= "</select>";
  } else {
    $titleHtml = "<span class=\"title\">".htmlspecialchars($song->OrigTitle, ENT_QUOTES)."</span>";
  }
  $html .= "<li class=\"s".$song->SongID."t song".($secById ? "" : " empty")."\">".
  "<div class=\"left\"><span class=\"drag-handle\">&#9776;</span><span class=\"songnum\"></span>".$titleHtml."<span class=\"songkey\"></span>";
  if (preg_match("/^[A-G]/",$song->SongKey)) {
    $html .= " <span class=\"keytrans\">(".htmlspecialchars(_('Key'),ENT_QUOTES).":".preg_replace("/^([A-G][#b]?m?).*$/","$1",$song->SongKey)."<select name='trans".$song->SongID."'>\n";
    for ($i=-6;$i<6;$i++) {
      $html .= ($i==0 ? "<option value=\"0\" selected> </option>" : ("<option value=\"".($i<0?$i+12:$i)."\">".($i>0 ? ("+".$i) : $i)."</option>"));
    }
    $html .= "</select>";
    // Capo, preset from the song. data-keys = the song's key moved 0..11 semitones, so the JS can
    // name the chord shapes for any transpose + capo.
    $bk = base_key($song->SongKey);
    if ($bk !== '') {
      $keys = array_map(fn($k) => transpose($bk, $bk, $k), range(0, 11));
      $html .= " "._('Capo')."<select name=\"capo".$song->SongID."\" class=\"capo\" data-keys=\"".implode(',', $keys)."\">";
      for ($c = 0; $c <= 7; $c++)
        $html .= "<option value=\"$c\"".($c == $song->Capo ? " selected" : "").">".($c ? "$c → ".$keys[(12 - $c) % 12] : _('None'))."</option>";
      $html .= "</select>";
    }
    $html .= ")</span>\n";
  }
  $html .= "</div><div class=\"right\">".$cue_menu.
  ($secById ? "<span class=\"add-omitted plus-icon\" title=\"".htmlspecialchars(_('Add omitted sections'),ENT_QUOTES)."\">+</span>" : "").
  "<img src=\"graphics/copy.gif\" class=\"copy\" title=\"".htmlspecialchars(_('Duplicate'),ENT_QUOTES)."\">".
  "<img src=\"graphics/delete.gif\" class=\"delete\" title=\"".htmlspecialchars(_('Remove'),ENT_QUOTES)."\"></div><div class=\"clear\"></div>\n";
  $markLang = count(array_unique(array_column($secById, 'language'))) > 1 || array_filter($secById, fn($s) => $s->variant > 0);
  if ($seq) {
    $html .= "  <ul>\n";
    foreach ($seq as $id) $html .= isset($cues[$id]) ? cue_row($cues[$id]) : section_row($secById[$id], $markLang);
    $html .= "  </ul>\n";
  }
  // Every section once, for the + to copy back whichever are missing (it decides which kinds count).
  if ($secById) $html .= "  <template class=\"omitted-pool\">\n".implode('', array_map(fn($s) => section_row($s, $markLang), $secById))."  </template>\n";
  $html .= "</li>\n";
}
if ($from_session) $sid_list = implode(',', array_keys($session_sids));   // pdfgenerate/powerpoint still want it
?>
</script>
<style>
  #help-section, #layoutform { visibility:hidden; } /* shown after jQuery UI effects are applied */
  .help p { text-align:left; }

  #help-section { text-align:center; }
  .help h3, .help h4 { margin:0.3em 0 0.2em 0; }
  .help p { margin:0 0 0.7em 0; }
  .help ol { text-align:left; list-style:decimal; margin:0 0 0.7em 0; padding-left:2em; }
  .help summary { cursor:pointer; text-align:left; }
  .help summary h4 { display:inline; }
  .help-btn { margin: 0 20px 5px 20px; background-color: var(--secondary-dark); color: white; border: 1px solid var(--secondary-medium); font-weight: bold; font-size: 90%; }

  @media(min-width: 901px) {
    #layout { float:right; width:49%; }
    #settings { float:left; width:49%; }
  }

  div.output-section {
    border:2px solid var(--primary-medium);
    padding:8px;
    margin-bottom: 10px;
  }

  div.adjustments { border:1px solid var(--primary-medium); line-height:1.3em; }
  div.adjustments fieldset legend { font-weight:bold; font-style:italic; }
  div.adjustments h3 { margin-top:0; }
  div.adjustments div.indented { margin-left:1em; padding-left:2em; text-indent:-2em; }
  div.adjustments div.stanza-resets { text-indent:0; padding-left:0; }
  div.adjustments div.stanza-resets button { margin:2px 4px 2px 0; }
  div.adjustments div.side-by-side { display:flex; flex-wrap:wrap; column-gap:2em; }
  div.adjustments div.side-by-side>div { margin-bottom:1em; }
  div.adjustments.preset-needed { cursor:not-allowed; }
  div.adjustments.preset-needed > * { pointer-events:none; }
  div.adjustments label:has(input:disabled) { color:#999; }
  
  .drag-handle {
    display: inline-block;
    padding: 6px 6px;
    margin: -4px 6px -4px -4px;
    cursor: grab;
    color: #888;
    user-select: none;
    font-size: 22px;
    line-height: 1;
    vertical-align: middle;
  }
  .drag-handle:active { cursor: grabbing; }

  #layout ul, #layout ul li ul { list-style-type: none; margin: 0; padding: 0; }
  #layout ul li { margin: 3px 0 3px 0; padding: 4px; white-space:nowrap; background:#E0E0E0;
                  border: 1px solid var(--primary-medium); color: var(--primary-medium); }
  #layout ul li.song > div.left { font-weight: bold; }
  #layout .sec-code { flex: none; font-weight: bold; }
  #layout ul li.empty { background:#f0c0c0; border-color:#906060; }
  #layout ul li ul li { margin: 2px 3px 0px 10px; padding: 4px; white-space:nowrap; background:White; display:flex; align-items:center; }
  /* Section rows: the text shrinks (ellipsis) so the line count and icons stay on one line;
     a tap on the text shows all of it. */
  #layout ul li ul li > div.left { float:none; flex:1 1 auto; min-width:0; display:flex; align-items:center; }
  #layout ul li ul li > div.left > img { flex:none; }   /* else the 1px spacer standing in for the chord icon shrinks with long text */
  #layout ul li ul li > div.right { float:none; flex:none; }
  #layout ul li ul li > div.clear { display:none; }
  #layout .sec-snippet { flex:0 1 auto; min-width:0; overflow:hidden; text-overflow:ellipsis; margin:0 0.3em; cursor:pointer; }
  #layout .sec-snippet.expanded { white-space:pre-line; }
  #layout .sec-lines { flex:none; }
  #layout ul li ul li.copyright { background:#FFF0D0;}
  #layout ul li ul li.instr { background:#D0F0D0;}
  #layout ul li ul li.cue { background:#E0DCF8; font-weight:bold; }
  #layout select.add-cue { width: 5em; }   /* fits the Japanese label; without it, as wide as its longest cue */
  #layout ul li img, #layout ul li ul li img { margin:0 0 0 1em; }
  #layout ul li.colbreak, #layout ul li ul li.colbreak { border-top: 3px black solid; }
  #layout img.print, #layout img.chords { margin:0 0.5em 0 0; }
  .plus-icon { font-weight: bold; font-size: 1.3em; line-height: 1; color: steelblue; cursor: pointer; }
  #layout .add-omitted { display: none; margin: 0 0 0 1em; }   /* JS shows it when the song has sections to add */
  #layout select.title-choice { max-width: min(22em, 55vw); font-weight: bold; }
  #layout ul li.song > div.left { white-space: normal; }
  #layout .keytrans { white-space: nowrap; }
  .ui-accordion .ui-accordion-content { padding: 0.5em !important; }
  #usage-status { margin-left: 1em; padding: 4px 10px; border: 1px solid #2e7d32; border-radius: 4px;
                  background: #e6f4ea; color: #1b5e20; font-weight: bold; white-space: nowrap; }
</style>
<div id="help-section">
  <div class="help" id="pdf-help" title="<?=_('How to make a PDF for printing or tablet')?>">
    <p style="font-style: italic; font-size: 0.8rem"><?=_('Drag the title bar to move this help aside; it stays open while you work.')?></p>
    <h4><?=_('Sections and order')?></h4>
    <p><?=_('Drag sections (or even whole songs) into the order you want. Hover over any section to see the complete content.')?></p>
    <p><?=sprintf(
      _('Click %1$s to duplicate an item, %2$s to delete it, or %3$s to disable an item temporarily without deleting it.'),
      '<img src="graphics/copy.gif">',
      '<img src="graphics/delete.gif">',
      '<img src="graphics/print.gif">'
    )?></p>
    <p><?=sprintf(_('Click %s on a song to add back any of its sections that are not in the list.'), '<span class="plus-icon">+</span>')?></p>
    <p><?=_('Double-click a section to start a new column there (a new page, in a one-column layout). A black line marks the break; double-click again to remove it.')?></p>
    <h4><?=_('Cues')?></h4>
    <p><?=_('To mark where something else happens, such as prayer or the message, choose a cue from the "Cue" menu of a song.'
      .' It goes at the end of that song; if it belongs in the middle of the song, drag it up.')?></p>
    <p><?=_('In the PDF, a cue is one line that looks like instructions, as a reminder for the worship team.')?></p>
    <h4><?=_('Chords')?></h4>
    <p><?=sprintf(
      _('Selecting a layout preset will enable or disable all chords, but after that, you can show/hide them individually by clicking %s.'),
      '<img src="graphics/guitar.gif">'
    )?></p>
    <p><?=_('Next to the song title and key is a menu you can use to transpose the chords of that song in the PDF.')?></p>
    <p><?=_('The Capo menu next to it starts at the capo setting saved with the song, and writes the chords as a guitarist with that capo plays them.'
      .' "Use capo settings" in PDF Layout Options turns all the Capo menus on or off.')?></p>
    <h4><?=_('Preset and options')?></h4>
    <p><?=_('First select a PDF Layout Preset. Then you can optionally click on "PDF Layout Options" and'
      .' change any of those settings to customize your output.')?></p>
    <h4><?=_('How to use')?></h4>
    <p><?=_('When printing the PDF, for best results, turn off any setting that "fits" to the page - set to "actual size".')?></p>
<?php if ($_SESSION['access'] > 0) { ?>
    <h4><?=_('Changing or adding presets')?></h4>
    <p><?=_('"Edit presets" beside the preset menu opens a page where you can change the presets your church uses, or make new ones.')?></p>
    <h4><?=_('Changing or adding cues')?></h4>
    <p><?=_('The cues in the menu, and the slide text of each one, can be changed in DB Settings.')?></p>
<?php } ?>
  </div>
  <div class="help" id="pp-help" title="<?=_('How to make slides for PowerPoint or Keynote')?>">
    <p style="font-style: italic; font-size: 0.8rem"><?=_('Drag the title bar to move this help aside; it stays open while you work.')?></p>
    <h4><?=_('Sections and order')?></h4>
    <p><?=_('Drag sections (or even whole songs) into the order you want. Hover over any section to see the complete content.')?></p>
    <p><?=sprintf(
      _('Click %1$s to duplicate an item, %2$s to delete it, or %3$s to disable an item temporarily without deleting it.'),
      '<img src="graphics/copy.gif">',
      '<img src="graphics/delete.gif">',
      '<img src="graphics/print.gif">'
    )?></p>
    <p><?=sprintf(_('Click %s on a song to add back any of its sections that are not in the list.'), '<span class="plus-icon">+</span>')?></p>
    <p><?=_('(Chords are never used for slides.)')?></p>
    <h4><?=_('Cues')?></h4>
    <p><?=_('To mark where something else happens, such as prayer or the message, choose a cue from the "Cue" menu of a song.'
      .' It goes at the end of that song; if it belongs in the middle of the song, drag it up.')?></p>
    <p><?=_('Each cue makes a title slide of its own, even if title slides for songs are turned off. A cue with only a name and no slide text will appear in PDFs but won\'t generate a slide.')?></p>
<?php if ($_SESSION['access'] > 0) { ?>
    <p><?=_('The cues in the menu, and the slide text of each one, can be changed in DB Settings.')?></p>
<?php } ?>
    <h4><?=_('Slide Options')?></h4>
    <p><?=_('"Max lines per slide" decides whether several short sections share one slide. A single section is never split between slides,'
      .' so a very long one might overfill a slide by itself. Depending on the type of content and the font sizes your church uses,'
      .' be aware that the same number of lines might fit on one slide but not another.')?></p>
    <p><?=_('The defaults for all these options are set for your church as a whole. An admin user can change them in Admin Settings.')?></p>
    <h4><?=_('How to use')?></h4>
    <p><?=_('Save the .pptx file. It has no design of its own; your church\'s theme supplies every font, color and position.')?></p>
    <p><strong>Keynote:</strong> <?=_('Open the file, choose File > Change Theme, and pick your SambiDB theme.'
      .' Untick "Keep your style changes" every time; otherwise the slides keep the plain look of the file.')?></p>
    <p><strong>PowerPoint:</strong> <?=_('Open the file, choose Design > Themes (the More arrow) > Browse for'
      .' Themes, and pick your SambiDB theme (any PowerPoint file with the applicable layouts).')?></p>
    <details>
    <summary><h4><?=_('Setting up the theme (once)')?></h4></summary>
    <p><?=_('Make a SambiDB theme with a slide layout named exactly "Lyrics", and if you use title slides or cues, a second one named "Song Title".'
     .' In PowerPoint it can be any presentation (.pptx) that has them.'
     .' In Keynote, save it with File > Save Theme > Add to Theme Chooser, so it appears in Change Theme.')?></p>
    <p><?=_('"Lyrics": the title box shows the song title (and slide number if that option is used). The body text box holds'
      .' everything else, at these text levels:')?></p>
    <ol>
      <li><?=_('English lyrics')?></li>
      <li><?=_('Japanese lyrics')?></li>
      <li><?=_('Romaji, and the blank line between two sections')?></li>
      <li><?=_('Notes (lines prefaced with "[n]")')?></li>
      <li><?=_('Composer/copyright')?></li>
    </ol>
    <p><?=_('"Song Title" (if used): a body text box only, with the title at level 1 and, when both titles are shown, the'
      .' translated title at level 2. In PowerPoint, delete the title placeholder from this layout; hiding it'
      .' is not enough.')?></p>
    <p><?=_('Cues use the "Song Title" layout too: the text is at level 1, and any extra information (lines prefaced with "[n]")'
      .' is at level 4.')?></p>
    <p><?=_('Style each level (font, size, color, spacing) in the layouts.')?></p>
    <h5><?=_('Starter files')?></h5>
    <p><?=_('Instead of starting from scratch or from an existing presentation, you can use a starter file that already'
      .' has the two layouts and levels set up, then change the design to your taste. Choose the one for your'
      .' software and your screen\'s shape (16:9 or 4:3).')?></p>
    <p><strong>PowerPoint:</strong> <?=sprintf(
      _('Starter for %1$s16:9%3$s or %2$s4:3%3$s. Change the design in View > Slide Master and save it; that file is'
        .' your theme.'),
      '<a href="resources/SambiDB-starter-16x9.pptx" download>',
      '<a href="resources/SambiDB-starter-4x3.pptx" download>',
      '</a>'
    )?></p>
    <p><strong>Keynote:</strong> <?=sprintf(
      _('Starter for %1$s16:9%3$s or %2$s4:3%3$s (its line spacing is set for how Keynote spaces Japanese).'
        .' Double-click it and choose Add to Theme Chooser. To change the design, start a presentation with it,'
        .' change it in View > Edit Slide Layouts, then choose File > Save Theme > Add to Theme Chooser.'),
      '<a href="resources/SambiDB-starter-keynote-16x9.kth" download>',
      '<a href="resources/SambiDB-starter-keynote-4x3.kth" download>',
      '</a>'
    )?></p>
    </details>
  </div>
  <button class="help-btn ui-button ui-corner-all" id="pdf-help-btn"><?=_('Help for PDFs')?></button>
  <button class="help-btn ui-button ui-corner-all" id="pp-help-btn"><?=_('Help for Slides')?></button>
</div>

<form id="layoutform" action="pdfgenerate.php" method="get">
  <input type="hidden" name="sid_list" value="<?php echo $sid_list; ?>">
  <input type="hidden" id="order" name="order" value="">
  <input type="hidden" id="copy2" name="copy2" value="0">
  <input type="hidden" id="ilong" name="ilong" value="0">

  <div id="layout">
    <ul><?=$html?></ul>
    <template id="cue-rows"><?=implode('', array_map('cue_row', $cues))?></template>
  </div>

  <div id="settings">
<?php if ($_SESSION['access'] > 0) { ?>
    <!-- First, so the worship leader records what was sung before making the PDF or slides.
         These controls have no name on purpose: they must not ride along to pdfgenerate/powerpoint. -->
    <div id="usage-controls" class="output-section">
      <label><strong><?=_('Event:')?></strong>
        <select id="usage-event">
          <option value=""><?=_('Select...')?></option>
<?php
  $default_event = $from_session ? $session_eid : intval($_SESSION['default_event'] ?? 0);
  $result = sqlquery_checked("SELECT EventID, Event FROM event WHERE Active=1 ORDER BY IF(EventID=$default_event,0,1), Event");
  while ($row = mysqli_fetch_object($result)) {
    echo '          <option value="'.$row->EventID.'"'.($row->EventID == $default_event ? ' selected' : '').'>'.
         htmlspecialchars($row->Event, ENT_QUOTES, 'UTF-8')."</option>\n";
  }
?>
        </select></label>
      <label style="margin-left:1em; white-space:nowrap;"><strong><?=_('Date Used:')?></strong>
        <input type="text" id="usage-date" size="12" maxlength="10" value="<?=$session_ud?>"></label>
      <div>
        <button type="button" id="usage-save" class="ui-button ui-corner-all" style="font-size:120%; font-weight:bold; margin-top: 10px;"><?=_('Save as song usage')?></button>
        <span id="usage-status" style="display:none;">&#10004; <?=_('Song usage saved.')?></span>
      </div>
    </div>
<?php } ?>
    <div id="pdf-controls" class="output-section">
      <div style="margin-bottom:10px;"><label><strong><?=_('PDF Layout Preset')?>:</strong>
        <select id="formatname" name="formatname" size="1">
          <option value=""><?=_('Select...')?></option>
<?php
$sql = "SELECT FormatName FROM pdfformat ORDER BY ListOrder";
if (!$result = mysqli_query($db,$sql)) die("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b><br>($sql)<br>");
while ($row = mysqli_fetch_object($result)) {
  $name = htmlspecialchars($row->FormatName, ENT_QUOTES);
  echo  "          <option value=\"$name\">$name</option>\n";
}
?>
        </select></label>
<?php if ($_SESSION['access'] > 0) { ?>
        <a id="edit-preset" href="pdfformat_edit.php" target="_blank"><?=_('Edit presets')?></a>
<?php } ?>
      </div>
      <div class="accordion">
        <h3 style="padding-left:25px;"><?=_('PDF Layout Options')?></h3>
        <div class="adjustments preset-needed">
          <fieldset>
            <legend><?=_('Content Settings')?></legend>
            <div class="side-by-side">
              <div>
                <h5><?=_('Song numbering')?>:</h5>
                <div class="indented"><label><input type="radio" id="title-numnone" name="tnum" value="none" checked><?=_('None')?></label>
                <label><input type="radio" id="title-numbasic" name="tnum" value="basic">"1."</label>
                <label><input type="radio" id="title-numcircle" name="tnum" value="circle">"①"</label></div>
                <label style="display:block; margin-top:1em;"><input type="checkbox" id="title-key" name="tkey"><?=_('Include "[key]" after titles')?></label>
                <label style="display:block; margin-top:0.5em;"><input type="checkbox" id="use-capo" checked><?=_('Use capo settings (guitar chord sheet)')?></label>
              </div>
              <div>
                <h5><?=_('Romaji (lines prefaced with "[r]")')?>:</h5>
                <div class="indented"><label><input type="radio" id="romaji-chordless" name="romaji" value="chordless" checked><?=_('Show all lines, but omit chords on romaji')?></label></div>
                <div class="indented"><label><input type="radio" id="romaji-hide" name="romaji" value="hide"><?=_('Hide romaji')?></label></div>
                <div class="indented"><label><input type="radio" id="romaji-only" name="romaji" value="only"><?=_('Show <em>only</em> romaji (in sections that have it)')?></label></div>
                <div class="indented"><label><input type="radio" id="romaji-showall" name="romaji" value="showall"><?=_('Show all content')?></label></div>
                <label style="display:block; margin-top:1em;"><input type="checkbox" id="notes" name="notes" value="1" checked><?=_('Notes (lines prefaced with "[n]")')?></label>
              </div>
            </div>
            <div class="side-by-side">
              <div>
                <h5><?=_('Instructions')?>:</h5>
                <div class="indented"><label><input type="radio" id="instrshort" name="instr" value="short"><?=_('Short (omit "[text in brackets]")')?></label></div>
                <div class="indented"><label><input type="radio" id="instrlong" name="instr" value="long"><?=_('Long (include "[text]")')?></label></div>
                <div class="indented"><label><input type="radio" id="instrnone" name="instr" value="none" checked><?=_('None')?></label></div>
              </div>
              <div>
                <h5><?=_('Copyright info')?>:</h5>
                <div class="indented"><label><input type="radio" id="copyright-before" name="credit" value="before"><?=_('Before lyrics, one line')?></label></div>
                <div class="indented"><label><input type="radio" id="copyright-before-twoline" name="credit" value="before-twoline"><?=_('Before lyrics, two lines')?></label></div>
                <div class="indented"><label><input type="radio" id="copyright-after" name="credit" value="after"><?=_('After lyrics, one line')?></label></div>
                <div class="indented"><label><input type="radio" id="copyright-after-twoline" name="credit" value="after-twoline"><?=_('After lyrics, two lines')?></label></div>
                <div class="indented"><label><input type="radio" id="copyright-none" name="credit" value="none" checked><?=_('None')?></label></div>
              </div>
            </div>
            <h5><?=_('All-section actions')?>:</h5>
            <div class="indented stanza-resets">
              <button type="button" id="nochords" class="ui-button ui-corner-all"><?=_('Disable all chords')?></button>
              <button type="button" id="allchords" class="ui-button ui-corner-all"><?=_('Enable all chords')?></button>
              <button type="button" id="allprint" class="ui-button ui-corner-all"><?=_('Re-enable all output')?></button>
            </div>
          </fieldset>
          <fieldset>
            <legend><?=_('PDF Settings')?></legend>
            <?=_('Override paper size (optional)')?>: <select name="papersize" size="1">
            <option value="" selected> </option>
            <option value="a4">A4</option>
            <option value="b5">B5</option>
            <option value="a5">A5</option>
            </select>
            <label style="display:block; margin-top:1em;"><input type="checkbox" id="usecolor" name="color" value="yes" checked> <?=_('Use Color')?></label>
          </fieldset>
        </div>
      </div>
      <div>
        <input type="submit" id="pdfgenerate" name="submit" value="<?=_('Generate PDF')?>"
                  class="ui-button ui-corner-all" style="font-size:120%; font-weight:bold; margin-top: 10px;">
      </div>
    </div>

    <div id="powerpoint-controls" class="output-section">
      <div class="accordion">
        <h3 style="padding-left:25px;"><?=_('Slide Options (PowerPoint / Keynote)')?></h3>
        <div class="adjustments">
<?php slide_option_controls($_SESSION); ?>
        </div>
      </div>
      <div>
        <input type="submit" id="powerpoint" name="submit" value="<?=_('Generate slides (.pptx)')?>"
                  class="ui-button ui-corner-all" style="font-size:120%; font-weight:bold; margin-top: 10px;">
      </div>
    </div>
  </div>
</form>

<?php load_scripts(['jquery', 'jqueryui']); ?>
<script type="text/JavaScript" src="js/jquery.ui.touch-punch.min.js?v=<?=filemtime('js/jquery.ui.touch-punch.min.js')?>"></script>

<script type="text/JavaScript">
  $(document).ready(function(){

  var isTouch = window.matchMedia('(pointer:coarse)').matches;
  $(".help").dialog({
    autoOpen: false,
    width: 450,
    draggable: !isTouch,
    resizable: !isTouch,
    open: function() {
      // Never taller than the window, so the title bar (drag handle, close button) stays reachable
      $(this).dialog('option', 'width', Math.min(450, $(window).width() - 20))
             .dialog('option', 'maxHeight', $(window).height() - 20)
             .dialog('option', 'position', { my: 'center', at: 'center', of: window });
    }
  });
  $("#pdf-help-btn").click(function() {
    $("#pdf-help").dialog("open");
  });
  $("#pp-help-btn").click(function() {
    $("#pp-help").dialog("open");
  });

  $(".accordion").accordion({
    collapsible: true,
    active: false
  });

  // Where notes go only matters when they're included
  $("#pp-notes").change(function() {
    $("[name=pp_notepos]").prop("disabled", !this.checked);
  }).change();

  var sortableOptions = {
    placeholder: "ui-state-highlight",
    handle: ".drag-handle"
  };
  $("#layout ul").sortable(sortableOptions);

  // Reveal all the stuff that was twitching during setup
  $("#help-section").css("visibility","visible");
  $("#layoutform").css("visibility","visible");

  // Block interaction with PDF Layout Options until a preset is selected
  $("#pdf-controls .adjustments").click(function() {
    if ($(this).hasClass('preset-needed')) {
      alert(<?=json_encode(_('Please select a layout preset first.'))?>);
    }
  });

  $("#formatname").change(function(e) {
    var preset = $(this).val();
    $("#pdf-controls .adjustments").toggleClass('preset-needed', preset === '');
    $("#edit-preset").attr("href", "pdfformat_edit.php" + (preset === '' ? '' : '?name=' + encodeURIComponent(preset)));
    if (preset === '') return;
    // Get options based on newly selected format, and change as needed on page
    $.getJSON("pdflayout.php", {
      action:'PdfFormatData',
      value:preset
    }).done(function(r) {
      $('#title-num'+r.data.TitleNumbering).click();
      $('#title-key').prop('checked',(r.data.TitleWithKey=="1"));
      $('#title-key').change();
      $('#instr'+r.data.Instruction).click();
      $('#copyright-'+r.data.Credit).click();
      if (r.data.Chords=="1") $('#allchords').click(); else $('#nochords').click();
      $('#use-capo').prop('checked', r.data.UseCapo=="1").change();
      $('#romaji-'+r.data.Romaji).click();
      $('#notes').prop('checked', r.data.Notes=="1");
      $('#usecolor').prop('checked',(r.data.UseColor=="1"));
    });
  });

// ACTIONS RELATED TO SONG TITLES
  $("[id^='title']").click(function(e) {
    linkid = this.id;
    //e.preventDefault();
    $("#layout ul li.song").each(function() {
      thisid = this.className.match(/s([0-9]+)/)[1];
      switch(linkid) {
        case "title-numnone":
          $(this).children("div.left").children("span.songnum").html("");
          break;
        case "title-numcircle":
          $(this).children("div.left").children("span.songnum").html("(#) ");
          break;
        case "title-numbasic":
          $(this).children("div.left").children("span.songnum").html("#. ");
      }
    });
  });
  $('#title-key').change(function(e) {
    $("#layout ul li.song").each(function() {
      thisid = this.className.match(/s([0-9]+)/)[1];
      $(this).children("div.left").children("span.songkey").html( $('#title-key').is(':checked') && songs[thisid].songkey.length ? (" ["+songs[thisid].songkey+"]") : "");
    });
  });

// CAPO MENUS
  // Names the chord shapes in a song's capo menu for transpose t (the trans select's 0..11).
  function relabelCapo($capo, t) {
    var keys = $capo.attr('data-keys').split(',');
    $capo.children('option').each(function(c) {
      if (c) $(this).text(c + ' → ' + keys[(t - c + 12) % 12]);
    });
  }
  // A transpose change moves the capo so the guitarist keeps the same chord shapes, unless that
  // would take it past fret 7; then it comes off. Same rule as edit.php's Transpose tool.
  $("select[name^=trans]").each(function() {
    var $capo = $(this).siblings('select.capo');
    $(this).data('prev', +$(this).val());
    if ($capo.length) relabelCapo($capo, +$(this).val());
  }).on('change', function() {
    var $capo = $(this).siblings('select.capo');
    var t = +$(this).val();
    if ($capo.length) {
      var c = +$capo.val();
      if (c) {
        c = ((c + t - $(this).data('prev')) % 12 + 12) % 12;
        $capo.val(c > 7 ? 0 : c);
      }
      relabelCapo($capo, t);
    }
    $(this).data('prev', t);
  });
  // Off = a sheet for the rest of the band: the capo menus are greyed out and not sent.
  $('#use-capo').change(function() {
    $('select.capo').prop('disabled', !this.checked);
  });


// ACTIONS RELATED TO ADDING/REMOVING INSTRUCTIONS
  $("input[id^='instr']").click(function() {
    linkid = this.id;
    $("#layout ul li ul li.instr").remove();
    if (linkid != "instrnone") {
      $("#layout ul li.song").each(function() {
        thisid = this.className.match(/s([0-9]+)/)[1];
        if (songs[thisid][linkid].length) {
          $(this).children("ul").prepend('<li class="s'+thisid+'i instr" title="'+songs[thisid][linkid]+
              '"><div class="left"><span class="drag-handle">&#9776;</span><img src="graphics/print.gif" class="print" title="<?=htmlspecialchars(_('Turn output on or off'),ENT_QUOTES)?>"><span class="sec-snippet"><strong><?=htmlspecialchars(_('Instructions'),ENT_QUOTES)?></strong> ('+
              songs[thisid].label+')</span></div><div class="right"><img src="graphics/delete.gif" class="delete" title="<?=htmlspecialchars(_('Remove'),ENT_QUOTES)?>"></div><div class="clear"></div></li>');
        }
      });
    }
    $("#ilong").val(linkid=='instrlong'?'1':'0');
  });

// ACTIONS RELATED TO ADDING/REMOVING CREDITS
  $("input[id^='copyright']").click(function() {
    linkid = this.id;
    $("#layout ul li ul li.copyright").remove();
    if (linkid != "copyright-none") {
      $("#layout ul li.song").each(function() {
        thisid = this.className.match(/s([0-9]+)/)[1];
        if (songs[thisid].composer.length || songs[thisid].copyright.length) {
          html = '<li class="s'+thisid+'c copyright" title="'+
              songs[thisid].composer+(linkid.match(/twoline/)?'\n':'; ')+songs[thisid].copyright+
              '"><div class="left"><span class="drag-handle">&#9776;</span><img src="graphics/print.gif" class="print" title="<?=htmlspecialchars(_('Turn output on or off'),ENT_QUOTES)?>"><span class="sec-snippet"><strong><?=htmlspecialchars(_('Copyright info'),ENT_QUOTES)?></strong> ('+
              songs[thisid].label+')</span></div><div class="right"><img src="graphics/delete.gif" class="delete" title="<?=htmlspecialchars(_('Remove'),ENT_QUOTES)?>"></div><div class="clear"></div></li>';
          if (linkid.match(/before/)) $(this).children("ul").prepend(html); else append_before_cues($(this), html);
        }
      });
    }
    $("#copy2").val(linkid.match(/twoline/)?'1':'0');
  });

// ACTIONS RELATED TO GUITAR CHORD TOGGLE ICONS
  $("#layout").on("click","img.chords",function() {
    if ($(this).attr("src") == "graphics/guitar.gif")  $(this).attr("src","graphics/noguitar.gif");
    else  $(this).attr("src","graphics/guitar.gif");
  });
  $("#allchords").click(function() {
    $("img[src='graphics/noguitar.gif']").attr("src","graphics/guitar.gif");
  });
  $("#nochords").click(function() {
    $("img[src='graphics/guitar.gif']").attr("src","graphics/noguitar.gif");
  });

// ACTIONS RELATED TO PRINT TOGGLE ICONS
  $("#layout").on("click","img.print",function() {
    if ($(this).attr("src") == "graphics/print.gif")  $(this).attr("src","graphics/noprint.gif");
    else  $(this).attr("src","graphics/print.gif");
  });
  $("#allprint").click(function() {
    $("img[src='graphics/noprint.gif']").attr("src","graphics/print.gif");
  });

// ACTIONS RELATED TO COPY ICONS
  $("#layout").on("click","img.copy",function() {
    var original = $(this).closest("li");
    var cloned = $(original).clone(true,true);
    // A copied sortable list still belongs to the original song, so a copied song needs a new one.
    $(cloned).children("ul").replaceWith(function() {
      return $("<ul>").append($(this).children()).sortable(sortableOptions);
    });
    $(original).after($(cloned));
  });
// ACTIONS RELATED TO DELETE ICONS
  $("#layout").on("click","img.delete",function() {
    $(this).closest("li").remove();
  });

// ACTIONS RELATED TO ADDING CUES
  $("#layout").on("change", ".add-cue", function() {
    var $song = $(this).closest("li.song");
    if (!$song.children("ul").length) $("<ul>").appendTo($song).sortable(sortableOptions);   // a song with no sections
    var $row = $($("#cue-rows")[0].content.querySelector("[data-cue='" + $(this).val() + "']")).clone();
    $song.children("ul").append($row).sortable("refresh");
    $(this).val("");
    usage_unsaved();
  });
  // In: a song's <li>, and what to add. Adds it at the end of the song, but before any cues there.
  function append_before_cues($song, rows) {
    var $last = $song.find("> ul > li:not(.cue)").last();
    if ($last.length) $last.after(rows); else $song.children("ul").prepend(rows);
  }

// ACTIONS RELATED TO ADDING OMITTED SECTIONS
  // In: a song's <li>. Out: the rows its + would add: sections missing from its list; regular ones
  // only, unless the list has alternates, and then only kinds (language + alternate set) already there.
  function omitted_rows($song) {
    var pool = $song.children("template.omitted-pool")[0];
    if (!pool) return $();
    var have = {}, kinds = {}, hasAlt = false;
    $song.find("> ul > li.stanza").each(function() {
      have[$(this).data("secid")] = true;
      kinds[$(this).data("lang") + "/" + $(this).data("variant")] = true;
      if ($(this).data("variant") > 0) hasAlt = true;
    });
    return $(pool.content.querySelectorAll("li.stanza")).filter(function() {
      var $row = $(this);
      if (have[$row.data("secid")]) return false;
      return hasAlt ? kinds[$row.data("lang") + "/" + $row.data("variant")] === true : $row.data("variant") == 0;
    });
  }
  // In: nothing. Out: each song's + shows only while it has something to add.
  function refresh_add_omitted() {
    $("#layout > ul > li.song").each(function() {
      $(this).find("> div.right > .add-omitted").toggle(omitted_rows($(this)).length > 0);
    });
  }
  $("#layout").on("click", ".add-omitted", function() {
    var $song = $(this).closest("li.song");
    append_before_cues($song, omitted_rows($song).clone());
    $song.children("ul").sortable("refresh");
    refresh_add_omitted();
    usage_unsaved();
  });
  $("#layout").on("click", "img.copy, img.delete", refresh_add_omitted);
  refresh_add_omitted();
// TAP A SECTION'S TEXT TO SEE ALL OF IT
  $("#layout").on("click", ".sec-snippet", function() {
    $(this).toggleClass("expanded");
  });
// DOUBLE-CLICK TO TOGGLE COLUMN BREAK
  $("#layout").on("dblclick","li",function(e) {
    e.stopPropagation();
    $(this).toggleClass("colbreak");
  });

// RECORD THE LAYOUT AS SONG USAGE
  $("#usage-date").datepicker({ dateFormat: "yy-mm-dd" });

  // Out: the songs as laid out, each with its section ids and cues in order (output on/off is ignored).
  function usage_songs() {
    var list = [];
    $("#layout > ul > li.song").each(function() {
      var secs = [];
      $(this).find("li.stanza, li.cue").each(function() {
        secs.push($(this).hasClass("cue") ? "c" + $(this).data("cue") : $(this).data("secid"));
      });
      list.push({ sid: this.className.match(/s([0-9]+)/)[1], secs: secs });
    });
    return list;
  }

  function usage_save(confirmed) {
    $.post("pdflayout.php", {
      action: "UsageSave",
      event_id: $("#usage-event").val(),
      use_date: $("#usage-date").val(),
      songs: JSON.stringify(usage_songs()),
      confirmed: confirmed ? 1 : ""
    }, function(r) {
      if (r.success) {
        $("#usage-status").show();
      } else if (r.exists) {
        if (confirm(<?=json_encode(_('There is already a song session for this event and date. Replace it?'))?> + "\n\n" + r.exists.join("\n"))) usage_save(true);
      } else {
        alert(r.error);
      }
    }, "json");
  }

  // "Saved" stays until something that would be saved differently changes.
  function usage_unsaved() { $("#usage-status").hide(); }
  $("#usage-event, #usage-date").on("change", usage_unsaved);
  $("#layout").on("sortupdate", usage_unsaved);
  $("#layout").on("click", "img.copy, img.delete", usage_unsaved);

  $("#usage-save").click(function() {
    usage_unsaved();
    if ($("#usage-event").val() === "") { alert(<?=json_encode(_('Please select an event.'))?>); return; }
    try {
      if ($("#usage-date").val() === "") throw 0;
      $.datepicker.parseDate("yy-mm-dd", $("#usage-date").val());
    } catch (err) {
      alert(<?=json_encode(_('Date is invalid.'))?>);
      return;
    }
    usage_save(false);
  });

// DIFFERENTIATE BETWEEN PDF AND TXT GENERATION
  $("#layoutform input[type='submit']").click(function(e) {
    $("#layoutform").attr("action", $(this).attr("id")+'.php');
    if ($(this).attr("id") == 'powerpoint')  $("#layoutform").attr("target", '_blank');
  });

// PREP FOR SUBMIT
  $("#layoutform").submit(function(e) {
    /* e.preventDefault();  //need to manually submit so I can do actions afterward */
    action = $(this).find("input[type=submit]:focus").attr("id");

    if (action == 'pdfgenerate' && $("#formatname").val() == "") {
      alert(<?=json_encode(_('Please select a layout preset first.'))?>);
      return false;
    }
    var items = [];
    $('#layout ul li').each(function() { // For each song title
      if (!$(this).children("div").children("img[src='graphics/noprint.gif']").length) {  //build the form field with the parts in order
        // A section is its bare SectionID; a cue is c<CueID>; a song's title/instructions/credit is s<SongID>t/i/c.
        items.push(($(this).hasClass("colbreak") ? "br-" : "")+
            ($(this).hasClass("stanza") ? $(this).data("secid") : $(this).hasClass("cue") ? "c"+$(this).data("cue") :
              this.className.match(/(s[0-9]+[tic])/)[1])+
            ($(this).children("div").children("img[src='graphics/guitar.gif']").length ? "-ch" : ""));
      }
    });
    $("#order").val(items);
    // DISABLE TRANSPOSE AND CAPO SETTINGS THAT ARE SIMPLY ZERO (to save space in URL)
    $("select[name^=trans], select.capo").each(function(){
      if ($(this).val() == 0)  $(this).prop('disabled', true);
    });

    /* $(this).submit();  //now go ahead and send the URL */

    // REENABLE THE TRANSPOSE AND CAPO SETTINGS AFTER SUBMISSION (in case the user wants to use this page again)
    setTimeout(function(){
      $("select[name^=trans]").prop('disabled', false);
      $('#use-capo').change();
    },1000);
  })
});
</script>
<?php footer(); ?>