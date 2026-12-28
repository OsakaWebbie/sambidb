<?php
include("functions.php");
include("accesscontrol.php");

// ********** MY USER **********
if (!empty($_POST['user_settings_upd'])) {
  $language   = in_array($_POST['language'] ?? '', array('en_US', 'ja_JP')) ? $_POST['language'] : 'en_US';
  $event      = intval($_POST['default_event'] ?? 0);
  $userid_esc = mysqli_real_escape_string($db, $_SESSION['userid']);
  // Only a new default language changes the session's, which may have been switched with the menu link.
  if ($language !== sql_single("SELECT Language FROM user WHERE UserID = '$userid_esc'")) {
    $_SESSION['lang'] = $language;
    setlocale(LC_ALL, $_SESSION['lang'].".utf8");
  }
  sqlquery_checked("UPDATE user SET Language = '$language', DefaultEvent = $event WHERE UserID = '$userid_esc'");
  refresh_default_event();
  header("Location: ".$_SERVER['PHP_SELF'].'?msg='.urlencode(_("Changes saved.")));
  exit;

// ********** MY PASSWORD **********
} elseif (!empty($_POST['user_pwd_upd'])) {
  $userid_esc = mysqli_real_escape_string($db, $_SESSION['userid']);
  $old_pw_esc = mysqli_real_escape_string($db, $_POST['old_pw'] ?? '');
  $result = sqlquery_checked("SELECT * FROM user WHERE UserID = '$userid_esc' AND Password = PASSWORD('$old_pw_esc')");
  if (mysqli_num_rows($result) == 0) {
    header('Location: '.$_SERVER['PHP_SELF'].'?err='._('The old password entry was incorrect. Password was not changed.'));
  } elseif ($_POST['new_pw1'] != $_POST['new_pw2']) {
    header('Location: '.$_SERVER['PHP_SELF'].'?err='._('The two new password entries do not match. Password was not changed.'));
  } else {
    $new_pw1_esc = mysqli_real_escape_string($db, $_POST['new_pw1'] ?? '');
    sqlquery_checked("UPDATE user SET Password = PASSWORD('$new_pw1_esc') WHERE UserID = '$userid_esc'");
    if (mysqli_affected_rows($db) == 1) {
      header('Location: '.$_SERVER['PHP_SELF'].'?msg='._("Password successfully changed."));
    }
  }
}

$result = sqlquery_checked("SELECT Language FROM user WHERE UserID='".$_SESSION['userid']."'");
$row = mysqli_fetch_object($result);
$default_lang = $row->Language;
refresh_default_event();
$default_event = intval($_SESSION['default_event']);
pageheader(_("User Settings"), 1);
?>
<h1><?=_("User Settings")?></h1>
<?php if (!empty($_GET['err'])) echo '<h4>'.htmlspecialchars($_GET['err']).'</h4>';
    elseif (!empty($_GET['msg'])) echo '<h4>'.htmlspecialchars($_GET['msg']).'</h4>';
?>

<!-- USER LANGUAGE AND DEFAULT EVENT -->

<form method="post" name="myuserform" id="myuserform" onsubmit="return validate('lang');">
  <fieldset><legend><?=_("My User Settings")?></legend>
  <label class="label-n-input"><?=_("Default Language")?>: <select id="mylanguage" name="language" size="1">
    <option value="en_US"<?php if($default_lang=="en_US") echo " selected"; ?>><?=_("English")?></option>
    <option value="ja_JP"<?php if($default_lang=="ja_JP") echo " selected"; ?>><?=_("Japanese")?></option>
  </select></label>
  <label class="label-n-input"><?=_('Default event')?>: <select name="default_event" size="1">
    <?=$default_event ? '' : '<option value="0"></option>'?><?=default_event_options($default_event)?>
  </select> <span class="comment"><?=_('(the event you use most, pre-selected in all event pulldowns)')?></span></label>
  <input type="submit" name="user_settings_upd" class="ui-button ui-corner-all" value="<?=_("Save Changes")?>">
</fieldset></form>

<!-- PASSWORD -->

<form method="post" name="pwform" autocomplete="off" onsubmit="return validate('pwd');">
  <fieldset><legend><?=_("Change My Password")?></legend>
  <label class="label-n-input"><?=_("Old:")?> <input type="password" id="old_pw" name="old_pw" style="width:8em"></label>
  <label class="label-n-input"><?=_("New:")?> <input type="password" id="new_pw1" name="new_pw1" style="width:8em"></label>
  <label class="label-n-input"><?=_("New again:")?> <input type="password" id="new_pw2" name="new_pw2" style="width:8em"></label>
  <input type="submit" name="user_pwd_upd" class="ui-button ui-corner-all" value="<?=_("Change Password")?>">
</fieldset></form>

<script type="text/javascript">
function validate(form) {
  switch(form) {
  case "pwd":
    if (document.pwform.old_pw.value == "") {
      alert("<?=_("You must enter your current password for validation.")?>");
      return false;
    }
    if (document.pwform.new_pw1.value != document.pwform.new_pw2.value) {
      alert("<?=_("The two new password entries do not match.")?>");
      return false;
    }
    break;
  }
}
</script>

<?php
footer();
?>
