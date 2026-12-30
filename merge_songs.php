<?php
/*****
Merge two songs, laid out like KizunaDB's merge_duplicates.php: A is kept; B's sections, history etc.
are brought into it as chosen, and B is deleted.
  ?sid=X      choose the song to merge X with
  ?a=A&b=B    compare the two and choose what happens to each part of B
  POST action=Merge does it (merge_songs()).
*****/
include("functions.php");
include("accesscontrol.php");
include("transpose.php");

if ($_SESSION['access'] < 1) {
  header("Location: index.php");
  exit;
}

// In: an SQL condition. Out: song rows, each with ->uses, its number of history records.
function merge_song_rows($where) {
  $songs = [];
  $res = sqlquery_checked("SELECT song.*, (SELECT COUNT(*) FROM history WHERE history.SongID=song.SongID) AS uses ".
                          "FROM song WHERE $where ORDER BY OrigTitle, SongID");
  while ($s = mysqli_fetch_object($res)) $songs[] = $s;
  return $songs;
}

// In: lyrics or a title. Out: only its letters and digits, in lower case, without [chords].
function bare_words($text) {
  return mb_strtolower(preg_replace(['/\[[^\]]*\]/u', '/[^\p{L}\p{N}]+/u'], '', $text));
}

function has_chords($lyrics) {
  return (bool)preg_match('/\[[^rRnN]/u', $lyrics);
}

// Songs with a title that equals, or starts with, a title of this one (or the reverse), equal ones first.
function similar_songs($song) {
  $titles = fn($s) => array_filter([bare_words($s->OrigTitle), bare_words($s->AltTitle)], fn($t) => strlen($t) > 4);
  $mine = $titles($song);
  $equal = $close = [];
  foreach (merge_song_rows("SongID<>".(int)$song->SongID) as $s) {
    $theirs = $titles($s);
    if (array_intersect($mine, $theirs)) { $equal[] = $s; continue; }
    foreach ($mine as $x)
      foreach ($theirs as $y)
        if (str_starts_with($x, $y) || str_starts_with($y, $x)) { $close[] = $s; continue 3; }
  }
  return array_merge($equal, $close);
}

function lang_names($langs) {
  $names = ['en' => _('English'), 'jp' => _('Japanese')];
  return implode(', ', array_map(fn($l) => $names[$l] ?? $l, $langs));
}

function uses_text($n) {
  return $n ? sprintf(_('Uses: %d'), $n) : _('Never used');
}

// One song in the list to choose from. The one with more uses starts as A.
function candidate_html($song, $from) {
  $first = '';
  foreach (get_song_sections($song) as $s)
    foreach (preg_grep('/^\s*\[n\]/i', explode("\n", $s->lyrics), PREG_GREP_INVERT) as $line) {
      $first = trim(preg_replace('/\[[^\]]*\]/', '', $line));
      if ($first !== '') break 2;
    }
  $a = $from; $b = $song;
  if ($song->uses > $from->uses || ($song->uses == $from->uses && $song->SongID < $from->SongID)) [$a, $b] = [$song, $from];
  $facts = array_filter([$song->Composer, lang_names(song_languages($song)), uses_text($song->uses)], 'strlen');
  ob_start(); ?>
  <li>
    <a class="ui-button ui-corner-all" href="merge_songs.php?a=<?=$a->SongID?>&amp;b=<?=$b->SongID?>"><?=_('Choose')?></a>
    <div>
      <a class="mg-title" href="song.php?sid=<?=$song->SongID?>" target="_blank"><?=d2h(title_combo($song->OrigTitle, $song->AltTitle))?></a>
      <span class="mg-dim">(ID <?=$song->SongID?>)</span>
      <div class="mg-dim"><?=d2h(implode(' · ', $facts))?></div>
      <?php if ($first !== '') { ?><div><?=d2h($first)?></div><?php } ?>
    </div>
  </li>
<?php
  return ob_get_clean();
}

// B's translated title, or its original title if B is the song in the other language.
function alt_title_b($a, $b) {
  if ($b->AltTitle === '' && contains_cjk($b->OrigTitle) !== contains_cjk($a->OrigTitle)) return $b->OrigTitle;
  return $b->AltTitle;
}

