<?php
error_reporting(E_ERROR);
ini_set('display_errors', '0');   // our handlers are the single voice; accesscontrol re-enables for dev
ini_set('log_errors', '1');
ini_set('error_log', dirname(__DIR__).'/log/error.log');   // app-owned, outside webroot; FPM's default destination is unreliable

// --- Centralized failure handling -----------------------------------------
// Logs full detail for the developer and shows users a deliberate notice,
// instead of raw PHP/SQL output bleeding into pages, PDFs, or AJAX responses.
// App-neutral except the log label below; copy verbatim to sister apps.

function error_context() {   // where is this request's output going?
  $self = basename($_SERVER['PHP_SELF'] ?? '');
  if (str_starts_with($self, 'ajax_')) return 'json';
  if (strcasecmp($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '', 'XMLHttpRequest') === 0) return 'json';
  foreach (headers_list() as $h)
    if (stripos($h, 'content-type:') === 0)
      return stripos($h, 'text/html') !== false ? 'html' : 'binary';
  return 'html';
}

// $logmsg: developer-facing, always logged. $devextra (e.g. the SQL): shown on screen only to dev.
function fail($logmsg, $devextra = '') {
  static $already = false;
  if ($already) return;            // guard against exception-then-shutdown double-fire
  $already = true;

  $ref = strtoupper(substr(md5($logmsg.microtime(true)), 0, 6));
  error_log('SambiDB [ref '.$ref.']: '.$logmsg.($devextra !== '' ? ' || '.$devextra : ''));

  if (!headers_sent()) http_response_code(500);
  $dev = (($_SESSION['userid'] ?? '') === 'dev');
  $usermsg = sprintf(_('Something broke on my end — not your fault. Please tell the developer what you were doing (reference: %s).'), $ref);

  switch (error_context()) {
    case 'json':
      if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
      echo json_encode([
        'success' => false,
        'ref'     => $ref,
        'error'   => $dev ? $logmsg.($devextra !== '' ? "\n\n".$devextra : '') : $usermsg,
      ]);
      break;

    case 'binary':   // a PDF/audio/CSV stream; can't inject readable output once it's flowing
      if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8', true);
        echo $dev ? $logmsg."\n\n".$devextra : $usermsg;
      }
      break;

    default:         // html
      if ($dev) {
        echo '<pre style="white-space:pre-wrap;font-size:15px;font-weight:bold;color:#85001f">'
           . htmlspecialchars($logmsg, ENT_QUOTES, 'UTF-8').'</pre>';
        if ($devextra !== '')
          echo '<pre style="white-space:pre-wrap">'.htmlspecialchars($devextra, ENT_QUOTES, 'UTF-8').'</pre>';
      } else {
        echo '<div style="margin:1em auto;max-width:40em;padding:1em 1.25em;border:2px solid #85001f;'
           . 'border-radius:6px;background:#fff5f5;font-size:16px;line-height:1.5">'
           . $usermsg
           . '<p style="margin:1em 0 0">'
           . sprintf(_("%sReturn to the home page%s, or press your browser's Back button to try again."), '<a href="index.php">', '</a>')
           . '</p></div>';
      }
  }
  exit;
}

set_exception_handler(function (Throwable $e) {
  fail(get_class($e).': '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine(),
       $e->getTraceAsString());
});

register_shutdown_function(function () {
  $e = error_get_last();
  if ($e && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)))
    fail('Fatal: '.$e['message'].' in '.$e['file'].':'.$e['line']);
});

/*** css_bundle: favicon (client-aware) + the standard stylesheet bundle. ***/
/*** Called by pageheader() and (for the login screen) accesscontrol.php. ***/
/*** jquery-ui is emitted BEFORE style.css so style.css / page <style> win the cascade. ***/
function css_bundle() {
  $client = explode(".", $_SERVER['HTTP_HOST'])[0];
  $dir = __DIR__;                       // filesystem base (public/) for filemtime/is_file
  $customfs  = "$dir/css/custom/$client";
  $customurl = "css/custom/$client";    // webroot-relative for hrefs
  $favfs  = is_file("$customfs/favicon.ico") ? "$customfs/favicon.ico" : "$dir/favicon.ico";
  $favurl = is_file("$customfs/favicon.ico") ? "$customurl/favicon.ico" : "favicon.ico";
  echo '<link rel="icon" type="image/x-icon" href="'.$favurl.'?v='.filemtime($favfs).'">'."\n";
  echo '<link rel="stylesheet" type="text/css" href="css/reset.css?v='.filemtime("$dir/css/reset.css").'">'."\n";
  echo '<link rel="stylesheet" type="text/css" href="css/jquery-ui-14.css">'."\n";
  if (is_file("$customfs/jquery-ui-theme.css"))   // a client's own ThemeRoller theme
    echo '<link rel="stylesheet" type="text/css" href="'.$customurl.'/jquery-ui-theme.css?v='.filemtime("$customfs/jquery-ui-theme.css").'">'."\n";
  echo '<link rel="stylesheet" type="text/css" href="css/style.css?v='.filemtime("$dir/css/style.css").'">'."\n";
  if (is_file("$customfs/colors.css"))            // per-client palette overrides, win over style.css
    echo '<link rel="stylesheet" type="text/css" href="'.$customurl.'/colors.css?v='.filemtime("$customfs/colors.css").'">'."\n";
}

