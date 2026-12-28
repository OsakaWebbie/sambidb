<?php
/*****
pdfformat_edit.php: editor for the PDF layout presets (`pdfformat`).

Many of the table's columns hold LaTeX, but the form has only numbers, checkboxes and choices:
preset_to_form() reads a row into them, and form_to_preset() writes the LaTeX. Keep it that way. LaTeX typed
by a user could read any file the web server can, and put it in a PDF.
*****/
include("functions.php");
include("accesscontrol.php");

if ($_SESSION['access'] < 1) {
  if (!empty($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => _('Access denied.')]);
  } else {
    header('Location: index.php');
  }
  exit;
}

// The parts of a song in the PDF, and what each can have besides a text size and line height. (The title's
// line height is stored but not offered: pdfgenerate.php's LaTeX has never made any use of it.)
$parts = [
  'Title'       => ['label' => _('Title'),          'style' => true,  'hanging' => true],
  'Lyrics'      => ['label' => _('Lyrics'),         'style' => false, 'hanging' => true],
  'Romaji'      => ['label' => _('Romaji'),         'style' => true,  'hanging' => false],
  'Notes'       => ['label' => _('Notes'),          'style' => true,  'hanging' => false],
  'Instruction' => ['label' => _('Instructions'),   'style' => true,  'hanging' => true],
  'Credit'      => ['label' => _('Copyright info'), 'style' => true,  'hanging' => true],
];

// Columns that hold one of a few words, and columns that are 0 or 1.
$choices = [
  'CreditAlign'    => ['left' => _('Left'), 'center' => _('Center'), 'right' => _('Right')],
  'TitleNumbering' => ['none' => _('None'), 'basic' => '"1."', 'circle' => '"①"'],
  'Instruction'    => ['none' => _('None'), 'short' => _('Short (omit "[text in brackets]")'), 'long' => _('Long (include "[text]")')],
  'Credit'         => ['none' => _('None'), 'before' => _('Before lyrics, one line'), 'before-twoline' => _('Before lyrics, two lines'),
                       'after' => _('After lyrics, one line'), 'after-twoline' => _('After lyrics, two lines')],
  'Romaji'         => ['chordless' => _('Show all lines, but omit chords on romaji'), 'hide' => _('Hide romaji'),
                       'only' => strip_tags(_('Show <em>only</em> romaji (in sections that have it)')), 'showall' => _('Show all content')],
];
$flags = [
  'TitleWithKey' => _('Include "[key]" after titles'),
  'Chords'       => _('Chords'),
  'UseCapo'      => _('Use capo settings (guitar chord sheet)'),
  'Notes'        => _('Notes (lines prefaced with "[n]")'),
  'UseColor'     => _('Use Color'),
];

// Paper sizes in mm, upright. B5 is the Japanese one, which LaTeX's own "b5paper" is not.
$papers = ['a4' => [210, 297], 'a5' => [148, 210], 'b5' => [182, 257]];

// In: a number field's name. Out: [lowest, highest, decimals, step for the arrows]
function number_limits($field) {
  if ($field === 'NumColumns') return [1, 4, 0, 1];
  if ($field === 'Gutter') return [0, 50, 0, 1];
  if ($field === 'width' || $field === 'height') return [50, 600, 1, 1];
  if (in_array($field, ['left', 'right', 'top', 'bottom'], true)) return [0, 100, 1, 1];
  if (preg_match('/_(size|lineheight)$/', $field)) return [4, 99, 1, 0.5];
  if ($field === 'line_space') return [0, 50, 1, 0.5];
  if ($field === 'song_space') return [0, 99, 1, 1];
  return [0, 20, 2, 0.5];   // hanging indents, in em
}

// In: a pdfformat row. Out: the form's values. Anything that can't be read gets a stand-in, and its label goes
// in 'unreadable'.
function preset_to_form($row) {
  global $parts, $choices, $flags, $papers;
  $form = ['paper' => 'a4', 'landscape' => 0];
  $bad = [];

  // e.g. "a4paper, landscape, left=6mm, right=6mm, top=10mm, bottom=6mm"
  $mm = [];
  $ok = true;
  foreach (array_filter(array_map('trim', explode(',', $row->LayoutParams))) as $param) {
    if (preg_match('/^(a4|a5)paper$/', $param, $m)) $form['paper'] = $m[1];
    elseif ($param === 'b5paper') $mm += ['paperwidth' => 176, 'paperheight' => 250];
    elseif ($param === 'landscape') $form['landscape'] = 1;
    elseif (preg_match('/^(paperwidth|paperheight|margin|left|right|top|bottom)\s*=\s*([\d.]+)\s*mm$/', $param, $m)) $mm[$m[1]] = (float)$m[2];
    else $ok = false;
  }
  if (isset($mm['paperwidth'], $mm['paperheight'])) {
    $size = [$mm['paperwidth'], $mm['paperheight']];
    if ($form['landscape']) $size = array_reverse($size);
    $upright = [min($size), max($size)];
    $form['landscape'] = $size[0] > $size[1] ? 1 : 0;
    $form['paper'] = array_search($upright, $papers) ?: 'custom';
  } else {
    $size = $form['landscape'] ? array_reverse($papers[$form['paper']]) : $papers[$form['paper']];
  }
  [$form['width'], $form['height']] = $size;
  foreach (['left', 'right', 'top', 'bottom'] as $side) {
    $form[$side] = $mm[$side] ?? $mm['margin'] ?? 8;
    if (!isset($mm[$side]) && !isset($mm['margin'])) $ok = false;
  }
  if (!$ok) $bad[] = _('Page');

  $form['NumColumns'] = max(1, (int)$row->NumColumns);
  $form['Gutter'] = (int)$row->Gutter;

  foreach ($parts as $part => $has) {
    $ok = (bool)preg_match('/^\s*([\d.]+)\s*,\s*([\d.]+)\s*$/', $row->{$part.'SizeSpace'}, $m);
    $form[$part.'_size'] = (float)($m[1] ?? 10);
    $form[$part.'_lineheight'] = (float)($m[2] ?? 12);
    if ($has['style']) {   // "\textbf{" and "\bfseries" both mean bold; pdfgenerate.php closes any braces
      $style = str_replace(' ', '', $row->{$part.'Style'});
      $form[$part.'_bold'] = preg_match('/\\\\(bfseries|textbf\{)/', $style);
      $form[$part.'_italic'] = preg_match('/\\\\(itshape|textit\{)/', $style);
      if (preg_replace('/\\\\(bfseries|textbf\{|itshape|textit\{)/', '', $style) !== '') $ok = false;
    }
    if ($has['hanging']) {
      $hanging = trim($row->{$part.'Hanging'});
      $form[$part.'_hanging'] = (float)$hanging;
      if (!preg_match('/^([\d.]+em)?$/', $hanging)) $ok = false;
    }
    if (!$ok) $bad[] = $has['label'];
  }

  // These two are stored in em, but where pdfgenerate.php uses them one em is always 10 pt, whatever the text size.
  $form['line_space'] = round(10 * (float)$row->LyricsParskip, 1);
  $ok = (bool)preg_match('/^[\d.]+em$/', trim($row->LyricsParskip));

  $between = str_replace(' ', '', $row->BetweenSongs);
  $form['song_space'] = 10;
  if ($between === '' || preg_match('/^\\\\vspace\{([\d.]+)em\}(\\\\needspace\{5\\\\baselineskip\})?$/', $between, $m)) {
    $form['between'] = 'space';
    $form['song_space'] = round(10 * (float)($m[1] ?? 0), 1);
  } elseif ($between === '\\newpage') {
    $form['between'] = 'page';
  } else {
    $form['between'] = 'column';
    if (!in_array($between, ['\\vfill\\columnbreak', '\\columnbreak'], true)) $ok = false;
  }
  if (!$ok) $bad[] = _('Spacing');

  $ok = true;
  foreach ($choices as $col => $options) {
    $form[$col] = isset($options[$row->$col]) ? $row->$col : array_key_first($options);
    if (!isset($options[$row->$col])) $ok = false;
  }
  foreach ($flags as $col => $label) $form['flag_'.$col] = $row->$col ? 1 : 0;
  if (!$ok) $bad[] = _('Starting options');

  $form['unreadable'] = $bad;
  return $form;
}

