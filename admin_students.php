<?php
/**
 * English Buddy - backend: Students.
 * ---------------------------------------------------------------------------
 * Pick a class (a teacher with one class goes straight to it), find a student
 * by name or roll, and tap their tile to open their own page
 * (admin_student.php). Built for phones: a class has at most about 30
 * students, so all of them are shown as tiles.
 * Tile colour, from the last 7 days (today and the 6 days before):
 *   grey  - never practised
 *   red   - no reading in the last 7 days, or average score below 5
 *   green - practised on 3 or more of the 7 days and average 6.5 or more
 *   amber - everything else
 * Tiles are sorted worst first: grey, red, amber, green (see below).
 * Adding students, sign-in switches, passwords, CSV and slips are on the
 * Student admin tab (admin_studentadmin.php).
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
$me  = pc_require_login();
$pdo = pc_db();

/* Old links to the password list / slips now live on Student admin. */
if (isset($_GET['download']) || isset($_GET['print'])) {
  pc_redirect('admin_studentadmin.php?' . http_build_query(array_intersect_key($_GET, array_flip(['download', 'print', 'class', 'id']))));
}

const ST_GREEN_DAYS = 3;     // days practised in the last 7 for green
const ST_GREEN_AVG  = 6.5;   // average score (out of 10) for green
const ST_RED_AVG    = 5.0;   // average below this is red

/* The tile's colour and its small line, from the last 7 days. */
function st_status($r) {
  $days = (int)$r['days7']; $avg = $r['avg7'] !== null ? (float)$r['avg7'] : null;
  if ((int)$r['total'] === 0) return ['grey', 'Not started'];
  if ($days === 0) return ['red', 'Not practised in 7 days'];
  $line = $days . ' day' . ($days === 1 ? '' : 's') . ($avg !== null ? ' · avg ' . number_format($avg, 1) : '');
  if ($avg !== null && $avg < ST_RED_AVG) return ['red', $line];
  if ($days >= ST_GREEN_DAYS && $avg !== null && $avg >= ST_GREEN_AVG) return ['green', $line];
  return ['amber', $line];
}

$isAdmin = pc_is_admin($me);
$classOptions = pc_class_options($me);

/* The class: from the link, else the last one picked, else a teacher's only class. */
$pick = substr(trim((string)($_GET['class'] ?? '')), 0, 40);
if ($pick === '' && !isset($_GET['class'])) $pick = (string)($_SESSION['eb_students_class'] ?? '');
if ($pick !== '' && !in_array($pick, $classOptions, true)) $pick = '';
if ($pick === '' && count($classOptions) === 1) $pick = $classOptions[0];
$_SESSION['eb_students_class'] = $pick;