/*** pageheader: single-call replacement for header1()+header2(). ***/
/*** (Can't be named header() — that's a built-in PHP function.) ***/
function pageheader($title, $nav=0) {
  global $_nav_shown;
  $_nav_shown = $nav;
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="apple-touch-icon" sizes="180x180" href="apple-touch-icon.png">
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#ffffff">
<title><?=$title.(!empty($_SESSION['dbtitle']) ? ' ('.htmlspecialchars($_SESSION['dbtitle'], ENT_QUOTES).')' : '')?></title>
<?php if (!empty($_GET['debug'])): // eruda = on-screen JS console for debugging on phones ?>
<script src="js/eruda.min.js?v=<?=filemtime('js/eruda.min.js')?>"></script>
<script>eruda.init();</script>
<?php endif; ?>
<?php
  css_bundle();
  echo "</head>\n";
  $fileroot = substr($_SERVER['PHP_SELF'],(strrpos($_SERVER['PHP_SELF'],"/")+1),(strrpos($_SERVER['PHP_SELF'],".")-strrpos($_SERVER['PHP_SELF'],"/")-1));
  echo "<body class='".$fileroot.($nav?" full":" simple")."'>\n";

  if ($nav) {
    $numbasket = count($_SESSION['basket'] ?? []);
    $navmarkup = "<ul class='nav'>\n";
    if ($_SESSION['access'] > 0) {
      // Temporary, for the post-migration cleanup; goes when song.NeedsWork is retired.
      $cleanup = (int)sql_single("SELECT COUNT(*) FROM song WHERE NeedsWork=1");
      if ($cleanup)
        $navmarkup .= "  <li><a class='nav-cleanup' href='list.php?freesql=song.NeedsWork%3D1' target='_top'>".
                      sprintf(_('Cleanup (%1$d)'), $cleanup)."</a></li>\n";
    }
    $navmarkup .= "  <li><a href='guides.php' target='_top'>"._("Guides")."</a></li>\n";
    $navmarkup .= "  <li><a href='index.php' target='_top'>"._("Search")."</a></li>\n";
    $navmarkup .= "  <li class='not-on-scroll'><form action='list.php'><input name='title' placeholder='"._('(quick search)')."' style='width:7em'></form></li>\n";
    if ($_SESSION['access'] > 0)
      $navmarkup .= "  <li><a href='edit.php' target='_top'>"._("New Song")."</a></li>\n";
    $navmarkup .= "  <li class='hassub'>\n";
    $navmarkup .= "    <a href='#'>"._('Basket/Tasks')." (<span class='basketcount'>$numbasket</span>) &#x25BC;</a>\n";
    $navmarkup .= "    <ul class='nav-sub'>\n";
    $navmarkup .= "      <li><a href='list.php?basket=1' target='_top' class='basket-list'>"._('List Basket')."</a></li>\n";
    $navmarkup .= "      <li><a href='task.php' target='_top' class='basket-tasks'>"._("Tasks")."</a></li>\n";
    $navmarkup .= "      <li><a href='#' class='emptybasket basket-empty'>"._('Empty Basket')."</a></li>\n";
    $navmarkup .= "    </ul>\n  </li>\n";
    $navmarkup .= "  <li><a href='event_use.php' target='_top'>"._("Song Use Chart")."</a></li>\n";
    if ($_SESSION['access'] > 0)
      $navmarkup .= "  <li><a href='db_settings.php' target='_top'>"._("DB Settings")."</a></li>\n";
    if (!empty($_SESSION['access']) && $_SESSION['access'] == 2) {
      $navmarkup .= "  <li><a href='sqlquery.php' target='_top'>"._("(Raw SQL)")."</a></li>\n";
    }
    $navmarkup .= "  <li><a class='switchlang' href='#'>".
        ($_SESSION['lang']=='en_US'?'日本語':'English')."</a></li>\n";
    $navmarkup .= "  <li class='hassub menu-usersettings'>\n";
    $navmarkup .= "    <a href='#'>"._('User')."<span class='username'>: ".$_SESSION['username']."</span> &#x25BC;</a>\n";
    $navmarkup .= "    <ul class='nav-sub'>\n";
    $navmarkup .= "      <li><a href='user_settings.php' target='_top'>"._("User Settings")."</a></li>\n";
    if ($_SESSION['access'] == 2)
      $navmarkup .= "      <li><a href='admin_settings.php' target='_top'>"._("Admin Settings")."</a></li>\n";
    $navmarkup .= "      <li><a href='index.php?logout=1' target='_top'>"._("Log Out")."</a></li>\n";
    $navmarkup .= "    </ul>\n  </li>\n";
    $navmarkup .= "</ul>\n";
    echo "<nav id='scrollnav'></nav>\n";  //only appears when scrolled
    echo "<div id='main-container'>\n";
    echo "<nav id='nav-main'>\n$navmarkup</nav>\n";  //main nav for large screens
    echo "<div id='nav-trigger'><img src='graphics/sambidb-logo.png' alt='Logo'><span>Menu</span></div>\n";  //button for narrow screens
    echo "<nav id='nav-mobile'></nav>\n";  //vertical menu for narrow screens
  }
  echo "<div id='content'>\n";
}

