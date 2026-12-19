<?php
require_once("functions.php");
require_once("accesscontrol.php");

/*****
flextable.php: a sortable table whose columns the user can show and hide. A column that starts hidden is
loaded when it's first shown. On a narrow window, the columns that don't fit are folded away, from the
right, into a row that opens under each record.

(It began as a port of KizunaDB's flextable.php, but has only what SambiDB needs. Don't sync the two.)

  flextable((object)[
    'ids'      => '123,9999',             // the records to show
    'keyfield' => 'song.SongID',          // table.column that the ids belong to
    'tableid'  => 'songlist',             // start of the HTML ids: songlist-table, songlist-colsel, ...
    'order'    => 'song.OrigTitle',       // for ORDER BY
    'show'     => ['title', 'tempo'],     // keys of the columns that are visible at first
    'toolbar'  => '<button>...</button>', // optional HTML to go beside the Column Selector button
    'cols'     => [(object)[...], ...],
  ]);

Columns have:
  key      unique name, also the class of the column's <th> and <td>s
  sel      SQL expression; its value goes into the cell as HTML, so the SQL can build links and such
  label    heading, also the name in the Column Selector
  heading  optional HTML for the heading, when it isn't just the label
  join     optional JOIN clause that sel needs (several columns can have the same one)
  classes  optional extra classes, such as tablesorter's sorter-digit or sorter-false
  sort     optional; true = sorted by this column at first, if it's visible

Each record's <tr> has its id as data-id. After changing the contents of cells, trigger "refold" on the table.
*****/

// A hidden column was ticked in the Column Selector. Out: {id: cell HTML, ...}
if (!empty($_POST['loadcol'])) {
  header('Content-Type: application/json; charset=utf-8');
  $col = (object)['key' => 'cell', 'sel' => $_POST['sel'], 'join' => $_POST['join'] ?? ''];
  $result = flextable_query($_POST['keyfield'], $_POST['ids'], [$col]);
  $cells = [];
  while ($row = mysqli_fetch_object($result)) $cells[$row->ft_id] = $row->cell;
  echo json_encode($cells);
  exit;
}

// Out: the result set, one row per id: the id as ft_id, and each column's value under its key.
function flextable_query($keyfield, $ids, $cols, $order = '') {
  $select = "$keyfield AS ft_id";
  $joins = [];
  foreach ($cols as $col) {
    $select .= ", $col->sel AS `$col->key`";
    if (!empty($col->join)) $joins[$col->join] = $col->join;
  }
  return sqlquery_checked("SELECT $select FROM ".strstr($keyfield, '.', true)." ".implode(' ', $joins).
                          " WHERE $keyfield IN ($ids) GROUP BY $keyfield".($order ? " ORDER BY $order" : ''));
}

