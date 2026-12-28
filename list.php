<?php
include("functions.php");
include("accesscontrol.php");

$eid = !empty($_GET['eid']) ? (int)$_GET['eid'] : (int)($_SESSION['default_event'] ?? 0);
$basketids = !empty($_SESSION['basket']) ? implode(',', array_map('intval', $_SESSION['basket'])) : '0';

/* BUILD WHERE CLAUSE */
$where = $criteria = '';

if (!empty($_GET['basket'])) {
  $where .= "song.SongID IN ($basketids)";
} else {
  if (!empty($_GET['title'])) {
    $criteria .= "<li>" . sprintf(_('Title contains "%s" (ignoring punctuation)'), d2h($_GET['title'])) . "</li>\n";
    $t = preg_replace('/[\W]+/u', '%', $_GET['title']);
    $where .= ($where ? " AND " : "") . "(OrigTitle LIKE '%$t%' OR AltTitle LIKE '%$t%')";
  }
  if (!empty($_GET['lyrics'])) {
    $criteria .= "<li>" . sprintf(_('Lyrics contains "%s" (ignoring punctuation)'), d2h($_GET['lyrics'])) . "</li>\n";
    $lyr = preg_replace('/[\W]+/u', '%', $_GET['lyrics']);
    $where .= ($where ? " AND " : "") .
      "(CASE WHEN EXISTS (SELECT 1 FROM section WHERE section.SongID=song.SongID) " .
      "THEN EXISTS (SELECT 1 FROM section WHERE section.SongID=song.SongID AND LOWER(stripchord(section.Lyrics)) LIKE '%$lyr%') " .
      "ELSE LOWER(stripchord(song.Lyrics)) LIKE '%$lyr%' END)";
  }
  if (!empty($_GET['remarks'])) {
    $criteria .= "<li>" . sprintf(_('Remarks contain "%s" (ignoring punctuation)'), d2h($_GET['remarks'])) . "</li>\n";
    $where .= ($where ? " AND " : "") . "Remarks LIKE '%" . preg_replace('/[\W]+/u', '%', $_GET['remarks']) . "%'";
  }
  if (!empty($_GET['credit'])) {
    $criteria .= "<li>" . sprintf(_('Composer/Copyright contains "%s" (ignoring punctuation)'), d2h($_GET['credit'])) . "</li>\n";
    $where .= ($where ? " AND " : "") . "(Composer LIKE '%" . preg_replace('/[\W]+/u', '%', $_GET['credit']) . "%' ".
    "OR Copyright LIKE '%" . preg_replace('/[\W]+/u', '%', $_GET['credit']) . "%')";
  }
  if (!empty($_GET['tempo']) && in_array($_GET['tempo'], ['Fast', 'Medium', 'Slow'], true)) {
    $criteria .= "<li>" . sprintf(_('"%s" tempo'), $_GET['tempo']) . "</li>\n";
    $where .= ($where ? " AND " : "") . "Tempo='" . $_GET['tempo'] . "'";
  }
  if (!empty($_GET['key'])) {
    $criteria .= "<li>" . sprintf(_('Key contains "%s"'), d2h($_GET['key'])) . "</li>\n";
    $where .= ($where ? " AND " : "") . "SongKey LIKE '%" . mysqli_real_escape_string($db, $_GET['key']) . "%'";
  }
  if (!empty($_GET['tagid'])) {
    $tagids = implode(',', array_map('intval', $_GET['tagid']));
    $tags = sql_single("SELECT GROUP_CONCAT(Tag SEPARATOR ', ') FROM tag WHERE TagID IN ($tagids) ORDER BY Tag");
    $criteria .= "<li>" . sprintf(_("Contains one or more of these tags: %s"), $tags) . "</li>\n";
    $where .= ($where ? " AND " : "") . "song.SongID IN (SELECT SongID FROM songtag WHERE TagID IN ($tagids))";
  }
  if (!empty($_GET['stype'])) {
    $stype = (int)$_GET['stype'];
    $st = mysqli_fetch_object(sqlquery_checked("SELECT Abbreviation, LabelEN, LabelJP FROM sectiontype WHERE SectionTypeID=$stype"));
    $stlabel = $st ? (($_SESSION['lang'] ?? '') === 'ja_JP' ? $st->LabelJP : $st->LabelEN)." ($st->Abbreviation)" : '?';
    $criteria .= "<li>" . sprintf(_('Has a section of type "%s"'), d2h($stlabel)) . "</li>\n";
    $where .= ($where ? " AND " : "") . "song.SongID IN (SELECT SongID FROM section WHERE SectionTypeID=$stype)";
  }
  if (!empty($_GET['freesql'])) {
    $criteria .= "<li>" . d2h($_GET['freesql']) . "</li>\n";
    $where .= ($where ? " AND " : "") . $_GET['freesql'];
  }
  if (!empty($_GET['nofilter']) && (!empty($_SESSION['intags']) || !empty($_SESSION['extags']))) {
    $criteria .= "<li>" . _('Ignoring your tag filters') . "</li>\n";
  }
  $criteria = "<ul id='criteria'>\n" . $criteria . "</ul>\n";
}

