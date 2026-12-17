<?php
/**
 * English Buddy - backend: class leaderboard.
 * ---------------------------------------------------------------------------
 * Points per student for one class, this week (since Monday) or all time,
 * worked out exactly like the gift bar (points_lib.php). Top 3 highlighted.
 * Teachers see only their own classes; the admin can pick any class.
 * Every student is listed, also those with no points yet.
 * ?full=1 opens a big-screen view for a projector (refreshes every minute).
 * period=winners: each week's saved top 3 (ties share a place), with a
 * "Rewarded" tick for the admin and the class's teachers, and a CSV download.
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
require __DIR__ . '/points_lib.php';
$me  = pc_require_login();
$pdo = pc_db();
pc_save_weekly_winners($pdo);   // last week's top 3, saved once after Monday

/* ---------------- Rewarded tick ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  pc_csrf_check();
  $st = $pdo->prepare("SELECT * FROM weekly_winners WHERE id=?");
  $st->execute([(int)($_POST['id'] ?? 0)]);
  $w = $st->fetch();
  if (!$w || !pc_class_ok($me, $w['class_code'])) { pc_flash('That winner is not in your classes.', 'err'); pc_redirect('admin_leaderboard.php?period=winners'); }
  $nm = $w['name'] !== null && $w['name'] !== '' ? $w['name'] : 'Roll ' . $w['roll_no'];
  if (!empty($_POST['on'])) {
    $pdo->prepare("UPDATE weekly_winners SET rewarded_at=NOW(), rewarded_by=? WHERE id=? AND rewarded_at IS NULL")
        ->execute([mb_substr((string)($me['name'] ?: $me['username']), 0, 120), $w['id']]);
    pc_flash($nm . ' marked as rewarded.');
  } else {
    $pdo->prepare("UPDATE weekly_winners SET rewarded_at=NULL, rewarded_by=NULL WHERE id=?")->execute([$w['id']]);
    pc_flash($nm . ': rewarded tick removed.');
  }
  pc_redirect('admin_leaderboard.php?' . http_build_query(['class' => $w['class_code'], 'period' => 'winners', 'all' => $_POST['all'] ?? null]) . '#w' . $w['week_start']);
}

/* ---------------- winners CSV (every class this login can see) ---------------- */
if (($_GET['download'] ?? '') === 'winners') {
  [$where, $args] = pc_class_where($me, 'w');
  $st = $pdo->prepare("SELECT w.* FROM weekly_winners w WHERE $where ORDER BY w.week_start DESC, w.class_code, w.rank_no, w.roll_no");
  $st->execute($args);
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="weekly-winners-' . date('Y-m-d') . '.csv"');
  header('Cache-Control: no-store');
  $safe = function ($v) { $v = (string)$v; return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v; };   // no spreadsheet formulas
  $out = fopen('php://output', 'w');
  fwrite($out, "\xEF\xBB\xBF");   // so Excel reads names correctly
  fputcsv($out, ['Week from', 'Week to', 'Class', 'Place', 'Roll no', 'Name', 'Points', 'Rewarded on', 'Rewarded by']);
  foreach ($st->fetchAll() as $r)
    fputcsv($out, [$r['week_start'], date('Y-m-d', strtotime($r['week_start'] . ' +6 days')), $safe($r['class_code']), $r['rank_no'], $safe($r['roll_no']),
                   $safe($r['name']), $r['points'], $r['rewarded_at'] ? substr($r['rewarded_at'], 0, 10) : '', $safe($r['rewarded_by'])]);
  fclose($out);
  exit;
}

$classOptions = pc_class_options($me);
$class = trim((string)($_GET['class'] ?? ''));
if ($class === '' || !pc_class_ok($me, $class)) $class = $classOptions[0] ?? '';
$period = in_array($_GET['period'] ?? '', ['all', 'winners'], true) ? $_GET['period'] : 'week';
$full = !empty($_GET['full']) && $period !== 'winners';

