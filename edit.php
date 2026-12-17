<?php
ini_set("max_execution_time", "360");
ini_set("max_input_time", "240");
ini_set("memory_limit", "8M");
ini_set("upload_max_filesize","7M");

include("functions.php");
include("accesscontrol.php");
include("transpose.php");

if ($_SESSION['access'] < 1) {
  header("Location: index.php");
  exit;
}

/* Transposes the lyrics currently sitting in the edit form. Touches nothing in the database - the
   caller drops the result back into the textareas, so a transposition is saved, or abandoned, like
   any other edit. Brackets holding words as well as chords get only their chords changed, and the
   user is asked first, with each one shown before and after. */
function transpose_preview($fromkey, $target, $texts, $capo, $confirmed) {
  global $keyarray;
  $from = base_key($fromkey);
  if ($from === '')
    return ['success' => false, 'error' => _('The Key field does not hold a key this app can transpose from.')];
  if (!isset($keyarray[$target]))
    return ['success' => false, 'error' => _('That is not a key this app can transpose to.')];
  $offset = ($keyarray[$target] - $keyarray[$from] + 12) % 12;
  if ($offset == 0)
    return ['success' => false, 'error' => _('That would not change any chords.')];

  $lyrics = [];
  foreach ((is_array($texts) ? $texts : []) as $t) {
    if (!is_scalar($t)) return ['success' => false, 'error' => _('Unexpected form data.')];
    $lyrics[] = (string)$t;
  }

  if (!$confirmed) {
    $mixed = [];
    foreach ($lyrics as $t) $mixed = array_merge($mixed, chord_brackets_with_words($t));
    if ($mixed) {
      $list = implode("\n", array_map(fn($c) => "[$c] → [".transpose_chord_text($c, $from, $offset).']', array_unique($mixed)));
      return ['success' => false, 'confirm' => sprintf(
        _('Some brackets hold words that are not chords. Only the chords in them will change:%1$sTranspose the song?'), "\n\n$list\n\n")];
    }
  }

  $out = [];
  foreach ($lyrics as $t) $out[] = transpose_lyrics($t, $from, $offset);
  // A capo moves with the key so the guitarist keeps the same chord shapes, unless that would take
  // it past fret 7; then it comes off and the chords show in the real key.
  $capo = max(0, min(7, (int)$capo));
  if ($capo > 0) {
    $capo = ($capo + $offset) % 12;
    if ($capo > 7) $capo = 0;
  }
  // Anything typed after the key itself ("capo 2", "7") is kept as-is.
  return ['success' => true, 'texts' => $out, 'capo' => $capo,
          'songkey' => $target.substr(trim($fromkey), strlen($from))];
}

// Page-local endpoint: only edit.php calls this, so it does not belong in ajax_action.php.
// Access was already checked above. Read-only - it never touches the database.
if (($_POST['action'] ?? '') === 'Transpose') {
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode(transpose_preview($_POST['fromkey'] ?? '', $_POST['targetkey'] ?? '', $_POST['texts'] ?? [],
                                     $_POST['capo'] ?? 0, !empty($_POST['confirmed'])));
  exit;
}

if (!empty($sid)) {  // SongID was passed, so we're editing an existing record
  $sql = "SELECT * FROM song WHERE SongID=".intval($sid);
  if (!$result = mysqli_query($db,$sql)) {
    echo("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b> ($sql)");
    exit;
  }
  if (mysqli_num_rows($result) == 0) {
    echo("<b>".sprintf(_('Song not found (ID: %s).'), $sid)."</b>");
    exit;
  }
  $rec = mysqli_fetch_object($result);
} else {
  $rec = (object)[
    'Title' => '',
    'OrigTitle' => '',
    'AltTitle' => '',
    'OrigLang' => '',
    'Composer' => '',
    'Copyright' => '',
    'SongKey' => '',
    'Capo' => 0,
    'Tempo' => '',
    'Remarks' => '',
    'Pattern' => '',
    'Instruction' => '',
    'Audio' => '',
    'NeedsWork' => 0,
    'Lyrics' => ''
  ];
}

$isNew = empty($sid);
// A legacy boolean Audio ('1', before phase0h) has no language; the record's own (a multibyte
// Title means Japanese) is the best guess.
$recAudio = array_map(fn($l) => $l !== '' ? $l : (strlen($rec->Title) !== mb_strlen($rec->Title) ? 'jp' : 'en'),
                      audio_languages($rec->Audio));
$pageTitle = $isNew ? _('New Song') : sprintf(_('Edit: %s'), d2h($rec->OrigTitle));
$buttonText = $isNew ? _('Save Song') : _('Save Changes');

// A new song is born with sections; an existing song uses them once converted.
// Existing songs that still hold only a Lyrics blob keep the (transitional) blob
// editor until they're converted.
$useSections = $isNew || song_has_sections($sid);
if ($useSections) {
  $sectionTypes = array();
  $tr = sqlquery_checked("SELECT SectionTypeID, LabelEN, LabelJP FROM sectiontype ORDER BY ListOrder");
  while ($t = mysqli_fetch_object($tr)) $sectionTypes[] = $t;
  $sectionRows = $isNew ? array() : get_song_sections($rec);
  // How many usage records include each section, for the Remove question.
  if (!$isNew) {
    $uses = array();
    $hr = sqlquery_checked("SELECT Sections FROM history WHERE SongID=".intval($rec->SongID)." AND Sections<>''");
    while ($h = mysqli_fetch_object($hr))
      foreach (array_unique(explode(',', $h->Sections)) as $x) $uses[$x] = ($uses[$x] ?? 0) + 1;
    foreach ($sectionRows as $s) $s->uses = $uses[$s->id] ?? 0;
  }
  $sectionJP   = ($_SESSION['lang'] ?? '') === 'ja_JP';
}

// The key the control starts on, or '' to hide it: a saved song, a key we can parse, and chords
// to actually move. JS re-syncs the <select> from the Key field as the user edits it.
$transposeFrom = $isNew ? '' : base_key($rec->SongKey);
if ($transposeFrom !== '') $transposeFrom = key_canonical()[$transposeFrom] ?? $transposeFrom;
if ($transposeFrom !== '') {
  $chorded = false;
  foreach (get_song_sections($rec) as $s)
    if (preg_match('/\[[^rRnN]/u', $s->lyrics)) { $chorded = true; break; }
  if (!$chorded) $transposeFrom = '';
}

// Capo menu labels for each key the UI spells (None, "1 → chords in Db", ...); JS picks the set
// matching the Key field as typed.
$capoLabels = array();
foreach (array_merge(key_choices(false), key_choices(true)) as $k) {
  $capoLabels[$k][0] = _('None');
  for ($c = 1; $c <= 7; $c++) $capoLabels[$k][$c] = sprintf(_('%1$d → chords in %2$s'), $c, transpose($k, $k, -$c));
}

function section_type_options($types, $jp, $selected) {
  $out = '';
  if ($selected === 0)
    $out .= '<option value="" selected>'._('Select…').'</option>';
  foreach ($types as $t) {
    $label = $jp ? ($t->LabelJP ?: $t->LabelEN) : ($t->LabelEN ?: $t->LabelJP);
    $out .= '<option value="'.$t->SectionTypeID.'"'.
            ((int)$t->SectionTypeID === $selected ? ' selected' : '').'>'.htmlspecialchars($label, ENT_QUOTES).'</option>';
  }
  return $out;
}

// One section editor row (controls above the textarea). Used for existing
// sections and, with __IDX__, as the add/split template.
function section_row($idx, $sec, $types, $jp) {
  $id     = $sec ? (int)$sec->id : 0;
  $type   = $sec ? $sec->type : 0;
  $lang   = $sec ? $sec->language : 'en';
  $variant = $sec ? $sec->variant : 0;
  $lyrics = $sec ? $sec->lyrics : '';
  ob_start(); ?>
  <div class="sec-row" data-idx="<?=$idx?>" data-uses="<?=$sec ? (int)($sec->uses ?? 0) : 0?>">
    <input type="hidden" name="sec[<?=$idx?>][id]" value="<?=$id?>" class="sec-id">
    <input type="hidden" name="sec[<?=$idx?>][delete]" value="0" class="sec-del-flag">
    <input type="hidden" name="sec[<?=$idx?>][split_parent]" value="" class="sec-split-parent">
    <input type="hidden" name="sec[<?=$idx?>][combine_into]" value="" class="sec-combine-into">
    <div class="sec-controls">
      <span class="sec-typelang">
      <label><?=_('Type')?><select name="sec[<?=$idx?>][type]"><?=section_type_options($types, $jp, $type)?></select></label>
      <label><?=_('Language')?><select name="sec[<?=$idx?>][lang]">
          <option value="en"<?=$lang==='en'?' selected':''?>><?=_('English')?></option>
          <option value="jp"<?=$lang==='jp'?' selected':''?>><?=_('Japanese')?></option>
        </select></label>
      </span>
      <button type="button" class="sec-alt-link"<?=$variant ? ' hidden' : ''?>><?=_('Alternate')?>…</button>
      <label class="sec-variant"<?=$variant ? '' : ' hidden'?>><?=_('Alternate')?><select name="sec[<?=$idx?>][variant]">
<?php for ($v = 0; $v <= max(3, $variant); $v++) { ?>
          <option value="<?=$v?>"<?=$v===$variant?' selected':''?>><?=$v ?: ''?></option>
<?php } ?>
        </select></label>
      <div class="sec-btns">
        <button type="button" class="sec-up ui-button ui-corner-all" title="<?=_('Move up')?>">&#9650;</button>
        <button type="button" class="sec-down ui-button ui-corner-all" title="<?=_('Move down')?>">&#9660;</button>
        <button type="button" class="sec-split ui-button ui-corner-all" title="<?=_('Split into two sections at the cursor')?>"><?=_('Split at cursor')?></button>
        <button type="button" class="sec-combine ui-button ui-corner-all" title="<?=_('Merge this section into the one above it')?>"><?=_('Combine with Previous')?></button>
        <button type="button" class="sec-remove ui-button ui-corner-all"><?=_('Remove')?></button>
      </div>
    </div>
    <div class="vis-bar">
      <button type="button" class="vis-tab" data-mode="text"><?=_('Text')?></button><button type="button" class="vis-tab" data-mode="visual"><?=_('Visual')?></button>
    </div>
    <textarea name="sec[<?=$idx?>][lyrics]" class="sec-lyrics"><?=htmlspecialchars($lyrics, ENT_QUOTES, 'UTF-8')?></textarea>
    <div class="vis-view" style="display:none"></div>
  </div>
  <?php return ob_get_clean();
}

