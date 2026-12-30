<?php
include("functions.php");
include("accesscontrol.php");

// Handle AJAX requests
if (!empty($_REQUEST['action'])) {
  $action = $_REQUEST['action'];
  $eid = !empty($_REQUEST['eid']) ? intval($_REQUEST['eid']) : 0;

  if ($action === 'loadChart' || $action === 'loadMore') {
    if (!$eid) {
      header('Content-Type: application/json');
      echo json_encode(['error' => 'No event selected']);
      exit;
    }

    $earliestDate = !empty($_REQUEST['earliest']) ? $_REQUEST['earliest'] : null;

    // Get dates
    $dateSql = "SELECT DISTINCT UseDate FROM history WHERE EventID = ".$eid;
    if ($earliestDate) {
      $dateSql .= " AND UseDate < '".mysqli_real_escape_string($db, $earliestDate)."'";
    }
    $dateSql .= " ORDER BY UseDate DESC LIMIT 20";

    $dateResult = sqlquery_checked($dateSql);
    $dates = [];
    while ($row = mysqli_fetch_row($dateResult)) {
      $dates[] = $row[0];
    }

    $hasMore = (count($dates) == 20);
    $newEarliestDate = $hasMore ? $dates[count($dates) - 1] : null;

    if ($action === 'loadChart') {
      // Initial load - get all songs and their usages
      $songs = [];
      if (count($dates) > 0) {
        $oldestInRange = $dates[count($dates) - 1];
        $newestInRange = $dates[0];

        $sql = "SELECT h.SongID, s.OrigTitle, s.AltTitle, h.UseDate
                FROM history h
                LEFT JOIN song s ON h.SongID = s.SongID
                WHERE h.EventID = ".$eid."
                  AND h.UseDate >= '".mysqli_real_escape_string($db, $oldestInRange)."'
                  AND h.UseDate <= '".mysqli_real_escape_string($db, $newestInRange)."'
                ORDER BY h.UseDate DESC";

        $result = sqlquery_checked($sql);
        while ($row = mysqli_fetch_assoc($result)) {
          $sid = $row['SongID'];
          if (!isset($songs[$sid])) {
            $songs[$sid] = [
              'id' => $sid,
              'title' => title_combo($row['OrigTitle'], $row['AltTitle']),
              'origTitle' => $row['OrigTitle'],
              'altTitle' => $row['AltTitle'] !== '' ? $row['AltTitle'] : $row['OrigTitle'],
              'usages' => []
            ];
          }
          $songs[$sid]['usages'][] = $row['UseDate'];
        }
      }

      // Get event remarks
      $eventRemarks = sql_single("SELECT Remarks FROM event WHERE EventID = ".$eid);

      header('Content-Type: application/json');
      echo json_encode([
        'dates' => $dates,
        'songs' => array_values($songs),
        'hasMore' => $hasMore,
        'earliestDate' => $newEarliestDate,
        'eventRemarks' => $eventRemarks
      ]);
      exit;

    } else { // loadMore
      // Load more - just get usages for these dates
      $usageData = [];
      if (count($dates) > 0) {
        $oldestInRange = $dates[count($dates) - 1];
        $newestInRange = $dates[0];

        $usageSql = "SELECT h.SongID, h.UseDate
                     FROM history h
                     WHERE h.EventID = ".$eid."
                       AND h.UseDate >= '".mysqli_real_escape_string($db, $oldestInRange)."'
                       AND h.UseDate <= '".mysqli_real_escape_string($db, $newestInRange)."'
                     ORDER BY h.UseDate DESC";

        $usageResult = sqlquery_checked($usageSql);
        while ($row = mysqli_fetch_assoc($usageResult)) {
          $sid = $row['SongID'];
          if (!isset($usageData[$sid])) {
            $usageData[$sid] = [];
          }
          $usageData[$sid][] = $row['UseDate'];
        }
      }

      header('Content-Type: application/json');
      echo json_encode([
        'dates' => $dates,
        'usages' => $usageData,
        'hasMore' => $hasMore,
        'earliestDate' => $newEarliestDate
      ]);
      exit;
    }
  } elseif ($action === 'loadSession') {
    $ud = mysqli_real_escape_string($db, $_REQUEST['ud'] ?? '');
    if (!$eid || !$ud) { exit; }
    $result = sqlquery_checked(
      "SELECT UseOrder, history.SongID, history.Sections, history.Languages, OrigTitle, AltTitle, Tempo, SongKey, Audio, " .
      "IF(EXISTS(SELECT 1 FROM section s2 WHERE s2.SongID=song.SongID)," .
      "EXISTS(SELECT 1 FROM section s2 WHERE s2.SongID=song.SongID AND s2.Lyrics REGEXP '\\\\[[^rRnN]')," .
      "song.Lyrics REGEXP '\\\\[[^rRnN]') AS Chords FROM history LEFT JOIN song ON song.SongID = history.SongID " .
      "WHERE EventID=$eid AND UseDate='$ud' ORDER BY UseOrder"
    );
    // For the popup title. Any section detail means the layout page saved it (task.php never does);
    // cues ("c123") without any SectionIDs don't count.
    $detail = (int)sql_single("SELECT EXISTS(SELECT 1 FROM history WHERE EventID=$eid AND UseDate='$ud' AND Sections REGEXP '(^|,)[0-9]')");
    echo "<table id='session-table' data-detail='$detail'>\n";
    echo "<tr><th></th><th>" . _('Title') . "</th>" .
      "<th><input type='checkbox' id='checkall' title='" . htmlspecialchars(_('Check/uncheck all'), ENT_QUOTES, 'UTF-8') . "'></th>" .
      "<th>" . _('Language') . "</th><th>" . _('Key') . "</th><th>" . _('Tempo') . "</th></tr>\n";
    $langLabel = ['en' => _('English'), 'jp' => _('Japanese'), 'en,jp' => _('Both')];
    $cues = array_column(mysqli_fetch_all(sqlquery_checked("SELECT CONCAT('c',CueID), Name FROM cue")), 1, 0);   // "c123" => name
    while ($r = mysqli_fetch_object($result)) {
      $sid = intval($r->SongID);
      $checked = in_array($sid, $_SESSION['basket'] ?? [], true) ? ' checked' : '';
      echo "<tr>\n";
      echo "  <td>" . intval($r->UseOrder) . "</td>\n";
      $title = htmlspecialchars(title_combo($r->OrigTitle, $r->AltTitle), ENT_QUOTES, 'UTF-8');
      echo "  <td style='white-space:nowrap'><a href='song.php?sid=$sid' target='_blank' class='session-title' title='$title'>$title</a>";
      if (!empty($r->Audio)) echo "&nbsp;<img src='graphics/audio.gif' height='16' width='16' alt=''>";
      if (!empty($r->Chords)) echo "&nbsp;<img src='graphics/guitar.gif' height='16' width='16' alt=''>";
      $song_cues = array_filter(array_map(fn($id) => $cues[$id] ?? '', explode(',', $r->Sections)), 'strlen');
      if ($song_cues) echo "<div class='session-cues'>" . htmlspecialchars(implode(', ', $song_cues), ENT_QUOTES, 'UTF-8') . "</div>";
      echo "</td>\n";
      echo "  <td style='text-align:center'><input type='checkbox' class='row-cb' name='$sid'$checked></td>\n";
      echo "  <td style='white-space:nowrap'>" . ($langLabel[$r->Languages] ?? '') . "</td>\n";
      echo "  <td style='white-space:nowrap'>" . d2h($r->SongKey) . "</td>\n";
      // _('') would return the catalog header, so an empty Tempo is left alone.
      echo "  <td>" . ($r->Tempo != '' ? d2h(_($r->Tempo)) : '') . "</td>\n";
      echo "</tr>\n";
    }
    echo "</table>\n";
    exit;
  } elseif ($action === 'deleteSession') {
    header('Content-Type: application/json');
    if ($_SESSION['access'] < 1) {
      echo json_encode(['success' => false, 'error' => _('Access denied.')]);
      exit;
    }
    $ud = mysqli_real_escape_string($db, $_REQUEST['ud'] ?? '');
    if (!$eid || !$ud) {
      echo json_encode(['success' => false, 'error' => 'Missing parameters.']);
      exit;
    }
    sqlquery_checked("DELETE FROM history WHERE EventID=$eid AND UseDate='$ud'");
    echo json_encode(['success' => true, 'deleted' => mysqli_affected_rows($db)]);
    exit;
  }
}

