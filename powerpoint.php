<?php
include('functions.php');
include('accesscontrol.php');

// Songs as a .pptx that carries content only: two layouts named "Song Title" (also used for cues) and "Lyrics",
// and lines at paragraph levels (1 English, 2 Japanese, 3 romaji, 4 [n] notes, 5 credit) with no formatting of their
// own. The church's Keynote theme (File › Change Theme) or PowerPoint template matches the layouts by
// name and supplies every font, color and position, so a design change never needs a code change here.

$sids = array_filter(array_map('intval', explode(',', $_GET['sid_list'] ?? '')));
$maxlines = intval($_GET['pp_maxlines'] ?? 0);
if ($maxlines < 1) $maxlines = 8;
$slidenum = !empty($_GET['pp_slidenum']);
$hideromaji = ($_GET['pp_romaji'] ?? '') === 'hide';
$titleslide = !empty($_GET['pp_titleslide']);
$shownotes = !empty($_GET['pp_notes']);
$notesinline = ($_GET['pp_notepos'] ?? '') === 'inline';
$credits = !empty($_GET['pp_credits']);
$wide = ($_GET['pp_slideshape'] ?? '') !== '4:3';
// How many characters fit on one line of [n] notes in this church's template (a Japanese one counts as two).
// Only the church's config sets it: it depends on their screen, room and fonts.
$notechars = intval($_SESSION['pp_notechars'] ?? 0);
if ($notechars < 1) $notechars = 65;

$songs = [];
$secById = [];
$songOf = [];
$result = sqlquery_checked("SELECT SongID,OrigTitle,AltTitle,Composer,Copyright,Lyrics FROM song WHERE SongID IN (".implode(',', $sids ?: [0]).")");
while ($song = mysqli_fetch_object($result)) {
  $songs[$song->SongID] = $song;
  foreach (get_song_sections($song) as $s) {
    if ($s->id < 1) continue;
    $secById[$s->id] = $s;
    $songOf[$s->id] = $song->SongID;
  }
}

$cues = array_column(mysqli_fetch_all(sqlquery_checked("SELECT CueID, SlideText FROM cue WHERE SlideText<>''")), 1, 0);   // CueID => text

// The layout as songs, one per title step, each with its sections and cues in order. Steps: s123t / s123i / s123c =
// song 123's title / instructions / credit; c123 = that CueID; a bare number such as 9999 = that SectionID.
// Instructions and the credit step don't apply here (the credit goes on the song's last lyrics slide), nor do the
// "br-" prefix (a PDF column break) and the "-ch" suffix (chords).
$blocks = [];
$block = null;
foreach (explode(',', $_GET['order'] ?? '') as $step) {
  if (str_starts_with($step, 'br-')) $step = substr($step, 3);
  if (preg_match('/^s([0-9]+)t/', $step, $m)) {
    $block = isset($songs[$m[1]]) ? (object)['song' => $songs[$m[1]], 'sections' => []] : null;
    if ($block) $blocks[] = $block;
  } elseif (preg_match('/^([0-9]+)/', $step, $m) && isset($secById[$m[1]])) {   // not set = deleted since the layout page loaded
    if (!$block) {
      $block = (object)['song' => $songs[$songOf[$m[1]]], 'sections' => []];
      $blocks[] = $block;
    }
    $block->sections[] = $secById[$m[1]];
  } elseif (preg_match('/^c([0-9]+)/', $step, $m) && $block && isset($cues[$m[1]])) {   // not set = deleted, or no slide text
    $block->sections[] = (object)['cue' => $cues[$m[1]]];
  }
}

