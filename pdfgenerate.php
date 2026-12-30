<?php
include('functions.php');
include('accesscontrol.php');
include('transpose.php');

$tmppath = '/var/www/tmp/';
$fileroot = CLIENT.'-'.$_SESSION['userid'].'-songs-'.date('His');

$sql = "SELECT * FROM pdfformat WHERE FormatName='".mysqli_real_escape_string($db,$_GET['formatname'])."'";
$result = sqlquery_checked($sql);
if (mysqli_num_rows($result) < 1) die("Format specs not found in database.");
$format = mysqli_fetch_object($result);

$steps = explode(',',$_GET['order']);
$shownotes = !empty($_GET['notes']);

$sql = "SELECT SongID,OrigTitle,AltTitle,Composer,Copyright,SongKey,Lyrics,".
"Instruction,Pattern FROM song WHERE SongID IN ($sid_list) ORDER BY FIELD(SongID,$sid_list)";
$result = sqlquery_checked($sql);

$songs = array();
$songOf = array();
$shift = array();   // SongID => semitones to move its chords: transpose minus capo
while ($song = mysqli_fetch_object($result)) {
  if (!isset($_GET['trans'.$song->SongID])) {
    $_GET['trans'.$song->SongID] = 0;
  }
  // A capo writes the chords that many semitones lower: the guitarist plays those shapes and the
  // song still sounds in its (transposed) key.
  $trans = (int)$_GET['trans'.$song->SongID];
  $capo = base_key($song->SongKey) === '' ? 0 : max(0, min(7, (int)($_GET['capo'.$song->SongID] ?? 0)));
  $shift[$song->SongID] = $trans - $capo;
  // Title key: the sounding key, or with a capo, the chord shapes and the fret ("D, capo 3").
  $titlekey = '';
  if (!empty($_GET['tkey']) && preg_match('/^[A-G]/',$song->SongKey)) {
    $titlekey = str_replace('#','\\Sharp{}',str_replace('b','\\Flat{}',transpose($song->SongKey,preg_replace('/^([A-G][#b]?m?).*$/',
        "$1",$song->SongKey),$trans - $capo)));
    if ($capo) $titlekey = sprintf(_('%1$s, capo %2$d'), $titlekey, $capo);
    $titlekey = ' ['.escape_most($titlekey).']';
  }
  $songs['s'.$song->SongID.'t'] = escape_all(output_title($song, $_GET['tt'.$song->SongID] ?? '')) . $titlekey;
  $songs['s'.$song->SongID.'i'] = ($_GET['ilong'] ? escape_all(mb_ereg_replace('\[|]','',$song->Instruction)) :
  escape_all(mb_ereg_replace('\[[^\[]*\]','',$song->Instruction)));
  $songs['s'.$song->SongID.'c'] = ($song->Composer!='' ? 'By '.escape_all($song->Composer) : '').
  (($song->Composer && $song->Copyright) ? ($_GET['copy2']?'\\\\*\n':'; ') : '').
  (($song->Copyright!='' && $song->Copyright!='Public Domain') ? '©' : '').escape_all($song->Copyright);
  $songs['s'.$song->SongID.'k'] = preg_replace('/^([A-G][#b]?m?).*$/','$1',$song->SongKey);
  foreach (get_song_sections($song) as $s) {
    if ($s->id < 1) continue;
    $songs[$s->id] = $s->lyrics;
    $songOf[$s->id] = $song->SongID;   // for transposing a section's chords with its own song
  }
}

$cues = array_column(mysqli_fetch_all(sqlquery_checked("SELECT CueID, Name FROM cue")), 1, 0);   // CueID => name

/* PREP TO MAKE THINGS EASIER TO READ */
list($lyricsize,$lyricleading) = explode(',',$format->LyricsSizeSpace,2);

/* ALL OUTPUT FROM NOW GOES INTO THE FILE */