/* FILTERS (skipped with "ignoring filters" on index.php, and for db_settings.php's song-count links) */
if (!empty($_SESSION['intags']) && empty($_GET['nofilter'])) {
  $where .= ($where ? " AND " : "") . "song.SongID IN (SELECT SongID FROM songtag WHERE TagID IN (" . $_SESSION['intags'] . "))";
}
if (!empty($_SESSION['extags']) && empty($_GET['nofilter'])) {
  $where .= ($where ? " AND " : "") . "NOT song.SongID IN (SELECT SongID FROM songtag WHERE TagID IN (" . $_SESSION['extags'] . "))";
}

/* GET IDs (flextable re-fetches all column data from these IDs) */
$idsql = "SELECT song.SongID FROM song" . (!empty($where) ? " WHERE $where" : "") . " ORDER BY OrigTitle";
$result = sqlquery_checked($idsql);
$numrecords = mysqli_num_rows($result);

if ($numrecords == 0) {
  header("Location: index.php?text=" . urlencode(_('No songs found for this search.') . (($_SESSION['access'] == 2) ? "\n" . $idsql : "")));
  exit;
} elseif ($numrecords == 1) {
  $single = mysqli_fetch_object($result);
  header("Location: song.php?sid=" . $single->SongID);
  exit;
}

$song_ids = [];
while ($row = mysqli_fetch_object($result)) {
  $song_ids[] = $row->SongID;
}

pageheader(_("Search Results"), 1);
?>
  <link rel="stylesheet" type="text/css" href="css/tablesorter.css?v=<?=filemtime('css/tablesorter.css')?>">
<style>
  /* Center the basket boxes and the short value columns */
  #songlist-table th.basket,
  #songlist-table td.basket,
  #songlist-table td.tempo,
  #songlist-table td.songkey,
  #songlist-table td.lastuse,
  #songlist-table td.numuse { text-align: center; }
  #basket-heading { display: flex; flex-direction: column; align-items: center; line-height: 1.3; }
</style>
<?php
if ($_SESSION['userid'] == 'dev') {
  echo '<p style="font-size:10px">' . $idsql . '</p>';
}

if (!empty($_GET['basket'])) {
  echo "<h3>" . sprintf(_("%d songs in Basket"), $numrecords) . "</h3>\n";
} else {
  echo "<h3>" . sprintf(_("%d songs of these criteria:"), $numrecords) . "</h3>\n";
  echo $criteria;
}

/* TOOLBAR: which event's usage to show, and the button that saves the basket boxes */
$eventOptions = "  <option value='active'>" . _('All active events') . "</option>\n  <option value='all'>" . _('All events') . "</option>\n";
$events = sqlquery_checked('SELECT * FROM event ORDER BY ' .
  (isset($_SESSION['default_event']) ? 'IF (EventID=' . (int)$_SESSION['default_event'] . ',0,1), ' : '') . 'Active DESC, Event');
while ($ev = mysqli_fetch_object($events)) {
  $eventOptions .= "  <option class='" . ($ev->Active ? 'active' : 'inactive') . "' value='" . $ev->EventID . "'>" . $ev->Event . ($ev->Active ? '' : ' (' . _('archive') . ')') . "</option>\n";
}
$toolbar = "<div id='event-selector'>" .
  sprintf(_('Show usage history for: %s'), "<select id='event' name='event'>\n$eventOptions</select>") . "</div>\n" .
  "<button type='button' id='update-basket' style='margin-left:auto' disabled>" . _('Update basket according to checkboxes') . "</button>\n";

/* FLEXTABLE */
require_once('flextable.php');

$tableopt = (object)[
  'ids'      => implode(',', $song_ids),
  'keyfield' => 'song.SongID',
  'tableid'  => 'songlist',
  'order'    => 'song.OrigTitle',
  'show'     => explode(',', $_SESSION['list_showcols'] ?? 'title,origtitle,tempo,songkey,firstline,audio,basket,lastuse,numuse'),
  'toolbar'  => $toolbar,
  'cols'     => []
];

