<?php
include("functions.php");
include("accesscontrol.php");
include("transpose.php");

$sid = $_POST['sid'] ?? $_GET['sid'] ?? '';
if (!ctype_digit((string)$sid)) die("SongID not passed.");
$sid = (int)$sid;

// The Tags box contents: [the song's own tags, all the others (editors only)], as checkbox labels.
// Japanese runs get lang="ja" so word-break: auto-phrase can break them at phrase boundaries; a
// slash may end a line. The name is one <span> so it is one flex item: separate items would lose
// the space before the Japanese.
function tag_boxes($sid) {
  $mine = $other = '';
  $result = sqlquery_checked("SELECT t.TagID, t.Tag, st.SongID FROM tag t ".
      "LEFT JOIN songtag st ON t.TagID=st.TagID AND st.SongID=".(int)$sid." ORDER BY t.Tag");
  while ($row = mysqli_fetch_object($result)) {
    $name = preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}\x{3000}-\x{303F}\x{30FB}\x{30FC}\x{FF00}-\x{FFEF}]+/u',
                         '<span lang="ja">$0</span>', str_replace('/', '/<wbr>', d2h($row->Tag)));
    $item = '<label class="label-n-checkbox"><input type="checkbox" name="tags[]" value="'.$row->TagID.'"'.
            ($row->SongID ? ' checked' : '').'><span>'.$name."</span></label>\n";
    if ($row->SongID) $mine .= $item;
    elseif ($_SESSION['access'] > 0) $other .= $item;
  }
  return [$mine, $other];
}

// Tag changes, saved by AJAX from the Tags box: the ticked boxes become the song's tags.
if (($_POST['action'] ?? '') === 'TagsSave') {
  header('Content-Type: application/json; charset=utf-8');
  if ($_SESSION['access'] < 1) { echo json_encode(['success' => false, 'error' => _('Access denied.')]); exit; }
  $have = [];
  $res = sqlquery_checked("SELECT TagID FROM songtag WHERE SongID=$sid");
  while ($r = mysqli_fetch_row($res)) $have[] = (int)$r[0];
  $want = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['tags'] ?? [])))));
  $st = mysqli_prepare($db, "DELETE FROM songtag WHERE SongID=? AND TagID=?");
  foreach (array_diff($have, $want) as $tagid) { mysqli_stmt_bind_param($st, 'ii', $sid, $tagid); mysqli_stmt_execute($st); }
  $st = mysqli_prepare($db, "INSERT INTO songtag (SongID, TagID) VALUES (?, ?)");
  foreach (array_diff($want, $have) as $tagid) { mysqli_stmt_bind_param($st, 'ii', $sid, $tagid); mysqli_stmt_execute($st); }
  [$mine, $other] = tag_boxes($sid);
  echo json_encode(['success' => true, 'message' => _('Tag changes saved.'), 'mine' => $mine, 'other' => $other]);
  exit;
}

// Delete the song and everything of its own. Only a song with no usage history can go.
if (($_POST['action'] ?? '') === 'SongDelete') {
  header('Content-Type: application/json; charset=utf-8');
  if ($_SESSION['access'] < 1) { echo json_encode(['success' => false, 'error' => _('Access denied.')]); exit; }
  if (sql_single("SELECT COUNT(*) FROM history WHERE SongID=$sid") > 0) {
    echo json_encode(['success' => false, 'error' => _('This song has usage history, so it cannot be deleted.')]);
    exit;
  }
  mysqli_begin_transaction($db);
  foreach (['pattern', 'section', 'songtag'] as $table) sqlquery_checked("DELETE FROM $table WHERE SongID=$sid");
  sqlquery_checked("UPDATE user SET Basket=TRIM(BOTH ',' FROM REPLACE(CONCAT(',',Basket,','), ',$sid,', ',')) ".
                   "WHERE FIND_IN_SET('$sid', Basket)");
  sqlquery_checked("DELETE FROM song WHERE SongID=$sid LIMIT 1");
  mysqli_commit($db);
  $_SESSION['basket'] = array_values(array_diff($_SESSION['basket'] ?? [], [$sid]));
  foreach (array_merge(glob(CLIENT_PATH."/audio/s$sid.mp3"), glob(CLIENT_PATH."/audio/s$sid-*.mp3")) as $file)
    if (!@unlink($file)) error_log("SambiDB: could not delete $file after deleting its song");
  echo json_encode(['success' => true, 'message' => _('Song deleted.')]);
  exit;
}

$result = sqlquery_checked("SELECT * FROM song WHERE SongID=$sid");
if (mysqli_num_rows($result) == 0) die("<b>".sprintf(_('Song not found (ID: %s).'), $sid)."</b>");
$song = mysqli_fetch_object($result);

$isConverted = song_has_sections($sid);
$sections = $isConverted ? get_song_sections($song) : [];
$effectiveLyrics = $isConverted ? implode("\n", array_map(fn($s) => $s->lyrics, $sections)) : $song->Lyrics;
$haschords = preg_match('/\[[^rRnN]/u', $effectiveLyrics);
$hasromaji = preg_match('/\[r\]/iu', $effectiveLyrics);
$hasnotes = preg_match('/^\s*\[n\]/imu', $effectiveLyrics);
$hasalt = (bool)array_filter($sections, fn($s) => $s->variant > 0);
$langs = array_values(array_unique(array_filter(array_column($sections, 'language'))));   // in display order