$rows = []; $weekStart = pc_week_start($pdo);
$winners = []; $showAll = !empty($_GET['all']);
if ($class !== '' && $period === 'winners') {
  $winners = pc_weekly_winners($pdo, $class, $showAll ? 0 : 8);
  $st = $pdo->prepare("SELECT COUNT(*) FROM weekly_saved WHERE class_code=?"); $st->execute([$class]); $weeksSaved = (int)$st->fetchColumn();
  $st = $pdo->prepare("SELECT COUNT(*) FROM weekly_winners WHERE class_code=? AND rewarded_at IS NULL"); $st->execute([$class]); $notRewarded = (int)$st->fetchColumn();
} elseif ($class !== '') {
  [$pts, $weekStart] = pc_class_points($pdo, $class);
  $rows = pc_rank(array_values($pts), $period);
}
$withPts = count(array_filter($rows, function ($r) { return $r['points'] > 0; }));
$periodLabel = $period === 'week' ? 'This week (since Monday ' . date('j M', strtotime($weekStart)) . ')' : ($period === 'all' ? (pc_v2_on() ? 'Since the restart on ' . date('j M', strtotime(pc_v2_start())) . ' (new points rules)' : 'All time') : 'Weekly winners');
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
  .wk{scroll-margin-top:12px}
  .wk .lb td:nth-child(2){width:100%}
  .wk .lb td:nth-child(3){white-space:nowrap;text-align:right}
  .wk .lb td:last-child{font-weight:400;min-width:170px}
  .rw-ok{color:var(--good,#1f7a4d);font-weight:600;font-size:13px}
  .rw-ok small{display:block;color:#6b6c70;font-weight:400}
  .wk form{display:inline}
  @media (max-width:640px){
    .wk .lb td{display:block;border-radius:0 !important;border-left:1px solid var(--line,#e4e2dd);border-right:1px solid var(--line,#e4e2dd);border-top:0;border-bottom:0;text-align:left !important;width:auto !important}
    .wk .lb tr td:first-child{border-top:1px solid var(--line,#e4e2dd);border-radius:10px 10px 0 0 !important}
    .wk .lb tr td:last-child{border-bottom:1px solid var(--line,#e4e2dd);border-radius:0 0 10px 10px !important}
    .wk .lb tr{display:block;margin-bottom:6px}
  }
CSS;

function lb_table($rows, $medal, $big = false, $links = false) {
  echo '<table class="lb' . ($big ? ' big' : '') . '"><tbody>';
  foreach ($rows as $r) {
    $cls = $r['points'] > 0 && $r['rank'] <= 3 ? 'r' . $r['rank'] : ($r['points'] > 0 ? '' : 'zero');
    $name = $r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no'];
    echo '<tr class="' . $cls . '"><td>' . ($r['points'] > 0 ? '#' . (int)$r['rank'] : '–') . '</td>';
    $nm = '<b>' . h($name) . '</b>';
    if ($links) $nm = '<a class="stlink" href="admin_student.php?id=' . (int)$r['id'] . '">' . $nm . '</a>';
    echo '<td>' . ($medal($r) ? '<span class="md">' . $medal($r) . '</span>' : '') . $nm . '<span class="rl">#' . h($r['roll_no']) . '</span></td>';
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
        <a href="<?= h($q(['period' => 'winners'])) ?>"<?= $period === 'winners' ? ' class="on"' : '' ?>>Weekly winners</a>
      </div>
      <span class="sp" style="flex:1"></span>
      <?php if ($period === 'winners'): ?>
      <a class="btn" href="admin_leaderboard.php?download=winners">Download winners (CSV)</a>
      <?php else: ?>
      <a class="btn" href="<?= h($q(['full' => 1])) ?>" target="_blank" rel="noopener">Full screen (projector)</a>
      <?php endif; ?>
    </form>
    <?php if ($period === 'winners'): ?>
    <div class="hint" style="margin-top:10px">Each class's top 3 is saved when the week ends (Monday to Sunday), so it never changes later. Students who tie share a place, so a week can have more than 3 winners.
      Tick "Rewarded" when a student gets their reward. Students see last week's top 3 in the app. The CSV has every week for <?= pc_is_admin($me) ? 'all classes' : 'your classes' ?>.</div>
    <?php else: ?>
    <div class="hint" style="margin-top:10px"><?= h($periodLabel) ?>. Points are the same as the students' gift bar. The weekly board starts again every Monday; the top 3 is saved under Weekly winners first.
      Students see their class board in the app, without the students who have no points yet.</div>
    <?php endif; ?>
  </div>

  <?php if ($period === 'winners'): ?>
  <div class="card">
    <div class="section-t"><?= h($class) ?> · weekly winners<?= $notRewarded ? ' · ' . $notRewarded . ' not yet rewarded' : '' ?></div>
    <?php if (!$winners): ?>
      <div class="empty"><h3>No finished weeks yet</h3><p class="hint">The first winners are saved on the Monday after this class starts practising.</p></div>
    <?php else: foreach ($winners as $wk => $list): ?>
      <div class="wk" id="w<?= h($wk) ?>">
        <div class="hint" style="margin:14px 0 2px;font-weight:600">Week <?= h(date('D j M', strtotime($wk))) ?> – <?= h(date('D j M Y', strtotime($wk . ' +6 days'))) ?></div>
        <?php if (!$list): ?>
          <p class="hint">No points that week.</p>
        <?php else: ?>
        <table class="lb"><tbody>
        <?php foreach ($list as $r): $nm = $r['name'] !== null && $r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no']; ?>
          <tr class="r<?= (int)$r['rank_no'] ?>">
            <td>#<?= (int)$r['rank_no'] ?></td>
            <td><span class="md"><?= ['', '🥇', '🥈', '🥉'][(int)$r['rank_no']] ?></span><?= $r['student_id'] ? '<a class="stlink" href="admin_student.php?id=' . (int)$r['student_id'] . '"><b>' . h($nm) . '</b></a>' : '<b>' . h($nm) . '</b>' ?><span class="rl">#<?= h($r['roll_no']) ?></span></td>
            <td><?= (int)$r['points'] ?>&nbsp;pts</td>
            <td>
              <form method="post"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><?php if ($showAll): ?><input type="hidden" name="all" value="1"><?php endif; ?>
              <?php if ($r['rewarded_at']): ?>
                <span class="rw-ok">✓ Rewarded<small><?= h(date('j M', strtotime($r['rewarded_at']))) ?><?= $r['rewarded_by'] ? ' · ' . h($r['rewarded_by']) : '' ?></small></span>
                <button class="btn sm" type="submit" name="on" value="" title="Remove the rewarded tick">Undo</button>
              <?php else: ?>
                <button class="btn sm primary" type="submit" name="on" value="1">Mark rewarded</button>
              <?php endif; ?>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>
      </div>
    <?php endforeach; endif; ?>
    <?php if (!$showAll && $weeksSaved > count($winners)): ?>
      <p style="margin-top:12px"><a class="btn" href="<?= h($q(['all' => 1])) ?>">Show all <?= $weeksSaved ?> weeks</a></p>
    <?php endif; ?>
  </div>
  <?php else: ?>

  <div class="card">
    <div class="section-t"><?= h($class) ?> · <?= $withPts ?> of <?= count($rows) ?> student<?= count($rows) === 1 ? '' : 's' ?> with points</div>
    <?php if (!$rows): ?>
      <div class="empty"><h3>No students in this class</h3></div>
    <?php else: lb_table($rows, $medal, false, true); endif; ?>
  </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php pc_page_end();
