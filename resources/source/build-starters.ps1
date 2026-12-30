# Builds the SambiDB slide starters in public/resources/ (the folder above this one):
#   SambiDB-starter-16x9.pptx, SambiDB-starter-4x3.pptx                  for PowerPoint
#   SambiDB-starter-keynote-16x9.pptx, SambiDB-starter-keynote-4x3.pptx  for Keynote (saved there as a theme)
# Each has the same two layouts and placeholders as the .pptx that powerpoint.php generates -- keep the two
# in step -- with a styled theme, master and layouts, and the sample slides in starter-sample.txt.
# PowerPoint (COM) then saves each file once so it is PowerPoint-native. Windows only; needs PowerPoint.
#   powershell -ExecutionPolicy Bypass -File build-starters.ps1
# Kept ASCII-only: Windows PowerShell 5.1 misreads non-ASCII in a BOM-less script, which is also why the
# Japanese sample text lives in starter-sample.txt.
param([string]$OutDir = (Join-Path $PSScriptRoot '..'))
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$OutDir = [System.IO.Path]::GetFullPath($OutDir)

# Per variant: slide width, side margin and hanging indent (EMU), font, body level sizes (pt), footer and
# title-slide sizes (levels 1, 2 and 4), and each body level's spacing as @(line spacing %, space before pt, space after pt).
# Each lyric line is a paragraph, so line spacing is the space inside a wrapped line and space before is
# the space between lines: tighter inside, so a wrapped line reads as one.
$variants = @(
  @{ Name = '16x9'; Label = '16:9'; W = 12192000; Margin = 457200; Hang = 457200; Font = 'Arial'
     Size = @(30, 30, 22, 20, 16); Footer = 16; TitleSize = @(48, 44, 28)
     Space = @(@(90, 10, 0), @(100, 12, 0), @(90, 0, 0), @(90, 18, 0), @(90, 24, 0)) },
  @{ Name = '4x3'; Label = '4:3'; W = 9144000; Margin = 365760; Hang = 365760; Font = 'Arial'
     Size = @(24, 24, 18, 16, 13); Footer = 13; TitleSize = @(40, 36, 24)
     Space = @(@(90, 8, 0), @(100, 10, 0), @(90, 0, 0), @(90, 16, 0), @(90, 22, 0)) },
  # Keynote adds space under Japanese lines. Yasuyo's theme (her Keynote test file) counters it with 0.7
  # lines on Japanese and nothing above romaji; the gap between Japanese/romaji pairs is split between space
  # before the Japanese and after the romaji, so Japanese lines without romaji are spaced too.
  @{ Name = 'keynote-16x9'; Label = 'Keynote 16:9'; W = 12192000; Margin = 457200; Hang = 457200; Font = 'Helvetica Neue'
     Size = @(30, 30, 22, 20, 16); Footer = 16; TitleSize = @(48, 44, 28)
     Space = @(@(90, 10, 0), @(70, 8, 0), @(100, 0, 8), @(90, 18, 0), @(90, 24, 0)) },
  @{ Name = 'keynote-4x3'; Label = 'Keynote 4:3'; W = 9144000; Margin = 365760; Hang = 365760; Font = 'Helvetica Neue'
     Size = @(24, 24, 18, 16, 13); Footer = 13; TitleSize = @(40, 36, 24)
     Space = @(@(90, 8, 0), @(70, 6, 0), @(100, 0, 6), @(90, 16, 0), @(90, 22, 0)) }
)
$H = 6858000
# Body levels: 1 English, 2 Japanese, 3 romaji, 4 notes, 5 composer/copyright
$COLOR  = @('<a:schemeClr val="tx1"/>', '<a:schemeClr val="tx1"/>', '<a:srgbClr val="F6E0A2"/>', '<a:srgbClr val="A9CCE3"/>', '<a:srgbClr val="FF8A80"/>')
$ITALIC = @(0, 0, 1, 1, 0)