ob_start();
echo "\xEF\xBB\xBF";  //UTF-8 Byte Order Mark
?>
\documentclass{ujarticle}
\usepackage[<?=$_GET['papersize'] ? $_GET['papersize'].'paper'.
substr($format->LayoutParams,strpos($format->LayoutParams,',',
strrpos($format->LayoutParams,'paper'))) : $format->LayoutParams?>]{geometry}
<?php if ($format->NumColumns > 1) echo "\usepackage{multicol}\n"; ?>
\usepackage{needspace}
\usepackage{hanging}
\usepackage{color}
\usepackage{ulem}
\usepackage[T1]{fontenc}
\usepackage{sourcesanspro}

\newcommand\Sharp{\ensuremath{^{\sharp}}}
\newcommand\Flat{\ensuremath{^{\flat}}}
\newcommand\Bass[1]{{<?=!empty($_GET['color'])?'\color[rgb]{1,0.5,0.9}':''?>{\kern -0.05ex/\kern -0.1ex}#1}}
\newcommand\Sup[1]{\textsuperscript{#1}}
<?php // The indent has to be global: TeX applies it when the paragraph ends, which is after this group has closed. ?>
\newcommand{\songtitle}[1]{\pagebreak[2]{\color<?=!empty($_GET['color'])?'[rgb]{0,0.3,0.8}':'{black}'?>%
  \fontsize{<?=str_replace(',','}{',$format->TitleSizeSpace)?>}\selectfont<?=$format->TitleStyle?><?php
  if ($format->TitleHanging!='') echo '\hangpara{'.$format->TitleHanging.'}{1}\global\hangindent=\hangindent'; ?>#1<?php
  echo str_repeat('}',substr_count($format->TitleStyle,'{')); ?>}\\}
\newcommand{\instr}[1]{%
  \nopagebreak[4]{<?=!empty($_GET['color'])?'\color[rgb]{0,0.5,0}':''?>%
  \fontsize{<?=str_replace(',','}{',$format->InstructionSizeSpace)?>}\selectfont<?php
  if ($format->InstructionHanging!='') echo '\begin{hangparas}{'.$format->InstructionHanging.'}{1}'; ?>
<?=$format->InstructionStyle?>{#1}<?php echo str_repeat('}',substr_count($format->InstructionStyle,'{')); ?>
<?=($format->InstructionHanging!='')?'\\end{hangparas}':''?>}\\}

\newcommand{\credit}[1]{%
  \nopagebreak[4]\begin{flush<?=$format->CreditAlign?>}%
  \fontsize{<?=str_replace(',','}{',$format->CreditSizeSpace)?>}\selectfont<?php
  if ($format->CreditHanging!='') echo '\\begin{hangparas}{'.$format->CreditHanging.'}{1}';
  ?><?=$format->CreditStyle?>#1<?php echo str_repeat('}',substr_count($format->CreditStyle,'{')); ?><?php
  if ($format->CreditHanging!='') echo '\\end{hangparas}'; ?>\end{flush<?=$format->CreditAlign?>}}

\newcommand{\chord}[1]{%
    \fontsize{<?=str_replace(',','}{',$format->LyricsSizeSpace)?>}\selectfont%
    \textcolor<?=!empty($_GET['color'])?'[rgb]{1,0,0}':'{black}'?>{\textbf{#1}}}
\newcommand{\lyric}[1]{\fontsize{<?=$lyricsize.'}{'.$lyricleading?>}\selectfont\textcolor{black}{#1}}
\newcommand{\romaji}[1]{\begingroup\fontsize{<?=str_replace(',','}{',$format->RomajiSizeSpace)?>}\selectfont
  <?=$format->RomajiStyle?>{#1}<?php echo str_repeat('}',substr_count($format->RomajiStyle,'{')); ?>\endgroup}
<?php // A note is a paragraph, not a sung line: no hanging indent. It has to be cancelled after the
      // paragraph starts, because that is when the stanza's hangparas sets it. ?>
\newcommand{\notes}[1]{\begingroup\fontsize{<?=str_replace(',','}{',$format->NotesSizeSpace)?>}\selectfont
  \leavevmode\hangindent=0pt\relax <?=$format->NotesStyle?>{#1}<?php echo str_repeat('}',substr_count($format->NotesStyle,'{')); ?>\endgroup}
<?php // Looks like instructions, but goes in a stanza, for a section's spacing and page breaks. ?>
\newcommand{\cue}[1]{\begingroup\leavevmode<?=!empty($_GET['color'])?'\color[rgb]{0,0.5,0}':''?>%
  \fontsize{<?=str_replace(',','}{',$format->InstructionSizeSpace)?>}\selectfont
  <?=$format->InstructionStyle?>{#1}<?php echo str_repeat('}',substr_count($format->InstructionStyle,'{')); ?>\endgroup}
\newcommand{\chordset}[2]{%
   {\begin{tabular}[b]{@{}l@{}}\chord{#1}\\[-0.6ex]\lyric{#2}\end{tabular}}}

\newenvironment{stanza}
{
  \vspace{1em}
  \setlength{\parskip}{<?=$format->LyricsParskip?>}
<?php if ($format->LyricsHanging!='') echo "  \\begin{hangparas}{".$format->LyricsHanging."}{1}\n"; ?>
  \fontsize{<?=$lyricsize.'}{'.$lyricleading?>}\selectfont
}
{
<?php if ($format->LyricsHanging!='') echo "  \\end{hangparas}\n"; ?>
\pagebreak[1]
}            

\newenvironment{stanza-chords}
{
  \vspace{1em}
  \setlength{\parskip}{<?=$format->LyricsParskip?>}
<?php if ($format->LyricsHanging!='') echo "  \\begin{hangparas}{".$format->LyricsHanging."}{1}\n"; ?>
  \fontsize{<?=$lyricsize.'}{'.$lyricleading?>}\selectfont
}
{
<?php if ($format->LyricsHanging!='') echo "  \\end{hangparas}\n"; ?>
\pagebreak[1]
}            

\begin{document}

\sffamily
\gtfamily
\raggedright
\raggedbottom
\clubpenalty=10000
\widowpenalty=10000
\pagestyle{empty}
<?php if ($format->NumColumns > 1) {
  echo "\\raggedcolumns\n\\setlength{\\columnsep}{".($format->Gutter)."mm}\n";
  echo "\\begin{multicols*}{".$format->NumColumns."}\n";
}  ?>

<?php
$songnum = 1;
$numbertext = '';
foreach ($steps as $step) {
  if (substr($step,0,3)=='br-') {
    echo ($format->NumColumns>1) ? "\\columnbreak\n" : "\\newpage\n";
    $step = substr($step,3);
  }
  // Steps: s123t / s123i / s123c = song 123's title / instructions / credit; c123 = that CueID; a bare number such
  // as 9999 = that SectionID. Optional "br-" prefix = column/page break before; "-ch" suffix = with chords.
  if (preg_match('/^c([0-9]+)/',$step,$matches)) {
    if (isset($cues[$matches[1]])) echo "\\begin{stanza}\n\\cue{".escape_all($cues[$matches[1]])."\\par}\n\\end{stanza}\n\n";
    continue;
  }
  if (preg_match('/^s([0-9]+)([tic])/',$step,$matches)) {
    $key = $matches[0];
    $songid = $matches[1];
    $piecetype = $matches[2];
  } elseif (preg_match('/^([0-9]+)/',$step,$matches) && isset($songOf[$matches[1]])) {   // not set = deleted since the layout page loaded
    $key = $matches[1];
    $songid = $songOf[$key];
    $piecetype = 'section';
  } else continue;
  $printchords = strpos($step,'-ch')!==FALSE;
  
  switch(substr($piecetype,0,1)) {
  case 't':
    if ($songnum>1) echo $format->BetweenSongs;
    if ($_GET['tnum']=='circle') $numbertext = '\symbol{"24'.dechex(95+$songnum).'} ';
    elseif ($_GET['tnum']=='basic') $numbertext = $songnum . '. ';
    echo "\\songtitle{".$numbertext.$songs[$key]."}\n\n";
    $songnum++;
    break;
  case 'i':
    echo "\\instr{".preg_replace("~\r\n|\n|\r~","\\\\\\\\*\n",$songs[$key])."}\n\n"; //yes, eight slashes become two!
    break;
  case 'c':
    echo "\\credit{".$songs[$key]."}\n\n";
    break;
  default:  //assume to be a stanza
    $stanza = $songs[$key];
    $lines = explode("\n",$stanza);
    $noteLines = preg_grep('/^\s*\[n\]/i',$lines);
    if ($noteLines && !$shownotes) {  //what's left can start or end on a blank line, or be nothing
      $stanza = preg_replace('/^\s*\n|\s+$/u','',implode("\n",array_diff_key($lines,$noteLines)));
      if ($stanza === '') break;
      $lines = explode("\n",$stanza);
    }
    if ($_GET['romaji'] == 'hide' && preg_match('/\n(?!\[r\])/iu',"\n".$stanza) === 0) break; //every line is romaji, so skip whole stanza
    $romajionly = ($_GET['romaji'] == 'only' && stripos($stanza,'[r]') !== FALSE); //signal to omit non-romaji lines in this stanza
    $thislineromaji = TRUE; //illogical perhaps, but it guarantees normal line spacing if the first line is romaji
    echo "\\begin{stanza".($printchords?"-chords":"")."}\n";
    $firstline = true;
    foreach ($lines as $line) {
      if (rtrim($line) === '') {  //blank line inside a section (song.php renders it as .smallspace)
        //a bare \par is a no-op in vertical mode, so give TeX an empty box to make a real line
        if (!$romajionly) echo "\\mbox{}\\par\n";
        continue;
      }
      if (preg_match('/^\s*\[n\]/i',$line)) {  //notes: shown whatever the romaji setting, and never with chords
        $thislineromaji = FALSE;
        if (!$firstline) echo '\\nopagebreak[4]';
        else $firstline = false;
        echo '\\notes{'.escape_all(trim(preg_replace('#\[[^\[]*\]#','',$line)))."\\par}\n";
        continue;
      }
      if (strtolower(substr($line,0,3)) == '[r]') {  //romaji line
        // DO SPECIAL STUFF TO FORMAT OR OMIT ROMAJI
        if ($_GET['romaji'] == 'hide') {
          continue;
        } else { //we show the romaji line
          if (!$thislineromaji) {
            echo '\\nopagebreak[4]\\vspace{-\\parskip}\\nopagebreak[4]';  //romaji after non-romaji, so nullify the parskip space
          } else {
            echo '\\nopagebreak[3]';  //not following a non-romaji line, so relax the rule a bit
          }
          $thislineromaji = TRUE;
          $line = substr($line,3);
        }
      } else { //line is not romaji
        if ($romajionly) continue;
        $thislineromaji = FALSE;
        if (!$firstline) echo '\\nopagebreak[4]';
        else $firstline = false;
      }
      if ($printchords && !($thislineromaji && $_GET['romaji']=='chordless')) { //we will print any chords on this line
        $chordsets = explode('[',rtrim($line));
        $lastset = count($chordsets)-1;
        $insideword = false;
        $linepos = 0;  //lyric characters so far on this line
        foreach ($chordsets as $cs_index => $chordset) {
          if (strpos($chordset,']')===false) {  //plain lyrics at beginning of line
            echo str_replace(' ','\\ ',escape_most($chordset));
            $linepos += mb_strlen($chordset);
            $lastchar = mb_substr($chordset,mb_strlen($chordset)-1,1);
            $insideword = ($lastchar!='' && $lastchar!=' ' && !contains_cjk($lastchar));  //Latin character, not space
          } else {  //expecting chord + closing bracket + lyric
            $clpair = explode(']',$chordset);  //chord is #0, lyric is #1
            if ($cs_index < $lastset) $clpair[0] .= ' ';
            $lyriccounter = 0.0;
            $chordsize = strlen($clpair[0]);
            $lyricsize = mb_strlen($clpair[1]);
            if ($insideword && mb_substr($clpair[1],0,1) != ' ') {  //this spot is the middle of a word
              echo '\\nolinebreak[4]';  //discourage linebreak in middle of word
            } elseif ($cs_index > 1) {  //if not the beginning of the line
              echo '\\linebreak[0]';  //I don't actually know why this is needed, but without it crazy things happen
            }
            if ($chordsize > $lyricsize) {  //the whole lyric will be inside the chordset
              //chord is extra long and the next chord splits the word: hyphenate the gap (roman characters only)
              $last = mb_substr($clpair[1],-1);
              $next = ($cs_index < $lastset) ? mb_substr(explode(']',$chordsets[$cs_index+1],2)[1] ?? '',0,1) : '';
              if (($chordsize > $lyricsize+3) && $last!='' && $last!=' ' && !contains_cjk($last)
              && $next!='' && $next!=' ' && !contains_cjk($next))
                  $clpair[1] .= ' - ';
              echo makechordset(transpose_chord_text($clpair[0],$songs['s'.$songid.'k'],$shift[$songid]), $clpair[1], $thislineromaji);
            } else {  //might be able to leave some of the lyric outside the chordset (to allow wrapping)
              //Past the 35th character, where a narrow layout might wrap the line, a box takes less Latin text
              //and leaves the space it is cut at outside, so the line can break there. Before it, gaps cost
              //more than they buy, since no sane layout wraps that early.
              $late = ($linepos >= 35);
              for ($charindex=0; $charindex < $lyricsize; $charindex++)  {
                $char = mb_substr($clpair[1], $charindex, 1);
                if (contains_cjk($char)) {  //Japanese character
                  $lyriccounter += 1.1;  //adjust this value to balance between allowing wrapping and avoiding unneeded spacing
                  if ($lyriccounter >= $chordsize) break;
                } else {  //Latin character
                  $lyriccounter += $late ? 0.8 : 0.5;  //adjust these values to balance between allowing wrapping and avoiding unneeded spacing
                  if ($lyriccounter >= $chordsize && $char == ' ') break;
                }
              } //end of for loop to choose what goes inside chordset
              $cut = ($late && $charindex < $lyricsize && $char == ' ') ? $charindex : $charindex+1;
              echo makechordset(transpose_chord_text($clpair[0],$songs['s'.$songid.'k'],$shift[$songid]),
                  mb_substr($clpair[1],0,$cut),$thislineromaji) . str_replace(' ','\\ ',escape_most(mb_substr($clpair[1],$cut)));
              $insideword = (!contains_cjk($chordset) && rtrim($chordset) === $chordset);
            } //end of if/else re: relative length of chord and lyric
            $linepos += $lyricsize;
          }
        }
        echo "\\par\n";
      } else {
        //simply remove all chords. Romaji gets its own style only in the mode where it never has chords;
        //otherwise it is full size, like any line that can carry chords.
        if ($thislineromaji && $_GET['romaji'] == 'chordless') echo '\\romaji{'.str_replace(' ','\\ ',escape_braces(escape_most(preg_replace('#\[[^\[]*\]#','',rtrim($line)))))."\\par}\n";
        else echo str_replace(' ','\\ ',escape_braces(escape_most(preg_replace('#\[[^\[]*\]#','',rtrim($line)))))."\\par\n";
      }
    }
    echo '\\end{stanza'.($printchords?'-chords':'')."}\n\n";
  }
}  //end while looping through items to print

if ($format->NumColumns > 1)  echo "\\end{multicols}\n";
echo "\\end{document}\n";

// upLaTeX sets curly quotes in the Japanese font, full-width ("It’ s"); TeX's own quotes look right.
$tex = strtr(ob_get_contents(), ['’' => "'", 'ʼ' => "'", '‘' => '`', '“' => '\textquotedblleft{}', '”' => '\textquotedblright{}']);
file_put_contents($tmppath.$fileroot.'.tex',$tex) or die('Failed to write to '.$tmppath.$fileroot.'.tex');
ob_end_clean();

// RUN TEX COMMANDS TO MAKE PDF

if (is_file("/usr/bin/uplatex")) {
  $commandpath = "/usr/bin/";
} elseif (is_file("/usr/local/bin/uplatex")) {
  $commandpath = "/usr/local/bin/";
} else {
  die("Error: cannot find needed commands (uplatex and dvipdfmx) in /usr/bin/ or /usr/local/bin/.");
}
exec("cd $tmppath;{$commandpath}uplatex -interaction=batchmode --output-directory=$tmppath $fileroot 2>&1", $output, $return);
if (!is_file("$tmppath$fileroot.dvi")) {
  $loglines = explode("\n", (string)@file_get_contents("$tmppath$fileroot.log"));
  $detail = implode("\n", $output)."\n\n--- log tail ---\n".implode("\n", array_slice($loglines, -40));
  die('<h3 style="color:darkred;margin-bottom:2em">'._('Failed to create the PDF. Please send the following text to the developer.').
      "</h3>Error processing '$tmppath$fileroot.tex':<br /><br /><pre>".htmlspecialchars($detail, ENT_QUOTES, mb_internal_encoding())."</pre>");
}
//unlink("$tmppath$fileroot.tex");
$output = array();
exec("cd $tmppath;{$commandpath}dvipdfmx $fileroot 2>&1", $output, $return);
//unlink("$tmppath$fileroot.dvi");
if (!is_file("$tmppath$fileroot.pdf")) {
  die('<h3 style="color:darkred;margin-bottom:2em">'._('Failed to create the PDF. Please send the following text to the developer.').
      "</h3>Error processing '$tmppath$fileroot.dvi':<br /><br /><pre>".htmlspecialchars(implode("\n", $output), ENT_QUOTES, mb_internal_encoding())."</pre>");
}

// DELIVER PDF CONTENT TO BROWSER
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="songs_'.date('Y-m-d').'.pdf"');
header('Content-Transfer-Encoding: binary');
@readfile("$tmppath$fileroot.pdf");

function escape_most($data) {
  $search_array = array('#','$','%','&','~','_','^');
  $replace_array = array('\\#','\\$','\\%','\\&','\\~{}','\\_','\\^{}');
  return str_replace($search_array, $replace_array, $data);
}
function escape_braces($data) {
    return str_replace('{','\\{',str_replace('}','\\}',$data));
}
function escape_backslash($data) {
    return str_replace('\\','\\textbackslash{}',$data);
}
function escape_all($data) {
    return escape_most(escape_braces($data));
}

function makechordset($chord,$lyric,$romaji=FALSE) {
  $chord = preg_replace('@(/)([^ \]]+)@','\\Bass{$2}',$chord);
  $chord = str_replace('#','\\Sharp{}',$chord);
  // A "b" is a flat in chord letters ("Bb", "Ebm") or on its own ("7b9"), not in a word ("bridge").
  $chord = preg_replace_callback('/[A-Za-z]+/',
    fn($m) => ($m[0] === 'b' || is_chord_word($m[0])) ? str_replace('b','\\Flat{}',$m[0]) : $m[0], $chord);
  $chord = preg_replace('/([0-9]+)/','\\Sup{$1}',$chord);
  $chord = escape_most($chord);
  $lyric = str_replace(' ','\\ ',escape_braces(escape_most($lyric)));
  return('\\chordset{'.$chord.'}{'.$lyric.'}');
}

?>
