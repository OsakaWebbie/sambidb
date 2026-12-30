<?php
include("functions.php");
include("accesscontrol.php");

// Section types, saved all at once in display order. types = JSON [{id, abbr, en, jp}, ...], id 0 = new;
// deleted = JSON [SectionTypeID, ...]
if (($_POST['action'] ?? '') === 'SectionTypesSave') {
  header('Content-Type: application/json; charset=utf-8');
  if ($_SESSION['access'] < 1) { echo json_encode(['success' => false, 'error' => _('Access denied.')]); exit; }
  $types = json_decode($_POST['types'] ?? '', true);
  $deleted = json_decode($_POST['deleted'] ?? '', true);
  $deleted = is_array($deleted) ? array_values(array_filter(array_map('intval', $deleted))) : [];
  if (!is_array($types) || (!$types && !$deleted)) { echo json_encode(['success' => false, 'error' => 'Missing parameters.']); exit; }
  $stored = [];
  $res = sqlquery_checked("SELECT SectionTypeID, Abbreviation FROM sectiontype");
  while ($r = mysqli_fetch_object($res)) $stored[(int)$r->SectionTypeID] = $r->Abbreviation;
  foreach ($deleted as $id)
    if (sql_single("SELECT COUNT(*) FROM section WHERE SectionTypeID=$id") > 0) {
      echo json_encode(['success' => false, 'error' => sprintf(_('Section type "%s" is used by a song, so it cannot be deleted.'), $stored[$id] ?? $id)]);
      exit;
    }
  $rows = []; $seen = [];   // $seen: lowercased abbreviation => row index
  foreach (array_values($types) as $i => $t) {
    $id = intval($t['id'] ?? 0);
    // Full-width letters/digits (IME left on) to half-width: the UNIQUE key treats them as equal anyway.
    $abbr = trim(mb_convert_kana((string)($t['abbr'] ?? ''), 'as'));
    $en = trim((string)($t['en'] ?? ''));
    $jp = trim((string)($t['jp'] ?? ''));
    $key = mb_strtolower($abbr);
    $err = ''; $field = 'abbr';
    if ($abbr === '') {
      $err = _('Every section type needs an abbreviation.');
    } elseif (preg_match('/\s/u', $abbr)) {
      $err = sprintf(_('An abbreviation cannot contain spaces: "%s"'), $abbr);
    } elseif (isset($seen[$key])) {
      $err = sprintf(_('Two section types have the abbreviation "%s".'), $abbr);
      if (($stored[$id] ?? null) === $abbr) $i = $seen[$key];   // point at the one that was edited
    } elseif ($en === '' || $jp === '') {
      $err = sprintf(_('Section type "%s" needs both an English and a Japanese label.'), $abbr);
      $field = $en === '' ? 'en' : 'jp';
    }
    if ($err !== '') { echo json_encode(['success' => false, 'error' => $err, 'row' => $i, 'field' => $field]); exit; }
    $seen[$key] = $i;
    $rows[] = [$id, $abbr, $en, $jp];
  }
  mysqli_begin_transaction($db);
  // Deletes first, so a deleted type's abbreviation can be given to another in the same save.
  if ($deleted) sqlquery_checked("DELETE FROM sectiontype WHERE SectionTypeID IN (".implode(',', $deleted).")");
  // Parked next, so two abbreviations can trade places without tripping the UNIQUE key.
  $ids = array_filter(array_column($rows, 0));
  if ($ids) sqlquery_checked("UPDATE sectiontype SET Abbreviation=CONCAT('~', SectionTypeID) WHERE SectionTypeID IN (".implode(',', $ids).")");
  $upd = mysqli_prepare($db, "UPDATE sectiontype SET Abbreviation=?, LabelEN=?, LabelJP=?, ListOrder=? WHERE SectionTypeID=?");
  $ins = mysqli_prepare($db, "INSERT INTO sectiontype (Abbreviation, LabelEN, LabelJP, ListOrder) VALUES (?,?,?,?)");
  foreach ($rows as $i => [$id, $abbr, $en, $jp]) {
    $order = ($i + 1) * 10;
    if ($id) {
      mysqli_stmt_bind_param($upd, 'sssii', $abbr, $en, $jp, $order, $id);
      mysqli_stmt_execute($upd);
    } else {
      mysqli_stmt_bind_param($ins, 'sssi', $abbr, $en, $jp, $order);
      mysqli_stmt_execute($ins);
      $rows[$i][0] = mysqli_insert_id($db);
    }
  }
  mysqli_stmt_close($upd);
  mysqli_stmt_close($ins);
  mysqli_commit($db);
  echo json_encode(['success' => true, 'message' => _('Section types saved.'),
                    'types' => array_map(fn($r) => ['id' => $r[0], 'abbr' => $r[1], 'en' => $r[2], 'jp' => $r[3]], $rows)]);
  exit;
}