// Function footer: sends final html
function footer($nav=0) {
  global $_nav_shown;
  if ($_nav_shown) $nav = $_nav_shown;  // use value from header2() if set
  echo "  <div style='clear:both'></div>\n";
  echo "</div>\n"; //end of content div
  echo "</div>\n"; //end of main-container div

?>
<?php if ($nav) { ?>
  <script>
    if (!window.jQuery) {
      document.write('<script src="js/jquery-3.6.0.min.js"><\/script>');
    }
  </script>
  <script>
    $(function() {
      $(document).ajaxError(function(event, jqXHR) {
        if (jqXHR.statusText === 'abort') return;   // user navigated away mid-request
        var msg = (jqXHR.responseJSON && jqXHR.responseJSON.error)
          ? jqXHR.responseJSON.error
          : '<?=_("Something went wrong. Please try again, and let the developer know if it keeps happening.")?>';
        alert(msg);
      });

      $(window).scroll(function() {
        if ($(this).scrollTop() > 150 && !$('#scrollnav').hasClass('visible')) {
          $('#scrollnav').addClass('visible');
        } else if ($(this).scrollTop() <= 150 && $('#scrollnav').hasClass('visible')) {
          $('#scrollnav').removeClass('visible');
        }
      });

      $("#nav-mobile").html($("#nav-main").html());
      $("#scrollnav").html($("#nav-main").html());
      $("#nav-mobile li.not-on-scroll").remove();
      $("#scrollnav li.not-on-scroll").remove();

      $("#nav-trigger").click(function(){
        if ($("nav#nav-mobile ul").hasClass("expanded")) {
          $("nav#nav-mobile ul.expanded").removeClass("expanded").slideUp(250);
          $(this).removeClass("open");
        } else {
          $("nav#nav-mobile ul").addClass("expanded").slideDown(250);
          $(this).addClass("open");
        }
      });

      $('.switchlang').click(function(event) {
        event.preventDefault();
        $.ajax({
          type: "POST",
          url: "ajax_request.php?action=SwitchLang&lang=<?=$_SESSION['lang']=='en_US'?'ja_JP':'en_US' ?>",
          success: function() {
            location.reload(true);
          }
        });
      });

      /* submenu (hassub) event handling */
      $(document).on("mouseenter", ".hassub:not(#nav-mobile .hassub)", function() {
        $("ul", this).show();
      })
      .on("mouseleave", ".hassub:not(#nav-mobile .hassub)", function(){
        $("ul", this).hide();
      });
      $(document).on("click", ".hassub > a", function(event) {
        event.preventDefault();
        $(this).siblings("ul").toggle();
      });
      $(document).on("click", function(event) {
        if (!$(event.target).closest(".hassub").length) {
          $(".hassub").not("#nav-mobile .hassub").find("ul").hide();
        }
      });

      // Update basket count and disabled state of basket nav links across all nav copies.
      window.updateBasketCount = function(count) {
        $('.basketcount').text(count);
        $('.basket-list, .basket-tasks, .basket-empty').toggleClass('disabledlink', count === 0);
      };

      // Set initial disabled state
      $('.basket-list, .basket-tasks, .basket-empty').toggleClass('disabledlink', ($('span.basketcount').first().text() === '0'));

      $('.emptybasket').click(function(event) {
        event.preventDefault();
        $(this).closest('ul.nav-sub').hide();
        $.post('ajax_request.php', { action: 'BasketEmpty' }, function(response) {
          if (response.success) window.updateBasketCount(0);
        }, 'json');
      });
    });
  </script>
<?php
    if (!empty($_SESSION['tour'])) {
      require_once('tours.php');
      tour_footer();
    }
  } ?>
  </body>
</html>
<?php
}

