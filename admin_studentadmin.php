<?php
/**
 * English Buddy - backend: Student admin.
 * ---------------------------------------------------------------------------
 * Admin only: the two sign-in switches (roster only, passwords required) and
 * adding students (one at a time, or paste / upload a whole class).
 * Admins and teachers (their own classes only): student passwords - download
 * the list as CSV, print cut-out slips, make any missing passwords.
 * Each student's own page (admin_student.php, from the Students tab) has new
 * password, edit, and - admin only - reset progress and delete.
 * Every action is checked on the server.
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
$me  = pc_require_login();
$pdo = pc_db();
$isAdmin = pc_is_admin($me);

const ROLL_RE = '/^[A-Za-z0-9._\/-]{1,40}$/';
const NEW_CLASS = '__new__';   // the "+ New class" choice in the class drop-downs

function clean_class($c) { return substr(trim((string)$c), 0, 40); }
function clean_roll($r)  { return substr(trim((string)$r), 0, 40); }
function clean_name($n)  { return substr(trim(preg_replace('/\s+/', ' ', (string)$n)), 0, 80); }

function back() {
  $q = array_filter(['class' => $_POST['back_class'] ?? $_GET['class'] ?? '']);
  pc_redirect('admin_studentadmin.php' . ($q ? '?' . http_build_query($q) : ''));
}

/* The class from the drop-down, or the typed code when "+ New class" is picked. */
function posted_class($me) {
  $c = (string)($_POST['class'] ?? '');
  return pc_class_canon(clean_class($c === NEW_CLASS ? ($_POST['class_new'] ?? '') : $c), pc_class_options($me));
}

/* The roll number after the highest one in use. Classes numbered v1, v2... continue
   the same way; where styles are mixed, the most common one wins. Gaps are not filled. */
function next_roll($rolls) {
  $styles = []; $used = [];
  foreach ($rolls as $r) {
    $used[strtolower($r)] = true;
    if (!preg_match('/^(.*?)(\d{1,17})$/', $r, $m)) continue;
    $k = strtolower($m[1]);
    $s = $styles[$k] ?? ['n' => 0, 'max' => -1, 'prefix' => $m[1], 'width' => 0];
    $s['n']++;
    if ((int)$m[2] > $s['max']) { $s['max'] = (int)$m[2]; $s['prefix'] = $m[1]; $s['width'] = strlen($m[2]); }
    $styles[$k] = $s;
  }
  if (!$styles) return $rolls ? '' : '1';
  usort($styles, function ($a, $b) { return $b['n'] <=> $a['n']; });
  $s = $styles[0]; $n = $s['max'];
  do { $n++; $next = $s['prefix'] . str_pad((string)$n, $s['width'], '0', STR_PAD_LEFT); } while (isset($used[strtolower($next)]));
  return $next;
}

/* Lines like "12, Priya Sharma", "12<TAB>Priya", "12 Priya". Header rows are skipped. */
function parse_roster($text) {
  $out = []; $bad = []; $first = true;
  foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
    $line = trim($line, " \t\xEF\xBB\xBF");
    if ($line === '') { $first = true; continue; }   // a new block (pasted text, then the file) may start with its own header
    if (preg_match('/[,;\t]/', $line)) { $parts = preg_split('/\s*[,;\t]\s*/', $line, 2); }
    else { $parts = preg_split('/\s+/', $line, 2); }
    $roll = clean_roll(trim($parts[0], " \"'")); $name = clean_name(trim($parts[1] ?? '', " \"'"));
    $isHeader = $first && (preg_match('/^(roll|no\.?|number|sr\.?|s\.?\s?no\.?|id)$/i', $roll) || preg_match('/^(student\s*)?name$/i', $name));
    $first = false;
    if ($isHeader) continue;                                                          // header row
    if (!preg_match(ROLL_RE, $roll)) { $bad[] = $line; continue; }
    $out[] = [$roll, $name];
  }
  return [$out, $bad];
}