$DECL = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
$NS   = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"'
$GRP  = '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
$REL  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/'
$CT   = 'application/vnd.openxmlformats-officedocument.presentationml.'
$RUNFONT = '<a:latin typeface="+mn-lt"/><a:ea typeface="+mn-ea"/><a:cs typeface="+mn-cs"/>'
# The same Unicode ranges as contains_cjk() in functions.php, by block name
$CJK  = '[\p{IsHangulJamo}\p{IsCJKSymbolsandPunctuation}\p{IsHiragana}\p{IsKatakana}\p{IsHangulCompatibilityJamo}' +
        '\p{IsCJKUnifiedIdeographsExtensionA}\p{IsCJKUnifiedIdeographs}\p{IsHangulSyllables}\p{IsCJKCompatibilityIdeographs}\p{IsHalfwidthandFullwidthForms}]'

# ---- Sample slides from starter-sample.txt ----
# T alone = a title slide, whose body lines follow; S<tab>title = a lyrics slide; leading tabs = level
# (one tab = level 1); ---3 = an empty level-3 line (the blank line between two sections).
$slides = New-Object System.Collections.Generic.List[object]
$cur = $null
foreach ($line in (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'starter-sample.txt') -Encoding UTF8)) {
  if ($line -eq '' -or $line.StartsWith('#')) { continue }
  if ($line -eq 'T') {
    $cur = [pscustomobject]@{ Layout = 1; Title = ''; Paras = (New-Object System.Collections.Generic.List[object]) }
    $slides.Add($cur)
  } elseif ($line -match '^S\t(.*)$') {
    $cur = [pscustomobject]@{ Layout = 2; Title = $Matches[1]; Paras = (New-Object System.Collections.Generic.List[object]) }
    $slides.Add($cur)
  } elseif ($null -eq $cur) {
    throw "starter-sample.txt: a body line comes before any T or S line: $line"
  } elseif ($line -match '^---([1-9])$') {
    $cur.Paras.Add([pscustomobject]@{ Level = [int]$Matches[1] - 1; Text = '' })
  } elseif ($line -match '^(\t+)(.*)$') {
    $cur.Paras.Add([pscustomobject]@{ Level = $Matches[1].Length - 1; Text = $Matches[2].Trim() })
  } else {
    throw "starter-sample.txt: unrecognized line: $line"
  }
}

# ---- XML helpers ----
# Text + level (0-based) -> one <a:p> with only a language tag; empty text = an empty line at that level.
function Para([string]$text, [int]$lvl) {
  $ppr = if ($lvl -gt 0) { '<a:pPr lvl="' + $lvl + '"/>' } else { '' }
  if ($text -eq '') { return '<a:p>' + $ppr + '<a:endParaRPr lang="en-US"/></a:p>' }
  $lang = if ($text -match $CJK) { 'lang="ja-JP" altLang="en-US"' } else { 'lang="en-US"' }
  '<a:p>' + $ppr + '<a:r><a:rPr ' + $lang + '/><a:t>' + [System.Security.SecurityElement]::Escape($text) + '</a:t></a:r></a:p>'
}

# A slide placeholder with no position or formatting of its own, so it takes everything from its layout.
function Placeholder([int]$id, [string]$name, [string]$ph, [string]$paras) {
  '<p:sp><p:nvSpPr><p:cNvPr id="' + $id + '" name="' + $name + '"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr>' + $ph + '</p:nvPr></p:nvSpPr><p:spPr/><p:txBody><a:bodyPr/><a:lstStyle/>' + $paras + '</p:txBody></p:sp>'
}

# @(@(Id, type, target), ...) -> a .rels part; a type that isn't a full URL is an officeDocument relationship.
function Rels($list) {
  $xml = $DECL + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
  foreach ($r in $list) {
    $type = if ($r[1].StartsWith('http')) { $r[1] } else { $REL + $r[1] }
    $xml += '<Relationship Id="' + $r[0] + '" Type="' + $type + '" Target="' + $r[2] + '"/>'
  }
  $xml + '</Relationships>'
}

# Position + size -> <a:xfrm>
function Xfrm($x, $y, $cx, $cy) { '<a:xfrm><a:off x="' + $x + '" y="' + $y + '"/><a:ext cx="' + $cx + '" cy="' + $cy + '"/></a:xfrm>' }

