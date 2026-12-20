<?php
/**
 * English Buddy - backend: stars and weekly awards (rewards revamp, Part 2).
 * ---------------------------------------------------------------------------
 * - Each finished week (Monday to Sunday) is saved once (points_lib.php,
 *   pc_save_star_weeks): a star for every student with 4+ practice days, and the three
 *   awards (English Champion, Rising Star, Breakthrough Star), each a gift and a bonus star.
 * - Staff tick "Handed over" when a sticker (and, for an award, the gift) is given.
 * - Breakthrough Star: if the student drawn is absent, "Absent: draw again" voids it
 *   and runs the draw again (that student gets no star for it).
 * - Class standings: stars, band, stickers still to hand over, practice days this week.
 * Teachers see and tick only their own classes. The admin can change the start date
 * until the first week has been saved.
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
require __DIR__ . '/points_lib.php';
$me  = pc_require_login();
$pdo = pc_db();
pc_points_init($pdo);
pc_save_star_weeks($pdo);   // last week's stars and awards, saved once after Monday
$staff = mb_substr((string)($me['name'] ?: $me['username']), 0, 120);
$back = function ($class, $anchor = '', $view = '') { pc_redirect('admin_stars.php?' . http_build_query(array_filter(['class' => $class, 'view' => $view])) . $anchor); };

/* ---------------- final prizes CSV (admin and the class's teachers) ---------------- */
if (($_GET['download'] ?? '') === 'final') {
  $class = (string)($_GET['class'] ?? '');
  if (!pc_class_ok($me, $class)) { http_response_code(403); exit('Not your class.'); }
  $frozen = pc_is_final($pdo);
  if ($frozen) { pc_freeze_final($pdo, $class); $st = $pdo->prepare("SELECT * FROM final_rows WHERE class_code=?"); $st->execute([$class]); $rows = $st->fetchAll(); }
  else $rows = array_values(pc_final_board($pdo, $class));
  usort($rows, function ($a, $b) { return strcmp(['Gold' => 'a', 'Silver' => 'b', 'Bronze' => 'c', '' => 'd'][$a['band']], ['Gold' => 'a', 'Silver' => 'b', 'Bronze' => 'c', '' => 'd'][$b['band']]) ?: (($a['place'] ?? 999) <=> ($b['place'] ?? 999)); });
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="final-prizes-' . preg_replace('/[^A-Za-z0-9_-]/', '', $class) . ($frozen ? '' : '-projection') . '.csv"');
  $safe = function ($v) { $v = (string)$v; return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v; };
  $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
  fputcsv($out, ['Class', 'Roll no', 'Name', 'Stars', 'Band', 'Place in band', 'Points', 'Band prize (Rs)', 'Most improved (Rs)', 'Total (Rs)', 'Paid on', 'Paid by']);
  foreach ($rows as $r) fputcsv($out, [$safe($class), $safe($r['roll_no']), $safe($r['name']), $r['stars'], $r['band'] ?: '-', $r['band'] ? $r['place'] : '', $r['points'],
    $r['prize_band'], $r['prize_improved'], $r['prize_band'] + $r['prize_improved'], isset($r['paid_at']) && $r['paid_at'] ? substr($r['paid_at'], 0, 10) : '', $safe($r['paid_by'] ?? '')]);
  fclose($out); exit;
}