// Regular page load
pageheader(_("Song Use Chart"), 1);
?>
<style>
    td.sticky-col { text-align:left !important; }
    #session-dialog-content { overflow-x: auto; }
    #session-dialog-content a.session-title {
      display: inline-block;
      max-width: 50vw;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
      vertical-align: bottom;
    }
    #session-dialog-content .session-cues { max-width: 50vw; padding-left: 1em; font-size: 85%; white-space: normal; }
    /* Sort-direction arrows on the sort buttons (like tablesorter column headers):
       active button shows a single ▲/▼, the others a faint double triangle. */
    .sort-arrow {
      display: inline-flex;
      flex-direction: column;
      align-items: center;
      line-height: 0.5;
      font-size: 0.62em;
      margin-left: 6px;
      vertical-align: middle;
    }
    .sort-arrow::before { content: '\25B2'; }  /* ▲ */
    .sort-arrow::after  { content: '\25BC'; }  /* ▼ */
    .sort-btn .sort-arrow::before,
    .sort-btn .sort-arrow::after { opacity: 0.35; }
    .sort-btn.sort-asc  .sort-arrow::before { opacity: 1; }
    .sort-btn.sort-asc  .sort-arrow::after  { visibility: hidden; }
    .sort-btn.sort-desc .sort-arrow::after  { opacity: 1; }
    .sort-btn.sort-desc .sort-arrow::before { visibility: hidden; }
    #delete-session-btn {
      display: block;
      margin: 0.6em 0 0 0;
      padding: 2px 10px;
      background: var(--secondary-dark);
      color: white;
      border: 1px solid var(--secondary-medium);
      font-weight: bold;
      font-size: 80%;
      cursor: pointer;
    }
    #delete-session-btn:hover { background: var(--secondary-medium); }
