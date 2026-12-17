<?php
include("functions.php");
include("accesscontrol.php");

// AJAX dispatcher: sub-action endpoints for this page
if (!empty($_REQUEST['ajax'])) {
  $action = $_REQUEST['action'] ?? '';
  switch ($action) {
    case 'usage': task_usage(); break;
    case 'pdf':   task_pdf();   break;
    case 'tag':   task_tag();   break;
  }
  exit;
}

function task_usage() {
  global $db;
  if ($_SESSION['access'] < 1) {
    echo '<p class="alert">'._('Access denied.').'</p>';
    return;
  }
  $sids = array_values(array_filter(array_map('intval', explode(',', $_POST['sid_list'] ?? ''))));
  if (!$sids) { echo '<p class="alert">'._('Your list is empty.').'</p>'; return; }
  $sid_list = implode(',', $sids);

  // A song with sections in exactly one language needs no asking; any other gets a choice.
  $titles = []; $known = [];
  $result = sqlquery_checked("SELECT SongID, OrigTitle, AltTitle FROM song WHERE SongID IN ($sid_list)");
  while ($row = mysqli_fetch_object($result)) {
    $titles[$row->SongID] = title_combo($row->OrigTitle, $row->AltTitle);
    $langs = song_languages((object)['SongID' => $row->SongID, 'Lyrics' => '']);
    if (count($langs) == 1) $known[$row->SongID] = $langs[0];
  }

  if (isset($_POST['save_history'])) {
    $event_id = intval($_POST['event_id'] ?? 0);
    $use_date = $_POST['use_date'] ?? '';
    $rows = [];
    foreach ($sids as $i => $sid) {
      $lang = $known[$sid] ?? ($_POST['lang'][$i] ?? '');
      if (!in_array($lang, ['en', 'jp', 'en,jp'], true)) $event_id = 0;
      $rows[] = [$sid, '', $lang];
    }
    if (!$event_id || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $use_date)) {
      echo '<p class="alert">'._('Choose an event, a date, and a language for each song that asks for one.').'</p>';
      return;
    }
    if (!isset($_POST['confirmed'])) {
      $result = sqlquery_checked("SELECT song.OrigTitle, song.AltTitle, history.UseOrder FROM history LEFT JOIN song".
      " ON history.SongID=song.SongID WHERE EventID=$event_id AND UseDate='$use_date' ORDER BY UseOrder");
      if (mysqli_num_rows($result) > 0) {
        ?>
        <h4><?=_('There is already a song session for this event and date that will be overwritten:')?></h4>
        <ol style="margin:0.5em 0 1em 3em;">
          <?php
          while ($row = mysqli_fetch_object($result)) {
            echo "          <li>".htmlspecialchars(title_combo($row->OrigTitle, $row->AltTitle), ENT_QUOTES, 'UTF-8')."</li>\n";
          }
          ?>
        </ol>
        <p style="margin-bottom:1em"><?=_('If you intended a different event or date, you can click "Record Past Usage" again and try again.')?></p>
        <form action="task.php" method="post">
          <input type="hidden" name="action" value="usage">
          <input type="hidden" name="ajax" value="1">
          <input type="hidden" name="sid_list" value="<?=$sid_list?>">
          <input type="hidden" name="event_id" value="<?=$event_id?>">
          <input type="hidden" name="use_date" value="<?=$use_date?>">
<?php foreach ($rows as $i => $r) { ?>
          <input type="hidden" name="lang[<?=$i?>]" value="<?=$r[2]?>">
<?php } ?>
          <input type="hidden" name="confirmed" value="1">
          <input type="submit" name="save_history" class="ui-button ui-corner-all" value="<?=_('Yes, replace with new selected songs')?>">
        </form>
<?php
        return;
      }
    }

    echo "<h3>";
    if (save_usage_session($event_id, $use_date, $rows) > 0) echo _("Old usage records deleted.").'<br>';
    echo sprintf(_('%s new usage records added.'), count($rows));
    echo "</h3>";
    return;
  }
  ?>
  <div>
    <p class="usage-note"><?=_('Songs only, without sections. To plan a service, save song usage on the Song Plan page instead.')?></p>
    <form action="task.php" method="post" name="hform" onsubmit="return validate();">
      <input type="hidden" name="action" value="usage">
      <input type="hidden" name="ajax" value="1">
      <input type="hidden" name="sid_list" value="<?=$sid_list?>">
      <div style="display:flex; flex-wrap:wrap; gap:0.5em 2em; align-items:flex-start;">
        <div>
          <h5><?=_('Event:')?></h5>
