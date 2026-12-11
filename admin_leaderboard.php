<?php
/**
 * English Buddy - backend: class leaderboard.
 * ---------------------------------------------------------------------------
 * Points per student for one class, this week (since Monday) or all time,
 * worked out exactly like the gift bar (points_lib.php). Top 3 highlighted.
 * Teachers see only their own classes; the admin can pick any class.
 * Every student is listed, also those with no points yet.
 * ?full=1 opens a big-screen view for a projector (refreshes every minute).
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
require __DIR__ . '/points_lib.php';
$me  = pc_require_login();
$pdo = pc_db();

$classOptions = pc_class_options($me);
$class = trim((string)($_GET['class'] ?? ''));
if ($class === '' || !pc_class_ok($me, $class)) $class = $classOptions[0] ?? '';
$period = ($_GET['period'] ?? 'week') === 'all' ? 'all' : 'week';
$full = !empty($_GET['full']);

$rows = []; $weekStart = pc_week_start($pdo);
if ($class !== '') {
  [$pts, $weekStart] = pc_class_points($pdo, $class);
  $rows = pc_rank(array_values($pts), $period);
}
$withPts = count(array_filter($rows, function ($r) { return $r['points'] > 0; }));
$periodLabel = $period === 'week' ? 'This week (since Monday ' . date('j M', strtotime($weekStart)) . ')' : 'All time';
$medal = function ($r) { return $r['points'] > 0 && $r['rank'] <= 3 ? ['', '🥇', '🥈', '🥉'][$r['rank']] : ''; };
$q = function ($extra) use ($class, $period) { return 'admin_leaderboard.php?' . http_build_query(array_merge(['class' => $class, 'period' => $period], $extra)); };

$lbCss = <<<CSS
  .lb{width:100%;border-collapse:separate;border-spacing:0 6px}
  .lb td{padding:10px 12px;background:var(--surface,#fff);border-top:1px solid var(--line,#e4e2dd);border-bottom:1px solid var(--line,#e4e2dd)}
  .lb td:first-child{border-left:1px solid var(--line,#e4e2dd);border-radius:10px 0 0 10px;width:64px;font-weight:700;font-variant-numeric:tabular-nums}
  .lb td:last-child{border-right:1px solid var(--line,#e4e2dd);border-radius:0 10px 10px 0;text-align:right;font-weight:700;font-variant-numeric:tabular-nums;white-space:nowrap}
  .lb .md{font-size:20px;margin-right:4px}
  .lb tr.r1 td{background:#fdf3d2;border-color:#e8c45c}
  .lb tr.r2 td{background:#eef1f4;border-color:#b9c2cc}
  .lb tr.r3 td{background:#f8e7da;border-color:#d39c72}
  .lb tr.zero td{color:#8a8b90}
  .lb .rl{font-size:12px;color:#6b6c70;margin-left:6px;font-weight:400}
  .seg{display:inline-flex;border:1px solid var(--line,#e4e2dd);border-radius:999px;overflow:hidden}
  .seg a{padding:7px 14px;text-decoration:none;color:inherit;font-size:14px}
  .seg a.on{background:#1d2a26;color:#fff}
CSS;

function lb_table($rows, $medal, $big = false) {
  echo '<table class="lb' . ($big ? ' big' : '') . '"><tbody>';
  foreach ($rows as $r) {
    $cls = $r['points'] > 0 && $r['rank'] <= 3 ? 'r' . $r['rank'] : ($r['points'] > 0 ? '' : 'zero');
    $name = $r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no'];
    echo '<tr class="' . $cls . '"><td>' . ($r['points'] > 0 ? '#' . (int)$r['rank'] : '–') . '</td>';
    echo '<td>' . ($medal($r) ? '<span class="md">' . $medal($r) . '</span>' : '') . '<b>' . h($name) . '</b><span class="rl">#' . h($r['roll_no']) . '</span></td>';
    echo '<td>' . ($r['points'] > 0 ? (int)$r['points'] . ' pts' : 'not started') . '</td></tr>';
  }
  echo '</tbody></table>';
}

/* ---------------- big-screen view ---------------- */
if ($full) {
  header('Cache-Control: no-store');
  $shown = array_values(array_filter($rows, function ($r) { return $r['points'] > 0; }));   // like the students' view
  ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="60">
<title><?= h('Leaderboard ' . $class) ?></title>
<style>
  body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;margin:0;padding:3vh 4vw;background:#f6f5f2;color:#1d2a26}
  h1{margin:0;font-size:5vh}
  .sub{font-size:2.6vh;color:#55565b;margin:.5vh 0 2.5vh}
  .bar{position:fixed;top:10px;right:14px;font-size:14px}
  .bar a{color:#55565b}
<?= $lbCss ?>
  .lb td{font-size:3.2vh;padding:1.4vh 1.6vw}
  .lb td:first-child{width:9vw}
  .lb .md{font-size:4vh}
  .lb .rl{font-size:2.2vh}
</style></head><body>
<div class="bar"><a href="<?= h($q([])) ?>">Close</a></div>
<h1>🏆 <?= h($class) ?> leaderboard</h1>
<div class="sub"><?= h($periodLabel) ?> · English Buddy - AI Powered</div>
<?php if ($shown) lb_table($shown, $medal); else echo '<p class="sub">No points yet ' . ($period === 'week' ? 'this week' : '') . '. Start practising!</p>'; ?>
</body></html>
<?php
  exit;
}

/* ---------------- page ---------------- */
pc_page_start('Leaderboard', 'leaderboard', $me);
echo '<style>' . $lbCss . '</style>';
?>
<div class="stack">
<?php if (!$classOptions): ?>
  <div class="card"><div class="empty"><h3>No classes yet</h3><p class="hint"><?= pc_is_admin($me) ? 'Add students first.' : 'Ask the admin to give your login a class code.' ?></p></div></div>
<?php else: ?>
  <div class="card">
    <form method="get" class="row" style="align-items:flex-end">
      <input type="hidden" name="period" value="<?= h($period) ?>">
      <div class="f s" style="flex-basis:170px"><label class="fl" for="lb_class">Class</label>
        <select id="lb_class" name="class" onchange="this.form.submit()">
          <?php foreach ($classOptions as $c): ?><option value="<?= h($c) ?>"<?= $c === $class ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
        </select></div>
      <div class="seg" role="tablist">
        <a href="<?= h($q(['period' => 'week'])) ?>"<?= $period === 'week' ? ' class="on"' : '' ?>>This week</a>
        <a href="<?= h($q(['period' => 'all'])) ?>"<?= $period === 'all' ? ' class="on"' : '' ?>>All time</a>
      </div>
      <span class="sp" style="flex:1"></span>
      <a class="btn" href="<?= h($q(['full' => 1])) ?>" target="_blank" rel="noopener">Full screen (projector)</a>
    </form>
    <div class="hint" style="margin-top:10px"><?= h($periodLabel) ?>. Points are the same as the students' gift bar. The weekly board starts again every Monday.
      Students see their class board in the app, without the students who have no points yet.</div>
  </div>

  <div class="card">
    <div class="section-t"><?= h($class) ?> · <?= $withPts ?> of <?= count($rows) ?> student<?= count($rows) === 1 ? '' : 's' ?> with points</div>
    <?php if (!$rows): ?>
      <div class="empty"><h3>No students in this class</h3></div>
    <?php else: lb_table($rows, $medal); endif; ?>
  </div>
<?php endif; ?>
</div>
<?php pc_page_end();