pageheader($pageTitle, 1);
?>
<style>
.edit-form-grid {
  display: grid;
  gap: 8px 20px;
  align-items: start;
}
.form-group {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.form-group label {
  font-weight: bold;
  color: var(--inline-label);
}
.form-group input[type="text"],
.form-group select {
  width: 100%;
  box-sizing: border-box;
  margin-top: 0;
}
.form-group textarea {
  width: 100%;
  box-sizing: border-box;
}
.audio-section { margin-top: 12px; }
.audio-section label { display: block; }
.audio-section input[type="file"] { margin-top: 3px; }
.audio-slot { margin-top: 6px; }
.form-group .audio-slot-label { font-weight: normal; color: inherit; font-size: 0.92em; }

/* help icons and tooltips (click-triggered) */
.help-icon {
  display: inline-block;
  width: 17px;
  height: 17px;
  line-height: 17px;
  text-align: center;
  border-radius: 50%;
  background: var(--primary-medium);
  color: white;
  font-size: 11px;
  font-weight: bold;
  cursor: pointer;
  margin-left: 4px;
  vertical-align: middle;
  user-select: none;
  position: relative;
  overflow: visible;
}
.help-icon:hover { background: var(--secondary-dark); }
.help-tooltip {
  position: absolute;
  left: calc(100% + 8px);
  top: 50%;
  transform: translateY(-50%);
  background: #333;
  color: white;
  padding: 8px 12px;
  border-radius: 5px;
  font-size: 13px;
  font-weight: normal;
  width: 220px;
  text-align: left;
  white-space: normal;
  z-index: 200;
  box-shadow: 0 2px 6px rgba(0,0,0,0.25);
}
.help-tooltip::before {
  content: '';
  position: absolute;
  top: 50%;
  left: -5px;
  transform: translateY(-50%);
  border-top: 6px solid transparent;
  border-bottom: 6px solid transparent;
  border-right: 5px solid #333;
}
.help-tooltip.help-tooltip-below { left: 0; top: calc(100% + 6px); transform: none; }
.help-tooltip.help-tooltip-below::before { display: none; }

/* lyrics help floating dialog */
.ui-dialog { font-family: Arial, Helvetica, "Yu Gothic UI", "Hiragino Sans", "Noto Sans CJK JP", Meiryo, sans-serif; }
.ui-dialog .ui-dialog-content {
  font-size: 0.88em;
}
.ui-dialog .ui-dialog-content p { margin: 6px 0; }
.ui-dialog .ui-dialog-content ul { margin: 4px 0 12px; padding-left: 1.4em; list-style: disc; }
.ui-dialog .ui-dialog-content li { margin: 3px 0; }
.ui-dialog .ui-dialog-content p.help-head { font-size: 1.12em; }
.ui-dialog .ui-dialog-content p.help-head strong { color: var(--primary-medium); }
.ui-dialog .ui-dialog-content code {
  background: #f5f5f5;
  padding: 2px 5px;
  border-radius: 3px;
}

/* section editor (converted / new songs) */
#sections-list { display: flex; flex-direction: column; gap: 12px; }
.sec-row {
  border: 2px solid var(--primary-medium);
  border-radius: 5px;
  padding: 8px;
  background: #fff;
}
.sec-controls {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 12px;
  align-items: flex-end;
  margin-bottom: 6px;
}
.sec-controls label {
  display: flex;
  flex-direction: column;
  font-size: 12px;
  font-weight: bold;
}
.sec-controls select { font-weight: normal; margin-top: 2px; }
.sec-typelang { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: flex-end; }
.sec-controls label[hidden] { display: none; }
.sec-alt-link {
  background: none;
  border: none;
  padding: 2px 0;
  font-size: 12px;
  color: var(--primary-medium);
  text-decoration: underline;
  cursor: pointer;
}
.sec-btns { display: flex; flex-wrap: wrap; gap: 4px; margin-left: auto; }
.sec-btns button { font-size: 12px; }
.sec-lyrics {
  width: 100%;
  box-sizing: border-box;
  min-height: 2.6em;
  overflow: hidden;
  resize: vertical;
  font-family: 'Courier New','メイリオ','Meiryo','ヒラギノ角ゴシック',monospace;
  font-size: 14px;
  line-height: 1.3em;
}
#add-section { margin-top: 10px; }

/* Visual view of a section: chords above the lyrics, in place of the textarea */
.vis-bar { display: flex; margin-bottom: 4px; }
.vis-tab {
  font-size: 12px;
  padding: 3px 12px;
  border: 1px solid var(--primary-medium);
  background: #fff;
  color: var(--primary-medium);
  cursor: pointer;
}
.vis-tab:first-child { border-radius: 4px 0 0 4px; }
.vis-tab:last-child { border-radius: 0 4px 4px 0; border-left: 0; }
.vis-tab.vis-active, .vis-tab:active { background: var(--primary-medium); color: #fff; }
#sections-head { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 16px; }
#vis-all { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; }
#vis-all .vis-tab { border-radius: 4px; border-left: 1px solid var(--primary-medium); }
.sec-row.vis-on .sec-split { opacity: .45; cursor: help; }
.vis-note {
  margin: 0 0 6px;
  padding: 3px 8px;
  border-radius: 4px;
  background: var(--highlight);
  color: var(--primary-medium);
  font-size: 12px;
  font-weight: bold;
}
.vis-line { display: flex; align-items: flex-end; gap: 6px; padding: 1px 0; border-radius: 3px; }
.vis-line:hover { background: color-mix(in srgb, var(--highlight) 30%, transparent); }
.vis-blank { height: .8em; }
.vis-rom, .vis-edit {
  flex: none;
  width: 22px;
  height: 22px;
  padding: 0;
  border: 1px solid #ccc;
  border-radius: 4px;
  background: #fff;
  color: #bbb;
  font-size: 11px;
  line-height: 1;
  cursor: pointer;
}
.vis-romaji .vis-rom { background: var(--primary-medium); border-color: var(--primary-medium); color: #fff; }
/* R stays beside the first row of lyrics, below the chord row if there is one, even when a long line wraps */
.vis-line .vis-rom { align-self: flex-start; margin-top: 1.3px; }
.vis-line.vis-chorded .vis-rom { margin-top: 18.5px; }
.vis-romaji .vis-lyr { font-style: italic; color: #555; }
.vis-notes { align-items: flex-start; }
.vis-n {
  flex: none;
  width: 22px;
  height: 22px;
  border-radius: 4px;
  background: #888;
  color: #fff;
  font-size: 11px;
  line-height: 22px;
  text-align: center;
  cursor: default;
}
.vis-notes .vis-body { font-size: 14px; color: #555; white-space: pre-wrap; }
.vis-edit { border-color: transparent; background: none; font-size: 14px; }
.vis-line:hover .vis-edit { color: var(--primary-medium); }
.vis-body, .vis-editcol { flex: 1; min-width: 0; }
.vis-body { font-size: 15px; line-height: 1.35; }
/* one segment per chord: the chord sits on top of the lyrics that follow it */
.vis-seg { display: inline-flex; flex-direction: column; vertical-align: bottom; }
.vis-chord {
  align-self: flex-start;
  height: 1.35em;
  font-size: .85em;
  font-weight: bold;
  color: var(--secondary-dark);
  white-space: pre;
  padding-right: .5em;
  border-radius: 3px;
}
.vis-chord.vis-has { cursor: pointer; }
.vis-chord.vis-has:hover, .vis-chord.vis-sel { background: var(--secondary-light); }
.vis-lyr { white-space: break-spaces; min-height: 1.35em; }
.vis-ch { cursor: pointer; }
.vis-body:not(.vis-preview) .vis-ch:hover, .vis-ch.vis-sel {
  box-shadow: -2px 0 0 var(--primary-medium);
  background: var(--highlight);
}
.vis-end { display: inline-block; min-width: 1.2em; }
.vis-preview { opacity: .7; pointer-events: none; }
#sections-list .vis-line-in { width: 100%; box-sizing: border-box; font-size: 15px; margin: 2px 0; }
.vis-bad {
  flex: 1;
  font-family: monospace;
  color: var(--secondary-dark);
  background: var(--secondary-light);
  white-space: pre-wrap;
  padding: 2px 4px;
}
#vis-pop {
  position: absolute;
  z-index: 500;
  background: #fff;
  border: 1px solid var(--primary-medium);
  border-radius: 6px;
  box-shadow: 0 3px 10px rgba(0,0,0,.25);
  padding: 8px;
  max-width: 270px;
}
#vis-pop .ui-button { font-size: 12px; }
.vis-pop-row { display: flex; gap: 4px; }
#vis-pop-in { flex: 1; min-width: 0; width: 6em; font-size: 15px; }
.vis-pop-edit { display: flex; gap: 4px; margin-top: 6px; }
.vis-pop-edit .vis-del { margin-left: auto; }
.vis-pop-chips { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
.vis-chip {
  border: 1px solid var(--secondary-dark);
  color: var(--secondary-dark);
  background: #fff;
  border-radius: 12px;
  padding: 3px 9px;
  font-weight: bold;
  font-size: 13px;
  cursor: pointer;
  min-width: 2.2em;
  white-space: pre;
}
.vis-chip.vis-sugg { border-style: dashed; font-weight: normal; opacity: .7; }
.vis-chip:hover { background: var(--secondary-light); opacity: 1; }

@media screen and (max-width: 900px) {
  .edit-form-grid { grid-template-columns: 1fr !important; }
  .form-group-lyrics, .form-group-sections { order: -1; }
  .form-group-lyrics textarea { min-height: 250px !important; }
}
</style>

<h1><?=$pageTitle?></h1>

<div style="margin: 12px 0">
  <button type="submit" form="editform" class="edit-save-btn ui-button ui-corner-all"><?=$buttonText?></button>
<?php if (!empty($rec->NeedsWork)) { ?>
  <button type="submit" form="editform" id="save-reviewed" class="edit-save-btn ui-button ui-corner-all" style="margin-left: 8px"><?=_('Save & Mark Reviewed')?></button>
<?php } ?>
  <span class="save-status" style="margin-left: 18px; font-weight: bold"></span>
</div>

<form id="editform" name="editform" enctype="multipart/form-data" method="POST" action="ajax_action.php?action=SongSave">
<input type="hidden" name="sid" value="<?php echo $sid ?? ''; ?>">
<input type="hidden" name="audio" value="<?php echo $rec->Audio; ?>">

<!-- Grid 1: OrigTitle, OrigLang, AltTitle, Key+Tempo -->
<div class="edit-form-grid" style="grid-template-columns: 1fr auto 1fr auto">

  <div class="form-group">
    <label for="origtitle"><?=_('Original Title')?>
      <span class="help-icon" data-help="<?=htmlspecialchars(_('The title in the language the song was written in'), ENT_QUOTES, 'UTF-8')?>">?</span>
    </label>
    <input type="text" name="origtitle" id="origtitle" maxlength="50"
      value="<?php echo htmlspecialchars($rec->OrigTitle, ENT_QUOTES, 'UTF-8'); ?>">
  </div>
  <div class="form-group">
    <label for="origlang"><?=_('Original Language')?></label>
    <select name="origlang" id="origlang" style="width: auto">
<?php if ($rec->OrigLang === '') { ?>
      <option value="" selected><?=_('Select…')?></option>
<?php } ?>
      <option value="en"<?=$rec->OrigLang === 'en' ? ' selected' : ''?>><?=_('English')?></option>
      <option value="jp"<?=$rec->OrigLang === 'jp' ? ' selected' : ''?>><?=_('Japanese')?></option>
    </select>
  </div>
  <div class="form-group">
    <label for="alttitle"><?=_('Translated Title')?>
      <span class="help-icon" data-help="<?=htmlspecialchars(_('The title in the other language, if the song has been translated'), ENT_QUOTES, 'UTF-8')?>">?</span>
    </label>
    <input type="text" name="alttitle" id="alttitle" maxlength="50"
      value="<?php echo htmlspecialchars($rec->AltTitle, ENT_QUOTES, 'UTF-8'); ?>">
  </div>
  <!-- Key and Tempo: flex keeps them side-by-side at content size on all screen widths -->
  <div style="display: flex; flex-wrap: wrap; gap: 0 20px; align-items: start">
    <div class="form-group">
      <label for="songkey"><?=_('Key')?></label>
      <input type="text" name="songkey" id="songkey" maxlength="8"
        value="<?php echo htmlspecialchars($rec->SongKey, ENT_QUOTES, 'UTF-8'); ?>"
        style="width: 5em">
    </div>
    <div class="form-group">
      <label for="capo"><?=_('Capo')?>
        <span class="help-icon" data-help="<?=htmlspecialchars(_('If guitarists usually play this song with a capo, choose its fret; guitar chord sheets will then '.
            'show the chords to play with it. Fill in Key first, so each choice can show the key those chords are in.'), ENT_QUOTES, 'UTF-8')?>">?</span>
      </label>
      <select name="capo" id="capo" style="width: auto">
<?php for ($c = 0; $c <= 7; $c++)
        echo '        <option value="'.$c.'"'.($c == $rec->Capo ? ' selected' : '').'>'.($c ?: _('None'))."</option>\n"; ?>
      </select>
    </div>
    <div class="form-group">
      <label for="tempo"><?=_('Tempo')?></label>
      <select name="tempo" id="tempo" style="width: auto">
        <option value=""></option>
        <option value="Fast"<?php if ($rec->Tempo=="Fast") echo " selected"; ?>><?=_('Fast')?></option>
        <option value="Medium"<?php if ($rec->Tempo=="Medium") echo " selected"; ?>><?=_('Medium')?></option>
        <option value="Slow"<?php if ($rec->Tempo=="Slow") echo " selected"; ?>><?=_('Slow')?></option>
      </select>
    </div>
  </div>

</div><!-- end grid 1 -->

<!-- Grid 2: Composer and Copyright -->
<div class="edit-form-grid" style="grid-template-columns: 1fr 1fr">

  <div class="form-group">
    <label for="composer"><?=_('Composer')?></label>
    <input type="text" name="composer" id="composer" maxlength="80"
      value="<?php echo htmlspecialchars($rec->Composer, ENT_QUOTES, 'UTF-8'); ?>">
  </div>
  <div class="form-group">
    <label for="copyright"><?=_('Copyright')?>
      <span class="help-icon" data-help="<?=htmlspecialchars(_('Only the year and the publisher, such as "1999 Vineyard Songs". Leave out "©" and "Copyright": '.
          'PDFs and slides add "©" themselves. For a song with no copyright, enter "Public Domain".'), ENT_QUOTES, 'UTF-8')?>">?</span>
    </label>
    <input type="text" name="copyright" id="copyright" maxlength="80"
      value="<?php echo htmlspecialchars($rec->Copyright, ENT_QUOTES, 'UTF-8'); ?>">
  </div>

</div><!-- end grid 2 -->

<!-- Main content: sidebar + lyrics -->
<div class="edit-form-grid" style="grid-template-columns: minmax(200px,1fr) minmax(300px,1.6fr); margin-top: 16px">

  <div class="form-group form-group-sidebar">
    <?php if (!$useSections): ?>
    <label for="pattern"><?=_('Pattern')?>
      <span class="help-icon" data-help="<?=htmlspecialchars(_('Pattern for PDF/Powerpoint output, e.g. ABABB. Sections in the lyrics are divided by blank lines.'),
          ENT_QUOTES, 'UTF-8')?>">?</span>
    </label>
    <input type="text" name="pattern" id="pattern" maxlength="80"
      value="<?php echo htmlspecialchars($rec->Pattern, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endif; ?>

    <label for="instruction" style="margin-top:10px"><?=_('Instructions')?>
      <span class="help-icon" data-help="<?=htmlspecialchars(_('Notes for playing (intro, etc.). Put [brackets] around pattern descriptions '.
          'and other text not needed when generating the full arrangement.'), ENT_QUOTES, 'UTF-8')?>">?</span>
    </label>
    <textarea name="instruction" id="instruction" rows="3"><?php echo htmlspecialchars($rec->Instruction, ENT_QUOTES, 'UTF-8'); ?></textarea>

    <div id="remarks-audio" class="form-group">
    <label for="remarks" style="margin-top:10px"><?=_('Remarks')?>
      <span class="help-icon" data-help="<?=htmlspecialchars(_('Notes and references, such as albums, videos, sheet music, web pages, and comments about the audio recordings'), ENT_QUOTES, 'UTF-8')?>">?</span>
    </label>
    <textarea name="remarks" id="remarks" rows="5"><?php echo htmlspecialchars($rec->Remarks, ENT_QUOTES, 'UTF-8'); ?></textarea>

    <div class="audio-section">
      <label><?=_('Upload Audio')?>
        <span class="help-icon" data-help="<?=htmlspecialchars(sprintf(_('MP3 format only; maximum file size: %s'),
            ini_get("upload_max_filesize")), ENT_QUOTES, 'UTF-8')?>">?</span>
      </label>
      <?php foreach (['en' => _('English'), 'jp' => _('Japanese')] as $alang => $alabel): ?>
      <div class="audio-slot">
        <label for="audiofile_<?=$alang?>" class="audio-slot-label"><?=$alabel?></label>
        <input type="file" name="audiofile_<?=$alang?>" id="audiofile_<?=$alang?>" class="audiofile" accept=".mp3,audio/mpeg">
        <div class="audio-size-warning" style="color: darkred; font-weight: bold; font-size: 0.9em"></div>
        <?php if (in_array($alang, $recAudio, true)): ?>
          <div style="font-size:0.88em;color:#666;margin-top:3px"><?=_('(Already uploaded. Choose a file only to replace it.)')?></div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    </div>

