<?php
include("functions.php");
include("accesscontrol.php");

// Admin-only page.
if ($_SESSION['access'] < 2) {
  if (!empty($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => _('Access denied.')]);
  } else {
    header('Location: index.php');
  }
  exit;
}

// The song list's columns: name in config's list_showcols => label. Keep in step with list.php.
$list_cols = [
  'songid'    => _('ID'),
  'title'     => _('Title (combined)'),
  'origtitle' => _('Original Title'),
  'alttitle'  => _('Translated Title'),
  'origlang'  => _('Original Language'),
  'basket'    => _('In Basket'),
  'tempo'     => _('Tempo'),
  'songkey'   => _('Key'),
  'firstline' => _('First Line'),
  'lastuse'   => _('Last Use'),
  'numuse'    => _('Uses'),
  'composer'  => _('Composer'),
  'copyright' => _('Copyright'),
  'remarks'   => _('Remarks'),
  'audio'     => _('Audio'),
];

$church_event = intval(sql_single("SELECT COALESCE((SELECT Value FROM config WHERE Parameter='default_event'), 0)"));

// User management. userid = the user chosen in the menu, or 'new'.
if (in_array($_POST['action'] ?? '', ['UserGet', 'UserSave', 'UserDelete'], true)) {
  header('Content-Type: application/json; charset=utf-8');
  $esc = fn($text) => mysqli_real_escape_string($db, $text);
  $refuse = function($error) { echo json_encode(['success' => false, 'error' => $error]); exit; };
  $userid = (string)($_POST['userid'] ?? '');
  $is_self = $userid === $_SESSION['userid'];
  if ($userid === '') $refuse(_('Invalid user ID'));
  switch ($_POST['action']) {

  case 'UserGet':
    $result = sqlquery_checked("SELECT user.*, YEAR(LoginTime) AS loginyear, MAX(LoginTime) AS loginlast, COUNT(LoginTime) AS loginnum ".
      "FROM user LEFT JOIN loginlog ON user.UserID=loginlog.UserID WHERE user.UserID='".$esc($userid)."' ".
      "GROUP BY user.UserID, YEAR(LoginTime) ORDER BY YEAR(LoginTime) DESC");
    $user = null;   // the first row, which has the latest login
    $total = 0;
    $years = [];
    while ($row = mysqli_fetch_object($result)) {
      $user = $user ?? $row;
      if ($row->loginyear === null) continue;
      $total += $row->loginnum;
      $years[] = $row->loginyear.': '.$row->loginnum;
    }
    if (!$user) $refuse(_('Record not found.'));
    $stats = $user->loginlast === null ? _('Never logged in') :
      sprintf(_('Last login: %s'), $user->loginlast).' &bull; '.sprintf(_('Total: %d'), $total).
      (count($years) > 1 ? ' ('.implode(', ', $years).')' : '');
    echo json_encode(['success' => true, 'userid' => $user->UserID, 'username' => $user->UserName, 'language' => $user->Language,
                      'access' => $user->Access, 'default_event' => intval($user->DefaultEvent) ?: $church_event,
                      'loginstats' => $stats, 'is_self' => $is_self]);
    exit;

  case 'UserSave':
    $is_new = $userid === 'new';
    $username = trim($_POST['username'] ?? '');
    $new_userid = trim($_POST['new_userid'] ?? '');
    $new_pw = $_POST['new_pw1'] ?? '';
    $access = max(0, min(2, intval($_POST['accesslevel'] ?? 1)));
    $language = in_array($_POST['language'] ?? '', ['en_US', 'ja_JP'], true) ? $_POST['language'] : 'en_US';
    if ($username === '') $refuse(_('User Name cannot be blank.'));
    if ($new_userid === '') $refuse(_('UserID cannot be blank.'));
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $new_userid))
      $refuse(_('UserID may only contain letters A-Z, numbers, periods, hyphens and underscores.'));
    if ($is_new && $new_pw === '') $refuse(_('You must enter a password for a new user.'));
    if ($new_userid !== $userid) {
      $row = mysqli_fetch_object(sqlquery_checked("SELECT UserName FROM user WHERE UserID='".$esc($new_userid)."'"));
      if ($row) $refuse(sprintf(_("UserID '%s' is already in use by %s. Please choose a different UserID."), $new_userid, $row->UserName));
    }
    $set = "UserID='".$esc($new_userid)."', UserName='".$esc($username)."', Access=$access, Language='$language', ".
           "DefaultEvent=".intval($_POST['default_event'] ?? 0).
           ($new_pw !== '' ? ", Password=PASSWORD('".$esc($new_pw)."')" : '');
    if ($is_new) {
      sqlquery_checked("INSERT INTO user SET $set");
    } else {
      sqlquery_checked("UPDATE user SET $set WHERE UserID='".$esc($userid)."'");
      if ($new_userid !== $userid)
        sqlquery_checked("UPDATE loginlog SET UserID='".$esc($new_userid)."' WHERE UserID='".$esc($userid)."'");
    }
    if ($is_self) {
      $_SESSION['userid'] = $new_userid;
      $_SESSION['username'] = $username;
      $_SESSION['access'] = $access;
      $_SESSION['lang'] = $language;
      refresh_default_event();
    }
    echo json_encode(['success' => true, 'userid' => $new_userid, 'username' => $username, 'is_self' => $is_self,
                      'message' => $is_new ? _('New user successfully added.') : _('User information successfully updated.')]);
    exit;

  case 'UserDelete':
    if ($is_self) $refuse(_('You cannot delete your own user.'));
    sqlquery_checked("DELETE FROM user WHERE UserID='".$esc($userid)."'");
    if (mysqli_affected_rows($db) != 1) $refuse(_('User not found.'));
    echo json_encode(['success' => true, 'message' => _('User successfully deleted.')]);
    exit;
  }
}

