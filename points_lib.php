<?php
/**
 * English Buddy - the points rules, shared by rewards.php (gift bar) and the
 * class leaderboards, so both always show exactly the same numbers.
 * Points are worked out on the server from the attempts log, never on the phone.
 * The rules themselves are described at the top of rewards.php.
 */

/* Fixed rules. Gift steps, the daily practice cap, personal-best points and the
   mastery bonus are set in the backend: call pc_points_init($pdo) first. */
const PC_BEST_PER_DAY    = 2;     // best N tries per sentence per day count
const PC_MAX_PER_DAY     = 30;    // at most this many counted tries a day
const PC_MIN_DURATION_S  = 1.0;   // shorter takes earn nothing
const PC_MASTERY_SCORE   = 8.0;
const PC_MASTERY_DAYS    = 2;

function pc_points_init($pdo) {
  if (defined('PC_CARD_STEPS')) return;
  $PS = pc_points_settings($pdo);
  define('PC_CARD_STEPS', $PS['steps']);
  define('PC_STEP_AFTER', $PS['after']);
  define('PC_PRACTICE_CAP', $PS['cap']);
  define('PC_PB_RATE', $PS['pb_rate']);
  define('PC_MASTERY_BONUS', $PS['mastery_bonus']);
}

function pc_threshold($n) {
  $s = PC_CARD_STEPS; $k = count($s);
  return $n <= $k ? $s[$n-1] : $s[$k-1] + PC_STEP_AFTER * ($n - $k);
}
function pc_points_for($v) { return $v < 3 ? 1 : (int)round($v); }
function pc_valid($r) {
  return $r['overall'] !== null && ($r['duration_s'] === null || (float)$r['duration_s'] >= PC_MIN_DURATION_S);
}

/* Work out all points from a student's attempts (chronological). Every step is a
   "keep the top N" choice or a cap, so adding an attempt can never lower the total. */
function pc_compute($rows) {
  $valid = array_values(array_filter($rows, 'pc_valid'));

  // practice: best 2 per sentence per day, then best 30 per day, then the daily cap
  $byDay = [];
  foreach ($valid as $r) $byDay[substr($r['created_at'], 0, 10)][] = $r;
  $practice = 0; $practiceDay = [];
  $desc = function($a, $b){ return (float)$b['overall'] <=> (float)$a['overall']; };
  foreach ($byDay as $day => $list) {
    $byPh = [];
    foreach ($list as $r) $byPh[(int)$r['phrase_idx']][] = $r;
    $counted = [];
    foreach ($byPh as $pl) { usort($pl, $desc); foreach (array_slice($pl, 0, PC_BEST_PER_DAY) as $r) $counted[] = $r; }
    usort($counted, $desc);
    $sum = 0;
    foreach (array_slice($counted, 0, PC_MAX_PER_DAY) as $r) $sum += pc_points_for((float)$r['overall']);
    $practiceDay[$day] = min(PC_PRACTICE_CAP, $sum);
    $practice += $practiceDay[$day];
  }

  // improvement: personal bests and mastery
  $best = []; $high = []; $mastered = []; $pbT = []; $mastT = []; $improve = 0;
  foreach ($valid as $r) {
    $p = (int)$r['phrase_idx']; $v = (float)$r['overall']; $day = substr($r['created_at'], 0, 10);
    if (!isset($best[$p])) {
      $best[$p] = $v;                                   // first try sets the starting point
    } elseif ($v > $best[$p]) {
      $g = (int)round(($v - $best[$p]) * PC_PB_RATE);
      if ($g > 0) { $improve += $g; $pbT[] = $r['created_at']; }
      $best[$p] = $v;
    }
    if ($v >= PC_MASTERY_SCORE) {
      $high[$p][$day] = true;
      if (count($high[$p]) >= PC_MASTERY_DAYS && !isset($mastered[$p])) {
        $mastered[$p] = true; $improve += PC_MASTERY_BONUS; $mastT[] = $r['created_at'];
      }
    }
  }
  return ['valid'=>$valid, 'practice'=>$practice, 'practiceDay'=>$practiceDay, 'improve'=>$improve, 'total'=>$practice + $improve,
          'best'=>$best, 'high'=>$high, 'mastered'=>$mastered, 'pbT'=>$pbT, 'mastT'=>$mastT];
}