/* ------------------------------ actions ------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  pc_csrf_check();
  $do = (string)($_POST['do'] ?? '');

  if (($do === 'add' || $do === 'bulk') && $isAdmin) {
    $class = posted_class($me);
    if ($class === '' || !pc_class_ok($me, $class)) { pc_flash('Pick a class first.', 'err'); back(); }
    if ($do === 'add') {
      $rows = [[clean_roll($_POST['roll'] ?? ''), clean_name($_POST['name'] ?? '')]]; $bad = [];
      [$roll, $name] = $rows[0];
      $_POST['back_class'] = $class;
      $_SESSION['add_draft'] = ['class' => $class, 'name' => $name];   // refill the form if this does not go through
      if (!preg_match(ROLL_RE, $roll)) { pc_flash('Roll number: letters, numbers, - / . _ only.', 'err'); back(); }
      $ins = $pdo->prepare("INSERT IGNORE INTO students (class_code, roll_no, name, password) VALUES (?,?,?,?)");
      $ins->execute([$class, $roll, $name !== '' ? $name : null, pc_make_password()]);
      if (!$ins->rowCount()) {
        $st = $pdo->prepare("SELECT name FROM students WHERE class_code=? AND roll_no=?"); $st->execute([$class, $roll]);
        $who = (string)$st->fetchColumn();
        pc_flash('Not added: roll ' . $roll . ' in ' . $class . ' is already taken' . ($who !== '' ? ' by ' . $who : '') . '. Use another roll number.', 'err');
        back();
      }
      unset($_SESSION['add_draft']);
      $_SESSION['just_added'] = (int)$pdo->lastInsertId();
      pc_redirect('admin_studentadmin.php?' . http_build_query(['class' => $class]));
    } else {
      $text = (string)($_POST['list'] ?? '');
      if (!empty($_FILES['csv']['tmp_name']) && is_uploaded_file($_FILES['csv']['tmp_name'])) $text .= "\n" . file_get_contents($_FILES['csv']['tmp_name'], false, null, 0, 200000);
      [$rows, $bad] = parse_roster($text);
      if (!$rows) { pc_flash('No students found. Put one per line: roll number, then name.', 'err'); back(); }
    }
    $ins = $pdo->prepare("INSERT IGNORE INTO students (class_code, roll_no, name, password) VALUES (?,?,?,?)");
    $added = 0; $dupes = [];
    foreach ($rows as [$roll, $name]) {
      $ins->execute([$class, $roll, $name !== '' ? $name : null, pc_make_password()]);
      if ($ins->rowCount()) $added++; else $dupes[] = $roll;
    }
    $msg = $added . ' student' . ($added === 1 ? '' : 's') . ' added to ' . $class . '.';
    if ($dupes) $msg .= ' Already on the roster, skipped: roll ' . implode(', ', array_slice($dupes, 0, 12)) . (count($dupes) > 12 ? '…' : '') . '.';
    if ($bad)   $msg .= ' Could not read ' . count($bad) . ' line' . (count($bad) === 1 ? '' : 's') . ': "' . implode('", "', array_slice($bad, 0, 3)) . '".';
    pc_flash($msg, ($added || !$bad) ? 'ok' : 'err');
    $_POST['back_class'] = $class;
    back();
  }

  if ($do === 'fillpw') {
    $class = clean_class($_POST['back_class'] ?? '');
    if ($class !== '' && !pc_class_ok($me, $class)) $class = '';
    $n = pc_fill_passwords($pdo, pc_allowed_classes($me), $class);
    pc_flash($n ? $n . ' password' . ($n === 1 ? '' : 's') . ' made. Download or print the list below.' : 'Every student already has a password.');
    back();
  }

  if ($do === 'pwswitch' && $isAdmin) {
    $on = !empty($_POST['on']);
    if ($on) pc_fill_passwords($pdo);   // nobody is left without one
    pc_set_setting($pdo, 'student_passwords', $on ? '1' : '0');
    pc_flash($on ? 'Passwords required is ON: students sign in with class code, roll number and password. Phones already signed in are asked for the password once.'
                 : 'Passwords required is OFF: students can sign in with class code and roll number only.');
    back();
  }

  if ($do === 'roster' && $isAdmin) {
    pc_set_setting($pdo, 'roster_only', !empty($_POST['on']) ? '1' : '0');
    pc_flash(!empty($_POST['on']) ? 'Roster only is ON: students must be added here before they can sign in.' : 'Roster only is OFF: any class code and roll number can sign in.');
    back();
  }
  if ($do === 'add' || $do === 'bulk' || $do === 'pwswitch' || $do === 'roster') pc_flash('Only the admin can do that.', 'err');
  back();
}

/* ------------------------------ password list: CSV download / printable slips ------------------------------ */
if (isset($_GET['download']) || isset($_GET['print'])) {
  $cls = trim((string)($_GET['class'] ?? ''));
  if ($cls !== '' && !pc_class_ok($me, $cls)) $cls = '';
  pc_fill_passwords($pdo, pc_allowed_classes($me), $cls);   // never hand out a blank
  [$w, $p] = pc_class_where($me, 's');
  if ($cls !== '') { $w .= ' AND s.class_code = ?'; $p[] = $cls; }
  if (!empty($_GET['id'])) { $w .= ' AND s.id = ?'; $p[] = (int)$_GET['id']; }   // one student's slip (student page)
  $st = $pdo->prepare("SELECT s.class_code, s.roll_no, s.name, s.password FROM students s WHERE $w
                       ORDER BY s.class_code, CAST(s.roll_no AS UNSIGNED), s.roll_no");
  $st->execute($p);
  $rows = $st->fetchAll();
  $fileBase = 'passwords-' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $cls !== '' ? $cls : 'all-classes') . '-' . date('Y-m-d');

  if (isset($_GET['download'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileBase . '.csv"');
    header('Cache-Control: no-store');
    $safe = function ($v) { $v = (string)$v; return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v; };   // no spreadsheet formulas
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel reads names correctly
    fputcsv($out, ['Class', 'Roll no', 'Name', 'Password']);
    foreach ($rows as $r) fputcsv($out, [$safe($r['class_code']), $safe($r['roll_no']), $safe($r['name']), $r['password']]);
    fclose($out);
    exit;
  }

  // printable slips, one per student, to cut out and hand over
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  $appUrl = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
  header('Cache-Control: no-store');
  ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h('Password slips ' . ($cls !== '' ? $cls : '')) ?></title>
<style>
  body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;margin:16px;color:#1d2a26}
  .bar{display:flex;gap:10px;align-items:center;margin-bottom:14px;flex-wrap:wrap}
  .bar button,.bar a{font:inherit;padding:8px 14px;border-radius:8px;border:1px solid #c9d3cf;background:#fff;color:#1d2a26;text-decoration:none;cursor:pointer}
  .bar button{background:#0f766e;color:#fff;border-color:#0f766e}
  .grid{display:grid;grid-template-columns:repeat(2,1fr);gap:0}
  .slip{border:1px dashed #9aa8a3;padding:12px 14px;break-inside:avoid;page-break-inside:avoid}
  .slip h3{margin:0 0 2px;font-size:15px}
  .slip .u{font-size:12px;color:#4b5b56;word-break:break-all;margin-bottom:8px}
  .slip table{border-collapse:collapse;font-size:14px}
  .slip td{padding:2px 10px 2px 0}
  .slip td:first-child{color:#4b5b56}
  .pw{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:20px;font-weight:700;letter-spacing:3px}
  .nm{font-weight:600}
  @media print{.bar{display:none}body{margin:8mm}}
</style></head><body>
<div class="bar"><button type="button" onclick="window.print()">Print</button>
  <a href="admin_studentadmin.php<?= $cls !== '' ? '?class=' . h(rawurlencode($cls)) : '' ?>">Back to Student admin</a>
  <span><?= count($rows) ?> slip<?= count($rows) === 1 ? '' : 's' ?><?= $cls !== '' ? ' · class ' . h($cls) : '' ?></span></div>
<?php if (!$rows): ?><p>No students here yet.</p><?php endif; ?>
<div class="grid">
<?php foreach ($rows as $r): ?>
  <div class="slip">
    <h3>English Buddy - AI Powered</h3>
    <div class="u"><?= h($appUrl) ?></div>
    <table>
      <tr><td>Name</td><td class="nm"><?= h($r['name'] ?: '-') ?></td></tr>
      <tr><td>Class code</td><td class="pw"><?= h($r['class_code']) ?></td></tr>
      <tr><td>Roll number</td><td class="pw"><?= h($r['roll_no']) ?></td></tr>
      <tr><td>Password</td><td class="pw"><?= h($r['password']) ?></td></tr>
    </table>
  </div>
<?php endforeach; ?>
</div>
</body></html>
<?php
  exit;
}

/* ------------------------------ page ------------------------------ */
$classOptions = pc_class_options($me);
$pickClass = clean_class($_GET['class'] ?? '');
if ($pickClass !== '' && !pc_class_ok($me, $pickClass)) $pickClass = '';
if ($pickClass === '' && !$isAdmin && count($classOptions) === 1) $pickClass = $classOptions[0];
$roster = pc_roster_only($pdo);
$pwOn = pc_passwords_required($pdo);
[$mw, $mp] = pc_class_where($me, 's');
if ($pickClass !== '') { $mw .= ' AND s.class_code = ?'; $mp[] = $pickClass; }
$mst = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(s.password IS NULL OR s.password = ''),0) missing FROM students s WHERE $mw");
$mst->execute($mp);
$cnt = $mst->fetch();
$missingPw = (int)$cnt['missing'];

/* for the add forms (admin only) */
$draft = $_SESSION['add_draft'] ?? null; $justId = (int)($_SESSION['just_added'] ?? 0); $just = null;
unset($_SESSION['add_draft'], $_SESSION['just_added']);
$classCounts = []; $nextRolls = [];
if ($isAdmin) {
  $byClass = [];
  foreach ($pdo->query("SELECT class_code, roll_no FROM students") as $r) $byClass[strtolower($r['class_code'])][] = $r['roll_no'];
  foreach ($byClass as $k => $rolls) { $classCounts[$k] = count($rolls); $nextRolls[$k] = next_roll($rolls); }
  if ($justId) { $st = $pdo->prepare("SELECT id, class_code, roll_no, name, password FROM students WHERE id=?"); $st->execute([$justId]); $just = $st->fetch() ?: null; }
}
$addClass = $draft['class'] ?? $pickClass;
$addNew = !$classOptions || ($addClass !== '' && !in_array($addClass, $classOptions, true));   // a new code that has no students yet
$addRoll = $addClass !== '' ? ($nextRolls[strtolower($addClass)] ?? '1') : '';

/* Class drop-down, with "+ New class" at the end that opens a box for the new code. */
function class_picker($id, $options, $counts, $value, $isNew) {
  $o = '<option value="">Choose a class</option>';
  foreach ($options as $c) $o .= '<option value="' . h($c) . '"' . (!$isNew && $c === $value ? ' selected' : '') . '>' . h($c) . ' (' . pc_n_students($counts[strtolower($c)] ?? 0) . ')</option>';
  $o .= '<option value="' . NEW_CLASS . '"' . ($isNew ? ' selected' : '') . '>+ New class…</option>';
  return '<div class="f s" style="flex-basis:190px"><label class="fl" for="' . $id . '">Class</label><select id="' . $id . '" name="class" required data-classpick>' . $o . '</select></div>'
       . '<div class="f s" style="flex-basis:130px"' . ($isNew ? '' : ' hidden') . '><label class="fl" for="' . $id . '_new">New class code</label><input type="text" id="' . $id . '_new" name="class_new" maxlength="40" placeholder="e.g. 7B" value="' . ($isNew ? h($value) : '') . '"' . ($isNew ? ' required' : '') . '></div>';
}

pc_page_start('Student admin', 'stuadmin', $me);
?>
<div class="stack">

<?php if ($isAdmin): ?>
  <div class="card">
    <div class="row" style="align-items:center;justify-content:space-between">
      <div style="flex:1 1 300px">
        <b>Sign-in: roster only</b> <span class="pill <?= $roster ? 'on' : '' ?>"><?= $roster ? 'ON' : 'OFF' ?></span>
        <div class="hint"><?= $roster ? 'Students can sign in only if they are on the student list. Add new students below first.' : 'Any class code and roll number can sign in; new students appear automatically.' ?></div>
      </div>
      <form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="roster"><input type="hidden" name="on" value="<?= $roster ? '' : '1' ?>"><input type="hidden" name="back_class" value="<?= h($pickClass) ?>">
        <button class="btn" type="submit"><?= $roster ? 'Turn off' : 'Turn on' ?></button></form>
    </div>
  </div>
  <div class="card">
    <div class="row" style="align-items:center;justify-content:space-between">
      <div style="flex:1 1 300px">
        <b>Sign-in: passwords required</b> <span class="pill <?= $pwOn ? 'on' : '' ?>"><?= $pwOn ? 'ON' : 'OFF' ?></span>
        <div class="hint"><?= $pwOn ? 'Students sign in with class code, roll number and their password.' : 'Students can sign in with class code and roll number only. Hand out the passwords first, then turn this on.' ?></div>
      </div>
      <form method="post" class="inline"<?= $pwOn ? '' : ' onsubmit="return confirm(' . h(json_encode('Turn on passwords? Every student then needs their password to sign in, and phones already signed in will ask for it once. Hand out the slips first.')) . ')"' ?>>
        <?= pc_csrf_field() ?><input type="hidden" name="do" value="pwswitch"><input type="hidden" name="on" value="<?= $pwOn ? '' : '1' ?>"><input type="hidden" name="back_class" value="<?= h($pickClass) ?>">
        <button class="btn" type="submit"><?= $pwOn ? 'Turn off' : 'Turn on' ?></button></form>
    </div>
  </div>

  <div id="add">
  <?php if ($just): ?>
  <div class="flash ok"><b><?= h($just['name'] ?: 'Student') ?></b> added to <b><?= h($just['class_code']) ?></b>, roll <?= h($just['roll_no']) ?>.
    Password <b style="font-family:var(--mono)"><?= h($just['password']) ?></b> ·
    <a href="admin_studentadmin.php?print=1&amp;class=<?= h(rawurlencode($just['class_code'])) ?>&amp;id=<?= (int)$just['id'] ?>" target="_blank" rel="noopener">Print slip</a></div>
  <?php endif; ?>
  <div class="card">
    <div class="section-t">Add a student</div>
    <form method="post" class="row" autocomplete="off">
      <?= pc_csrf_field() ?><input type="hidden" name="do" value="add">
      <?= class_picker('a_class', $classOptions, $classCounts, $addClass, $addNew) ?>
      <div class="f"><label class="fl" for="a_name">Name</label><input type="text" id="a_name" name="name" maxlength="80" placeholder="e.g. Priya Sharma" value="<?= h($draft['name'] ?? '') ?>"></div>
      <div class="f s" style="flex-basis:120px"><label class="fl" for="a_roll">Roll no.</label><input type="text" id="a_roll" name="roll" required maxlength="40" value="<?= h($addRoll) ?>"></div>
      <div><button class="btn primary" type="submit">Add</button></div>
    </form>
    <p class="hint" style="margin:8px 0 0">The next free roll number is filled in for you. You can change it.</p>
    <details class="more" style="margin-top:14px">
      <summary>Add a whole class at once</summary>
      <form method="post" enctype="multipart/form-data" style="margin-top:12px">
        <?= pc_csrf_field() ?><input type="hidden" name="do" value="bulk">
        <div class="row">
          <?= class_picker('b_class', $classOptions, $classCounts, $addClass, $addNew) ?>
          <div class="f"><label class="fl" for="b_csv">Or upload a CSV file (roll, name)</label><input type="file" id="b_csv" name="csv" accept=".csv,.txt,text/csv,text/plain"></div>
        </div>
        <label class="fl" for="b_list" style="margin-top:10px">Paste one student per line: roll number, then name</label>
        <textarea id="b_list" name="list" placeholder="1, Priya Sharma&#10;2, Arjun Kumar&#10;3, Fatima Khan"></textarea>
        <div class="row" style="margin-top:10px;justify-content:space-between;align-items:center">
          <span class="hint">Students already on the roster are skipped, nothing is overwritten.</span>
          <button class="btn primary" type="submit">Add all</button>
        </div>
      </form>
    </details>
  </div>
  </div>
  <script>
  (function () {
    var NEW = <?= json_encode(NEW_CLASS) ?>, next = <?= json_encode((object)$nextRolls, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var roll = document.getElementById('a_roll'), filled = roll.value;
    <?php if ($just): ?>document.getElementById('add').scrollIntoView({ block: 'center' }); document.getElementById('a_name').focus({ preventScroll: true });   // ready for the next student
    <?php endif; ?>
    function fillRoll(code) {   // never overwrites a roll number typed by hand
      if (roll.value !== '' && roll.value !== filled) return;
      code = code.trim().toLowerCase();
      filled = code === '' ? '' : (Object.prototype.hasOwnProperty.call(next, code) ? next[code] : '1');
      roll.value = filled;
    }
    document.querySelectorAll('select[data-classpick]').forEach(function (sel) {
      var box = document.getElementById(sel.id + '_new');
      function changed() {
        var isNew = sel.value === NEW;
        box.parentNode.hidden = !isNew; box.required = isNew;
        if (sel.id === 'a_class') fillRoll(isNew ? box.value : sel.value);
      }
      sel.addEventListener('change', function () { changed(); if (sel.value === NEW) box.focus(); });
      box.addEventListener('input', changed);
    });
  })();
  </script>
<?php endif; ?>

<?php if (!$isAdmin && !$classOptions): ?>
  <div class="card"><div class="empty"><h3>No classes assigned yet</h3><p class="hint">Ask the admin to give your login a class code.</p></div></div>
<?php else: ?>
  <div class="card" id="passwords">
    <div class="section-t">Student passwords</div>
    <div class="hint" style="margin-bottom:10px">Each student has a 6-character password (letters and numbers; capitals don't matter when typing). New students get one automatically. To give one student a new password, open them on the Students tab.</div>
    <?php if (count($classOptions) > 1 || $isAdmin): ?>
    <form method="get" class="row" style="margin-bottom:12px">
      <div class="f s" style="flex-basis:180px"><label class="fl" for="p_class">Class</label>
        <select id="p_class" name="class" onchange="this.form.submit()">
          <option value=""><?= $isAdmin ? 'All classes' : 'All my classes' ?></option>
          <?php foreach ($classOptions as $c): ?><option value="<?= h($c) ?>"<?= $c === $pickClass ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
        </select></div>
      <noscript><div><button class="btn" type="submit">Show</button></div></noscript>
    </form>
    <?php endif; ?>
    <p class="hint"><?= $pickClass !== '' ? 'Class <b>' . h($pickClass) . '</b>' : ($isAdmin ? 'All classes' : 'All my classes') ?>: <?= (int)$cnt['n'] ?> student<?= (int)$cnt['n'] === 1 ? '' : 's' ?>.</p>
    <div class="row" style="align-items:center">
      <?php $pq = $pickClass !== '' ? '&class=' . rawurlencode($pickClass) : ''; ?>
      <a class="btn primary" href="admin_studentadmin.php?download=csv<?= h($pq) ?>">Download list (CSV)</a>
      <a class="btn" href="admin_studentadmin.php?print=1<?= h($pq) ?>" target="_blank" rel="noopener">Print slips</a>
      <?php if ($missingPw): ?>
      <form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="fillpw"><input type="hidden" name="back_class" value="<?= h($pickClass) ?>">
        <button class="btn" type="submit">Make missing passwords (<?= $missingPw ?>)</button></form>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
</div>
<?php pc_page_end();