// Each of the other forms posts its own settings, to be stored as config rows.
if (!empty($_POST['action'])) {
  header('Content-Type: application/json; charset=utf-8');
  $updates = [];   // Parameter => Value
  $error = '';
  switch ($_POST['action']) {

  case 'GeneralSave':
    $updates['dbtitle'] = jtrim($_POST['dbtitle'] ?? '');
    $updates['default_event'] = intval($_POST['default_event'] ?? 0);   // 0 = none; never '', since pages put it straight into SQL
    if (mb_strlen($updates['dbtitle']) > 200)
      $error = _('The database title is too long (200 characters maximum).');
    elseif ($updates['default_event'] && !sql_single("SELECT COUNT(*) FROM event WHERE EventID=".$updates['default_event']))
      $error = _('Event not found.');
    break;

  case 'ColumnsSave':
    $cols = array_intersect(array_keys($list_cols), (array)($_POST['cols'] ?? []));
    $updates['list_showcols'] = implode(',', $cols);
    if (!$cols) $error = _('Please choose at least one column.');
    break;

  case 'SlidesSave':
    foreach (['pp_maxlines', 'pp_notechars'] as $par) {
      $updates[$par] = intval($_POST[$par] ?? 0);
      if ($updates[$par] < 1) $error = _('Max lines per slide and characters per line must be positive numbers.');
    }
    foreach (['pp_slidenum', 'pp_titleslide', 'pp_notes', 'pp_credits'] as $par) $updates[$par] = empty($_POST[$par]) ? '0' : '1';
    $updates['pp_romaji'] = ($_POST['pp_romaji'] ?? '') === 'hide' ? 'hide' : 'show';
    $updates['pp_slideshape'] = ($_POST['pp_slideshape'] ?? '') === '4:3' ? '4:3' : '16:9';
    // Disabled, so not sent, while Notes is unticked: the stored choice stays.
    if (isset($_POST['pp_notepos'])) $updates['pp_notepos'] = $_POST['pp_notepos'] === 'inline' ? 'inline' : 'bottom';
    break;

  default:
    $error = 'Unknown action.';
  }
  if ($error !== '') { echo json_encode(['success' => false, 'error' => $error]); exit; }

  $st = mysqli_prepare($db, "REPLACE INTO config (Parameter, Value) VALUES (?,?)");
  foreach ($updates as $par => $val) {
    $val = (string)$val;
    mysqli_stmt_bind_param($st, 'ss', $par, $val);
    mysqli_stmt_execute($st);
    $_SESSION[$par] = $val;
  }
  mysqli_stmt_close($st);
  refresh_default_event();   // the user's own event still wins, as at login
  echo json_encode(['success' => true, 'message' => _('Changes saved.')]);
  exit;
}

// From the table, not the session: that's as old as the login, and may hold this user's own default event.
$cfg = [];
$result = sqlquery_checked("SELECT Parameter, Value FROM config");
while ($row = mysqli_fetch_object($result)) $cfg[$row->Parameter] = $row->Value;

pageheader(_("Admin Settings"), 1);
?>
<style>
#status-msg {
  position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%);
  padding: 10px 16px; background: #2e7d32; color: white; border-radius: 4px;
  box-shadow: 0 2px 8px rgba(0,0,0,.2); z-index: 10000; display: none;
}
fieldset { min-width: 0; }
#cols { display: flex; flex-wrap: wrap; gap: 0.4em 1.5em; margin: 0.5em 0; }
#slideform .side-by-side { display: flex; flex-wrap: wrap; column-gap: 3em; }
#slideform .side-by-side > div { margin-bottom: 1em; }
#slideform .indented { margin-left: 1em; padding-left: 2em; text-indent: -2em; }
#slideform label:has(input:disabled) { color: #999; }
</style>
<h1 id="title"><?=_("Admin Settings")?></h1>