// function sqlquery_checked: shorten the repeated checks for SQL errors
function sqlquery_checked($sql) {
  global $db;
  try {
    return mysqli_query($db, $sql);
  } catch (mysqli_sql_exception $e) {
    fail('SQL error in '.basename($_SERVER['PHP_SELF']).': '.$e->getMessage(), $sql);
  }
}

// Function sql_single: expects SQL query that returns one row and one column and simply returns the resulting value
function sql_single($sql) {
  $result = sqlquery_checked($sql);
  $row = mysqli_fetch_row($result);
  return $row[0];
}

/*** LOAD SCRIPTS - common location for version #, and makes sure only loaded once ***/
/*** pass array of script name roots ***/
$scripts_loaded = array();
function load_scripts($scripts) {
  global $scripts_loaded;
  foreach ($scripts as $script) {
    if (empty($scripts_loaded[$script])) {
      switch ($script) {
        case 'jquery':
          echo '<script type="text/JavaScript" src="js/jquery-3.6.0.min.js"></script>'."\n";
          break;
        case 'jqueryui':
          echo '<script type="text/JavaScript" src="js/jquery-ui-14.min.js"></script>'."\n";
          break;
        case 'tablesorter':
          echo '<script type="text/JavaScript" src="js/jquery.tablesorter.min.js?v='.filemtime('js/jquery.tablesorter.min.js').'"></script>'."\n";
          break;
        case 'table2csv':
          echo '<script type="text/JavaScript" src="js/table2CSV.js?v='.filemtime('js/table2CSV.js').'"></script>'."\n";
          break;
        case 'expanding':
          echo '<script type="text/JavaScript" src="js/expanding.js?v='.filemtime('js/expanding.js').'"></script>'."\n";
          break;
        case 'multiselect':
          echo '<script type="text/JavaScript" src="js/jquery.multiselect.js?v='.filemtime('js/jquery.multiselect.js').'"></script>'."\n";
          echo '<script type="text/JavaScript" src="js/jquery.multiselect.filter.js?v='.filemtime('js/jquery.multiselect.filter.js').'"></script>'."\n";
          break;
        case 'multiselect-classes':
          echo '<script type="text/JavaScript" src="js/jquery.multiselect-classes.js?v='.filemtime('js/jquery.multiselect-classes.js').'"></script>'."\n";
          echo '<script type="text/JavaScript" src="js/jquery.multiselect.filter.js?v='.filemtime('js/jquery.multiselect.filter.js').'"></script>'."\n";
          break;
        case 'datepicker-ja':
          echo '<script type="text/JavaScript" src="js/i18n/datepicker-ja.js?v='.filemtime('js/i18n/datepicker-ja.js').'"></script>'."\n";
          break;
        case 'readmore':
          echo '<script type="text/JavaScript" src="js/readmore.js?v='.filemtime('js/readmore.js').'"></script>'."\n";
          break;
        case 'functions':
          echo '<script type="text/JavaScript" src="js/functions.js?v='.filemtime('js/functions.js').'"></script>'."\n";
          break;
        case 'driver':
          echo '<link rel="stylesheet" type="text/css" href="css/driver-1.14.0.css">'."\n";
          echo '<script type="text/JavaScript" src="js/driver-1.14.0.iife.js"></script>'."\n";
          break;
      }
      $scripts_loaded[$script] = 1;
    }
  }
}

// Persist the in-session basket to user.Basket so it survives logout/expiry.
function saveBasket() {
  global $db;
  $userid = mysqli_real_escape_string($db, $_SESSION['userid']);
  $basket = implode(',', $_SESSION['basket']);
  sqlquery_checked("UPDATE user SET Basket='$basket' WHERE UserID='$userid'");
}

// Function db2table: prepares text from DB for display in table cell (or plain html text)
function db2table($text) {
  $text = str_replace(" ","&nbsp;",$text);
  return nl2br($text);
}

function d2h($text) {
  return nl2br(htmlspecialchars($text, ENT_QUOTES, mb_internal_encoding()));
}

function escape_quotes($text) {
  $text = str_replace('"','\"',$text);
  return $text;
}

// trim() plus the Japanese ideographic space U+3000.
// trim() is byte-based and corrupts multibyte chars when the trim mask contains
// multibyte chars, so use a Unicode-aware regex instead.
function jtrim($text) {
  return preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $text) ?? $text;
}