// Merges B into A as chosen in the form ($post), and deletes B. Out: '' or, if nothing was done, the reason.
function merge_songs($a, $b, $secsA, $secsB, $post) {
  global $db;
  $A = (int)$a->SongID;
  $B = (int)$b->SongID;
  $changed = _('One of the songs has been changed since this page was opened. Please reload the page.');
  $do = (array)($post['do'] ?? []);
  $byIdA = array_column($secsA, null, 'id');
  if (count($do) !== count($secsB) || array_diff(array_column($secsB, 'id'), array_keys($do))) return $changed;

  // SECTIONS: what each of B's becomes. The page's script has the same rules, in choices() and refresh().
  $highest = $sets = $taken = [];   // A's highest alternate number per language; B's alternate sets; types in use
  foreach ($secsA as $s) {
    $highest[$s->language] = max($highest[$s->language] ?? 0, $s->variant);
    $taken["$s->type $s->language $s->variant"] = true;
  }
  foreach ($secsB as $s) if ($do[$s->id] === 'alt') $sets[$s->language][$s->variant] = true;
  $becomes = [];   // B's SectionID => the SectionID that takes its place, 0 for none
  $moves = [];     // B's SectionID => [type, alternate number]
  $texts = [];     // A's SectionID => its new lyrics
  foreach ($secsB as $s) {
    switch ($do[$s->id]) {
      case 'add':
      case 'alt':
        $type = intval($post['type'][$s->id] ?? 0);
        $variant = 0;
        if ($do[$s->id] === 'alt') {
          ksort($sets[$s->language]);
          $variant = ($highest[$s->language] ?? 0) + 1 + array_search($s->variant, array_keys($sets[$s->language]));
        }
        if (isset($taken["$type $s->language $variant"]))
          return _('Another section already has this type. Choose a different type for B, or add it as an alternate.');
        $taken["$type $s->language $variant"] = true;
        $moves[$s->id] = [$type, $variant];
        $becomes[$s->id] = $s->id;
        break;
      case 'same':
      case 'text':
        $to = intval($post['to'][$s->id] ?? 0);
        if (!isset($byIdA[$to]) || $byIdA[$to]->language !== $s->language) return $changed;
        if ($do[$s->id] === 'text') {
          if (isset($texts[$to])) return _('Two of B\'s sections cannot both replace the text of the same section in A.');
          $texts[$to] = $s->lyrics;
        }
        $becomes[$s->id] = $to;
        break;
      case 'none':
        $becomes[$s->id] = 0;
        break;
      default:
        return $changed;
    }
  }
  // In: a list of B's SectionIDs. Out: the same with what they become; two that both became the same one are listed once.
  // Cues ("c123") stay, and don't count as coming between two sections.
  $convert = function($list) use ($becomes) {
    $out = [];
    $before = $last = 0;
    foreach (array_filter(explode(',', $list), 'strlen') as $id) {
      if ($id[0] === 'c') { $out[] = $id; continue; }
      $id = (int)$id;
      $new = $becomes[$id] ?? 0;
      if ($new && !($before && $before !== $id && $last === $new)) $out[] = $last = $new;
      $before = $id;
    }
    return implode(',', $out);
  };

  // SONG DETAILS
  $cols = [];
  foreach (['OrigTitle', 'OrigLang', 'AltTitle', 'Composer', 'Copyright', 'SongKey', 'Tempo', 'Instruction'] as $col) {
    if (($post['f'][$col] ?? 'a') !== 'b') continue;
    $cols[$col] = $col === 'AltTitle' ? alt_title_b($a, $b) : $b->$col;
    if ($col === 'SongKey') $cols['Capo'] = $b->Capo;
  }
  if (isset($post['remarks'])) {
    $cols['Remarks'] = jtrim(str_replace(["\r\n", "\r"], "\n", $post['remarks']));
    if (mb_strlen($cols['Remarks']) > 2000) return _('Remarks is too long (maximum 2000 characters). Please shorten it.');
  }
  if ($b->NeedsWork && ($moves || $texts)) $cols['NeedsWork'] = 1;

  // AUDIO: B's file comes over if A has none in that language, or if B's was chosen.
  $dir = CLIENT_PATH.'/audio';
  $langs = audio_languages($a->Audio);
  $renames = [];
  foreach (audio_languages($b->Audio) as $lang) {
    if (in_array($lang, $langs, true) && ($post['audio'][$lang] ?? 'a') !== 'b') continue;
    if (!is_file("$dir/s$B-$lang.mp3")) continue;
    if (is_file("$dir/s$A-$lang.mp3")) $renames["$dir/s$A-$lang.mp3"] = "$dir/s$A-$lang.mp3.replaced";
    $renames["$dir/s$B-$lang.mp3"] = "$dir/s$A-$lang.mp3";
    $langs[] = $lang;
  }
  $cols['Audio'] = implode(',', array_intersect(['en', 'jp'], $langs));

  $q = fn($sql, ...$values) => mysqli_execute_query($db, $sql, $values);
  $renamed = [];
  mysqli_begin_transaction($db);
  try {
    $order = (int)mysqli_fetch_row($q("SELECT MAX(SortOrder) FROM section WHERE SongID=?", $A))[0];
    foreach ($texts as $id => $lyrics) $q("UPDATE section SET Lyrics=? WHERE SectionID=? AND SongID=?", $lyrics, $id, $A);
    foreach ($moves as $id => [$type, $variant])
      $q("UPDATE section SET SongID=?, SectionTypeID=?, Variant=?, SortOrder=? WHERE SectionID=? AND SongID=?",
         $A, $type, $variant, ++$order, $id, $B);
    $q("DELETE FROM section WHERE SongID=?", $B);

    // Arrangements: B's default counts only if A has none.
    $patsA = get_song_patterns($a);
    $existing = array_map(fn($p) => implode(',', $p->sections), $patsA);
    $hasDefault = (bool)array_filter($patsA, fn($p) => $p->is_default);
    $res = $q("SELECT PatternID, Label, IsDefault, Sections FROM pattern WHERE SongID=?", $B);
    foreach (mysqli_fetch_all($res, MYSQLI_ASSOC) as $p) {
      $list = $convert($p['Sections']);
      if (empty($post['pat'][$p['PatternID']]) || $list === '' || in_array($list, $existing, true)) continue;
      $label = mb_substr(jtrim($post['patlabel'][$p['PatternID']] ?? ''), 0, 60);
      $q("UPDATE pattern SET SongID=?, Label=?, IsDefault=?, Sections=? WHERE PatternID=?",
         $A, $label !== '' ? $label : $p['Label'], $hasDefault ? 0 : $p['IsDefault'], $list, $p['PatternID']);
    }
    $q("DELETE FROM pattern WHERE SongID=?", $B);

    // Usage sessions with both songs: consecutive entries of A and B become one, if both have section detail or
    // neither does. These sessions are written again in full, which also closes gaps in UseOrder.
    $res = $q("SELECT DISTINCT hb.EventID, hb.UseDate FROM history hb JOIN history ha ON ha.EventID=hb.EventID ".
              "AND ha.UseDate=hb.UseDate AND ha.SongID=? WHERE hb.SongID=?", $A, $B);
    foreach (mysqli_fetch_all($res) as [$eventid, $usedate]) {
      $entries = [];
      $last = null;
      $res = $q("SELECT SongID, Sections, Languages FROM history WHERE EventID=? AND UseDate=? ORDER BY UseOrder", $eventid, $usedate);
      while ($h = mysqli_fetch_object($res)) {
        $song = (int)$h->SongID;
        $whole = !preg_match('/(^|,)\d/', $h->Sections);   // no SectionIDs, though there can be cues
        $list = $song === $B ? $convert($h->Sections) : $h->Sections;
        if ($last && $song + $last->song === $A + $B && $song !== $last->song && $whole === $last->whole) {
          $joined = implode(',', array_filter([$last->list, $list], 'strlen'));
          if (strlen($joined) <= 1000) {
            $last->list = $joined;
            $last->langs = implode(',', array_intersect(['en', 'jp'], explode(',', "$last->langs,$h->Languages")));
            $last->song = $song;   // which of the two came last
            continue;
          }
        }
        $entries[] = $last = (object)['song' => $song, 'whole' => $whole, 'list' => $list, 'langs' => $h->Languages];
      }
      $q("DELETE FROM history WHERE EventID=? AND UseDate=?", $eventid, $usedate);
      foreach ($entries as $i => $e)
        $q("INSERT INTO history (SongID,EventID,UseDate,UseOrder,Sections,Languages) VALUES (?,?,?,?,?,?)",
           $e->song === $B ? $A : $e->song, $eventid, $usedate, $i + 1, $e->list, $e->langs);
    }
    // The sessions with only B
    $res = $q("SELECT EventID, UseDate, UseOrder, Sections FROM history WHERE SongID=?", $B);
    foreach (mysqli_fetch_all($res) as [$eventid, $usedate, $useorder, $list])
      $q("UPDATE history SET SongID=?, Sections=? WHERE EventID=? AND UseDate=? AND UseOrder=?",
         $A, $convert($list), $eventid, $usedate, $useorder);

    $q("INSERT IGNORE INTO songtag (SongID,TagID) SELECT ?, TagID FROM songtag WHERE SongID=?", $A, $B);
    $q("DELETE FROM songtag WHERE SongID=?", $B);

    $in_basket = fn($ids) => array_values(array_unique(array_map(fn($id) => (int)$id === $B ? $A : (int)$id, $ids)));
    $res = $q("SELECT UserID, Basket FROM user WHERE FIND_IN_SET(?, Basket)", $B);
    foreach (mysqli_fetch_all($res) as [$userid, $basket])
      $q("UPDATE user SET Basket=? WHERE UserID=?", implode(',', $in_basket(explode(',', $basket))), $userid);

    $q("UPDATE song SET ".implode('=?, ', array_keys($cols))."=? WHERE SongID=?", ...array_values($cols), ...[$A]);
    $q("DELETE FROM song WHERE SongID=?", $B);

    // Files last, so that a database error never leaves them renamed; undone below if one of them fails.
    foreach ($renames as $old => $new) {
      if (!@rename($old, $new)) throw new RuntimeException("Could not rename $old to $new");
      $renamed[$old] = $new;
    }
    mysqli_commit($db);
  } catch (Throwable $e) {
    mysqli_rollback($db);
    foreach (array_reverse($renamed) as $old => $new) @rename($new, $old);
    fail("Merging song $B into $A failed: ".$e->getMessage(), $e->getTraceAsString());
    exit;
  }

  $_SESSION['basket'] = $in_basket($_SESSION['basket'] ?? []);
  foreach (array_merge(glob("$dir/s$A-*.mp3.replaced"), glob("$dir/s$B-*.mp3"), glob("$dir/s$B.mp3")) as $file)
    if (!@unlink($file)) error_log("SambiDB: could not delete $file after merging song $B into $A");
  return '';
}