<?php
  $result = sqlquery_checked('SELECT * FROM event WHERE Active=1 ORDER BY '.
      (isset($_SESSION['default_event'])?'IF (EventID='.$_SESSION['default_event'].',0,1), ':''). 'Event');
  while ($row = mysqli_fetch_object($result)) {
    echo '<label'.($row->Remarks!==''?' title="'.escape_quotes($row->Remarks).'"':'').
        ' style="display:block; margin-left:1em;"><input type="radio" name="event_id" value="'.$row->EventID.'"'.
        ((isset($_SESSION['default_event']) && $row->EventID==$_SESSION['default_event'])?' checked':'').'> '.
        escape_quotes($row->Event)."</label>\n";
  }
?>
        </div>
        <div>
          <h5><label><?=_('Date Used:')?> <input type="text" name="use_date" id="use_date" value="" size="12" maxlength="10"></label></h5>
          <div style="margin-top:1em"><input type="submit" name="save_history" class="ui-button ui-corner-all" value="<?=_('Save song usage')?>"></div>
        </div>
        <div>
          <h5><?=_('Language sung:')?></h5>
          <table class="pat-picker">
<?php foreach ($sids as $i => $sid) {
        if (!isset($titles[$sid])) continue; ?>
            <tr><td class="pat-title"><?=htmlspecialchars($titles[$sid], ENT_QUOTES, 'UTF-8')?></td>
<?php   if (isset($known[$sid])) { ?>
              <td><?=$known[$sid] === 'jp' ? _('Japanese') : _('English')?></td></tr>
<?php   } else { ?>
              <td><select name="lang[<?=$i?>]" class="lang-choice">
                <option value=""><?=_('Select...')?></option>
                <option value="en"><?=_('English')?></option>
                <option value="jp"><?=_('Japanese')?></option>
                <option value="en,jp"><?=_('Both')?></option>
              </select></td></tr>
<?php   }
      } ?>
          </table>
        </div>
      </div>
    </form>
  </div>
  <script>
  $(function() {
    $("#use_date").datepicker({ dateFormat: "yy-mm-dd"});
  });
  function validate() {
    var date = $('#use_date');
    if (date.val() === '') {
      alert('<?=_("You must enter a date.")?>');
      date.click();
      return false;
    }
    try { $.datepicker.parseDate('yy-mm-dd', date.val()); }
    catch(error) {
      alert('<?=_("Date is invalid.")?>');
      return false;
    }
    var unchosen = $('select.lang-choice').filter(function() { return $(this).val() === ''; });
    if (unchosen.length) {
      alert('<?=_("Choose a language for each song in the list.")?>');
      unchosen.first().focus();
      return false;
    }
  }
  </script>
  <?php
}

function task_pdf() {
  global $db, $sid_list;
  $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $sid_list)))));
  if (empty($ids)) { echo '<p class="alert">'._('Your list is empty.').'</p>'; return; }
  $idcsv = implode(',', $ids);
  $res = sqlquery_checked("SELECT * FROM song WHERE SongID IN ($idcsv) ORDER BY FIELD(SongID,$idcsv)");
  ?>
  <h3><?=_('Choose an arrangement for each song, then go on to the song plan.')?></h3>
  <form action="pdflayout.php" method="get" name="optionsform" target="_blank">
    <input type="hidden" name="sid_list" value="<?=htmlspecialchars($sid_list, ENT_QUOTES)?>">
    <table class="pat-picker">
