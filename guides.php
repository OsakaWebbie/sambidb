<?php
include('functions.php');
include('accesscontrol.php');
require_once('tours.php');

$tours = array_filter(tour_definitions(), function($t) {
  return $_SESSION['access'] >= $t['access'] && (empty($t['show_sql']) || sql_single($t['show_sql']));
});
$needs_basket = fn($t) => !empty($t['basket']) && empty($_SESSION['basket']);

if (!empty($_GET['start']) && isset($tours[$_GET['start']]) && !$needs_basket($tours[$_GET['start']])) {
  $t = $tours[$_GET['start']];
  $url = empty($t['start_sql']) ? $t['start'] : sprintf($t['start'], sql_single($t['start_sql']));
  // A new run token makes tour.js start at step 1 even if this tour was left half done before.
  // "claim" lets the next page (in this tab) take the run; other tabs of the same login ignore it.
  $_SESSION['tour'] = ['id' => $_GET['start'], 'run' => bin2hex(random_bytes(4)), 'claim' => 1];
  header('Location: ' . $url);
  exit;
}

pageheader(_('Guides'), 1);
?>
<style>
  .guide-group { max-width: 760px; }
  .guide-list { list-style: none; margin: -4px 0 0 0; padding: 0 8px; }
  .guide-list li { padding: 0.6em 0; border-bottom: 1px solid #ddd; }
  .guide-list li:last-child { border-bottom: none; }
  .guide-list a, .guide-list .guide-title { font-size: 1.1em; font-weight: bold; }
  .guide-list .guide-title { color: #888; }
  .guide-list p { margin: 0.2em 0 0 0; }
  .guide-list .guide-note { font-style: italic; }
</style>

<h1><?=_('Guides')?></h1>
<p><?=_('Each guide walks you through a task in the app itself, using your own songs. You click and type; the guide points the way. Click a guide\'s title to start it.')?></p>

<?php foreach (tour_groups() as $group => $label) {
  $in_group = array_filter($tours, fn($t) => $t['group'] === $group);
  if (!$in_group) continue; ?>
<section class="guide-group">
  <h2 class="section-title"><?=$label?></h2>
  <ul class="guide-list">
<?php foreach ($in_group as $id => $t) { ?>
    <li>
<?php if ($needs_basket($t)) { ?>
      <span class="guide-title"><?=$t['title']?></span>
      <p><?=$t['desc']?></p>
      <p class="guide-note"><?=_('Put some songs in your Basket first.')?></p>
<?php } else { ?>
      <a href="guides.php?start=<?=$id?>"><?=$t['title']?></a>
      <p><?=$t['desc']?></p>
<?php } ?>
    </li>
<?php } ?>
  </ul>
</section>
<?php } ?>
<?php
load_scripts(['jquery', 'jqueryui']);
footer();