$slides = [];   // each [layout, shapes]: layout 1 = "Song Title", 2 = "Lyrics"
foreach ($blocks as $block) {
  $song = $block->song;
  $choice = $_GET['tt'.$song->SongID] ?? '';

  // Title slide: the layout page's title choice at level 1; with both titles, the translated one at level 2,
  // in parentheses, whichever language is the original.
  if ($titleslide) {
    $titles = ($choice === 'o' || $choice === 'a' || title_combo($song->OrigTitle, $song->AltTitle) === $song->OrigTitle)
        ? [output_title($song, $choice)] : [$song->OrigTitle, '('.$song->AltTitle.')'];
    $paras = '';
    foreach ($titles as $i => $t) $paras .= pptx_para($i + 1, $t);
    $slides[] = [1, pptx_placeholder(2, 'Text Placeholder 1', '<p:ph type="body" idx="1"/>', $paras)];
  }

  // Each section as: its lines [level, text] in order; its [n] notes (scripture, or a "gist" translation)
  // apart, when notes go after all of a slide's lyrics; its size in slide lines (a note counts as the lines
  // it wraps to); and whether it has lyrics. A section left with no lines (all romaji, hidden) drops out.
  // Cues stay among them as they are.
  $secLines = [];
  $lastsec = -1;   // the last one that isn't a cue
  foreach ($block->sections as $s) {
    if (isset($s->cue)) { $secLines[] = $s; continue; }
    $sec = (object)['lines' => [], 'notes' => [], 'size' => 0, 'haslyrics' => false];
    foreach (explode("\n", $s->lyrics) as $line) {
      $text = ltrim(preg_replace('/[\s　]+$/u', '', preg_replace('/\[[^\[]*\]/u', '', $line)));   // chords, [r] and [n] out
      if ($text === '') continue;
      if (preg_match('/^\s*\[n\]/i', $line)) {
        if (!$shownotes) continue;
        if ($notesinline) $sec->lines[] = [4, $text];
        else $sec->notes[] = [4, $text];
        $sec->size += (int)ceil(mb_strwidth($text, 'UTF-8') / $notechars);
        continue;
      }
      if (preg_match('/^\s*\[r\]/i', $line)) {
        if ($hideromaji) continue;
        $level = 3;
      } else {
        // English 1, any other language 2; a section with no language is judged by its text
        $level = ($s->language === 'en' || ($s->language === '' && !contains_cjk($text))) ? 1 : 2;
      }
      $sec->lines[] = [$level, $text];
      $sec->size++;
      $sec->haslyrics = true;
    }
    if ($sec->lines || $sec->notes) {
      $lastsec = count($secLines);
      $secLines[] = $sec;
    }
  }

  $credit = !$credits ? '' : ($song->Composer!=''?'By '.$song->Composer:'').(($song->Composer && $song->Copyright)?'; ':'').
      (($song->Copyright!='' && $song->Copyright!='Public Domain')?'©':'').$song->Copyright;

  // A slide is its sections' lines with a romaji-sized blank line between two sections' lyrics, then any
  // notes kept apart, then (on the song's last lyrics slide) the credit. Sections share a slide while all those
  // lines number no more than $maxlines; a section is never split. A cue is always a slide of its own.
  $pages = [];
  $page = null;
  $lyricpages = 0;
  foreach ($secLines as $i => $sec) {
    if (isset($sec->cue)) {
      if ($page) $pages[] = $page;
      $pages[] = $sec;
      $page = null;
      continue;
    }
    $blank = ($page && $page->haslyrics && $sec->haslyrics) ? 1 : 0;
    $creditline = ($credit !== '' && $i === $lastsec) ? 1 : 0;
    if ($page && $page->size + $blank + $sec->size + $creditline <= $maxlines) {
      if ($blank) $page->lines[] = [3, ''];
      $page->lines = array_merge($page->lines, $sec->lines);
      $page->notes = array_merge($page->notes, $sec->notes);
      $page->size += $blank + $sec->size;
      $page->haslyrics = $page->haslyrics || $sec->haslyrics;
    } else {
      if ($page) $pages[] = $page;
      $page = clone $sec;
      $lyricpages++;
    }
  }
  if ($page) $pages[] = $page;

  $title = output_title($song, $choice);
  $n = 0;   // counts only the lyrics slides
  foreach ($pages as $page) {
    $paras = '';
    if (isset($page->cue)) {   // its lines at level 1, whatever their language, and [n] lines at level 4
      foreach (explode("\n", $page->cue) as $line) {
        $text = jtrim(preg_replace('/^\s*\[n\]/iu', '', $line, 1, $isnote));
        if ($text !== '') $paras .= pptx_para($isnote ? 4 : 1, $text);
      }
      $slides[] = [1, pptx_placeholder(2, 'Text Placeholder 1', '<p:ph type="body" idx="1"/>', $paras)];
      continue;
    }
    $n++;
    foreach (array_merge($page->lines, $page->notes) as [$level, $text]) $paras .= pptx_para($level, $text);
    if ($credit !== '' && $n === $lyricpages) $paras .= pptx_para(5, $credit);
    $slides[] = [2, pptx_placeholder(2, 'Title 1', '<p:ph type="title"/>', pptx_para(1, $title.($slidenum ? ' ['.$n.'/'.$lyricpages.']' : '')))
                   .pptx_placeholder(3, 'Text Placeholder 2', '<p:ph type="body" idx="1"/>', $paras)];
  }
}