</style>

<h1><?=_("Song Use Chart")?></h1>
<form name="eform">
  <p style="display: inline-block; margin-right: 20px;">
    <?= _("Event:") ?> <select size="1" name="event" onchange="loadChart();">
<?php if (empty($_SESSION['default_event'])): ?>
      <option value=""><?= _("Select an event...") ?></option>
<?php endif; ?>
<?php
// Build option list from event table contents
$result = sqlquery_checked('SELECT * FROM event ORDER BY '.
      (isset($_SESSION['default_event'])?'IF (EventID='.$_SESSION['default_event'].',0,1), ':'') . 'Active DESC, Event');
while ($row = mysqli_fetch_object($result)) {
  echo '      <option class="'.($row->Active ? 'active' : 'inactive').'" value="'.$row->EventID.'">'.$row->Event.
      ($row->Active ? '' : ' ('._('archive').')') . "</option>\n";
}
?>
    </select>
  </p>
  <span id="event-description" style="font-weight: bold; display: none;"></span>
</form>

<div id="chart-controls" class="chart-controls" style="display: none;">
  <span class="sort-controls">
    <?= _("Sort by:") ?>
    <button class="sort-btn ui-state-active sort-asc ui-button ui-corner-all" data-sort="origTitle" onclick="sortSongs('origTitle')"><?= _("Original Title") ?><span class="sort-arrow"></span></button>
    <button class="sort-btn ui-button ui-corner-all" data-sort="altTitle" onclick="sortSongs('altTitle')"><?= _("Translated Title") ?><span class="sort-arrow"></span></button>
    <button class="sort-btn ui-button ui-corner-all" data-sort="count" onclick="sortSongs('count')"><?= _("Usage Count") ?><span class="sort-arrow"></span></button>
  </span>
  <button id="load-more-dates" class="ui-button ui-corner-all" style="display: none;" onclick="loadMoreDates()"><?= _("Load Earlier Dates") ?></button>
