<?php
/**
 * English Buddy - backend: one student's page (admin_student.php?id=N).
 * ---------------------------------------------------------------------------
 * Opened by clicking a name on the Students tab (also from the leaderboard and
 * the Developer tab's AI log). Teachers see only students in their own classes.
 *  1 header: name, class, roll, password, sign-in status, phones, last practice
 *  2 summary: points and class rank, readings, days, streaks, scores, AI checks
 *  3 last 30 days chart     4 skills (last 7 days vs all time)
 *  5 sentences              6 words to practise
 *  7 gifts and weekly wins (with the Rewarded tick)
 *  8 last 5 readings, or all of one day (CSV of all)     9 actions     10 private staff notes
 * Points use the same rules as the gift bar and leaderboard (points_lib.php).
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
require __DIR__ . '/points_lib.php';
$me  = pc_require_login();
$pdo = pc_db();
pc_points_init($pdo);

const STU_ROLL_RE = '/^[A-Za-z0-9._\/-]{1,40}$/';
const STU_RECENT  = 5;

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$st = $pdo->prepare("SELECT * FROM students WHERE id=?");
$st->execute([$id]);
$s = $st->fetch();
if (!$s || !pc_class_ok($me, $s['class_code'])) {
  http_response_code(404);
  pc_page_start('Student', 'students', $me);
  echo '<div class="card"><div class="empty"><h3>Student not found</h3><p class="hint">This student does not exist or is not in your classes.</p><p><a class="btn" href="admin_students.php">Back to Students</a></p></div></div>';
  pc_page_end(); exit;
}
$self = 'admin_student.php?id=' . $id;
$label = ($s['name'] ?: 'Roll ' . $s['roll_no']);
$staffName = function () use ($me) { return mb_substr((string)($me['name'] ?: $me['username']), 0, 120); };

/* ---------------- actions ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  pc_csrf_check();
  $do = (string)($_POST['do'] ?? '');
  if ($do === 'newpw') {
    $pw = pc_make_password();
    $pdo->prepare("UPDATE students SET password=?, pw_fails=0, pw_locked_until=NULL WHERE id=?")->execute([$pw, $id]);
    pc_end_sessions($pdo, $id);
    pc_flash('New password for ' . $label . ': ' . $pw . '. Their phones are signed out; they sign in again with this password.');
  } elseif ($do === 'unlock') {
    $pdo->prepare("UPDATE students SET pw_fails=0, pw_locked_until=NULL WHERE id=?")->execute([$id]);
    pc_flash($label . ' can try their password again now.');
  } elseif ($do === 'signout') {
    pc_end_sessions($pdo, $id);
    pc_flash($label . ' is signed out on every phone.');
  } elseif ($do === 'edit') {
    $class = substr(trim((string)($_POST['class'] ?? '')), 0, 40);
    $roll  = substr(trim((string)($_POST['roll'] ?? '')), 0, 40);
    $name  = substr(trim(preg_replace('/\s+/', ' ', (string)($_POST['name'] ?? ''))), 0, 80);
    if ($class === '' || !pc_class_ok($me, $class)) pc_flash('You can only move students into your own classes.', 'err');
    elseif (!preg_match(STU_ROLL_RE, $roll)) pc_flash('Roll number: letters, numbers, - / . _ only.', 'err');
    else {
      try {
        $pdo->prepare("UPDATE students SET class_code=?, roll_no=?, name=? WHERE id=?")->execute([$class, $roll, $name !== '' ? $name : null, $id]);
        pc_flash('Saved ' . ($name ?: 'roll ' . $roll) . ' (' . $class . ' · #' . $roll . ').');
      } catch (PDOException $e) { pc_flash('Another student already has roll ' . $roll . ' in ' . $class . '.', 'err'); }
    }
  } elseif (($do === 'reset' || $do === 'delete') && pc_is_admin($me)) {
    // admin only: clear practice, points and gifts (reset), or remove the student entirely (delete)
    $full = $label . ' (' . $s['class_code'] . ' · #' . $s['roll_no'] . ')';
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM attempts WHERE student_id=?")->execute([$id]);
    $pdo->prepare("DELETE FROM rewards WHERE student_id=?")->execute([$id]);
    if ($do === 'delete') {
      $pdo->prepare("DELETE FROM student_notes WHERE student_id=?")->execute([$id]);
      $pdo->prepare("DELETE FROM students WHERE id=?")->execute([$id]);
    }
    $pdo->commit();
    if ($do === 'delete') {
      pc_end_sessions($pdo, $id);
      pc_flash('Deleted ' . $full . ' and all their practice.');
      pc_redirect('admin_students.php?class=' . rawurlencode($s['class_code']));
    }
    pc_flash('Reset ' . $full . ': practice, points and gifts cleared.');
  } elseif ($do === 'reset' || $do === 'delete') {
    pc_flash('Only the admin can reset or delete a student.', 'err');
  } elseif ($do === 'note') {
    $note = trim(str_replace("\r", '', (string)($_POST['note'] ?? '')));
    if ($note === '') pc_flash('Write a note first.', 'err');
    else {
      $pdo->prepare("INSERT INTO student_notes (student_id, staff_id, staff_name, note) VALUES (?,?,?,?)")->execute([$id, $me['id'], $staffName(), mb_substr($note, 0, 2000)]);
      pc_flash('Note saved.');
    }
    pc_redirect($self . '#notes');
  } elseif ($do === 'delnote') {
    $n = $pdo->prepare("SELECT * FROM student_notes WHERE id=? AND student_id=?"); $n->execute([(int)($_POST['note_id'] ?? 0), $id]); $n = $n->fetch();
    if ($n && (pc_is_admin($me) || (int)$n['staff_id'] === (int)$me['id'])) {
      $pdo->prepare("DELETE FROM student_notes WHERE id=?")->execute([$n['id']]);
      pc_flash('Note deleted.');
    } else pc_flash('You can delete only your own notes.', 'err');
    pc_redirect($self . '#notes');
  } elseif ($do === 'reward') {
    $w = $pdo->prepare("SELECT * FROM weekly_winners WHERE id=? AND student_id=?"); $w->execute([(int)($_POST['win_id'] ?? 0), $id]); $w = $w->fetch();
    if ($w && pc_class_ok($me, $w['class_code'])) {
      if (!empty($_POST['on'])) $pdo->prepare("UPDATE weekly_winners SET rewarded_at=NOW(), rewarded_by=? WHERE id=? AND rewarded_at IS NULL")->execute([$staffName(), $w['id']]);
      else $pdo->prepare("UPDATE weekly_winners SET rewarded_at=NULL, rewarded_by=NULL WHERE id=?")->execute([$w['id']]);
      pc_flash(!empty($_POST['on']) ? 'Marked as rewarded.' : 'Rewarded tick removed.');
    }
    pc_redirect($self . '#wins');
  }
  pc_redirect($self);
}

/* ---------------- data ---------------- */
$st = $pdo->prepare("SELECT * FROM attempts WHERE student_id=? ORDER BY created_at, id");
$st->execute([$id]);
$rows = $st->fetchAll();
$c = pc_compute($rows);
$today = $pdo->query("SELECT CURDATE()")->fetchColumn();
$prog = pc_progress($c, $today);
[$classPts, $weekStart] = pc_class_points($pdo, $s['class_code']);
$rankOf = function ($key) use ($classPts, $id) {
  $ranked = pc_rank(array_values($classPts), $key); $with = 0; $mine = null;
  foreach ($ranked as $r) { if ($r['points'] > 0) $with++; if ($r['id'] === $id) $mine = $r; }
  return ['points' => $mine ? $mine['points'] : 0, 'rank' => $mine && $mine['points'] > 0 ? $mine['rank'] : null, 'of' => $with];
};
$rkWeek = $rankOf('week'); $rkAll = $rankOf('all');