/* ---------------- class leaderboard ----------------
   Every student of one class with their points: all time (the gift-bar total) and
   this week (points earned since Monday = total now - total before Monday, so a
   personal best still counts against the student's earlier best). */
function pc_week_start($pdo) {
  return $pdo->query("SELECT CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY")->fetchColumn();
}
function pc_class_points($pdo, $class) {
  pc_points_init($pdo);
  $weekStart = pc_week_start($pdo);
  $st = $pdo->prepare("SELECT id, roll_no, name FROM students WHERE class_code=?");
  $st->execute([$class]);
  $out = [];
  foreach ($st->fetchAll() as $s) $out[(int)$s['id']] = ['id'=>(int)$s['id'], 'roll_no'=>$s['roll_no'], 'name'=>(string)$s['name'], 'all'=>0, 'week'=>0];
  if (!$out) return [$out, $weekStart];
  $st = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.created_at
                       FROM attempts a JOIN students s ON s.id = a.student_id
                       WHERE s.class_code=? ORDER BY a.student_id, a.created_at, a.id");
  $st->execute([$class]);
  $by = [];
  foreach ($st->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  foreach ($by as $sid => $rows) {
    if (!isset($out[$sid])) continue;
    $all = pc_compute($rows)['total'];
    $before = pc_compute(array_values(array_filter($rows, function ($r) use ($weekStart) { return $r['created_at'] < $weekStart; })))['total'];
    $out[$sid]['all'] = $all;
    $out[$sid]['week'] = max(0, $all - $before);
  }
  return [$out, $weekStart];
}
/* Sorted by points (most first), with shared ranks for ties: 1, 2, 2, 4. */
function pc_rank($list, $key) {
  usort($list, function ($a, $b) use ($key) {
    return ($b[$key] <=> $a[$key]) ?: (strnatcasecmp($a['roll_no'], $b['roll_no']));
  });
  $rank = 0; $prev = null;
  foreach ($list as $i => &$r) {
    if ($prev === null || $r[$key] !== $prev) { $rank = $i + 1; $prev = $r[$key]; }
    $r['rank'] = $rank; $r['points'] = $r[$key];
  }
  unset($r);
  return $list;
}

/* ---------------- weekly winners ----------------
   When a week (Monday to Sunday) is over, each class's top 3 for that week is saved in
   weekly_winners, so it can be checked and rewarded later and never changes afterwards.
   Ties share a place (1, 2, 2, 4), so a week can have more than 3 winners; students with
   0 points that week are never winners. Runs on the first request after Monday that calls
   it (the app's rewards.php, the Leaderboard tab), with a lock so it is done once. The
   first run also saves every earlier week since the class started practising. */
function pc_save_weekly_winners($pdo) {
  try {
    $thisWeek = pc_week_start($pdo);
    if (pc_setting($pdo, 'winners_saved_for', '') === $thisWeek) return;      // already done this week
    if ((int)$pdo->query("SELECT GET_LOCK('eb_weekly_winners', 10)")->fetchColumn() !== 1) return;
    try {
      if (pc_setting($pdo, 'winners_saved_for', '') === $thisWeek) return;    // done while we waited
      pc_points_init($pdo);
      $classes = $pdo->prepare("SELECT s.class_code, MIN(a.created_at) first_at
                                FROM attempts a JOIN students s ON s.id = a.student_id
                                WHERE a.created_at < ? GROUP BY s.class_code");
      $classes->execute([$thisWeek]);
      foreach ($classes->fetchAll() as $c) {
        $class = $c['class_code'];
        $st = $pdo->prepare("SELECT MAX(week_start) FROM weekly_saved WHERE class_code=?");
        $st->execute([$class]);
        $saved = $st->fetchColumn();
        $day = strtotime(substr($c['first_at'], 0, 10));
        $firstMon = date('Y-m-d', strtotime('-' . (date('N', $day) - 1) . ' days', $day));   // Monday of that week
        $from = $saved ? date('Y-m-d', strtotime($saved . ' +7 days')) : $firstMon;
        if ($from >= $thisWeek) continue;
        $weeks = [];
        for ($w = $from; $w < $thisWeek; $w = date('Y-m-d', strtotime($w . ' +7 days'))) $weeks[] = $w;
        pc_save_class_weeks($pdo, $class, $weeks);
      }
      pc_set_setting($pdo, 'winners_saved_for', $thisWeek);
    } finally {
      $pdo->query("SELECT RELEASE_LOCK('eb_weekly_winners')");
    }
  } catch (Throwable $e) { /* never break the page; tried again on the next request */ }
}
function pc_save_class_weeks($pdo, $class, $weeks) {
  $st = $pdo->prepare("SELECT id, roll_no, name FROM students WHERE class_code=?");
  $st->execute([$class]);
  $students = $st->fetchAll();
  $st = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.created_at
                       FROM attempts a JOIN students s ON s.id = a.student_id
                       WHERE s.class_code=? AND a.created_at < ? ORDER BY a.student_id, a.created_at, a.id");
  $st->execute([$class, date('Y-m-d', strtotime(end($weeks) . ' +7 days'))]);
  $by = [];
  foreach ($st->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  $totalBefore = function ($rows, $day) {
    return pc_compute(array_values(array_filter($rows, function ($r) use ($day) { return $r['created_at'] < $day; })))['total'];
  };
  $ins  = $pdo->prepare("INSERT IGNORE INTO weekly_winners (class_code, week_start, rank_no, student_id, roll_no, name, points) VALUES (?,?,?,?,?,?,?)");
  $done = $pdo->prepare("INSERT IGNORE INTO weekly_saved (class_code, week_start) VALUES (?,?)");
  foreach ($weeks as $w) {
    $end = date('Y-m-d', strtotime($w . ' +7 days'));
    $list = [];
    foreach ($students as $s) {
      $rows = $by[(int)$s['id']] ?? [];
      $pts = $rows ? max(0, $totalBefore($rows, $end) - $totalBefore($rows, $w)) : 0;
      if ($pts > 0) $list[] = ['id'=>(int)$s['id'], 'roll_no'=>$s['roll_no'], 'name'=>(string)$s['name'], 'wk'=>$pts];
    }
    $pdo->beginTransaction();
    foreach (pc_rank($list, 'wk') as $r) {
      if ($r['rank'] > 3) break;
      $ins->execute([$class, $w, $r['rank'], $r['id'], $r['roll_no'], $r['name'] !== '' ? $r['name'] : null, $r['points']]);
    }
    $done->execute([$class, $w]);
    $pdo->commit();
  }
}
/* Saved winners of one class, newest week first: [week_start => [rows...]]. $limitWeeks 0 = all. */
function pc_weekly_winners($pdo, $class, $limitWeeks = 0) {
  $sql = "SELECT w.*, s.week_start AS wk FROM weekly_saved s
          LEFT JOIN weekly_winners w ON w.class_code = s.class_code AND w.week_start = s.week_start
          WHERE s.class_code=? ORDER BY s.week_start DESC, w.rank_no, w.roll_no";
  $st = $pdo->prepare($sql); $st->execute([$class]);
  $out = [];
  foreach ($st->fetchAll() as $r) {
    if (!isset($out[$r['wk']])) { if ($limitWeeks && count($out) >= $limitWeeks) break; $out[$r['wk']] = []; }
    if ($r['id'] !== null) $out[$r['wk']][] = $r;
  }
  return $out;
}

