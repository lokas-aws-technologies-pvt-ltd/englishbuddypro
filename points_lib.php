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

/* ---------------- the new points rules ("v2") ----------------
   From PC_V2_START (midnight, India time; a Monday) points restart from zero and are
   worked out by pc_compute_v2(). Readings before that keep the old rules (pc_compute_v1),
   so weeks already played and their saved winners never change.
     Show up : PC_V2_DAY_SENTENCES different sentences read in a day  -> PC_V2_DAY_POINTS, once a day
     Pass    : the AI check (a judge engine) scores PC_V2_PASS_SCORE+ -> PC_V2_PASS_POINTS, once per sentence
     Master  : passed again on a different day                        -> PC_V2_MASTER_POINTS more
   At most PC_V2_PASSES_PER_DAY passes a day earn points. The phone score earns nothing
   of its own. The start date can be moved with the setting rules_v2_start (Y-m-d). */
const PC_V2_START_DEFAULT  = '2026-12-21';
const PC_V2_DAY_SENTENCES  = 3;
const PC_V2_DAY_POINTS     = 10;
const PC_V2_PASS_POINTS    = 20;
const PC_V2_MASTER_POINTS  = 30;
const PC_V2_PASS_SCORE     = 8.0;
const PC_V2_PASSES_PER_DAY = 5;
const PC_V2_CHECKS_PER_DAY = 15;          // ceiling on AI checks a day, set once when the rules start
const PC_V2_JUDGES         = ['azure'];   // only these engines can pass or master a sentence

function pc_v2_start() { return defined('PC_V2_START') ? PC_V2_START : PC_V2_START_DEFAULT . ' 00:00:00'; }
/* Are the new rules in force (now, or at the given 'Y-m-d H:i:s')? */
function pc_v2_on($at = null) { return ($at ?? date('Y-m-d H:i:s')) >= pc_v2_start(); }