<!-- USERS -->

<form id="userform" autocomplete="off">
  <fieldset><legend><?=_("User Management")?></legend>
    <p><?=_("Fill in the information to add a new user. Or select an existing user to make changes or delete. NOTE: You cannot see the existing password, but you can enter a new one if the user forgot their password.")?></p>
    <select id="userid" size="1">
      <option value="new"><?=_("New User...")?></option>
<?php
$result = sqlquery_checked("SELECT UserID, UserName FROM user ORDER BY UserName");
while ($row = mysqli_fetch_object($result))
  echo '      <option value="'.htmlspecialchars($row->UserID, ENT_QUOTES).'">'.htmlspecialchars($row->UserName, ENT_QUOTES)."</option>\n";
?>
    </select>
    <label class="label-n-input"><?=_("Name")?>: <input type="text" id="username" style="width:15em" maxlength="100" autocomplete="off"></label>
    <label class="label-n-input"><?=_("UserID (to log in)")?>: <input type="text" id="new_userid" style="width:8em" maxlength="16" autocomplete="off">
      <span class="comment"><?=_("(max. 16 characters, no spaces)")?></span></label>
    <label class="label-n-input"><?=_("Language for Interface")?>: <select id="language" size="1">
      <option value="en_US"<?=$_SESSION['lang'] === 'en_US' ? ' selected' : ''?>><?=_("English")?></option>
      <option value="ja_JP"<?=$_SESSION['lang'] === 'ja_JP' ? ' selected' : ''?>><?=_("Japanese")?></option>
    </select></label>
    <label class="label-n-input"><?=_("Access Level")?>: <select id="accesslevel" size="1">
      <option value="0"><?=_("Read-only")?></option>
      <option value="1" selected><?=_("Standard (can edit)")?></option>
      <option value="2"><?=_("Admin")?></option>
    </select></label>
    <label class="label-n-input"><?=_('Default event')?>: <select id="user_event" size="1">
      <?=default_event_options($church_event)?>
    </select></label>
    <label class="label-n-input"><?=_("New Password")?>: <input type="password" id="new_pw1" style="width:10em" autocomplete="new-password">
      <span class="comment"><?=_("(leave blank if not changing password)")?></span></label>
    <label class="label-n-input"><?=_("New Password again")?>: <input type="password" id="new_pw2" style="width:10em" autocomplete="new-password"></label>
    <div id="loginstats" class="comment"></div>
    <div class="submits">
      <button type="button" id="user_save" class="ui-button ui-corner-all"><?=_("Add or Update")?></button>
      <button type="button" id="user_del" class="ui-button ui-corner-all" disabled><?=_("Delete")?></button>
    </div>
  </fieldset></form>

<p><?=_('The settings below apply to everyone. Other users get your changes the next time they log in.')?></p>

<!-- GENERAL -->

<form id="generalform" class="settings">
  <input type="hidden" name="action" value="GeneralSave">
  <fieldset><legend><?=_("General")?></legend>
    <div><label class="label-n-input"><?=_('Database title')?>: <input type="text" name="dbtitle" style="width:15em" maxlength="200"
      value="<?=htmlspecialchars($cfg['dbtitle'] ?? '', ENT_QUOTES)?>">
      <span class="comment"><?=_('(shown in browser tabs and on the Search page)')?></span></label></div>
    <label class="label-n-input"><?=_('Default event')?>: <select id="church_event" name="default_event" size="1">
      <option value="0"><?=_('None')?></option>
      <?=default_event_options($church_event)?>
    </select> <span class="comment"><?=_('(for users who have not chosen their own in User Settings)')?></span></label>
    <div class="submits"><button type="submit" class="ui-button ui-corner-all"><?=_("Save Changes")?></button></div>
  </fieldset></form>

<!-- DEFAULT COLUMNS -->

<form id="colsform" class="settings">
  <input type="hidden" name="action" value="ColumnsSave">
  <fieldset><legend><?=_("Default Columns")?></legend>
    <p><?=_("Choose which columns a list of songs shows at first. (Users can still show or hide columns on the fly with the list's column selector.)")?></p>
    <div id="cols">
<?php
$showcols = explode(',', $cfg['list_showcols'] ?? 'title,origtitle,tempo,songkey,firstline,audio,basket,lastuse,numuse');   // same as list.php
foreach ($list_cols as $col => $label) {
  echo '      <label class="label-n-checkbox"><input type="checkbox" name="cols[]" value="'.$col.'"'.
       (in_array($col, $showcols, true) ? ' checked' : '').'>'.$label."</label>\n";
}
?>
    </div>
    <div class="submits"><button type="submit" class="ui-button ui-corner-all"><?=_("Save Changes")?></button></div>
  </fieldset></form>

<!-- SLIDE OPTIONS -->