<?php if ($transposeFrom !== ''): ?>
    <div class="form-group" style="margin-top: 16px">
      <label for="targetkey"><?=_('Transpose whole song to different key:')?>
        <span class="help-icon" data-help="<?=htmlspecialchars(_('Rewrites the chords and the Key in this form. Nothing is stored until you save, so you can look it over first, or leave without saving.'), ENT_QUOTES, 'UTF-8')?>">?</span>
      </label>
      <div style="display: flex; gap: 6px; align-items: center">
        <select id="targetkey" style="width: auto">
<?php   foreach (key_choices(substr($transposeFrom, -1) === 'm') as $k)
          echo '          <option value="'.$k.'"'.($k === $transposeFrom ? ' selected' : '').'>'.$k."</option>\n"; ?>
        </select>
        <button type="button" id="transposebtn" class="ui-button ui-corner-all ui-state-disabled" disabled><?=_('Transpose')?></button>
      </div>
    </div>
<?php endif; ?>

    <button type="submit" form="editform" class="edit-save-btn ui-button ui-corner-all" style="align-self: center; margin-top: 16px"><?=$buttonText?></button>
  </div>

  <?php if ($useSections): ?>
  <div class="form-group form-group-sections">
    <div id="sections-head">
      <label><?=_('Sections')?>
        <span class="help-icon help-modal" data-dialog="lyrics-help">?</span>
      </label>
      <span id="vis-all"><span><?=_('Switch all to:')?></span><button type="button" class="vis-tab" data-mode="text"><?=_('Text')?></button><button type="button" class="vis-tab" data-mode="visual"><?=_('Visual')?></button></span>
    </div>
    <div id="sections-list">
      <?php
      if ($isNew) {
        echo section_row(0, null, $sectionTypes, $sectionJP);
      } else {
        foreach ($sectionRows as $i => $s) echo section_row($i, $s, $sectionTypes, $sectionJP);
      }
      ?>
    </div>
    <button type="button" id="add-section" class="ui-button ui-corner-all"><?=_('Add Section')?></button>
    <template id="sec-template"><?=section_row('__IDX__', null, $sectionTypes, $sectionJP)?></template>
  </div>
  <?php else: ?>
  <div class="form-group form-group-lyrics">
    <label for="lyrics"><?=_('Lyrics & Chords')?>
      <span class="help-icon help-modal" data-dialog="lyrics-help">?</span>
    </label>
    <textarea name="lyrics" id="lyrics" rows="14"
        style="min-height:350px; resize:vertical; font-family:'Courier New','メイリオ','Meiryo','ヒラギノ角ゴシック',monospace;
        line-height:1.3em"><?php echo htmlspecialchars($rec->Lyrics, ENT_QUOTES, 'UTF-8'); ?></textarea>
  </div>
  <?php endif; ?>