/* ---------------- actions ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  pc_csrf_check();
  $do = (string)($_POST['do'] ?? '');
  if ($do === 'start') {
    if (!pc_is_admin($me)) { pc_flash('Only an admin can change the start date.', 'err'); $back($_POST['class'] ?? ''); }
    $d = (string)($_POST['start'] ?? '');
    $saved = (int)$pdo->query("SELECT COUNT(*) FROM star_weeks")->fetchColumn();
    if ($saved) pc_flash('The start date cannot change after the first week has been saved.', 'err');
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || (int)date('N', strtotime($d)) !== 1) pc_flash('Pick a Monday.', 'err');
    elseif ($d < substr(pc_v2_start(), 0, 10)) pc_flash('Stars cannot start before the new points rules (' . date('j M Y', strtotime(pc_v2_start())) . ').', 'err');
    else { pc_set_setting($pdo, 'stars_start', $d); pc_set_setting($pdo, 'stars_saved_for', ''); pc_flash('Stars start on ' . date('D j M Y', strtotime($d)) . '.'); }
    $back($_POST['class'] ?? '');
  }
  if ($do === 'final_at') {
    if (!pc_is_admin($me)) { pc_flash('Only an admin can change the end of the programme.', 'err'); $back($_POST['class'] ?? '', '', 'final'); }
    $d = (string)($_POST['final_date'] ?? ''); $t = (string)($_POST['final_time'] ?? '23:59');
    if (pc_is_final($pdo)) pc_flash('The programme has already ended; the final board is saved.', 'err');
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !preg_match('/^\d{2}:\d{2}$/', $t) || "$d $t:59" <= date('Y-m-d H:i:s')) pc_flash('Pick a date and time in the future.', 'err');
    else { pc_set_setting($pdo, 'final_at', "$d $t:59"); pc_flash('The programme ends on ' . date('D j M Y, g:i a', strtotime("$d $t")) . '.'); }
    $back($_POST['class'] ?? '', '', 'final');
  }
  if ($do === 'paid') {
    $st = $pdo->prepare("SELECT * FROM final_rows WHERE id=?"); $st->execute([(int)($_POST['id'] ?? 0)]); $fr = $st->fetch();
    if (!$fr || !pc_class_ok($me, $fr['class_code'])) { pc_flash('That student is not in your classes.', 'err'); $back('', '', 'final'); }
    $nm = (string)$fr['name'] !== '' ? $fr['name'] : 'Roll ' . $fr['roll_no'];
    if (!empty($_POST['on'])) { $pdo->prepare("UPDATE final_rows SET paid_at=NOW(), paid_by=? WHERE id=? AND paid_at IS NULL")->execute([$staff, $fr['id']]); pc_flash($nm . ': prize marked as given.'); }
    else { $pdo->prepare("UPDATE final_rows SET paid_at=NULL, paid_by=NULL WHERE id=?")->execute([$fr['id']]); pc_flash($nm . ': tick removed.'); }
    $back($fr['class_code'], '#f' . $fr['student_id'], 'final');
  }
  if ($do === 'hand_week') {
    $class = (string)($_POST['class'] ?? ''); $w = (string)($_POST['week'] ?? '');
    if (!pc_class_ok($me, $class)) { pc_flash('That class is not yours.', 'err'); $back(''); }
    $st = $pdo->prepare("UPDATE stars SET handed_at=NOW(), handed_by=? WHERE class_code=? AND week_start=? AND kind='W' AND handed_at IS NULL AND voided_at IS NULL");
    $st->execute([$staff, $class, $w]);
    pc_flash($st->rowCount() . ' weekly star' . ($st->rowCount() === 1 ? '' : 's') . ' marked as handed over.');
    $back($class, '#w' . $w);
  }
  $st = $pdo->prepare("SELECT s.*, st.name, st.roll_no FROM stars s JOIN students st ON st.id = s.student_id WHERE s.id=?");
  $st->execute([(int)($_POST['id'] ?? 0)]);
  $row = $st->fetch();
  if (!$row || !pc_class_ok($me, $row['class_code'])) { pc_flash('That star is not in your classes.', 'err'); $back(''); }
  $nm = (string)$row['name'] !== '' ? $row['name'] : 'Roll ' . $row['roll_no'];
  if ($do === 'hand') {
    if (!empty($_POST['on'])) { $pdo->prepare("UPDATE stars SET handed_at=NOW(), handed_by=? WHERE id=? AND handed_at IS NULL")->execute([$staff, $row['id']]); pc_flash($nm . ': handed over.'); }
    else { $pdo->prepare("UPDATE stars SET handed_at=NULL, handed_by=NULL WHERE id=?")->execute([$row['id']]); pc_flash($nm . ': tick removed.'); }
  } elseif ($do === 'absent' && $row['kind'] === 'B' && $row['voided_at'] === null && $row['handed_at'] === null) {
    $pdo->prepare("UPDATE stars SET voided_at=NOW(), voided_by=? WHERE id=?")->execute([$staff, $row['id']]);
    $new = pc_draw_breakthrough($pdo, $row['class_code'], $row['week_start']);
    if ($new) { $n = $pdo->prepare("SELECT name, roll_no FROM students WHERE id=?"); $n->execute([$new]); $n = $n->fetch();
      pc_flash($nm . ' was absent. New Breakthrough Star: ' . ((string)$n['name'] !== '' ? $n['name'] : 'Roll ' . $n['roll_no']) . '.'); }
    else pc_flash($nm . ' was absent. Nobody else is in this week\'s draw.', 'err');
  }
  $back($row['class_code'], '#w' . $row['week_start']);
}

/* ---------------- data ---------------- */
$classOptions = pc_class_options($me);
$class = trim((string)($_GET['class'] ?? ''));
if ($class === '' || !pc_class_ok($me, $class)) $class = $classOptions[0] ?? '';
$start = pc_stars_start($pdo);
$thisWeek = pc_week_start($pdo);
$today = $pdo->query("SELECT CURDATE()")->fetchColumn();
$anySaved = (int)$pdo->query("SELECT COUNT(*) FROM star_weeks")->fetchColumn();
$showAll = !empty($_GET['all']);
$view = ($_GET['view'] ?? '') === 'final' ? 'final' : 'weeks';