function flextable($opt) {
  $id = $opt->tableid;
  foreach ($opt->cols as $col) {
    $col->show = in_array($col->key, $opt->show, true);
    $col->attr = ' class="'.trim($col->key.' '.($col->classes ?? '')).'"'.($col->show ? '' : ' style="display:none"');
  }
  $result = flextable_query($opt->keyfield, $opt->ids, array_filter($opt->cols, fn($c) => $c->show), $opt->order);
?>
<div style="display:flex; align-items:center; gap:1em; flex-wrap:wrap; margin:5px 0 10px 0">
  <button type="button" id="<?=$id?>-colsel-toggle" class="dropdown-closed"><?=_('Column Selector')?></button>
  <?=$opt->toolbar ?? ''?>
</div>
<form id="<?=$id?>-colsel" style="display:none; padding:5px 15px 15px 15px; line-height:2em">
<?php
  foreach ($opt->cols as $i => $col)
    echo '  <label><input type="checkbox" id="'.$id.'-col-'.$col->key.'" value="'.$i.'"'.($col->show ? ' checked' : '').'>'.$col->label."</label>\n";
?>
</form>
<div class="ft-resp-wrap">
<table id="<?=$id?>-table" class="tablesorter">
  <thead><tr>
<?php
  foreach ($opt->cols as $col) echo '    <th'.$col->attr.'>'.($col->heading ?? $col->label)."</th>\n";
?>
  </tr></thead>
  <tbody>
<?php
  while ($row = mysqli_fetch_object($result)) {
    echo '  <tr data-id="'.$row->ft_id."\">\n";
    foreach ($opt->cols as $col) echo '    <td'.$col->attr.'>'.($col->show ? $row->{$col->key} : '')."</td>\n";
    echo "  </tr>\n";
  }
?>
  </tbody>
</table>
</div>

<?php load_scripts(['jquery', 'jqueryui', 'tablesorter']); ?>
<script>
$(function() {
  var cols = <?=json_encode(array_map(fn($c) => ['key' => $c->key, 'sel' => $c->sel, 'join' => $c->join ?? '',
                                                 'show' => $c->show, 'sort' => !empty($c->sort)], $opt->cols))?>;
  var $table = $('#<?=$id?>-table');
  var $colsel = $('#<?=$id?>-colsel');

  // In: a column. Out: its <th> and <td>s.
  function cells(col) {
    return $table.find('th.' + col.key + ', td.' + col.key);
  }

  var sortList = [];
  $.each(cols, function(i, col) { if (col.sort && col.show) sortList.push([i, 0]); });
  $table.tablesorter({ sortList: sortList });

  // COLUMN SELECTOR
  $('#<?=$id?>-colsel-toggle').button().click(function() {
    $(this).toggleClass('dropdown-closed dropdown-open');
    $colsel.slideToggle();
  });
  $colsel.find('input').checkboxradio().change(function() {
    var col = cols[this.value];
    col.show = this.checked;
    cells(col).toggle(col.show);
    if (!col.show || $table.find('td.' + col.key + ':not(:empty)').length) {
      fold();
      return;
    }
    $.post('flextable.php', {
      loadcol: 1,
      sel: col.sel,
      join: col.join,
      keyfield: '<?=$opt->keyfield?>',
      ids: '<?=$opt->ids?>'
    }, function(data) {
      $table.find('tr[data-id]').each(function() {
        $(this).children('td.' + col.key).html(data[$(this).data('id')]);
      });
      fold();
    }, 'json');
  });

  // FOLDING
  var folded = [];   // the columns folded away, in table order

  // Folds just enough columns for the table to fit; the leftmost always stays.
  function fold() {
    var $open = $table.find('.ft-open').closest('tr');
    $table.find('.ft-child-row, .ft-resp-toggle').remove();
    $.each(folded, function(i, col) { cells(col).toggle(col.show); });
    folded = [];
    var shown = cols.filter(function(col) { return col.show; });
    while (shown.length > 1 && $table[0].scrollWidth > $table.parent()[0].clientWidth + 2) {
      folded.unshift(shown.pop());
      cells(folded[0]).hide();
    }
    if (folded.length) {
      $table.find('td.' + shown[0].key).prepend('<span class="ft-resp-toggle" role="button" tabindex="0"></span>');
      $open.each(function() { open_details($(this)); });
    }
    $table.trigger('update');
  }

  // In: a record's row. Opens the row under it, with its folded columns.
  function open_details($tr) {
    var $list = $('<dl class="ft-resp-details">');
    $.each(folded, function(i, col) {
      var $cell = $tr.children('td.' + col.key);
      $('<dt>').text($table.find('th.' + col.key).text()).appendTo($list);
      $('<dd>').append($cell.is(':empty') ? '&mdash;' : $cell.contents().clone()).appendTo($list)
        .on('change', ':checkbox', function() {   // this is a copy: tick the real one too
          $cell.find(':checkbox').prop('checked', this.checked).change();
        });
    });
    // tablesorter-childRow makes it stay with its record when the table is sorted
    $('<tr class="ft-child-row tablesorter-childRow">')
      .append($('<td>').attr('colspan', $tr.children(':visible').length).append($list))
      .insertAfter($tr);
    $tr.find('.ft-resp-toggle').addClass('ft-open');
  }

  $table.on('click keydown', '.ft-resp-toggle', function(e) {
    if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
    e.preventDefault();
    var $tr = $(this).closest('tr');
    if ($(this).hasClass('ft-open')) {
      $tr.next().remove();
      $(this).removeClass('ft-open');
    } else {
      open_details($tr);
    }
    $table.trigger('update');
  });

  $table.on('refold', fold);
  var resizeTimer;
  $(window).resize(function() {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(fold, 150);
  });
  fold();
});
</script>
<?php
}
