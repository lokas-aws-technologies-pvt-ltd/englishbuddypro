<?php
/**
 * English Buddy - read-only data access (for reports and assistants).
 * ---------------------------------------------------------------------------
 * GET only, JSON out, nothing is ever written. The database connection is put
 * in read-only mode, so even a mistake in this file cannot change data, and
 * none of the app's one-time set-up or "save the weekly winners" steps run here.
 *
 * Key: made on the backend's Developer tab (admin only). Only its SHA-256 is
 * stored (app_settings 'data_api_key'); without a key, this file answers 403.
 * Send it as  ?key=...  or header  X-Api-Key: ...  or  Authorization: Bearer ...
 *
 *   data_api.php                       what is available (this list, as JSON)
 *   ?r=classes                         classes with student and reading counts
 *   ?r=leaderboard&class=MJC&period=week|all|lastweek   (or &week=2026-12-07)
 *                                      same points as the backend Leaderboard tab;
 *                                      leave out class for every class
 *   ?r=winners[&class=MJC][&weeks=8]   saved weekly winners (+ rewarded tick); if last
 *                                      week is not saved yet, its top 3 is worked out
 *   ?r=students[&class=MJC]            roster with readings, last practice, points,
 *                                      ranks and the Students tile colour
 *   ?r=student&id=3                    one student: summary and every reading
 *   ?r=readings[&class=][&student_id=][&from=YYYY-MM-DD][&to=YYYY-MM-DD]
 *   ?r=ai_calls[&from=][&to=][&failed=1]
 *   ?r=table&name=attempts             any app table, row by row (see "tables")
 *   Lists take &limit= (default 1000, max 10000) and &offset=.
 *
 * Never returned: staff password hashes, sign-in tokens (student_sessions,
 * staff_remember), the engine-test key and this key's fingerprint. Student
 * passwords and private staff notes only if the admin switches them on
 * (Developer tab).
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/db.php';
require __DIR__ . '/points_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

function api_out($data, $code = 200) {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR);
  exit;
}
function api_fail($code, $msg) { api_out(['ok' => false, 'error' => $msg], $code); }

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); api_fail(405, 'Read-only: use GET.'); }

/* ---------------- read-only connection (no set-up steps, no writes) ---------------- */
function api_pdo() {
  $DB_HOST = 'localhost'; $DB_NAME = ''; $DB_USER = ''; $DB_PASS = '';
  if (is_file(__DIR__ . '/config.php')) require __DIR__ . '/config.php';
  if ($DB_NAME === '' || $DB_USER === '') throw new Exception('Database is not configured.');
  $pdo = new PDO("mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4", $DB_USER, $DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  $pdo->exec("SET SESSION TRANSACTION READ ONLY");   // the database itself refuses any write on this connection
  $pdo->exec("SET time_zone = '" . PC_TZ_OFFSET . "'");
  return $pdo;
}
try { $pdo = api_pdo(); } catch (Throwable $e) { api_fail(503, 'Database not available.'); }

/* ---------------- key ---------------- */
function api_key_given() {
  if (isset($_GET['key'])) return (string)$_GET['key'];
  if (!empty($_SERVER['HTTP_X_API_KEY'])) return (string)$_SERVER['HTTP_X_API_KEY'];
  $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
  if (stripos($auth, 'Bearer ') === 0) return trim(substr($auth, 7));
  return '';
}
try { $stored = (string)pc_setting($pdo, 'data_api_key', ''); } catch (Throwable $e) { $stored = ''; }
if ($stored === '') api_fail(403, 'Data access is switched off. An admin can create a key on the Developer tab.');
$given = api_key_given();
if ($given === '' || !hash_equals($stored, hash('sha256', $given))) api_fail(401, 'Missing or wrong key.');

$withPasswords = pc_setting($pdo, 'data_api_passwords', '0') === '1';
$withNotes     = pc_setting($pdo, 'data_api_notes', '0') === '1';

/* ---------------- what may be read ---------------- */
$TABLES = [   // table => columns never returned
  'students'        => $withPasswords ? [] : ['password'],
  'attempts'        => [],
  'rewards'         => [],
  'gifts'           => [],
  'sentences'       => [],
  'weekly_winners'  => [],
  'weekly_saved'    => [],
  'ai_calls'        => [],
  'app_settings'    => [],   // secret rows are filtered below
  'staff'           => ['pass_hash'],
  'staff_classes'   => [],
];
if ($withNotes) $TABLES['student_notes'] = [];
const API_SECRET_SETTINGS = ['ai_test_key', 'data_api_key'];

/* ---------------- helpers ---------------- */
function api_int($k, $def, $min, $max) { $v = isset($_GET[$k]) ? (int)$_GET[$k] : $def; return max($min, min($max, $v)); }
function api_date($k) {
  $d = (string)($_GET[$k] ?? '');
  if ($d === '') return null;
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) api_fail(400, "$k must be a date like 2026-12-07.");
  return $d;
}
function api_classes($pdo) {
  return $pdo->query("SELECT class_code FROM students WHERE class_code <> '' GROUP BY class_code ORDER BY class_code")->fetchAll(PDO::FETCH_COLUMN);
}
function api_class_param($pdo, $required = false) {
  $c = substr(trim((string)($_GET['class'] ?? '')), 0, 40);
  if ($c === '') { if ($required) api_fail(400, 'Add &class= (see ?r=classes).'); return ''; }
  if (!in_array($c, api_classes($pdo), true)) api_fail(404, 'No such class: ' . $c);
  return $c;
}
function api_strip($row, $hide) { foreach ($hide as $c) unset($row[$c]); return $row; }