// Cues, saved the same way. cues = JSON [{id, name, text}, ...], id 0 = new; deleted = JSON [CueID, ...]
if (($_POST['action'] ?? '') === 'CuesSave') {
  header('Content-Type: application/json; charset=utf-8');
  if ($_SESSION['access'] < 1) { echo json_encode(['success' => false, 'error' => _('Access denied.')]); exit; }
  $cues = json_decode($_POST['cues'] ?? '', true);
  $deleted = json_decode($_POST['deleted'] ?? '', true);
  $deleted = is_array($deleted) ? array_filter(array_map('intval', $deleted)) : [];
  if (!is_array($cues) || (!$cues && !$deleted)) { echo json_encode(['success' => false, 'error' => 'Missing parameters.']); exit; }
  $rows = [];
  foreach (array_values($cues) as $i => $c) {
    $name = jtrim((string)($c['name'] ?? ''));
    if ($name === '') { echo json_encode(['success' => false, 'error' => _('Every cue needs a name.'), 'row' => $i]); exit; }
    $rows[] = ['id' => intval($c['id'] ?? 0), 'name' => $name,
               'text' => jtrim(str_replace(["\r\n", "\r"], "\n", (string)($c['text'] ?? '')))];
  }
  mysqli_begin_transaction($db);
  foreach ($deleted as $id) {
    sqlquery_checked("UPDATE history SET Sections=TRIM(LEADING ',' FROM REGEXP_REPLACE(Sections, '(^|,)c$id(?=,|$)', '')) ".
                     "WHERE FIND_IN_SET('c$id', Sections)");
    sqlquery_checked("DELETE FROM cue WHERE CueID=$id");
  }
  foreach ($rows as $i => $r) {
    $order = ($i + 1) * 10;
    if ($r['id']) {
      mysqli_execute_query($db, "UPDATE cue SET Name=?, SlideText=?, ListOrder=? WHERE CueID=?", [$r['name'], $r['text'], $order, $r['id']]);
    } else {
      mysqli_execute_query($db, "INSERT INTO cue (Name, SlideText, ListOrder) VALUES (?,?,?)", [$r['name'], $r['text'], $order]);
      $rows[$i]['id'] = mysqli_insert_id($db);
    }
  }
  mysqli_commit($db);
  echo json_encode(['success' => true, 'message' => _('Cues saved.'), 'cues' => $rows]);
  exit;
}