$nAll = count($rows); $nWeek = 0; $nToday = 0; $days = [];
foreach ($rows as $r) { $d = substr($r['created_at'], 0, 10); $days[$d] = true; if ($r['created_at'] >= $weekStart) $nWeek++; if ($d === $today) $nToday++; }
$lastAt = $rows ? $rows[count($rows) - 1]['created_at'] : null;

$ai = $pdo->prepare("SELECT COALESCE(SUM(ok=1 AND created_at >= CURDATE()),0) t, COALESCE(SUM(ok=1),0) m, COALESCE(SUM(cost_usd),0) cost
                     FROM ai_calls WHERE class_code=? AND roll_no=? AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$ai->execute([$s['class_code'], $s['roll_no']]); $ai = $ai->fetch();
$phones = $pdo->prepare("SELECT created_at, last_used FROM student_sessions WHERE student_id=? ORDER BY COALESCE(last_used, created_at) DESC");
$phones->execute([$id]); $phones = $phones->fetchAll();
$locked = $s['pw_locked_until'] !== null && strtotime($s['pw_locked_until']) > time();

// last 30 days
$chart = [];
for ($i = 29; $i >= 0; $i--) $chart[date('Y-m-d', strtotime("$today -$i day"))] = ['n' => 0, 'sum' => 0.0, 'cnt' => 0];
foreach ($rows as $r) { $d = substr($r['created_at'], 0, 10); if (isset($chart[$d])) { $chart[$d]['n']++; if ($r['overall'] !== null) { $chart[$d]['sum'] += (float)$r['overall']; $chart[$d]['cnt']++; } } }
$maxN = max(1, max(array_column($chart, 'n')));

// skills: last 7 days vs all time
$since7 = date('Y-m-d', strtotime("$today -6 day"));
$skills = [['overall', 'Overall score', '/10'], ['fluency', 'Confidence (fluency)', '/10'], ['flow', 'Flow (pace and pauses)', '/10'],
           ['pronunciation', 'Pronunciation (AI)', '/10'], ['completeness', 'Completeness (AI)', '/10'], ['pace_wpm', 'Pace', ' words/min'],
           ['pause_count', 'Pauses per reading', ''], ['filler_count', 'Filler words per reading', ''], ['lead_ms', 'Start delay', ' s']];
$avg = function ($key, $from) use ($rows) {
  $sum = 0; $n = 0;
  foreach ($rows as $r) if (($from === null || $r['created_at'] >= $from) && $r[$key] !== null) { $sum += (float)$r[$key]; $n++; }
  if (!$n) return null;
  $v = $sum / $n;
  return $key === 'lead_ms' ? $v / 1000 : $v;
};

// sentences
$sentences = pc_sentences($pdo);
$pronMastered = pc_v2_on() ? [] : array_flip(pc_pron_mastered($pdo, $id));
$passedOnce = pc_v2_on() ? ($c['passed'] ?? []) : [];   // new rules: passed on the AI check, not yet mastered
$bySent = [];
foreach ($rows as $r) {
  $p = (int)$r['phrase_idx']; if ($p < 1) continue;
  if (!isset($bySent[$p])) $bySent[$p] = ['n' => 0, 'best' => null, 'last' => null, 'last_at' => null];
  $bySent[$p]['n']++;
  if ($r['overall'] !== null) { $v = (float)$r['overall']; $bySent[$p]['best'] = max($bySent[$p]['best'] ?? 0, $v); $bySent[$p]['last'] = $v; }
  $bySent[$p]['last_at'] = $r['created_at'];
}
uasort($bySent, function ($a, $b) { return ($a['best'] ?? -1) <=> ($b['best'] ?? -1); });
$notTried = 0;
foreach ($sentences as $sid => $sr) if ((int)$sr['active'] === 1 && !isset($bySent[$sid])) $notTried++;

// words
$words = [];
foreach ($rows as $r) foreach (['mispronounced' => 'mis', 'skipped' => 'skip'] as $col => $k) {
  $arr = $r[$col] ? json_decode($r[$col], true) : null;
  if (is_array($arr)) foreach ($arr as $wd) { $wd = strtolower(trim((string)$wd)); if ($wd === '') continue; $words[$wd] = $words[$wd] ?? ['mis' => 0, 'skip' => 0]; $words[$wd][$k]++; }
}
uasort($words, function ($a, $b) { return ($b['mis'] + $b['skip']) <=> ($a['mis'] + $a['skip']); });
$words = array_slice($words, 0, 15, true);

// gifts and wins
$cards = pc_cards($pdo, $id);
$v2 = pc_v2_on();                       // new points rules: no new cards, "passed" shown per sentence
$nextNo = count($cards) + 1; $nextNeed = $v2 ? 0 : pc_threshold($nextNo) - $c['total'];
$wins = $pdo->prepare("SELECT * FROM weekly_winners WHERE student_id=? ORDER BY week_start DESC, rank_no"); $wins->execute([$id]); $wins = $wins->fetchAll();

// notes
$notes = $pdo->prepare("SELECT * FROM student_notes WHERE student_id=? ORDER BY id DESC"); $notes->execute([$id]); $notes = $notes->fetchAll();

$engineName = function ($e) { return ['azure' => 'Azure', 'gemini' => 'Google AI', 'local' => 'Phone'][(string)$e] ?? ($e ? (string)$e : 'Phone'); };
$sentText = function ($p) use ($sentences) { return isset($sentences[$p]) ? (string)$sentences[$p]['text'] : 'Sentence #' . $p; };

/* ---------------- readings CSV ---------------- */
if (($_GET['download'] ?? '') === 'csv') {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="readings-' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $s['class_code'] . '-' . $s['roll_no']) . '-' . date('Y-m-d') . '.csv"');
  header('Cache-Control: no-store');
  $safe = function ($v) { $v = (string)$v; return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v; };   // no spreadsheet formulas
  $j = function ($v) { $a = $v ? json_decode($v, true) : null; return is_array($a) ? implode(' ', $a) : ''; };
  $out = fopen('php://output', 'w');
  fwrite($out, "\xEF\xBB\xBF");   // so Excel reads names correctly
  fputcsv($out, ['When', 'Class', 'Roll no', 'Name', 'Sentence no', 'Sentence', 'Checked by', 'Overall', 'Confidence', 'Flow', 'Pronunciation', 'Completeness',
                 'Pace wpm', 'Pauses', 'Longest pause ms', 'Start delay ms', 'Filler words', 'Mispronounced', 'Skipped', 'Seconds']);
  foreach (array_reverse($rows) as $r)
    fputcsv($out, [$r['created_at'], $safe($s['class_code']), $safe($s['roll_no']), $safe($s['name']), $r['phrase_idx'], $safe($sentText((int)$r['phrase_idx'])),
                   $engineName($r['engine']), $r['overall'], $r['fluency'], $r['flow'], $r['pronunciation'], $r['completeness'], $r['pace_wpm'], $r['pause_count'],
                   $r['longest_pause_ms'], $r['lead_ms'], $r['filler_count'], $safe($j($r['mispronounced'])), $safe($j($r['skipped'])), $r['duration_s']]);
  fclose($out);
  exit;
}

/* Readings: the last 5, or every reading on one day (?day=YYYY-MM-DD) */
$today = date('Y-m-d');
$day = (string)($_GET['day'] ?? '');
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]) || $day > $today) $day = '';
if ($day !== '') {
  $recent = array_values(array_filter(array_reverse($rows), function ($r) use ($day) { return substr($r['created_at'], 0, 10) === $day; }));
  $dayPrev = date('Y-m-d', strtotime($day . ' -1 day'));
  $dayNext = date('Y-m-d', strtotime($day . ' +1 day'));
} else {
  $recent = array_slice(array_reverse($rows), 0, STU_RECENT);
}
$dayUrl = function ($d) use ($self) { return $self . ($d !== '' ? '&day=' . $d : '') . '#readings'; };
$f1 = function ($v) { return $v === null ? '–' : number_format((float)$v, 1); };
$when = function ($ts) { return $ts ? date('j M Y, g:i a', strtotime($ts)) : '–'; };
$classOptions = pc_class_options($me);
if (!in_array($s['class_code'], $classOptions, true)) $classOptions[] = $s['class_code'];