// The search box on the choosing page. Out: the list items.
if (($_POST['action'] ?? '') === 'Find') {
  $from = merge_song_rows("SongID=".intval($_POST['sid'] ?? 0))[0] ?? null;
  $find = jtrim($_POST['find'] ?? '');
  if (!$from || $find === '') exit;
  if (ctype_digit($find)) $where = "SongID=".(int)$find;
  else {
    $like = "LIKE '%".preg_replace('/[\W]+/u', '%', $find)."%'";
    $where = "(OrigTitle $like OR AltTitle $like)";
  }
  $found = merge_song_rows("$where AND SongID<>$from->SongID");
  echo $found ? implode('', array_map(fn($s) => candidate_html($s, $from), array_slice($found, 0, 30)))
              : '<li>'._('No songs found for this search.').'</li>';
  exit;
}

$mode = 'error';
$message = '';
if (!empty($_REQUEST['a']) && !empty($_REQUEST['b'])) {
  $a = merge_song_rows("SongID=".intval($_REQUEST['a']))[0] ?? null;
  $b = merge_song_rows("SongID=".intval($_REQUEST['b']))[0] ?? null;
  if (!$a || !$b || $a->SongID == $b->SongID) $message = _('Two different songs are needed.');
  else $mode = 'compare';
} else {
  $from = merge_song_rows("SongID=".intval($_GET['sid'] ?? 0))[0] ?? null;
  if ($from) $mode = 'choose';
  else $message = sprintf(_('Song not found (ID: %s).'), intval($_GET['sid'] ?? 0));
}