function url2link($text) {
  //return preg_replace('@(https?://([-\w\.]+)+(:\d+)?(/([-\w/_\.]*(\?[^\s<]+)?)?)?)@', '<a href="$1">$1</a>', $text);

  /*** copied from KizunaDB (should probably be in a "common" function file) ***/
  // I have no idea how this works - I got it from https://gist.github.com/winzig/8894715 (2017/11/07)
  // removing the part that looks for URLs with no protocol (because that was too greedy).
  // I don't know why this matches on a multibyte domain name, but it does.
  return preg_replace('~\b((?:https?:(?:/{1,3}|[a-z0-9%])|[a-z0-9.\-]+[.](?:[a-z]{2,13})/)'.
      '(?:[^\s()<>{}\[\]]+|\([^\s()]*?\([^\s()]+\)[^\s()]*?\)|\([^\s]+?\))+(?:\([^\s()]*?\([^\s()]+\)[^\s()]*?\)|'.
      '\([^\s]+?\)|[^\s`!()\[\]{};:\'".,<>?«»“”‘’]))~iu',
      '<a href="$1">$1</a>', $text);
}

// True if the text has kana, kanji, hangul, CJK punctuation or full-width characters: text that is about
// twice as wide as Latin letters and can wrap between any two characters. Curly quotes and accented
// letters are multi-byte too, but they behave like Latin letters, so a byte-length test is not enough.
function contains_cjk($text) {
  return (bool)preg_match('/[\x{1100}-\x{11FF}\x{3000}-\x{30FF}\x{3130}-\x{318F}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}]/u', $text);
}

// One chord, for regexes delimited by "/" (same pattern as transpose.php's chord detection).
const CHORD_PATTERN = '[A-G][#b]?(?:maj|min|aug|dim|sus|add|alt|[mM#b0-9+()])*(?:\/[A-G][#b]?)?';

// Chord text as HTML, styled like the PDFs: # and b become raised ♯ and ♭, and numbers are superscript.
// Only chord-shaped text is touched, so notes like [x2] stay as typed.
function chord_html($chord) {
  preg_match_all('/'.CHORD_PATTERN.'/', $chord, $m, PREG_OFFSET_CAPTURE);
  $html = ''; $pos = 0;
  foreach ($m[0] as [$tok, $at]) {
    $html .= htmlspecialchars(substr($chord, $pos, $at - $pos), ENT_QUOTES, 'UTF-8');
    $html .= preg_replace('/[0-9]+/', '<sup>$0</sup>', strtr($tok, ['#' => '<sup class="acc">♯</sup>', 'b' => '<sup class="acc">♭</sup>']));
    $pos = $at + strlen($tok);
  }
  return $html.htmlspecialchars(substr($chord, $pos), ENT_QUOTES, 'UTF-8');
}

//Function parseLyrics: takes in lyrics (in the format from the database) and parses to use ruby
function chordsToRuby($unfmt){
  $ruby = "<ruby>";
  $fmt = "";
  $insideword = FALSE;
  $oldrb = $oldrt = "";
  $rbcounter = $rblimit = 0;
  //Note: Strtok ignores empty sections, so I put the * on the front to make sure it stops at the first chord
  $nonruby = substr(strtok("*".$unfmt,"["),1);  //lyrics text preceding the next <ruby> tag
  while ($rbpair = strtok("[")) {  //keep walking through the rest of the line
    $parts = explode("]", $rbpair, 2);  //tolerate a malformed "[" with no closing "]"
    $rt = $parts[0];
    $rb = $parts[1] ?? "";
    if ($rb=="") $rb="&nbsp;";
    //if not Japanese and no spaces on either side of the chord, then treat as inside a word (needs nowrap span)
    if (!$insideword && !contains_cjk($rb) && mb_substr($rb,0,1)!=" ") {
      if ($nonruby && mb_substr($nonruby,mb_strlen($nonruby)-1)!=" ") {
        $nonruby = substr_replace($nonruby,"<span nowrap>",(strrpos(" ",$nonruby)?strrpos(" ",$nonruby):0),0);
        $insideword = TRUE;
      } elseif ($oldrb && mb_substr($oldrb,mb_strlen($oldrb)-1)!=" ") {
        $fmt .= "<span nowrap>";
        $insideword = TRUE;
        //if the chords are extra long (and it's not the end of the line), add a hyphen
        if (($rbcounter+1 < $rblimit) && ($rb!="&nbsp;")) $oldrb .= "-";
      }
    }
    //add old stuff with markup to formatted string (non-breaking space is to spread chords out - margin-right not honored in FF extension)
    if ($oldrb) $fmt .= $ruby."<rb>$oldrb</rb><rt><span class='chord'>".chord_html($oldrt)."&nbsp;</span></rt></ruby>";
    if ($insideword && (mb_substr($oldrb,-1)==" " || mb_strpos($nonruby," ") !== false)) {  //found a space, so let it wrap
      $fmt .= "</span>";
      $insideword = FALSE;
    }
    $fmt .= $nonruby;
    //if inside a word, not Japanese, and no spaces, we can't finish the nowrap, so we don't need to do the fancy calculation
    if ($insideword && !contains_cjk($rb) && strpos($rb," ")===FALSE) {
      $oldrb = $rb;
      $nonruby = "";
    } else {
      // figure out about how much of the lyrics piece should be inside <ruby>, to prevent overlap but still allow wrapping
      $rblimit = strlen($rt);
      $rbcounter = 0.0;
      for ($index=0; $index < mb_strlen($rb); $index++)  {
        $thischar = mb_substr($rb, $index, 1);
        if (contains_cjk($thischar)) {  //Japanese character
          $rbcounter += 1.0;  //adjust this value to balance between allowing wrapping and avoiding unneeded spacing
          if ($rbcounter >= $rblimit) {
            break;
          }
        } else {  //Latin character
          $rbcounter += 0.4;  //adjust this value to balance between allowing wrapping and avoiding unneeded spacing
          if ($rbcounter >= $rblimit && $thischar == " ") {
            break;
          }
        }
      } //end of for loop that determines end of <rb>
      if ($insideword && $thischar==" ") {  //keep the space out of the nowrap
        $oldrb = mb_substr($rb,0,$index);
        $nonruby = mb_substr($rb,$index);
      } else {
        $oldrb = mb_substr($rb,0,$index+1);
        $nonruby = mb_substr($rb,$index+1);
      }
    }
    $oldrt = $rt;
  }  //end of while loop that goes through each ruby group in the line
  //add final stuff left over (same as code inside for loop)
  if ($oldrb) $fmt .= "<ruby><rb>$oldrb</rb><rt><span class='chord'>".chord_html($oldrt)."&nbsp;</span></rt></ruby>";
  if ($insideword && (mb_substr($oldrb,-1)==" " || mb_strpos($nonruby," ") !== false)) {  //found a space, so let it wrap
    $fmt .= "</span>";
    $insideword = FALSE;
  }
  $fmt .= $nonruby;
  return $fmt;
}