pageheader(_("Database Settings"), 1);
?>
<style>
#status-msg {
  position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%);
  padding: 10px 16px; background: #2e7d32; color: white; border-radius: 4px;
  box-shadow: 0 2px 8px rgba(0,0,0,.2); z-index: 10000; display: none;
}
/* Browsers default fieldsets to min-width: min-content, so a 20em input would hold them wider than a phone. */
fieldset { min-width: 0; }
fieldset select { max-width: 100%; }
#types { list-style: none; margin: 0.5em 0; padding: 0; max-width: 44em; }
#types li {
  display: grid; grid-template-columns: 2em 7em 1fr 1fr 3.5em 1.5em; grid-template-areas: "h a en jp n d";
  gap: 4px 8px; align-items: center; padding: 3px 0; border-bottom: 1px solid #ddd; background: White;
}
#types li > :nth-child(1) { grid-area: h; }
#types li > :nth-child(2) { grid-area: a; }
#types li > :nth-child(3) { grid-area: en; }
#types li > :nth-child(4) { grid-area: jp; }
#types li > :nth-child(5) { grid-area: n; text-align: right; }
#types li > :nth-child(6) { grid-area: d; justify-self: end; }
#types .type-del { cursor: pointer; }
#types li.types-head { font-weight: bold; border-bottom-width: 2px; }
#types input { width: 100%; box-sizing: border-box; }
#types .drag-handle { cursor: grab; color: #888; font-size: 22px; line-height: 1; text-align: center; user-select: none; }
#types .drag-handle:active { cursor: grabbing; }
#types li.types-placeholder { background: #eef3fa; border: 1px dashed #9ab; }
@media (max-width: 600px) {
  #types li { grid-template-columns: 1.6em 6.5em 1fr 3.5em; grid-template-areas: "h a en n" "h a jp d"; gap: 4px 6px; }
}
#cues { list-style: none; margin: 0.5em 0; padding: 0; max-width: 44em; }
#cues li {
  display: grid; grid-template-columns: 2em 2fr 3fr 1.5em; grid-template-areas: "h n t d";
  gap: 4px 8px; align-items: center; padding: 3px 0; border-bottom: 1px solid #ddd; background: White;
}
#cues li > :nth-child(1) { grid-area: h; }
#cues li > :nth-child(2) { grid-area: n; }
#cues li > :nth-child(3) { grid-area: t; }
#cues li > :nth-child(4) { grid-area: d; justify-self: end; }
#cues .cue-del { cursor: pointer; }
#cues li.cues-head { font-weight: bold; border-bottom-width: 2px; }
#cues input, #cues textarea { width: 100%; box-sizing: border-box; }
#cues textarea { resize: vertical; }
#cues .drag-handle { cursor: grab; color: #888; font-size: 22px; line-height: 1; text-align: center; user-select: none; }
#cues .drag-handle:active { cursor: grabbing; }
#cues li.cues-placeholder { background: #eef3fa; border: 1px dashed #9ab; }
@media (max-width: 600px) {
  #cues li { grid-template-columns: 1.6em 1fr 1.5em; grid-template-areas: "h n d" "h t t"; gap: 4px 6px; }
}
</style>
<h1 id="title"><?=_("Database Settings")?></h1>