pc_page_start($label, 'students', $me);
?>
<style>
  .st-head{ display:flex; flex-wrap:wrap; gap:10px 20px; align-items:flex-start; justify-content:space-between; }
  .st-head h2{ font-size:24px; line-height:1.2; }
  .st-meta{ display:flex; flex-wrap:wrap; gap:6px 16px; font-size:14px; color:var(--muted); margin-top:6px; }
  .st-meta b{ color:var(--ink); }
  .pwc{ font-family:var(--mono); font-weight:600; background:var(--surface-2); padding:1px 7px; border-radius:6px; }
  .tiles{ display:grid; grid-template-columns:repeat(4,1fr); gap:10px; }
  .tile{ border:1px solid var(--line-soft); border-radius:var(--r-sm); background:var(--ground); padding:12px 13px; min-width:0; }
  .tile .v{ font-weight:700; font-size:22px; line-height:1.15; }
  .tile .l{ font-size:12px; color:var(--muted); margin-top:4px; }
  .up{ color:var(--good); } .down{ color:var(--crit); }
  .ch{ display:grid; grid-template-columns:repeat(30,1fr); gap:3px; height:140px; align-items:end; border-bottom:1px solid var(--line); }
  .ch .col{ position:relative; height:100%; display:flex; align-items:flex-end; }
  .ch .col i{ display:block; width:100%; background:var(--brand); opacity:.55; border-radius:3px 3px 0 0; }
  .ch .col b{ position:absolute; left:50%; width:7px; height:7px; margin:0 0 -3.5px -3.5px; border-radius:50%; background:var(--ink); }
  .ch .col.today i{ opacity:1; }
  .xlab{ display:flex; justify-content:space-between; font-family:var(--mono); font-size:10.5px; color:var(--dim); margin-top:5px; }
  .legend{ display:flex; gap:14px; font-size:12px; color:var(--muted); margin-top:6px; }
  .legend span::before{ content:""; display:inline-block; width:10px; height:10px; margin-right:5px; vertical-align:-1px; border-radius:2px; background:var(--brand); opacity:.55; }
  .legend span.dot::before{ border-radius:50%; background:var(--ink); opacity:1; width:8px; height:8px; }
  .bar10{ height:8px; background:var(--surface-2); border-radius:5px; overflow:hidden; min-width:60px; }
  .bar10 i{ display:block; height:100%; background:var(--brand); border-radius:5px; }
  .wordchips{ display:flex; flex-wrap:wrap; gap:6px; }
  .wordchips span{ border:1px solid var(--line); border-radius:999px; padding:4px 11px; font-size:13.5px; background:var(--ground); }
  .wordchips small{ color:var(--dim); margin-left:4px; }
  .gift{ display:flex; gap:10px; align-items:center; }
  .gift img{ width:34px; height:34px; border-radius:7px; object-fit:cover; }
  .gift .ic{ font-size:24px; width:34px; text-align:center; }
  .note{ border:1px solid var(--line-soft); border-radius:var(--r-sm); background:var(--ground); padding:10px 12px; white-space:pre-wrap; word-break:break-word; }
  .note .by{ display:flex; justify-content:space-between; gap:10px; font-size:12px; color:var(--dim); margin-bottom:4px; white-space:normal; }
  .acts{ display:flex; flex-wrap:wrap; gap:8px; }
  textarea{ width:100%; min-height:80px; font:inherit; padding:10px; border:1px solid var(--line); border-radius:var(--r-sm); background:var(--surface); }
  .rw-ok{ color:var(--good); font-weight:600; font-size:13px; }
  .med{ font-size:18px; }
  @media (max-width:640px){ .tiles{ grid-template-columns:repeat(2,1fr); } .st-head h2{ font-size:21px; } .ch{ gap:2px; height:110px; } }
