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

  <div id="event-del-dialog" title="<?=_("Caution")?>" style="display:none;">
    <p id="event-del-name" style="font-weight:bold;"></p>
    <p id="event-del-msg"></p>
  </div>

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
<?php } // end of if admin > 0 ?>

<?php if ($_SESSION['access'] == 2) { ?>
  <!-- USERS (admin only) -->

  <form name="userform" id="userform" autocomplete="off">
    <fieldset><legend><?=_("User Management")?></legend>
      <p><?=_("Fill in the information to add a new user. Or select an existing user to make changes or delete. NOTE: You cannot see the existing password, but you can enter a new one if the user forgot their password.")?></p>
      <select id="userid" name="userid" size="1">
        <option value="new"><?=_("New User...")?></option>
        <?php
        $result = sqlquery_checked("SELECT UserID,UserName FROM user ORDER BY UserName");
        while ($row = mysqli_fetch_object($result))  echo "    <option value=\"".$row->UserID."\">".$row->UserName."</option>\n";
        ?>
      </select>
      <input type="hidden" id="old_userid" name="old_userid" value="">
      <label class="label-n-input"><?=_("Name")?>: <input type="text"
                                                          id="username" name="username" style="width:15em" maxlength="100" autocomplete="off"></label>
      <label class="label-n-input"><?=_("UserID (to log in)")?>: <input type="text"
                                                                        id="new_userid" name="new_userid" style="width:8em" maxlength="16" autocomplete="off">
        <span class="comment"><?=_("(max. 16 characters, no spaces)")?></span></label>
      <label class="label-n-input"><?=_("Language for Interface")?>: <select id="language" name="language" size="1">
          <option value="en_US"<?php if($_SESSION['lang']=="en_US") echo " selected"; ?>><?= _("English")?></option>
          <option value="ja_JP"<?php if($_SESSION['lang']=="ja_JP") echo " selected"; ?>><?=_("Japanese")?></option>
        </select></label>
      <label class="label-n-input"><?=_("Access Level")?>: <select id="accesslevel" name="accesslevel" size="1">
          <option value="0"><?=_("Read-only")?></option>
          <option value="1" selected><?=_("Standard (can edit)")?></option>
          <option value="2"><?=_("Admin")?></option>
        </select></label>
      <label class="label-n-input"><?=_("New Password")?>: <input type="password"
                                                                  id="new_pw1" name="new_pw1" style="width:10em" autocomplete="new-password">
        <span class="comment"><?=_("(leave blank if not changing password)")?></span></label>
      <label class="label-n-input"><?=_("New Password again")?>: <input type="password"
                                                                        id="new_pw2" name="new_pw2" style="width:10em" autocomplete="new-password"></label>
      <div id="loginstats" class="comment"></div>
      <div class="submits">
        <button type="button" id="user_add_upd" class="ui-button ui-corner-all"><?=_("Add or Update")?></button>
        <button type="button" id="user_del" class="ui-button ui-corner-all" disabled><?=_("Delete")?></button>
      </div>
    </fieldset></form>
<?php } // end of if admin == 2 ?>

<?php load_scripts(['jquery', 'jqueryui']); ?>