// In: the form's values. Out: pdfformat column => value, everything within its limits.
function form_to_preset($form) {
  global $parts, $choices, $flags, $papers;
  $num = function($field) use ($form) {
    [$low, $high, $decimals] = number_limits($field);
    return (string)round(max($low, min($high, (float)($form[$field] ?? $low))), $decimals);
  };
  $cols = ['NumColumns' => $num('NumColumns'), 'Gutter' => $num('Gutter')];

  $paper = $form['paper'] ?? '';
  $landscape = !empty($form['landscape']);
  if ($paper === 'a4' || $paper === 'a5') {
    $cols['LayoutParams'] = $paper.'paper'.($landscape ? ', landscape' : '');
  } else {
    $size = isset($papers[$paper]) ? $papers[$paper] : [$num('width'), $num('height')];
    if (isset($papers[$paper]) && $landscape) $size = array_reverse($size);
    $cols['LayoutParams'] = "paperwidth={$size[0]}mm, paperheight={$size[1]}mm";
  }
  foreach (['left', 'right', 'top', 'bottom'] as $side) $cols['LayoutParams'] .= ", $side=".$num($side).'mm';

  foreach ($parts as $part => $has) {
    $cols[$part.'SizeSpace'] = $num($part.'_size').','.$num($part.'_lineheight');
    if ($has['style']) {
      $style = (empty($form[$part.'_bold']) ? '' : '\\bfseries').(empty($form[$part.'_italic']) ? '' : '\\itshape');
      $cols[$part.'Style'] = $style === '' ? '' : $style.' ';
    }
    if ($has['hanging']) $cols[$part.'Hanging'] = $num($part.'_hanging') === '0' ? '' : $num($part.'_hanging').'em';
  }

  $cols['LyricsParskip'] = ($num('line_space') / 10).'em';
  $between = $form['between'] ?? '';
  if ($between === 'page' || ($between === 'column' && $cols['NumColumns'] === '1')) $cols['BetweenSongs'] = '\\newpage';
  elseif ($between === 'column') $cols['BetweenSongs'] = '\\vfill \\columnbreak';
  else $cols['BetweenSongs'] = '\\vspace{'.($num('song_space') / 10).'em} \\needspace{5\\baselineskip}';

  foreach ($choices as $col => $options)
    $cols[$col] = isset($options[$form[$col] ?? '']) ? $form[$col] : array_key_first($options);
  foreach ($flags as $col => $label) $cols[$col] = empty($form['flag_'.$col]) ? '0' : '1';
  return $cols;
}

function get_preset($name) {
  global $db;
  return mysqli_fetch_object(sqlquery_checked("SELECT * FROM pdfformat WHERE FormatName='".mysqli_real_escape_string($db, $name)."'"));
}

if (!empty($_POST['action'])) {
  header('Content-Type: application/json; charset=utf-8');
  $refuse = function($error) { echo json_encode(['success' => false, 'error' => $error]); exit; };
  $orig = (string)($_POST['orig'] ?? '');   // the preset that was loaded, '' for a new one
  switch ($_POST['action']) {

  case 'PresetSave':   // asnew = leave the loaded preset alone and add another
    $name = jtrim($_POST['name'] ?? '');
    $adding = $orig === '' || !empty($_POST['asnew']);
    if ($name === '') $refuse(_('Please enter a name for the preset.'));
    if (mb_strlen($name) > 100) $refuse(_('The name is too long (100 characters maximum).'));
    $base = $orig === '' ? null : get_preset($orig);
    if ($orig !== '' && !$base) $refuse(_('This preset is no longer in the database. Reload the page to see the current ones.'));
    $taken = get_preset($name);   // ignores upper/lower case, so a rename may find the preset itself
    if ($taken && ($adding || $taken->FormatName !== $base->FormatName)) $refuse(sprintf(_('There is already a preset named "%s".'), $name));

    $cols = form_to_preset($_POST);
    if ($base) {   // what the user didn't change stays exactly as it was stored
      $before = form_to_preset(preset_to_form($base));
      foreach ($cols as $col => $value) if ($value === $before[$col]) $cols[$col] = $base->$col;
    }
    $cols['FormatName'] = $name;
    $set = implode(', ', array_map(fn($col) => "`$col`=?", array_keys($cols)));
    if ($adding) {
      $set .= ', ListOrder='.(1 + (int)sql_single("SELECT MAX(ListOrder) FROM pdfformat"));
      mysqli_stmt_execute(mysqli_prepare($db, "INSERT INTO pdfformat SET $set"), array_values($cols));
    } else {
      mysqli_stmt_execute(mysqli_prepare($db, "UPDATE pdfformat SET $set WHERE FormatName=?"), [...array_values($cols), $orig]);
    }
    echo json_encode(['success' => true, 'message' => _('Preset saved.'), 'name' => $name, 'form' => preset_to_form(get_preset($name))]);
    exit;

  case 'PresetDelete':
    mysqli_stmt_execute(mysqli_prepare($db, "DELETE FROM pdfformat WHERE FormatName=?"), [$orig]);
    echo json_encode(['success' => true, 'message' => _('Preset deleted.')]);
    exit;

  case 'PresetOrder':   // names = JSON list, in the new order
    $st = mysqli_prepare($db, "UPDATE pdfformat SET ListOrder=? WHERE FormatName=?");
    foreach (array_values((array)json_decode($_POST['names'] ?? '', true)) as $i => $name) mysqli_stmt_execute($st, [$i + 1, (string)$name]);
    echo json_encode(['success' => true, 'message' => _('Order saved.')]);
    exit;
  }
  $refuse('Unknown action.');
}

$presets = [];
$result = sqlquery_checked("SELECT * FROM pdfformat ORDER BY ListOrder, FormatName");
while ($row = mysqli_fetch_object($result)) $presets[] = ['name' => $row->FormatName, 'form' => preset_to_form($row)];

// What a new preset starts with: two columns on A4, in the usual sizes.
$new_form = preset_to_form((object)[
  'LayoutParams' => 'a4paper, margin=8mm', 'NumColumns' => 2, 'Gutter' => 5,
  'TitleSizeSpace' => '14,15', 'TitleStyle' => '\\bfseries', 'TitleHanging' => '2em',
  'LyricsSizeSpace' => '11.5,13', 'LyricsHanging' => '2em', 'LyricsParskip' => '0.3em',
  'RomajiSizeSpace' => '10,11.5', 'RomajiStyle' => '\\itshape', 'NotesSizeSpace' => '10,12', 'NotesStyle' => '\\itshape',
  'InstructionSizeSpace' => '11,12', 'InstructionStyle' => '\\itshape', 'InstructionHanging' => '2em',
  'CreditSizeSpace' => '7,8', 'CreditStyle' => '\\itshape', 'CreditHanging' => '', 'CreditAlign' => 'right',
  'BetweenSongs' => '\\vspace{1em}', 'TitleNumbering' => 'none', 'TitleWithKey' => 0, 'Instruction' => 'none', 'Credit' => 'after',
  'Chords' => 0, 'UseCapo' => 1, 'Romaji' => 'chordless', 'Notes' => 1, 'UseColor' => 1
]);