// ---- Section model helpers ------------------------------------------------
// A song has rows in `section` once it has been given them; songs without
// section rows fall back to the `song.Lyrics` blob. That covers unconverted
// songs during migration AND some permanent placeholder songs, so it is a
// lasting structural distinction, not a temporary migration check. These read
// helpers are the single home for the section-rows-vs-blob branch.

function song_has_sections($songid) {
  return (bool) sql_single("SELECT EXISTS(SELECT 1 FROM section WHERE SongID=".intval($songid).")");
}

// Ordered pool of a song's sections (each once). Element: id, type (SectionTypeID),
// abbr, label_en, label_jp, language, variant, lyrics, code. From `section` rows if the
// song has them, otherwise split from song.Lyrics (blob sections carry id=0, type=0,
// variant=0, empty abbr/labels/language, and a positional letter A/B/C... as their code).
// Ordered by section.SortOrder; SectionID breaks ties, which keeps rows from
// before SortOrder existed (all 0) in their original order. Patterns never
// affect this order, and sectiontype.ListOrder is only for the Type <select>.
// Pass the full song row (needs ->SongID, and ->Lyrics for the blob fallback).
function get_song_sections($song) {
  $songid = intval($song->SongID);

  $res = sqlquery_checked(
    "SELECT s.SectionID, s.SectionTypeID, s.Language, s.Variant, s.Lyrics, COALESCE(t.Abbreviation,'') AS Abbreviation, ".
    "COALESCE(t.LabelEN,'') AS LabelEN, COALESCE(t.LabelJP,'') AS LabelJP ".
    "FROM section s LEFT JOIN sectiontype t ON t.SectionTypeID=s.SectionTypeID ".
    "WHERE s.SongID=$songid ORDER BY s.SortOrder, s.SectionID");
  if (mysqli_num_rows($res)) {
    $sections = [];
    while ($r = mysqli_fetch_object($res)) {
      $sections[] = (object)[
        'id'       => (int)$r->SectionID,
        'type'     => (int)$r->SectionTypeID,
        'abbr'     => $r->Abbreviation,
        'label_en' => $r->LabelEN,
        'label_jp' => $r->LabelJP,
        'language' => $r->Language,
        'variant'  => (int)$r->Variant,
        'lyrics'   => $r->Lyrics,
        'code'     => (string)(int)$r->SectionID,
      ];
    }
    return $sections;
  }

  $lyrics = rtrim($song->Lyrics ?? '');
  if ($lyrics === '') return [];
  $sections = [];
  foreach (preg_split('/\n-*\s*\n/u', $lyrics) as $i => $text) {
    $sections[] = (object)[
      'id'       => 0,
      'type'     => 0,
      'abbr'     => '',
      'label_en' => '',
      'label_jp' => '',
      'language' => '',
      'variant'  => 0,
      'lyrics'   => $text,
      'code'     => chr($i + 65),
    ];
  }
  return $sections;
}