<?php
  while ($song = mysqli_fetch_object($res)) {
    $sid = (int)$song->SongID;
    $opts = '';
    if (song_has_sections($sid)) {
      $first = true;
      foreach (get_song_patterns($song) as $p) {   // stored arrangements, default first
        $opts .= '<option value="p'.$p->id.'"'.($first ? ' selected' : '').'>'.htmlspecialchars($p->label, ENT_QUOTES).'</option>';
        $first = false;
      }
      $opts .= '<option value="all"'.($first ? ' selected' : '').'>'._('All sections, once each').'</option>';
    } else {
      $opts .= '<option value="allparts" selected>'._('All sections, once each').'</option>';
      if ($song->Pattern != '')
        $opts .= '<option value="pattern">'.sprintf(_('Full arrangement (%s)'), htmlspecialchars($song->Pattern, ENT_QUOTES)).'</option>';
    }
    echo '      <tr><td class="pat-title">'.htmlspecialchars(title_combo($song->OrigTitle, $song->AltTitle), ENT_QUOTES, 'UTF-8').
         ($song->NeedsWork ? ' <span title="'._('Needs review').'">&#9888;</span>' : '').
         '</td><td><select name="pat'.$sid.'">'.$opts."</select></td></tr>\n";
  }
?>
    </table>
    <div style="margin-top:1em; display:flex; flex-wrap:wrap; gap:1em 2em; align-items:center;">
      <input type="submit" name="submit" class="ui-button ui-corner-all" value="<?=_('Go to Song Plan')?>">
    </div>
  </form>
  <?php
}

function task_tag() {
  global $db, $sid_list, $tagid, $tag;
  if ($_SESSION['access'] < 1) {
    echo '<p class="alert">'._('Access denied.').'</p>';
    return;
  }
  if (!empty($_POST['save_tag'])) {
    if ($tagid == "new") {
      $sql = "INSERT INTO tag (Tag) VALUES ('".mysqli_real_escape_string($db, $tag)."')";
      if (!$result = mysqli_query($db,$sql)) {
        echo("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b><br>($sql)");
        return;
      }
      if (mysqli_affected_rows($db) > 0) {
        $tagid = mysqli_insert_id($db);
        echo "<h3>"._('New tag successfully added.')."</h3>";
      } else {
        echo _('The tag was not added for some reason.')."<br>";
        return;
      }
    }
    $sid_array = explode(",",$sid_list);
    $num_sids = count($sid_array);
    $num_previous = 0;
    for ($i=0; $i<$num_sids; $i++) {
      $sql = "SELECT * FROM songtag WHERE SongID=".intval($sid_array[$i])." AND TagID=".intval($tagid);
      if (!$result = mysqli_query($db,$sql)) {
        echo("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b><br>($sql)");
        return;
      }
      if (mysqli_num_rows($result) == 1) {
        $num_previous++;
      } else {
        $sql = "INSERT INTO songtag (SongID,TagID) VALUES (".
             intval($sid_array[$i]).",".intval($tagid).")";
        if (!$result = mysqli_query($db,$sql)) {
          echo("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b><br>($sql)");
          return;
        }
      }
    }
    echo "<h3>".sprintf(_('Tag added to %s songs.'), ($num_sids - $num_previous))."</h3>";
    if ($num_previous > 0) {
      echo "<p>".sprintf(_('(%s songs in this list already included this tag.)'), $num_previous)."</p>";
    }
    return;
  }
  ?>
  <div>
    <h3><?=_('Choose existing tag, or choose New and fill in new tag name:')?></h3>
    <form action="task.php" method="post" name="tagform" onsubmit="return validate();">
      <input type="hidden" name="action" value="tag">
      <input type="hidden" name="ajax" value="1">
      <input type="hidden" name="sid_list" value="<?=$sid_list?>">
      <div style="display:flex; flex-wrap:wrap; gap:1em 2em; align-items:flex-end;">
        <div>
          <label><?=_('Tag')?>:
            <select name="tagid" id="tagid" size="1">
              <option value="" selected><?=_('Select a tag...')?></option>
              <option value="new"><?=_('New Tag (input name)')?></option>
<?php
  $result = sqlquery_checked("SELECT * FROM tag ORDER BY Tag");
  while ($row = mysqli_fetch_object($result)): ?>
              <option value="<?=$row->TagID?>"><?=htmlspecialchars($row->Tag, ENT_QUOTES, 'UTF-8')?></option>
<?php endwhile; ?>
            </select>
          </label>
          <div id="newtag-row" style="display:none; margin-top:0.5em;">
            <label><?=_('New Tag Name:')?> <input type="text" name="tag" size="35" maxlength="50"></label>
          </div>
        </div>
        <div>
          <input type="submit" name="save_tag" class="ui-button ui-corner-all" value="<?=_('Add This Tag to These Songs')?>">
        </div>
      </div>
    </form>
  </div>
  <script>
  $(function() {
    $("#tagid").on("change", function() {
      $("#newtag-row").toggle($(this).val() === "new");
    });
  });
  function validate() {
    if (document.tagform.tagid.value === "new" && document.tagform.tag.value === "") {
      alert("<?=_('Tag name cannot be blank.')?>");
      document.tagform.tag.focus();
      return false;
    }
    return true;
  }
  </script>
  <?php
}