// ---- The package ----------------------------------------------------------
// The master and layouts are deliberately plain (white, black, gray italic romaji): slides that still look
// like this show that the theme wasn't applied, or that "Keep your style changes" was left ticked.

$decl = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
$ns = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';
$grp = '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>';
$ct = 'application/vnd.openxmlformats-officedocument.presentationml.';
$runfont = '<a:latin typeface="+mn-lt"/><a:ea typeface="+mn-ea"/><a:cs typeface="+mn-cs"/>';

$theme = $decl.<<<'XML'
<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="SambiDB Plain"><a:themeElements>
<a:clrScheme name="SambiDB Plain"><a:dk1><a:srgbClr val="000000"/></a:dk1><a:lt1><a:srgbClr val="FFFFFF"/></a:lt1><a:dk2><a:srgbClr val="1F1F1F"/></a:dk2><a:lt2><a:srgbClr val="EEEEEE"/></a:lt2><a:accent1><a:srgbClr val="4472C4"/></a:accent1><a:accent2><a:srgbClr val="ED7D31"/></a:accent2><a:accent3><a:srgbClr val="A5A5A5"/></a:accent3><a:accent4><a:srgbClr val="FFC000"/></a:accent4><a:accent5><a:srgbClr val="5B9BD5"/></a:accent5><a:accent6><a:srgbClr val="70AD47"/></a:accent6><a:hlink><a:srgbClr val="0563C1"/></a:hlink><a:folHlink><a:srgbClr val="954F72"/></a:folHlink></a:clrScheme>
<a:fontScheme name="SambiDB Plain"><a:majorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont><a:minorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont></a:fontScheme>
<a:fmtScheme name="SambiDB Plain">
<a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst>
<a:lnStyleLst><a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="12700"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="19050"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst>
<a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst>
<a:bgFillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:bgFillStyleLst>
</a:fmtScheme></a:themeElements><a:objectDefaults/><a:extraClrSchemeLst/></a:theme>
XML;

