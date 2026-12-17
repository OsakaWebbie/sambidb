<?php
$notearray[] = array("C","Db","D","Eb","E","F","F#","G","Ab","A","Bb","B");
$notearray[] = array("Db","D","Eb","E","F","Gb","G","Ab","A","Bb","B","C");
$notearray[] = array("D","D#","E","F","F#","G","G#","A","A#","B","C","C#");
$notearray[] = array("Eb","E","F","Gb","G","Ab","A","Bb","B","C","Db","D");
$notearray[] = array("E","F","F#","G","G#","A","A#","B","C","C#","D","D#");
$notearray[] = array("F","Gb","G","Ab","A","Bb","B","C","Db","D","Eb","E");
$notearray[] = array("F#","G","G#","A","A#","B","C","C#","D","D#","E","E#");
$notearray[] = array("G","G#","A","A#","B","C","C#","D","D#","E","F","F#");
$notearray[] = array("Ab","A","Bb","B","C","Db","D","Eb","E","F","Gb","G");
$notearray[] = array("A","A#","B","C","C#","D","D#","E","F","F#","G","G#");
$notearray[] = array("Bb","B","C","Db","D","Eb","E","F","Gb","G","Ab","A");
$notearray[] = array("B","C","C#","D","D#","E","F","F#","G","G#","A","A#");
$keyarray = array("C"=>0,"Db"=>1,"D"=>2,"Eb"=>3,"E"=>4,"F"=>5,"F#"=>6,"G"=>7,"Ab"=>8,"A"=>9,"Bb"=>10,"B"=>11,
"Am"=>0,"Bbm"=>1,"Bm"=>2,"Cm"=>3,"C#m"=>4,"Dm"=>5,"D#m"=>6,"Em"=>7,"Fm"=>8,"F#m"=>9,"Gm"=>10,"G#m"=>11,
/* Spellings $notearray never outputs, so that a song stored in one of them can still be read. */
"C#"=>1,"D#"=>3,"Gb"=>6,"G#"=>8,"A#"=>10,
"Dbm"=>4,"Ebm"=>6,"Gbm"=>9,"Abm"=>11,"A#m"=>1);
/* Every way a single note can be written, as a pitch class. */
$pitchclass = array("C"=>0,"B#"=>0,"C#"=>1,"Db"=>1,"D"=>2,"D#"=>3,"Eb"=>3,"E"=>4,"Fb"=>4,
"E#"=>5,"F"=>5,"F#"=>6,"Gb"=>6,"G"=>7,"G#"=>8,"Ab"=>8,"A"=>9,"A#"=>10,"Bb"=>10,"B"=>11,"Cb"=>11);

/* function transpose() transposes a string of chords and/or bass notes */
/* $input cannot have any letters or numbers unrelated to the chord or note, but punctuation is allowed */
/* $keystr can only be A-G followed by possibly # or b and possibly "m" for minor */
/* $offset is an integer, normally from -6 to +6 */
function transpose($input,$key,$offset) {
  global $notearray, $keyarray;
  if ($offset == 0) return $input;
  if (!isset($keyarray[$key])) return $input;  //nothing we can transpose from, so leave it alone
  $ch = str_split($input);
  $keynum = $tempkeynum = $keyarray[$key];  //integer value for key
  /* Bass notes should be based on the key signature of the chord, not the song, if possible - $tempkeynum is for that. */
  $output = "";
  $expectbassnote = FALSE;
  $cnt = count($ch);
  for ($i=0; $i<$cnt; $i++) {
    if (strpos("ABCDEFG",$ch[$i])!==FALSE) {  //new note or chord
      $note = $ch[$i];
      if (($i+1)<$cnt && strpos("#b",$ch[$i+1])!==FALSE) {  //sharp or flat
        $note .= $ch[++$i];
      }
      if (!$expectbassnote) {  //it's a new chord
        $tempkey = $note;
        if (($i+1<$cnt && $ch[$i+1]=="m") && ($i+2==$cnt || $ch[$i+2]!=="a")) {  //minor
          $tempkey .= $ch[$i+1];
        }
        $tempkeynum = (array_key_exists($tempkey,$keyarray) ? $keyarray[$tempkey] : $keynum);
        $output .= shift_note($note,$keynum,$offset);
      } else {  //additional note (bass, etc.)
        $output .= shift_note($note,$tempkeynum,$offset);
        $expectbassnote = FALSE;  //go back to mode of assuming a letter is a new chord
      }
    } else {
      $output .= $ch[$i];
      if ($ch[$i]=="/") $expectbassnote = TRUE;
    }
  }
  return $output;
}