$students = [];
if ($pick !== '') {
  $st = $pdo->prepare("SELECT s.id, s.roll_no, s.name, COUNT(a.id) total,
                              COUNT(DISTINCT CASE WHEN a.created_at >= CURDATE() - INTERVAL 6 DAY THEN DATE(a.created_at) END) days7,
                              AVG(CASE WHEN a.created_at >= CURDATE() - INTERVAL 6 DAY THEN a.overall END) avg7
                       FROM students s LEFT JOIN attempts a ON a.student_id = s.id
                       WHERE s.class_code=? GROUP BY s.id ORDER BY CAST(s.roll_no AS UNSIGNED), s.roll_no");
  $st->execute([$pick]);
  $students = $st->fetchAll();
}
$legend = ['green' => 0, 'amber' => 0, 'red' => 0, 'grey' => 0];
foreach ($students as &$s) { [$s['col'], $s['line']] = st_status($s); $legend[$s['col']]++; }
unset($s);
/* Worst first: not started, then red, amber, green. Within a colour: no practice in
   7 days first, then the lowest average, then the fewest days, then roll number. */
$rank = ['grey' => 0, 'red' => 1, 'amber' => 2, 'green' => 3];
foreach ($students as $i => &$s) $s['pos'] = $i;
unset($s);
usort($students, function ($a, $b) use ($rank) {
  $avg = function ($r) { return ((int)$r['days7'] === 0 || $r['avg7'] === null) ? -1.0 : (float)$r['avg7']; };
  return [$rank[$a['col']], $avg($a), (int)$a['days7'], $a['pos']] <=> [$rank[$b['col']], $avg($b), (int)$b['days7'], $b['pos']];
});
$counts = [];
if ($pick === '' && $classOptions) {
  [$w, $p] = pc_class_where($me, 's');
  $st = $pdo->prepare("SELECT s.class_code, COUNT(*) n FROM students s WHERE $w GROUP BY s.class_code");
  $st->execute($p);
  foreach ($st->fetchAll() as $r) $counts[$r['class_code']] = (int)$r['n'];
}

pc_page_start('Students', 'students', $me);
?>
<style>
  .tiles{ display:grid; grid-template-columns:repeat(auto-fill, minmax(150px, 1fr)); gap:8px; }
  .tile{ display:flex; flex-direction:column; justify-content:center; gap:2px; min-height:58px; padding:10px 12px;
         border:1px solid var(--line); border-radius:var(--r-sm); background:var(--surface); color:var(--ink); text-decoration:none; }
  .tile:hover, .tile:focus-visible{ border-color:var(--brand); background:var(--accent-soft); }
  .tile b{ font-size:14.5px; line-height:1.25; overflow-wrap:anywhere; }
  .tile span{ font-size:12px; color:var(--muted); }
  .tile[hidden]{ display:none; }
  .tile.green{ background:#e9f7ee; border-color:#8fd0a7; border-left:5px solid #2e9e5b; }
  .tile.amber{ background:#fff5e2; border-color:#f0cf8a; border-left:5px solid #d99a00; }
  .tile.red{ background:#fdecec; border-color:#efaaaa; border-left:5px solid #d14343; }
  .tile.grey{ background:var(--surface-2); border-left:5px solid #a7a39b; }
  .tile.green:hover, .tile.amber:hover, .tile.red:hover, .tile.grey:hover{ border-color:var(--brand); }
  .legend{ display:flex; flex-wrap:wrap; gap:6px 14px; font-size:12.5px; color:var(--muted); margin:0 0 10px; }
  .legend i{ display:inline-block; width:10px; height:10px; border-radius:3px; margin-right:5px; vertical-align:-1px; }
  .tile.cls b{ font-size:17px; }
  .stbar{ display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; margin-bottom:14px; }
  .stbar .f{ flex:1 1 180px; }
  .stbar .f.s{ flex:0 1 160px; }
  @media (max-width:420px){ .tiles{ grid-template-columns:1fr 1fr; } .stbar .f.s{ flex:1 1 100%; } }
</style>
<div class="stack">
<?php if (!$classOptions): ?>
  <div class="card"><div class="empty">
    <?php if ($isAdmin): ?><h3>No students yet</h3><p class="hint">Add them on the Student admin tab.</p><p><a class="btn primary" href="admin_studentadmin.php">Student admin</a></p>
    <?php else: ?><h3>No classes assigned yet</h3><p class="hint">Ask the admin to give your login a class code.</p><?php endif; ?>
  </div></div>

<?php elseif ($pick === ''): ?>
  <div class="card">
    <div class="section-t">Select a class</div>
    <div class="tiles">
      <?php foreach ($classOptions as $c): ?>
        <a class="tile cls" href="admin_students.php?class=<?= h(rawurlencode($c)) ?>"><b><?= h($c) ?></b><span><?= (int)($counts[$c] ?? 0) ?> student<?= ($counts[$c] ?? 0) === 1 ? '' : 's' ?></span></a>
      <?php endforeach; ?>
    </div>
  </div>

<?php else: ?>
  <div class="card">
    <div class="stbar">
      <?php if (count($classOptions) > 1): ?>
      <form method="get" class="f s"><label class="fl" for="s_class">Class</label>
        <select id="s_class" name="class" onchange="this.form.submit()">
          <?php foreach ($classOptions as $c): ?><option value="<?= h($c) ?>"<?= $c === $pick ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
        </select><noscript><button class="btn" type="submit">Show</button></noscript></form>
      <?php endif; ?>
      <div class="f"><label class="fl" for="s_find">Find</label>
        <input type="search" id="s_find" placeholder="Name or roll number" autocomplete="off"></div>
    </div>
    <div class="section-t"><span id="s_count"><?= count($students) ?></span> student<?= count($students) === 1 ? '' : 's' ?> · class <?= h($pick) ?></div>
    <?php if (!$students): ?>
      <div class="empty"><h3>No students in <?= h($pick) ?> yet</h3><p class="hint"><?= $isAdmin ? 'Add them on the Student admin tab.' : 'Ask the admin to add them.' ?></p></div>
    <?php else: ?>
    <div class="legend">
      <span><i style="background:#2e9e5b"></i>On track <b><?= $legend['green'] ?></b></span>
      <span><i style="background:#d99a00"></i>Needs a push <b><?= $legend['amber'] ?></b></span>
      <span><i style="background:#d14343"></i>Needs attention <b><?= $legend['red'] ?></b></span>
      <span><i style="background:#a7a39b"></i>Not started <b><?= $legend['grey'] ?></b></span>
    </div>
    <p class="hint" style="margin:-4px 0 10px">Last 7 days. Green: practised on <?= ST_GREEN_DAYS ?>+ days with average <?= ST_GREEN_AVG ?>+. Red: no practice, or average below <?= number_format(ST_RED_AVG, 0) ?>. Amber: in between.</p>
    <div class="tiles" id="s_tiles">
      <?php foreach ($students as $s): ?>
        <a class="tile <?= $s['col'] ?>" href="admin_student.php?id=<?= (int)$s['id'] ?>" data-find="<?= h(mb_strtolower(($s['name'] ?? '') . ' #' . $s['roll_no'])) ?>" data-roll="<?= h(mb_strtolower($s['roll_no'])) ?>">
          <b><?= h($s['name'] ?: 'Roll ' . $s['roll_no']) ?></b><span>Roll <?= h($s['roll_no']) ?> · <?= h($s['line']) ?></span></a>
      <?php endforeach; ?>
    </div>
    <p class="hint" id="s_none" hidden>No student matches.</p>
    <?php endif; ?>
  </div>
<?php endif; ?>
</div>
<script>
(function () {
  var box = document.getElementById('s_find'), tiles = document.querySelectorAll('#s_tiles .tile');
  if (!box || !tiles.length) return;
  box.addEventListener('input', function () {
    var q = box.value.trim().toLowerCase().replace(/^#/, ''), n = 0;
    tiles.forEach(function (t) {
      var show = q === '' || t.getAttribute('data-find').indexOf(q) !== -1 || t.getAttribute('data-roll').indexOf(q) === 0;
      t.hidden = !show; if (show) n++;
    });
    document.getElementById('s_count').textContent = n;
    document.getElementById('s_none').hidden = n > 0;
  });
})();
</script>
<?php pc_page_end();