// "JP", or "JP alt 1" for an alternate lyric set (section.Variant > 0).
function section_lang_tag($s) {
  $lang = strtoupper($s->language);
  return $s->variant > 0 ? sprintf(_('%1$s alt %2$d'), $lang, $s->variant) : $lang;
}

// Languages with a recording, from song.Audio ('en,jp' -> ['en','jp']). Until phase0h runs the
// column is a boolean, and '1' yields [''] — one recording of unknown language, which
// sendaudio.php finds when no lang is given.
function audio_languages($audio) {
  $audio = (string)$audio;
  if ($audio === '1') return [''];
  return array_values(array_intersect(['en', 'jp'], explode(',', $audio)));
}

// Distinct section-language codes present in a song (empty for blob songs).
function song_languages($song) {
  $langs = [];
  foreach (get_song_sections($song) as $s)
    if ($s->language !== '' && !in_array($s->language, $langs, true)) $langs[] = $s->language;
  return $langs;
}

// A song's display title: "OrigTitle (AltTitle)", or OrigTitle alone when AltTitle is blank or
// the same. Deliberately static — it does not follow the UI language. Returns raw text.
function title_combo($orig, $alt) {
  $orig = (string)$orig;
  $alt  = (string)$alt;
  return ($alt === '' || mb_strtolower($alt) === mb_strtolower($orig)) ? $orig : "$orig ($alt)";
}

// The title a song is output under, from pdflayout's per-song choice: 'o' original,
// 'a' translated, anything else both. Needs ->OrigTitle and ->AltTitle.
function output_title($song, $choice) {
  if ($choice === 'o' || $song->AltTitle === '') return $song->OrigTitle;
  if ($choice === 'a') return $song->AltTitle;
  return title_combo($song->OrigTitle, $song->AltTitle);
}

// A song's stored arrangements, default first. Each: id, label, is_default,
// sections (int[]). Empty for blob songs (they use the legacy Pattern/mode path).
function get_song_patterns($song) {
  $songid = intval($song->SongID);
  if (!song_has_sections($songid)) return [];
  $patterns = [];
  $res = sqlquery_checked("SELECT PatternID, Label, IsDefault, Sections FROM pattern WHERE SongID=$songid ORDER BY IsDefault DESC, Label, PatternID");
  while ($r = mysqli_fetch_object($res)) {
    $ids = array_map('intval', array_filter(explode(',', $r->Sections), 'strlen'));
    $patterns[] = (object)['id' => (int)$r->PatternID, 'label' => $r->Label, 'is_default' => (bool)$r->IsDefault, 'sections' => $ids];
  }
  return $patterns;
}

// Replace the usage session for one event + date. $rows, in sung order, each
// [SongID, Sections, Languages]; Sections '' = whole song. Returns how many old rows went.
function save_usage_session($eventid, $usedate, $rows) {
  global $db;
  $eventid = intval($eventid);
  mysqli_begin_transaction($db);
  sqlquery_checked("DELETE FROM history WHERE EventID=$eventid AND UseDate='".mysqli_real_escape_string($db, $usedate)."'");
  $deleted = mysqli_affected_rows($db);
  $st = mysqli_prepare($db, "INSERT INTO history (SongID,EventID,UseDate,UseOrder,Sections,Languages) VALUES (?,?,?,?,?,?)");
  foreach (array_values($rows) as $i => [$songid, $sections, $languages]) {
    $order = $i + 1;
    mysqli_stmt_bind_param($st, 'iisiss', $songid, $eventid, $usedate, $order, $sections, $languages);
    mysqli_stmt_execute($st);
  }
  mysqli_stmt_close($st);
  mysqli_commit($db);
  return $deleted;
}

// Sets the session's default event: the user's own, else the church's, else 0. Call it after changing either.
function refresh_default_event() {
  global $db;
  $userid = mysqli_real_escape_string($db, $_SESSION['userid']);
  $_SESSION['default_event'] = sql_single("SELECT COALESCE(".
    "NULLIF((SELECT DefaultEvent FROM user WHERE UserID='$userid'), 0), ".
    "(SELECT Value FROM config WHERE Parameter='default_event'), 0)");
}

// Out: <option>s for choosing a default event, the archived ones last and gray.
function default_event_options($selected) {
  $html = '';
  $result = sqlquery_checked("SELECT EventID, Event, Active FROM event ORDER BY Active DESC, Event");
  while ($row = mysqli_fetch_object($result))
    $html .= '<option class="'.($row->Active ? 'active' : 'inactive').'" value="'.$row->EventID.'"'.
             ($row->EventID == $selected ? ' selected' : '').'>'.htmlspecialchars($row->Event, ENT_QUOTES).
             ($row->Active ? '' : ' ('._('archive').')')."</option>\n";
  return $html;
}