/* Points for one week of a class, worked out like the saved weekly winners (read-only). */
function api_week_points($pdo, $class, $weekStart) {
  pc_points_init($pdo);
  $end = date('Y-m-d', strtotime($weekStart . ' +7 days'));
  $st = $pdo->prepare("SELECT id, roll_no, name FROM students WHERE class_code=?");
  $st->execute([$class]);
  $students = $st->fetchAll();
  $st = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.engine, a.created_at
                       FROM attempts a JOIN students s ON s.id = a.student_id
                       WHERE s.class_code=? AND a.created_at < ? ORDER BY a.student_id, a.created_at, a.id");
  $st->execute([$class, $end]);
  $by = [];
  foreach ($st->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  $mode = pc_week_mode($weekStart);   // each week is scored by the rules it was played under
  $before = function ($rows, $day) use ($mode) {
    return pc_compute(array_values(array_filter($rows, function ($r) use ($day) { return $r['created_at'] < $day; })), $mode)['total'];
  };
  $list = [];
  foreach ($students as $s) {
    $rows = $by[(int)$s['id']] ?? [];
    $pts = $rows ? max(0, $before($rows, $end) - $before($rows, $weekStart)) : 0;
    $list[] = ['id' => (int)$s['id'], 'roll_no' => $s['roll_no'], 'name' => (string)$s['name'], 'wk' => $pts];
  }
  return $list;
}
function api_board_rows($ranked) {
  return array_map(function ($r) {
    return ['rank' => $r['rank'], 'student_id' => $r['id'], 'roll_no' => $r['roll_no'], 'name' => $r['name'], 'points' => $r['points']];
  }, $ranked);
}

$r = (string)($_GET['r'] ?? 'help');
$weekStart = pc_week_start($pdo);
$lastWeek = date('Y-m-d', strtotime($weekStart . ' -7 days'));
$base = ['ok' => true, 'resource' => $r, 'generated_at' => date('c'), 'timezone' => PC_TZ_NAME];

try {
  switch ($r) {

  case 'help':
    api_out($base + [
      'about' => 'English Buddy read-only data. GET only; nothing is ever changed.',
      'this_week_starts' => $weekStart,
      'resources' => [
        'classes'     => '?r=classes',
        'leaderboard' => '?r=leaderboard&class=MJC&period=week|all|lastweek (or &week=YYYY-MM-DD, a Monday). Leave out class for every class.',
        'winners'     => '?r=winners[&class=MJC][&weeks=8]',
        'students'    => '?r=students[&class=MJC]',
        'student'     => '?r=student&id=3',
        'readings'    => '?r=readings[&class=][&student_id=][&from=][&to=][&limit=][&offset=]',
        'ai_calls'    => '?r=ai_calls[&from=][&to=][&failed=1][&limit=][&offset=]',
        'table'       => '?r=table&name=<table>[&limit=][&offset=]',
      ],
      'tables' => array_keys($TABLES),
      'left_out' => array_merge(
        ['staff.pass_hash', 'student_sessions (sign-in tokens)', 'staff_remember (sign-in tokens)', 'app_settings: ai_test_key, data_api_key'],
        $withPasswords ? [] : ['students.password (switch on in Developer tab)'],
        $withNotes ? [] : ['student_notes (switch on in Developer tab)']),
    ]);

  case 'classes':
    $rows = $pdo->query("SELECT s.class_code, COUNT(DISTINCT s.id) students, COUNT(a.id) readings, MAX(a.created_at) last_reading
                         FROM students s LEFT JOIN attempts a ON a.student_id = s.id
                         WHERE s.class_code <> '' GROUP BY s.class_code ORDER BY s.class_code")->fetchAll();
    api_out($base + ['classes' => $rows]);

  case 'leaderboard':
    $period = (string)($_GET['period'] ?? 'week');
    $week = api_date('week');
    if ($week === null && $period === 'lastweek') $week = $lastWeek;
    if ($week !== null) {
      if (date('N', strtotime($week)) !== '1') api_fail(400, 'week must be a Monday.');
      $period = 'week_of';
    } elseif (!in_array($period, ['week', 'all'], true)) api_fail(400, 'period is week, all or lastweek.');
    $one = api_class_param($pdo);
    $boards = [];
    foreach ($one !== '' ? [$one] : api_classes($pdo) as $c) {
      if ($period === 'week_of') {
        $ranked = pc_rank(api_week_points($pdo, $c, $week), 'wk');
        $label = 'Week of ' . $week . ' to ' . date('Y-m-d', strtotime($week . ' +6 days'));
      } else {
        [$pts] = pc_class_points($pdo, $c);
        $ranked = pc_rank(array_values($pts), $period);
        $label = $period === 'week' ? 'This week (since Monday ' . $weekStart . ')' : 'All time';
      }
      $boards[] = ['class' => $c, 'period' => $label, 'week_start' => $period === 'all' ? null : ($week ?? $weekStart), 'rows' => api_board_rows($ranked)];
    }
    api_out($base + ['note' => 'Same points as the backend Leaderboard tab and the students\' gift bar. Ties share a rank.', 'boards' => $boards]);

  case 'winners':
    $one = api_class_param($pdo);
    $weeks = api_int('weeks', 0, 0, 520);
    $out = [];
    foreach ($one !== '' ? [$one] : api_classes($pdo) as $c) {
      $saved = pc_weekly_winners($pdo, $c, $weeks);
      $list = [];
      foreach ($saved as $wk => $rows) {
        $list[] = ['week_start' => $wk, 'week_end' => date('Y-m-d', strtotime($wk . ' +6 days')), 'saved' => true,
                   'winners' => array_map(function ($w) {
                     return ['rank' => (int)$w['rank_no'], 'student_id' => $w['student_id'] !== null ? (int)$w['student_id'] : null, 'roll_no' => $w['roll_no'],
                             'name' => $w['name'], 'points' => (int)$w['points'], 'rewarded_at' => $w['rewarded_at'], 'rewarded_by' => $w['rewarded_by']];
                   }, $rows)];
      }
      // last week not saved yet (it is saved by the first app or Leaderboard visit after Monday): work it out
      if (!isset($saved[$lastWeek])) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM attempts a JOIN students s ON s.id = a.student_id WHERE s.class_code=? AND a.created_at < ?");
        $st->execute([$c, $weekStart]);
        if ((int)$st->fetchColumn() > 0) {
          $top = array_values(array_filter(pc_rank(array_values(array_filter(api_week_points($pdo, $c, $lastWeek), function ($x) { return $x['wk'] > 0; })), 'wk'), function ($x) { return $x['rank'] <= 3; }));
          array_unshift($list, ['week_start' => $lastWeek, 'week_end' => date('Y-m-d', strtotime($lastWeek . ' +6 days')), 'saved' => false,
                                'note' => 'Not saved yet; worked out now with the same rules. Saved when someone next opens the app or the Leaderboard tab.',
                                'winners' => array_map(function ($w) { return ['rank' => $w['rank'], 'student_id' => $w['id'], 'roll_no' => $w['roll_no'], 'name' => $w['name'], 'points' => $w['points'], 'rewarded_at' => null, 'rewarded_by' => null]; }, $top)]);
        }
      }
      $out[] = ['class' => $c, 'weeks' => $list];
    }
    api_out($base + ['note' => 'Each week\'s top 3 (ties share a place, so a week can have more than 3). Students with 0 points that week are never winners.', 'classes' => $out]);

  case 'students':
    $one = api_class_param($pdo);
    $cols = 's.id, s.class_code, s.roll_no, s.name, s.created_at, s.pw_fails, s.pw_locked_until' . ($withPasswords ? ', s.password' : '');
    $sql = "SELECT $cols, COUNT(a.id) total, MAX(a.created_at) last_reading,
                   COUNT(DISTINCT CASE WHEN a.created_at >= CURDATE() - INTERVAL 6 DAY THEN DATE(a.created_at) END) days7,
                   AVG(CASE WHEN a.created_at >= CURDATE() - INTERVAL 6 DAY THEN a.overall END) avg7
            FROM students s LEFT JOIN attempts a ON a.student_id = s.id" . ($one !== '' ? " WHERE s.class_code = ?" : '') . "
            GROUP BY s.id ORDER BY s.class_code, CAST(s.roll_no AS UNSIGNED), s.roll_no";
    $st = $pdo->prepare($sql); $st->execute($one !== '' ? [$one] : []);
    $rows = $st->fetchAll();
    $ranks = [];
    foreach (array_unique(array_column($rows, 'class_code')) as $c) {
      [$pts] = pc_class_points($pdo, $c);
      foreach (pc_rank(array_values($pts), 'all') as $x) $ranks[$x['id']]['all'] = [$x['points'], $x['rank']];
      foreach (pc_rank(array_values($pts), 'week') as $x) $ranks[$x['id']]['week'] = [$x['points'], $x['rank']];
    }
    foreach ($rows as &$s) {
      [$col, $line] = pc_tile_status($s);
      $id = (int)$s['id'];
      $s = ['id' => $id, 'class_code' => $s['class_code'], 'roll_no' => $s['roll_no'], 'name' => $s['name'], 'added_at' => $s['created_at']]
         + ($withPasswords ? ['password' => $s['password']] : [])
         + ['readings' => (int)$s['total'], 'last_reading' => $s['last_reading'],
            'days_practised_last_7' => (int)$s['days7'], 'average_last_7' => $s['avg7'] !== null ? round((float)$s['avg7'], 2) : null,
            'tile_colour' => $col, 'tile_line' => $line,
            'points_all_time' => $ranks[$id]['all'][0] ?? 0, 'rank_all_time' => $ranks[$id]['all'][1] ?? null,
            'points_this_week' => $ranks[$id]['week'][0] ?? 0, 'rank_this_week' => $ranks[$id]['week'][1] ?? null,
            'sign_in_locked_until' => $s['pw_locked_until']];
    }
    unset($s);
    api_out($base + ['tile_rule' => 'Last 7 days: grey never practised; red no reading in 7 days or average below ' . PC_TILE_RED_AVG . '; green ' . PC_TILE_GREEN_DAYS . '+ days and average ' . PC_TILE_GREEN_AVG . '+; amber in between.',
                     'count' => count($rows), 'students' => $rows]);

  case 'student':
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM students WHERE id=?"); $st->execute([$id]);
    $s = $st->fetch();
    if (!$s) api_fail(404, 'No such student.');
    $s = api_strip($s, $TABLES['students']);
    $st = $pdo->prepare("SELECT * FROM attempts WHERE student_id=? ORDER BY created_at, id"); $st->execute([$id]);
    $rows = $st->fetchAll();
    pc_points_init($pdo);
    $c = pc_compute($rows);
    $st = $pdo->prepare("SELECT card_no, reward_key, unlocked_at FROM rewards WHERE student_id=? ORDER BY card_no"); $st->execute([$id]);
    $cards = $st->fetchAll();
    $st = $pdo->prepare("SELECT week_start, rank_no, points, rewarded_at, rewarded_by FROM weekly_winners WHERE student_id=? ORDER BY week_start DESC"); $st->execute([$id]);
    $wins = $st->fetchAll();
    $notes = null;
    if ($withNotes) { $st = $pdo->prepare("SELECT staff_name, note, created_at FROM student_notes WHERE student_id=? ORDER BY created_at DESC"); $st->execute([$id]); $notes = $st->fetchAll(); }
    $st = $pdo->prepare("SELECT week_start, kind, handed_at, voided_at FROM stars WHERE student_id=? ORDER BY week_start, kind"); $st->execute([$id]);
    $starRows = $st->fetchAll();
    $nStars = count(array_filter($starRows, function ($r) { return $r['voided_at'] === null; }));
    api_out($base + ['student' => $s, 'stars_total' => $nStars, 'band' => pc_band($nStars), 'stars' => $starRows, 'points_rules' => pc_v2_on() ? 'new (from ' . substr(pc_v2_start(), 0, 10) . ')' : 'old',
                     'points_total' => $c['total'], 'sentences_mastered' => $c['mastered'] ?? null, 'sentences_passed' => $c['passed'] ?? null,
                     'gift_cards' => $cards, 'weekly_wins' => $wins] + ($withNotes ? ['notes' => $notes] : []) + ['readings' => $rows]);

  case 'readings':
    $limit = api_int('limit', 1000, 1, 10000); $offset = api_int('offset', 0, 0, PHP_INT_MAX);
    $w = ['1=1']; $p = [];
    if (($c = api_class_param($pdo)) !== '') { $w[] = 's.class_code = ?'; $p[] = $c; }
    if (!empty($_GET['student_id'])) { $w[] = 'a.student_id = ?'; $p[] = (int)$_GET['student_id']; }
    if ($f = api_date('from')) { $w[] = 'a.created_at >= ?'; $p[] = $f; }
    if ($t = api_date('to'))   { $w[] = 'a.created_at < ?';  $p[] = date('Y-m-d', strtotime($t . ' +1 day')); }
    $where = implode(' AND ', $w);
    $st = $pdo->prepare("SELECT COUNT(*) FROM attempts a JOIN students s ON s.id = a.student_id WHERE $where"); $st->execute($p);
    $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT a.*, s.class_code, s.roll_no, s.name FROM attempts a JOIN students s ON s.id = a.student_id
                         WHERE $where ORDER BY a.created_at, a.id LIMIT $limit OFFSET $offset");
    $st->execute($p);
    api_out($base + ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'readings' => $st->fetchAll()]);

  case 'ai_calls':
    $limit = api_int('limit', 1000, 1, 10000); $offset = api_int('offset', 0, 0, PHP_INT_MAX);
    $w = ['1=1']; $p = [];
    if ($f = api_date('from')) { $w[] = 'created_at >= ?'; $p[] = $f; }
    if ($t = api_date('to'))   { $w[] = 'created_at < ?';  $p[] = date('Y-m-d', strtotime($t . ' +1 day')); }
    if (!empty($_GET['failed'])) $w[] = 'ok = 0';
    $where = implode(' AND ', $w);
    $st = $pdo->prepare("SELECT COUNT(*) FROM ai_calls WHERE $where"); $st->execute($p);
    $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT * FROM ai_calls WHERE $where ORDER BY created_at, id LIMIT $limit OFFSET $offset"); $st->execute($p);
    api_out($base + ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'calls' => $st->fetchAll()]);

  case 'table':
    $name = (string)($_GET['name'] ?? '');
    if (!array_key_exists($name, $TABLES)) api_fail(404, 'Table not available. Available: ' . implode(', ', array_keys($TABLES)));
    $limit = api_int('limit', 1000, 1, 10000); $offset = api_int('offset', 0, 0, PHP_INT_MAX);
    $where = $name === 'app_settings' ? " WHERE k NOT IN ('" . implode("','", API_SECRET_SETTINGS) . "')" : '';
    $total = (int)$pdo->query("SELECT COUNT(*) FROM `$name`$where")->fetchColumn();
    $order = $name === 'app_settings' ? 'k' : ($name === 'staff_classes' ? 'staff_id, class_code' : ($name === 'weekly_saved' ? 'class_code, week_start' : 'id'));
    $rows = $pdo->query("SELECT * FROM `$name`$where ORDER BY $order LIMIT $limit OFFSET $offset")->fetchAll();
    $hide = $TABLES[$name];
    if ($hide) $rows = array_map(function ($x) use ($hide) { return api_strip($x, $hide); }, $rows);
    api_out($base + ['table' => $name, 'total' => $total, 'limit' => $limit, 'offset' => $offset, 'left_out_columns' => $hide, 'rows' => $rows]);

  default:
    api_fail(404, 'Unknown resource. Try ?r=help');
  }
} catch (Throwable $e) {
  api_fail(500, 'Could not read the data.');
}