$students = []; $weeks = []; $dueStickers = 0; $dueGifts = 0; $weeksSaved = 0;
if ($class !== '') {
  $st = $pdo->prepare("SELECT id, roll_no, name FROM students WHERE class_code=?"); $st->execute([$class]);
  foreach ($st->fetchAll() as $s) $students[(int)$s['id']] = ['id' => (int)$s['id'], 'roll_no' => $s['roll_no'], 'name' => (string)$s['name'], 'stars' => 0, 'due' => 0, 'days' => 0];
  $st = $pdo->prepare("SELECT student_id, COUNT(*) n, SUM(handed_at IS NULL) due FROM stars WHERE class_code=? AND voided_at IS NULL GROUP BY student_id"); $st->execute([$class]);
  foreach ($st->fetchAll() as $r) if (isset($students[(int)$r['student_id']])) { $students[(int)$r['student_id']]['stars'] = (int)$r['n']; $students[(int)$r['student_id']]['due'] = (int)$r['due']; }
  // practice days so far this week
  $st = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.engine, a.created_at FROM attempts a JOIN students s ON s.id = a.student_id
                       WHERE s.class_code=? AND a.created_at >= ? ORDER BY a.student_id, a.created_at, a.id");
  $st->execute([$class, max($thisWeek, substr(pc_v2_start(), 0, 10))]);
  $by = []; foreach ($st->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  foreach ($by as $sid => $rows) if (isset($students[$sid])) { $c = pc_compute($rows, 2); foreach ($c['practiceDay'] as $p) if ($p > 0) $students[$sid]['days']++; }
  uasort($students, function ($a, $b) { return ($b['stars'] <=> $a['stars']) ?: strnatcasecmp($a['roll_no'], $b['roll_no']); });

  $st = $pdo->prepare("SELECT week_start FROM star_weeks WHERE class_code=? ORDER BY week_start DESC"); $st->execute([$class]);
  $wl = $st->fetchAll(PDO::FETCH_COLUMN); $weeksSaved = count($wl);
  if (!$showAll) $wl = array_slice($wl, 0, 6);
  $st = $pdo->prepare("SELECT s.*, st.roll_no, st.name FROM stars s JOIN students st ON st.id = s.student_id WHERE s.class_code=? AND s.week_start=?
                       ORDER BY FIELD(s.kind,'C','R','B','W'), s.voided_at IS NOT NULL, st.roll_no");
  foreach ($wl as $w) { $st->execute([$class, $w]); $weeks[$w] = $st->fetchAll(); }
  $st = $pdo->prepare("SELECT SUM(kind='W'), SUM(kind<>'W') FROM stars WHERE class_code=? AND handed_at IS NULL AND voided_at IS NULL"); $st->execute([$class]);
  [$dueStickers, $dueGifts] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
}
// final prizes view: the saved board after the end of the programme, else "as if it ended today"
$finalAt = pc_final_at($pdo); $frozen = pc_is_final($pdo); $board = []; $awardsRs = 0;
if ($class !== '' && $view === 'final') {
  if ($frozen) { pc_freeze_final($pdo, $class); $st = $pdo->prepare("SELECT * FROM final_rows WHERE class_code=?"); $st->execute([$class]); foreach ($st->fetchAll() as $r) $board[(int)$r['student_id']] = $r; }
  else $board = pc_final_board($pdo, $class);
  $st = $pdo->prepare("SELECT COUNT(*) FROM stars WHERE class_code=? AND kind<>'W' AND voided_at IS NULL"); $st->execute([$class]);
  $awardsRs = (int)$st->fetchColumn() * PC_AWARD_RS;
}
$nameOf = function ($r) { return (string)$r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no']; };
$wkLabel = function ($w) { return date('D j M', strtotime($w)) . ' – ' . date('D j M Y', strtotime($w . ' +6 days')); };

pc_page_start('Stars and awards', 'stars', $me);
?>
<style>
  .stack>*{min-width:0}
  .st-t{width:100%;border-collapse:collapse;font-size:14px}
  .st-t th,.st-t td{text-align:left;padding:8px 8px;border-bottom:1px solid var(--line-soft);vertical-align:middle}
  .st-t th{font-size:12px;color:var(--dim);font-weight:600}
  .st-t td.num,.st-t th.num{text-align:right;font-variant-numeric:tabular-nums}
  .st-t form{display:inline}
  .aw{display:inline-block;font-size:12px;font-weight:700;border-radius:999px;padding:2px 9px;background:var(--accent-soft);color:var(--accent)}
  .ok{color:var(--good);font-weight:600;font-size:13px}
  .ok small{display:block;color:var(--dim);font-weight:400}
  .void td{color:var(--dim);text-decoration:line-through}
  .void td:last-child{text-decoration:none}
  .band{font-size:12px;font-weight:700;border-radius:999px;padding:2px 9px}
  .band.Gold{background:#f6e7a6;color:#6b5300}.band.Silver{background:#e2e6ec;color:#3f4650}.band.Bronze{background:#f1d3b6;color:#6e3b10}
  .tot{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
  .tot div{flex:1 1 150px;background:var(--surface-2);border-radius:var(--r-sm);padding:10px 12px;font-size:13px;color:var(--muted)}
  .tot b{display:block;font-size:22px;color:var(--ink)}
  .seg2{display:inline-flex;border:1px solid var(--line);border-radius:999px;overflow:hidden}
  .seg2 a{padding:8px 14px;text-decoration:none;color:inherit;font-size:14px}
  .seg2 a.on{background:var(--ink);color:#fff}
  .warn2{border:1px solid var(--crit);border-radius:var(--r-sm);padding:10px 12px;margin-top:12px;font-size:14px}
  @media (max-width:640px){ .st-t .hideS{display:none} }
</style>
<div class="stack">
  <div class="card">
    <form method="get" class="row" style="align-items:flex-end">
      <div class="f s" style="flex-basis:170px"><label class="fl" for="st_class">Class</label>
        <select id="st_class" name="class" onchange="this.form.submit()">
          <?php foreach ($classOptions as $c): ?><option value="<?= h($c) ?>"<?= $c === $class ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
        </select></div>
      <?php if ($view === 'final'): ?><input type="hidden" name="view" value="final"><?php endif; ?>
      <div class="seg2">
        <a href="admin_stars.php?<?= h(http_build_query(['class' => $class])) ?>"<?= $view === 'weeks' ? ' class="on"' : '' ?>>Weekly stars</a>
        <a href="admin_stars.php?<?= h(http_build_query(['class' => $class, 'view' => 'final'])) ?>"<?= $view === 'final' ? ' class="on"' : '' ?>>Final prizes (15 May)</a>
      </div>
    </form>
    <?php if ($today < $start): ?>
      <p style="margin:12px 0 0"><b>Stars start on <?= h(date('D j M Y', strtotime($start))) ?>.</b> The first stars and awards appear here on <?= h(date('D j M', strtotime($start . ' +7 days'))) ?>, for that first week.</p>
    <?php else: ?>
      <p class="hint" style="margin-top:12px">Stars started on <?= h(date('D j M Y', strtotime($start))) ?>. Each week (Monday to Sunday) is saved on the Monday after it.</p>
    <?php endif; ?>
    <?php if ($class !== ''): ?>
    <div class="tot">
      <div><b><?= $dueStickers ?></b>weekly star<?= $dueStickers === 1 ? '' : 's' ?> to hand over</div>
      <div><b><?= $dueGifts ?></b>award<?= $dueGifts === 1 ? '' : 's' ?> (gift and bonus star) to hand over</div>
    </div>
    <?php endif; ?>
    <p class="hint" style="margin-top:10px">A practice day = 3 or more different sentences read that day (India time). A weekly star = 4 or more practice days. Awards go only to star earners, one per student per week, and not the same award two weeks running. Breakthrough Star is a draw among star earners with 10 stars or fewer; each student wins it once until everyone in the draw has.</p>
    <?php if (pc_is_admin($me) && !$anySaved): ?>
      <form method="post" class="row" style="align-items:flex-end;margin-top:8px"><?= pc_csrf_field() ?><input type="hidden" name="do" value="start"><input type="hidden" name="class" value="<?= h($class) ?>">
        <div class="f s" style="flex-basis:190px"><label class="fl" for="st_start">Stars start (a Monday)</label><input type="date" id="st_start" name="start" value="<?= h($start) ?>"></div>
        <div><button class="btn" type="submit">Change start date</button></div>
      </form>
    <?php endif; ?>
  </div>

  <?php if ($class !== '' && $view === 'final'): ?>
  <?php
    $tot = 0; foreach ($board as $r) $tot += $r['prize_band'] + $r['prize_improved'];
    $sorted = array_values($board);
    $prizeRow = function ($r) { return ($r['prize_band'] + $r['prize_improved']) > 0; };
  ?>
  <div class="card">
    <?php if ($frozen): ?>
      <p style="margin:0"><b>Final board, saved when the programme ended on <?= h(date('D j M Y, g:i a', strtotime($finalAt))) ?>.</b> It does not change any more. Tick each prize when it is given.</p>
    <?php else: ?>
      <p style="margin:0"><b>If the programme ended today.</b> This is a projection; it changes every day until the programme ends on <?= h(date('D j M Y, g:i a', strtotime($finalAt))) ?>, when it is saved for good. The last week counts up to that moment.</p>
    <?php endif; ?>
    <div class="tot">
      <div><b>Rs <?= number_format($awardsRs) ?></b>weekly awards so far</div>
      <div><b>Rs <?= number_format($tot) ?></b>final prizes<?= $frozen ? '' : ' (projected)' ?></div>
      <div><b>Rs <?= number_format($awardsRs + $tot) ?></b>of Rs <?= number_format(PC_BUDGET_RS) ?> budget (certificates and stickers not counted)</div>
    </div>
    <?php if ($awardsRs + $tot > PC_BUDGET_RS): ?><div class="warn2"><b>Over budget by Rs <?= number_format($awardsRs + $tot - PC_BUDGET_RS) ?>.</b> Tell the programme lead.</div><?php endif; ?>
    <p class="hint" style="margin-top:10px">Stars decide the band (Bronze 5–10, Silver 11–20, Gold 21+); points decide the place within the band (ties: more stars, then higher average AI score). Gold: Rs 2,000 for 1st, Rs 1,000 for everyone else. Silver: Rs 500 / 400 / 350, Rs 300 for everyone else. Bronze: Rs 250 each for the top 10. Most improved (Silver and Bronze only): Rs 500 / 300 / 200 for the biggest rise in average AI score from the first to the last active weeks.</p>
    <p style="margin:10px 0 0"><a class="btn sm" href="admin_stars.php?<?= h(http_build_query(['class' => $class, 'download' => 'final'])) ?>">Download (CSV)</a></p>
    <?php if (pc_is_admin($me) && !$frozen): ?>
      <form method="post" class="row" style="align-items:flex-end;margin-top:10px"><?= pc_csrf_field() ?><input type="hidden" name="do" value="final_at"><input type="hidden" name="class" value="<?= h($class) ?>">
        <div class="f s" style="flex-basis:170px"><label class="fl" for="fa_d">Programme ends (date)</label><input type="date" id="fa_d" name="final_date" value="<?= h(substr($finalAt, 0, 10)) ?>"></div>
        <div class="f s" style="flex-basis:120px"><label class="fl" for="fa_t">Time</label><input type="time" id="fa_t" name="final_time" value="<?= h(substr($finalAt, 11, 5)) ?>"></div>
        <div><button class="btn" type="submit">Change end</button></div>
      </form>
    <?php endif; ?>
  </div>

  <?php foreach (['Gold' => 'Gold · 21 or more stars', 'Silver' => 'Silver · 11 to 20 stars', 'Bronze' => 'Bronze · 5 to 10 stars', '' => 'Not yet in a band · under 5 stars'] as $band => $label):
    $in = array_values(array_filter($sorted, function ($r) use ($band) { return $r['band'] === $band; }));
    usort($in, function ($a, $b) { return (($a['place'] ?? 999) <=> ($b['place'] ?? 999)) ?: ($b['stars'] <=> $a['stars']) ?: strnatcasecmp($a['roll_no'], $b['roll_no']); }); ?>
  <div class="card">
    <div class="section-t"><?= h($label) ?> · <?= count($in) ?> student<?= count($in) === 1 ? '' : 's' ?></div>
    <?php if (!$in): ?><p class="hint">No one.</p><?php else: ?>
    <div style="overflow-x:auto"><table class="st-t"><thead><tr><?php if ($band !== ''): ?><th class="num">#</th><?php endif; ?><th>Student</th><th class="num">Stars</th><th class="num">Points</th><th class="num">Prize</th><?php if ($frozen && $band !== ''): ?><th>Given</th><?php endif; ?></tr></thead><tbody>
      <?php foreach ($in as $r): $p = $r['prize_band'] + $r['prize_improved']; ?>
        <tr id="f<?= (int)$r['student_id'] ?>"><?php if ($band !== ''): ?><td class="num"><?= (int)$r['place'] ?></td><?php endif; ?>
          <td><a href="admin_student.php?id=<?= (int)$r['student_id'] ?>"><?= h((string)$r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no']) ?></a> <span class="hint">#<?= h($r['roll_no']) ?></span></td>
          <td class="num"><?= (int)$r['stars'] ?></td><td class="num"><?= number_format((int)$r['points']) ?></td>
          <td class="num"><?= $p ? '<b>Rs ' . number_format($p) . '</b>' . ($r['prize_improved'] ? '<br><span class="hint">incl. most improved</span>' : '') : '<span class="hint">–</span>' ?></td>
          <?php if ($frozen && $band !== ''): ?><td><?php if ($p): ?><form method="post"><?= pc_csrf_field() ?><input type="hidden" name="do" value="paid"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <?php if ($r['paid_at']): ?><span class="ok">✓ Given</span> <button class="btn sm" type="submit" name="on" value="">Undo</button><?php else: ?><button class="btn sm primary" type="submit" name="on" value="1">Prize given</button><?php endif; ?></form><?php endif; ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($band === '' && $in): ?><p class="hint" style="margin-top:8px">Students under 5 stars get no final prize. A word now about practising 4 days a week can still move them into Bronze.</p><?php endif; ?>
  </div>
  <?php endforeach; ?>

  <?php $imp = array_values(array_filter($sorted, function ($r) { return in_array($r['band'], ['Silver', 'Bronze'], true) && $r['ai_before'] !== null; }));
        usort($imp, function ($a, $b) { return ($b['prize_improved'] <=> $a['prize_improved']) ?: (($b['ai_after'] - $b['ai_before']) <=> ($a['ai_after'] - $a['ai_before'])); }); ?>
  <div class="card">
    <div class="section-t">Most improved · Silver and Bronze</div>
    <?php if (!$imp): ?><p class="hint">No one has enough AI-scored weeks yet (4 or more weeks with 3+ AI-scored readings).</p><?php else: ?>
    <div style="overflow-x:auto"><table class="st-t"><thead><tr><th>Student</th><th>Band</th><th class="num">First weeks</th><th class="num">Last weeks</th><th class="num">Rise</th><th class="num">Prize</th></tr></thead><tbody>
      <?php foreach (array_slice($imp, 0, 8) as $r): ?>
        <tr><td><?= h((string)$r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no']) ?> <span class="hint">#<?= h($r['roll_no']) ?></span></td><td><span class="band <?= h($r['band']) ?>"><?= h($r['band']) ?></span></td>
          <td class="num"><?= number_format((float)$r['ai_before'], 1) ?></td><td class="num"><?= number_format((float)$r['ai_after'], 1) ?></td>
          <td class="num"><?= ($r['ai_after'] - $r['ai_before'] >= 0 ? '+' : '') . number_format($r['ai_after'] - $r['ai_before'], 1) ?></td>
          <td class="num"><?= $r['prize_improved'] ? '<b>Rs ' . number_format($r['prize_improved']) . '</b>' : '<span class="hint">–</span>' ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </div>
  <?php elseif ($class !== ''): ?>
  <?php if (!$weeks): ?>
    <div class="card"><div class="empty"><h3>No finished weeks yet</h3><p class="hint">Stars and awards appear here on the Monday after the first week.</p></div></div>
  <?php endif; ?>
  <?php foreach ($weeks as $w => $rows): $awards = array_filter($rows, function ($r) { return $r['kind'] !== 'W'; }); $earners = array_filter($rows, function ($r) { return $r['kind'] === 'W'; }); ?>
  <div class="card" id="w<?= h($w) ?>">
    <div class="section-t">Week <?= h($wkLabel($w)) ?> · <?= count($earners) ?> star<?= count($earners) === 1 ? '' : 's' ?> earned</div>
    <table class="st-t"><thead><tr><th>Award</th><th>Student</th><th>Handed over</th></tr></thead><tbody>
    <?php foreach (['C', 'R', 'B'] as $k): $list = array_filter($awards, function ($r) use ($k) { return $r['kind'] === $k; }); ?>
      <?php if (!$list): ?><tr><td><span class="aw"><?= h(PC_AWARDS[$k]) ?></span></td><td colspan="2" class="hint">No one this week</td></tr><?php endif; ?>
      <?php foreach ($list as $r): ?>
        <tr class="<?= $r['voided_at'] ? 'void' : '' ?>"><td><span class="aw"><?= h(PC_AWARDS[$k]) ?></span></td>
          <td><a href="admin_student.php?id=<?= (int)$r['student_id'] ?>"><?= h($nameOf($r)) ?></a> <span class="hint">#<?= h($r['roll_no']) ?></span></td>
          <td><?php if ($r['voided_at']): ?><span class="hint">Absent · drawn again</span>
          <?php elseif ($r['handed_at']): ?><form method="post"><?= pc_csrf_field() ?><input type="hidden" name="do" value="hand"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><span class="ok">✓ Gift and star given<small><?= h(date('j M', strtotime($r['handed_at']))) ?><?= $r['handed_by'] ? ' · ' . h($r['handed_by']) : '' ?></small></span> <button class="btn sm" type="submit" name="on" value="">Undo</button></form>
          <?php else: ?><form method="post"><?= pc_csrf_field() ?><input type="hidden" name="do" value="hand"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn sm primary" type="submit" name="on" value="1">Gift and star given</button></form>
            <?php if ($k === 'B'): ?><form method="post" onsubmit="return confirm('<?= h(addslashes($nameOf($r))) ?> is absent: no award, and the draw runs again. Continue?')"><?= pc_csrf_field() ?><input type="hidden" name="do" value="absent"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn sm" type="submit">Absent: draw again</button></form><?php endif; ?>
          <?php endif; ?></td></tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody></table>

    <div class="section-t" style="margin-top:16px">Weekly stars · 4 or more practice days</div>
    <?php if (!$earners): ?><p class="hint">No one practised on 4 days this week.</p><?php else: ?>
    <table class="st-t"><tbody>
      <?php foreach ($earners as $r): ?>
        <tr><td><a href="admin_student.php?id=<?= (int)$r['student_id'] ?>"><?= h($nameOf($r)) ?></a> <span class="hint">#<?= h($r['roll_no']) ?></span></td>
          <td><form method="post"><?= pc_csrf_field() ?><input type="hidden" name="do" value="hand"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <?php if ($r['handed_at']): ?><span class="ok">✓ Star given</span> <button class="btn sm" type="submit" name="on" value="">Undo</button>
          <?php else: ?><button class="btn sm primary" type="submit" name="on" value="1">Star given</button><?php endif; ?></form></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php if (array_filter($earners, function ($r) { return !$r['handed_at']; })): ?>
      <form method="post" style="margin-top:10px"><?= pc_csrf_field() ?><input type="hidden" name="do" value="hand_week"><input type="hidden" name="class" value="<?= h($class) ?>"><input type="hidden" name="week" value="<?= h($w) ?>"><button class="btn sm" type="submit">Mark all weekly stars given</button></form>
    <?php endif; endif; ?>
  </div>
  <?php endforeach; ?>
  <?php if (!$showAll && $weeksSaved > count($weeks)): ?>
    <p><a class="btn" href="admin_stars.php?<?= h(http_build_query(['class' => $class, 'all' => 1])) ?>">Show all <?= $weeksSaved ?> weeks</a></p>
  <?php endif; ?>

  <div class="card">
    <div class="section-t"><?= h($class) ?> · stars on each certificate</div>
    <?php if (!$students): ?><div class="empty"><h3>No students in this class</h3></div><?php else: ?>
    <div style="overflow-x:auto"><table class="st-t"><thead><tr><th>Student</th><th class="num">Stars</th><th>Band</th><th class="num">To give</th><th class="num">Days this week</th></tr></thead><tbody>
      <?php foreach ($students as $s): ?>
        <tr><td><a href="admin_student.php?id=<?= $s['id'] ?>"><?= h($s['name'] !== '' ? $s['name'] : 'Roll ' . $s['roll_no']) ?></a> <span class="hint">#<?= h($s['roll_no']) ?></span></td>
          <td class="num"><b><?= $s['stars'] ?></b></td>
          <td><?php $b = pc_band($s['stars']); echo $b ? '<span class="band ' . $b . '">' . $b . '</span>' : '<span class="hint">–</span>'; ?></td>
          <td class="num"><?= $s['due'] ?: '<span class="hint">0</span>' ?></td>
          <td class="num"><?= $s['days'] ?> of <?= PC_STAR_DAYS ?><?= $s['days'] >= PC_STAR_DAYS ? ' ✓' : '' ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <p class="hint" style="margin-top:8px">"To give" = stickers and awards not yet handed over. "Days this week" = practice days so far. Bands: Bronze 5–10 stars, Silver 11–20, Gold 21 or more. "Practice days this week" helps with nudges: a student on 2 or 3 days by Friday is close to a star.</p>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php pc_page_end();