</div><!-- end main grid -->
</form>

<!-- Lyrics help: floating draggable guide (jQuery UI dialog, non-modal) -->
<div id="lyrics-help" title="<?=_('Lyrics & Chords Help')?>" style="display:none">
<?php if ($useSections): ?>
  <p class="help-head"><strong><?=_('Visual view')?></strong> (<?=_('chords are shown above the lyrics')?>)</p>
  <ul>
    <li><?=_('Click a character to put a chord above it. Type the chord, or pick one from the list: chords already used in this song, then common chords for the song\'s key.')?></li>
    <li><?=_('To change or delete a chord, click the chord or the character below it.')?></li>
    <li><?=sprintf(_('To move a chord, click it and use %1$s and %2$s to shift it one character left or right.'), '&#9664;', '&#9654;')?></li>
    <li><?=sprintf(_('Click %s at the end of a line to correct its words. The chords stay with their syllables.'), '&#9998;')?></li>
    <li><?=_('Click R at the start of a line to mark it as Japanese lyrics written in romaji.')?></li>
    <li><?=_('To add or remove lines, or to split a section, switch to Text.')?></li>
  </ul>
  <p class="help-head"><strong><?=_('Text view')?></strong> (<?=_('for typing or pasting lyrics')?>)</p>
<?php endif; ?>
  <p><?=_('Chords go in [square brackets] just before the syllable where the chord is played:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>A[E]mazing [E7/G#]grace, how [A]sweet the [E]sound</code></p>
  <p><?=_('If a kanji character represents multiple syllables and the chord is not played with the first one, you can use spaces to control the location:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>[ E]驚[E7/G#]くば[A]かり[E]の[ C#m]恵み[F#]なり[B B7]き</code></p>
  <p><?=_('To indicate Japanese lyrics written in romaji, start the line with [r]:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>[r]o[E]doro[E7/G#]ku ba[A]kari [E]no me[C#m]gumi [F#]nari[B B7]ki</code></p>
  <p><?=_('To add a note for worshippers, such as a Bible verse or a short translation, start the line with [n]. A notes line has no chords:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>[n]Psalm 23:1 "The LORD is my shepherd; I shall not want."</code></p>
</div>

<?php if ($useSections): ?>
<!-- Chord popup for the Visual view: shared by all sections, positioned by JS -->
<div id="vis-pop" style="display:none">
  <div class="vis-pop-row">
    <input type="text" id="vis-pop-in" placeholder="<?=_('chord')?>" autocapitalize="off" autocorrect="off" spellcheck="false">
    <button type="button" class="vis-ok ui-button ui-corner-all"><?=_('OK')?></button>
  </div>
  <div class="vis-pop-edit">
    <button type="button" class="vis-left ui-button ui-corner-all" title="<?=_('Move left')?>">&#9664;</button>
    <button type="button" class="vis-right ui-button ui-corner-all" title="<?=_('Move right')?>">&#9654;</button>
    <button type="button" class="vis-del ui-button ui-corner-all"><?=_('Delete')?></button>
  </div>
  <div class="vis-pop-chips"></div>
</div>
<?php endif; ?>

<?php load_scripts(['jquery', 'jqueryui']); ?>
<script type="text/javascript">
var maxUploadSize = <?=intval(ini_get("upload_max_filesize")) * 1024 * 1024?>;
var formChanged = false;
var mp3_regexp = /\.[Mm][Pp]3$/;
var sectionsMode = <?= $useSections ? 'true' : 'false' ?>;
var newCounter = 0;

function audioFileChosen() {
  return $('.audiofile').filter(function() { return this.files.length > 0; }).length > 0;
}

function formatBytes(bytes) {
  if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
  return (bytes / 1048576).toFixed(1) + ' MB';
}

function autoGrow(el) {
  var style = window.getComputedStyle(el);
  var minH = parseInt(style.minHeight) || 350;
  var borders = parseFloat(style.borderTopWidth) + parseFloat(style.borderBottomWidth) || 0;
  // Clearing height collapses the textarea so the document shrinks and the browser
  // clamps the page scroll. Snapshot scroll first, then restore after resizing.
  var pageScroll = window.scrollY;
  var boxScroll = el.scrollTop;
  // Temporarily clear min-height and height so scrollHeight reflects true content size,
  // not the rendered size imposed by min-height
  var savedMin = el.style.minHeight;
  el.style.minHeight = '';
  el.style.height = '';
  var scrollH = el.scrollHeight;
  el.style.minHeight = savedMin;
  el.style.height = Math.max(minH, scrollH + borders) + 'px';
  window.scrollTo(window.scrollX, pageScroll);
  el.scrollTop = boxScroll;
}

// Scan [chord] brackets: returns null if balanced and non-nested, else {line, snippet, type}.
// One pass catches every structural mistake: stray ] (], or ]...]), and unclosed [ ([ at end, or [...[).
function checkChordBrackets(text) {
  var open = false, openPos = 0;
  for (var i = 0; i < text.length; i++) {
    if (text[i] === '[') {
      if (open) return bracketProblem(text, openPos, 'unclosed');
      open = true; openPos = i;
    } else if (text[i] === ']') {
      if (!open) return bracketProblem(text, i, 'stray');
      open = false;
    }
  }
  if (open) return bracketProblem(text, openPos, 'unclosed');
  return null;
}

function bracketProblem(text, pos, type) {
  var line = text.substring(0, pos).split('\n').length;
  return { line: line, snippet: text.split('\n')[line - 1].trim(), type: type };
}

function checkChords(field, label) {
  var p = checkChordBrackets(field.value);
  if (!p) return true;
  var reason = p.type === 'unclosed'
    ? '<?=_('A "[" bracket is opened but never closed.')?>'
    : '<?=_('A closing "]" has no matching "[".')?>';
  alert('<?=sprintf(_('Problem with the brackets in %1$s, line %2$s:'), '{FIELD}', '{LINE}')?>'
      .replace('{FIELD}', label).replace('{LINE}', p.line)
      + '\n\n' + p.snippet + '\n\n' + reason);
  field.focus();
  return false;
}

// Each kept section must have a type and balanced chord brackets.
function validateSections() {
  var rows = document.querySelectorAll('#sections-list .sec-row');
  for (var i = 0; i < rows.length; i++) {
    if (rows[i].querySelector('.sec-del-flag').value === '1') continue;
    var ta = rows[i].querySelector('.sec-lyrics');
    if (ta.value.trim() === '') continue;
    var typeSel = rows[i].querySelector('select[name$="[type]"]');
    if (!typeSel.value) {
      alert('<?=_('Please choose a type for every section.')?>');
      typeSel.focus();
      return false;
    }
    // Either problem below is fixed in the textarea, so bring it back if the Visual view is hiding it.
    if (checkChordBrackets(ta.value) || ta.value.length > 3000) visSetMode($(ta).data('vis'), 'text');
    if (!checkChords(ta, '<?=_("Sections")?>')) return false;
    // section.Lyrics is varchar(3000); warn before an over-long value hits the DB.
    if (ta.value.length > 3000) {
      alert('<?=addslashes(_("One section is too long ({COUNT} characters, maximum 3000). Please shorten it or split it."))?>'
        .replace('{COUNT}', ta.value.length));
      ta.focus();
      return false;
    }
  }
  return true;
}

function validateForm() {
  var f = document.editform;
  if (!f.origtitle.value.trim()) {
    alert('<?=_("Please enter the title!")?>');
    f.origtitle.focus();
    return false;
  }
  if (!f.origlang.value) {
    alert('<?=_("Please choose the original language.")?>');
    f.origlang.focus();
    return false;
  }
  if (sectionsMode) {
    if (!validateSections()) return false;
  } else {
    if (!checkChords(f.lyrics, '<?=_("Lyrics & Chords")?>')) return false;
  }
  if (!checkChords(f.instruction, '<?=_("Instructions")?>')) return false;
  // The VARCHAR(255) textareas have no maxlength; warn before an over-long value hits the DB.
  if (f.instruction.value.length > 250) {
    alert('<?=_('Instructions is too long (maximum 250 characters). Please shorten it.')?>');
    f.instruction.focus();
    return false;
  }
  if (f.remarks.value.length > 2000) {
    alert('<?=_('Remarks is too long (maximum 2000 characters). Please shorten it.')?>');
    f.remarks.focus();
    return false;
  }
  var audioInputs = $('.audiofile').get();
  for (var a = 0; a < audioInputs.length; a++) {
    var af = audioInputs[a];
    if (af.files.length && !mp3_regexp.test(af.files[0].name)) {
      alert('<?=_("Only MP3 files can be accepted for audio.")?>');
      af.value = '';
      return false;
    }
    if (af.files.length && af.files[0].size > maxUploadSize) {
      alert('<?=addslashes(sprintf(_("The selected file is too large (%1\$s, limit: %2\$s). Please choose a smaller file."),
          "{SIZE}", ini_get("upload_max_filesize")))?>'.replace('{SIZE}', formatBytes(af.files[0].size)));
      af.value = '';
      $(af).siblings('.audio-size-warning').text('');
      return false;
    }
  }
  // Pattern letters must reference sections that exist in Lyrics (blob mode only).
  // Section regex matches pdflayout.php: blank line optionally containing dashes.
  if (!sectionsMode) {
    var patternLetters = f.pattern.value.replace(/[^A-Z]/g, '').split('');
    if (patternLetters.length > 0) {
      var stanzaCount = f.lyrics.value.replace(/\s+$/, '').split(/\n-*\s*\n/).length;
      for (var i = 0; i < patternLetters.length; i++) {
        if (patternLetters[i].charCodeAt(0) - 65 >= stanzaCount) {
          alert('<?=addslashes(_("Pattern letter {LETTER} (and any higher letters) refers to a section that doesn't exist. ".
              "The Lyrics have only {COUNT} section(s) (separated by blank lines or dashes). Please update the Pattern or add more sections."))?>'
            .replace('{LETTER}', patternLetters[i]).replace('{COUNT}', stanzaCount));
          f.pattern.focus();
          return false;
        }
      }
    }
  }
  return true;
}

function secAutoGrow(el) {
  el.style.height = 'auto';
  el.style.height = (el.scrollHeight + 2) + 'px';
}

/* ===== Visual view of a section's lyrics =====
   The textarea stays the form field and the only thing saved. The Visual view parses its bracket
   text into lines and writes every change straight back as bracket text.
   A line is {raw, marker, text, chords, bad, notes}: marker is the leading "[r]" or "[n]" (or ''),
   text is the lyrics with the brackets taken out, and chords is a list of {pos, name}, pos being
   where in text the chord sits. A notes line never has chords. Each section keeps its state (st)
   on its textarea as $(ta).data('vis'). */

var visText = {
  splitNote: '<?=_('Switch to Text view to split a section.')?>',
  badLine: '<?=_('Bracket problem on this line - fix it in the Text view')?>',
  notesBrackets: '<?=_('[Brackets] on a notes line are left out of every output - use parentheses in the Text view')?>',
  romaji: '<?=_('Romaji line')?>',
  notes: '<?=_('Notes line')?>',
  editLine: '<?=_('Edit the words on this line')?>'
};
var visPop = null;   // the open chord popup: {st, n, pos, ci}; ci is -1 for a new chord

// Splits text into what a reader sees as characters (a kana with its dakuten stays whole),
// each with its position in the string.
var visSegmenter = (window.Intl && Intl.Segmenter) ? new Intl.Segmenter(undefined, {granularity: 'grapheme'}) : null;
function visGraphemes(s) {
  var out = [];
  if (visSegmenter) {
    for (var g of visSegmenter.segment(s)) out.push({i: g.index, ch: g.segment});
  } else {
    var i = 0;
    Array.from(s).forEach(function(ch) { out.push({i: i, ch: ch}); i += ch.length; });
  }
  return out;
}

// One line of bracket text -> a line object. A line whose brackets don't pair up, or a notes line
// with any bracket after its marker, is kept verbatim (bad=true) and never rewritten.
function visParseLine(raw) {
  var line = {raw: raw, marker: '', text: '', chords: [], bad: false, notes: false};
  var s = raw, m = /^\s*\[[nN]\]/.exec(s);
  if (m) {
    line.notes = true;
    line.marker = m[0];
    line.text = s.slice(m[0].length);
    line.bad = /[\[\]]/.test(line.text);
    return line;
  }
  m = /^\[[rR]\]/.exec(s);
  if (m) { line.marker = m[0]; s = s.slice(3); }
  var i = 0;
  while (i < s.length) {
    var c = s[i];
    if (c === '[') {
      var j = s.indexOf(']', i);
      if (j < 0 || s.slice(i + 1, j).indexOf('[') >= 0) { line.bad = true; return line; }
      line.chords.push({pos: line.text.length, name: s.slice(i + 1, j)});
      i = j + 1;
    } else if (c === ']') {
      line.bad = true; return line;
    } else {
      line.text += c; i++;
    }
  }
  return line;
}

// A line object -> bracket text. For an untouched line this gives back exactly what was parsed.
function visSerializeLine(line) {
  if (line.bad) return line.raw;
  var out = line.marker, last = 0;
  line.chords.forEach(function(c) {
    out += line.text.slice(last, c.pos) + '[' + c.name + ']';
    last = c.pos;
  });
  return out + line.text.slice(last);
}

// The lyrics went from a to b in one contiguous edit: keep each chord on the character it was on.
function visRemapChords(line, a, b) {
  var max = Math.min(a.length, b.length), p = 0, s = 0;
  while (p < max && a[p] === b[p]) p++;                                    // unchanged start
  while (s < max - p && a[a.length - 1 - s] === b[b.length - 1 - s]) s++;  // unchanged end
  var d = b.length - a.length, midEnd = b.length - s;
  line.chords.forEach(function(c) {
    if (c.pos <= p) return;
    if (c.pos >= a.length - s) c.pos += d;
    else c.pos = Math.min(c.pos, midEnd);
  });
}

// The six or seven everyday chords of a key, e.g. "G" -> G Am Bm C D Em.
function visKeyChords(key) {
  var sharp = ['C','C#','D','D#','E','F','F#','G','G#','A','A#','B'];
  var flat  = ['C','Db','D','Eb','E','F','Gb','G','Ab','A','Bb','B'];
  var m = /^([A-G][#b]?)(m?)/.exec((key || '').trim());
  if (!m) return [];
  var minor = m[2] === 'm';
  var idx = sharp.indexOf(m[1]);
  if (idx < 0) idx = flat.indexOf(m[1]);
  if (idx < 0) return [];
  var flatKeys = minor ? ['Dm','Gm','Cm','Fm','Bbm','Ebm'] : ['F','Bb','Eb','Ab','Db','Gb'];
  var names = flatKeys.indexOf(m[1] + m[2]) >= 0 ? flat : sharp;
  var steps = minor ? [[0,'m'],[3,''],[5,'m'],[7,'m'],[7,''],[8,''],[10,'']]
                    : [[0,''],[2,'m'],[4,'m'],[5,''],[7,''],[9,'m']];
  return steps.map(function(step) { return names[(idx + step[0]) % 12] + step[1]; });
}

// The chord pills for the popup: every chord used in the song (plain ones first, then clusters
// and parenthesized ones, most-used first within each), then the key's chords not used yet.
function visPaletteChips() {
  var counts = {};
  $('#sections-list .sec-row').each(function() {
    if ($(this).find('.sec-del-flag').val() === '1') return;
    var re = /\[([^\[\]]*)\]/g, m, v = $(this).find('.sec-lyrics').val();
    while ((m = re.exec(v))) {
      var name = m[1].trim();
      if (name === '' || /^[rRnN]$/.test(name)) continue;
      counts[name] = (counts[name] || 0) + 1;
    }
  });
  var special = function(c) { return /[\s()]/.test(c) ? 1 : 0; };
  var used = Object.keys(counts).sort(function(a, b) {
    return special(a) - special(b) || counts[b] - counts[a];
  });
  var suggested = visKeyChords($('#songkey').val()).filter(function(c) { return !counts[c]; });

  var $chips = $(document.createDocumentFragment());
  used.forEach(function(c) {
    $chips.append($('<button type="button" class="vis-chip">').attr('data-chord', c).text(c));
  });
  suggested.forEach(function(c) {
    $chips.append($('<button type="button" class="vis-chip vis-sugg">').attr('data-chord', c).text(c));
  });
  return $chips;
}

// The chords-over-lyrics markup for one line. Every character is its own span (data-pos) so a
// click can be traced back to a position; a last empty span takes a chord at the end of the line.
function visLineBody(line) {
  var $body = $('<div class="vis-body">');
  var chords = line.chords, hasChords = chords.length > 0, ci = 0, $cur = null;
  function newSeg(chord, idx) {
    var $seg = $('<span class="vis-seg">');
    if (hasChords) {
      var $chord = $('<span class="vis-chord">');
      if (chord) $chord.addClass('vis-has').attr('data-ci', idx).text(chord.name === '' ? '?' : chord.name);
      $seg.append($chord);
    }
    var $lyr = $('<span class="vis-lyr">');
    $seg.append($lyr);
    $body.append($seg);
    return $lyr;
  }
  if (!hasChords || chords[0].pos > 0) $cur = newSeg(null);
  visGraphemes(line.text).forEach(function(g) {
    while (ci < chords.length && chords[ci].pos <= g.i) { $cur = newSeg(chords[ci], ci); ci++; }
    $cur.append($('<span class="vis-ch">').attr('data-pos', g.i).text(g.ch));
  });
  while (ci < chords.length) { $cur = newSeg(chords[ci], ci); ci++; }
  $cur.append($('<span class="vis-ch vis-end">').attr('data-pos', line.text.length).html('&nbsp;'));
  return $body;
}

// One whole row of the view: romaji button, the line (or its word-editing input), pencil.
// A notes line gets an N label instead of the button, and plain text with nowhere to put a chord.
function visLineEl(st, n) {
  var line = st.lines[n];
  var $line = $('<div class="vis-line">').attr('data-n', n).toggleClass('vis-romaji', !!line.marker && !line.notes);
  if (line.bad)
    return $line.append($('<div class="vis-bad">').attr('title', line.notes ? visText.notesBrackets : visText.badLine).text(line.raw));
  if (line.notes) {
    $line.addClass('vis-notes').append($('<span class="vis-n">N</span>').attr('title', visText.notes));
    if (st.editing === n) {
      var $in = $('<input type="text" class="vis-line-in" spellcheck="false">').val(line.text);
      return $line.addClass('vis-editing').append($('<div class="vis-editcol">').append($in));
    }
    $line.append($('<div class="vis-body">').text(line.text));
    $line.append($('<button type="button" class="vis-edit">&#9998;</button>').attr('title', visText.editLine));
    return $line;
  }
  if (line.text === '' && !line.chords.length) return $line.addClass('vis-blank');
  $line.toggleClass('vis-chorded', line.chords.length > 0);
  $line.append($('<button type="button" class="vis-rom">R</button>').attr('title', visText.romaji));
  if (st.editing === n) {
    var $col = $('<div class="vis-editcol">');
    $col.append(visLineBody(line).addClass('vis-preview'));
    $col.append($('<input type="text" class="vis-line-in" spellcheck="false">').val(line.text));
    return $line.addClass('vis-editing').append($col);
  }
  $line.append(visLineBody(line));
  $line.append($('<button type="button" class="vis-edit">&#9998;</button>').attr('title', visText.editLine));
  return $line;
}

function visRenderLine(st, n) {
  var $new = visLineEl(st, n);
  st.$view.find('.vis-line[data-n="' + n + '"]').replaceWith($new);
  return $new;
}

// Rebuilds a section's whole view from its textarea.
function visRender(st) {
  st.editing = null;
  st.lines = st.ta.value.split('\n').map(visParseLine);
  var $lines = $('<div class="vis-lines">');
  st.lines.forEach(function(line, n) { $lines.append(visLineEl(st, n)); });
  st.$view.empty().append($lines);
}

// Writes the lines back to the textarea. The input event is for the change tracker;
// selfWrite stops the view from rebuilding itself in answer to its own write.
function visSync(st) {
  st.ta.value = st.lines.map(visSerializeLine).join('\n');
  st.selfWrite = true;
  $(st.ta).trigger('input');
  st.selfWrite = false;
}

// Line n was changed in the view: save it to the textarea and redraw that line.
function visChanged(st, n) {
  visSync(st);
  return visRenderLine(st, n);
}

function visSetMode(st, mode) {
  visClosePop();
  visFinishEdit(st, true);
  st.mode = mode;
  st.$row.find('.vis-tab').each(function() { $(this).toggleClass('vis-active', $(this).data('mode') === mode); });
  st.$row.toggleClass('vis-on', mode === 'visual');
  var $split = st.$row.find('.sec-split');
  if (!$split.data('text-title')) $split.data('text-title', $split.attr('title'));
  $split.attr('title', mode === 'visual' ? visText.splitNote : $split.data('text-title'));
  if (mode === 'visual') {
    visRender(st);
    $(st.ta).hide();
    st.$view.show();
  } else {
    st.$view.hide();
    $(st.ta).show();
    secAutoGrow(st.ta);
  }
  visUpdateAll();
}

// Lights the "Switch all to" button that matches when every section with lyrics is in the same
// mode, and neither when they are mixed.
function visUpdateAll() {
  var modes = {};
  $('#sections-list .sec-row').each(function() {
    var ta = $(this).find('.sec-lyrics')[0], st = $(ta).data('vis');
    if (!st || $(this).find('.sec-del-flag').val() === '1' || ta.value.trim() === '') return;
    modes[st.mode] = true;
  });
  var found = Object.keys(modes), shared = found.length === 1 ? found[0] : '';
  $('#vis-all .vis-tab').each(function() { $(this).toggleClass('vis-active', $(this).data('mode') === shared); });
}

// Sets up a section row. One with lyrics opens in Visual, an empty one in Text, unless mode says which.
function visInit(ta, mode) {
  var $row = $(ta).closest('.sec-row');
  var st = {ta: ta, $row: $row, $view: $row.find('.vis-view'), mode: 'text', lines: [], editing: null, selfWrite: false};
  $(ta).data('vis', st);
  visSetMode(st, mode || (ta.value.trim() === '' ? 'text' : 'visual'));
}

// The textarea was changed from outside the view: redraw if the view is showing.
function visRefresh(ta) {
  var st = $(ta).data('vis');
  if (st && st.mode === 'visual' && !st.selfWrite) visRender(st);
}

// The state of the section that an element inside it belongs to.
function visState(el) {
  return $(el).closest('.sec-row').find('.sec-lyrics').data('vis');
}

// Back into position order; chords at the same position keep the order they had.
function visSortChords(line) {
  line.chords = line.chords.map(function(c, i) { return {c: c, i: i}; })
    .sort(function(a, b) { return a.c.pos - b.c.pos || a.i - b.i; })
    .map(function(x) { return x.c; });
}

function visChordAt(line, pos) {
  for (var i = line.chords.length - 1; i >= 0; i--) if (line.chords[i].pos === pos) return i;
  return -1;
}

function visPlaceChord(st, n, pos, name) {
  var line = st.lines[n], ci = visChordAt(line, pos);
  if (ci >= 0) line.chords[ci].name = name;
  else { line.chords.push({pos: pos, name: name}); visSortChords(line); }
  visChanged(st, n);
}

function visClosePop() {
  if (!visPop) return;
  visPop = null;
  $('#vis-pop').hide();
  $('.vis-sel').removeClass('vis-sel');
}

// Keeps the spot being edited highlighted while the popup is open.
function visMarkSel(el) {
  $('.vis-sel').removeClass('vis-sel');
  $(el).addClass('vis-sel');
}

// Puts the popup just under the lyrics of the clicked spot, so a chord and its words both stay visible.
function visAnchorPop(el) {
  var r = el.getBoundingClientRect(), $pop = $('#vis-pop');
  var bottom = $(el).closest('.vis-seg')[0].getBoundingClientRect().bottom;
  var left = Math.max(4, Math.min(r.left - 8, document.documentElement.clientWidth - $pop.outerWidth() - 4));
  $pop.css({top: bottom + window.scrollY + 2, left: left + window.scrollX});
}

// Opens the popup for position pos of line n; ci is the chord already there, or -1.
function visOpenPop(st, n, pos, ci, anchor) {
  var $pop = $('#vis-pop');
  visPop = {st: st, n: n, pos: pos, ci: ci};
  $pop.find('.vis-pop-chips').empty().append(visPaletteChips());
  $pop.find('.vis-pop-edit').toggle(ci >= 0);
  $('#vis-pop-in').val(ci >= 0 ? st.lines[n].chords[ci].name : '');
  $pop.show();
  visAnchorPop(anchor);
  visMarkSel(anchor);
  // On a touch screen, leave the keyboard down until the user actually wants to type.
  if (window.matchMedia('(pointer: fine)').matches) $('#vis-pop-in').focus().select();
}

// Closes the popup and applies the name: a blank name deletes the chord being edited.
function visCommitPop(name) {
  if (!visPop) return;
  var p = visPop, line = p.st.lines[p.n];
  name = name.replace(/[\[\]]/g, '').replace(/\s+$/, '');
  visClosePop();
  if (name.trim() === '') {
    if (p.ci < 0) return;
    line.chords.splice(p.ci, 1);
    visChanged(p.st, p.n);
  } else {
    visPlaceChord(p.st, p.n, p.pos, name);
  }
}

// Moves the chord in the popup one character left (-1) or right (1); the popup follows it.
function visNudgePop(dir) {
  if (!visPop || visPop.ci < 0) return;
  var line = visPop.st.lines[visPop.n], chord = line.chords[visPop.ci];
  var stops = visGraphemes(line.text).map(function(g) { return g.i; });
  stops.push(line.text.length);
  var at = stops.indexOf(chord.pos);
  if (at < 0) at = stops.findIndex(function(s) { return s > chord.pos; });
  var to = at + dir;
  if (to < 0 || to >= stops.length) return;
  chord.pos = stops[to];
  visSortChords(line);
  visPop.ci = line.chords.indexOf(chord);
  visPop.pos = chord.pos;
  var $line = visChanged(visPop.st, visPop.n);
  var el = $line.find('.vis-chord[data-ci="' + visPop.ci + '"]')[0];
  visAnchorPop(el);
  visMarkSel(el);
}

// Turns line n into an input holding just its words; a copy is kept in case of Esc.
function visStartEdit(st, n) {
  visClosePop();
  visFinishEdit(st, true);
  var line = st.lines[n];
  st.editing = n;
  st.backup = {text: line.text, chords: line.chords.map(function(c) { return {pos: c.pos, name: c.name}; })};
  visRenderLine(st, n).find('.vis-line-in').focus();
}

function visFinishEdit(st, keep) {
  if (st.editing === null) return;
  var n = st.editing, line = st.lines[n];
  st.editing = null;
  if (!keep) { line.text = st.backup.text; line.chords = st.backup.chords; }
  visChanged(st, n);
}

$(document).ready(function() {

  // --- Auto-grow lyrics textarea (blob mode only) ---
  var lyricsEl = document.getElementById('lyrics');
  if (lyricsEl) {
    autoGrow(lyricsEl);
    $('#lyrics').on('input', function() { autoGrow(this); });
  }

  // --- Section editor (converted / new songs) ---
  if (sectionsMode) {
    var prevKeptRow = function($row) {
      return $row.prevAll('.sec-row').filter(function() {
        return $(this).find('.sec-del-flag').val() !== '1';
      }).first();
    };
    var nextKeptRow = function($row) {
      return $row.nextAll('.sec-row').filter(function() {
        return $(this).find('.sec-del-flag').val() !== '1';
      }).first();
    };

    $('.sec-lyrics').each(function() { secAutoGrow(this); visInit(this); });
    // visRefresh is for a rewrite from outside the view, such as Transpose.
    $('#sections-list').on('input', '.sec-lyrics', function() { secAutoGrow(this); visRefresh(this); visUpdateAll(); });

    $('#add-section').on('click', function() {
      var idx = 'n' + (newCounter++);
      $('#sections-list').append($('#sec-template').html().replace(/__IDX__/g, idx));
      var $ta = $('#sections-list .sec-row').last().find('.sec-lyrics');
      $ta.each(function() { secAutoGrow(this); visInit(this); });
      $ta.focus();
      formChanged = true;
    });

    $('#sections-list').on('click', '.sec-alt-link', function() {
      $(this).prop('hidden', true).siblings('.sec-variant').prop('hidden', false).find('select').focus();
    });

    $('#sections-list').on('click', '.sec-remove', function() {
      var $row = $(this).closest('.sec-row');
      var uses = parseInt($row.data('uses'), 10) || 0;
      if (uses > 0 && !confirm(<?=json_encode(_('This section is in %d usage records and will be taken out of them. Remove it?'))?>.replace('%d', uses))) return;
      if (parseInt($row.find('.sec-id').val(), 10) > 0) {
        $row.find('.sec-del-flag').val('1');   // existing row: mark for deletion, keep in POST
        $row.slideUp(150);
      } else {
        $row.remove();                          // never-saved row: just drop it
      }
      visUpdateAll();
      formChanged = true;
    });

    // Merge a section up into the one above (blank line between); the merged-away
    // section is removed, and its id is scrubbed from patterns server-side.
    $('#sections-list').on('click', '.sec-combine', function() {
      var $row  = $(this).closest('.sec-row');
      var $prev = prevKeptRow($row);
      if (!$prev.length) return;   // nothing above to merge into
      var $prevTa = $prev.find('.sec-lyrics');
      var top    = $prevTa.val().replace(/\n+$/, '');
      var bottom = $row.find('.sec-lyrics').val().replace(/^\n+/, '');
      $prevTa.val(top + (top !== '' ? '\n\n' : '') + bottom);
      secAutoGrow($prevTa[0]);
      visRefresh($prevTa[0]);
      if (parseInt($row.find('.sec-id').val(), 10) > 0) {
        $row.find('.sec-del-flag').val('1');
        $row.find('.sec-combine-into').val($prev.data('idx'));   // usage history follows it on save
        $row.slideUp(150);
      } else {
        $row.remove();
      }
      $prevTa.focus();
      visUpdateAll();
      formChanged = true;
    });

    // Save stores the on-screen order as section.SortOrder.
    $('#sections-list').on('click', '.sec-up, .sec-down', function() {
      var $row = $(this).closest('.sec-row');
      if ($(this).hasClass('sec-up')) {
        var $prev = prevKeptRow($row);
        if (!$prev.length) return;
        $row.insertBefore($prev);
      } else {
        var $next = nextKeptRow($row);
        if (!$next.length) return;
        $row.insertAfter($next);
      }
      this.focus();
      formChanged = true;
    });

    // Divide a section at the cursor: text before stays, text after becomes a new
    // section right below. On save it's inserted just after its parent in every
    // pattern (parent -> parent,child), so arrangements keep their repeats.
    $('#sections-list').on('click', '.sec-split', function() {
      var $row = $(this).closest('.sec-row');
      if ($row.hasClass('vis-on')) {   // the Visual view has no text cursor to split at
        $row.find('.vis-note').remove();
        $('<div class="vis-note">').text(visText.splitNote).insertAfter($row.find('.sec-controls'))
          .delay(2500).fadeOut(400, function() { $(this).remove(); });
        return;
      }
      var ta   = $row.find('.sec-lyrics')[0];
      var pos  = (ta.selectionStart == null) ? ta.value.length : ta.selectionStart;
      var top    = ta.value.slice(0, pos).replace(/\n+$/, '');
      var bottom = ta.value.slice(pos).replace(/^\n+/, '');
      if (top === '' || bottom === '') return;   // cursor at an edge: nothing to split off
      ta.value = top;
      secAutoGrow(ta);

      var idx = 'n' + (newCounter++);
      var $new = $($('#sec-template').html().replace(/__IDX__/g, idx));
      $new.find('.sec-lyrics').val(bottom);
      $new.find('select[name$="[lang]"]').val($row.find('select[name$="[lang]"]').val());
      var variant = $row.find('select[name$="[variant]"]').val();
      $new.find('select[name$="[variant]"]').val(variant);
      if (variant !== '0') {
        $new.find('.sec-alt-link').prop('hidden', true);
        $new.find('.sec-variant').prop('hidden', false);
      }
      $new.find('.sec-split-parent').val($row.attr('data-idx'));
      $new.insertAfter($row);
      secAutoGrow($new.find('.sec-lyrics')[0]);
      visInit($new.find('.sec-lyrics')[0], 'text');   // someone splitting a pasted song into many sections keeps typing
      $new.find('select[name$="[type]"]').focus();   // its type is unset — prompt for one
      formChanged = true;
    });

    // --- Visual view of each section ---
    $('#vis-pop').appendTo('body');   // out of the page layout, so it can be placed by page coordinates

    $('#sections-list').on('click', '.vis-tab', function() {
      visSetMode(visState(this), $(this).data('mode'));
    });
    // Every section at once. An empty section stays in Text, where it can be typed into.
    $('#vis-all').on('click', '.vis-tab', function() {
      var mode = $(this).data('mode');
      // Colour the button now, and give the browser a moment to show it before the slower
      // work of redrawing every section; visUpdateAll() then sets the true state.
      $('#vis-all .vis-tab').removeClass('vis-active');
      $(this).addClass('vis-active');
      setTimeout(function() {
        $('#sections-list .sec-lyrics').each(function() {
          if (mode === 'visual' && this.value.trim() === '') return;
          visSetMode($(this).data('vis'), mode);
        });
        visUpdateAll();
      }, 30);
    });

    // A click on a character: add a chord there, or edit the one already there.
    $('#sections-list').on('click', '.vis-body:not(.vis-preview) .vis-ch', function() {
      var st = visState(this), n = +$(this).closest('.vis-line').attr('data-n'), pos = +$(this).attr('data-pos');
      var ci = visChordAt(st.lines[n], pos);
      var anchor = ci >= 0 ? $(this).closest('.vis-body').find('.vis-chord[data-ci="' + ci + '"]')[0] : this;
      visOpenPop(st, n, pos, ci, anchor);
    });

    $('#sections-list').on('click', '.vis-body:not(.vis-preview) .vis-chord.vis-has', function() {
      var st = visState(this), n = +$(this).closest('.vis-line').attr('data-n'), ci = +$(this).attr('data-ci');
      visOpenPop(st, n, st.lines[n].chords[ci].pos, ci, this);
    });

    $('#sections-list').on('click', '.vis-rom', function() {
      var st = visState(this), n = +$(this).closest('.vis-line').attr('data-n'), line = st.lines[n];
      line.marker = line.marker ? '' : '[r]';
      visChanged(st, n);
    });

    // Editing a line's words: chords follow their characters as the text changes.
    $('#sections-list').on('click', '.vis-edit', function() {
      visStartEdit(visState(this), +$(this).closest('.vis-line').attr('data-n'));
    });
    $('#sections-list').on('input', '.vis-line-in', function() {
      var st = visState(this), line = st.lines[st.editing];
      var clean = this.value.replace(/[\[\]]/g, '');
      if (clean !== this.value) this.value = clean;
      visRemapChords(line, line.text, clean);
      line.text = clean;
      $(this).siblings('.vis-preview').replaceWith(visLineBody(line).addClass('vis-preview'));
    });
    $('#sections-list').on('keydown', '.vis-line-in', function(e) {
      if (e.isComposing) return;
      if (e.key === 'Enter') { e.preventDefault(); visFinishEdit(visState(this), true); }
      else if (e.key === 'Escape') { e.stopPropagation(); visFinishEdit(visState(this), false); }
    });
    $('#sections-list').on('focusout', '.vis-line-in', function() {
      var st = visState(this);
      if (st) visFinishEdit(st, true);
    });

    $('#vis-pop').on('click', '.vis-chip', function() { visCommitPop($(this).attr('data-chord')); });
    $('#vis-pop').on('click', '.vis-ok', function() { visCommitPop($('#vis-pop-in').val()); });
    $('#vis-pop').on('click', '.vis-left', function() { visNudgePop(-1); });
    $('#vis-pop').on('click', '.vis-right', function() { visNudgePop(1); });
    $('#vis-pop').on('click', '.vis-del', function() { visCommitPop(''); });
    $('#vis-pop-in').on('keydown', function(e) {
      if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); visCommitPop(this.value); }
    });
    $(document).on('mousedown touchstart', function(e) {
      if (visPop && !$(e.target).closest('#vis-pop').length) visClosePop();
    });
    $(document).on('keydown', function(e) {
      if (e.key === 'Escape') visClosePop();
    });
  }

  // Enter in a one-line field would submit the form (browser "implicit submission");
  // only the Save buttons should save. Leave an IME's conversion-confirming Enter alone.
  $('#editform').on('keydown', 'input[type="text"]', function(e) {
    if (e.key === 'Enter' && !e.isComposing) e.preventDefault();
  });

  // --- Track changes for beforeunload warning ---
  $('#editform').on('change input', 'input, textarea, select:not(#targetkey)', function() {
    formChanged = true;
  });
  window.addEventListener('beforeunload', function(e) {
    if (formChanged) {
      e.preventDefault();
      return '';
    }
  });

  // --- Client-side audio file size pre-check (warning only) ---
  $('.audiofile').on('change', function() {
    var $warn = $(this).siblings('.audio-size-warning');
    if (this.files.length && this.files[0].size > maxUploadSize) {
      $warn.text('<?=addslashes(sprintf(_("The selected file is too large (%1\$s, limit: %2\$s). Please choose a smaller file."),
          "{SIZE}", ini_get("upload_max_filesize")))?>'.replace('{SIZE}', formatBytes(this.files[0].size)));
    } else {
      $warn.text('');
    }
  });

  // --- Help icon tooltips (click to toggle) ---
  // preventDefault stops <label> from focusing the input when the ? icon is clicked
  $('.help-icon:not(.help-modal)').on('click', function(e) {
    e.preventDefault();
    e.stopPropagation();
    var $this = $(this);
    if ($this.find('.help-tooltip').length) {
      $this.find('.help-tooltip').remove();
      return;
    }
    $('.help-tooltip').remove();
    $this.append('<div class="help-tooltip">' + $this.data('help') + '</div>');
    // No room on the right (an icon near the edge, or a phone): drop it below the icon, kept on screen.
    var $tip = $this.find('.help-tooltip'), maxRight = document.documentElement.clientWidth - 6;
    if ($tip[0].getBoundingClientRect().right > maxRight) {
      $tip.addClass('help-tooltip-below');
      var rect = $tip[0].getBoundingClientRect();
      if (rect.right > maxRight) $tip.css('margin-left', -Math.min(rect.right - maxRight, rect.left - 6));
    }
  });
  $(document).on('click', function() { $('.help-tooltip').remove(); });

  // --- Lyrics help: floating draggable guide ---
  $('#lyrics-help').dialog({
    autoOpen: false,
    modal: false,
    width: 500
  });
  $('.help-modal').on('click', function(e) {
    e.preventDefault();
    e.stopPropagation();
    // Sized at each opening, so it fits whatever width the window is now.
    $('#lyrics-help').dialog('option', 'width', Math.min(500, $(window).width() - 16)).dialog('open');
  });

  var keyCanonical = <?=json_encode(key_canonical())?>;
  var capoLabels = <?=json_encode($capoLabels, JSON_UNESCAPED_UNICODE)?>;

  // Capo choices name the chord shapes for the key in the Key field; plain fret numbers without one.
  function relabelCapo() {
    var m = /^[A-G][#b]?m?/.exec($('#songkey').val().trim());
    var labels = m && capoLabels[keyCanonical[m[0]]];
    $('#capo option').each(function(c) { $(this).text(labels ? labels[c] : (c || <?=json_encode(_('None'))?>)); });
  }
  $('#songkey').on('input change', relabelCapo);
  relabelCapo();

<?php if ($transposeFrom !== ''): ?>
  // --- Transpose the chords in the form (page-local endpoint at the top of this file).
  //     Nothing is written until the form is saved, so this doubles as the preview. ---
  var keyChoices = {major: <?=json_encode(key_choices(false))?>, minor: <?=json_encode(key_choices(true))?>};

  // The button is only live once a key other than the song's own is chosen. .ui-button styling
  // overrides the browser's disabled look, so ui-state-disabled has to carry it visually.
  var currentKey = null;
  function enableTranspose() {
    var off = !currentKey || $('#targetkey').val() === currentKey;
    $('#transposebtn').prop('disabled', off).toggleClass('ui-state-disabled', off);
  }

  // Keep the target list and its default in step with whatever is typed in the Key field.
  function syncTargetKey() {
    var m = /^[A-G][#b]?m?/.exec($('#songkey').val().trim());
    var $sel = $('#targetkey');
    currentKey = m ? (keyCanonical[m[0]] || null) : null;
    $sel.prop('disabled', !currentKey);
    if (currentKey) {
      var list = keyChoices[currentKey.slice(-1) === 'm' ? 'minor' : 'major'];
      if ($sel.data('list') !== list.join()) {
        $sel.empty().data('list', list.join());
        $.each(list, function(i, k) { $sel.append($('<option>', {value: k, text: k})); });
      }
      $sel.val(currentKey);
    }
    enableTranspose();
  }
  $('#songkey').on('input change', syncTargetKey);
  $('#targetkey').on('change', enableTranspose);
  syncTargetKey();

  // confirmed = the user has already agreed to brackets that mix words and chords.
  function runTranspose(confirmed) {
    var $areas = $('#lyrics').length ? $('#lyrics') : $('.sec-lyrics');
    var $btn = $('#transposebtn').prop('disabled', true);
    $.ajax({
      url: 'edit.php',
      type: 'POST',
      data: {
        action: 'Transpose',
        fromkey: $('#songkey').val(),
        targetkey: $('#targetkey').val(),
        capo: $('#capo').val(),
        confirmed: confirmed ? 1 : 0,
        texts: $areas.map(function() { return this.value; }).get()
      },
      dataType: 'json',
      success: function(r) {
        $btn.prop('disabled', false);
        if (r.confirm) { if (confirm(r.confirm)) runTranspose(true); return; }
        if (!r.success) { alert(r.error); return; }
        // trigger('input') so the textareas re-grow and the change tracker notices.
        $areas.each(function(i) { this.value = r.texts[i]; }).trigger('input');
        $('#capo').val(r.capo);
        $('#songkey').val(r.songkey).trigger('input');   // also re-syncs the target select and capo labels
      },
      error: function(xhr) {
        console.error('Transpose failed:', xhr.status, xhr.responseText);
        alert(<?=json_encode(_('Transpose failed. Please try again or check with the administrator.'))?>);
        $btn.prop('disabled', false);
      }
    });
  }
  $('#transposebtn').on('click', function() { runTranspose(false); });

<?php endif; ?>
  // --- AJAX form submission ---
  $('#editform').on('submit', function(e) {
    e.preventDefault();
    if (!validateForm()) return false;

    var $btns = $('.edit-save-btn');
    var $statuses = $('.save-status');
    var restoreBtns = function() {
      $btns.each(function() { $(this).text($(this).data('label')); }).prop('disabled', false);
    };
    $btns.each(function() { $(this).data('label', $(this).text()); });
    $btns.text('<?=_("Saving...")?>').prop('disabled', true);
    $statuses.text('').css('color', '');

    var formData = new FormData(this);
    formData.append('action', 'SongSave');
    // Enter in a field submits via the first (plain Save) button, so only a deliberate click marks reviewed.
    var submitter = e.originalEvent && e.originalEvent.submitter;
    if (submitter && submitter.id === 'save-reviewed') formData.set('markreviewed', '1');

    $.ajax({
      url: 'ajax_action.php',
      type: 'POST',
      data: formData,
      processData: false,
      contentType: false,
      dataType: 'json',
      success: function(r) {
        if (r.success) {
          formChanged = false;
          $statuses.text('<?=_("Saved.")?>').css('color', 'green');
          setTimeout(function() {
            window.location.href = 'song.php?sid=' + r.sid;
          }, 2000);
        } else {
          $statuses.text(r.error).css('color', 'red');
          restoreBtns();
        }
      },
      error: function(xhr) {
        console.error('Save failed:', xhr.status, xhr.responseText);
        var msg = audioFileChosen()
          ? '<?=addslashes(sprintf(_("Upload failed. The file may exceed the %s limit."), ini_get("upload_max_filesize")))?>'
          : '<?=addslashes(_("Save failed. Please try again or check with the administrator."))?>';
        $statuses.text(msg).css('color', 'red');
        restoreBtns();
      }
    });
  });

});
</script>
<?php
if (!empty($sid)) {
  mysqli_free_result($result);
}
footer();
?>