$master = $decl.<<<XML
<p:sldMaster {$ns}><p:cSld><p:bg><p:bgRef idx="1001"><a:schemeClr val="bg1"/></p:bgRef></p:bg><p:spTree>{$grp}
<p:sp><p:nvSpPr><p:cNvPr id="2" name="Title Placeholder 1"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="title"/></p:nvPr></p:nvSpPr><p:spPr><a:xfrm><a:off x="838200" y="365125"/><a:ext cx="10515600" cy="1325563"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr><p:txBody><a:bodyPr vert="horz" lIns="91440" tIns="45720" rIns="91440" bIns="45720" rtlCol="0" anchor="ctr"><a:normAutofit/></a:bodyPr><a:lstStyle/><a:p><a:r><a:rPr lang="en-US"/><a:t>Title</a:t></a:r></a:p></p:txBody></p:sp>
<p:sp><p:nvSpPr><p:cNvPr id="3" name="Text Placeholder 2"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr><p:spPr><a:xfrm><a:off x="838200" y="1825625"/><a:ext cx="10515600" cy="4351338"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr><p:txBody><a:bodyPr vert="horz" lIns="91440" tIns="45720" rIns="91440" bIns="45720" rtlCol="0"><a:normAutofit/></a:bodyPr><a:lstStyle/><a:p><a:r><a:rPr lang="en-US"/><a:t>English (level 1)</a:t></a:r></a:p><a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US"/><a:t>Japanese (level 2)</a:t></a:r></a:p><a:p><a:pPr lvl="2"/><a:r><a:rPr lang="en-US"/><a:t>Romaji (level 3)</a:t></a:r></a:p><a:p><a:pPr lvl="3"/><a:r><a:rPr lang="en-US"/><a:t>Scripture (level 4)</a:t></a:r></a:p><a:p><a:pPr lvl="4"/><a:r><a:rPr lang="en-US"/><a:t>Credit (level 5)</a:t></a:r></a:p></p:txBody></p:sp>
</p:spTree></p:cSld>
<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>
<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/><p:sldLayoutId id="2147483650" r:id="rId2"/></p:sldLayoutIdLst>
<p:txStyles>
<p:titleStyle><a:lvl1pPr algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:lnSpc><a:spcPct val="90000"/></a:lnSpc><a:spcBef><a:spcPct val="0"/></a:spcBef><a:buNone/><a:defRPr sz="4000" kern="1200"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill><a:latin typeface="+mj-lt"/><a:ea typeface="+mj-ea"/><a:cs typeface="+mj-cs"/></a:defRPr></a:lvl1pPr></p:titleStyle>
<p:bodyStyle>
<a:lvl1pPr marL="0" indent="0" algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:lnSpc><a:spcPct val="100000"/></a:lnSpc><a:spcBef><a:spcPts val="600"/></a:spcBef><a:buNone/><a:defRPr sz="2800" kern="1200"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill>{$runfont}</a:defRPr></a:lvl1pPr>
<a:lvl2pPr marL="0" indent="0" algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:lnSpc><a:spcPct val="90000"/></a:lnSpc><a:spcBef><a:spcPts val="1200"/></a:spcBef><a:buNone/><a:defRPr sz="2800" kern="1200"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill>{$runfont}</a:defRPr></a:lvl2pPr>
<a:lvl3pPr marL="0" indent="0" algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:lnSpc><a:spcPct val="90000"/></a:lnSpc><a:spcBef><a:spcPts val="0"/></a:spcBef><a:buNone/><a:defRPr sz="2000" i="1" kern="1200"><a:solidFill><a:srgbClr val="7F7F7F"/></a:solidFill>{$runfont}</a:defRPr></a:lvl3pPr>
<a:lvl4pPr marL="0" indent="0" algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:lnSpc><a:spcPct val="90000"/></a:lnSpc><a:spcBef><a:spcPts val="600"/></a:spcBef><a:buNone/><a:defRPr sz="1800" i="1" kern="1200"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill>{$runfont}</a:defRPr></a:lvl4pPr>
<a:lvl5pPr marL="0" indent="0" algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:lnSpc><a:spcPct val="90000"/></a:lnSpc><a:spcBef><a:spcPts val="600"/></a:spcBef><a:buNone/><a:defRPr sz="1400" kern="1200"><a:solidFill><a:srgbClr val="7F7F7F"/></a:solidFill>{$runfont}</a:defRPr></a:lvl5pPr>
</p:bodyStyle>
<p:otherStyle><a:defPPr><a:defRPr lang="en-US"/></a:defPPr><a:lvl1pPr marL="0" algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:defRPr sz="1800" kern="1200"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill>{$runfont}</a:defRPr></a:lvl1pPr></p:otherStyle>
</p:txStyles></p:sldMaster>
XML;