<?php if ($_SESSION['access'] > 0) { ?>
  <!-- TAGS -->

  <form name="tagform" id="tagform">
    <fieldset><legend><?=_("Tag Management")?></legend>
      <p><?=_('Select a tag to rename, and type its new name.&nbsp; Or select &quot;New Tag&quot; and type a new tag name.  Or select a tag to delete, and press Delete.')?></p>
      <select id="tagid" name="tagid" size="1">
        <option value="new"><?=_("New Tag...")?></option>
        <?php
        $result = sqlquery_checked("SELECT TagID,Tag FROM tag ORDER BY Tag");
        while ($row = mysqli_fetch_object($result))  echo "    <option value=\"".$row->TagID."\">".$row->Tag."</option>\n";
        ?>
      </select>
      <label class="label-n-input" style="margin-right:0"><?=_('Tag Name:')?>  <input type="text"
                                                                   id="tag" name="tag" style="width:20em" maxlength="60"></label>
      <div class="submits">
        <button type="button" id="tag_add_upd" class="ui-button ui-corner-all"><?=_("Add or Rename")?></button>
        <button type="button" id="tag_del" class="ui-button ui-corner-all" disabled><?=_("Delete")?></button>
      </div>
    </fieldset></form>

  <!-- EVENTS -->

  <form name="eventform" id="eventform">
    <fieldset><legend><?=_("Event Management")?></legend>
      <p><?=_('Fill in the information to add a new event.  Or select an event, and modify its info (name, remarks, and/or active status).  Or select an event to delete and press Delete.')?></p>
      <select id="eventid" name="eventid" size="1">
        <option value="new"><?=_("New Event...")?></option>
        <?php
        $result = sqlquery_checked("SELECT EventID,Event,Active FROM event ORDER BY Event");
        while ($row = mysqli_fetch_object($result))  echo "    <option class=\"".($row->Active ? "active" : "inactive").
            "\" value=\"".$row->EventID."\">".$row->Event."</option>\n";
        ?>
      </select>
      <label class="label-n-input" style="max-width:calc(100% - 2em)"><?=_('Event:')?> <input type="text" id="event" name="event" style="width:20em" maxlength="60"></label>
      <label class="label-n-checkbox"><input type="checkbox" id="active" name="active" checked><?=_("Currently Occurring Event")?></label>
      <div style="margin:0.4em 0;"><label for="remarks"><?=_('Description:')?></label><br>
        <textarea id="remarks" name="remarks" rows="3" style="width:100%; max-width:25em; box-sizing:border-box;"></textarea></div>
      <div class="submits">
        <button type="button" id="event_add_upd" class="ui-button ui-corner-all"><?=_("Add or Update")?></button>
        <button type="button" id="event_del" class="ui-button ui-corner-all" disabled><?=_("Delete")?></button>
      </div>
    </fieldset></form>

  <div id="event-archive-dialog" title="<?=_("Caution")?>" style="display:none;">
    <p id="archive-intro"></p>
    <ul style="margin:0.5em 0 1em 1.5em; list-style:disc">
      <li id="archive-church"><?=_('the church as a whole')?></li>
      <li id="archive-users"><?=_('users:')?> <span></span></li>
    </ul>
    <p><label><input type="radio" name="archive_defaults" value="change"> <?=_('Change their default event to:')?></label>
      <select id="archive-event" size="1"></select></p>
    <p><label><input type="radio" name="archive_defaults" value="keep"> <span id="archive-keep"></span></label></p>
  </div>

  <div id="event-del-dialog" title="<?=_("Caution")?>" style="display:none;">
    <p id="event-del-name" style="font-weight:bold;"></p>
    <p id="event-del-msg"></p>
  </div>

  <!-- PDF LAYOUT PRESETS -->

  <fieldset><legend><?=_("PDF Layout Presets")?></legend>
    <p><?=_('The presets on the Song Plan page: page size, columns, font sizes and so on for each kind of PDF your church uses.')?></p>
    <div class="submits"><a href="pdfformat_edit.php" class="ui-button ui-corner-all"><?=_("Edit presets")?></a></div>
  </fieldset>

  <!-- SECTION TYPES -->

  <fieldset><legend><?=_("Section Types")?></legend>
    <p><?=sprintf(_('Edit abbreviations and labels, drag &#9776; to change the order of the Type menu on the song edit page, add a section type, or delete one with %s (only possible when no song uses it). Nothing changes until you press Save; leaving the page without saving discards your changes. The abbreviation is the short code shown in arrangements, and the number of songs opens a list of them.'),
                  '<img src="graphics/delete.gif" alt="" style="vertical-align:middle">')?></p>
    <ul id="types">
      <li class="types-head"><span></span><span><?=_("Abbreviation")?></span><span><?=_("English")?></span><span><?=_("Japanese")?></span><span><?=_("Songs")?></span><span></span></li>
      <?php
      // A used type links to its songs; only an unused one gets the delete icon.
      function type_row($id, $abbr, $en, $jp, $songs) {
        return '<li class="type" data-id="'.$id.'"><span class="drag-handle">&#9776;</span>'.
               '<input type="text" class="type-abbr" maxlength="8" value="'.htmlspecialchars($abbr, ENT_QUOTES).'">'.
               '<input type="text" class="type-en" maxlength="40" value="'.htmlspecialchars($en, ENT_QUOTES).'">'.
               '<input type="text" class="type-jp" maxlength="40" value="'.htmlspecialchars($jp, ENT_QUOTES).'">'.
               '<span>'.($songs ? '<a href="list.php?stype='.$id.'&amp;nofilter=1" target="_blank">'.$songs.'</a>' : '0').'</span>'.
               ($songs ? '<span></span>' : '<img src="graphics/delete.gif" class="type-del" alt="" title="'._('Delete').'">').
               "</li>\n";
      }
      $result = sqlquery_checked("SELECT t.SectionTypeID, t.Abbreviation, t.LabelEN, t.LabelJP, COUNT(DISTINCT s.SongID) AS songs ".
                                 "FROM sectiontype t LEFT JOIN section s ON s.SectionTypeID=t.SectionTypeID ".
                                 "GROUP BY t.SectionTypeID ORDER BY t.ListOrder, t.SectionTypeID");
      while ($t = mysqli_fetch_object($result))
        echo '      '.type_row($t->SectionTypeID, $t->Abbreviation, $t->LabelEN, $t->LabelJP, (int)$t->songs);
      ?>
    </ul>
    <template id="type-template"><?=type_row(0, '', '', '', 0)?></template>
    <div class="submits">
      <button type="button" id="types_add" class="ui-button ui-corner-all"><?=_("Add a Section Type")?></button>
      <button type="button" id="types_save" class="ui-button ui-corner-all" disabled><?=_("Save")?></button>
    </div>
  </fieldset>

  <!-- CUES -->

  <fieldset><legend><?=_("Cues")?></legend>
    <p><?=_('A cue marks the point in a song plan where something else happens, such as prayer or the message. Its name appears in the song plan and in PDFs. Its slide text makes a title slide: one or more lines of text, and then, if you like, smaller lines of extra information, each starting with "[n]". A cue with only a name and no slide text will appear in PDFs but won\'t generate a slide.')?></p>
    <p><?=sprintf(_('Drag &#9776; to change the order of the Cue menu on the Song Plan page, add a cue, or delete one with %s. Nothing changes until you press Save; leaving the page without saving discards your changes.'),
                  '<img src="graphics/delete.gif" alt="" style="vertical-align:middle">')?></p>
    <ul id="cues">
      <li class="cues-head"><span></span><span><?=_("Name")?></span><span><?=_("Slide text")?></span><span></span></li>
      <?php
      // $uses = how many usage sessions it's in, for the question before deleting it
      function cue_row($id, $name, $text, $uses) {
        return '<li class="cue" data-id="'.$id.'" data-uses="'.$uses.'"><span class="drag-handle">&#9776;</span>'.
               '<input type="text" class="cue-name" maxlength="40" value="'.htmlspecialchars($name, ENT_QUOTES).'">'.
               '<textarea class="cue-text" rows="3" maxlength="1000">'."\n".htmlspecialchars($text, ENT_QUOTES).'</textarea>'.
               '<img src="graphics/delete.gif" class="cue-del" alt="" title="'._('Delete').'">'.
               "</li>\n";
      }
      $result = sqlquery_checked("SELECT CueID, Name, SlideText, (SELECT COUNT(DISTINCT EventID, UseDate) FROM history ".
                                 "WHERE FIND_IN_SET(CONCAT('c', CueID), Sections)) AS uses FROM cue ORDER BY ListOrder, CueID");
      while ($c = mysqli_fetch_object($result))
        echo '      '.cue_row($c->CueID, $c->Name, $c->SlideText, (int)$c->uses);
      ?>
    </ul>
    <template id="cue-template"><?=cue_row(0, '', '', 0)?></template>
    <div class="submits">
      <button type="button" id="cues_add" class="ui-button ui-corner-all"><?=_("Add a Cue")?></button>
      <button type="button" id="cues_save" class="ui-button ui-corner-all" disabled><?=_("Save")?></button>
    </div>
  </fieldset>
<?php } // end of if admin > 0 ?>