// The slide option controls, starting from a church's pp_* config settings; a missing or unusable value
// falls back to the built-in default. Used by pdflayout.php ($values = $_SESSION) and admin_settings.php.
function slide_option_controls($values) {
  $maxlines = intval($values['pp_maxlines'] ?? 0);
  if ($maxlines < 1) $maxlines = 8;
  $romaji = ($values['pp_romaji'] ?? '') === 'hide' ? 'hide' : 'show';
  $slidenum = ($values['pp_slidenum'] ?? '') !== '0';
  $titleslide = ($values['pp_titleslide'] ?? '') === '1';
  $notes = ($values['pp_notes'] ?? '') !== '0';
  $notepos = ($values['pp_notepos'] ?? '') === 'inline' ? 'inline' : 'bottom';
  $credits = ($values['pp_credits'] ?? '') !== '0';
  $slideshape = ($values['pp_slideshape'] ?? '') === '4:3' ? '4:3' : '16:9';
?>
          <div class="side-by-side">
            <div>
              <label><?=_('Max lines per slide')?>: <input name="pp_maxlines" value="<?=$maxlines?>" style="width:2em"></label>
              <h5><?=_('Include')?>:</h5>
              <div class="indented"><label><input type="checkbox" name="pp_slidenum" value="1"<?=$slidenum ? ' checked' : ''?>><?=_('Slide # (e.g. "[2/5]") after song title')?></label></div>
              <div class="indented"><label><input type="checkbox" name="pp_titleslide" value="1"<?=$titleslide ? ' checked' : ''?>><?=_('Title slide for each song')?></label></div>
              <div class="indented"><label><input type="checkbox" id="pp-notes" name="pp_notes" value="1"<?=$notes ? ' checked' : ''?>><?=_('Notes (lines prefaced with "[n]")')?></label>
                <div class="indented"><label><input type="radio" name="pp_notepos" value="bottom"<?=$notepos === 'bottom' ? ' checked' : ''?>><?=_('After all the lyrics on the slide')?></label></div>
                <div class="indented"><label><input type="radio" name="pp_notepos" value="inline"<?=$notepos === 'inline' ? ' checked' : ''?>><?=_('Where they are in each section')?></label></div>
              </div>
              <div class="indented"><label><input type="checkbox" name="pp_credits" value="1"<?=$credits ? ' checked' : ''?>><?=_('Composer/copyright on each song\'s last slide')?></label></div>
            </div>
            <div>
              <h5><?=_('Romaji (lines prefaced with "[r]")')?>:</h5>
              <div class="indented"><label><input type="radio" id="ppromaji-show" name="pp_romaji" value="show"<?=$romaji === 'show' ? ' checked' : ''?>><?=_('Show both Japanese and romaji')?></label></div>
              <div class="indented"><label><input type="radio" id="ppromaji-hide" name="pp_romaji" value="hide"<?=$romaji === 'hide' ? ' checked' : ''?>><?=_('Hide romaji')?></label></div>
              <br>
              <h5><?=_('Slide shape')?>:</h5>
              <div class="indented"><label><input type="radio" name="pp_slideshape" value="16:9"<?=$slideshape === '16:9' ? ' checked' : ''?>><?=_('Widescreen (16:9)')?></label></div>
              <div class="indented"><label><input type="radio" name="pp_slideshape" value="4:3"<?=$slideshape === '4:3' ? ' checked' : ''?>><?=_('Standard (4:3)')?></label></div>
            </div>
          </div>
<?php
}

// STUFF THAT GETS RUN RIGHT AWAY

$hostarray = explode(".",$_SERVER['HTTP_HOST']);
define('CLIENT',$hostarray[0]);
define('CLIENT_PATH',"/var/www/sambidb/client/".CLIENT);
// Get client login credentials and connect to client database
$configfile = CLIENT_PATH."/sambidb.ini";
if (!is_readable($configfile)) die("No SambiDB configuration file. Notify the developer.");
$config = parse_ini_file($configfile);

try {
  $db = mysqli_connect("localhost", "sambi_".CLIENT, $config['password'], "sambi_".CLIENT);
} catch (mysqli_sql_exception $e) {
  // Log the real reason for the developer; show users a generic message (no credentials leaked).
  error_log('SambiDB DB connect failed for client "'.CLIENT.'": '.$e->getMessage());
  die("Failed to connect to database. Notify the developer.");
}

mysqli_set_charset($db, "utf8mb4");

?>