// Body only, like the lyrics: each title line at its language's level.
$layoutTitle = $decl.<<<XML
<p:sldLayout {$ns} preserve="1"><p:cSld name="Song Title"><p:spTree>{$grp}
<p:sp><p:nvSpPr><p:cNvPr id="2" name="Text Placeholder 1"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr><p:spPr><a:xfrm><a:off x="1524000" y="1709739"/><a:ext cx="9144000" cy="3438525"/></a:xfrm></p:spPr><p:txBody><a:bodyPr anchor="ctr"><a:normAutofit/></a:bodyPr><a:lstStyle><a:lvl1pPr algn="ctr"><a:spcBef><a:spcPts val="1200"/></a:spcBef><a:defRPr sz="4000"/></a:lvl1pPr><a:lvl2pPr algn="ctr"><a:spcBef><a:spcPts val="1200"/></a:spcBef><a:defRPr sz="4000"/></a:lvl2pPr><a:lvl4pPr algn="ctr"><a:spcBef><a:spcPts val="1200"/></a:spcBef><a:defRPr sz="2400"/></a:lvl4pPr></a:lstStyle><a:p><a:r><a:rPr lang="en-US"/><a:t>Title (level 1)</a:t></a:r></a:p><a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US"/><a:t>(Translated title) (level 2)</a:t></a:r></a:p><a:p><a:pPr lvl="3"/><a:r><a:rPr lang="en-US"/><a:t>Extra information for a cue (level 4)</a:t></a:r></a:p></p:txBody></p:sp>
</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>
XML;

$layoutLyrics = $decl.<<<XML
<p:sldLayout {$ns} type="tx" preserve="1"><p:cSld name="Lyrics"><p:spTree>{$grp}
<p:sp><p:nvSpPr><p:cNvPr id="2" name="Title 1"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="title"/></p:nvPr></p:nvSpPr><p:spPr><a:xfrm><a:off x="457200" y="6035040"/><a:ext cx="7315200" cy="640080"/></a:xfrm></p:spPr><p:txBody><a:bodyPr anchor="ctr"><a:normAutofit/></a:bodyPr><a:lstStyle><a:lvl1pPr><a:defRPr sz="1600"/></a:lvl1pPr></a:lstStyle><a:p><a:r><a:rPr lang="en-US"/><a:t>Song title</a:t></a:r></a:p></p:txBody></p:sp>
<p:sp><p:nvSpPr><p:cNvPr id="3" name="Text Placeholder 2"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr><p:spPr><a:xfrm><a:off x="838200" y="365125"/><a:ext cx="10515600" cy="5486400"/></a:xfrm></p:spPr><p:txBody><a:bodyPr><a:normAutofit/></a:bodyPr><a:lstStyle/><a:p><a:r><a:rPr lang="en-US"/><a:t>English (level 1)</a:t></a:r></a:p><a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US"/><a:t>Japanese (level 2)</a:t></a:r></a:p><a:p><a:pPr lvl="2"/><a:r><a:rPr lang="en-US"/><a:t>Romaji (level 3)</a:t></a:r></a:p><a:p><a:pPr lvl="3"/><a:r><a:rPr lang="en-US"/><a:t>Scripture (level 4)</a:t></a:r></a:p><a:p><a:pPr lvl="4"/><a:r><a:rPr lang="en-US"/><a:t>Credit (level 5)</a:t></a:r></a:p></p:txBody></p:sp>
</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>
XML;