<script type="text/javascript">

  function stopRKey(evt) {
    var evt = (evt) ? evt : ((event) ? event : null);
    var node = (evt.target) ? evt.target : ((evt.srcElement) ? evt.srcElement : null);
    // Only block Enter key for text inputs within this page's forms
    if ((evt.keyCode == 13) && (node.type=="text")) {
      var form = node.form || $(node).closest('form')[0];
      if (form && ["tagform","eventform","userform"].includes(form.id)) {
        return false;
      }
    }
  }
  document.onkeypress = stopRKey;

  function showStatus(msg) {
    var $s = $('#status-msg');
    if (!$s.length) $s = $('<div id="status-msg">').appendTo('body');
    $s.text(msg).fadeIn(100).delay(1500).fadeOut(400);
  }
  function selectUpsertOption($select, id, text, extraAttrs) {
    var $opt = $select.find('option[value="' + id + '"]');
    if ($opt.length) $opt.text(text);
    else $opt = $('<option>').val(id).text(text).appendTo($select);
    if (extraAttrs) $opt.attr(extraAttrs);
    selectSortOptions($select);
    $select.val(id);
  }
  function selectRemoveOption($select, id) {
    $select.find('option[value="' + id + '"]').remove();
    $select.val('new');
  }
  function selectSortOptions($select) {
    var $first = $select.find('option[value="new"]').detach();
    var opts = $select.find('option').get().sort(function(a, b) {
      return a.text.localeCompare(b.text);
    });
    $select.empty().append($first).append(opts);
  }
  function resetEntityForm($select) { $select.val('new').trigger('change'); }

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
      var $event = $('#event');
      $event.addClass('is-loading');
      $.post('ajax_action.php', {
        action: 'EventSave',
        eventid: $('#eventid').val(),
        event: $event.val(),
        active: $('#active').is(':checked') ? 1 : 0,
        remarks: $('#remarks').val()
      }, function(data) {
        $event.removeClass('is-loading');
        if (data.alert || data.error) { alert(data.alert || data.error); return; }
        selectUpsertOption($('#eventid'), data.eventid, data.event,
                           {'class': data.active ? 'active' : 'inactive'});
        resetEntityForm($('#eventid'));
        showStatus(data.message);
      }, 'json').fail(function(jqxhr, textStatus, error) {
        $event.removeClass('is-loading');
      });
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
      if (typesChanged) {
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

    <?php if ($_SESSION['access'] == 2) { ?>
// AJAX call for Users (admin only)
    $("#userid").change(function(){
      if ($("#userid").val() == "new") {
        $("#username, #new_userid, #old_userid, #new_pw1, #new_pw2").val("");
        $("#language").val("<?=$_SESSION['lang']?>");
        $("#accesslevel").val("1");
        $("#user_del").prop('disabled', true);
        $("#loginstats").html("");
      } else {
        $('#username').addClass('is-loading');
        $.getJSON("ajax_request.php?action=User&userid="+$('#userid').val())
            .done(function(data) {
              $('#username').removeClass('is-loading');
              if (data.alert) {
                alert(data.alert);
              } else {
                $('#username').val(data.username);
                $('#new_userid').val(data.userid);
                $('#old_userid').val(data.userid);
                $('#language').val(data.language);
                $('#accesslevel').val(data.access);
                $("#loginstats").html(data.loginstats);
                $('#user_del').data('name', data.username).data('userid', data.userid);
                $("#user_del").prop('disabled', false);
              }
            })
            .fail(function(jqxhr, textStatus, error) {
              $('#username').removeClass('is-loading');
            });
      }
    });
    $('#user_add_upd').click(function() {
      if (validate('user') === false) return;
      var $username = $('#username');
      $username.addClass('is-loading');
      $.post('ajax_action.php', {
        action:      'UserSave',
        userid:      $('#userid').val(),
        new_userid:  $('#new_userid').val(),
        username:    $username.val(),
        accesslevel: $('#accesslevel').val(),
        language:    $('#language').val(),
        old_userid:  $('#old_userid').val(),
        new_pw1:     $('#new_pw1').val(),
        new_pw2:     $('#new_pw2').val()
      }, function(data) {
        $username.removeClass('is-loading');
        if (data.alert || data.error) { alert(data.alert || data.error); return; }
        var sentOldUserid = $('#old_userid').val();
        selectUpsertOption($('#userid'), data.userid, data.username);
        if (sentOldUserid && sentOldUserid !== data.userid) {
          $('#userid').find('option[value="' + sentOldUserid + '"]').remove();
        }
        if (data.sessionUpdated) { window.location.reload(); return; }
        resetEntityForm($('#userid'));
        showStatus(data.message);
      }, 'json').fail(function(jqxhr, textStatus, error) {
        $username.removeClass('is-loading');
      });
    });
    $('#user_del').click(function() {
      var name   = $(this).data('name');
      var userid = $(this).data('userid');
      if (!confirm('<?=_('Are you sure you want to delete user "%1$s" (UserID: %2$s)?')?>'.replace('%1$s', name).replace('%2$s', userid))) return;
      var $username = $('#username');
      $username.addClass('is-loading');
      $.post('ajax_action.php', {
        action:     'UserDelete',
        old_userid: userid
      }, function(data) {
        $username.removeClass('is-loading');
        if (data.alert || data.error) { alert(data.alert || data.error); return; }
        selectRemoveOption($('#userid'), userid);
        resetEntityForm($('#userid'));
        showStatus(data.message);
      }, 'json').fail(function(jqxhr, textStatus, error) {
        $username.removeClass('is-loading');
      });
    });
    <?php } ?>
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
      case "user":
        if (document.userform.username.value == "") {
          alert("<?=_("User Name cannot be blank.")?>");
          return false;
        } else if (document.userform.new_userid.value == "") {
          alert("<?=_("UserID cannot be blank.")?>");
          return false;
        } else if (document.userform.userid.selectedIndex == 0 && document.userform.new_pw1.value == "") {
          alert("<?=_("You must enter a password for a new user.")?>");
          return false;
        } else if (document.userform.new_pw1.value != "" && document.userform.new_pw1.value != document.userform.new_pw2.value) {
          alert("<?=_("The two password entries do not match.")?>");
          return false;
        }
        break;
    }
  }
</script>
<?php footer(); ?>