# One level's paragraph properties -> <a:lvlNpPr>
function LvlPr($n, $marL, $indent, $algn, $space, $sz, $color, $italic, $bold) {
  '<a:lvl' + $n + 'pPr marL="' + $marL + '" indent="' + $indent + '" algn="' + $algn + '" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1">' +
  '<a:lnSpc><a:spcPct val="' + ($space[0] * 1000) + '"/></a:lnSpc><a:spcBef><a:spcPts val="' + ($space[1] * 100) + '"/></a:spcBef>' +
  '<a:spcAft><a:spcPts val="' + ($space[2] * 100) + '"/></a:spcAft><a:buNone/>' +
  '<a:defRPr sz="' + ($sz * 100) + '" b="' + $bold + '" i="' + $italic + '" kern="1200"><a:solidFill>' + $color + '</a:solidFill>' + $RUNFONT + '</a:defRPr></a:lvl' + $n + 'pPr>'
}

# Sample body text for a placeholder: the five level names.
$SAMPLE = '<a:p><a:r><a:rPr lang="en-US"/><a:t>English (level 1)</a:t></a:r></a:p><a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US"/><a:t>Japanese (level 2)</a:t></a:r></a:p><a:p><a:pPr lvl="2"/><a:r><a:rPr lang="en-US"/><a:t>Romaji (level 3)</a:t></a:r></a:p><a:p><a:pPr lvl="3"/><a:r><a:rPr lang="en-US"/><a:t>Notes (level 4)</a:t></a:r></a:p><a:p><a:pPr lvl="4"/><a:r><a:rPr lang="en-US"/><a:t>Credit (level 5)</a:t></a:r></a:p>'

