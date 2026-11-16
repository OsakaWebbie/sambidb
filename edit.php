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
   any other edit. Refuses rather than corrupt anything bracketed that is not a chord. */
function transpose_preview($fromkey, $target, $texts) {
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

  $bad = [];
  foreach ($lyrics as $t) $bad = array_merge($bad, chord_problems($t));
  if ($bad) {
    $list = implode(', ', array_unique($bad));
    return ['success' => false, 'error' => sprintf(
      _('Nothing was changed. These are in brackets but are not chords, so transposing would corrupt them: %s'), $list)];
  }

  $out = [];
  foreach ($lyrics as $t) $out[] = transpose_lyrics($t, $from, $offset);
  // Anything typed after the key itself ("capo 2", "7") is kept as-is.
  return ['success' => true, 'texts' => $out,
          'songkey' => $target.substr(trim($fromkey), strlen($from))];
}

// Page-local endpoint: only edit.php calls this, so it does not belong in ajax_action.php.
// Access was already checked above. Read-only - it never touches the database.
if (($_POST['action'] ?? '') === 'Transpose') {
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode(transpose_preview($_POST['fromkey'] ?? '', $_POST['targetkey'] ?? '', $_POST['texts'] ?? []));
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
  $sectionJP   = ($_SESSION['lang'] ?? '') === 'ja_JP';
}