<form id="slideform" class="settings">
  <input type="hidden" name="action" value="SlidesSave">
  <fieldset><legend><?=_("Slide Options (PowerPoint / Keynote)")?></legend>
    <p><?=_('Choose how the slide options on the Song Plan page are set at first. (Users can still change them there each time.)')?></p>
<?php slide_option_controls($cfg); ?>
    <label class="label-n-input"><?=_('Characters per line of notes')?>: <input type="text" name="pp_notechars" style="width:3em"
      value="<?=max(0, intval($cfg['pp_notechars'] ?? 0)) ?: 65?>">
      <span class="comment"><?=_("(how many fit on one line of your church's slides, counting each Japanese character as 2)")?></span></label>
    <div class="submits"><button type="submit" class="ui-button ui-corner-all"><?=_("Save Changes")?></button></div>
  </fieldset></form>

<?php load_scripts(['jquery', 'functions']); ?>
<script>
$(function() {
  // USER MANAGEMENT
  var churchEvent = $('#church_event').val();   // as saved: the starting choice for a new user

  $('#userform').submit(function(e) { e.preventDefault(); });   // Enter in a field does nothing

  $('#userid').change(function() {
    if (this.value === 'new') {
      $('#userform input').val('');
      $('#language').val(<?=json_encode($_SESSION['lang'])?>);
      $('#accesslevel').val('1');
      $('#user_event').val(churchEvent);
      $('#loginstats').empty();
      $('#user_del').prop('disabled', true);
      return;
    }
    $('#username').addClass('is-loading');
    $.post('admin_settings.php', { action: 'UserGet', userid: this.value }, function(data) {
      if (!data.success) { alert(data.error); return; }
      $('#username').val(data.username);
      $('#new_userid').val(data.userid);
      $('#language').val(data.language);
      $('#accesslevel').val(data.access);
      $('#user_event').val(data.default_event);
      $('#new_pw1, #new_pw2').val('');
      $('#loginstats').html(data.loginstats);
      $('#user_del').prop('disabled', data.is_self);
    }, 'json').always(function() {
      $('#username').removeClass('is-loading');
    });
  });

  $('#user_save').click(function() {
    var userid = $('#userid').val();
    if ($('#username').val() === '') { alert(<?=json_encode(_('User Name cannot be blank.'))?>); return; }
    if ($('#new_userid').val() === '') { alert(<?=json_encode(_('UserID cannot be blank.'))?>); return; }
    if (userid === 'new' && $('#new_pw1').val() === '') { alert(<?=json_encode(_('You must enter a password for a new user.'))?>); return; }
    if ($('#new_pw1').val() !== $('#new_pw2').val()) { alert(<?=json_encode(_('The two password entries do not match.'))?>); return; }
    $.post('admin_settings.php', {
      action:        'UserSave',
      userid:        userid,
      username:      $('#username').val(),
      new_userid:    $('#new_userid').val(),
      language:      $('#language').val(),
      accesslevel:   $('#accesslevel').val(),
      default_event: $('#user_event').val(),
      new_pw1:       $('#new_pw1').val()
    }, function(data) {
      if (!data.success) { alert(data.error); return; }
      if (data.is_self) { location.reload(); return; }
      if (userid !== 'new' && userid !== data.userid) selectRemoveOption($('#userid'), userid);   // UserID changed
      selectUpsertOption($('#userid'), data.userid, data.username);
      resetEntityForm($('#userid'));
      showStatus(data.message);
    }, 'json');
  });

  $('#user_del').click(function() {
    var userid = $('#userid').val();
    var name = $('#userid option:selected').text();
    if (!confirm(<?=json_encode(_('Are you sure you want to delete user "%1$s" (UserID: %2$s)?'))?>.replace('%1$s', name).replace('%2$s', userid))) return;
    $.post('admin_settings.php', { action: 'UserDelete', userid: userid }, function(data) {
      if (!data.success) { alert(data.error); return; }
      selectRemoveOption($('#userid'), userid);
      resetEntityForm($('#userid'));
      showStatus(data.message);
    }, 'json');
  });

  // THE OTHER FORMS
  // Where notes go only matters when they're included
  $('#pp-notes').change(function() {
    $('[name=pp_notepos]').prop('disabled', !this.checked);
  }).change();

  $('form.settings').submit(function(e) {
    e.preventDefault();
    var form = this;
    var $btn = $(form).find('button').prop('disabled', true);
    $.post('admin_settings.php', $(form).serialize(), function(data) {
      if (!data.success) { alert(data.error); return; }
      showStatus(data.message);
      if (form.id === 'generalform') {
        churchEvent = $('#church_event').val();
        if ($('#userid').val() === 'new') $('#user_event').val(churchEvent);
      }
    }, 'json').always(function() {
      $btn.prop('disabled', false);
    });
  });
});
</script>
<?php footer(); ?>