// On a 4:3 slide, the same plain master and layouts scaled to fit, as PowerPoint itself scales a 16:9 design
// applied to a 4:3 deck: x positions, widths, font sizes and spacing × 0.75, so lines wrap no more than on 16:9.
$fit43 = fn($xml) => $wide ? $xml : preg_replace_callback('/(<a:off x="|<a:ext cx="| sz="|<a:spcPts val=")(\d+)/', fn($m) => $m[1].(int)round($m[2] * 0.75), $xml);

$ctSlides = $sldIds = '';
$presRels = [['rId1', 'slideMaster', 'slideMasters/slideMaster1.xml'], ['rId2', 'presProps', 'presProps.xml'],
             ['rId3', 'viewProps', 'viewProps.xml'], ['rId4', 'theme', 'theme/theme1.xml'], ['rId5', 'tableStyles', 'tableStyles.xml']];
for ($i = 1; $i <= count($slides); $i++) {
  $ctSlides .= '<Override PartName="/ppt/slides/slide'.$i.'.xml" ContentType="'.$ct.'slide+xml"/>';
  $sldIds .= '<p:sldId id="'.(255 + $i).'" r:id="rId'.(100 + $i).'"/>';
  $presRels[] = ['rId'.(100 + $i), 'slide', 'slides/slide'.$i.'.xml'];
}
$now = gmdate('Y-m-d\TH:i:s\Z');
$layoutRels = pptx_rels([['rId1', 'slideMaster', '../slideMasters/slideMaster1.xml']]);