function pc_points_init($pdo) {
  if (defined('PC_CARD_STEPS')) return;
  $PS = pc_points_settings($pdo);
  define('PC_CARD_STEPS', $PS['steps']);
  define('PC_STEP_AFTER', $PS['after']);
  define('PC_PRACTICE_CAP', $PS['cap']);
  define('PC_PB_RATE', $PS['pb_rate']);
  define('PC_MASTERY_BONUS', $PS['mastery_bonus']);
  $d = (string)pc_setting($pdo, 'rules_v2_start', PC_V2_START_DEFAULT);
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $d = PC_V2_START_DEFAULT;
  define('PC_V2_START', $d . ' 00:00:00');
  // the first time the new rules are in force: Azure becomes the judge and the daily
  // ceiling on AI checks is set (only if no limit was set). Done once.
  if (pc_v2_on() && pc_setting($pdo, 'rules_v2_applied', '') !== '1') {
    try {
      pc_set_setting($pdo, 'ai_engine', 'azure');
      if ((int)pc_setting($pdo, 'ai_student_daily', '0') === 0) pc_set_setting($pdo, 'ai_student_daily', (string)PC_V2_CHECKS_PER_DAY);
      pc_set_setting($pdo, 'rules_v2_applied', '1');
    } catch (Throwable $e) { /* tried again on the next request */ }
  }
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
/* All points from a student's attempts (chronological). $mode 1 = the old rules,
   2 = the new rules, null = whichever is in force now. */
function pc_compute($rows, $mode = null) {
  if ($mode === null) $mode = pc_v2_on() ? 2 : 1;
  return $mode === 2 ? pc_compute_v2($rows) : pc_compute_v1($rows);
}
/* The new rules. Only readings from PC_V2_START count for points; 'valid' keeps every
   valid reading so streaks and the 7-day chart carry on across the restart. */
function pc_compute_v2($rows) {
  $start = pc_v2_start();
  $valid = array_values(array_filter($rows, 'pc_valid'));
  $dayPhr = []; $practiceDay = []; $practice = 0;
  $passed = []; $mastered = []; $passDay = []; $best = []; $mastT = []; $improve = 0; $n = 0;
  foreach ($valid as $r) {
    if ($r['created_at'] < $start) continue;
    $n++;
    $p = (int)$r['phrase_idx']; $v = (float)$r['overall']; $day = substr($r['created_at'], 0, 10);
    if ($p < 1) continue;
    if (!isset($best[$p]) || $v > $best[$p]) $best[$p] = $v;
    // show up: the day's points arrive with the 3rd different sentence
    $dayPhr[$day][$p] = true;
    if (!isset($practiceDay[$day])) $practiceDay[$day] = 0;
    if ($practiceDay[$day] === 0 && count($dayPhr[$day]) >= PC_V2_DAY_SENTENCES) { $practiceDay[$day] = PC_V2_DAY_POINTS; $practice += PC_V2_DAY_POINTS; }
    // pass / master: the judge's score only
    if (!in_array((string)($r['engine'] ?? ''), PC_V2_JUDGES, true) || $v < PC_V2_PASS_SCORE) continue;
    if (isset($mastered[$p]) || ($passDay[$day] ?? 0) >= PC_V2_PASSES_PER_DAY) continue;
    if (!isset($passed[$p])) { $passed[$p] = $day; $improve += PC_V2_PASS_POINTS; $passDay[$day] = ($passDay[$day] ?? 0) + 1; }
    elseif ($passed[$p] !== $day) { $mastered[$p] = true; $mastT[] = $r['created_at']; $improve += PC_V2_MASTER_POINTS; $passDay[$day] = ($passDay[$day] ?? 0) + 1; }
  }
  return ['valid'=>$valid, 'practice'=>$practice, 'practiceDay'=>$practiceDay, 'improve'=>$improve, 'total'=>$practice + $improve,
          'best'=>$best, 'high'=>[], 'mastered'=>$mastered, 'pbT'=>[], 'mastT'=>$mastT,
          'passed'=>$passed, 'passDay'=>$passDay, 'dayPhr'=>$dayPhr, 'counted'=>$n, 'v2'=>true];
}
function pc_compute_v1($rows) {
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
  $st = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.engine, a.created_at
                       FROM attempts a JOIN students s ON s.id = a.student_id
                       WHERE s.class_code=? ORDER BY a.student_id, a.created_at, a.id");
  $st->execute([$class]);
  $by = [];
  foreach ($st->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  $mode = pc_v2_on() ? 2 : 1;   // under the new rules "all time" means since the restart
  foreach ($by as $sid => $rows) {
    if (!isset($out[$sid])) continue;
    $all = pc_compute($rows, $mode)['total'];
    $before = pc_compute(array_values(array_filter($rows, function ($r) use ($weekStart) { return $r['created_at'] < $weekStart; })), $mode)['total'];
    $out[$sid]['all'] = $all;
    $out[$sid]['week'] = max(0, $all - $before);
  }
  return [$out, $weekStart];
}
/* Which rules a week (its Monday, Y-m-d) was played under: 1 = old, 2 = new. */
function pc_week_mode($weekStart) { return ($weekStart . ' 00:00:00') >= pc_v2_start() ? 2 : 1; }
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
  $st = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.engine, a.created_at
                       FROM attempts a JOIN students s ON s.id = a.student_id
                       WHERE s.class_code=? AND a.created_at < ? ORDER BY a.student_id, a.created_at, a.id");
  $st->execute([$class, date('Y-m-d', strtotime(end($weeks) . ' +7 days'))]);
  $by = [];
  foreach ($st->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  $totalBefore = function ($rows, $day, $mode) {
    return pc_compute(array_values(array_filter($rows, function ($r) use ($day) { return $r['created_at'] < $day; })), $mode)['total'];
  };
  $ins  = $pdo->prepare("INSERT IGNORE INTO weekly_winners (class_code, week_start, rank_no, student_id, roll_no, name, points) VALUES (?,?,?,?,?,?,?)");
  $done = $pdo->prepare("INSERT IGNORE INTO weekly_saved (class_code, week_start) VALUES (?,?)");
  foreach ($weeks as $w) {
    $end = date('Y-m-d', strtotime($w . ' +7 days'));
    $mode = pc_week_mode($w);   // each week is scored by the rules it was played under
    $list = [];
    foreach ($students as $s) {
      $rows = $by[(int)$s['id']] ?? [];
      $pts = $rows ? max(0, $totalBefore($rows, $end, $mode) - $totalBefore($rows, $w, $mode)) : 0;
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

/* ---------------- gifts, progress, pronunciation mastery ----------------
   Used by rewards.php (the app) and admin_student.php (the backend's student page). */
const PC_PRON_MASTER_SCORE = 8.0; // AI pronunciation score that counts toward "pronunciation mastered"
const PC_PRON_MASTER_TIMES = 2;   // ...this many times; the app then stops sending that sentence to AI

/* ---------------- the gift behind each card ----------------
   Card N holds gift N from the backend list; after the last gift, the last one repeats.
   The gift is stored on the card when it unlocks (reward_key "g<id>"), so later edits to
   the list never change a gift a student has already won. */
function pc_gift_for_card($pdo, $n) {
  $gifts = pc_active_gifts($pdo);
  if (!$gifts) return 'star';
  return 'g' . $gifts[min($n, count($gifts)) - 1]['id'];
}
/* Gifts handed out before the backend existed: shown as they were, with no effects. */
function pc_legacy_gift($key) {
  static $cat = [
    'brave'=>['🏅','Brave Beginner badge','For showing up and trying again.'], 'saffron'=>['🎨','Saffron colour','A colour gift (colours are now fixed).'],
    'smooth'=>['🌊','Smooth Talker badge','Your reading is flowing better.'], 'ocean'=>['🎨','Ocean colour','A colour gift (colours are now fixed).'],
    'office'=>['💼','"Office Ready" title','You sound ready for the office.'], 'rose'=>['🎨','Rose colour','A colour gift (colours are now fixed).'],
    'wordmaster'=>['📚','Word Master badge','You have mastered tough office words.'], 'star'=>['⭐','Gold Star','Another step up. Keep going!'],
  ];
  return $cat[$key] ?? ['🎁', 'Gift', 'A gift for your practice.'];
}
/* What the app shows for a card. */
function pc_card_view($pdo, $key, $n) {
  if (preg_match('/^g(\d+)$/', (string)$key, $m)) {
    $st = $pdo->prepare("SELECT name, description, image FROM gifts WHERE id=?");
    $st->execute([(int)$m[1]]);
    if ($g = $st->fetch()) return ['no'=>$n, 'kind'=>'gift', 'key'=>$key, 'icon'=>'🎁', 'name'=>$g['name'], 'desc'=>(string)$g['description'], 'image'=>pc_gift_image_url($g['image'])];
  }
  [$icon, $name, $desc] = pc_legacy_gift($key);
  return ['no'=>$n, 'kind'=>'gift', 'key'=>(string)$key, 'icon'=>$icon, 'name'=>$name, 'desc'=>$desc, 'image'=>null];
}

/* The student's own progress: streak, best streak and the last 7 days. */
function pc_progress($c, $today) {
  $days = [];                                          // Y-m-d => [tries, sum of scores]
  $phrases = [];
  foreach ($c['valid'] as $r) {
    $d = substr($r['created_at'], 0, 10);
    if (!isset($days[$d])) $days[$d] = ['n'=>0, 'sum'=>0.0];
    $days[$d]['n']++; $days[$d]['sum'] += (float)$r['overall'];
    if ((int)$r['phrase_idx'] > 0) $phrases[(int)$r['phrase_idx']] = true;
  }
  $t = strtotime($today);
  $shift = function($d, $n) { return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' day', strtotime($d))); };

  $week = [];
  for ($i = 6; $i >= 0; $i--) {
    $d = $shift($today, -$i); $v = $days[$d] ?? null;
    $week[] = ['date'=>$d, 'dow'=>date('D', strtotime($d)), 'today'=>$i === 0,
               'n'=>$v ? $v['n'] : 0, 'avg'=>$v ? round($v['sum'] / $v['n'], 1) : null];
  }

  $sum7 = 0; $n7 = 0; $sumP = 0; $nP = 0;             // this 7 days vs the 7 before
  foreach ($days as $d => $v) {
    $age = (int)round(($t - strtotime($d)) / 86400);
    if ($age >= 0 && $age <= 6)       { $sum7 += $v['sum']; $n7 += $v['n']; }
    elseif ($age >= 7 && $age <= 13)  { $sumP += $v['sum']; $nP += $v['n']; }
  }

  // current streak: consecutive practice days ending today (or yesterday, still savable today)
  $streak = 0;
  $cur = isset($days[$today]) ? $today : (isset($days[$shift($today, -1)]) ? $shift($today, -1) : null);
  while ($cur !== null && isset($days[$cur])) { $streak++; $cur = $shift($cur, -1); }

  $best = 0; $run = 0; $prev = null; $keys = array_keys($days); sort($keys);
  foreach ($keys as $d) { $run = ($prev !== null && $shift($prev, 1) === $d) ? $run + 1 : 1; $best = max($best, $run); $prev = $d; }

  return ['streak'=>$streak, 'best_streak'=>$best, 'practised_today'=>isset($days[$today]),
          'week'=>$week, 'week_tries'=>$n7, 'week_avg'=>$n7 ? round($sum7 / $n7, 1) : null,
          'prev_week_avg'=>$nP ? round($sumP / $nP, 1) : null,
          'total_tries'=>count($c['valid']), 'sentences_tried'=>count($phrases), 'mastered'=>count($c['mastered']),
          'mastered_list'=>array_map('intval', array_keys($c['mastered']))];   // the app skips these
}

/* Sentences whose pronunciation this student has already nailed on AI scoring
   (8+ twice). The app skips the paid AI check for them. */
function pc_pron_mastered($pdo, $sid) {
  if (!$sid) return [];
  $st = $pdo->prepare("SELECT phrase_idx FROM attempts
                       WHERE student_id=? AND engine IN ('azure','gemini') AND pronunciation >= ?
                       GROUP BY phrase_idx HAVING COUNT(*) >= ?");
  $st->execute([$sid, PC_PRON_MASTER_SCORE, PC_PRON_MASTER_TIMES]);
  return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function pc_cards($pdo, $sid) {
  $st = $pdo->prepare("SELECT card_no, reward_key, unlocked_at, scratched_at FROM rewards WHERE student_id=? ORDER BY card_no");
  $st->execute([$sid]);
  return $st->fetchAll();
}

function pc_status($pdo, $sid, $name) {
  $clock = $pdo->query("SELECT CURDATE() AS d")->fetch();
  $today = $clock['d'];

  $rows = [];
  if ($sid) {
    $st = $pdo->prepare("SELECT id, phrase_idx, overall, duration_s, engine, created_at FROM attempts WHERE student_id=? ORDER BY created_at, id");
    $st->execute([$sid]);
    $rows = $st->fetchAll();
  }
  if (pc_v2_on()) return pc_status_v2($pdo, $sid, $name, $rows, $today);
  $c = pc_compute($rows, 1);

  // what the latest attempt earned (difference with and without it)
  $last = null;
  if ($rows) {
    $prev = pc_compute(array_slice($rows, 0, -1), 1);
    $lr = $rows[count($rows) - 1];
    $masteredNow = count($c['mastT']) > count($prev['mastT']);
    $mastery = $masteredNow ? PC_MASTERY_BONUS : 0;
    $lastDay = substr($lr['created_at'], 0, 10);
    $last = ['attempt_id'=>(int)$lr['id'], 'phrase_idx'=>(int)$lr['phrase_idx'],
             'practice'=>$c['practice'] - $prev['practice'],
             'pb_points'=>($c['improve'] - $prev['improve']) - $mastery, 'mastery_points'=>$mastery,
             'pb'=>count($c['pbT']) > count($prev['pbT']), 'mastered'=>$masteredNow,
             'capped'=>($c['practiceDay'][$lastDay] ?? 0) >= PC_PRACTICE_CAP];
  }

  // unlock the next card as soon as its points are reached
  $cards = $sid ? pc_cards($pdo, $sid) : [];
  if ($sid) {
    for ($guard = 0; $guard < 3; $guard++) {
      $n = count($cards) + 1;
      if ($c['total'] < pc_threshold($n)) break;
      $pdo->prepare("INSERT IGNORE INTO rewards (student_id, card_no, reward_key, unlocked_at) VALUES (?,?,?,NOW())")
          ->execute([$sid, $n, pc_gift_for_card($pdo, $n)]);
      $cards = pc_cards($pdo, $sid);
    }
  }

  // the next card: one goal, points only
  $n = count($cards) + 1;
  $thr = pc_threshold($n);
  $from = $n > 1 ? pc_threshold($n - 1) : 0;
  $need = max(0, $thr - $c['total']);

  // concrete targets for the hint
  $pbTarget = null;                                   // the tried sentence with most room to grow
  $activeIds = array_flip(pc_active_sentence_ids($pdo));   // never point students at a retired sentence
  foreach ($c['best'] as $p => $b) {
    if (!isset($activeIds[$p])) continue;
    if ($p < 1 || $b >= 9.5 || isset($c['mastered'][$p])) continue;   // never suggest a mastered sentence
    if ($pbTarget === null || $b < $pbTarget['best']) $pbTarget = ['phrase_idx'=>$p, 'best'=>round($b, 1)];
  }
  $mTarget = null;                                    // a sentence one good day away from mastery
  foreach ($c['high'] as $p => $days) {
    if (!isset($activeIds[$p])) continue;
    if ($p < 1 || isset($c['mastered'][$p]) || count($days) != PC_MASTERY_DAYS - 1) continue;
    $cand = ['phrase_idx'=>$p, 'today'=>isset($days[$today])];
    if ($mTarget === null || ($mTarget['today'] && !$cand['today'])) $mTarget = $cand;
  }
  $practiceToday = $c['practiceDay'][$today] ?? 0;
  $capped = $practiceToday >= PC_PRACTICE_CAP;

  $pending = null;
  foreach ($cards as $cd) if ($cd['scratched_at'] === null) { $pending = (int)$cd['card_no']; break; }

  // the single next action: the quickest way to more points right now
  if ($pending)                         $hint = ['kind'=>'scratch', 'card_no'=>$pending];
  elseif (!$c['valid'])                 $hint = ['kind'=>'start'];
  elseif ($mTarget && !$mTarget['today']) $hint = ['kind'=>'master', 'phrase_idx'=>$mTarget['phrase_idx'], 'bonus'=>PC_MASTERY_BONUS, 'capped'=>$capped];
  elseif ($pbTarget)                    $hint = ['kind'=>'pb', 'phrase_idx'=>$pbTarget['phrase_idx'], 'best'=>$pbTarget['best'], 'rate'=>PC_PB_RATE, 'capped'=>$capped];
  elseif ($capped)                      $hint = ['kind'=>'tomorrow'];
  else                                  $hint = ['kind'=>'new'];

  // what the scratched cards have unlocked
  // colour themes are retired (the app keeps the iGiver colours), so themes stay empty
  $cardsOut = []; $themes = []; $badges = []; $title = null; $stars = 0;
  foreach ($cards as $cd) {
    $rw = pc_card_view($pdo, $cd['reward_key'], (int)$cd['card_no']);
    $rw['scratched'] = $cd['scratched_at'] !== null;
    $cardsOut[] = $rw;
    if ($rw['scratched']) $badges[] = ['key'=>$rw['key'], 'icon'=>$rw['icon'], 'name'=>$rw['name'], 'image'=>$rw['image']];
  }

  return [
    'ok'=>true, 'name'=>$name,
    'points'=>$c['total'], 'practice'=>$c['practice'], 'improve'=>$c['improve'],
    'stats'=>['attempts'=>count($c['valid']), 'personal_bests'=>count($c['pbT']), 'mastered'=>count($c['mastered'])],
    'last'=>$last,
    'cards'=>$cardsOut, 'pending'=>$pending,
    'next'=>['no'=>$n, 'threshold'=>$thr, 'from'=>$from, 'need'=>$need],   // the gift itself stays a mystery
    'today'=>['practice'=>$practiceToday, 'cap'=>PC_PRACTICE_CAP, 'capped'=>$capped],
    'hint'=>$hint,
    'progress'=>pc_progress($c, $today),
    'pron_mastered'=>pc_pron_mastered($pdo, $sid),
    'unlocks'=>['themes'=>$themes, 'badges'=>$badges, 'title'=>$title, 'stars'=>$stars],
  ];
}

/* The student's status under the new rules. Same shape as the old one, so a page left
   open on a phone keeps working: no cards, no pending gift, and 'pron_mastered' carries
   the mastered sentences (the app skips the AI check for those). */
function pc_status_v2($pdo, $sid, $name, $rows, $today) {
  $c = pc_compute($rows, 2);
  $last = null;
  if ($rows) {
    $lr = $rows[count($rows) - 1];
    if ($lr['created_at'] >= pc_v2_start()) {
      $prev = pc_compute(array_slice($rows, 0, -1), 2);
      $p = (int)$lr['phrase_idx']; $day = substr($lr['created_at'], 0, 10);
      $dayPts  = $c['practice'] - $prev['practice'];
      $passPts = count($c['passed']) > count($prev['passed']) ? PC_V2_PASS_POINTS : 0;
      $mastPts = count($c['mastered']) > count($prev['mastered']) ? PC_V2_MASTER_POINTS : 0;
      $why = '';   // a good AI score that earned nothing: say why
      if (!$passPts && !$mastPts && pc_valid($lr) && in_array((string)$lr['engine'], PC_V2_JUDGES, true) && (float)$lr['overall'] >= PC_V2_PASS_SCORE) {
        if (isset($prev['mastered'][$p])) $why = 'mastered';
        elseif (($prev['passed'][$p] ?? '') === $day) $why = 'same_day';
        elseif (($prev['passDay'][$day] ?? 0) >= PC_V2_PASSES_PER_DAY) $why = 'passes_full';
      }
      $last = ['attempt_id'=>(int)$lr['id'], 'phrase_idx'=>$p,
               'practice'=>$dayPts, 'pb_points'=>$passPts, 'mastery_points'=>$mastPts,   // old names, for pages left open
               'day_points'=>$dayPts, 'pass_points'=>$passPts, 'master_points'=>$mastPts,
               'pb'=>false, 'passed'=>$passPts > 0, 'mastered'=>$mastPts > 0, 'capped'=>false, 'why'=>$why];
    }
  }

  $sentToday = count($c['dayPhr'][$today] ?? []);
  $passes    = (int)($c['passDay'][$today] ?? 0);
  $dayDone   = ($c['practiceDay'][$today] ?? 0) > 0;
  $checksUsed = 0; $checksLimit = max(0, (int)pc_setting($pdo, 'ai_student_daily', '0'));
  if ($sid) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM ai_calls c JOIN students s ON s.class_code = c.class_code AND s.roll_no = c.roll_no
                         WHERE s.id=? AND c.ok=1 AND c.created_at >= CURDATE()");
    $st->execute([$sid]); $checksUsed = (int)$st->fetchColumn();
  }

  $activeIds = array_flip(pc_active_sentence_ids($pdo));
  $passedToday = []; $mTarget = null;
  foreach ($c['passed'] as $p => $day) {
    if (isset($c['mastered'][$p])) continue;
    if ($day === $today) { $passedToday[] = (int)$p; continue; }
    if ($mTarget === null && isset($activeIds[$p])) $mTarget = (int)$p;   // passed on an earlier day: one more pass masters it
  }
  $passesFull = $passes >= PC_V2_PASSES_PER_DAY;
  $checksFull = $checksLimit > 0 && $checksUsed >= $checksLimit;
  if (!$c['counted'])                         $hint = ['kind'=>'start2', 'need'=>PC_V2_DAY_SENTENCES, 'points'=>PC_V2_DAY_POINTS];
  elseif (!$dayDone)                          $hint = ['kind'=>'day', 'need'=>max(1, PC_V2_DAY_SENTENCES - $sentToday), 'points'=>PC_V2_DAY_POINTS];
  elseif ($passesFull || $checksFull)         $hint = ['kind'=>'done_today', 'passes'=>$passesFull];
  elseif ($mTarget)                           $hint = ['kind'=>'master2', 'phrase_idx'=>$mTarget, 'bonus'=>PC_V2_MASTER_POINTS];
  else                                        $hint = ['kind'=>'pass', 'points'=>PC_V2_PASS_POINTS];

  $prog = pc_progress($c, $today);
  return [
    'ok'=>true, 'name'=>$name, 'rules'=>2, 'rules_start'=>substr(pc_v2_start(), 0, 10),
    'points'=>$c['total'], 'practice'=>$c['practice'], 'improve'=>$c['improve'],
    'stats'=>['attempts'=>$c['counted'], 'personal_bests'=>0, 'mastered'=>count($c['mastered']), 'passed'=>count($c['passed'])],
    'last'=>$last,
    'cards'=>[], 'pending'=>null,
    'next'=>['no'=>0, 'threshold'=>max(1, $c['total']), 'from'=>0, 'need'=>0],   // no gift bar any more; kept for pages left open
    'today'=>['practice'=>(int)($c['practiceDay'][$today] ?? 0), 'cap'=>PC_V2_DAY_POINTS, 'capped'=>false,
              'sentences'=>$sentToday, 'sentences_needed'=>PC_V2_DAY_SENTENCES, 'day_done'=>$dayDone,
              'passes'=>$passes, 'pass_limit'=>PC_V2_PASSES_PER_DAY,
              'checks_used'=>$checksUsed, 'checks_limit'=>$checksLimit],
    'passed_today'=>$passedToday,
    'hint'=>$hint,
    'progress'=>$prog,
    'stars'=>pc_student_stars($pdo, $sid, $c, $today),
    'sets'=>pc_student_sets($pdo, $c),
    'pron_mastered'=>array_map('intval', array_keys($c['mastered'])),
    'unlocks'=>['themes'=>[], 'badges'=>[], 'title'=>null, 'stars'=>0],
  ];
}

/* ---------------- stars and weekly awards ----------------
   From the Monday in the setting stars_start (set automatically to the first Monday after
   this was released; the admin can change it on the Stars tab), every finished week
   (Monday to Sunday) is saved once per class, on the first request after it ends:
     W  weekly star        : 4+ practice days that week (a practice day = 3+ different
                             sentences read that day, as for the 10 points)
     C  English Champion   : most points that week, among star earners; not won the week before
     R  Rising Star        : biggest rise in average AI score (Azure) over the week before,
                             among star earners with 3+ AI-scored readings in both weeks
     B  Breakthrough Star  : random draw among star earners with 10 stars or fewer before that
                             week; each student wins it once, until everyone in the draw has
     One award per student per week. Each award is a gift and a bonus star. If the student
     drawn for B is absent, staff void it on the Stars tab and the draw runs again. */
const PC_STAR_DAYS     = 4;
const PC_BT_MAX_STARS  = 10;
const PC_RS_MIN_AI     = 3;
const PC_AWARDS = ['C'=>'English Champion', 'R'=>'Rising Star', 'B'=>'Breakthrough Star'];
const PC_AWARD_RS = 40;   // gift per weekly award (budget view only)

/* ---------------- the end of the programme (final board) ----------------
   At final_at (setting; default 15 May 2027, 11:59 pm India time) the programme ends:
   the last, part-finished week is saved at once (stars and awards up to final_at), and
   each class's final board is saved in final_rows and never changes. Before that the
   Stars & awards tab shows the board "as if the programme ended today".
     Stars decide the band (Bronze 5-10, Silver 11-20, Gold 21+); points decide the place
     within the band (ties: more stars, then higher average AI score, then roll number).
     Prizes per class: PC_FINAL_PRIZES. Most improved (Silver and Bronze only): biggest
     rise in average AI score from the first to the last active weeks (an active week has
     3+ AI-scored readings; 4+ active weeks needed; compares the first k and last k weeks,
     k = 3, or fewer if there are under 6), ties: more practice days. */
const PC_FINAL_AT_DEFAULT = '2027-05-15 23:59:59';
const PC_FINAL_PRIZES = ['Gold'=>[[2000], 1000], 'Silver'=>[[500, 400, 350], 300], 'Bronze'=>[[250, 250, 250, 250, 250, 250, 250, 250, 250, 250], 0]];
const PC_IMPROVED_PRIZES = [500, 300, 200];
const PC_BUDGET_RS = 15000;
function pc_final_at($pdo) {
  $v = (string)pc_setting($pdo, 'final_at', PC_FINAL_AT_DEFAULT);
  return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) ? $v : PC_FINAL_AT_DEFAULT;
}
function pc_is_final($pdo) { return date('Y-m-d H:i:s') > pc_final_at($pdo); }
function pc_monday($d) { return date('Y-m-d', strtotime($d . ' -' . ((int)date('N', strtotime($d)) - 1) . ' days')); }
function pc_final_week($pdo) { return pc_monday(substr(pc_final_at($pdo), 0, 10)); }

/* The board for one class: live before final_at, from the readings up to final_at. */
function pc_final_board($pdo, $class) {
  pc_points_init($pdo);
  $cut = pc_final_at($pdo);
  $st = $pdo->prepare("SELECT id, roll_no, name FROM students WHERE class_code=?"); $st->execute([$class]);
  $rowsOut = [];
  $stars = []; $st2 = $pdo->prepare("SELECT student_id, COUNT(*) n FROM stars WHERE class_code=? AND voided_at IS NULL AND week_start<=? GROUP BY student_id");
  $st2->execute([$class, pc_final_week($pdo)]); foreach ($st2->fetchAll() as $r) $stars[(int)$r['student_id']] = (int)$r['n'];
  $q = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.engine, a.created_at FROM attempts a JOIN students s ON s.id = a.student_id
                      WHERE s.class_code=? AND a.created_at < ? ORDER BY a.student_id, a.created_at, a.id");
  $q->execute([$class, $cut]);
  $by = []; foreach ($q->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  foreach ($st->fetchAll() as $s) {
    $id = (int)$s['id']; $rows = $by[$id] ?? [];
    $c = pc_compute($rows, 2);
    $wk = []; $sum = 0; $n = 0;
    foreach ($rows as $r) if ($r['created_at'] >= pc_v2_start() && pc_valid($r) && in_array((string)$r['engine'], PC_V2_JUDGES, true)) {
      $w = pc_monday(substr($r['created_at'], 0, 10)); $wk[$w][] = (float)$r['overall']; $sum += (float)$r['overall']; $n++; }
    ksort($wk); $act = array_values(array_filter($wk, function ($v) { return count($v) >= PC_RS_MIN_AI; }));
    $before = $after = null;
    if (count($act) >= 4) {
      $k = min(3, intdiv(count($act), 2));
      $first = array_merge(...array_slice($act, 0, $k)); $last = array_merge(...array_slice($act, -$k));
      $before = array_sum($first) / count($first); $after = array_sum($last) / count($last);
    }
    $nStars = $stars[$id] ?? 0;
    $rowsOut[$id] = ['student_id'=>$id, 'roll_no'=>$s['roll_no'], 'name'=>(string)$s['name'], 'stars'=>$nStars, 'band'=>pc_band($nStars),
      'points'=>$c['total'], 'days'=>count(array_filter($c['practiceDay'])), 'avg_ai'=>$n ? $sum / $n : null,
      'ai_before'=>$before, 'ai_after'=>$after, 'place'=>null, 'prize_band'=>0, 'prize_improved'=>0];
  }
  // places and band prizes
  foreach (PC_FINAL_PRIZES as $band => [$top, $rest]) {
    $in = array_values(array_filter($rowsOut, function ($r) use ($band) { return $r['band'] === $band; }));
    usort($in, function ($a, $b) { return ($b['points'] <=> $a['points']) ?: ($b['stars'] <=> $a['stars']) ?: (($b['avg_ai'] ?? 0) <=> ($a['avg_ai'] ?? 0)) ?: strnatcasecmp($a['roll_no'], $b['roll_no']); });
    foreach ($in as $i => $r) { $rowsOut[$r['student_id']]['place'] = $i + 1; $rowsOut[$r['student_id']]['prize_band'] = $top[$i] ?? $rest; }
  }
  // most improved: Silver and Bronze only
  $imp = array_values(array_filter($rowsOut, function ($r) { return in_array($r['band'], ['Silver', 'Bronze'], true) && $r['ai_before'] !== null && $r['ai_after'] > $r['ai_before']; }));
  usort($imp, function ($a, $b) { return (($b['ai_after'] - $b['ai_before']) <=> ($a['ai_after'] - $a['ai_before'])) ?: ($b['days'] <=> $a['days']) ?: strnatcasecmp($a['roll_no'], $b['roll_no']); });
  foreach (array_slice($imp, 0, count(PC_IMPROVED_PRIZES)) as $i => $r) $rowsOut[$r['student_id']]['prize_improved'] = PC_IMPROVED_PRIZES[$i];
  return $rowsOut;
}
/* Save the final board of a class once, after final_at. */
function pc_freeze_final($pdo, $class) {
  if (!pc_is_final($pdo)) return;
  $st = $pdo->prepare("SELECT 1 FROM final_rows WHERE class_code=? LIMIT 1"); $st->execute([$class]);
  if ($st->fetch()) return;
  $ins = $pdo->prepare("INSERT IGNORE INTO final_rows (class_code, student_id, roll_no, name, stars, band, place, points, avg_ai, ai_before, ai_after, prize_band, prize_improved, frozen_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");
  $r2 = function ($v) { return $v === null ? null : round($v, 2); };
  $pdo->beginTransaction();
  try {
    foreach (pc_final_board($pdo, $class) as $r)
      $ins->execute([$class, $r['student_id'], $r['roll_no'], $r['name'] !== '' ? $r['name'] : null, $r['stars'], $r['band'], $r['band'] !== '' ? $r['place'] : null,
                     $r['points'], $r2($r['avg_ai']), $r2($r['ai_before']), $r2($r['ai_after']), $r['prize_band'], $r['prize_improved']]);
    $pdo->commit();
  } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}

function pc_stars_start($pdo) {
  $d = (string)pc_setting($pdo, 'stars_start', '');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
    $d = (int)date('N') === 1 ? date('Y-m-d') : date('Y-m-d', strtotime('next monday'));
    if ($d < substr(pc_v2_start(), 0, 10)) $d = substr(pc_v2_start(), 0, 10);
    try { pc_set_setting($pdo, 'stars_start', $d); } catch (Throwable $e) {}
  }
  return $d;
}
function pc_band($stars) { return $stars >= 21 ? 'Gold' : ($stars >= 11 ? 'Silver' : ($stars >= 5 ? 'Bronze' : '')); }

/* Practice days, points and AI scores of every student of a class for one week. */
function pc_week_facts($pdo, $class, $w) {
  pc_points_init($pdo);
  $end = date('Y-m-d', strtotime($w . ' +7 days')); $prev = date('Y-m-d', strtotime($w . ' -7 days'));
  $st = $pdo->prepare("SELECT id, roll_no, name FROM students WHERE class_code=?"); $st->execute([$class]);
  $students = $st->fetchAll();
  $st = $pdo->prepare("SELECT a.student_id, a.id, a.phrase_idx, a.overall, a.duration_s, a.engine, a.created_at
                       FROM attempts a JOIN students s ON s.id = a.student_id
                       WHERE s.class_code=? AND a.created_at < ? ORDER BY a.student_id, a.created_at, a.id");
  $st->execute([$class, min($end, pc_final_at($pdo))]);   // the last week stops at the end of the programme
  $by = []; foreach ($st->fetchAll() as $r) $by[(int)$r['student_id']][] = $r;
  $out = [];
  foreach ($students as $s) {
    $id = (int)$s['id']; $rows = $by[$id] ?? [];
    $c = pc_compute($rows, 2);
    $days = 0; foreach ($c['practiceDay'] as $d => $p) if ($p > 0 && $d >= $w && $d < $end) $days++;
    $before = pc_compute(array_values(array_filter($rows, function ($r) use ($w) { return $r['created_at'] < $w; })), 2)['total'];
    $ai = function ($from, $to) use ($rows) { $sum = 0; $n = 0;
      foreach ($rows as $r) if ($r['created_at'] >= $from && $r['created_at'] < $to && pc_valid($r) && in_array((string)$r['engine'], PC_V2_JUDGES, true)) { $sum += (float)$r['overall']; $n++; }
      return [$n, $n ? $sum / $n : null]; };
    [$n1, $a1] = $ai($w, $end); [$n0, $a0] = $ai($prev, $w);
    $out[$id] = ['id'=>$id, 'roll_no'=>$s['roll_no'], 'name'=>(string)$s['name'], 'days'=>$days,
                 'points'=>max(0, $c['total'] - $before), 'ai_n'=>$n1, 'ai_avg'=>$a1, 'ai_prev_n'=>$n0, 'ai_prev_avg'=>$a0];
  }
  return $out;
}
/* Save every finished week since stars_start, once (like the weekly winners). */
function pc_save_star_weeks($pdo) {
  try {
    pc_points_init($pdo);
    $thisWeek = pc_week_start($pdo);
    $start = pc_stars_start($pdo);
    $final = pc_is_final($pdo); $finalWeek = pc_final_week($pdo);
    $key = $thisWeek . ($final ? ' final' : '');
    if ($thisWeek <= $start && !$final) return;                                // no finished week yet
    if (pc_setting($pdo, 'stars_saved_for', '') === $key) return;
    if ((int)$pdo->query("SELECT GET_LOCK('eb_star_weeks', 10)")->fetchColumn() !== 1) return;
    try {
      if (pc_setting($pdo, 'stars_saved_for', '') === $key) return;
      foreach ($pdo->query("SELECT DISTINCT class_code FROM students")->fetchAll(PDO::FETCH_COLUMN) as $class) {
        // finished weeks; after the end of the programme also its last (part) week, and nothing later
        for ($w = $start; $w <= $finalWeek && ($w < $thisWeek || $final); $w = date('Y-m-d', strtotime($w . ' +7 days'))) {
          $st = $pdo->prepare("SELECT 1 FROM star_weeks WHERE class_code=? AND week_start=?"); $st->execute([$class, $w]);
          if (!$st->fetch()) pc_save_star_week($pdo, $class, $w);
        }
        if ($final) pc_freeze_final($pdo, $class);
      }
      pc_set_setting($pdo, 'stars_saved_for', $key);
    } finally { $pdo->query("SELECT RELEASE_LOCK('eb_star_weeks')"); }
  } catch (Throwable $e) { /* tried again on the next request */ }
}
function pc_save_star_week($pdo, $class, $w) {
  $facts = pc_week_facts($pdo, $class, $w);
  $prevW = date('Y-m-d', strtotime($w . ' -7 days'));
  $st = $pdo->prepare("SELECT student_id, kind FROM stars WHERE class_code=? AND week_start=? AND kind<>'W' AND voided_at IS NULL"); $st->execute([$class, $prevW]);
  $lastKind = []; foreach ($st->fetchAll() as $r) $lastKind[(int)$r['student_id']][$r['kind']] = true;
  $earners = array_filter($facts, function ($f) { return $f['days'] >= PC_STAR_DAYS; });
  $ins = $pdo->prepare("INSERT IGNORE INTO stars (student_id, class_code, week_start, kind) VALUES (?,?,?,?)");
  $pdo->beginTransaction();
  try {
    foreach ($earners as $f) $ins->execute([$f['id'], $class, $w, 'W']);
    $got = [];
    // English Champion: most points; ties by higher average AI score, then roll number
    $c = array_values(array_filter($earners, function ($f) use ($lastKind) { return $f['points'] > 0 && empty($lastKind[$f['id']]['C']); }));
    usort($c, function ($a, $b) { return ($b['points'] <=> $a['points']) ?: (($b['ai_avg'] ?? 0) <=> ($a['ai_avg'] ?? 0)) ?: strnatcasecmp($a['roll_no'], $b['roll_no']); });
    if ($c) { $ins->execute([$c[0]['id'], $class, $w, 'C']); $got[$c[0]['id']] = true; }
    // Rising Star: biggest rise in own average AI score; ties by points
    $r = array_values(array_filter($earners, function ($f) use ($lastKind, $got) {
      return empty($got[$f['id']]) && empty($lastKind[$f['id']]['R']) && $f['ai_n'] >= PC_RS_MIN_AI && $f['ai_prev_n'] >= PC_RS_MIN_AI && $f['ai_avg'] > $f['ai_prev_avg']; }));
    usort($r, function ($a, $b) { return (($b['ai_avg'] - $b['ai_prev_avg']) <=> ($a['ai_avg'] - $a['ai_prev_avg'])) ?: ($b['points'] <=> $a['points']) ?: strnatcasecmp($a['roll_no'], $b['roll_no']); });
    if ($r) $ins->execute([$r[0]['id'], $class, $w, 'R']);
    $pdo->prepare("INSERT IGNORE INTO star_weeks (class_code, week_start) VALUES (?,?)")->execute([$class, $w]);
    $pdo->commit();
  } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
  pc_draw_breakthrough($pdo, $class, $w);
}
/* The Breakthrough draw for one class-week (also run again after an absent winner is voided).
   Returns the student id drawn, or null. */
function pc_draw_breakthrough($pdo, $class, $w) {
  $q = function ($sql, $args) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchAll(); };
  if ($q("SELECT 1 FROM stars WHERE class_code=? AND week_start=? AND kind='B' AND voided_at IS NULL", [$class, $w])) return null;   // already drawn
  $prevW = date('Y-m-d', strtotime($w . ' -7 days'));
  $earners = array_map('intval', array_column($q("SELECT student_id FROM stars WHERE class_code=? AND week_start=? AND kind='W'", [$class, $w]), 'student_id'));
  $awarded = array_flip(array_map('intval', array_column($q("SELECT student_id FROM stars WHERE class_code=? AND week_start=? AND kind IN ('C','R') AND voided_at IS NULL", [$class, $w]), 'student_id')));
  $voided  = array_flip(array_map('intval', array_column($q("SELECT student_id FROM stars WHERE class_code=? AND week_start=? AND kind='B' AND voided_at IS NOT NULL", [$class, $w]), 'student_id')));
  $lastB   = array_flip(array_map('intval', array_column($q("SELECT student_id FROM stars WHERE class_code=? AND week_start=? AND kind='B' AND voided_at IS NULL", [$class, $prevW]), 'student_id')));
  $everB   = array_flip(array_map('intval', array_column($q("SELECT student_id FROM stars WHERE class_code=? AND week_start<? AND kind='B' AND voided_at IS NULL", [$class, $w]), 'student_id')));
  $before = []; foreach ($q("SELECT student_id, COUNT(*) n FROM stars WHERE class_code=? AND week_start<? AND voided_at IS NULL GROUP BY student_id", [$class, $w]) as $r) $before[(int)$r['student_id']] = (int)$r['n'];
  $cand = array_values(array_filter($earners, function ($id) use ($awarded, $voided, $lastB, $before) {
    return !isset($awarded[$id]) && !isset($voided[$id]) && !isset($lastB[$id]) && ($before[$id] ?? 0) <= PC_BT_MAX_STARS; }));
  if (!$cand) return null;
  $fresh = array_values(array_filter($cand, function ($id) use ($everB) { return !isset($everB[$id]); }));
  $pool = $fresh ?: $cand;   // everyone in the draw has won once: open to all of them again
  $win = $pool[random_int(0, count($pool) - 1)];
  $pdo->prepare("INSERT IGNORE INTO stars (student_id, class_code, week_start, kind) VALUES (?,?,?,'B')")->execute([$win, $class, $w]);
  return $win;
}
/* The sentence sets a student can see: set 1, and each next live set once she has
   mastered PC_SET_UNLOCK_PCT % of the one before (mastered under the new rules). */
function pc_student_sets($pdo, $c) {
  $live = pc_sets_live($pdo);
  $per = [];
  foreach (pc_sentences($pdo) as $id => $r) {
    if ((int)$r['active'] !== 1) continue;
    $n = (int)($r['set_no'] ?? 1); if ($n > $live) continue;
    if (!isset($per[$n])) $per[$n] = ['set' => $n, 'total' => 0, 'mastered' => 0];
    $per[$n]['total']++;
    if (isset($c['mastered'][$id])) $per[$n]['mastered']++;
  }
  ksort($per);
  $open = 1;
  foreach ($per as $n => &$s) {
    $s['need'] = (int)ceil($s['total'] * PC_SET_UNLOCK_PCT / 100);
    if ($n === $open && $s['mastered'] >= $s['need'] && isset($per[$n + 1])) $open = $n + 1;
  }
  unset($s);
  return ['open' => $open, 'live' => $live, 'pct' => PC_SET_UNLOCK_PCT, 'sets' => array_values($per)];
}

/* One student's stars for the app and the student page. */
function pc_student_stars($pdo, $sid, $c, $today) {
  $start = pc_stars_start($pdo);
  $out = ['on'=>$today >= $start, 'start'=>$start, 'total'=>0, 'due'=>0, 'band'=>'', 'week_days'=>0, 'need'=>PC_STAR_DAYS, 'awards'=>[]];
  if (!$sid) return $out;
  $st = $pdo->prepare("SELECT kind, week_start, handed_at FROM stars WHERE student_id=? AND voided_at IS NULL ORDER BY week_start");
  $st->execute([$sid]);
  foreach ($st->fetchAll() as $r) {
    $out['total']++; if ($r['handed_at'] === null) $out['due']++;
    if ($r['kind'] !== 'W') $out['awards'][] = ['kind'=>$r['kind'], 'name'=>PC_AWARDS[$r['kind']] ?? $r['kind'], 'week_start'=>$r['week_start']];
  }
  $out['band'] = pc_band($out['total']);
  $ws = date('Y-m-d', strtotime($today . ' -' . ((int)date('N', strtotime($today)) - 1) . ' days'));
  foreach (($c['practiceDay'] ?? []) as $d => $p) if ($p > 0 && $d >= $ws && $d <= $today) $out['week_days']++;
  return $out;
}

/* ---------------- Students tiles: colour from the last 7 days ---------------- */
const PC_TILE_GREEN_DAYS = 3;     // days practised in the last 7 for green
const PC_TILE_GREEN_AVG  = 6.5;   // average score (out of 10) for green
const PC_TILE_RED_AVG    = 5.0;   // average below this is red

/* A student's colour on the backend's Students tiles (and the data API), from the last
   7 days (today and the 6 days before). $r needs total (readings ever), days7 (days
   practised in the last 7) and avg7 (average overall score in the last 7 days, or null).
   Returns [colour, short line]: grey = never practised; red = no reading in 7 days or
   average below PC_TILE_RED_AVG; green = PC_TILE_GREEN_DAYS+ days and average
   PC_TILE_GREEN_AVG+; amber = everything else. */
function pc_tile_status($r) {
  $days = (int)$r['days7']; $avg = $r['avg7'] !== null ? (float)$r['avg7'] : null;
  if ((int)$r['total'] === 0) return ['grey', 'Not started'];
  if ($days === 0) return ['red', 'Not practised in 7 days'];
  $line = $days . ' day' . ($days === 1 ? '' : 's') . ($avg !== null ? ' · avg ' . number_format($avg, 1) : '');
  if ($avg !== null && $avg < PC_TILE_RED_AVG) return ['red', $line];
  if ($days >= PC_TILE_GREEN_DAYS && $avg !== null && $avg >= PC_TILE_GREEN_AVG) return ['green', $line];
  return ['amber', $line];
}