</div>

<div id="chart-container" style="display: none;">
  <!-- Chart will be built here -->
</div>

<div id="session-dialog" style="display:none">
  <div id="session-dialog-content"></div>
</div>

<?php load_scripts(['jquery', 'jqueryui']); ?>
<script type="text/javascript">
function song_session(eventid, usedate) {
  var $dlg = $('#session-dialog');
  var defaultWidth = Math.min(700, $(window).width() * 0.95);
  $dlg.dialog('option', 'width', defaultWidth);
  $('#session-dialog-content').html('<p><?=_('Loading...')?></p>');
  var eventName = $('select[name="event"] option:selected').text().replace(/\s*\([^)]+\)$/, '');
  currentSession = { eid: eventid, ud: usedate, eventName: eventName };
  $dlg.dialog('option', 'title', usedate + ' — ' + eventName);
  $dlg.dialog('open');
  $.get('event_use.php', {action: 'loadSession', eid: eventid, ud: usedate}, function(html) {
    $('#session-dialog-content').html(html);
    var detail = $('#session-table').data('detail') ? '<?=_('(section detail included)')?>' : '<?=_('(songs/languages only)')?>';
    $dlg.dialog('option', 'title', usedate + ' — ' + eventName + ' ' + detail);
    // Reposition after content loads (height may have changed)
    $dlg.dialog('widget').position({my: 'center top', at: 'center top+70', of: window});
    // Widen to fit table if it overflows horizontally
    var $content = $('#session-dialog-content');
    var overflow = $content[0].scrollWidth - $content[0].clientWidth;
    if (overflow > 0) {
      var newWidth = Math.min(defaultWidth + overflow + 4, $(window).width() * 0.95);
      $dlg.dialog('option', 'width', newWidth);
      $dlg.dialog('widget').position({my: 'center top', at: 'center top+70', of: window});
    }
  });
}

// Currently-open session, set when the popup opens so the delete button knows what to remove
var currentSession = { eid: null, ud: null, eventName: '' };

// Chart state
var chartState = {
  eid: null,
  dates: [],
  songs: [],
  songsById: {},
  sortBy: 'origTitle',
  sortDir: 'asc',
  hasMore: false,
  earliestLoaded: null
};

// Load chart for selected event
function loadChart() {
  var eid = document.eform.event.value;
  if (!eid) {
    document.getElementById('chart-container').style.display = 'none';
    document.getElementById('chart-controls').style.display = 'none';
    document.getElementById('event-description').style.display = 'none';
    return;
  }

  chartState.eid = eid;

  $.getJSON('event_use.php?action=loadChart&eid=' + eid, function(data) {
    if (data.error) {
      alert(data.error);
      return;
    }

    // Update state
    chartState.dates = data.dates;
    chartState.songs = data.songs;
    chartState.hasMore = data.hasMore;
    chartState.earliestLoaded = data.earliestDate;

    // Build songsById lookup
    chartState.songsById = {};
    chartState.songs.forEach(function(song) {
      chartState.songsById[song.id] = song;
    });

    // Show event description
    if (data.eventRemarks) {
      document.getElementById('event-description').textContent = '(' + data.eventRemarks + ')';
      document.getElementById('event-description').style.display = 'inline';
    } else {
      document.getElementById('event-description').style.display = 'none';
    }

    // Show controls and container
    document.getElementById('chart-controls').style.display = 'flex';
    document.getElementById('chart-container').style.display = 'block';

    // Show/hide load more button
    document.getElementById('load-more-dates').style.display = chartState.hasMore ? 'inline-block' : 'none';

    // Reset sort to default. Clear sortBy first so sortSongs() takes the
    // "new column" branch (sets asc) rather than toggling the direction.
    chartState.sortBy = null;

    // Sort and render
    sortSongs('origTitle');
  });
}