if ($mode === 'compare') {
  $secsA = get_song_sections($a);
  $secsB = get_song_sections($b);
  // Chords in two keys can't be merged: afterwards, the Transpose tool could only move them all together.
  // (Relative keys such as C and Am have the same number in $keyarray, and the same chords.)
  $keyA = base_key($a->SongKey);
  $keyB = base_key($b->SongKey);
  $chorded = fn($secs) => (bool)array_filter($secs, fn($s) => has_chords($s->lyrics));
  if ($keyA !== '' && $keyB !== '' && $keyarray[$keyA] !== $keyarray[$keyB] && $chorded($secsA) && $chorded($secsB)) {
    $mode = 'keys';
    $message = sprintf(_('These songs cannot be merged yet, because their chords are in different keys. Song A is in the key of %1$s, and song B is in the key of %2$s.'), $keyA, $keyB);
  }
}

if (($_POST['action'] ?? '') === 'Merge') {
  header('Content-Type: application/json; charset=utf-8');
  if ($mode === 'compare') $message = merge_songs($a, $b, $secsA, $secsB, $_POST);
  echo json_encode($message === '' ? ['success' => true] : ['success' => false, 'error' => $message]);
  exit;
}

pageheader(_('Merge Two Songs'), 1);
?>
<style>
.mg-dim { color: #666; font-size: 0.9em; }
.mg-title { font-weight: bold; }
.mg-intro { margin: 10px 0; max-width: 60em; }

/* choosing */
.mg-list { list-style: none; margin: 10px 0 20px; padding: 0; max-width: 50em; }
.mg-list li { display: flex; gap: 12px; align-items: flex-start; padding: 8px 0; border-bottom: 1px solid #ccc; }
.mg-list li > .ui-button { flex: none; }

/* comparing. Fixed colors, the same as KizunaDB's, because they mean something: green = A, kept; red = B, deleted. */
.mg-pair { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.mg-a, .mg-b { padding: 8px 10px; border: 1px solid; border-radius: 6px; min-width: 0; overflow-wrap: anywhere; }
.mg-a { border-color: #7a9; background: #f4faf6; }
.mg-b { border-color: #c99; background: #fdf6f4; }
.mg-badge { display: inline-block; font-size: 0.8em; font-weight: bold; padding: 1px 6px; border-radius: 3px; color: #fff; }
.mg-badge-a { background: #4a8; }
.mg-badge-b { background: #c66; }
#mg-swap { margin: 10px 0; }
#mg-keys { border: 2px solid #b00; border-radius: 6px; padding: 10px 14px; margin: 10px 0; max-width: 50em; }
#mg-keys p { margin: 0 0 8px; }

.mg-field { display: grid; grid-template-columns: 9em 1fr 1fr; gap: 4px 12px; align-items: start; padding: 6px 0; border-bottom: 1px solid #ccc; }
.mg-label { font-weight: bold; }
.mg-opt { display: flex; gap: 6px; align-items: baseline; cursor: pointer; min-width: 0; overflow-wrap: anywhere; }
.mg-opt input { flex: none; }
.mg-opt input:checked + span { font-weight: bold; }
.mg-opt-a input:checked + span { color: #276; }
.mg-opt-b input:checked + span { color: #a33; }
.mg-opt .mg-blank { color: #999; font-style: italic; font-weight: normal; }
.mg-remarks { grid-column: 2 / span 2; }
.mg-remarks textarea { width: 100%; box-sizing: border-box; }

.mg-sec { padding: 10px 0 14px; border-bottom: 1px solid #ccc; }
.mg-choice { display: flex; flex-wrap: wrap; gap: 6px 10px; align-items: center; margin-bottom: 6px; }
.mg-sec-label { font-weight: bold; font-size: 0.9em; }
.mg-sec-text { white-space: pre-wrap; font-size: 0.95em; margin-top: 3px; }
.mg-chord { color: #E00000; font-size: 0.85em; }
.mg-unused .mg-sec-text { opacity: 0.4; }
.mg-error { color: #b00; font-weight: bold; }

.mg-pat { display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline; padding: 5px 0; }
.mg-pat input[type=text] { width: 14em; max-width: 100%; box-sizing: border-box; }
.mg-pat.mg-off input[type=text] { visibility: hidden; width: 0; padding: 0; border: 0; }
.mg-audio { margin: 10px 0 16px; }
.mg-audio p { margin: 0 0 6px; }
.mg-audio .mg-b:only-child { grid-column: 2; }   /* B always on the right */
.mg-audio audio { width: 100%; max-width: 350px; display: block; margin-top: 4px; }
#mg-notes li { margin: 4px 0 4px 1.2em; list-style: disc; }

@media (max-width: 900px) {
  .mg-field { grid-template-columns: 1fr 1fr; }
  .mg-label, .mg-remarks { grid-column: 1 / span 2; }
  .mg-pair { gap: 6px; }
}
@media (max-width: 600px) {
  .mg-sec .mg-pair { grid-template-columns: 1fr; }
}
</style>

<h1><?=_('Merge Two Songs')?></h1>
<?php

if ($mode === 'error') { ?>
<p class="mg-intro"><?=d2h($message)?></p>
<?php

} elseif ($mode === 'choose') {
  $similar = similar_songs($from); ?>
<p class="mg-intro"><?=sprintf(_('Which song should be merged with "%s"?'), d2h(title_combo($from->OrigTitle, $from->AltTitle)))?>
  <?=_('You can decide on the next page which of the two to keep.')?></p>
<?php if ($similar) { ?>
<h3><?=_('Songs with similar titles')?></h3>
<ul class="mg-list"><?php foreach ($similar as $s) echo candidate_html($s, $from); ?></ul>
<?php } ?>
<h3><?=_('Find another song')?></h3>
<form id="mg-find">
  <input type="hidden" name="action" value="Find">
  <input type="hidden" name="sid" value="<?=$from->SongID?>">
  <input type="text" name="find" placeholder="<?=_('Part of the title, or ID')?>" style="width:16em; max-width:100%">
  <button type="submit" class="ui-button ui-corner-all"><?=_('Search')?></button>
</form>
<ul class="mg-list" id="mg-found"></ul>
<?php

} else {   // 'compare', or 'keys' when the keys have to be made the same first
  $badge = ['a' => '<span class="mg-badge mg-badge-a">A</span>', 'b' => '<span class="mg-badge mg-badge-b">B</span>']; ?>
<p class="mg-intro"><?=_('Song A will be kept. Whatever you choose from song B will be brought into it, along with B\'s usage history, and then B will be deleted.')?></p>

<div class="mg-pair">
<?php foreach (['a' => [_('KEEP'), $a], 'b' => [_('DELETE'), $b]] as $side => [$tag, $s]) { ?>
  <div class="mg-<?=$side?>">
    <span class="mg-badge mg-badge-<?=$side?>"><?=strtoupper($side)?>: <?=$tag?></span> <span class="mg-dim">ID <?=$s->SongID?></span><br>
    <a class="mg-title" href="song.php?sid=<?=$s->SongID?>" target="_blank"><?=d2h(title_combo($s->OrigTitle, $s->AltTitle))?></a>
    <div class="mg-dim"><?=uses_text($s->uses)?></div>
  </div>
<?php } ?>
</div>
<a id="mg-swap" class="ui-button ui-corner-all" href="merge_songs.php?a=<?=$b->SongID?>&amp;b=<?=$a->SongID?>">⇄ <?=_('Swap A and B')?></a>
<?php
}

if ($mode === 'keys') { ?>
<div id="mg-keys">
  <p class="mg-error"><?=$message?></p>
  <p><?=_('Open one of them, use "Transpose whole song to different key" to match the other, and save. Then reload this page.')?></p>
  <a class="ui-button ui-corner-all" href="edit.php?sid=<?=$a->SongID?>" target="_blank"><?=_('Edit song A')?></a>
  <a class="ui-button ui-corner-all" href="edit.php?sid=<?=$b->SongID?>" target="_blank"><?=_('Edit song B')?></a>
</div>
<?php

} elseif ($mode === 'compare') {
  $jp = ($_SESSION['lang'] ?? '') === 'ja_JP';
  $h = fn($text) => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
  $patsA = get_song_patterns($a);
  $patsB = get_song_patterns($b);
  $langsA = song_languages($a);
  $langsB = song_languages($b);

  $types = [];
  $res = sqlquery_checked("SELECT SectionTypeID, Abbreviation, LabelEN, LabelJP FROM sectiontype ORDER BY ListOrder");
  while ($t = mysqli_fetch_object($res)) $types[] = $t;

  $sec_label = function($s) use ($jp) {
    $label = $jp ? ($s->label_jp ?: $s->label_en) : ($s->label_en ?: $s->label_jp);
    return $label.($s->language !== '' ? ' ('.section_lang_tag($s).')' : '');
  };
  // What the page's script needs to know about a section.
  $sec_data = fn($s) => 'data-id="'.$s->id.'" data-type="'.$s->type.'" data-lang="'.$h($s->language).'" data-variant="'.$s->variant.'"'.
    ' data-abbr="'.$h($s->abbr).'" data-words="'.md5(bare_words($s->lyrics)).'" data-raw="'.md5(rtrim($s->lyrics)).'"'.
    ' data-chords="'.(has_chords($s->lyrics) ? 1 : 0).'"';
  $sec_html = fn($s, $side) => '<div class="mg-sec-label">'.$badge[$side].' '.$h($sec_label($s)).' <span class="mg-becomes"></span></div>'.
    '<div class="mg-sec-text">'.preg_replace('/\[[^\[\]]*\]/u', '<span class="mg-chord">$0</span>', $h($s->lyrics)).'</div>';
?>
<form id="mg-form">
<input type="hidden" name="a" value="<?=$a->SongID?>">
<input type="hidden" name="b" value="<?=$b->SongID?>">

<section>
  <h2 class="section-title"><?=_('Song Details')?></h2>
<?php
  $key_text = fn($s) => implode(', ', array_filter([$s->SongKey, $s->Capo ? sprintf(_('Capo %d'), $s->Capo) : ''], 'strlen'));
  $fields = [
    'OrigTitle'   => [_('Original Title'), $a->OrigTitle, $b->OrigTitle],
    'OrigLang'    => [_('Original Language'), lang_names([$a->OrigLang]), lang_names([$b->OrigLang])],
    'AltTitle'    => [_('Translated Title'), $a->AltTitle, alt_title_b($a, $b)],
    'Composer'    => [_('Composer'), $a->Composer, $b->Composer],
    'Copyright'   => [_('Copyright'), $a->Copyright, $b->Copyright],
    'SongKey'     => [_('Key'), $key_text($a), $key_text($b)],   // the capo goes with the key
    'Tempo'       => [_('Tempo'), $a->Tempo === '' ? '' : _($a->Tempo), $b->Tempo === '' ? '' : _($b->Tempo)],
    'Instruction' => [_('Instructions'), $a->Instruction, $b->Instruction],
  ];
  $blank = '<span class="mg-blank">'._('(blank)').'</span>';
  $shown = 0;
  foreach ($fields as $name => [$label, $textA, $textB]) {
    if (trim($textA) === trim($textB)) continue;
    $shown++; ?>
  <div class="mg-field">
    <div class="mg-label"><?=$label?></div>
<?php foreach (['a' => $textA, 'b' => $textB] as $side => $text) { ?>
    <label class="mg-opt mg-opt-<?=$side?>"><?=$badge[$side]?><input type="radio" name="f[<?=$name?>]" value="<?=$side?>"<?=$side === (trim($textA) !== '' ? 'a' : 'b') ? ' checked' : ''?>><span><?=trim($text) === '' ? $blank : d2h($text)?></span></label>
<?php } ?>
  </div>
<?php
  }
  if (trim($a->Remarks) !== trim($b->Remarks)) {
    $shown++; ?>
  <div class="mg-field">
    <div class="mg-label"><?=_('Remarks')?></div>
    <div class="mg-remarks">
      <p class="mg-dim"><?=_('Edit freely to combine the remarks of both songs as you wish.')?></p>
      <textarea name="remarks" rows="6"><?=$h(trim($a->Remarks."\n\n".$b->Remarks))?></textarea>
    </div>
  </div>
<?php
  }
  if (!$shown) echo '  <p>'._('The details of the two songs are identical; there is nothing to choose here.')."</p>\n"; ?>
</section>

<section>
  <h2 class="section-title"><?=_('Sections')?></h2>
  <p class="mg-intro"><?=$secsB ? _('All of A\'s sections will be kept. Choose what to do with each section of B.') : _('B has no sections.')?></p>
<?php
  foreach ($secsB as $s) {
    // Starting choice: the same words = the same section; else new if A has no such type; else an alternate.
    $sameLang = array_values(array_filter($secsA, fn($k) => $k->language === $s->language));
    $sameType = array_values(array_filter($sameLang, fn($k) => $k->type === $s->type && $k->variant === 0));
    $match = array_values(array_filter($sameLang, fn($k) => bare_words($k->lyrics) === bare_words($s->lyrics)));
    usort($match, fn($x, $y) => ($y->type === $s->type) <=> ($x->type === $s->type));
    if ($match) $do = has_chords($s->lyrics) && !has_chords($match[0]->lyrics) ? 'text' : 'same';
    else $do = $s->variant || $sameType ? 'alt' : 'add';
    $to = ($match ?: $sameType)[0]->id ?? 0; ?>
  <div class="mg-sec" <?=$sec_data($s)?>>
    <div class="mg-choice">
      <select name="do[<?=$s->id?>]" class="mg-do">
<?php foreach (['add' => _('Keep both: add B as a new section'), 'alt' => _('Keep both: add B as an alternate'),
                'same' => _('Same section: keep A\'s text'), 'text' => _('Same section: use B\'s text'),
                'none' => _('Delete B\'s section')] as $value => $label) {
        if (!$sameLang && ($value === 'same' || $value === 'text')) continue;
        if (!$sameType && $value === 'add') $label = _('Add B as a new section');
        if (!$sameType && $value === 'alt') $label = _('Add B as an alternate'); ?>
        <option value="<?=$value?>"<?=$value === $do ? ' selected' : ''?>><?=$label?></option>
<?php } ?>
      </select>
      <label class="mg-type"><?=_('Type for B')?> <select name="type[<?=$s->id?>]">
<?php foreach ($types as $t) { ?>
        <option value="<?=$t->SectionTypeID?>" data-abbr="<?=$h($t->Abbreviation)?>"<?=(int)$t->SectionTypeID === $s->type ? ' selected' : ''?>><?=$h($jp ? ($t->LabelJP ?: $t->LabelEN) : ($t->LabelEN ?: $t->LabelJP))?></option>
<?php } ?>
      </select></label>
<?php if ($sameLang) { ?>
      <label class="mg-to"><?=_('Same as A\'s')?> <select name="to[<?=$s->id?>]">
<?php foreach ($sameLang as $k) { ?>
        <option value="<?=$k->id?>"<?=$k->id === $to ? ' selected' : ''?>><?=$h($sec_label($k))?></option>
<?php } ?>
      </select></label>
<?php } ?>
      <span class="mg-note mg-dim"></span>
      <span class="mg-error"></span>
    </div>
    <div class="mg-pair"><div class="mg-a"></div><div class="mg-b"><?=$sec_html($s, 'b')?></div></div>
  </div>
<?php } ?>
  <template id="mg-secs-a"><?php foreach ($secsA as $s) echo '<div '.$sec_data($s).'>'.$sec_html($s, 'a').'</div>'; ?></template>
</section>

<?php if ($patsB) {
  // As in the migration, arrangements say which language they are when the songs differ in language.
  $prefix = $langsB !== $langsA && count($langsB) === 1 ? strtoupper($langsB[0]).' ' : ''; ?>
<section>
  <h2 class="section-title"><?=_('Arrangements')?></h2>
  <p class="mg-intro"><?=_('All of A\'s arrangements will be kept. The following are B\'s, as they will be with the choices above. Uncheck any that are not needed.')?></p>
<?php foreach ($patsB as $p) {
    $label = str_starts_with($p->label, $prefix) ? $p->label : $prefix.$p->label; ?>
  <div class="mg-pat" data-sections="<?=implode(',', $p->sections)?>">
    <input type="checkbox" name="pat[<?=$p->id?>]" value="1" checked>
    <input type="text" name="patlabel[<?=$p->id?>]" value="<?=$h(mb_substr($label, 0, 60))?>" maxlength="60">
    <span class="mg-codes"></span>
    <span class="mg-pat-note mg-dim"></span>
  </div>
<?php } ?>
</section>
<?php }

  $audioA = audio_languages($a->Audio);
  $audioB = audio_languages($b->Audio);
  if ($audioA || $audioB) { ?>
<section>
  <h2 class="section-title"><?=_('Audio')?></h2>
<?php foreach (array_unique(array_merge($audioA, $audioB)) as $lang) {
    $sides = array_filter(['a' => $a, 'b' => $b], fn($side) => in_array($lang, $side === 'a' ? $audioA : $audioB, true), ARRAY_FILTER_USE_KEY); ?>
  <div class="mg-audio">
    <p><strong><?=lang_names([$lang])?>:</strong> <?=count($sides) === 2 ? _('Both songs have an audio file. Choose which one to keep.')
      : (isset($sides['a']) ? _('Only A has an audio file. It will be kept.') : _('Only B has an audio file. It will be moved to A.'))?></p>
    <div class="mg-pair">
<?php foreach ($sides as $side => $s) { ?>
      <div class="mg-<?=$side?>">
        <label class="mg-opt mg-opt-<?=$side?>"><?=$badge[$side]?><?php if (count($sides) === 2) { ?><input type="radio" name="audio[<?=$lang?>]" value="<?=$side?>"<?=$side === 'a' ? ' checked' : ''?>><?php } ?><span><?=d2h($s->OrigTitle)?></span></label>
        <audio controls controlslist="nodownload" preload="none" src="sendaudio.php?sid=<?=$s->SongID?>&amp;lang=<?=$lang?>"></audio>
      </div>
<?php } ?>
    </div>
  </div>
<?php } ?>
</section>
<?php }

  // Usage sessions with both songs. Entries with no other song between them become one if both have section detail, or
  // neither does. (UseOrder can have gaps, so consecutive entries are not always one number apart.)
  $res = sqlquery_checked("SELECT e.Event, ha.UseDate, (ha.Sections REGEXP '(^|,)[0-9]')=(hb.Sections REGEXP '(^|,)[0-9]') ".
    "AND NOT EXISTS (SELECT 1 FROM history x ".
    "WHERE x.EventID=ha.EventID AND x.UseDate=ha.UseDate AND x.UseOrder>LEAST(ha.UseOrder,hb.UseOrder) ".
    "AND x.UseOrder<GREATEST(ha.UseOrder,hb.UseOrder)) AS joins ".
    "FROM history ha JOIN history hb ON hb.EventID=ha.EventID AND hb.UseDate=ha.UseDate JOIN event e ON e.EventID=ha.EventID ".
    "WHERE ha.SongID=$a->SongID AND hb.SongID=$b->SongID ORDER BY ha.UseDate DESC, e.Event");
  $shared = [];   // "date event" => whether any of its entries join
  while ($r = mysqli_fetch_object($res)) $shared["$r->UseDate $r->Event"] = ($shared["$r->UseDate $r->Event"] ?? 0) || $r->joins;
  $joins = array_keys(array_filter($shared));
  $stays = array_keys(array_filter($shared, fn($j) => !$j)); ?>
<section id="mg-notes">
  <h2 class="section-title"><?=_('Notes')?></h2>
  <ul>
    <li><?=sprintf(_('%d usage records will be moved from B to A.'), $b->uses)?></li>
<?php if ($joins) { ?>
    <li><?=_('In the following usage sessions, A and B were recorded one after the other, so they will become one entry:')?> <?=d2h(implode(', ', $joins))?></li>
<?php }
  if ($stays) { ?>
    <li><?=_('In the following usage sessions, A and B were recorded separately, so A will be listed twice:')?> <?=d2h(implode(', ', $stays))?></li>
<?php } ?>
    <li><?=_('A will have the tags of both songs.')?></li>
  </ul>
</section>
<?php
  $confirm = sprintf(_('Song B, "%1$s" (ID %2$d), will be deleted, and your choices will be applied to song A, "%3$s" (ID %4$d). Are you sure?'),
                     title_combo($b->OrigTitle, $b->AltTitle), $b->SongID, title_combo($a->OrigTitle, $a->AltTitle), $a->SongID); ?>
<p style="text-align:center"><button type="submit" class="ui-button ui-corner-all" data-confirm="<?=$h($confirm)?>"><?=_('Merge: keep A, delete B')?></button></p>
</form>
<?php
}

load_scripts(['jquery', 'jqueryui']);
?>
<script>
$(function() {
  $('#mg-find').submit(function(e) {
    e.preventDefault();
    $.post('merge_songs.php', $(this).serialize(), function(html) { $('#mg-found').html(html); });
  });
<?php if ($mode === 'compare') { ?>

  var $secsA = $($('#mg-secs-a').html());
  var patsA = <?=json_encode(array_map(fn($p) => ['label' => $p->label, 'sections' => implode(',', $p->sections)], $patsA), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>;
  var markLang = <?=count(array_unique(array_merge($langsA, $langsB))) > 1 ? 'true' : 'false'?>;
  var words = <?=json_encode([
    'none'      => _('A has no section of this type.'),
    'identical' => _('Identical'),
    'b_chords'  => _('Same words, but only B has chords'),
    'a_chords'  => _('Same words, but only A has chords'),
    'spacing'   => _('Same words, but the chords or spacing differ'),
    'different' => _('Different words'),
    'taken'     => _('Another section already has this type. Choose a different type for B, or add it as an alternate.'),
    'twotexts'  => _('Two of B\'s sections cannot both replace the text of the same section in A.'),
    'same_pat'  => _('Same as A\'s arrangement "%s"'),
    'empty_pat' => _('Nothing left in this arrangement'),
    'alt'       => _('%1$s alt %2$d'),
  ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>;

  // In: a type's abbreviation, language and alternate number. Out: the code used in arrangements, e.g. v1(J).
  function secCode(abbr, lang, variant) {
    return abbr + ((markLang || variant) && lang ? '(' + lang.charAt(0).toUpperCase() + (variant || '') + ')' : '');
  }

  // Out: A's regular (not alternate) section of a type and language, if any.
  function sectionInA(type, lang) {
    return $secsA.filter('[data-type="' + type + '"][data-lang="' + lang + '"][data-variant="0"]');
  }

  // Out: for each section of B, what is chosen for it and the alternate number it would get.
  // B's alternates follow A's highest number in that language, one number per set.
  function choices() {
    var list = $('.mg-sec').map(function() {
      var $s = $(this), $type = $s.find('.mg-type option:selected');
      return { $row: $s, id: $s.data('id'), lang: $s.data('lang'), set: $s.data('variant'), what: $s.find('.mg-do').val(),
               type: $type.val(), abbr: $type.data('abbr'), label: $type.text(), to: $s.find('.mg-to select').val(), variant: 0 };
    }).get();
    var sets = {};
    list.forEach(function(c) {
      if (c.what === 'alt') (sets[c.lang] = sets[c.lang] || {})[c.set] = true;
    });
    list.forEach(function(c) {
      if (c.what !== 'alt') return;
      var highest = 0;
      $secsA.filter(function() { return $(this).data('lang') === c.lang; }).each(function() {
        highest = Math.max(highest, $(this).data('variant'));
      });
      var order = Object.keys(sets[c.lang]).map(Number).sort(function(x, y) { return x - y; });
      c.variant = highest + 1 + order.indexOf(c.set);
    });
    return list;
  }

  // Out: how the texts of a section of B and one of A compare.
  function comparison($b, $a) {
    if ($b.data('raw') === $a.data('raw')) return words.identical;
    if ($b.data('words') !== $a.data('words')) return words.different;
    if ($b.data('chords') === $a.data('chords')) return words.spacing;
    return $b.data('chords') ? words.b_chords : words.a_chords;
  }

  // Shows the results of all the choices.
  function refresh() {
    var list = choices(), taken = {}, texts = {}, becomes = {};
    $secsA.each(function() {
      taken[[$(this).data('type'), $(this).data('lang'), $(this).data('variant')]] = 1;
    });
    list.forEach(function(c) {
      if (c.what === 'add' || c.what === 'alt') {
        c.slot = [c.type, c.lang, c.variant];
        taken[c.slot] = (taken[c.slot] || 0) + 1;
        becomes[c.id] = { id: 'new' + c.id, code: secCode(c.abbr, c.lang, c.variant) };
      } else if (c.what !== 'none') {
        if (c.what === 'text') texts[c.to] = (texts[c.to] || 0) + 1;
        var $to = $secsA.filter('[data-id="' + c.to + '"]');
        becomes[c.id] = { id: c.to, code: secCode($to.data('abbr'), $to.data('lang'), $to.data('variant')) };
      }
    });

    list.forEach(function(c) {
      var isNew = c.what === 'add' || c.what === 'alt', isSame = c.what === 'same' || c.what === 'text';
      c.$row.find('.mg-type').toggle(isNew);
      c.$row.find('.mg-to').toggle(isSame);

      // Beside B: the section of A it is the same as; else A's of the type chosen for B; else A's of B's own type.
      var $a = isSame ? $secsA.filter('[data-id="' + c.to + '"]') : sectionInA(c.type, c.lang);
      if (!$a.length) $a = sectionInA(c.$row.data('type'), c.lang);
      var $left = c.$row.find('.mg-a').empty().toggleClass('mg-unused', c.what === 'text');
      if ($a.length) $left.append($a.children().clone());
      else $left.append($('<span class="mg-dim">').text(words.none));
      c.$row.find('.mg-b').toggleClass('mg-unused', c.what === 'same' || c.what === 'none');
      c.$row.find('.mg-note').text($a.length ? comparison(c.$row, $a) : '');

      // B's new type or alternate number, when it changes
      var lang = c.lang.toUpperCase();
      if (c.variant) lang = words.alt.replace('%1$s', lang).replace('%2$d', c.variant);
      var changed = isNew && (c.type != c.$row.data('type') || c.variant !== c.set);
      c.$row.find('.mg-b .mg-becomes').text(changed ? '→ ' + c.label + (lang ? ' (' + lang + ')' : '') : '');

      c.$row.find('.mg-error').text(isNew && taken[c.slot] > 1 ? words.taken
        : c.what === 'text' && texts[c.to] > 1 ? words.twotexts : '');
    });

    $('.mg-pat').each(function() {
      var ids = [], codes = [], before = null;
      String($(this).data('sections')).split(',').forEach(function(id) {
        var b = becomes[id];
        // Two sections that both became the same one are listed once.
        if (b && !(before && before !== id && ids[ids.length - 1] === b.id)) { ids.push(b.id); codes.push(b.code); }
        before = id;
      });
      var twin = patsA.filter(function(p) { return p.sections === ids.join(','); })[0];
      var off = !ids.length || !!twin;
      $(this).toggleClass('mg-off', off).find(':checkbox').prop('disabled', off);
      $(this).find('.mg-codes').text(codes.join(' '));
      $(this).find('.mg-pat-note').text(!ids.length ? words.empty_pat : twin ? words.same_pat.replace('%s', twin.label) : '');
    });
  }

  $('.mg-choice select').change(refresh);
  refresh();

  $('#mg-form').submit(function(e) {
    e.preventDefault();
    var $problem = $('.mg-error').filter(function() { return $(this).text() !== ''; }).first();
    if ($problem.length) {
      $problem[0].scrollIntoView({ block: 'center' });
      alert($problem.text());
      return;
    }
    var $btn = $(this).find('button[type=submit]');
    if (!confirm($btn.data('confirm'))) return;
    $btn.prop('disabled', true);
    $.post('merge_songs.php', $(this).serialize() + '&action=Merge', function(data) {
      if (data.success) { location.replace('song.php?sid=<?=$a->SongID?>'); return; }
      alert(data.error);
      $btn.prop('disabled', false);
    }, 'json').fail(function() {
      $btn.prop('disabled', false);
    });
  });
<?php } ?>
});
</script>
<?php footer(); ?>