$histJoin = "LEFT JOIN history ON song.SongID=history.SongID AND history.EventID=$eid";

// The keys are also the names used in config's list_showcols. Keep admin_settings.php's list in step.
$tableopt->cols[] = (object)[
  'key'   => 'songid',
  'sel'   => 'song.SongID',
  'label' => _('ID')
];

$tableopt->cols[] = (object)[
  'key'   => 'title',
  'sel'   => "CONCAT('<a href=\"song.php?sid=',song.SongID,'\">'"
           . ",IF(song.AltTitle<>'' AND song.AltTitle<>song.OrigTitle,CONCAT(song.OrigTitle,'<br>(',song.AltTitle,')'),song.OrigTitle)"
           . ",'</a>'"
           . ",IF(song.Audio<>'',' <img src=\"graphics/audio.gif\" height=16 width=16>','')"
           . ",IF(IF(EXISTS(SELECT 1 FROM section s2 WHERE s2.SongID=song.SongID)"
           . ",EXISTS(SELECT 1 FROM section s2 WHERE s2.SongID=song.SongID AND s2.Lyrics REGEXP '\\\\[[^rRnN]')"
           . ",song.Lyrics REGEXP '\\\\[[^rRnN]')"
           . ",' <img src=\"graphics/guitar.gif\" height=16 width=16>','')"
           . ")",
  'label' => _('Title (combined)')
];

$tableopt->cols[] = (object)[
  'key'   => 'origtitle',
  'sel'   => 'song.OrigTitle',
  'label' => _('Original Title'),
  'sort'  => true
];

$tableopt->cols[] = (object)[
  'key'   => 'alttitle',
  'sel'   => 'song.AltTitle',
  'label' => _('Translated Title')
];

$tableopt->cols[] = (object)[
  'key'   => 'origlang',
  'sel'   => "CASE song.OrigLang WHEN 'en' THEN '".mysqli_real_escape_string($db, _('English'))."'"
           . " WHEN 'jp' THEN '".mysqli_real_escape_string($db, _('Japanese'))."' ELSE '' END",
  'label' => _('Original Language')
];

$tableopt->cols[] = (object)[
  'key'     => 'basket',
  'sel'     => "IF(song.SongID IN ($basketids),'<input type=\"checkbox\" checked>','<input type=\"checkbox\">')",
  'label'   => _('In Basket'),
  'heading' => '<div id="basket-heading">' . _('Basket') . '<input type="checkbox" id="basket-all" title="' .
               htmlspecialchars(_('Check/uncheck all'), ENT_QUOTES, 'UTF-8') . '"></div>',
  'classes' => 'sorter-false'
];

$tableopt->cols[] = (object)[
  'key'   => 'tempo',
  'sel'   => 'song.Tempo',
  'label' => _('Tempo')
];

$tableopt->cols[] = (object)[
  'key'   => 'songkey',
  'sel'   => 'song.SongKey',
  'label' => _('Key')
];

$tableopt->cols[] = (object)[
  'key'   => 'firstline',
  'sel'   => "IF(EXISTS(SELECT 1 FROM section s3 WHERE s3.SongID=song.SongID)"
           // the first line that isn't an [n] note, unless notes are all the section has
           . ",(SELECT stripchord(COALESCE(NULLIF(REGEXP_SUBSTR(s3.Lyrics,'(?m)^(?!\\\\h*\\\\[[nN]\\\\]).*\\\\S.*'),'')"
           . ",SUBSTRING_INDEX(s3.Lyrics,'\\n',1))) FROM section s3"
           . " WHERE s3.SongID=song.SongID ORDER BY s3.SortOrder,s3.SectionID LIMIT 1)"
           . ",stripchord(LEFT(Lyrics,INSTR(Lyrics,'\\n')-1)))",
  'label' => _('First Line')
];

$tableopt->cols[] = (object)[
  'key'     => 'lastuse',
  'sel'     => 'MAX(history.UseDate)',
  'label'   => _('Last Use'),
  'classes' => 'empty-emptymin',
  'join'    => $histJoin
];

$tableopt->cols[] = (object)[
  'key'     => 'numuse',
  'sel'     => 'COUNT(history.UseDate)',
  'label'   => _('Uses'),
  'classes' => 'sorter-digit',
  'join'    => $histJoin
];