/* One note moved $offset semitones and spelled for the destination key. Works from pitch class
   rather than the note's position in $notearray, so a note spelled outside the song's key (an Eb
   in a G song) transposes correctly instead of coming out "??". */
function shift_note($note,$keynum,$offset) {
  global $notearray, $pitchclass;
  if (!isset($pitchclass[$note])) return "??";
  $degree = (($pitchclass[$note] - $keynum) % 12 + 12) % 12;
  return $notearray[(($keynum + $offset) % 12 + 12) % 12][$degree];
}

/* The A-G[#b][m] part of a SongKey field, or '' if it is not a key transpose() can work from. */
function base_key($songkey) {
  global $keyarray;
  $key = preg_replace('/^([A-G][#b]?m?).*$/','$1',trim($songkey));
  return isset($keyarray[$key]) ? $key : '';
}

/* Whether a run of letters (and #) reads as chord names: "C", "Bbmaj", "F#m", "Esus", "CD". */
function is_chord_word($w) {
  return (bool)preg_match('/^(?:[A-G][#b]?(?:maj|min|aug|dim|sus|add|alt|m|M)*)+$/',$w);
}

/* Sets aside the words in one chord bracket's text that transpose() would wrongly change: a word
   with a capital A-G that does not read as chords ("End", "Coda", the typo "Gmj7"), or a dotted
   abbreviation ("N.C.", "D.S."). Everything else - parentheses, "/B", "or", arrows, Japanese - is
   safe, since transpose() only touches capital A-G. Each word becomes \x01n\x02, which transpose()
   passes through untouched; $words gets the originals, in order. */
function mask_non_chords($text,&$words) {
  $words = array();
  return preg_replace_callback('/[A-Za-z](?:\.[A-Za-z])+\.?|[A-Za-z#]+/', function($m) use (&$words) {
    $w = $m[0];
    if (!preg_match('/[A-G]/',$w)) return $w;
    if (strpos($w,'.') === false && is_chord_word($w)) return $w;
    $words[] = $w;
    return "\x01".(count($words)-1)."\x02";
  }, $text);
}

/* transpose() for one chord bracket's text, leaving the words mask_non_chords() finds as they are:
   "(C)" -> "(D)", "End: D" -> "End: E". */
function transpose_chord_text($text,$key,$offset) {
  $out = transpose(mask_non_chords($text,$words),$key,$offset);
  return preg_replace_callback('/\x01(\d+)\x02/', fn($m) => $words[$m[1]], $out);
}

/* Transposes every chord in a block of lyrics, leaving the words, the [r] romaji markers and [n] notes
   lines (which never have chords) alone. */
function transpose_lyrics($text,$key,$offset) {
  if ($offset == 0) return $text;
  $chord = fn($m) => preg_match('/^[rR]$/',$m[1]) ? $m[0] : '['.transpose_chord_text($m[1],$key,$offset).']';
  return preg_replace_callback('/^(?!\h*\[n\]).+$/imu',
    fn($line) => preg_replace_callback('/\[([^\]]*)\]/u', $chord, $line[0]), $text);
}

/* The chord brackets in a block of lyrics, [n] notes lines aside, that hold words transpose_chord_text()
   leaves alone, each once. */
function chord_brackets_with_words($text) {
  $list = array();
  preg_match_all('/\[([^\]]*)\]/u',preg_replace('/^\h*\[n\].*$/imu','',$text),$found);
  foreach ($found[1] as $c) {
    if (preg_match('/^[rR]$/',$c)) continue;
    mask_non_chords($c,$words);
    if ($words) $list[] = $c;
  }
  return array_values(array_unique($list));
}

/* Transposition targets offered in the UI: the spellings $notearray actually emits, matching the
   modality of the key being transposed from. */
function key_choices($minor) {
  return $minor ? array("Am","Bbm","Bm","Cm","C#m","Dm","D#m","Em","Fm","F#m","Gm","G#m")
                : array("C","Db","D","Eb","E","F","F#","G","Ab","A","Bb","B");
}

/* Every key spelling the app accepts, mapped to the one key_choices() offers for that pitch and
   modality, so a song stored as "C#" or "A#m" lands on "Db" / "Bbm" in the UI. */
function key_canonical() {
  global $keyarray;
  $map = array();
  foreach (array(false, true) as $minor)
    foreach (key_choices($minor) as $k) $map[$k] = $k;
  foreach ($keyarray as $k => $v) {
    if (isset($map[$k])) continue;
    foreach (key_choices(substr($k, -1) === 'm') as $c)
      if ($keyarray[$c] === $v) { $map[$k] = $c; break; }
  }
  return $map;
}
?>
