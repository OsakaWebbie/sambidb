<?php
include('functions.php');
include('accesscontrol.php');

$tmppath = '/var/www/tmp/';
$fileroot = CLIENT.'-'.$_SESSION['userid'].'-songs-'.date('His');
$linebreak = (!empty($_GET['pp_crlf']) ? "\r\n" : "\n");

header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: attachment; filename="songs_'.date('Y-m-d').'.txt"');

$steps = explode(',',$_GET['order']);

$sql = "SELECT SongID,OrigTitle,AltTitle,Composer,Copyright,Lyrics FROM song WHERE SongID IN ($sid_list) ORDER BY FIELD(SongID,$sid_list)";
$result = sqlquery_checked($sql);

$songs = array();
$songOf = array();
while ($song = mysqli_fetch_object($result)) {
  if (!isset($_GET['trans'.$song->SongID])) {
    $_GET['trans'.$song->SongID] = 0;
  }
  $songs['s'.$song->SongID.'t'] = output_title($song, $_GET['tt'.$song->SongID] ?? '');
  $songs['s'.$song->SongID.'c'] = ($song->Composer!=''?'By '.$song->Composer:'').(($song->Composer && $song->Copyright)?'; ':'').
      (($song->Copyright!='' && $song->Copyright!='Public Domain')?'©':'').$song->Copyright;
  foreach (get_song_sections($song) as $s) {
    if ($s->id < 1) continue;
    $songs[$s->id] = $s->lyrics;
    $songOf[$s->id] = $song->SongID;
  }
}

$thisslide = $thisstanza = [];
$output = $thistitle = '';
$slidenum = 1; //just in case

foreach ($steps as $step) {
  if (substr($step,0,3)=='br-')  $step = substr($step,3);  // Remove unused break indicator
  // Steps: s123t / s123i / s123c = song 123's title / instructions / credit; a bare number such as
  // 9999 = that SectionID. The "-ch" (chords) suffix doesn't apply here.
  $prev_songid = $songid ?? '';
  if (preg_match('/^s([0-9]+)([tic])/',$step,$matches)) {
    $key = $matches[0];
    $songid = $matches[1];
    $piecetype = $matches[2];
  } elseif (preg_match('/^([0-9]+)/',$step,$matches) && isset($songOf[$matches[1]])) {   // not set = deleted since the layout page loaded
    $key = $matches[1];
    $songid = $songOf[$key];
    $piecetype = 'section';
  } else continue;

  switch(substr($piecetype,0,1)) {
  case 't':
    if (!empty($thistitle) && count($thisslide)) { //New song
      //Dump the last of the previous song plus its credits
      $output .= $thistitle.(empty($_GET['pp_slidenum']) ? '' : ' ['.$slidenum++.'/]').$linebreak.implode($linebreak,$thisslide).$linebreak;
      if (!empty($songs['s'.$prev_songid.'c'])) $output .= "\t\t\t".$songs['s'.$prev_songid.'c'].$linebreak; //uses 3rd outline level
      $thisslide = [];
    }
    $thistitle = $songs[$key];
    $slidenum = 1;
    break;
  case 'i':
    break;
  case 'c':
    break;
  default:  //stanza
    if ($_GET['pp_romaji'] == 'hide' && preg_match('/\n(?!\[r\])/iu',"\n".$songs[$key]) === 0) break; //every line is romaji, so skip whole stanza
    $romajionly = ($_GET['pp_romaji'] == 'only' && stripos($songs[$key],'[r]') !== FALSE); //signal to omit non-romaji lines in this stanza
    $lines = explode("\n",$songs[$key]);
    $thisstanza = [];
    foreach ($lines as $line) {
      if (strtolower(substr($line,0,3)) == '[r]') {  //romaji line
        if ($_GET['pp_romaji'] != 'hide') {
          $thisstanza[] = ($romajionly?'':"\t")."\t".clean_lyrics($line);
        }
      } else { //line is not romaji
        if (!$romajionly) {
          $thisstanza[] = "\t".clean_lyrics($line);
        }
      }
    }
    // end of stanza, so decide if it fits on this slide
    if (count($thisslide) + count($thisstanza) < $_GET['pp_lines']) {
      // This stanza will fit on the same slide
      if (count($thisslide) > 0) $thisslide[] = "\t\t "; //blank line in same size as Romaji
      $thisslide = array_merge($thisslide, $thisstanza);
      $thisstanza = [];
    } else {
      // Output the previous content as a slide and then start fresh with this stanza
      if (!empty($thisslide)) $output .= $thistitle.(empty($_GET['pp_slidenum']) ? '' : ' ['.$slidenum++.'/]').$linebreak.implode($linebreak,$thisslide).$linebreak;
      $thisslide = $thisstanza;
      $thisstanza = [];
    }
  }
}  //end while looping through items to print
//output remaining content
if (!empty($thistitle) && count($thisslide)) {
  $output .= $thistitle.(empty($_GET['pp_slidenum']) ? '' : ' ['.$slidenum.'/]').$linebreak.implode($linebreak,$thisslide).$linebreak;
  if (!empty($songs['s'.$songid.'c'])) $output .= "\t\t\t".$songs['s'.$songid.'c'].$linebreak; //uses 3rd outline level
}

// Insert slides-per-song in output string
if (!empty($_GET['pp_slidenum'])) {
  $slidecount = 1;
  $offset = 0; //only used if we find an irrelevent case of '/]'
  while ($slashpos = strrpos($offset ? substr($output, 0, $offset) : $output, '/]')) {
    $bracketpos = strrpos(substr($output, 0, $slashpos), '[');
    if ($bracketpos === FALSE) break;
    if (!ctype_digit(substr($output, $bracketpos + 1, $slashpos - $bracketpos - 1))) {
      $offset = $slashpos;
      continue;
    }
    $slidenum = substr($output, $bracketpos + 1, $slashpos - $bracketpos - 1);
    if ($slidenum > $slidecount) $slidecount = $slidenum;  //next song
    $output = substr_replace($output, strval($slidecount), $slashpos + 1, 0);
    if ($slidenum == 1) $slidecount = 1;  //finished with song, so reset
  }
}

if (!empty($_GET['pp_ms']))  echo "\xFF\xFE".mb_convert_encoding($output, "UTF-16LE");
else echo $output; //send final product


function clean_lyrics($text) {
  $text = preg_replace('#\[[^\[]*\]#u','',preg_replace('/　+$/u','',rtrim($text)));
  if (!empty($_GET['pp_trim']))  $text = ltrim($text);
  return $text;
}
?>