if (empty($sid_list) && empty($_SESSION['basket'])) {
  pageheader(_("Tasks"), 1);
  echo '<p><b>'._('Your basket is empty.  Add songs to your basket from the Search page or a song detail page, then return here to put them in order and do tasks.').'</b></p>';
  footer();
  exit;
}
pageheader(_("Tasks"), 1);
?>
<style>
  #task-container { display:flex; flex-wrap:wrap; gap:1em; align-items:flex-start; }
  #task-list-side { flex:0 0 auto; min-width:320px; }
  #task-actions   { flex:0 0 auto; min-width:240px; border:1px solid #999999; padding:0 10px; text-align:center; }
  #task-actions .action-btn { margin:0 0 10px 0; }
  #task-actions .action-hint { display:block; max-width:18em; margin:-6px auto 14px; font-size:0.8em; color:#666; }
  .usage-note { color:#666; font-style:italic; margin:0 0 0.5em; }
  #tagged { border:1px #999999 solid; margin:0; padding:3px; background-color:#EEEEEE; }
  #tagged li { border:1px #999999 solid; margin:1px; padding:2px 4px; white-space:nowrap; background-color:White; }
  #tagged li span.songid { display:none; }
  #tagged li span.tempoFast { color:#F00000; }
  #tagged li span.tempoMedium { color:#A08000; }
  #tagged li span.tempoSlow { color:#0000F0; }
  #tagged li span.songtitle { font-weight:bold; }
  #tagged li img { margin-left:5px; cursor:pointer; }
  .drag-handle {
    display: inline-block;
    padding: 6px 6px;
    margin: -2px 6px -2px -4px;
    cursor: grab;
    color: #888;
    user-select: none;
    font-size: 22px;
    line-height: 1;
    vertical-align: middle;
  }
  .drag-handle:active { cursor: grabbing; }
  #ResultFrame {
    min-height: 100px;
    max-height: 500px;
    overflow-y: auto;
    resize: vertical;
    border: 1px solid #999999;
    padding: 1em;
    margin-top: 1em;
  }
  .pat-picker td { padding:3px 12px 3px 0; vertical-align:middle; }
  .pat-picker td.pat-title { font-weight:bold; }
  @media (max-width: 899px) {
    #task-list-side, #tagged { min-width: 0; max-width: 100%; }
    #tagged li { white-space: normal; }
    #tagged li div.left { float: none; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    #tagged li div.left.expanded { white-space: normal; }
  }
</style>

<h1><?=_('Tasks')?></h1>
<h3><?=_('Drag songs to reorder; click the Duplicate or Remove icons as needed. Then choose tasks from the buttons.')?></h3>
<div id="task-container">
  <div id="task-list-side">
    <ul id="tagged">
<?php
if (!empty($sid_list)) {
  $sql = "SELECT * FROM song WHERE SongID In (".$sid_list.") ORDER BY FIND_IN_SET(SongID,'".$sid_list."')";
} else {
  $basket_ids = implode(',', array_map('intval', $_SESSION['basket']));
  $sql = "SELECT * FROM song WHERE SongID IN ($basket_ids) ORDER BY OrigTitle";
}
if (!$result = mysqli_query($db,$sql)) {
  echo("<b>SQL Error ".mysqli_errno($db).": ".mysqli_error($db)."</b> ($sql)");
  exit;
}
while ($song = mysqli_fetch_object($result)) {
  echo '      <li>';
  echo '<div class="right"><img src="graphics/copy.gif" class="copy" alt="" title="'._('Duplicate').'">';
  echo '<img src="graphics/delete.gif" class="delete" alt="" title="'._('Remove').'"></div>';
  echo '<div class="left"><span class="drag-handle">&#9776;</span><span class="songid">'.$song->SongID.'</span>['.$song->SongKey.']';
  $title = htmlspecialchars(title_combo($song->OrigTitle, $song->AltTitle), ENT_QUOTES, 'UTF-8');
  echo '<span class="tempo'.$song->Tempo.'">['.($song->Tempo != '' ? _($song->Tempo) : '').']</span> <span class="songtitle" title="'.$title.'">'.$title.'</span></div>';
  echo '<div class="clear"></div>';
  echo "</li>\n";
}
?>
    </ul>
  </div>
  <div id="task-actions">
    <h3><?=_('Choose a task:')?></h3>
    <p><button type="button" class="action-btn ui-button ui-corner-all" data-action="pdf"><?=_('Prepare Song Plan')?></button>
      <span class="action-hint"><?=_('Sections, song usage, PDF, and slides')?></span></p>
    <?php if ($_SESSION['access'] > 0): ?>
    <p><button type="button" class="action-btn ui-button ui-corner-all" data-action="tag"><?=_('Add a Tag to all')?></button></p>
    <p><button type="button" class="action-btn ui-button ui-corner-all" data-action="usage"><?=_('Record past usage')?></button>
      <span class="action-hint"><?=_('Songs only, without sections. To plan a service, save song usage on the Song Plan page instead.')?></span></p>
    <?php endif; ?>
  </div>