// Load more dates
function loadMoreDates() {
  if (!chartState.hasMore) return;

  var btn = document.getElementById('load-more-dates');
  btn.disabled = true;
  btn.textContent = '<?= _("Loading...") ?>';

  $.getJSON('event_use.php?action=loadMore&eid=' + chartState.eid +
    '&earliest=' + encodeURIComponent(chartState.earliestLoaded), function(data) {
    // Add new dates
    chartState.dates = chartState.dates.concat(data.dates);

    // Update song usages
    for (var sid in data.usages) {
      if (chartState.songsById[sid]) {
        chartState.songsById[sid].usages = chartState.songsById[sid].usages.concat(data.usages[sid]);
      }
    }

    chartState.hasMore = data.hasMore;
    chartState.earliestLoaded = data.earliestDate;

    // Re-render
    renderTable();

    if (!chartState.hasMore) {
      btn.style.display = 'none';
    } else {
      btn.disabled = false;
      btn.textContent = '<?= _("Load Earlier Dates") ?>';
    }
  });
}

// Calculate usage count
function getUsageCount(song) {
  return song.usages ? song.usages.length : 0;
}

// Sort songs
function sortSongs(by) {
  if (chartState.sortBy === by) {
    chartState.sortDir = (chartState.sortDir === 'asc') ? 'desc' : 'asc';
  } else {
    chartState.sortBy = by;
    chartState.sortDir = (by === 'count') ? 'desc' : 'asc';
  }

  chartState.songs.sort(function(a, b) {
    var valA, valB;

    if (by === 'count') {
      valA = getUsageCount(a);
      valB = getUsageCount(b);
    } else if (by === 'altTitle') {
      valA = a.altTitle || '';
      valB = b.altTitle || '';
    } else { // origTitle
      valA = a.origTitle || '';
      valB = b.origTitle || '';
    }

    var result;
    if (by === 'count') {
      result = valA - valB;
    } else {
      result = valA.localeCompare(valB, undefined, {sensitivity: 'base'});
    }

    return chartState.sortDir === 'asc' ? result : -result;
  });

  renderTable();
}

