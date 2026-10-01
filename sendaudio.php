<?php
session_start();

// The only bit from functions.php that I need here
$hostarray = explode(".",$_SERVER['HTTP_HOST']);
define('CLIENT',$hostarray[0]);
define('CLIENT_PATH',"/var/www/sambidb/client/".CLIENT);

/* Eventually I should figure out how to use this, but I don't know how */
//$okplaces = array ("song.php", "edit.php");
//if (!in_array($_SERVER['referer'],$okplaces)) die("You can't call this directly.");

if (!isset($_SESSION['userid'])) exit("no session");

if (!isset($_GET['sid']))  exit("no sid");

// Digits/letters only: these land in a filesystem path, and this file has no DB connection to
// validate them against.
$sid  = preg_replace('/[^0-9]/', '', $_GET['sid']);
$lang = preg_replace('/[^a-z]/', '', $_GET['lang'] ?? '');
if ($sid === '') exit("no sid");

$base = CLIENT_PATH."/audio/s".$sid;
if ($lang !== '') {
  $file = "$base-$lang.mp3";
} else {
  // No language asked for: the pre-rename filename, else whichever language exists. Keeps old
  // links working both before and after tools/audio_migrate.php runs.
  $file = "$base.mp3";
  if (!file_exists($file)) {
    $found = glob("$base-*.mp3");
    if ($found) $file = $found[0];
  }
}
if (!file_exists($file)) { http_response_code(404); exit; }
$size = filesize($file);

// Nothing below needs the session, and PHP holds a lock on the session file until the script
// ends — without this, streaming a long recording blocks the user's other requests.
session_write_close();

// Honour Range requests, which is what lets a player seek without downloading the whole file
// (and lets it re-fetch from the start when looping). A request we cannot parse is answered with
// the whole file, as if it had asked for no range at all; only a range that cannot be satisfied
// is an error.
$start = 0;
$end   = $size - 1;
$partial = false;
if (!empty($_SERVER['HTTP_RANGE']) &&
    preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) &&
    ($m[1] !== '' || $m[2] !== '')) {
  if ($m[1] === '') {
    $start = max(0, $size - (int)$m[2]);        // "-500" means the last 500 bytes
  } else {
    $start = (int)$m[1];
    if ($m[2] !== '') $end = (int)$m[2];
  }
  if ($end >= $size) $end = $size - 1;
  if ($start > $end || $start >= $size) {
    header("Content-Range: bytes */$size");
    http_response_code(416);
    exit;
  }
  $partial = true;
}

$length = $end - $start + 1;
if ($partial) {
  http_response_code(206);
  header("Content-Range: bytes $start-$end/$size");
}
header("Content-Type: audio/mpeg");
header("Content-Length: ".$length);
header('Accept-Ranges: bytes');

$fp = fopen($file, 'rb');
if ($fp === false) { http_response_code(404); exit; }
if ($start > 0) fseek($fp, $start);
while ($length > 0 && !feof($fp)) {
  $chunk = fread($fp, min(65536, $length));
  if ($chunk === false || $chunk === '') break;
  echo $chunk;
  $length -= strlen($chunk);
}
fclose($fp);

// Intentionally no closing tag, to prevent stray whitespace after the binary data.