# ---- One variant -> every part of its package, [Content_Types].xml first ----
function New-Package($v) {
  $W = $v.W; $m = $v.Margin
  $body   = Xfrm $m 320040 ($W - 2 * $m) 5623560
  $footer = Xfrm $m 6035040 ($W - 2 * $m) 594360
  $title  = Xfrm (2 * $m) 1371600 ($W - 4 * $m) 4114800

  $theme = $DECL + '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="SambiDB Starter"><a:themeElements>' +
    '<a:clrScheme name="SambiDB Starter"><a:dk1><a:srgbClr val="000000"/></a:dk1><a:lt1><a:srgbClr val="FFFFFF"/></a:lt1><a:dk2><a:srgbClr val="004466"/></a:dk2><a:lt2><a:srgbClr val="E7E6E6"/></a:lt2>' +
    '<a:accent1><a:srgbClr val="F6E0A2"/></a:accent1><a:accent2><a:srgbClr val="A9CCE3"/></a:accent2><a:accent3><a:srgbClr val="FF8A80"/></a:accent3><a:accent4><a:srgbClr val="FFC000"/></a:accent4><a:accent5><a:srgbClr val="5B9BD5"/></a:accent5><a:accent6><a:srgbClr val="70AD47"/></a:accent6>' +
    '<a:hlink><a:srgbClr val="9DC3E6"/></a:hlink><a:folHlink><a:srgbClr val="C9A0DC"/></a:folHlink></a:clrScheme>' +
    '<a:fontScheme name="SambiDB Starter"><a:majorFont><a:latin typeface="' + $v.Font + '"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont><a:minorFont><a:latin typeface="' + $v.Font + '"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont></a:fontScheme>' +
    '<a:fmtScheme name="SambiDB Starter"><a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst>' +
    '<a:lnStyleLst><a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="12700"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="19050"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst>' +
    '<a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst>' +
    '<a:bgFillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:bgFillStyleLst>' +
    '</a:fmtScheme></a:themeElements><a:objectDefaults/><a:extraClrSchemeLst/></a:theme>'

  # Levels 1-2 hang: the first line starts at the margin and a wrapped line is indented.
  $levels = ''
  for ($i = 0; $i -lt 5; $i++) {
    $marL = if ($i -lt 2) { $v.Hang } else { 0 }
    $levels += LvlPr ($i + 1) $marL (-$marL) 'l' $v.Space[$i] $v.Size[$i] $COLOR[$i] $ITALIC[$i] 0
  }

  $master = $DECL + '<p:sldMaster ' + $NS + '><p:cSld><p:bg><p:bgPr><a:gradFill rotWithShape="1"><a:gsLst>' +
    '<a:gs pos="0"><a:srgbClr val="000000"/></a:gs><a:gs pos="30000"><a:srgbClr val="000000"/></a:gs><a:gs pos="100000"><a:srgbClr val="004466"/></a:gs>' +
    '</a:gsLst><a:lin ang="5400000" scaled="0"/></a:gradFill><a:effectLst/></p:bgPr></p:bg><p:spTree>' + $GRP +
    '<p:sp><p:nvSpPr><p:cNvPr id="2" name="Title Placeholder 1"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="title"/></p:nvPr></p:nvSpPr><p:spPr>' + $footer + '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>' +
    '<p:txBody><a:bodyPr vert="horz" lIns="91440" tIns="45720" rIns="91440" bIns="45720" rtlCol="0" anchor="ctr"><a:normAutofit/></a:bodyPr><a:lstStyle/><a:p><a:r><a:rPr lang="en-US"/><a:t>Song title</a:t></a:r></a:p></p:txBody></p:sp>' +
    '<p:sp><p:nvSpPr><p:cNvPr id="3" name="Text Placeholder 2"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr><p:spPr>' + $body + '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>' +
    '<p:txBody><a:bodyPr vert="horz" lIns="91440" tIns="45720" rIns="91440" bIns="45720" rtlCol="0"><a:normAutofit/></a:bodyPr><a:lstStyle/>' + $SAMPLE + '</p:txBody></p:sp>' +
    '</p:spTree></p:cSld>' +
    '<p:clrMap bg1="dk1" tx1="lt1" bg2="dk2" tx2="lt2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>' +
    '<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/><p:sldLayoutId id="2147483650" r:id="rId2"/></p:sldLayoutIdLst><p:txStyles>' +
    '<p:titleStyle>' + (LvlPr 1 0 0 'l' @(100, 0, 0) $v.Footer '<a:schemeClr val="tx1"/>' 0 0).Replace($RUNFONT, '<a:latin typeface="+mj-lt"/><a:ea typeface="+mj-ea"/><a:cs typeface="+mj-cs"/>') + '</p:titleStyle>' +
    '<p:bodyStyle>' + $levels + '</p:bodyStyle>' +
    '<p:otherStyle><a:defPPr><a:defRPr lang="en-US"/></a:defPPr><a:lvl1pPr marL="0" algn="l" rtl="0" eaLnBrk="1" latinLnBrk="0" hangingPunct="1"><a:defRPr sz="1800" kern="1200"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill>' + $RUNFONT + '</a:defRPr></a:lvl1pPr></p:otherStyle>' +
    '</p:txStyles></p:sldMaster>'

  # Song Title: body only, centered (and not hanging). Cues (prayer etc.) use it too, with extra information at level 4.
  $titleLevels = (LvlPr 1 0 0 'ctr' @(100, 12, 0) $v.TitleSize[0] '<a:schemeClr val="tx1"/>' 0 1) +
                 (LvlPr 2 0 0 'ctr' @(100, 12, 0) $v.TitleSize[1] '<a:schemeClr val="tx1"/>' 0 1) +
                 (LvlPr 4 0 0 'ctr' @(100, 18, 0) $v.TitleSize[2] $COLOR[3] $ITALIC[3] 0)
  $layoutTitle = $DECL + '<p:sldLayout ' + $NS + ' preserve="1"><p:cSld name="Song Title"><p:spTree>' + $GRP +
    '<p:sp><p:nvSpPr><p:cNvPr id="2" name="Text Placeholder 1"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr><p:spPr>' + $title + '</p:spPr>' +
    '<p:txBody><a:bodyPr anchor="ctr"><a:normAutofit/></a:bodyPr><a:lstStyle>' + $titleLevels + '</a:lstStyle>' +
    '<a:p><a:r><a:rPr lang="en-US"/><a:t>Title (level 1)</a:t></a:r></a:p><a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US"/><a:t>(Translated title) (level 2)</a:t></a:r></a:p><a:p><a:pPr lvl="3"/><a:r><a:rPr lang="en-US"/><a:t>Extra information for a cue (level 4)</a:t></a:r></a:p></p:txBody></p:sp>' +
    '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>'

  # Lyrics: the body fills the slide from the top; the song title is a small footer.
  $layoutLyrics = $DECL + '<p:sldLayout ' + $NS + ' type="tx" preserve="1"><p:cSld name="Lyrics"><p:spTree>' + $GRP +
    '<p:sp><p:nvSpPr><p:cNvPr id="2" name="Title 1"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="title"/></p:nvPr></p:nvSpPr><p:spPr>' + $footer + '</p:spPr>' +
    '<p:txBody><a:bodyPr anchor="ctr"><a:normAutofit/></a:bodyPr><a:lstStyle/><a:p><a:r><a:rPr lang="en-US"/><a:t>Song title</a:t></a:r></a:p></p:txBody></p:sp>' +
    '<p:sp><p:nvSpPr><p:cNvPr id="3" name="Text Placeholder 2"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr><p:spPr>' + $body + '</p:spPr>' +
    '<p:txBody><a:bodyPr><a:normAutofit/></a:bodyPr><a:lstStyle/>' + $SAMPLE + '</p:txBody></p:sp>' +
    '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>'

  # Sample slides, and the per-slide parts of the package that list them
  $n = $slides.Count
  $ctSlides = ''; $sldIds = ''
  $presRels = @(@('rId1', 'slideMaster', 'slideMasters/slideMaster1.xml'), @('rId2', 'presProps', 'presProps.xml'),
                @('rId3', 'viewProps', 'viewProps.xml'), @('rId4', 'theme', 'theme/theme1.xml'), @('rId5', 'tableStyles', 'tableStyles.xml'))
  for ($i = 1; $i -le $n; $i++) {
    $ctSlides += '<Override PartName="/ppt/slides/slide' + $i + '.xml" ContentType="' + $CT + 'slide+xml"/>'
    $sldIds   += '<p:sldId id="' + (255 + $i) + '" r:id="rId' + (100 + $i) + '"/>'
    $presRels += ,@(('rId' + (100 + $i)), 'slide', ('slides/slide' + $i + '.xml'))
  }
  $sldSz = if ($W -eq 12192000) { '<p:sldSz cx="12192000" cy="6858000"/>' } else { '<p:sldSz cx="' + $W + '" cy="' + $H + '" type="screen4x3"/>' }
  $now = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')

  $parts = [ordered]@{
    '[Content_Types].xml' = $DECL + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
      '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' +
      '<Default Extension="xml" ContentType="application/xml"/>' +
      '<Override PartName="/ppt/presentation.xml" ContentType="' + $CT + 'presentation.main+xml"/>' +
      '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="' + $CT + 'slideMaster+xml"/>' +
      '<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="' + $CT + 'slideLayout+xml"/>' +
      '<Override PartName="/ppt/slideLayouts/slideLayout2.xml" ContentType="' + $CT + 'slideLayout+xml"/>' +
      '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>' +
      '<Override PartName="/ppt/presProps.xml" ContentType="' + $CT + 'presProps+xml"/>' +
      '<Override PartName="/ppt/viewProps.xml" ContentType="' + $CT + 'viewProps+xml"/>' +
      '<Override PartName="/ppt/tableStyles.xml" ContentType="' + $CT + 'tableStyles+xml"/>' + $ctSlides +
      '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>' +
      '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>'
    '_rels/.rels' = Rels @(@('rId1', 'officeDocument', 'ppt/presentation.xml'),
      @('rId2', 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'),
      @('rId3', 'extended-properties', 'docProps/app.xml'))
    'docProps/core.xml' = $DECL + '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' +
      '<dc:title>SambiDB starter theme (' + $v.Label + ')</dc:title><dc:creator>SambiDB</dc:creator>' +
      '<dcterms:created xsi:type="dcterms:W3CDTF">' + $now + '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' + $now + '</dcterms:modified></cp:coreProperties>'
    'docProps/app.xml' = $DECL + '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>SambiDB</Application><Slides>' + $n + '</Slides></Properties>'
    'ppt/presentation.xml' = $DECL + '<p:presentation ' + $NS + ' saveSubsetFonts="1"><p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>' +
      '<p:sldIdLst>' + $sldIds + '</p:sldIdLst>' + $sldSz + '<p:notesSz cx="6858000" cy="9144000"/></p:presentation>'
    'ppt/_rels/presentation.xml.rels' = Rels $presRels
    'ppt/presProps.xml' = $DECL + '<p:presentationPr ' + $NS + '/>'
    'ppt/viewProps.xml' = $DECL + '<p:viewPr ' + $NS + '><p:normalViewPr><p:restoredLeft sz="15620"/><p:restoredTop sz="94660"/></p:normalViewPr><p:gridSpacing cx="76200" cy="76200"/></p:viewPr>'
    'ppt/tableStyles.xml' = $DECL + '<a:tblStyleLst xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" def="{5C22544A-7EE6-4342-B048-85BDC9FD1C3A}"/>'
    'ppt/theme/theme1.xml' = $theme
    'ppt/slideMasters/slideMaster1.xml' = $master
    'ppt/slideMasters/_rels/slideMaster1.xml.rels' = Rels @(@('rId1', 'slideLayout', '../slideLayouts/slideLayout1.xml'),
      @('rId2', 'slideLayout', '../slideLayouts/slideLayout2.xml'), @('rId3', 'theme', '../theme/theme1.xml'))
    'ppt/slideLayouts/slideLayout1.xml' = $layoutTitle
    'ppt/slideLayouts/_rels/slideLayout1.xml.rels' = Rels @(,@('rId1', 'slideMaster', '../slideMasters/slideMaster1.xml'))
    'ppt/slideLayouts/slideLayout2.xml' = $layoutLyrics
    'ppt/slideLayouts/_rels/slideLayout2.xml.rels' = Rels @(,@('rId1', 'slideMaster', '../slideMasters/slideMaster1.xml'))
  }
  for ($i = 1; $i -le $n; $i++) {
    $s = $slides[$i - 1]
    $paras = ($s.Paras | ForEach-Object { Para $_.Text $_.Level }) -join ''
    if ($s.Layout -eq 1) {
      $shapes = Placeholder 2 'Text Placeholder 1' '<p:ph type="body" idx="1"/>' $paras
    } else {
      $shapes = (Placeholder 2 'Title 1' '<p:ph type="title"/>' (Para $s.Title 0)) + (Placeholder 3 'Text Placeholder 2' '<p:ph type="body" idx="1"/>' $paras)
    }
    $parts["ppt/slides/slide$i.xml"] = $DECL + '<p:sld ' + $NS + '><p:cSld><p:spTree>' + $GRP + $shapes + '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>'
    $parts["ppt/slides/_rels/slide$i.xml.rels"] = Rels @(,@('rId1', 'slideLayout', ('../slideLayouts/slideLayout' + $s.Layout + '.xml')))
  }
  $parts
}

# ---- Write each variant's zip, then have PowerPoint save it ----
$utf8 = New-Object System.Text.UTF8Encoding($false)
$app = New-Object -ComObject PowerPoint.Application
try {
  foreach ($v in $variants) {
    $parts = New-Package $v
    foreach ($name in $parts.Keys) {
      try { [void]([xml]$parts[$name]) } catch { throw "Malformed XML in ${name} ($($v.Name)): $($_.Exception.Message)" }
    }
    $tmp = Join-Path $env:TEMP "sambidb-starter-$($v.Name).pptx"
    if (Test-Path -LiteralPath $tmp) { Remove-Item -LiteralPath $tmp }
    $zip = [System.IO.Compression.ZipFile]::Open($tmp, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
      foreach ($name in $parts.Keys) {
        $w = New-Object System.IO.StreamWriter($zip.CreateEntry($name, [System.IO.Compression.CompressionLevel]::Optimal).Open(), $utf8)
        $w.Write($parts[$name]); $w.Dispose()
      }
    } finally { $zip.Dispose() }

    $out = Join-Path $OutDir "SambiDB-starter-$($v.Name).pptx"
    $p = $app.Presentations.Open($tmp, 0, 0, 0)
    try {
      if (Test-Path -LiteralPath $out) { Remove-Item -LiteralPath $out }
      $p.SaveAs($out, 24)   # ppSaveAsOpenXMLPresentation
    } finally { $p.Close() }
    Remove-Item -LiteralPath $tmp
    "Wrote $out"
  }
} finally {
  if ($app.Presentations.Count -eq 0) { $app.Quit() }
}