<?php load_scripts(['jquery', 'jqueryui', 'functions']); ?>

<script type="text/javascript">

  function stopRKey(evt) {
    var evt = (evt) ? evt : ((event) ? event : null);
    var node = (evt.target) ? evt.target : ((evt.srcElement) ? evt.srcElement : null);
    // Only block Enter key for text inputs within this page's forms
    if ((evt.keyCode == 13) && (node.type=="text")) {
      var form = node.form || $(node).closest('form')[0];
      if (form && ["tagform","eventform"].includes(form.id)) {
        return false;
      }
    }
  }
  document.onkeypress = stopRKey;

  $(document).ready(function(){

// AJAX call for Tags
    $("#tagid").change(function(){
      if ($("#tagid").val() == "new") {
        $("#tag").val("");
        $("#tag_del").prop('disabled', true);
      } else {
        $('#tag').addClass('is-loading');
        $.getJSON("ajax_request.php?action=Tag&tagid="+$('#tagid').val())
            .done(function(data) {
              $('#tag').removeClass('is-loading');
              if (data.alert) {
                alert(data.alert);
              } else {
                $('#tag').val(data.tag);
                $('#tag_del').data('name', data.tag).data('songtag-count', data.songtag_count);
                $("#tag_del").prop('disabled', false);
              }
            })
            .fail(function(jqxhr, textStatus, error) {
              $('#tag').removeClass('is-loading');
            });
      }
    });

// AJAX call for Events
    $("#eventid").change(function(){
      if ($("#eventid").val() == "new") {
        $("#event, #remarks").val("");
        $("#active").prop("checked", true);
        $("#event_del").prop('disabled', true);
      } else {
        $('#event').addClass('is-loading');
        $.getJSON("ajax_request.php?action=Event&eventid="+$('#eventid').val())
            .done(function(data) {
              $('#event').removeClass('is-loading');
              if (data.alert) {
                alert(data.alert);
              } else {
                $("#active").prop("checked", false);
                $('#event').val(data.event);
                if (data.active == 1) $('#active').prop('checked', true);
                $('#remarks').val(data.remarks);
                $('#event_del').data({
                  name:         data.event,
                  historyCount: data.history_count,
                  dateCount:    data.date_count,
                  useFirst:     data.use_first,
                  useLast:      data.use_last
                });
                $("#event_del").prop('disabled', false);
              }
            })
            .fail(function(jqxhr, textStatus, error) {
              $('#event').removeClass('is-loading');
            });
      }
    });

    $('#tag_add_upd').click(function() {
      if (validate('tag') === false) return;
      var $tag = $('#tag');
      $tag.addClass('is-loading');
      $.post('ajax_action.php', {
        action: 'TagSave',
        tagid: $('#tagid').val(),
        tag: $tag.val()
      }, function(data) {
        $tag.removeClass('is-loading');
        if (data.alert || data.error) { alert(data.alert || data.error); return; }
        selectUpsertOption($('#tagid'), data.tagid, data.tag);
        resetEntityForm($('#tagid'));
        showStatus(data.message);
      }, 'json').fail(function(jqxhr, textStatus, error) {
        $tag.removeClass('is-loading');
      });
    });

    $('#tag_del').click(function() {
      var name = $(this).data('name');
      var n    = $(this).data('songtag-count');
      var msg = '<?=_("Are you sure you want to delete tag \"%s\"?")?>'.replace('%s', name);
      if (n > 0) msg += '\n\n' + '<?=_("It is currently applied to %d songs, which will also lose this tag.")?>'.replace('%d', n);
      if (!confirm(msg)) return;
      var tagid = $('#tagid').val();
      var $tag = $('#tag');
      $tag.addClass('is-loading');
      $.post('ajax_action.php', {
        action: 'TagDelete',
        tagid: tagid
      }, function(data) {
        $tag.removeClass('is-loading');
        if (data.alert || data.error) { alert(data.alert || data.error); return; }
        selectRemoveOption($('#tagid'), tagid);
        resetEntityForm($('#tagid'));
        showStatus(data.message);
      }, 'json').fail(function(jqxhr, textStatus, error) {
        $tag.removeClass('is-loading');
      });
    });

    $('#event_add_upd').click(function() {
      if (validate('event') === false) return;
      saveEvent('');
    });

    // defaults: '' at first; after ask_defaults(), 'keep' or the EventID of the new default event
    function saveEvent(defaults) {
      var $event = $('#event');
      $event.addClass('is-loading');
      $.post('ajax_action.php', {
        action: 'EventSave',
        eventid: $('#eventid').val(),
        event: $event.val(),
        active: $('#active').is(':checked') ? 1 : 0,
        remarks: $('#remarks').val(),
        defaults: defaults
      }, function(data) {
        $event.removeClass('is-loading');
        if (data.ask_defaults) { ask_defaults(data.ask_defaults); return; }
        if (data.alert || data.error) { alert(data.alert || data.error); return; }
        selectUpsertOption($('#eventid'), data.eventid, data.event,
                           {'class': data.active ? 'active' : 'inactive'});
        resetEntityForm($('#eventid'));
        showStatus(data.message);
      }, 'json').fail(function(jqxhr, textStatus, error) {
        $event.removeClass('is-loading');
      });
    }

    // The event being archived is somebody's default. who = {church: true/false, users: [names], church_event: EventID}
    function ask_defaults(who) {
      $('#archive-intro').text(<?=json_encode(_('"%s" is about to be archived, but it is the default event for:'))?>.replace('%s', $('#event').val()));
      $('#archive-keep').text(<?=json_encode(_('Leave "%s" as their default event'))?>.replace('%s', $('#event').val()));
      $('#archive-church').toggle(who.church);
      $('#archive-users').toggle(who.users.length > 0).find('span').text(who.users.join(', '));
      var $choices = $('#eventid option.active').not(':selected').clone();
      $('#archive-event').empty().append($choices).prop('selectedIndex', 0);
      if ($choices.filter('[value="' + who.church_event + '"]').length) $('#archive-event').val(who.church_event);
      $('[name=archive_defaults][value=change]').prop('disabled', !$choices.length);
      $('[name=archive_defaults][value=' + ($choices.length ? 'change' : 'keep') + ']').prop('checked', true);
      $('#event-archive-dialog').dialog('open');
    }
    $('#archive-event').change(function() {
      $('[name=archive_defaults][value=change]').prop('checked', true);
    });
    $('#event-archive-dialog').dialog({
      autoOpen: false,
      modal: true,
      width: Math.min(500, $(window).width() - 40),
      buttons: [
        {
          text: <?=json_encode(_('Save'))?>,
          click: function() {
            $(this).dialog('close');
            saveEvent($('[name=archive_defaults]:checked').val() === 'keep' ? 'keep' : $('#archive-event').val());
          }
        },
        {
          text: <?=json_encode(_('Cancel'))?>,
          click: function() { $(this).dialog('close'); }
        }
      ]
    });

    $('#event_del').click(function() {
      var name = $(this).data('name');
      var n    = $(this).data('historyCount');
      if (n > 0) {
        var first     = $(this).data('useFirst');
        var last      = $(this).data('useLast');
        var dateCount = $(this).data('dateCount');
        var dateRange = (first === last) ? first : first + ' – ' + last;
        $('#event-del-name').text('<?=_("Are you sure you want to delete event \"%s\"?")?>'.replace('%s', name));
        $('#event-del-msg').text(
          '<?=_('This event has usage records for %1$d dates (%2$s), for a total of %3$d song usages.')?>'
            .replace('%1$d', dateCount).replace('%2$s', dateRange).replace('%3$d', n)
        );
        $('#event-del-dialog').dialog('open');
        return;
      }
      if (!confirm('<?=_("Are you sure you want to delete event \"%s\"?")?>'.replace('%s', name))) return;
      doEventDelete($('#eventid').val());
    });

    function doEventDelete(eventid) {
      var $event = $('#event');
      $event.addClass('is-loading');
      $.post('ajax_action.php', {
        action: 'EventDelete',
        eventid: eventid
      }, function(data) {
        $event.removeClass('is-loading');
        if (data.alert || data.error) { alert(data.alert || data.error); return; }
        selectRemoveOption($('#eventid'), eventid);
        resetEntityForm($('#eventid'));
        showStatus(data.message);
      }, 'json').fail(function(jqxhr, textStatus, error) {
        $event.removeClass('is-loading');
      });
    }

    $('#event-del-dialog').dialog({
      autoOpen: false,
      modal: true,
      width: Math.min(500, $(window).width() - 40),
      buttons: [
        {
          text: '<?=_("Yes, delete the event and all usage history")?>',
          click: function() {
            var $dlg = $(this);
            var eventid = $('#eventid').val();
            doEventDelete(eventid);
            $dlg.dialog('close');
          }
        },
        {
          text: '<?=_("Cancel")?>',
          click: function() { $(this).dialog('close'); }
        }
      ]
    });

// Section types
    var typesChanged = false;
    // In: nothing. Out: marks the table as having unsaved changes.
    function typesDirty() {
      typesChanged = true;
      $('#types_save').prop('disabled', false);
    }
    $('#types').sortable({ items: 'li.type', handle: '.drag-handle', axis: 'y',
                           placeholder: 'types-placeholder', forcePlaceholderSize: true, update: typesDirty });
    $('#types').on('input', 'input', typesDirty);

    $('#types_add').click(function() {
      var $li = $($('#type-template').html());
      $('#types').append($li).sortable('refresh');
      typesDirty();
      $li.find('.type-abbr').focus();
    });

    // Like Remove in edit.php: a saved type is only marked here, and deleted on Save.
    $('#types').on('click', 'img.type-del', function() {
      var $li = $(this).closest('li');
      if ($li.data('id')) $li.addClass('deleted').slideUp(150);
      else $li.remove();   // added but never saved
      typesDirty();
    });

    window.addEventListener('beforeunload', function(e) {
      if (typesChanged || cuesChanged) {
        e.preventDefault();
        return '';
      }
    });

    $('#types_save').click(function() {
      var $btn = $(this);
      var types = $('#types li.type:not(.deleted)').map(function() {
        var $li = $(this);
        return { id: $li.data('id'), abbr: $li.find('.type-abbr').val(),
                 en: $li.find('.type-en').val(), jp: $li.find('.type-jp').val() };
      }).get();
      var deleted = $('#types li.type.deleted').map(function() { return $(this).data('id'); }).get();
      $btn.prop('disabled', true);
      $.post('db_settings.php', {
        action: 'SectionTypesSave',
        types: JSON.stringify(types),
        deleted: JSON.stringify(deleted)
      }, function(data) {
        if (!data.success) {
          $btn.prop('disabled', false);
          alert(data.error);
          if (data.row !== undefined) $('#types li.type:not(.deleted)').eq(data.row).find('.type-' + data.field).focus();
          return;
        }
        $('#types li.type.deleted').remove();
        $('#types li.type').each(function(i) {   // as stored: new ids, trimmed, full-width abbreviations made half-width
          $(this).data('id', data.types[i].id);
          $(this).find('.type-abbr').val(data.types[i].abbr);
          $(this).find('.type-en').val(data.types[i].en);
          $(this).find('.type-jp').val(data.types[i].jp);
        });
        typesChanged = false;
        showStatus(data.message);
      }, 'json').fail(function() {
        $btn.prop('disabled', false);
      });
    });

// Cues
    var cuesChanged = false;
    // In: nothing. Out: marks the cues as having unsaved changes.
    function cuesDirty() {
      cuesChanged = true;
      $('#cues_save').prop('disabled', false);
    }
    $('#cues').sortable({ items: 'li.cue', handle: '.drag-handle', axis: 'y',
                          placeholder: 'cues-placeholder', forcePlaceholderSize: true, update: cuesDirty });
    $('#cues').on('input', 'input, textarea', cuesDirty);

    $('#cues_add').click(function() {
      var $li = $($('#cue-template').html());
      $('#cues').append($li).sortable('refresh');
      cuesDirty();
      $li.find('.cue-name').focus();
    });

    // Like a section type: a saved cue is only marked here, and deleted on Save.
    $('#cues').on('click', 'img.cue-del', function() {
      var $li = $(this).closest('li');
      var question = <?=json_encode(_('The cue "%1$s" is in %2$d usage sessions and will be taken out of them. Delete it?'))?>;
      if ($li.data('uses') > 0 &&
          !confirm(question.replace('%2$d', $li.data('uses')).replace('%1$s', () => $li.find('.cue-name').val()))) return;
      if ($li.data('id')) $li.addClass('deleted').slideUp(150);
      else $li.remove();   // added but never saved
      cuesDirty();
    });

    $('#cues_save').click(function() {
      var $btn = $(this);
      var cues = $('#cues li.cue:not(.deleted)').map(function() {
        var $li = $(this);
        return { id: $li.data('id'), name: $li.find('.cue-name').val(), text: $li.find('.cue-text').val() };
      }).get();
      var deleted = $('#cues li.cue.deleted').map(function() { return $(this).data('id'); }).get();
      $btn.prop('disabled', true);
      $.post('db_settings.php', {
        action: 'CuesSave',
        cues: JSON.stringify(cues),
        deleted: JSON.stringify(deleted)
      }, function(data) {
        if (!data.success) {
          $btn.prop('disabled', false);
          alert(data.error);
          if (data.row !== undefined) $('#cues li.cue:not(.deleted)').eq(data.row).find('.cue-name').focus();
          return;
        }
        $('#cues li.cue.deleted').remove();
        $('#cues li.cue').each(function(i) {   // as stored: new ids, trimmed
          $(this).data('id', data.cues[i].id);
          $(this).find('.cue-name').val(data.cues[i].name);
          $(this).find('.cue-text').val(data.cues[i].text);
        });
        cuesChanged = false;
        showStatus(data.message);
      }, 'json').fail(function() {
        $btn.prop('disabled', false);
      });
    });

  });

  function validate(form) {
    switch(form) {
      case "tag":
        if (document.tagform.tag.value == "") {
          alert("<?=_("Tag name cannot be blank.")?>");
          return false;
        }
        break;
      case "event":
        if (document.eventform.event.value == "") {
          alert("<?=_("Event name cannot be blank.")?>");
          return false;
        }
        break;
    }
  }
</script>
<?php footer(); ?>