// The preview's songs, written like the database's. 'order' is the arrangement.
$sample = [
  ['title' => 'Be Thou My Vision (君は我のまぼろし)',
   'key' => 'D',
   'instruction' => 'Straight in if possible[; as written.]',
   'composer' => 'Ancient Irish Hymn, Irish Folk Melody',
   'copyright' => 'Public Domain',
   'order' => 'v1-jp v1-en v2-en v3-en v4-en v4-jp',
   'sections' => [
    'v1-jp' => <<<'LYRICS'
      [D]君は[A/E]我の[G]まぼろ[D]し　[A/C#]たれを[Bm]他に[G]持つべ[A]き
      [r][D]kimi wa [A/E]ware no [G]maboro[D]shi, [A/C#]tare o [Bm]hoka ni [G]motsu be[A]ki
      [Bm]昼も[Bm/A]夜も[D]わが身[G A]の　[Bm]あお[A/C#]ぎ[D]見る[D/F#]は[G]ただ[G/A]き[D]み
      [r][Bm]hiru mo [Bm/A]yoru mo [D]waga mi [G A]no, [Bm]ao[A/C#]gi [D]miru [D/F#]wa [G]tada [G/A]ki[D]mi
      LYRICS,
    'v1-en' => <<<'LYRICS'
      [D]Be Thou my [A/E]Vision, O [G]Lord of my [D]heart;
      [A/C#]Naught be all [Bm]else to me, [G]save that Thou [A]art
      [Bm]Thou my best [Bm/A]Thought, by [D]day or by [G A]night,
      [Bm]Waking [A/C#]or [D]sleeping, [D/F#]Thy [G]presence [G/A]my [D]light.
      LYRICS,
    'v2-en' => <<<'LYRICS'
      [D]Be Thou my [A/E]Wisdom, and [G]Thou my true [D]Word;
      [A/C#]I ever [Bm]with Thee and [G]Thou with me, [A]Lord;
      [Bm]Thou my great [Bm/A]Father, [D]I Thy true [G A]son;
      [Bm]Thou in [A/C#]me [D]dwelling, [A/F#]and [G]I with [G/A]Thee [D]one.
      LYRICS,
    'v3-en' => <<<'LYRICS'
      [D]Riches I [A/E]heed not, nor [G]man's empty [D]praise,
      [A/C#]Thou mine In[Bm]heritance, [G]now and al[A]ways:
      [Bm]Thou and Thou [Bm/A]only, [D]first in my [G A]heart,
      [Bm]High King [A/C#]of [D]Heaven, [D/F#]my [G]Treasure [G/A]Thou [D]art.
      LYRICS,
    'v4-en' => <<<'LYRICS'
      [D]High King of [A/E]Heaven, my [G]victory [D]won,
      [A/C#]May I reach [Bm]Heaven's joys, [G]O bright Heaven's [A]Sun!
      [Bm]Heart of my [Bm/A]own heart, what[D]ever be[G A]fall,
      [Bm]Still be [A/C#]my [D]Vision, [D/F#]O [G]Ruler [G/A]of [D]all.
      LYRICS,
    'v4-jp' => <<<'LYRICS'
      [D]君は[A/E]我の[G]まぼろ[D]し　[A/C#]いかな[Bm]ること[G]ありと[A]も
      [r][D]kimi wa [A/E]ware no [G]maboro[D]shi, [A/C#]ika na[Bm]ru koto [G]arito[A]mo
      [Bm]のぼら[Bm/A]しめよ[D]我が[G]身[A]を　[Bm]いよ[A/C#]よ[D]高[D/F#]き[G]空[G/A]へ[D]と
      [r][Bm]nobora[Bm/A]shimeyo [D]ware ga [G]mi [A]o, [Bm]iyo[A/C#]yo [D]taka[D/F#]ki [G]sora [G/A]e [D]to
      LYRICS]],
  ['title' => 'Blessed Assurance',
   'key' => 'C',
   'instruction' => 'Intro lines 3&4[; V1, Ch, V2, Ch, V3, Ch, Ch.]',
   'composer' => 'Fanny Crosby & Phoebe Knapp',
   'copyright' => 'Public Domain',
   'order' => 'v1-en ch-en v2-en ch-en v3-en ch-en',
   'sections' => [
    'v1-en' => <<<'LYRICS'
      Blessed as[C]surance, [F]Jesus is [C]mine!
      O what a [Am]foretaste of [D]glory di[G]vine!
      Heir of sal[C]vation, [F]purchase of [C]God,
      Born of His [F]Spi[Dm]rit, [G]washed in His [C]blood.
      LYRICS,
    'ch-en' => <<<'LYRICS'
          [G]This is my [C]story, [F]this is my [C]song,
          Praising my [F]Sa[C/E]vior, [D]all the day [G]long;
          [G7]This is my [C]story, [F]this is my [C]song,
          Praising my [F]Sa[Dm]vior, [G]all the day [C]long.
      LYRICS,
    'v2-en' => <<<'LYRICS'
      Perfect sub[C]mission, [F]perfect [C]delight,
      Visions of [Am]rapture now [D]burst on my [G]sight;
      Angels de[C]scending [F]bring from a[C]bove
      Echoes of [F]mer[Dm]cy, [G]whispers of [C]love.
      LYRICS,
    'v3-en' => <<<'LYRICS'
      Perfect sub[C]mission, [F]all is at [C]rest
      I in my [Am]Savior am [D]happy and [G]blest,
      Watching and [C]waiting, [F]looking a[C]bove,
      Filled with His [F]good[Dm]ness, [G]lost in His [C]love.
      LYRICS]],
  ['title' => '朝ごとに',
   'key' => 'G',
   'instruction' => '',
   'composer' => 'Noah',
   'copyright' => '1994 Noah Music Ministry',
   'order' => 'v1-jp ch-jp v1-jp ch-jp e-jp',
   'sections' => [
    'v1-jp' => <<<'LYRICS'
      朝[G]ごとに　[ C/G]新しい　主の[D/G]恵み　受け[G]て
      [r]asa goto ni atarashii shu no megumi ukete
      変わ[G]らない　主の[C/G]愛に　[ D/G]私は生き[G]る
      [r]kawaranai shu no ai ni watashi wa ikiru
      [n]Every morning I receive anew the Lord's grace; I live by the Lord's unchanging love.
      LYRICS,
    'ch-jp' => <<<'LYRICS'
          [C/D]いつも[G]主イエ[D/F#]スの[Em]恵[G/D]みは　[C]ふり[D]そそ[G  C/D D]ぐ
      [r]    itsumo shu iesu no megumi wa furisosogu
          [G G/B]私は[C]受ける　[G/B]十[Am]字架の[D]恵[G]み
      [r]    watashi wa ukeru juujika no megumi
      [n]    The Lord's grace always pours over me; I receive the grace of the cross.
      LYRICS,
    'e-jp' => <<<'LYRICS'
          [C/D]いつも[G]主イエ[D/F#]スの[Em]恵[G/D]みは　[C]ふり[D]そそ[G  C/D D]ぐ
      [r]    itsumo shu iesu no megumi wa furisosogu
          [G G/B]私は[C]歌う　[G/B]十[Am]字架の[D]愛[G]を
      [r]    watashi wa utau juujika no ai o
      [n]    The Lord's grace always pours over me; I sing of the love of the cross.
      LYRICS]],
  ['title' => 'What a Friend We Have in Jesus (慈しみ深き)',
   'key' => 'D',
   'instruction' => 'Intro last two lines[; then as written.]',
   'composer' => 'Joseph Scriven, Charles Converse',
   'copyright' => 'Public Domain',
   'order' => 'v1-jp v2-jp v3-jp v1-en v2-en v3-en',
   'sections' => [
    'v1-jp' => <<<'LYRICS'
      [D]いつくしみ[ G]深き　[D]友なるイエス[A]は、
      [r][D]itsukushimi fu[G]kaki, [D]tomo naru iesu [A]wa
      [D]罪とが憂[G]いを　[D/A]とり去りたも[D]う。
      [r][D]tsumi toga ure[G]i o, [D/A]torisari tamo[D]o
      [A]こころの嘆[D]き[D/F#]を　[G]包[D]まず述べ[A]て、
      [r][A]kokoro no nage[D]ki [D/F#]o, [G]tsutsu[D]mazu nobe[A]te
      [D]などかは下ろ[G]さぬ、[D/A]負える[ A]重荷[D]を。
      [r][D]nadoka wa oro[G]sanu, oeru o[A]moni [D]o
      LYRICS,
    'v2-jp' => <<<'LYRICS'
      [D]いつくしみ[ G]深き　[D]友なるイエス[A]は、
      [r][D]itsukushimi fu[G]kaki, [D]tomo naru iesu [A]wa
      [D]われらの弱[G]きを　[D/A]知りて[A]憐れ[D]む。
      [r][D]warera no yowa[G]ki o, [D/A]shirite [A]aware[D]mu
      [A]悩みかなし[D]み[D/F#]に　[G]沈[D]めるとき[A]も、
      [r][A]nayami kanashi[D]mi [D/F#]ni, [G]shizu[D]meru toki [A]mo
      [D]祈りにこた[G]えて　[D/A]慰め[A]たま[D]わん。
      [r][D]inori ni kota[G]ete [D/A]nagusame[A]tama[D]wan
      LYRICS,
    'v3-jp' => <<<'LYRICS'
      [D]いつくしみ[ G]深き　[D]友なるイエス[A]は、
      [r][D]itsukushimi fu[G]kaki, [D]tomo naru iesu [A]wa
      [D]かわらぬ愛[G]もて　[D/A]導きたも[D]う。
      [r][D]kawaranu ai [G]mote, [D/A]michibiki tamo[D]o
      [A]世の友われ[D]ら[D/F#]を　[G]棄て[D]去るとき[A]も、
      [r][A]yo no tomo ware[D]ra [D/F#]o, [G]sute [D]saru toki [A]mo
      [D]祈りにこた[G]えて　[D/A]労り[A]たま[D]わん。
      [r][D]inori ni kota[G]ete, [D/A]itawari [A]tama[D]wan
      LYRICS,
    'v1-en' => <<<'LYRICS'
      [D]What a Friend we have in [G]Jesus
      [D]All our sins and griefs to [A]bear!
      [D]What a privilege to [G]carry
      [D/A]Everything to [A]God in [D]prayer!
      [A]O what peace we often [D]for[D/F#]feit
      [G]O what [D]needless pain we [A]bear,
      [D]All because we do not [G]carry
      [D/A]Everything to [A]God in [D]prayer.
      LYRICS,
    'v2-en' => <<<'LYRICS'
      [D]Have we trials and temp[G]tations?
      [D]Is there trouble any[A]where?
      [D]We should never be dis[G]couraged;
      [D/A]Take it to the [A]Lord in [D]prayer.
      [A]Can we find a friend so [D]faith[D/F#]ful
      [G]Who will [D]all our sorrows [A]share?
      [D]Jesus knows our every [G]weakness;
      [D/A]Take it to the [A]Lord in [D]prayer.
      LYRICS,
    'v3-en' => <<<'LYRICS'
      [D]Are we weak and heavy [G]laden,
      [D]Cumbered with a load of [A]care?
      [D]Precious Savior, still our [G]refuge,
      [D/A]Take it to the [A]Lord in [D]prayer.
      [A]Do your friends despise, for[D]sake [D/F#]you?
      [G]Take it [D]to the Lord in [A]prayer!
      [D]In His arms He'll take and [G]shield you;
      [D/A]You will find a [A]solace [D]there.
      LYRICS]],
  ['title' => 'Away In a Manger',
   'key' => 'E',
   'instruction' => 'Intro last line; as written.',
   'composer' => 'James R. Murray (music)',
   'copyright' => 'Public Domain',
   'order' => 'v1-en v2-en v3-en',
   'sections' => [
    'v1-en' => <<<'LYRICS'
      A[E]way in a manger, no [A]crib for a [E]bed
      The [B7]little Lord Jesus laid [E]down His sweet head
      The [E]stars in the sky looked [A]down where He [E]lay
      The [B7]little Lord [E]Jesus, a[F#m]sleep on [B7]the [E]hay
      LYRICS,
    'v2-en' => <<<'LYRICS'
      The [E]cattle are lowing, the [A]Baby a[E]wakes
      But [B7]little Lord Jesus, no [E]crying He makes
      I [E]love Thee, Lord Jesus, look [A]down from the [E]sky
      And [B7]stay by my [E]cradle 'til [F#m]morning [B7]is [E]nigh
      LYRICS,
    'v3-en' => <<<'LYRICS'
      Be [E]near me, Lord Jesus, I [A]ask Thee to [E]stay
      Close [B7]by me forever and [E]love me I pray
      Bless [E]all the dear children in [A]Thy tender [E]care
      And [B7]take us to [E]heaven to [F#m]live with [B7]Thee [E]there
      LYRICS]],
  ['title' => 'Hark, the Herald Angels Sing (天には栄え)',
   'key' => 'D',
   'instruction' => 'Intro last line[; straight through.]',
   'composer' => 'Charles Wesley (words), Felix Mendelssohn (music)',
   'copyright' => 'Public Domain',
   'order' => 'v1-en v1-jp v2-jp v3-jp',
   'sections' => [
    'v1-en' => <<<'LYRICS'
      [D]Hark! The he[/A]rald [/F#]an[/D]gels [/A A]sing,
      [D/F#]"Glory [G]to the [D/A]new[A]born [D]King;
      [D]Peace on earth[A/C#], and [Bm]mer[D/A]cy [E/G#]mild,
      [A]God [E/G#]and [A]sinners re[E]con[A]ciled!"
      [-]Joyful, all [D]ye [A/C#]na[D]tions [/A A]rise,
      [-]Join the tri[D]umph [A/C#]of [D]the [/A A]skies;
      [G]With ange[D/F#]lic [Em]host [B/D#]pro[Em /D]claim,
      [A/C#]"Christ [A]is [D]born in Beth[A]le[D]hem!"
      [G]Hark! the he[D/F#]rald [Em]an[B/D#]gels [Em /D]sing,
      [A/C#]"Glo[/A]ry [D]to the new[A]born [D]King!"
      LYRICS,
    'v1-jp' => <<<'LYRICS'
      [D]天に[/A]は[/F# /D]栄[/A A]え　[D/F#]御[ G]神に[D/A]あ[A]れ[D]や
      [r][D]ame ni [/A]wa [/F#]sa[/D]ka[/A A]e, [D/F#]mika[G]mi ni [D/A]a[A]re [D]ya
      [D]地に[A/C#]は[Bm D/A]安[E/G#]き　[A E/G#]人[A]にあれ[E]や[A]と
      [r][D]tsuchi ni [A/C#]wa [Bm]ya[D/A]su[E/G#]ki, [A]hi[E/G#]to [A]ni are [E]ya [A]to
      [-]御使[D]い[A/C#]た[D]ち[/A A]の　[-]たたう[D]る[A/C# D]歌[/A A]を
      [r][-]mitsuka[D]i[A/C#]ta[D]chi [/A A]no, [-]tatau[D]ru [A/C#]u[D]ta [/A A]o
      [G]聞きて[D/F# Em]諸[B/D# Em /D]人　[A/C# /A]共[D]に[ A]喜[D]び
      [r][G]kikite [D/F#]mo[Em]ro[B/D#]bi[Em /D]to, [A/C#]to[/A]mo[D]ni yoro[A]ko[D]bi
      [G]今ぞ[D/F#]生[Em]ま[B/D#]れ[Em /D]し　[A/C# /A]君[D]をたた[A]え[D]よ
      [r][G]ima zo [D/F#]u[Em]ma[B/D#]re[Em /D]shi, [A/C#]ki[A]mi [D]o tata[A]e[D]yo
      LYRICS,
    'v2-jp' => <<<'LYRICS'
      [D]定め[/A /F#]給[/D]い[/A A]し　[D/F#]救[G]いの[D/A A]時[D]に
      [r][D]sadame [/A]ta[/F#]ma[/D]i[/A A]shi, [D/F#]suku[G]i no [D/A]to[A]ki [D]ni
      [D]神の[A/C#]み[Bm]く[D/A]ら[E/G#]を　[A E/G#]離[A]れて[E]降[A]り
      [r][D]kami no [A/C#]mi[Bm]ku[D/A]ra [E/G#]o, [A]ha[E/G#]na[A]rete ku[E]da[A]ri
      [-]御霊[D]に[A/C#]よ[D]り[/A A]て　[-]処女[D]に[A/C# D]宿[/A A]り
      [r][-]mitama [D]ni [A/C#]yo[D]ri[/A A]te, [-]otome [D]ni [A/C#]ya[D]do[/A A]ri
      [G]世人[D/F#]の[Em B/D#]中[Em /D]に　[A/C#]住[/A]む[D]べきた[A]め[D]に
      [r][G]yobito [D/F#]no [Em]na[B/D#]ka [Em /D]ni, [A/C#]su[/A]mu[D]beki ta[A]me[D]ni
      [G]今ぞ[D/F#]生[Em]ま[B/D#]れ[Em /D]し　[A/C# /A]君[D]をたた[A]え[D]よ
      [r][G]ima zo [D/F#]u[Em]ma[B/D#]re[Em /D]shi, [A/C#]ki[A]mi [D]o tata[A]e[D]yo
      LYRICS,
    'v3-jp' => <<<'LYRICS'
      [D]朝日[/A]の[/F#]ご[/D]と[/A A]く　[D/F# G]輝き[D/A A]昇[D]り
      [r][D]asahi [/A]no [/F#]go[/D]to[/A A]ku, [D/F#]kaga[G]yaki [D/A]no[A]bo[D]ri
      [D]御[ A/C#]光[Bm]を[D/A]も[E/G#]て　[A E/G#]暗[A]きを照[E]ら[A]し
      [r][D]mihika[A/C#]ri [Bm]o [D/A]mo[E/G#]te, [A]ku[E/G#]ra[A]ki o te[E]ra[A]shi
      [-]土よ[D]り[A/C#]出[D]で[/A A]し　[-]人を[D]生[A/C#]か[D]し[/A A]め
      [r][-]tsuchi yo[D]ri [A/C#]i[D]de[/A A]shi, [-]hito o [D]i[A/C#]ka[D]shi[/A A]me
      [G]尽きぬ[D/F# Em B/D#]命[Em /D]を　[A/C# /A]与[D]うるた[A]め[D]に
      [r][G]tsukinu [D/F#]i[Em]no[B/D#]chi [Em /D]o, [A/C#]a[/A]ta[D]uru ta[A]me [D]ni
      [G]今ぞ[D/F#]生[Em]ま[B/D#]れ[Em /D]し　[A/C# /A]君[D]をたた[A]え[D]よ
      [r][G]ima zo [D/F#]u[Em]ma[B/D#]re[Em /D]shi, [A/C#]ki[A]mi [D]o tata[A]e[D]yo
      LYRICS]]
];

function number_field($field) {
  [$low, $high, , $step] = number_limits($field);
  return '<input type="number" name="'.$field.'" min="'.$low.'" max="'.$high.'" step="'.$step.'">';
}

function choice_field($field) {
  global $choices;
  $html = '<select name="'.$field.'" size="1">';
  foreach ($choices[$field] as $value => $label) $html .= '<option value="'.$value.'">'.htmlspecialchars($label, ENT_QUOTES).'</option>';
  return $html.'</select>';
}

pageheader(_("PDF Layout Presets"), 1);
?>
<style>
/* For the preview: Source Sans is the PDFs' own Latin font */
@import url('https://fonts.googleapis.com/css2?family=Noto+Sans+JP&family=Source+Sans+3:ital,wght@0,400;0,700;1,400;1,700&display=swap');
#status-msg {
  position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%);
  padding: 10px 16px; background: #2e7d32; color: white; border-radius: 4px;
  box-shadow: 0 2px 8px rgba(0,0,0,.2); z-index: 10000; display: none;
}
fieldset { min-width: 0; }
fieldset select, #preset { max-width: 100%; }
input[type=number] { width: 3.2em; }
.custom input[type=number], #parts input[type=number], input[name=line_space] { width: 4em; }
.fields { display: flex; flex-wrap: wrap; gap: 0.5em 2em; align-items: center; margin: 0.5em 0; }
.fields > * { min-width: 0; max-width: 100%; }
#unreadable { border: 1px solid var(--caution-medium); background: var(--caution-light); padding: 0.5em; }
#parts th, #parts td { text-align: center; }
#parts tbody th { text-align: left; }
/* The preview goes beside the form when there's room, else under it */
#editor { display: flex; flex-wrap: wrap; gap: 1.5em; align-items: flex-start; }
#presetform { flex: 0 1 44em; min-width: 0; }
#preview { flex: 1 1 22em; min-width: 0; position: sticky; top: 4em; }
#preview h2 { margin: 0.5em 0 0.2em 0; }
#paper { position: relative; overflow: hidden; background: White; border: 1px solid #999; box-shadow: 0 1px 6px rgba(0,0,0,.25); }
#column-lines { position: absolute; top: 0; left: 0; width: 100%; height: 100%; }
#column-lines path { fill: none; stroke: #777; stroke-width: 0.5; stroke-dasharray: 2 2; vector-effect: non-scaling-stroke; }
#pager { margin-top: 0.5em; text-align: center; }
#pager button { min-width: 2.2em; }
#page { box-sizing: border-box; transform-origin: 0 0; color: Black; font-family: 'Source Sans 3', 'Noto Sans JP', sans-serif; }
#page-text { height: 100%; overflow: hidden; }
#page-text .flow { height: 100%; column-fill: auto; }
#page-text p { margin: 0; white-space: pre-wrap; }
#page-text .unbroken { break-inside: avoid; }
/* The PDFs' Japanese font is a little smaller than the Latin one, and has no bold or italic */
#page-text .jp { font-size: 0.962em; font-weight: normal; font-style: normal; }
#page-text .together { white-space: nowrap; }
#page-text .chordset { display: inline-block; text-indent: 0; white-space: pre; line-height: var(--chord-height); padding-top: var(--chord-top); }
#page-text .chordset > * { display: block; }
#page-text .chordset sup { font-size: 70%; line-height: 0; vertical-align: 0.4em; }
#page-text.color .title { color: rgb(0,77,204); }
#page-text.color .instruction { color: rgb(0,128,0); }
#page-text.color .chordset > b { color: Red; }
#page-text.color .bass { color: rgb(255,128,230); }
#order-list { list-style: none; margin: 0; padding: 0; }
#order-list li { display: flex; align-items: center; gap: 0.5em; padding: 4px; border-bottom: 1px solid #ddd; background: White; }
.drag-handle { cursor: grab; color: #888; font-size: 22px; line-height: 1; user-select: none; }
.drag-handle:active { cursor: grabbing; }
/* On a phone each part of the song is a block of labelled fields instead of a table row */
@media (max-width: 700px) {
  #parts thead { display: none; }
  #parts tr { display: flex; flex-wrap: wrap; gap: 0.3em 1.2em; border: 1px solid #ccc; margin-bottom: 0.5em; padding: 0.3em; }
  #parts tbody th { flex: 0 0 100%; }
  #parts th, #parts td { border: 0; padding: 0; }
  #parts td:not([data-label]) { display: none; }
  #parts td::before { content: attr(data-label) ": "; }
}
</style>
<h1 id="title"><?=_("PDF Layout Presets")?></h1>

<p><label class="label-n-input"><?=_('Preset')?>: <select id="preset" size="1"></select></label>
  <button type="button" id="reorder" class="ui-button ui-corner-all"><?=_('Change the order')?></button></p>
<p id="unreadable"></p>

<div id="editor">
<form id="presetform" novalidate>
  <p><label class="label-n-input" style="margin-right:0"><?=_('Name')?>: <input type="text" id="name" maxlength="100" style="width:22em">
    <span class="comment"><?=_('(to copy a preset, change its name and click "Save as New")')?></span></label></p>

  <fieldset><legend><?=_('Page')?></legend>
    <div class="fields">
      <label><?=_('Paper')?>: <select name="paper" size="1">
        <option value="a4">A4</option>
        <option value="a5">A5</option>
        <option value="b5">B5</option>
        <option value="custom"><?=_('Custom size')?></option>
      </select></label>
      <label class="standard"><select name="landscape" size="1">
        <option value="0"><?=_('Portrait')?></option>
        <option value="1"><?=_('Landscape')?></option>
      </select></label>
      <label class="custom"><?=_('Width')?>: <?=number_field('width')?> mm</label>
      <label class="custom"><?=_('Height')?>: <?=number_field('height')?> mm</label>
    </div>
    <div class="fields">
      <span><?=_('Margins')?>:</span>
      <label><?=_('Left')?>: <?=number_field('left')?> mm</label>
      <label><?=_('Right')?>: <?=number_field('right')?> mm</label>
      <label><?=_('Top')?>: <?=number_field('top')?> mm</label>
      <label><?=_('Bottom')?>: <?=number_field('bottom')?> mm</label>
    </div>
    <div class="fields">
      <label><?=_('Columns')?>: <?=number_field('NumColumns')?></label>
      <label class="gutter"><?=_('Space between columns')?>: <?=number_field('Gutter')?> mm</label>
    </div>
  </fieldset>

  <fieldset><legend><?=_('Text')?></legend>
    <p><?=_('Chords are printed in bold at the size of the lyrics. Romaji has its own size and style only when its chords are omitted; otherwise it looks like the lyrics. One em is the width of one Japanese character.')?></p>
<?php $hanging_label = _('Indent of wrapped <br>lines (em)'); ?>
    <table id="parts">
      <thead><tr><th></th><th><?=_('Size (pt)')?></th><th><?=_('Line height (pt)')?></th><th><?=_('Bold')?></th><th><?=_('Italic')?></th>
        <th><?=$hanging_label?></th><th><?=_('Alignment')?></th></tr></thead>
      <tbody>
<?php
// In: a heading and a field. Out: the cell, which shows the heading itself on a phone.
$cell = fn($label, $field) => $field === '' ? '<td></td>' : '<td data-label="'.htmlspecialchars($label, ENT_QUOTES).'">'.$field.'</td>';
foreach ($parts as $part => $has) {
  $check = fn($name) => $has['style'] ? '<input type="checkbox" name="'.$part.$name.'" value="1">' : '';
  echo '        <tr><th>'.$has['label'].'</th>'.
       $cell(_('Size (pt)'), number_field($part.'_size')).
       ($part === 'Title' ? '<td><input type="hidden" name="Title_lineheight"></td>' : $cell(_('Line height (pt)'), number_field($part.'_lineheight'))).
       $cell(_('Bold'), $check('_bold')).
       $cell(_('Italic'), $check('_italic')).
       $cell(strip_tags($hanging_label), $has['hanging'] ? number_field($part.'_hanging') : '').
       $cell(_('Alignment'), $part === 'Credit' ? choice_field('CreditAlign') : '')."</tr>\n";
}
?>
      </tbody>
    </table>
  </fieldset>

  <fieldset><legend><?=_('Spacing')?></legend>
    <div class="fields">
      <label><?=_('Extra space between lines')?>: <?=number_field('line_space')?> pt</label>
      <span><label><?=_('Between songs')?>: <select name="between" size="1">
        <option value="space"><?=_('Vertical gap')?></option>
        <option value="column"><?=_('New column')?></option>
        <option value="page"><?=_('New page')?></option>
      </select></label>
      <label class="song-space"><?=number_field('song_space')?> pt</label></span>
    </div>
  </fieldset>

  <fieldset><legend><?=_('Starting options')?></legend>
    <p><?=_('Choosing this preset on the Song Plan page sets the PDF Layout Options this way. (Users can still change them there each time.)')?></p>
    <div class="fields">
      <label><?=_('Song numbering')?>: <?=choice_field('TitleNumbering')?></label>
      <label><?=_('Instructions')?>: <?=choice_field('Instruction')?></label>
      <label><?=_('Copyright info')?>: <?=choice_field('Credit')?></label>
      <label><?=_('Romaji (lines prefaced with "[r]")')?>: <?=choice_field('Romaji')?></label>
    </div>
    <div class="fields">
<?php
foreach ($flags as $col => $label)
  echo '      <label class="label-n-checkbox"><input type="checkbox" name="flag_'.$col.'" value="1">'.$label."</label>\n";
?>
    </div>
  </fieldset>

  <div class="submits">
    <button type="button" id="save" class="ui-button ui-corner-all"><?=_("Save")?></button>
    <button type="button" id="save-as-new" class="ui-button ui-corner-all"><?=_("Save as New")?></button>
    <button type="button" id="delete" class="ui-button ui-corner-all"><?=_("Delete")?></button>
  </div>
</form>

<div id="preview">
  <h2><?=_('Preview')?></h2>
  <p class="comment"><?=_('Sample songs. In the real PDF, lines, columns and pages may break in different places.')?></p>
  <div id="paper"><svg id="column-lines"><path/></svg><div id="page"><div id="page-text"></div></div></div>
  <div id="pager"><button type="button" id="page-prev">&#8249;</button> <span id="page-label"></span> <button type="button" id="page-next">&#8250;</button></div>
</div>
</div>

<div id="order-dialog" title="<?=_('Order of the presets')?>" style="display:none">
  <p><?=_('Drag &#9776; to change the order of the preset menus.')?></p>
  <ul id="order-list"></ul>
</div>
<template id="order-item"><li><span class="drag-handle">&#9776;</span><span class="order-name"></span></li></template>

<?php load_scripts(['jquery', 'jqueryui', 'functions']); ?>
<script type="text/javascript" src="js/jquery.ui.touch-punch.min.js?v=<?=filemtime('js/jquery.ui.touch-punch.min.js')?>"></script>
<script>
$(function() {
  var presets = <?=json_encode($presets, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>;   // [{name, form}, ...] in menu order
  var newForm = <?=json_encode($new_form, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>;
  var papers = <?=json_encode($papers)?>;
  var $form = $('#presetform');
  var loaded = '';        // name of the preset in the form, '' for a new one
  var changed = false;

  // In: a field's name. Out: the field.
  function field(name) { return $form.find('[name="' + name + '"]'); }

  // In: a preset's name. Out: that preset, or undefined.
  function find_preset(name) { return presets.find(function(p) { return p.name === name; }); }

  function fill_menu() {
    $('#preset').empty();
    $.each(presets, function(i, p) { $('#preset').append($('<option>').val(p.name).text(p.name)); });
    $('#preset').append($('<option>').val('').text(<?=json_encode(_('New Preset...'))?>)).val(loaded);
  }

  // In: a preset's name, or '' for a new one. Puts it in the form.
  function load(name) {
    var values = name === '' ? newForm : find_preset(name).form;
    loaded = name;
    changed = false;
    page_shown = 0;
    $('#name').val(name);
    $form.data('paper', papers[values.paper] ? values.paper : 'a4');
    $.each(values, function(key, value) {
      var $field = field(key);
      if ($field.is(':checkbox')) $field.prop('checked', value == 1);
      else $field.val(value);
    });
    $('#unreadable').toggle(values.unreadable.length > 0)
      .text(<?=json_encode(_('This preset has special settings that this page cannot show (%s). They stay as they are unless you change those fields.'))?>.replace('%s', values.unreadable.join(', ')));
    show_fields();
    show_buttons();
    draw_preview();
  }

  // Shows only the fields that matter for what's chosen.
  function show_fields() {
    var custom = field('paper').val() === 'custom';
    var columns = +field('NumColumns').val() > 1;
    $form.find('.custom').toggle(custom);
    $form.find('.standard').toggle(!custom);
    $form.find('.gutter').toggle(columns);
    if (!columns && field('between').val() === 'column') field('between').val('page');   // before disabling: val() skips disabled choices
    field('between').find('[value=column]').prop('disabled', !columns);
    $form.find('.song-space').toggle(field('between').val() === 'space');
  }

  function show_buttons() {
    $('#save').prop('disabled', !changed);
    $('#save-as-new').prop('disabled', loaded === '' || $.trim($('#name').val()) === loaded);
    $('#delete').prop('disabled', loaded === '');
  }

  // Out: true if every number is filled in and within its limits; if not, says so and goes to the field.
  function numbers_ok() {
    var bad = $form.find('input[type=number]:visible').filter(function() {
      var v = this.validity;
      return this.value === '' || v.badInput || v.rangeUnderflow || v.rangeOverflow;
    })[0];
    if (!bad) return true;
    alert(<?=json_encode(_('Please enter a number from %1$s to %2$s.'))?>.replace('%1$s', bad.min).replace('%2$s', bad.max));
    bad.focus();
    return false;
  }

  function save(asnew) {
    if ($.trim($('#name').val()) === '') {
      alert(<?=json_encode(_('Please enter a name for the preset.'))?>);
      $('#name').focus();
      return;
    }
    if (!numbers_ok()) return;
    var data = $form.serializeArray();
    data.push({ name: 'action', value: 'PresetSave' }, { name: 'orig', value: loaded },
              { name: 'name', value: $('#name').val() }, { name: 'asnew', value: asnew ? 1 : '' });
    $.post('pdfformat_edit.php', data, function(r) {
      if (!r.success) { alert(r.error); return; }
      var preset = { name: r.name, form: r.form };
      if (asnew || loaded === '') presets.push(preset);
      else presets[presets.indexOf(find_preset(loaded))] = preset;
      loaded = r.name;
      fill_menu();
      load(r.name);
      showStatus(r.message);
    }, 'json');
  }

  $('#preset').change(function() {
    if (changed && !confirm(<?=json_encode(_('Discard your unsaved changes?'))?>)) {
      $(this).val(loaded);
      return;
    }
    load(this.value);
  });

  $form.on('input change', function(e) {
    if (e.target.name === 'paper') {   // "Custom size" starts from the paper that was chosen
      if (papers[e.target.value]) $form.data('paper', e.target.value);
      else if (e.type === 'change') {
        var size = papers[$form.data('paper')].slice();
        if (field('landscape').val() === '1') size.reverse();
        field('width').val(size[0]);
        field('height').val(size[1]);
      }
    }
    changed = true;
    show_fields();
    show_buttons();
    draw_preview();
  }).submit(function(e) { e.preventDefault(); });

  $('#save').click(function() { save(false); });
  $('#save-as-new').click(function() { save(true); });
  $('#delete').click(function() {
    if (!confirm(<?=json_encode(_('Delete the preset "%s"?'))?>.replace('%s', loaded))) return;
    $.post('pdfformat_edit.php', { action: 'PresetDelete', orig: loaded }, function(r) {
      if (!r.success) { alert(r.error); return; }
      presets.splice(presets.indexOf(find_preset(loaded)), 1);
      loaded = presets.length ? presets[0].name : '';
      fill_menu();
      load(loaded);
      showStatus(r.message);
    }, 'json');
  });

  // PREVIEW
  // Lays out the sample songs as pdfgenerate.php would. The spacing rules come from measuring its PDFs.
  // Lengths are in points, drawn at 2 pixels each so that a browser's minimum text size can't interfere.
  var sample = <?=json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>;
  var PX = 2;
  var MM = 72.27 / 25.4;   // points in a millimetre
  var CJK = /[\u2460-\u2473\u3000-\u30ff\u3400-\u9fff\uf900-\ufaff\uff00-\uffef]/;

  // In: a field's name. Out: its number, kept within the limits while the user is still typing.
  function number(name) {
    var $field = field(name);
    if (!$field.length) return 0;
    var n = parseFloat($field.val()) || 0;
    return $field.is('[min]') ? Math.max(+$field.attr('min'), Math.min(+$field.attr('max'), n)) : n;
  }

  function ticked(name) { return field(name).prop('checked') === true; }

  // In: text. Out: HTML, with Japanese marked so it can have its own size.
  function html(text) {
    return $('<i>').text(text).html().replace(new RegExp(CJK.source + '+', 'g'), '<span class="jp">$&</span>');
  }

  // In: a line of lyrics. Out: the same without [chords] and the [r] or [n] marker, but still indented.
  function without_chords(line) { return line.replace(/\[[^\[]*\]/g, '').trimEnd(); }

  // In: a chord and the lyric under it. Out: the two as one block.
  function chordset(chord, lyric) {
    chord = html(chord).replace(/(^|[^<])(\/[^ <]+)/g, '$1<span class="bass">$2</span>')
      .replace(/([A-G])b/g, '$1<sup>♭</sup>').replace(/#/g, '<sup>♯</sup>').replace(/[0-9]+/g, '<sup>$&</sup>');
    return '<span class="chordset"><b>' + chord + '</b><span>' + (html(lyric) || '&#8203;') + '</span></span>';
  }

  // In: a line of lyrics with [chords]. Out: its HTML. Follows pdfgenerate.php in how much of the lyric goes
  // under each chord, and in keeping the pieces of a word together.
  function chord_line(line) {
    var pieces = [];   // [text, HTML]
    var position = 0;
    var sets = line.split('[');
    function add_text(text) {   // in words and spaces, or Japanese, so that lines can wrap between them
      $.each(text.match(/ +|[^ ]+/g) || [], function(i, word) { pieces.push([word, html(word)]); });
    }
    $.each(sets, function(i, set) {
      var end = set.indexOf(']');
      if (end < 0) { add_text(set); position += set.length; return; }
      var chord = set.slice(0, end) + (i < sets.length - 1 ? ' ' : '');
      var lyric = set.slice(end + 1);
      var cut = lyric.length;
      if (chord.length <= lyric.length) {
        var late = position >= 35;
        for (var covered = 0, at = 0; at < lyric.length; at++) {
          var japanese = CJK.test(lyric[at]);
          covered += japanese ? 1.1 : (late ? 0.8 : 0.5);
          if (covered >= chord.length && (japanese || lyric[at] === ' ')) break;
        }
        cut = late && lyric[at] === ' ' ? at : at + 1;
      }
      var under = lyric.slice(0, cut);
      var next = ((sets[i + 1] || '').split(']')[1] || '')[0];
      var splits_word = lyric && !/ $/.test(lyric) && !CJK.test(lyric.slice(-1)) && next && next !== ' ' && !CJK.test(next);
      if (splits_word && chord.length > lyric.length + 3) under += ' - ';   // a long chord leaves a gap in the word
      pieces.push([lyric.slice(0, cut) || ' ', chordset(chord, under)]);
      add_text(lyric.slice(cut));
      position += lyric.length;
    });
    // Pieces that meet in the middle of a word are kept on one line.
    var groups = [];
    $.each(pieces, function(i, piece) {
      var before = i ? pieces[i - 1][0].slice(-1) : ' ';
      var inside = before !== ' ' && piece[0][0] !== ' ' && !CJK.test(before) && !CJK.test(piece[0][0]);
      if (inside) groups[groups.length - 1].push(piece[1]);
      else groups.push([piece[1]]);
    });
    return groups.map(function(g) { return g.length > 1 ? '<span class="together">' + g.join('') + '</span>' : g[0]; }).join('');
  }

  // In: a part of the song, its HTML, the space above it, a line height if not the form's, and whether it has
  // chords. Out: the paragraph. LaTeX spaces lines from baseline to baseline, while a browser centers each in
  // its own line height, so the margin makes up the difference from the line above.
  var line_above = null;   // what's under its baseline: the browser's space, and the depth of its letters
  function paragraph(part, text, above, lineheight, chords) {
    var hanging = number(part + '_hanging');
    var size = number(part + '_size');
    lineheight = lineheight || number(part + '_lineheight');
    var rise = chords ? 1.5 * lineheight + 0.02 * size + 1 : lineheight / 2 + 0.312 * size;   // from the top to the baseline
    if (line_above) {
      var baselines = chords ? line_above.depth + 1 + 1.7 * lineheight - 0.2916 * size : lineheight;
      above += baselines - line_above.space - rise;
    }
    line_above = { space: lineheight / 2 - 0.312 * size, depth: chords ? 0.3 * lineheight : 0.2 * size };
    return $('<p>').html(text).css({
      fontSize: size * PX,
      lineHeight: lineheight * PX + 'px',
      fontWeight: ticked(part + '_bold') ? 'bold' : 'normal',
      fontStyle: ticked(part + '_italic') ? 'italic' : 'normal',
      marginTop: above * PX,
      paddingLeft: hanging + 'em',
      textIndent: -hanging + 'em'
    });
  }

  // In: text size. Out: the line height LaTeX falls back on where a part's own isn't used.
  function natural_height(size) { return Math.max(15, 0.95 * size + 1); }

  // In: a section's lyrics and the space above it. Out: the section, or nothing if none of its lines are shown.
  function section(lyrics, above) {
    var romaji = field('Romaji').val();
    var only = romaji === 'only' && /\[r\]/i.test(lyrics);
    var extra = number('line_space');
    var after_romaji = true;
    var $section = $('<div class="unbroken">');
    $.each(lyrics.split(/\r?\n/), function(i, line) {
      var is_note = /^\[n\]/i.test(line);
      var is_romaji = /^\[r\]/i.test(line);
      if (is_note ? !ticked('flag_Notes') : is_romaji ? romaji === 'hide' : only) return;
      var gap = above + (is_romaji && !after_romaji ? 0 : extra);   // romaji stays close to its Japanese line
      var plain = is_romaji && romaji === 'chordless';
      var part = is_note ? 'Notes' : plain ? 'Romaji' : 'Lyrics';
      var chords = !is_note && !plain && ticked('flag_Chords');
      var words = is_note ? without_chords(line).trim() : without_chords(line);
      $section.append(paragraph(part, chords ? chord_line(line.replace(/^\[r\]/i, '')) : html(words), gap, 0, chords));
      above = 0;
      after_romaji = is_romaji;
    });
    return $section.children().length ? $section : $();
  }

  function draw_preview() {
    var size = papers[field('paper').val()];
    if (!size) size = [number('width'), number('height')];
    else if (field('landscape').val() === '1') size = size.slice().reverse();
    $('#page').css({
      width: size[0] * MM * PX,
      height: size[1] * MM * PX,
      padding: ['top', 'right', 'bottom', 'left'].map(function(side) { return number(side) * MM * PX + 'px'; }).join(' ')
    });
    draw_column_lines(size);
    var between = field('between').val();
    var lyrics = number('Lyrics_size');
    var chord_height = number('Lyrics_lineheight') - 0.2916 * lyrics;   // from a chord's baseline to its lyric's
    var $text = $('#page-text').empty().toggleClass('color', ticked('flag_UseColor')).css({
      '--chord-height': chord_height * PX + 'px',
      '--chord-top': (1 + 0.1458 * lyrics) * PX + 'px'
    });

    // A flow is text that runs on from column to column, out past the right edge when the page is full.
    function new_flow() {
      return $('<div class="flow">').css({ columnCount: number('NumColumns'), columnGap: number('Gutter') * MM * PX }).appendTo($text);
    }
    var $flow = new_flow();
    var above = 0;   // space waiting to go above whatever comes next
    line_above = null;
    var $block;
    function add($part) { $block.append($part); above = 0; }
    $.each(sample, function(i, song) {
      if (between === 'space') above += i ? number('song_space') : 0;
      else { above = 0; line_above = null; }   // a new column starts at the very top
      if (i && between === 'page') $flow = new_flow();
      var $song = $('<div>').css('break-before', i && between === 'column' ? 'column' : 'auto').appendTo($flow);
      $block = $('<div class="unbroken">').appendTo($song);   // the title stays with the first section
      var numbering = { none: '', basic: (i + 1) + '. ', circle: String.fromCharCode(0x2460 + i) + ' ' }[field('TitleNumbering').val()];
      add(paragraph('Title', html(numbering + song.title + (ticked('flag_TitleWithKey') ? ' [' + song.key + ']' : '')), above, natural_height(number('Title_size')))
        .addClass('title'));

      var where = field('Credit').val();
      var credit = 'By ' + song.composer + (/twoline/.test(where) ? '\n' : '; ') + (song.copyright === 'Public Domain' ? '' : '©') + song.copyright;
      var $credit = function() { return paragraph('Credit', html(credit), above + 10).css('text-align', field('CreditAlign').val()); };
      if (/^before/.test(where)) {
        add($credit());
        above = 10;
      }
      var instruction = field('Instruction').val();
      if (instruction !== 'none') {
        var words = song.instruction.replace(instruction === 'long' ? /[\[\]]/g : /\[[^\[]*\]/g, '');
        if (words) add(paragraph('Instruction', html(words), above, number('Instruction_hanging') ? 0 : natural_height(number('Instruction_size'))).addClass('instruction'));
      }
      $.each(song.order.split(' '), function(i, code) {
        add(section(song.sections[code], above + 10));
        $block = $song;
      });
      if (/^after/.test(where)) {
        add($credit());
        above = 10;
      }
    });
    count_pages();
    fit_preview();
  }

  // In: the paper's width and height in mm. Outlines the columns.
  function draw_column_lines(size) {
    var columns = number('NumColumns');
    var gutter = number('Gutter');
    var width = (size[0] - number('left') - number('right') - gutter * (columns - 1)) / columns;
    var height = size[1] - number('top') - number('bottom');
    var outlines = '';
    for (var c = 0; c < columns; c++) {
      outlines += 'M' + (number('left') + c * (width + gutter)) + ' ' + number('top') + 'h' + width + 'v' + height + 'h' + -width + 'z';
    }
    $('#column-lines').attr('viewBox', '0 0 ' + size.join(' ')).find('path').attr('d', outlines);
  }

  var pages = [];       // for each page: its flow, and how far to slide that flow to the left
  var page_shown = 0;

  function count_pages() {
    var columns = number('NumColumns');
    var gap = number('Gutter') * MM * PX;
    pages = [];
    $('#page-text .flow').show().each(function() {
      var page_width = $(this).width() + gap;
      var columns_used = Math.round((this.scrollWidth + gap) / (page_width / columns));
      for (var p = 0; p < columns_used / columns; p++) pages.push({ $flow: $(this), slide: p * page_width });
    });
    show_page(page_shown < pages.length ? page_shown : 0);
  }
  document.fonts.addEventListener('loadingdone', count_pages);   // the text takes up a different amount of space then

  // In: a page's index in pages; one too low or too high wraps around.
  function show_page(index) {
    page_shown = (index + pages.length) % pages.length;
    var page = pages[page_shown];
    $('#page-text .flow').not(page.$flow).hide();
    page.$flow.show().css('transform', 'translateX(' + -page.slide + 'px)');
    $('#pager').toggle(pages.length > 1);
    $('#page-label').text((page_shown + 1) + ' / ' + pages.length);
  }
  $('#page-prev').click(function() { show_page(page_shown - 1); });
  $('#page-next').click(function() { show_page(page_shown + 1); });

  // Scales the page to the pane's width and the window's height, so all of it can be seen at once.
  function fit_preview() {
    var $page = $('#page');
    var scale = Math.min($('#preview').width() / $page.outerWidth(), Math.max(300, $(window).height() - 215) / $page.outerHeight());
    $page.css('transform', 'scale(' + scale + ')');
    $('#paper').css({ width: $page.outerWidth() * scale, height: $page.outerHeight() * scale });
  }
  $(window).resize(fit_preview);

  // ORDER OF THE PRESETS
  $('#order-list').sortable({ handle: '.drag-handle', axis: 'y' });
  $('#order-dialog').dialog({
    autoOpen: false,
    modal: true,
    width: Math.min(450, $(window).width() - 20),
    buttons: [
      {
        text: <?=json_encode(_('Save'))?>,
        click: function() {
          var names = $('#order-list .order-name').map(function() { return $(this).text(); }).get();
          $(this).dialog('close');
          $.post('pdfformat_edit.php', { action: 'PresetOrder', names: JSON.stringify(names) }, function(r) {
            if (!r.success) { alert(r.error); return; }
            presets = names.map(find_preset);
            fill_menu();
            showStatus(r.message);
          }, 'json');
        }
      },
      {
        text: <?=json_encode(_('Cancel'))?>,
        click: function() { $(this).dialog('close'); }
      }
    ]
  });
  $('#reorder').click(function() {
    $('#order-list').empty();
    $.each(presets, function(i, p) {
      $($('#order-item').html()).appendTo('#order-list').find('.order-name').text(p.name);
    });
    $('#order-dialog').dialog('open');
  });

  window.addEventListener('beforeunload', function(e) {
    if (changed) {
      e.preventDefault();
      return '';
    }
  });

  var asked = <?=json_encode((string)($_GET['name'] ?? ''), JSON_HEX_TAG)?>;
  loaded = find_preset(asked) ? asked : (presets.length ? presets[0].name : '');
  fill_menu();
  load(loaded);
});
</script>
<?php footer(); ?>