// [Content_Types].xml goes first in the zip.
$parts = [
  '[Content_Types].xml' => $decl.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
      '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
      '<Default Extension="xml" ContentType="application/xml"/>'.
      '<Override PartName="/ppt/presentation.xml" ContentType="'.$ct.'presentation.main+xml"/>'.
      '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="'.$ct.'slideMaster+xml"/>'.
      '<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="'.$ct.'slideLayout+xml"/>'.
      '<Override PartName="/ppt/slideLayouts/slideLayout2.xml" ContentType="'.$ct.'slideLayout+xml"/>'.
      '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'.
      '<Override PartName="/ppt/presProps.xml" ContentType="'.$ct.'presProps+xml"/>'.
      '<Override PartName="/ppt/viewProps.xml" ContentType="'.$ct.'viewProps+xml"/>'.
      '<Override PartName="/ppt/tableStyles.xml" ContentType="'.$ct.'tableStyles+xml"/>'.
      $ctSlides.
      '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'.
      '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'.
      '</Types>',
  '_rels/.rels' => pptx_rels([['rId1', 'officeDocument', 'ppt/presentation.xml'],
      ['rId2', 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'],
      ['rId3', 'extended-properties', 'docProps/app.xml']]),
  'docProps/core.xml' => $decl.'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'.
      '<dc:title>Songs</dc:title><dc:creator>SambiDB</dc:creator>'.
      '<dcterms:created xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:modified></cp:coreProperties>',
  'docProps/app.xml' => $decl.'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>SambiDB</Application><Slides>'.count($slides).'</Slides></Properties>',
  'ppt/presentation.xml' => $decl.'<p:presentation '.$ns.' saveSubsetFonts="1">'.
      '<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>'.
      ($sldIds !== '' ? '<p:sldIdLst>'.$sldIds.'</p:sldIdLst>' : '').
      ($wide ? '<p:sldSz cx="12192000" cy="6858000"/>' : '<p:sldSz cx="9144000" cy="6858000" type="screen4x3"/>').
      '<p:notesSz cx="6858000" cy="9144000"/></p:presentation>',
  'ppt/_rels/presentation.xml.rels' => pptx_rels($presRels),
  'ppt/presProps.xml' => $decl.'<p:presentationPr '.$ns.'/>',
  'ppt/viewProps.xml' => $decl.'<p:viewPr '.$ns.'><p:normalViewPr><p:restoredLeft sz="15620"/><p:restoredTop sz="94660"/></p:normalViewPr><p:gridSpacing cx="76200" cy="76200"/></p:viewPr>',
  'ppt/tableStyles.xml' => $decl.'<a:tblStyleLst xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" def="{5C22544A-7EE6-4342-B048-85BDC9FD1C3A}"/>',
  'ppt/theme/theme1.xml' => $theme,
  'ppt/slideMasters/slideMaster1.xml' => $fit43($master),
  'ppt/slideMasters/_rels/slideMaster1.xml.rels' => pptx_rels([['rId1', 'slideLayout', '../slideLayouts/slideLayout1.xml'],
      ['rId2', 'slideLayout', '../slideLayouts/slideLayout2.xml'], ['rId3', 'theme', '../theme/theme1.xml']]),
  'ppt/slideLayouts/slideLayout1.xml' => $fit43($layoutTitle),
  'ppt/slideLayouts/_rels/slideLayout1.xml.rels' => $layoutRels,
  'ppt/slideLayouts/slideLayout2.xml' => $fit43($layoutLyrics),
  'ppt/slideLayouts/_rels/slideLayout2.xml.rels' => $layoutRels,
];
foreach ($slides as $i => [$layout, $shapes]) {
  $parts['ppt/slides/slide'.($i + 1).'.xml'] = $decl.'<p:sld '.$ns.'><p:cSld><p:spTree>'.$grp.$shapes.'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>';
  $parts['ppt/slides/_rels/slide'.($i + 1).'.xml.rels'] = pptx_rels([['rId1', 'slideLayout', '../slideLayouts/slideLayout'.$layout.'.xml']]);
}

// Built in full before any header goes out, so a failure shows as an error page, not as a broken .pptx.
$tmp = tempnam(sys_get_temp_dir(), 'pptx');
if ($tmp === false) fail('powerpoint.php: tempnam() failed in '.sys_get_temp_dir());
$zip = new ZipArchive();
if (($err = $zip->open($tmp, ZipArchive::OVERWRITE)) !== true) {
  unlink($tmp);
  fail("powerpoint.php: ZipArchive::open() returned error $err for $tmp");
}
foreach ($parts as $name => $xml) $zip->addFromString($name, $xml);
if (!$zip->close()) {
  unlink($tmp);
  fail('powerpoint.php: ZipArchive::close() failed for '.$tmp);
}

header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
header('Content-Disposition: attachment; filename="songs_'.date('Y-m-d').'.pptx"');
header('Content-Length: '.filesize($tmp));
readfile($tmp);
unlink($tmp);


// One paragraph at a body level (1-5) with nothing but a language tag; empty text = an empty line.
function pptx_para($level, $text) {
  $ppr = $level > 1 ? '<a:pPr lvl="'.($level - 1).'"/>' : '';
  $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);   // not allowed in XML
  if ($text === '') return '<a:p>'.$ppr.'<a:endParaRPr lang="en-US"/></a:p>';
  $lang = contains_cjk($text) ? 'lang="ja-JP" altLang="en-US"' : 'lang="en-US"';
  return '<a:p>'.$ppr.'<a:r><a:rPr '.$lang.'/><a:t>'.htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</a:t></a:r></a:p>';
}

// A placeholder with no position or formatting of its own, so it takes everything from its layout.
function pptx_placeholder($id, $name, $ph, $paras) {
  return '<p:sp><p:nvSpPr><p:cNvPr id="'.$id.'" name="'.$name.'"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr>'.$ph.'</p:nvPr></p:nvSpPr>'.
         '<p:spPr/><p:txBody><a:bodyPr/><a:lstStyle/>'.$paras.'</p:txBody></p:sp>';
}

// [[Id, type, target], ...] -> a .rels part. A type that isn't a full URL is an officeDocument relationship.
function pptx_rels($rels) {
  $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
  foreach ($rels as [$id, $type, $target])
    $xml .= '<Relationship Id="'.$id.'" Type="'.(str_starts_with($type, 'http') ? $type : 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type).'" Target="'.$target.'"/>';
  return $xml.'</Relationships>';
}