// The key the control starts on, or '' to hide it: a saved song, a key we can parse, and chords
// to actually move. JS re-syncs the <select> from the Key field as the user edits it.
$transposeFrom = $isNew ? '' : base_key($rec->SongKey);
if ($transposeFrom !== '') $transposeFrom = key_canonical()[$transposeFrom] ?? $transposeFrom;
if ($transposeFrom !== '') {
  $chorded = false;
  foreach (get_song_sections($rec) as $s)
    if (preg_match('/\[[^rR]/u', $s->lyrics)) { $chorded = true; break; }
  if (!$chorded) $transposeFrom = '';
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
  <div class="sec-row" data-idx="<?=$idx?>">
    <input type="hidden" name="sec[<?=$idx?>][id]" value="<?=$id?>" class="sec-id">
    <input type="hidden" name="sec[<?=$idx?>][delete]" value="0" class="sec-del-flag">
    <input type="hidden" name="sec[<?=$idx?>][split_parent]" value="" class="sec-split-parent">
    <div class="sec-controls">
      <label><?=_('Type')?><select name="sec[<?=$idx?>][type]"><?=section_type_options($types, $jp, $type)?></select></label>
      <label><?=_('Language')?><select name="sec[<?=$idx?>][lang]">
          <option value="en"<?=$lang==='en'?' selected':''?>><?=_('English')?></option>
          <option value="jp"<?=$lang==='jp'?' selected':''?>><?=_('Japanese')?></option>
        </select></label>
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
    <textarea name="sec[<?=$idx?>][lyrics]" class="sec-lyrics"><?=htmlspecialchars($lyrics, ENT_QUOTES, 'UTF-8')?></textarea>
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

/* lyrics help floating dialog */
.ui-dialog { font-family: Arial, Helvetica, "Yu Gothic UI", "Hiragino Sans", "Noto Sans CJK JP", Meiryo, sans-serif; }
.ui-dialog .ui-dialog-content {
  font-size: 0.88em;
}
.ui-dialog .ui-dialog-content p { margin: 6px 0; }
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
  <div style="display: flex; gap: 20px; align-items: start">
    <div class="form-group">
      <label for="songkey"><?=_('Key')?></label>
      <input type="text" name="songkey" id="songkey" maxlength="8"
        value="<?php echo htmlspecialchars($rec->SongKey, ENT_QUOTES, 'UTF-8'); ?>"
        style="width: 5em">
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
    <label for="copyright"><?=_('Copyright')?></label>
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
    <label><?=_('Sections')?>
      <span class="help-icon help-modal" data-dialog="lyrics-help">?</span>
    </label>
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
<div id="lyrics-help" title="<?=_('Chord Formatting Help')?>" style="display:none">
  <p><?=_('Chords go in [square brackets] just before the syllable where the chord is played:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>A[E]mazing [E7/G#]grace, how [A]sweet the [E]sound</code></p>
  <p><?=_('If a kanji character represents multiple syllables and the chord is not played with the first one, you can use spaces to control the location:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>[ E]驚[E7/G#]くば[A]かり[E]の[ C#m]恵み[F#]なり[B B7]き</code></p>
  <p><?=_('To indicate Japanese lyrics written in romaji, start the line with [r]:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>[r]o[E]doro[E7/G#]ku ba[A]kari [E]no me[C#m]gumi [F#]nari[B B7]ki</code></p>
  <p><?=_('To mark a section that the "Main sections only" option leaves out (e.g. a chorus with a repeated last line for the ending), precede it with a line containing only hyphens:')?></p>
  <p style="color:var(--secondary-dark);margin-bottom:1em;"><code>---</code></p>
</div>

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

$(document).ready(function() {

  // --- Auto-grow lyrics textarea (blob mode only) ---
  var lyricsEl = document.getElementById('lyrics');
  if (lyricsEl) {
    autoGrow(lyricsEl);
    $('#lyrics').on('input', function() { autoGrow(this); });
  }

  // --- Section editor (converted / new songs) ---
  if (sectionsMode) {
    var secAutoGrow = function(el) { el.style.height = 'auto'; el.style.height = (el.scrollHeight + 2) + 'px'; };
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

    $('.sec-lyrics').each(function() { secAutoGrow(this); });
    $('#sections-list').on('input', '.sec-lyrics', function() { secAutoGrow(this); });

    $('#add-section').on('click', function() {
      var idx = 'n' + (newCounter++);
      $('#sections-list').append($('#sec-template').html().replace(/__IDX__/g, idx));
      var $ta = $('#sections-list .sec-row').last().find('.sec-lyrics');
      $ta.each(function() { secAutoGrow(this); });
      $ta.focus();
      formChanged = true;
    });

    $('#sections-list').on('click', '.sec-alt-link', function() {
      $(this).prop('hidden', true).siblings('.sec-variant').prop('hidden', false).find('select').focus();
    });

    $('#sections-list').on('click', '.sec-remove', function() {
      var $row = $(this).closest('.sec-row');
      if (parseInt($row.find('.sec-id').val(), 10) > 0) {
        $row.find('.sec-del-flag').val('1');   // existing row: mark for deletion, keep in POST
        $row.slideUp(150);
      } else {
        $row.remove();                          // never-saved row: just drop it
      }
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
      if (parseInt($row.find('.sec-id').val(), 10) > 0) {
        $row.find('.sec-del-flag').val('1');
        $row.slideUp(150);
      } else {
        $row.remove();
      }
      $prevTa.focus();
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
      $new.find('select[name$="[type]"]').focus();   // its type is unset — prompt for one
      formChanged = true;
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
    $('#lyrics-help').dialog('open');
  });

<?php if ($transposeFrom !== ''): ?>
  // --- Transpose the chords in the form (page-local endpoint at the top of this file).
  //     Nothing is written until the form is saved, so this doubles as the preview. ---
  var keyCanonical = <?=json_encode(key_canonical())?>;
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

  $('#transposebtn').on('click', function() {
    var $areas = $('#lyrics').length ? $('#lyrics') : $('.sec-lyrics');
    var target = $('#targetkey').val();
    var $btn = $(this).prop('disabled', true);
    $.ajax({
      url: 'edit.php',
      type: 'POST',
      data: {
        action: 'Transpose',
        fromkey: $('#songkey').val(),
        targetkey: target,
        texts: $areas.map(function() { return this.value; }).get()
      },
      dataType: 'json',
      success: function(r) {
        $btn.prop('disabled', false);
        if (!r.success) { alert(r.error); return; }
        // trigger('input') so the textareas re-grow and the change tracker notices.
        $areas.each(function(i) { this.value = r.texts[i]; }).trigger('input');
        $('#songkey').val(r.songkey).trigger('input');   // also re-syncs the target select
      },
      error: function(xhr) {
        console.error('Transpose failed:', xhr.status, xhr.responseText);
        alert(<?=json_encode(_('Transpose failed. Please try again or check with the administrator.'))?>);
        $btn.prop('disabled', false);
      }
    });
  });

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