// Arrangement editor data (editors only; patterns reference saved section ids).
$arrEnabled  = ($_SESSION['access'] > 0) && $isConverted;
$arrPool     = array();
$arrPatterns = array();
if ($arrEnabled) {
  $arrJP = ($_SESSION['lang'] ?? '') === 'ja_JP';
  $markLang = count($langs) > 1 || $hasalt;
  foreach ($sections as $s) {
    if ($s->id < 1) continue;
    $label = $arrJP ? ($s->label_jp ?: $s->label_en) : ($s->label_en ?: $s->label_jp);
    if ($label === '') $label = $s->abbr;
    if ($markLang && $s->language !== '') $label .= ' · '.section_lang_tag($s);
    $lines = explode("\n", $s->lyrics);
    $notes = preg_grep('/^\s*\[n\]/i', $lines);   // last, so the snippet starts with the sung words
    $snip = implode("\n", array_merge(array_diff_key($lines, $notes), $notes));
    $snip = trim(preg_replace('/\s+/', ' ', preg_replace('/\[[^\]]*\]/', '', $snip)));
    $code = $s->abbr;
    if ($markLang && $s->language !== '') $code .= '('.strtoupper($s->language[0]).($s->variant ?: '').')';
    $arrPool[] = array('id' => $s->id, 'code' => $code, 'label' => $label, 'snippet' => mb_substr($snip, 0, 40));
  }
  foreach (get_song_patterns($song) as $p)
    $arrPatterns[] = array('id' => $p->id, 'label' => $p->label, 'is_default' => $p->is_default, 'sections' => $p->sections);
}

// Display preferences: GET params override session
$showChords = isset($_GET['chords']) ? !empty($_GET['chords']) : (!empty($_SESSION['show_chords']) ? true : false);
$showRomaji = isset($_GET['romaji']) ? !empty($_GET['romaji']) : (!empty($_SESSION['show_romaji']) ? true : false);
$showNotes = ($_SESSION['show_notes'] ?? 1) == 1;

pageheader(sprintf(_('Song: %s'), htmlspecialchars($song->OrigTitle, ENT_QUOTES, 'UTF-8')), 1);
?>
<style>
/* Main layout grid */
.song-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 20px;
  flex-wrap: wrap;
  gap: 10px;
}

.song-header h1 {
  margin: 10px 0;
  flex: 1 1 auto;
}

/* Basket toggle button */
#basket-toggle {
  margin: 10px auto 0;
  padding: 10px 20px;
  font-weight: bold;
  border: 2px solid #51579A;
  border-radius: 5px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  transition: all 0.2s ease;
}

#basket-toggle.in-basket {
  background-color: #51579A;
  color: white;
}

#basket-toggle:not(.in-basket) {
  background-color: #d7e4f9;
  color: #51579A;
}

#basket-toggle:hover {
  opacity: 0.85;
}

/* Stack both labels in one grid cell so width = wider of the two */
.basket-label-stack {
  display: inline-grid;
  text-align: center;
}
.basket-label-stack > span {
  grid-area: 1 / 1;
  visibility: hidden;
}
#basket-toggle.in-basket .basket-label-stack > .lbl-in,
#basket-toggle:not(.in-basket) .basket-label-stack > .lbl-out {
  visibility: visible;
}


/* Content grid */
.song-content {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 20px;
  margin-bottom: 30px;
}

/* Lyrics panel */
.lyrics-panel {
  border: 2px solid #51579A;
  padding: 10px;
  background-color: #ffffff;
}

.lyrics {
  /*font-family: Arial, Helvetica, sans-serif;*/
  font-size: 16px;
  margin-top: 0;
  margin-bottom: 0;
  text-indent: -30px;
  padding-left: 30px;
  white-space: pre-wrap;
}

.chordlyrics {
  /*font-family: Arial, Helvetica, sans-serif;*/
  font-size: 16px;
  margin: 6px 0 0 0;
  white-space: pre-wrap;
  text-indent: -30px;
  padding-left: 30px;
}

.chordlyrics ruby {
  ruby-align: start;
}

.chordlyrics rt {
  margin-bottom: 3px;
}
.chordlyrics rt span {
  font-size: 16px;
  font-weight: bold;
  color: #E00000;
  position: relative;
  width: 1px;
  top: 2px;
}
/* ♯, ♭ and chord numbers: raised and small, without making the line taller */
.chordlyrics rt sup, .chords sup, #remarks sup {
  font-size: 80%;
  line-height: 0;
  vertical-align: 0.4em;
}
.chordlyrics rt sup.acc, .chords sup.acc, #remarks sup.acc {
  font-size: 85%;
  vertical-align: 0.35em;
}

.smallspace {
  font-size: 11px;
  margin-bottom: 0;
  margin-top: 0;
  /*font-family: Arial, Helvetica, sans-serif;*/
}

.section-label {
  font-size: 12px;
  font-weight: bold;
  color: #85001f;
  opacity: 0.85;
  margin: 4px 0 0;
}

/* [n] notes: a side note for worshippers, not lyrics. Consecutive notes share one unbroken rule. */
.notes {
  font-size: 14px;
  color: #555;
  border-left: 3px solid var(--highlight);
  padding: 1px 0 1px 8px;
  white-space: pre-wrap;
}
:not(.notes) + .notes { margin-top: 6px; }
.lyrics-panel.hide-notes .notes, .lyrics-panel.hide-notes .notes-only { display: none; }

<?php
if (!$showChords) {
  echo ".chordlyrics, .chords { display:none; }\n";
} else {
  echo ".chordshidden { display:none; }\n";
}
if (!$showRomaji) {
  echo ".romaji { display:none; }\n";
}
?>


.audio-lang { font-size: 0.9em; margin-top: 4px; }