</div>
<div id="ResultFrame"></div>

<?php load_scripts(['jquery', 'jqueryui']); ?>
<script src="js/jquery.ui.touch-punch.min.js?v=<?=filemtime('js/jquery.ui.touch-punch.min.js')?>"></script>
<script>
$(document).ready(function(){

  // Lock the song list to its initial content-based width so dragging
  // or removing songs doesn't cause the box to shrink (avoids the jitter
  // when the longest title is the one being moved). Skip on narrow viewports
  // so the box can fit the screen and titles can wrap.
  var $tagged = $("#tagged");
  if (window.matchMedia('(min-width: 900px)').matches) {
    $tagged.css("min-width", $tagged.outerWidth() + "px");
  }

  function buildSidList() {
    var items = [];
    $("#tagged li span.songid").each(function() { items.push($(this).text()); });
    return items.join(",");
  }

  $("#tagged").sortable({
    placeholder: "ui-state-highlight",
    forcePlaceholderSize: true,
    handle: ".drag-handle",
    update: function() { $("#ResultFrame").empty(); }
  });

  // Narrow screens cut long titles short; a tap shows the whole title (dragging uses the ☰ handle).
  $("#tagged").on("click", "li div.left", function(e) {
    if (!$(e.target).closest(".drag-handle").length) $(this).toggleClass("expanded");
  });

  $("#tagged").on("click", "img.copy", function() {
    var original = $(this).closest("li");
    $(original).after($(original).clone(true, true));
    $("#ResultFrame").empty();
  });
  $("#tagged").on("click", "img.delete", function() {
    $(this).closest("li").remove();
    $("#ResultFrame").empty();
  });

  $(".action-btn").on("click", function() {
    var sid_list = buildSidList();
    if (!sid_list) { alert("<?=_('Your list is empty.')?>"); return; }
    var action = $(this).data("action");
    $("#ResultFrame").html("<p><?=_('Loading...')?></p>");
    $.post("task.php", {sid_list: sid_list, action: action, ajax: 1}, function(r) {
      $("#ResultFrame").html(r);
    });
  });

  // Event-delegated AJAX resubmit of child forms loaded into #ResultFrame;
  // forms with target="_blank" pass through to native submit (new tab).
  // Track which submit button was clicked since .serialize() drops submit names.
  var submittedBtn = null;
  $("#ResultFrame").on("click", "input[type=submit], button[type=submit]", function() {
    submittedBtn = this;
  });
  $("#ResultFrame").on("submit", "form", function(e) {
    var target = $(this).attr("target") || "";
    if (target === "_blank" || target === "_top") return;
    if (e.isDefaultPrevented()) return;   // the form's own validate() said no
    e.preventDefault();
    var url  = $(this).attr("action") || "task.php";
    var data = $(this).serialize();
    if (submittedBtn && submittedBtn.name) {
      data += "&" + encodeURIComponent(submittedBtn.name) + "=" + encodeURIComponent(submittedBtn.value);
    }
    submittedBtn = null;
    data += "&ajax=1";
    $.post(url, data, function(r) { $("#ResultFrame").html(r); });
  });
});
</script>
<?php footer();?>