</style>
<div class="stack">

  <!-- 1. header -->
  <div class="card">
    <p style="margin:0 0 8px"><a href="admin_students.php?class=<?= h(urlencode($s['class_code'])) ?>">← <?= h($s['class_code']) ?> students</a></p>
    <div class="st-head">
      <div>
        <h2><?= h($label) ?></h2>
        <div class="st-meta">
          <span>Class <b><?= h($s['class_code']) ?></b></span><span>Roll <b>#<?= h($s['roll_no']) ?></b></span>
          <span>Password <?= $s['password'] ? '<span class="pwc">' . h($s['password']) . '</span>' : '<span class="pill">none yet</span>' ?></span>
          <span>Added <?= h(date('j M Y', strtotime($s['created_at']))) ?></span>
        </div>
        <div class="st-meta">
          <span>Last practice <b><?= h($when($lastAt)) ?></b></span>
          <span>Sign-in: <?= $locked ? '<b class="down">locked until ' . h(date('g:i a', strtotime($s['pw_locked_until']))) . '</b>' : ((int)$s['pw_fails'] > 0 ? (int)$s['pw_fails'] . ' wrong password' . ((int)$s['pw_fails'] === 1 ? '' : 's') . ' in a row' : 'OK') ?></span>
          <span>Phones signed in <b><?= count($phones) ?></b><?php if ($phones): ?> (last used <?= h($when($phones[0]['last_used'] ?: $phones[0]['created_at'])) ?>)<?php endif; ?></span>
        </div>
      </div>
    </div>
  </div>

  <!-- 2. summary -->
  <div class="card">
    <div class="section-t">Summary</div>
    <div class="tiles">
      <div class="tile"><div class="v"><?= number_format($rkAll['points']) ?></div><div class="l"><?= pc_v2_on() ? 'points since ' . h(date('j M', strtotime(pc_v2_start()))) : 'points all time' ?><?= $rkAll['rank'] ? ' · #' . $rkAll['rank'] . ' of ' . $rkAll['of'] . ' in class' : '' ?></div></div>
      <div class="tile"><div class="v"><?= number_format($rkWeek['points']) ?></div><div class="l">points this week<?= $rkWeek['rank'] ? ' · #' . $rkWeek['rank'] . ' of ' . $rkWeek['of'] : ' · not on the board yet' ?></div></div>
      <div class="tile"><div class="v"><?= number_format($nAll) ?></div><div class="l">readings · <?= $nWeek ?> this week · <?= $nToday ?> today</div></div>
      <div class="tile"><div class="v"><?= count($days) ?></div><div class="l">days practised · streak <?= (int)$prog['streak'] ?> (best <?= (int)$prog['best_streak'] ?>)</div></div>
      <div class="tile"><div class="v"><?= $f1($prog['week_avg']) ?><?php if ($prog['week_avg'] !== null && $prog['prev_week_avg'] !== null): $dlt = $prog['week_avg'] - $prog['prev_week_avg']; ?> <small class="<?= $dlt >= 0 ? 'up' : 'down' ?>"><?= $dlt >= 0 ? '▲' : '▼' ?> <?= number_format(abs($dlt), 1) ?></small><?php endif; ?></div><div class="l">average score, last 7 days<?= $prog['prev_week_avg'] !== null ? ' (7 days before: ' . $f1($prog['prev_week_avg']) . ')' : '' ?></div></div>
      <div class="tile"><div class="v"><?= count($c['mastered']) ?></div><div class="l">sentences mastered · <?= count($bySent) ?> tried</div></div>
      <div class="tile"><div class="v"><?= count($c['pbT']) ?></div><div class="l">personal bests</div></div>
      <div class="tile"><div class="v"><?= (int)$ai['t'] ?> / <?= (int)$ai['m'] ?></div><div class="l">AI checks today / this month · $<?= number_format((float)$ai['cost'], 4) ?></div></div>
    </div>
  </div>

  <!-- 3. last 30 days -->
  <div class="card">
    <div class="section-t">Last 30 days</div>
    <div class="ch">
      <?php foreach ($chart as $d => $v): $a = $v['cnt'] ? $v['sum'] / $v['cnt'] : null; ?>
        <div class="col<?= $d === $today ? ' today' : '' ?>" title="<?= h(date('D j M', strtotime($d)) . ': ' . $v['n'] . ' reading' . ($v['n'] === 1 ? '' : 's') . ($a !== null ? ', average ' . number_format($a, 1) : '')) ?>">
          <i style="height:<?= $v['n'] ? max(3, round($v['n'] / $maxN * 100)) : 0 ?>%"></i>
          <?php if ($a !== null): ?><b style="bottom:<?= round(min(10, $a) * 10) ?>%"></b><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="xlab"><span><?= h(date('j M', strtotime(array_key_first($chart)))) ?></span><span>most: <?= $maxN ?> a day</span><span>today</span></div>
    <div class="legend"><span>readings per day</span><span class="dot">average score (0 to 10, bottom to top)</span></div>
  </div>

  <!-- 4. skills -->
  <div class="card">
    <div class="section-t">Skills · last 7 days vs all time</div>
    <table class="list cards"><thead><tr><th>Skill</th><th class="num">Last 7 days</th><th class="num">All time</th><th></th></tr></thead><tbody>
      <?php foreach ($skills as [$k, $lab, $unit]): $a7 = $avg($k, $since7); $aa = $avg($k, null); if ($aa === null) continue; $isTen = $unit === '/10'; ?>
        <tr><td><b><?= h($lab) ?></b></td>
            <td class="num" data-l="Last 7 days"><?= $a7 === null ? '–' : ($isTen ? number_format($a7, 1) : number_format($a7, $k === 'pace_wpm' ? 0 : 1)) . h($unit) ?><?php if ($a7 !== null && $isTen): $dl = $a7 - $aa; if (abs($dl) >= 0.1): ?> <small class="<?= $dl >= 0 ? 'up' : 'down' ?>"><?= $dl >= 0 ? '▲' : '▼' ?></small><?php endif; endif; ?></td>
            <td class="num" data-l="All time"><?= ($isTen ? number_format($aa, 1) : number_format($aa, $k === 'pace_wpm' ? 0 : 1)) . h($unit) ?></td>
            <td class="hideS"><?php if ($isTen): ?><div class="bar10"><i style="width:<?= round(min(10, $a7 ?? $aa) * 10) ?>%"></i></div><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php if (!$rows): ?><p class="hint">No readings yet.</p><?php else: ?><p class="hint" style="margin-top:8px">Pronunciation and completeness come only from AI-checked readings. Pace, pauses and flow are measured on the phone for every reading.</p><?php endif; ?>
  </div>

  <!-- 5. sentences -->
  <div class="card">
    <div class="section-t">Sentences · weakest first<?= $notTried ? ' · ' . $notTried . ' not tried yet' : '' ?></div>
    <?php if (!$bySent): ?><p class="hint">No sentences tried yet.</p><?php else: ?>
    <table class="list cards"><thead><tr><th>Sentence</th><th class="num">Tries</th><th class="num">Best</th><th class="num">Last</th><th>Status</th><th>Last tried</th></tr></thead><tbody>
      <?php foreach ($bySent as $p => $v): ?>
        <tr><td><?= h($sentText($p)) ?><?= isset($sentences[$p]) && (int)$sentences[$p]['active'] !== 1 ? ' <span class="pill">retired</span>' : '' ?></td>
            <td class="num" data-l="Tries"><?= (int)$v['n'] ?></td>
            <td class="num" data-l="Best"><b><?= $f1($v['best']) ?></b></td>
            <td class="num" data-l="Last"><?= $f1($v['last']) ?></td>
            <td data-l=""><?= isset($c['mastered'][$p]) ? '<span class="pill on">mastered</span> ' : '' ?><?= isset($pronMastered[$p]) ? '<span class="pill brand">pronunciation mastered</span>' : '' ?><?= isset($passedOnce[$p]) && !isset($c['mastered'][$p]) ? '<span class="pill brand">passed once</span>' : '' ?></td>
            <td class="hideS"><?= h(date('j M', strtotime($v['last_at']))) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php if ($v2): ?><p class="hint" style="margin-top:8px">New rules from <?= h(date('j M Y', strtotime(pc_v2_start()))) ?>: a sentence is <b>passed</b> when the AI check (Azure) scores <?= PC_V2_PASS_SCORE ?>+, and <b>mastered</b> when it is passed again on a different day. Tries, best and last cover all readings; passed and mastered count only since the restart.</p><?php else: ?>
    <p class="hint" style="margin-top:8px">Mastered: <?= PC_MASTERY_SCORE ?>+ on <?= PC_MASTERY_DAYS ?> different days. Pronunciation mastered: <?= PC_PRON_MASTER_SCORE ?>+ on AI pronunciation <?= PC_PRON_MASTER_TIMES ?> times (the app then stops sending that sentence to AI).</p><?php endif; ?>
    <?php endif; ?>
  </div>

  <!-- 6. words -->
  <div class="card">
    <div class="section-t">Words to practise</div>
    <?php if (!$words): ?><p class="hint">No words flagged yet. Words are flagged only on AI-checked readings.</p><?php else: ?>
      <div class="wordchips"><?php foreach ($words as $wd => $v): ?><span><?= h($wd) ?><small><?= $v['mis'] ? $v['mis'] . '× mispronounced' : '' ?><?= $v['mis'] && $v['skip'] ? ', ' : '' ?><?= $v['skip'] ? $v['skip'] . '× skipped' : '' ?></small></span><?php endforeach; ?></div>
    <?php endif; ?>
  </div>

  <!-- 7. gifts and wins -->
  <div class="card" id="wins">
    <div class="section-t">Gifts · <?= count($cards) ?> card<?= count($cards) === 1 ? '' : 's' ?> unlocked</div>
    <?php if ($cards): ?>
    <table class="list cards"><tbody>
      <?php foreach ($cards as $cd): $g = pc_card_view($pdo, $cd['reward_key'], (int)$cd['card_no']); ?>
        <tr><td><div class="gift"><?= $g['image'] ? '<img src="' . h($g['image']) . '" alt="">' : '<span class="ic">' . h($g['icon']) . '</span>' ?><div><b>Card <?= (int)$cd['card_no'] ?>: <?= h($g['name']) ?></b><div class="sub"><?= h($g['desc']) ?></div></div></div></td>
            <td data-l="Unlocked"><?= h(date('j M Y', strtotime($cd['unlocked_at']))) ?></td>
            <td data-l=""><?= $cd['scratched_at'] ? '<span class="pill on">scratched ' . h(date('j M', strtotime($cd['scratched_at']))) . '</span>' : '<span class="pill brand">not scratched yet</span>' ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <?php if ($v2): ?><p class="hint" style="margin-top:8px">Scratch cards were retired when the new points rules started. Cards already won are kept above.</p><?php else: ?>
    <p class="hint" style="margin-top:8px"><?= $nextNeed > 0 ? number_format($nextNeed) . ' more points to card ' . $nextNo . ' (at ' . number_format(pc_threshold($nextNo)) . ').' : 'Card ' . $nextNo . ' is earned and unlocks the next time the student opens the app.' ?></p><?php endif; ?>

    <div class="section-t" style="margin-top:16px">Weekly winner</div>
    <?php if (!$wins): ?><p class="hint">Not in a weekly top 3 yet.</p><?php else: ?>
    <table class="list cards"><tbody>
      <?php foreach ($wins as $w): ?>
        <tr><td><span class="med"><?= ['', '🥇', '🥈', '🥉'][(int)$w['rank_no']] ?></span> <b>#<?= (int)$w['rank_no'] ?></b> · week <?= h(date('j M', strtotime($w['week_start']))) ?> – <?= h(date('j M Y', strtotime($w['week_start'] . ' +6 days'))) ?> · <?= (int)$w['points'] ?> pts</td>
            <td class="act"><form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="reward"><input type="hidden" name="win_id" value="<?= (int)$w['id'] ?>">
              <?php if ($w['rewarded_at']): ?><span class="rw-ok">✓ Rewarded <?= h(date('j M', strtotime($w['rewarded_at']))) ?><?= $w['rewarded_by'] ? ' · ' . h($w['rewarded_by']) : '' ?></span> <button class="btn sm" type="submit" name="on" value="">Undo</button>
              <?php else: ?><button class="btn sm primary" type="submit" name="on" value="1">Mark rewarded</button><?php endif; ?></form></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  </div>

  <!-- 8. recent readings -->
  <div class="card" id="readings">
    <div class="section-t"><?= $day !== '' ? 'Readings on ' . h(date('D j M Y', strtotime($day))) . ' · ' . count($recent) : 'Last ' . min(STU_RECENT, $nAll) . ' readings' ?> · <?= number_format($nAll) ?> in total</div>
    <?php if (!$rows): ?><p class="hint">No readings yet.</p><?php else: ?>
    <form method="get" action="admin_student.php#readings" class="acts" style="align-items:center;margin-bottom:12px">
      <input type="hidden" name="id" value="<?= $id ?>">
      <?php if ($day !== ''): ?><a class="btn sm" href="<?= h($dayUrl($dayPrev)) ?>">← Previous day</a><?php endif; ?>
      <input type="date" name="day" value="<?= h($day) ?>" max="<?= h($today) ?>" aria-label="Date" style="width:auto">
      <button class="btn sm" type="submit">Show day</button>
      <?php if ($day !== ''): ?><?php if ($dayNext <= $today): ?><a class="btn sm" href="<?= h($dayUrl($dayNext)) ?>">Next day →</a><?php endif; ?><a class="btn sm" href="<?= h($dayUrl('')) ?>">Latest</a><?php endif; ?>
    </form>
    <?php if (!$recent): ?><p class="hint">No readings on this day.</p><?php else: ?>
    <table class="list cards"><thead><tr><th>When</th><th>Sentence</th><th class="num">Score</th><th>Checked by</th><th class="num">Conf.</th><th class="num">Flow</th><th class="num">Pron.</th><th class="num">Compl.</th><th>Flagged words</th></tr></thead><tbody>
      <?php foreach ($recent as $r): $mis = $r['mispronounced'] ? (json_decode($r['mispronounced'], true) ?: []) : []; $sk = $r['skipped'] ? (json_decode($r['skipped'], true) ?: []) : []; ?>
        <tr><td class="num"><b><?= h(date('j M, g:i a', strtotime($r['created_at']))) ?></b></td>
            <td data-l=""><?= h(mb_strimwidth($sentText((int)$r['phrase_idx']), 0, 48, '…')) ?></td>
            <td class="num" data-l="Score"><b><?= $f1($r['overall']) ?></b></td>
            <td data-l="By"><?= h($engineName($r['engine'])) ?></td>
            <td class="num" data-l="Conf."><?= $f1($r['fluency']) ?></td>
            <td class="num" data-l="Flow"><?= $f1($r['flow']) ?></td>
            <td class="num" data-l="Pron."><?= $f1($r['pronunciation']) ?></td>
            <td class="num" data-l="Compl."><?= $f1($r['completeness']) ?></td>
            <td data-l="Words"><?= h(implode(', ', array_merge($mis, array_map(function ($x) { return $x . ' (skipped)'; }, $sk)))) ?: '–' ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <p style="margin-top:12px" class="acts">
      <a class="btn sm" href="<?= h($self) ?>&amp;download=csv">Download readings (CSV)</a>
    </p>
    <?php endif; ?>
  </div>

  <!-- 9. actions -->
  <div class="card">
    <div class="section-t">Actions</div>
    <div class="acts">
      <form method="post" class="inline" onsubmit="return confirm('Make a new password for <?= h(addslashes($label)) ?>? Their phones will be signed out.')"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="newpw"><button class="btn" type="submit">New password</button></form>
      <?php if ($locked || (int)$s['pw_fails'] > 0): ?><form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="unlock"><button class="btn" type="submit">Unlock sign-in</button></form><?php endif; ?>
      <?php if ($phones): ?><form method="post" class="inline" onsubmit="return confirm('Sign <?= h(addslashes($label)) ?> out on every phone?')"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="signout"><button class="btn" type="submit">Sign out all phones</button></form><?php endif; ?>
      <a class="btn" href="admin_studentadmin.php?print=1&amp;class=<?= h(urlencode($s['class_code'])) ?>&amp;id=<?= $id ?>" target="_blank" rel="noopener">Print password slip</a>
    </div>
    <form method="post" class="row" style="margin-top:14px">
      <?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="edit">
      <div class="f"><label class="fl" for="e_name">Name</label><input type="text" id="e_name" name="name" maxlength="80" value="<?= h($s['name']) ?>"></div>
      <div class="f s"><label class="fl" for="e_roll">Roll number</label><input type="text" id="e_roll" name="roll" maxlength="40" value="<?= h($s['roll_no']) ?>" required></div>
      <div class="f s"><label class="fl" for="e_class">Class</label><select id="e_class" name="class"><?php foreach ($classOptions as $co): ?><option value="<?= h($co) ?>"<?= $co === $s['class_code'] ? ' selected' : '' ?>><?= h($co) ?></option><?php endforeach; ?></select></div>
      <div><button class="btn primary" type="submit">Save</button></div>
    </form>
    <?php if (pc_is_admin($me)): ?>
    <div class="acts" style="margin-top:14px;padding-top:14px;border-top:1px solid var(--line-soft)">
      <form method="post" class="inline" onsubmit="return confirm(<?= h(json_encode('Reset ' . $label . '? Their practice, points and gifts are cleared. This cannot be undone.')) ?>)"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="reset"><button class="btn" type="submit">Reset progress</button></form>
      <form method="post" class="inline" onsubmit="return confirm(<?= h(json_encode('Delete ' . $label . ' and all their practice? This cannot be undone.')) ?>)"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="delete"><button class="btn danger" type="submit">Delete student</button></form>
    </div>
    <p class="hint" style="margin-top:8px">Reset progress and Delete are shown only to the admin.</p>
    <?php endif; ?>
  </div>

  <!-- 10. notes -->
  <div class="card" id="notes">
    <div class="section-t">Staff notes · private, never shown to students</div>
    <form method="post">
      <?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="note">
      <label class="fl" for="note">Add a note</label>
      <textarea id="note" name="note" maxlength="2000" placeholder="For example: needs help with 'th' sounds; spoke to parents on 12 Dec"></textarea>
      <p style="margin:8px 0 0"><button class="btn primary" type="submit">Save note</button></p>
    </form>
    <div class="stack" style="margin-top:14px; gap:8px">
      <?php foreach ($notes as $n): ?>
        <div class="note"><div class="by"><span><b><?= h($n['staff_name'] ?: 'Staff') ?></b> · <?= h($when($n['created_at'])) ?></span>
          <?php if (pc_is_admin($me) || (int)$n['staff_id'] === (int)$me['id']): ?><form method="post" class="inline" onsubmit="return confirm('Delete this note?')"><?= pc_csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="do" value="delnote"><input type="hidden" name="note_id" value="<?= (int)$n['id'] ?>"><button class="btn sm" type="submit">Delete</button></form><?php endif; ?></div><?= h($n['note']) ?></div>
      <?php endforeach; ?>
      <?php if (!$notes): ?><p class="hint">No notes yet.</p><?php endif; ?>
    </div>
  </div>
</div>
<?php pc_page_end();