/* Audio loop toggle states */
.audioloop.enabled {
  position: relative;
}

.audioloop.enabled:after {
  content: "✔";
  color: red;
  font-weight: bold;
  position: absolute;
  right: -7px;
  top: 0;
}

.checkboxes {
  border-top: 2px solid #85001f;
  padding: 10px;
}

/* Tags in newspaper columns, alphabetical reading down; JS sets column-width from the labels
   themselves (12em is only the no-JS fallback). The song's own tags show; the rest wait for
   "Show unassigned tags". auto-phrase is Chromium-only; other browsers keep normal breaking. */
.tag-columns { column-width: 12em; column-gap: 1.5em; }
.tag-columns .label-n-checkbox {
  display: flex; margin: 0 0 3px; break-inside: avoid;
  word-break: auto-phrase; overflow-wrap: anywhere; text-wrap: pretty;
}
.tag-columns .label-n-checkbox input { flex: none; }
#tags > .ui-button { margin-bottom: 6px; }   /* room between the two when they wrap on a phone */
#status-msg {
  position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%);
  padding: 10px 16px; background: #2e7d32; color: white; border-radius: 4px;
  box-shadow: 0 2px 8px rgba(0,0,0,.2); z-index: 10000; display: none;
}
#tags-other { display: none; }
#tags.show-other #tags-other { display: block; }
#tags.measuring #tags-other { display: block; visibility: hidden; }
#tags.measuring .label-n-checkbox { display: inline-flex; white-space: nowrap; }

/* section wrappers (enable live reorder when the default arrangement changes) */
.song-section + .song-section { margin-top: 0.9em; }
.lyrics-panel:not(.show-alts) .alt-section { display: none; }
.song-section.lang-hidden { display: none; }
#show-options { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.3em 1rem; }

