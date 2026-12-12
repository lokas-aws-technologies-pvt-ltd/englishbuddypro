<?php
/**
 * English Buddy - backend: Students.
 * ---------------------------------------------------------------------------
 * Pick a class (a teacher with one class goes straight to it), find a student
 * by name or roll, and tap their tile to open their own page
 * (admin_student.php). Built for phones: a class has at most about 30
 * students, so all of them are shown as tiles.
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
  $st = $pdo->prepare("SELECT id, roll_no, name FROM students WHERE class_code=? ORDER BY CAST(roll_no AS UNSIGNED), roll_no");
  $st->execute([$pick]);
  $students = $st->fetchAll();
}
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
    <div class="tiles" id="s_tiles">
      <?php foreach ($students as $s): ?>
        <a class="tile" href="admin_student.php?id=<?= (int)$s['id'] ?>" data-find="<?= h(mb_strtolower(($s['name'] ?? '') . ' #' . $s['roll_no'])) ?>" data-roll="<?= h(mb_strtolower($s['roll_no'])) ?>">
          <b><?= h($s['name'] ?: 'Roll ' . $s['roll_no']) ?></b><span>Roll <?= h($s['roll_no']) ?></span></a>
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