$tableopt->cols[] = (object)[
  'key'   => 'composer',
  'sel'   => 'song.Composer',
  'label' => _('Composer')
];

$tableopt->cols[] = (object)[
  'key'   => 'copyright',
  'sel'   => 'song.Copyright',
  'label' => _('Copyright')
];

$tableopt->cols[] = (object)[
  'key'   => 'remarks',
  'sel'   => 'song.Remarks',
  'label' => _('Remarks')
];

// One player per recorded language, labelled only when there are two. Before phase0h, Audio is a
// boolean with no language in it, so a set value falls through to one player with no lang, which
// sendaudio.php resolves. Each returns CONCAT() arguments.
$audio_player = function($lang) {
  return "'<audio controls controlslist=\"nodownload\" preload=\"metadata\" style=\"width:250px;height:30px\">".
         "<source src=\"sendaudio.php?sid=',song.SongID,'".($lang !== '' ? "&amp;lang=$lang" : '')."\" type=\"audio/mpeg\"></audio>'";
};
$audio_label = function($label) use ($db) {
  return "IF(FIND_IN_SET('en',song.Audio) AND FIND_IN_SET('jp',song.Audio),".
         "'<div style=\"font-size:0.85em\">".mysqli_real_escape_string($db, $label)."</div>','')";
};
$tableopt->cols[] = (object)[
  'key'     => 'audio',
  'sel'     => "CASE WHEN FIND_IN_SET('en',song.Audio) OR FIND_IN_SET('jp',song.Audio) THEN CONCAT("
             . "IF(FIND_IN_SET('en',song.Audio),CONCAT(".$audio_label(_('English')).",".$audio_player('en')."),''),"
             . "IF(FIND_IN_SET('jp',song.Audio),CONCAT(".$audio_label(_('Japanese')).",".$audio_player('jp')."),''))"
             . " WHEN song.Audio<>'' THEN CONCAT(".$audio_player('').") ELSE '' END",
  'label'   => _('Audio'),
  'classes' => 'sorter-false'
];

?>
<div style="margin:10px 0">
  <button id="go-to-tasks" class="ui-button ui-corner-all"><?=_('Go to task page with this list in this order')?></button>
</div>
<?php
flextable($tableopt);
?>

<script>
$(function() {
  $('audio').bind('contextmenu', function() { return false; });

  // Basket boxes: one for each song, and one in the heading for all of them
  $('#update-basket').button();
  $('#songlist-table').on('change', 'td.basket :checkbox', function() {
    $('#update-basket').button('enable');
  });
  $('#songlist-table').on('change', '#basket-all', function() {
    $('#songlist-table td.basket :checkbox').prop('checked', this.checked);
    $('#update-basket').button('enable');
  });
  $('#update-basket').click(function() {
    var checked_ids = [];
    var unchecked_ids = [];
    $('#songlist-table td.basket :checkbox').each(function() {
      var sid = $(this).closest('tr').data('id');
      if (this.checked) checked_ids.push(sid);
      else unchecked_ids.push(sid);
    });
    $.post('ajax_request.php', {
      action: 'BasketUpdate',
      checked_ids: checked_ids.join(','),
      unchecked_ids: unchecked_ids.join(',')
    }, function(response) {
      if (response.success) {
        window.updateBasketCount(response.basketCount);
        $('#update-basket').button('disable');
      } else {
        alert(response.error || '<?=_('Error updating basket.')?>');
      }
    }, 'json');
  });

  // Go to task page — sends songs in current DOM display order (respects tablesorter sort)
  $('#go-to-tasks').click(function() {
    var sids = $('#songlist-table tr[data-id]').map(function() { return $(this).data('id'); }).get();
    location.href = 'task.php?sid_list=' + sids.join(',');
  });

  // Event dropdown: update LastUse/Uses cells in-place via AJAX
  $('#event').on('change', function() {
    $.getJSON('ajax_request.php', {action: 'HistoryData', eventid: $(this).val()}, function(data) {
      var map = {};
      $.each(data, function(i, row) { map[row.SongID] = row; });
      $('#songlist-table tr[data-id]').each(function() {
        var h = map[$(this).data('id')];
        $(this).children('td.lastuse').text(h && h.LastUse ? h.LastUse : '');
        $(this).children('td.numuse').text(h && h.NumUse ? h.NumUse : 0);
      });
      $('#songlist-table').trigger('refold');
    });
  }).val('<?=(int)$eid?>');
});
</script>
<?php footer(); ?>