/* arrangements editor (sidebar) */
#arr-list { list-style: none; margin: 4px 0 8px; padding: 0; }
#arr-list .arr-row { display: flex; align-items: center; gap: 5px; padding: 3px 0; }
#arr-list .arr-star { cursor: pointer; color: #51579A; width: 1.2em; text-align: center; font-size: 16px; flex: 0 0 auto; }
#arr-list .arr-main { flex: 1 1 auto; min-width: 0; }
#arr-list .arr-name { font-weight: bold; }
#arr-list .arr-codes { margin-left: 8px; color: #666; font-size: 0.85em; word-break: break-word; }
#arr-list .arr-edit, #arr-list .arr-del { font-size: 11px; padding: 1px 7px; flex: 0 0 auto; }
#arr-list .arr-empty { color: #777; font-style: italic; padding: 2px 0; }
/* arrangement dialog */
.ui-dialog { max-width: 96vw; }
.arr-dialog-head { margin-bottom: 6px; }
.arr-default-row { display: block; margin-top: 6px; }
#arr-name { width: 12em; max-width: 60vw; }
.arr-hint { font-size: 12px; color: #555; margin: 4px 0 6px; }
#arr-seq { list-style: none; margin: 0 0 8px; padding: 0; max-height: 60vh; overflow-y: auto; }
#arr-seq .arr-item { display: flex; align-items: center; gap: 4px; padding: 2px 6px; border: 1px solid #ccc; border-radius: 4px; background: #fff; margin-bottom: 4px; }
#arr-seq .arr-item-label { flex: 1 1 auto; }
#arr-seq .drag-handle { display: inline-block; padding: 6px; margin: -2px 2px -2px -2px; cursor: grab; color: #888; user-select: none; font-size: 22px; line-height: 1; vertical-align: middle; }
#arr-seq .drag-handle:active { cursor: grabbing; }
#arr-seq img.arr-copy, #arr-seq img.arr-remove { cursor: pointer; flex: 0 0 auto; }
.arr-placeholder { border: 1px dashed #999; border-radius: 4px; height: 30px; margin-bottom: 4px; }

/* Usage history: event name beside its dates, dropping underneath when there's no room */
#use-list { list-style: none; margin: 10px 0 0 0; padding: 0; max-width: 40em; }
#use-list li { display: flex; flex-wrap: wrap; gap: 0 1.5em; padding: 5px 0; border-bottom: 1px solid #ccc; }
#use-list .use-event { flex: 0 0 13em; font-weight: bold; color: var(--h4); }
#use-list .use-event.has-remarks { cursor: help; }
#use-list .use-detail { flex: 1 1 15em; }
#use-list .use-remarks { display: none; font-style: italic; margin-bottom: 3px; }

/* Mobile responsive */
@media (max-width: 900px) {
  .song-content {
    grid-template-columns: 1fr;
  }

  .lyrics-panel {
    width: 100%;
    box-sizing: border-box;
  }

  .info-sidebar {
    margin-top: 20px;
  }
}
</style>

<div class="song-header">
  <h1><?=d2h(title_combo($song->OrigTitle, $song->AltTitle))?></h1>
  <div>
    <?php $inBasket = in_array((int)$sid, $_SESSION['basket'] ?? [], true); ?>
    <button type="button" id="basket-toggle" class="<?=($inBasket ? 'in-basket' : '')?>" data-sid="<?=$sid?>">
      <span id="basket-icon" style="font-size: 18px; font-weight: bold;"><?=($inBasket ? '✓' : '☐')?></span>
      <span class="basket-label-stack">
        <span class="lbl-in"><?=_('In Basket')?></span>
        <span class="lbl-out"><?=_('Not in Basket')?></span>
      </span>
    </button>
    <div style="font-size: 0.75em; color: #666; text-align: center; margin-top: 2px;"><?=_('Click to toggle')?></div>
  </div>
</div>

<div class="song-content">
  <div>
    <?php if ($haschords || $hasromaji || $hasnotes || $hasalt || count($langs) > 1) { ?>
    <div id="show-options" style="margin-bottom: 15px; font-weight: bold;">
      <?=_('Show:')?>
      <?php if ($haschords) { ?>
        <label class="label-n-checkbox"><input type="checkbox" id="showchords" <?=($showChords ? 'checked' : '')?>><?=_('Chords')?></label>
      <?php } ?>
      <?php if ($hasromaji) { ?>
        <label class="label-n-checkbox"><input type="checkbox" id="showromaji" <?=($showRomaji ? 'checked' : '')?>><?=_('Romaji')?></label>
      <?php } ?>
      <?php if ($hasnotes) { ?>
        <label class="label-n-checkbox"><input type="checkbox" id="shownotes" <?=($showNotes ? 'checked' : '')?>><?=_('Notes')?></label>
      <?php } ?>
      <?php if ($hasalt) { ?>
        <label class="label-n-checkbox"><input type="checkbox" id="showalts"><?=_('Alternates')?></label>
      <?php } ?>
      <?php if (count($langs) > 1) {
        $langNames = ['en' => _('English'), 'jp' => _('Japanese')];
        foreach ($langs as $l) { ?>
        <label class="label-n-checkbox"><input type="checkbox" class="showlang" value="<?=htmlspecialchars($l, ENT_QUOTES)?>" checked><?=$langNames[$l] ?? htmlspecialchars(strtoupper($l), ENT_QUOTES)?></label>
      <?php } } ?>
    </div>
    <?php } ?>

    <div class="lyrics-panel<?=($showNotes ? '' : ' hide-notes')?>">
<?php
// Remarks are free text, so only a word that is a chord in its entirety (brackets or trailing
// punctuation allowed) gets chord formatting: "(C#m)" and "Am7," do; "Abide" and URLs don't.
function remarks_html($text) {
  $html = preg_replace_callback('/(?<!\S)([(\[{]?)('.CHORD_PATTERN.')([)\]},:;.|]*)(?!\S)/u',
    fn($m) => $m[1].chord_html($m[2]).$m[3], htmlspecialchars($text, ENT_QUOTES, mb_internal_encoding()));
  return url2link(nl2br($html));
}

function render_song_line($line) {
  if (preg_match('/^\s*\[n\]/iu', $line))   // brackets on a note are never chords
    return '      <div class="notes">'.htmlspecialchars(trim(preg_replace('/\[[^\[]*\]/u', '', $line)), ENT_QUOTES, 'UTF-8')."</div>\n";
  $romajiclass = preg_match('/\[r\]/iu', $line) ? ' romaji' : '';
  $line = preg_replace('/\[r\]/iu', '', $line);
  if ($line == "") {  //blank line
    return "      <div class='smallspace".$romajiclass."'>&nbsp;</div>\n";
  } elseif (strpos($line, "[") === FALSE) {  //no chords in this line
    return '      <div class="lyrics'.$romajiclass.'">'.htmlspecialchars($line, ENT_QUOTES, 'UTF-8')."</div>\n";
  } elseif (substr_count($line, "[")==1 && substr($line,0,1)=="[" && substr($line,-1)=="]") {  //chords only
    return '      <div class="chords">'.chord_html(substr($line,1,-1))."</div>\n";
  }
  return '      <div class="chordlyrics'.$romajiclass.'">'.chordsToRuby($line)."</div>\n".
         '      <div class="lyrics chordshidden'.$romajiclass.'">'.htmlspecialchars(preg_replace('/\[[^\[]*\]/u','',$line), ENT_QUOTES, 'UTF-8')."</div>\n";
}

if ($isConverted) {
  $jp = ($_SESSION['lang'] ?? '') === 'ja_JP';
  foreach ($sections as $s) {
    // A section of nothing but notes hides with them, label and all.
    $notesOnly = preg_match('/^\s*\[n\]/imu', $s->lyrics) && !preg_match('/^(?!\h*\[n\]).*\S/imu', $s->lyrics);
    echo '      <div class="song-section'.($s->variant ? ' alt-section' : '').($notesOnly ? ' notes-only' : '').'" data-lang="'.htmlspecialchars($s->language, ENT_QUOTES).'">'."\n";
    $label = $jp ? ($s->label_jp ?: $s->label_en) : ($s->label_en ?: $s->label_jp);
    if ($s->language !== '') $label = ltrim($label.' ('.section_lang_tag($s).')');
    if ($label !== '') echo '      <div class="section-label">'.htmlspecialchars($label, ENT_QUOTES, 'UTF-8')."</div>\n";
    foreach (preg_split("/\r\n|\n\r|\n|\r/", $s->lyrics) as $line) echo render_song_line($line);
    echo "      </div>\n";
  }
} else {
  foreach (preg_split("/\r\n|\n\r|\n|\r/", $song->Lyrics) as $line) echo render_song_line($line);
}
?>
    </div>
  </div>

  <div class="info-sidebar">
    <p style="margin-bottom:1em"><strong><?=_('Key:')?></strong> <span style="color: var(--secondary-dark);"><?=($song->SongKey ? d2h($song->SongKey) : "?")?></span>
    <?php if ($song->Capo) {
      $capoKey = base_key($song->SongKey); ?>
      &nbsp;&nbsp;<strong><?=_('Capo:')?></strong> <span style="color: var(--secondary-dark);"><?=$capoKey === '' ? $song->Capo
          : sprintf(_('%1$d → chords in %2$s'), $song->Capo, transpose($capoKey, $capoKey, -$song->Capo))?></span>
    <?php } ?>
    <?php if ($song->Tempo) { ?>
      &nbsp;&nbsp;<strong><?=_('Tempo:')?></strong> <span style="color: var(--secondary-dark);"><?=_($song->Tempo)?></span>
    <?php } ?>
    </p>

    <div style="margin-bottom:1em">
    <?php if ($song->Composer) { ?>
      <div><strong><?=_('Composer:')?></strong> <?=d2h($song->Composer)?></div>
    <?php } ?>

    <?php if ($song->Copyright) { ?>
      <div><strong><?=_('Copyright:')?></strong> <?=d2h($song->Copyright)?></div>
    <?php } ?>

    <?php if ($song->Remarks) { ?>
      <strong><?=_('Remarks:')?></strong>
      <div id="remarks" style="margin-left: 20px;"><?=remarks_html($song->Remarks)?></div>
    <?php } ?>
    </div>

    <?php if ($song->Pattern && !$isConverted) { ?>
      <div style="margin-bottom:1em"><strong><?=_('Pattern of Sections:')?></strong> <?=d2h($song->Pattern)?></div>
    <?php } ?>

    <?php if ($song->Instruction) { ?>
      <div style="margin-bottom:1em"><strong><?=_('Instruction (intro, etc.):')?></strong> <?=d2h($song->Instruction)?></div>
    <?php } ?>

    <?php $audioLangs = audio_languages($song->Audio);
    if ($audioLangs) {
      $audioLabels = ['en' => _('English'), 'jp' => _('Japanese')]; ?>
      <strong><?=_('Audio for learning:')?></strong><br>
      <?php foreach ($audioLangs as $alang) { ?>
      <?php if (count($audioLangs) > 1) { ?><div class="audio-lang"><?=$audioLabels[$alang]?></div><?php } ?>
      <div style="display: flex; align-items: center; gap: 5px; max-width: 500px;">
        <audio class="audioplayer" controls controlsList="nodownload" style="flex: 1 1 auto; min-width: 0;">
          <source src="sendaudio.php?sid=<?=(int)$song->SongID?><?=$alang !== '' ? '&amp;lang='.$alang : ''?>">
        </audio>
        <span class="audioloop" title="<?=_('Play in loop')?>" style="font-size: 20px; cursor: pointer; flex-shrink: 0;">&#x1f501;</span>
      </div>
      <?php } ?>
    <?php } ?>

    <?php if ($_SESSION['access'] > 0) { ?>
      <div style="margin-top: 1em;">
        <button type="button" id="edit-song" class="ui-button ui-corner-all" onclick="window.location='edit.php?sid=<?=$sid?>'">
          <?=_('Edit This Song')?><?=($song->NeedsWork ? ' ⚠' : '')?>
        </button>
      </div>
    <?php } ?>

    <?php if ($arrEnabled) { ?>
      <section id="arrangements">
        <h2 class="section-title" title="<?=htmlspecialchars(_('Named orderings of this song\'s sections (with repeats) for output — e.g. English-only or bilingual. The default (★) is chosen first when you plan a session.'), ENT_QUOTES, 'UTF-8')?>"><?=_('Arrangements')?></h2>
        <ul id="arr-list"></ul>
        <button type="button" id="arr-new" class="ui-button ui-corner-all"><?=_('New arrangement')?></button>
      </section>
    <?php } ?>
  </div>
</div>

<!-- Tags Section -->
<?php [$mine, $other] = tag_boxes($sid); ?>
<form id="tags-form">
  <section id="tags">
    <h2 class="section-title"><?=_('Tags')?></h2>
    <?php if ($_SESSION['access'] > 0) { ?>
      <input type="submit" value="<?=_('Save Tag Changes')?>" class="ui-button ui-corner-all" style="margin-left:20px;">
      <button type="button" id="tags-toggle" class="ui-button ui-corner-all" style="margin-left:10px;<?=$other === '' ? ' display:none;' : ''?>"
              data-show="<?=_('Show unassigned tags')?>" data-hide="<?=_('Hide unassigned tags')?>"><?=_('Show unassigned tags')?></button>
    <?php } ?>
    <input type="hidden" name="sid" value="<?=$sid?>">
    <div id="tags-mine" class="checkboxes tag-columns" style="margin-top:10px;"><?=$mine?></div>
    <?php if ($_SESSION['access'] > 0) { ?>
    <div id="tags-other" class="checkboxes tag-columns"><?=$other?></div>
    <?php } ?>
  </section>
</form>

<!-- Usage History -->
<?php
$sql = "SELECT e.Event, min(u.UseDate) AS first, max(u.UseDate) AS last,".
    " COUNT(u.UseDate) AS times, SUM(FIND_IN_SET('en',u.Languages)>0) AS en, SUM(FIND_IN_SET('jp',u.Languages)>0) AS jp,".
    " e.Remarks FROM event e, history u WHERE e.EventID = u.EventID".
    " AND u.SongID = ".$sid." GROUP BY e.EventID ORDER BY IF(e.EventID=".intval($_SESSION['default_event'] ?? 0).",0,1), last";
$result = mysqli_query($db,$sql);
if (!$result) {
  echo ("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b><br>($sql)");
} elseif (mysqli_num_rows($result) == 0) {
  echo ("<p>"._('No history records.')."</p>");
} else {
?>
  <section>
    <h2 class="section-title"><?=_('Usage History')?></h2>
    <ul id="use-list">
      <?php while ($row = mysqli_fetch_object($result)) { ?>
        <li>
          <?php if ($row->Remarks !== '') { ?>
            <span class="use-event has-remarks" title="<?=htmlspecialchars($row->Remarks, ENT_QUOTES, 'UTF-8')?>"><?=d2h($row->Event)?></span>
          <?php } else { ?>
            <span class="use-event"><?=d2h($row->Event)?></span>
          <?php } ?>
          <div class="use-detail">
            <?php if ($row->Remarks !== '') { ?>
              <div class="use-remarks"><?=d2h($row->Remarks)?></div>
            <?php }
            echo '<div>'.($row->first == $row->last ? $row->first
                : sprintf(_('%1$s to %2$s (%3$dx)'), $row->first, $row->last, $row->times)).'</div>';
            // Per language, for a song that has more than one; a bilingual use counts for both.
            if (count(array_unique(array_column($sections, 'language'))) > 1) {
              $tally = [];
              if ($row->en) $tally[] = sprintf(_('%1$s %2$dx'), _('English'), $row->en);
              if ($row->jp) $tally[] = sprintf(_('%1$s %2$dx'), _('Japanese'), $row->jp);
              echo '<div>'.implode(', ', $tally).'</div>';
            } ?>
          </div>
        </li>
      <?php } ?>
    </ul>
  </section>
<?php }

if ($_SESSION['access'] > 0) {
  if ($result && mysqli_num_rows($result) == 0) {   // a used song can only be merged into another
    $confirm = sprintf($audioLangs ? _('Are you sure you want to delete the song "%s" and its audio file(s)?')
                                   : _('Are you sure you want to delete the song "%s"?'),
                       title_combo($song->OrigTitle, $song->AltTitle)); ?>
  <button type="button" id="delete-song" class="ui-button ui-corner-all" data-confirm="<?=htmlspecialchars($confirm, ENT_QUOTES, 'UTF-8')?>"><?=_('Delete This Song')?></button>
<?php } ?>
  <a href="merge_songs.php?sid=<?=$sid?>" class="ui-button ui-corner-all"><?=_('Merge with Another Song')?></a>
<?php } ?>

<?php if ($arrEnabled) { ?>
<!-- Arrangement editor popup (drag to order, duplicate for repeats) -->
<div id="arr-dialog" title="<?=_('Edit Arrangement')?>" style="display:none">
  <div class="arr-dialog-head">
    <label><?=_('Name')?> <input type="text" id="arr-name" maxlength="60"></label>
    <label class="arr-default-row"><input type="checkbox" id="arr-default"> <?=_('Make default')?></label>
  </div>
  <p class="arr-hint"><?=_('Drag to reorder; use the icons to repeat or remove a section.')?></p>
  <ul id="arr-seq"></ul>
  <button type="button" id="arr-add-omitted" class="ui-button ui-corner-all"><?=_('Add omitted sections')?></button>
</div>
<?php } ?>

<?php load_scripts(['jquery', 'jqueryui']); ?>
<?php if ($arrEnabled) { ?>
<script src="js/jquery.ui.touch-punch.min.js?v=<?=filemtime('js/jquery.ui.touch-punch.min.js')?>"></script>
<?php } ?>
<script>
var arrEnabled = <?= $arrEnabled ? 'true' : 'false' ?>;
var SID = <?= (int)$sid ?>;
var arrPool = <?= json_encode($arrPool, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
var arrPatterns = <?= json_encode($arrPatterns, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
$(document).ready(function(){
  // Audio player context menu prevention
  $('audio').bind('contextmenu',function() { return false; });

  // Usage history: a tap on an event name shows its description (hover does too, via title)
  $('#use-list').on('click', '.has-remarks', function() {
    $(this).siblings('.use-detail').children('.use-remarks').toggle();
  });

  // Basket toggle
  $('#basket-toggle').click(function() {
    var $btn = $(this);
    var sid = $btn.data('sid');
    var inBasket = $btn.hasClass('in-basket');
    var action = inBasket ? 'BasketRemove' : 'BasketAdd';

    $.ajax({
      url: 'ajax_request.php',
      type: 'POST',
      data: { action: action, sid: sid },
      dataType: 'json',
      success: function(response) {
        if (response.success) {
          if (action === 'BasketAdd') {
            $btn.addClass('in-basket');
            $btn.find('#basket-icon').text('✓');
          } else {
            $btn.removeClass('in-basket');
            $btn.find('#basket-icon').text('☐');
          }
          window.updateBasketCount(response.basketCount);
        } else if (response.error) {
          alert(response.error);
        }
      },
      error: function() {
        alert('<?=_('Error updating basket.')?>');
      }
    });
  });

  // Chords/Romaji display toggle
  $('#showchords, #showromaji').change(function() {
    var showChords = $('#showchords').prop("checked");
    var showRomaji = $('#showromaji').prop("checked");

    // Update display
    if (showChords && showRomaji) {
      $('.chordlyrics, .lyrics, .chords').show();
      $('.chordshidden').hide();
    } else if (showChords && !showRomaji) {
      $('.chordlyrics, .lyrics, .chords').show();
      $('.chordshidden, .romaji').hide();
    } else if (!showChords && showRomaji) {
      $('.lyrics').show();
      $('.chordlyrics, .chords').hide();
    } else {  // no chords or romaji
      $('.lyrics').show();
      $('.chordlyrics, .chords, .romaji').hide();
    }

    // Save preference via AJAX (fire and forget)
    $.ajax({
      url: 'ajax_request.php',
      type: 'POST',
      data: {
        action: 'SetDisplayPref',
        show_chords: showChords ? '1' : '0',
        show_romaji: showRomaji ? '1' : '0'
      },
      dataType: 'json'
    });
  });

  // Saved like Chords/Romaji, but shown and hidden by a class on the panel, which the handler
  // above (it .show()s every .lyrics) never touches.
  $('#shownotes').change(function() {
    $('.lyrics-panel').toggleClass('hide-notes', !this.checked);
    $.ajax({
      url: 'ajax_request.php',
      type: 'POST',
      data: { action: 'SetDisplayPref', show_notes: this.checked ? '1' : '0' },
      dataType: 'json'
    });
  });

  // Not a saved preference: alternates stay hidden unless asked for on this page.
  // Triggered on load so a browser-restored checkbox state and the panel agree.
  $('#showalts').change(function() {
    $('.lyrics-panel').toggleClass('show-alts', this.checked);
  }).trigger('change');

  // Per page too: every language shows on load. The last language still showing can't be unticked.
  $('.showlang').change(function() {
    $('.song-section[data-lang="' + this.value + '"]').toggleClass('lang-hidden', !this.checked);
    var $on = $('.showlang:checked');
    $('.showlang').prop('disabled', false);
    if ($on.length === 1) $on.prop('disabled', true);
  }).trigger('change');

  // In: nothing. Out: both tag boxes share one column width, wide enough for 85% of all tags (and
  // any within 15% of that) on one line; the browser fits as many columns as there is room for.
  function fitTagColumns() {
    var $tags = $('#tags').addClass('measuring');
    var widths = $tags.find('.label-n-checkbox').map(function() { return this.getBoundingClientRect().width; }).get();
    $tags.removeClass('measuring');
    if (!widths.length) return;
    widths.sort(function(a, b) { return a - b; });
    var base = widths[Math.floor((widths.length - 1) * 0.85)];
    var colw = Math.max.apply(null, widths.filter(function(w) { return w <= base * 1.15; }));
    $tags.find('.tag-columns').css('column-width', Math.ceil(colw) + 'px');
  }
  document.fonts.ready.then(fitTagColumns);

  // Per page: the tags this song doesn't have stay hidden until asked for.
  $('#tags-toggle').click(function() {
    var show = !$('#tags').hasClass('show-other');
    $('#tags').toggleClass('show-other', show);
    $(this).text($(this).data(show ? 'hide' : 'show'));
  });

  // In: a message. Out: shows it briefly mid-screen (successes only; errors use alert()).
  function showStatus(msg) {
    var $s = $('#status-msg');
    if (!$s.length) $s = $('<div id="status-msg">').appendTo('body');
    $s.text(msg).fadeIn(100).delay(1500).fadeOut(400);
  }

  // Saved without a reload, so the page stays put and the unassigned list stays open.
  // The server sends both boxes back rebuilt, so ticked tags move up and unticked ones down.
  $('#tags-form').submit(function(e) {
    e.preventDefault();
    var $btn = $(this).find('input[type=submit]').prop('disabled', true);
    $.post('song.php', $(this).serialize() + '&action=TagsSave', function(data) {
      $btn.prop('disabled', false);
      if (!data.success) { alert(data.error); return; }
      $('#tags-mine').html(data.mine);
      $('#tags-other').html(data.other);
      if (data.other === '') {   // every tag is now assigned: nothing left to show
        $('#tags').removeClass('show-other');
        $('#tags-toggle').text($('#tags-toggle').data('show'));
      }
      $('#tags-toggle').toggle(data.other !== '');
      showStatus(data.message);
    }, 'json').fail(function() {
      $btn.prop('disabled', false);
    });
  });

  $('#delete-song').click(function() {
    if (!confirm($(this).data('confirm'))) return;
    var $btn = $(this).prop('disabled', true);
    $.post('song.php', { action: 'SongDelete', sid: SID }, function(data) {
      if (!data.success) { alert(data.error); $btn.prop('disabled', false); return; }
      showStatus(data.message);
      setTimeout(function() { location.replace('index.php'); }, 1500);
    }, 'json').fail(function() {
      $btn.prop('disabled', false);
    });
  });

  // Audio loop toggle
  $(".audioloop").click(function(){
    var player = $(this).siblings(".audioplayer")[0];
    player.loop = !player.loop;
    $(this).toggleClass('enabled', player.loop)
        .prop('title', player.loop ? '<?=_('Disable looping')?>' : '<?=_('Play in loop')?>');
  });

  // --- Arrangement editor (patterns) ---
  if (arrEnabled) {
    var poolById = {};
    arrPool.forEach(function(s) { poolById[s.id] = s; });
    var secLabel   = function(id) { return poolById[id] ? poolById[id].label   : ('#' + id); };
    var secCode    = function(id) { return poolById[id] ? poolById[id].code    : ('#' + id); };
    var secSnippet = function(id) { return poolById[id] ? poolById[id].snippet : ''; };
    var editingIndex = null;   // index into arrPatterns, or null when adding

    function renderArrList() {
      // Same order as get_song_patterns(): default first, then by label.
      arrPatterns.sort(function(a, b) {
        return (b.is_default - a.is_default) ||
          (a.label || '').localeCompare(b.label || '', undefined, { sensitivity: 'base' }) ||
          (a.id - b.id);
      });
      var $ul = $('#arr-list').empty();
      if (!arrPatterns.length) $ul.append('<li class="arr-empty"><?=_('No arrangements yet.')?></li>');
      arrPatterns.forEach(function(p, i) {
        var $li = $('<li class="arr-row"></li>').attr('data-i', i);
        $li.append($('<span class="arr-star"></span>')
          .attr('title', p.is_default ? '<?=_('Default arrangement')?>' : '<?=_('Make default')?>')
          .html(p.is_default ? '&#9733;' : '&#9734;'));
        var $main = $('<span class="arr-main"></span>');
        $main.append($('<span class="arr-name"></span>').text(p.label || '<?=_('(untitled)')?>'));
        $main.append($('<span class="arr-codes"></span>').text(p.sections.map(secCode).join(' ')));
        $li.append($main);
        $li.append('<button type="button" class="arr-edit ui-button ui-corner-all"><?=_('Edit')?></button>');
        $li.append('<button type="button" class="arr-del ui-button ui-corner-all" title="<?=_('Delete')?>">&#215;</button>');
        $ul.append($li);
      });
    }

    function seqItem(id) {
      return $('<li class="arr-item"></li>').attr('data-secid', id).attr('title', secSnippet(id))
        .append('<span class="drag-handle">&#9776;</span>')
        .append($('<span class="arr-item-label"></span>').text(secLabel(id)))
        .append('<img src="graphics/copy.gif" class="arr-copy" alt="" title="<?=_('Duplicate')?>">')
        .append('<img src="graphics/delete.gif" class="arr-remove" alt="" title="<?=_('Remove')?>">');
    }

    function openArrDialog(pattern) {
      $('#arr-name').val(pattern ? pattern.label : '');
      $('#arr-default').prop('checked', pattern ? pattern.is_default : (arrPatterns.length === 0));
      var seq = pattern ? pattern.sections.slice() : arrPool.map(function(s) { return s.id; });
      var $seq = $('#arr-seq').empty();
      seq.forEach(function(id) { $seq.append(seqItem(id)); });
      $seq.sortable('refresh');
      $('#arr-dialog').dialog('open');
    }

    function currentSeq() {
      var ids = [];
      $('#arr-seq li').each(function() { ids.push(parseInt($(this).attr('data-secid'), 10)); });
      return ids;
    }

    function saveArrangement() {
      var ids = currentSeq();
      if (!ids.length) { alert('<?=_('An arrangement needs at least one section.')?>'); return; }
      $.post('ajax_action.php', {
        action: 'PatternSave', sid: SID,
        patternid: editingIndex === null ? 'new' : arrPatterns[editingIndex].id,
        label: $('#arr-name').val(),
        isdefault: $('#arr-default').is(':checked') ? 1 : 0,
        sections: ids.join(',')
      }, function(r) {
        if (!r || !r.success) { alert(r && r.error ? r.error : '<?=_('Save failed. Please try again or check with the administrator.')?>'); return; }
        if (r.pattern.is_default) arrPatterns.forEach(function(p) { p.is_default = false; });
        if (editingIndex === null) arrPatterns.push(r.pattern);
        else arrPatterns[editingIndex] = r.pattern;
        renderArrList();
        $('#arr-dialog').dialog('close');
      }, 'json');
    }

    $('#arr-dialog').dialog({
      autoOpen: false, modal: true, width: 330,
      buttons: [
        { text: '<?=_('Save arrangement')?>', click: saveArrangement },
        { text: '<?=_('Cancel')?>', click: function() { $(this).dialog('close'); } }
      ]
    });
    $('#arr-seq').sortable({ placeholder: 'arr-placeholder', forcePlaceholderSize: true, handle: '.drag-handle' });
    $('#arr-seq').on('click', 'img.arr-copy', function() {
      var $li = $(this).closest('li');
      $li.after($li.clone(true, true));
      $('#arr-seq').sortable('refresh');
    });
    $('#arr-seq').on('click', 'img.arr-remove', function() { $(this).closest('li').remove(); });
    $('#arr-add-omitted').on('click', function() {
      var present = {};
      $('#arr-seq li').each(function() { present[$(this).attr('data-secid')] = true; });
      arrPool.forEach(function(s) { if (!present[s.id]) $('#arr-seq').append(seqItem(s.id)); });
      $('#arr-seq').sortable('refresh');
    });

    $('#arr-new').on('click', function() { editingIndex = null; openArrDialog(null); });
    $('#arr-list').on('click', '.arr-edit', function() {
      editingIndex = $(this).closest('.arr-row').data('i');
      openArrDialog(arrPatterns[editingIndex]);
    });
    $('#arr-list').on('click', '.arr-del', function() {
      var i = $(this).closest('.arr-row').data('i');
      var p = arrPatterns[i];
      if (!confirm('<?=_('Delete arrangement')?> "' + (p.label || '') + '"?')) return;
      $.post('ajax_action.php', { action: 'PatternDelete', sid: SID, patternid: p.id }, function(r) {
        if (!r || !r.success) { alert(r && r.error ? r.error : '<?=_('Delete failed.')?>'); return; }
        arrPatterns.splice(i, 1);
        if (r.newDefault) arrPatterns.forEach(function(pp) { pp.is_default = (pp.id === r.newDefault); });
        renderArrList();
      }, 'json');
    });
    $('#arr-list').on('click', '.arr-star', function() {
      var p = arrPatterns[$(this).closest('.arr-row').data('i')];
      if (p.is_default) return;   // already the default
      $.post('ajax_action.php', {
        action: 'PatternSave', sid: SID, patternid: p.id,
        label: p.label, isdefault: 1, sections: p.sections.join(',')
      }, function(r) {
        if (!r || !r.success) { alert(r && r.error ? r.error : '<?=_('Save failed. Please try again or check with the administrator.')?>'); return; }
        arrPatterns.forEach(function(pp) { pp.is_default = false; });
        p.is_default = true;
        renderArrList();
      }, 'json');
    });

    renderArrList();
  }
});
</script>

<?php footer(); ?>