function escHtml(s) {
  return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// Render the table
function renderTable() {
  var container = document.getElementById('chart-container');

  // Build date headers
  var headerHTML = '<th class="sticky-corner"><?= _("Song (Count)") ?></th>';
  chartState.dates.forEach(function(date) {
    headerHTML += '<th class="sticky-header"><a href="javascript:song_session(' +
      chartState.eid + ', \'' + date + '\');">' +
      date.substr(0, 4) + '<br>' + date.substr(5) + '</a></th>';
  });

  // Build table rows
  var rowsHTML = '';
  chartState.songs.forEach(function(song) {
    var count = getUsageCount(song);
    var usageSet = {};
    if (song.usages) {
      song.usages.forEach(function(date) {
        usageSet[date] = true;
      });
    }

    // The count stays outside the link, which is what gets cut short on narrow screens.
    var title = escHtml(song.title || song.origTitle || '<?=_('Untitled')?>');
    rowsHTML += '<tr><td class="sticky-col"><a href="song.php?sid=' + song.id +
      '" target="_blank" title="' + title + '">' + title + '</a> (' + count + ')</td>';

    chartState.dates.forEach(function(date) {
      if (usageSet[date]) {
        rowsHTML += '<td class="used">*</td>';
      } else {
        rowsHTML += '<td></td>';
      }
    });

    rowsHTML += '</tr>';
  });

  container.innerHTML =
    '<div class="use-chart-container">' +
    '<table class="use-chart">' +
    '<thead><tr id="date-header-row">' + headerHTML + '</tr></thead>' +
    '<tbody>' + rowsHTML + '</tbody>' +
    '</table></div>';

  updateSortButtons();
  sizeChartContainer();
}

// Size the scroll container so it ends just above the bottom of the window.
// The container sits below a variable-height header (nav, title, event form,
// sort controls), so a fixed vh value either overflows the window or leaves a
// gap. Measuring the container's actual top keeps it tracking the window.
function sizeChartContainer() {
  var el = document.querySelector('.use-chart-container');
  if (!el || el.offsetParent === null) return; // not rendered / hidden
  var top = el.getBoundingClientRect().top;
  el.style.maxHeight = Math.max(window.innerHeight - top - 16, 200) + 'px';
}

// Highlight the active sort button and point its arrow in the current direction
function updateSortButtons() {
  $('.sort-btn').each(function() {
    var $btn = $(this);
    $btn.removeClass('ui-state-active sort-asc sort-desc');
    if ($btn.attr('data-sort') === chartState.sortBy) {
      $btn.addClass('ui-state-active ' + (chartState.sortDir === 'asc' ? 'sort-asc' : 'sort-desc'));
    }
  });
}

$(function() {
  $('#session-dialog').dialog({
    autoOpen: false,
    modal: false,
    dialogClass: 'session-dialog-wrapper',
    width: Math.min(700, $(window).width() * 0.95),
    maxHeight: $(window).height() * 0.85,
    position: {my: 'center top', at: 'center top+70', of: window},
    create: function() {
      $(this).dialog('widget').find('.ui-dialog-buttonset').css('float', 'none');
    },
    buttons: [
      {
        text: '<?=_('Update basket according to checkboxes')?>',
        click: function() {
          var checked = [], unchecked = [];
          $('#session-dialog-content .row-cb').each(function() {
            ($(this).prop('checked') ? checked : unchecked).push($(this).attr('name'));
          });
          $.post('ajax_request.php', {
            action: 'BasketUpdate',
            checked_ids: checked.join(','),
            unchecked_ids: unchecked.join(',')
          }, function(r) {
            if (r.success && window.updateBasketCount) window.updateBasketCount(r.basketCount);
          }, 'json');
        }
      },
      {
        text: '<?=_('Go to task page with this session')?>',
        click: function() {
          var sids = [];
          $('#session-dialog-content .row-cb').each(function() { sids.push($(this).attr('name')); });
          if (sids.length) window.location.href = 'task.php?sid_list=' + sids.join(',');
        }
      },
      {
        text: '<?=_('Open as a song plan')?>',
        id: 'session-plan-btn',
        click: function() {
          window.location.href = 'pdflayout.php?eid=' + currentSession.eid + '&ud=' + currentSession.ud;
        }
      }
<?php if ($_SESSION['access'] > 0): ?>
      ,{
        text: '<?=_('Remove this session from usage history')?>',
        id: 'delete-session-btn',
        click: function() {
          var msg = '<?=_('Remove all usage records for "%event%" on %date%?')?>'
                  .replace('%event%', currentSession.eventName)
                  .replace('%date%', currentSession.ud);
          if (!confirm(msg)) return;
          $.post('event_use.php',
            { action: 'deleteSession', eid: currentSession.eid, ud: currentSession.ud },
            function(r) {
              if (r && r.success) {
                $('#session-dialog').dialog('close');
                loadChart();
              } else {
                alert((r && r.error) ? r.error : '<?=_('Could not delete the session.')?>');
              }
            }, 'json');
        }
      }
<?php endif; ?>
    ]
  });
  $('#session-dialog').on('change', '#checkall', function() {
    $('#session-dialog-content .row-cb').prop('checked', this.checked);
  });

  $(window).on('resize', sizeChartContainer);

  // When a default event is set, the placeholder option is omitted, so the
  // default event is preselected — load its chart automatically.
  if (document.eform.event.value) {
    loadChart();
  }
});
</script>
<?php
footer();
?>
