<?php
/**
 * English Buddy - scratch-card rewards (in-app rewards only).
 * ---------------------------------------------------------------------------
 * POST JSON  { class_code, roll_no, token, action: "status" | "scratch" | "leaderboard", card_no? }
 * "leaderboard": the student's own class, this week and all time (points_lib.php),
 *   plus last week's saved top 3 (last_week: { week_start, rows } or null).
 * The status also carries the student's own progress (streak, last 7 days).
 *
 * Points and card unlocks are worked out HERE, from the attempts log.php saved,
 * so they can't be changed from the phone. The app only displays the result.
 *
 * From 21 Dec 2026 (PC_V2_START in points_lib.php) the NEW rules apply and points restart:
 *   10 for a day with 3 different sentences read, 20 to pass a sentence on the AI check
 *   (8+), 30 more to master it on another day; at most 5 passes a day. Scratch cards are
 *   retired. Everything below describes the OLD rules, kept for readings before that date.
 *
 * Points
 *   Practice  : each attempt earns its score rounded (under 3 earns 1).
 *               Per day only the best 2 tries of each sentence count, at most
 *               30 tries a day, and at most 60 practice points a day.
 *               Silent / too-short takes earn nothing.
 *   Improvement: beating your own best on a sentence earns 10 points per point
 *               gained (5.2 -> 6.8 = +16). Scoring 8+ on the same sentence on
 *               2 different days "masters" it: +20 once. No daily limit, so
 *               improving is the only way past the practice cap.
 *
 * One goal: a card unlocks as soon as the points reach 100, 250, 450, 700,
 * 1000, then every +350. A full bar always means a card.
 * ---------------------------------------------------------------------------
 */

header('Content-Type: application/json; charset=utf-8');
require __DIR__ . '/points_lib.php';   // the points rules, shared with the leaderboard
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error'=>'POST only']); exit; }

$d = json_decode(file_get_contents('php://input'), true);
if (!is_array($d)) { http_response_code(400); echo json_encode(['error'=>'bad json']); exit; }

$code = substr(trim((string)($d['class_code'] ?? '')), 0, 40);
$roll = substr(trim((string)($d['roll_no'] ?? '')), 0, 40);
if ($code === '' || $roll === '') { http_response_code(400); echo json_encode(['error'=>'missing class_code / roll_no']); exit; }
$action = (string)($d['action'] ?? 'status');

/* The points rules, gifts, progress and pronunciation-mastery helpers (pc_status and
   friends) live in points_lib.php, shared with the backend's student page. Gift steps,
   the daily practice cap, personal-best points and the mastery bonus are set in the
   backend (admin_gifts.php). */

try {
  require __DIR__ . '/db.php';
  $pdo = pc_pdo();
  pc_points_init($pdo);   // points rules from the backend (points_lib.php)

  pc_require_student_session($pdo, $code, $roll, $d['token'] ?? '');   // passwords required: signed-in phones only
  pc_save_star_weeks($pdo);   // last week's stars and awards, saved once after Monday

  $st = $pdo->prepare("SELECT id, name FROM students WHERE class_code=? AND roll_no=?");
  $st->execute([$code, $roll]);
  $stu = $st->fetch();
  $sid = $stu ? (int)$stu['id'] : null;
  $name = $stu ? (string)$stu['name'] : '';

  if ($action === 'leaderboard') {
    // this student's own class only; students with no points are not listed (they still see their own place)
    if (!$sid) { echo json_encode(['ok'=>true, 'class'=>$code, 'week'=>['rows'=>[], 'me'=>null], 'all'=>['rows'=>[], 'me'=>null]]); exit; }
    $cls = $pdo->prepare("SELECT class_code FROM students WHERE id=?"); $cls->execute([$sid]); $cls = (string)$cls->fetchColumn();
    [$pts, $weekStart] = pc_class_points($pdo, $cls);
    $board = function ($key) use ($pts, $sid) {
      $rows = []; $me = null;
      foreach (pc_rank(array_values($pts), $key) as $r) {
        $isMe = $r['id'] === $sid;
        if ($isMe) $me = ['rank'=>$r['points'] > 0 ? $r['rank'] : null, 'points'=>$r['points']];
        if ($r['points'] <= 0) continue;
        $rows[] = ['rank'=>$r['rank'], 'name'=>$r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no'], 'roll'=>$r['roll_no'], 'points'=>$r['points'], 'me'=>$isMe];
      }
      return ['rows'=>$rows, 'me'=>$me];
    };
    pc_save_weekly_winners($pdo);   // last week's top 3, saved once after Monday
    $lastWeek = null;
    $lw = date('Y-m-d', strtotime($weekStart . ' -7 days'));
    $st = $pdo->prepare("SELECT rank_no, student_id, roll_no, name, points FROM weekly_winners WHERE class_code=? AND week_start=? ORDER BY rank_no, roll_no");
    $st->execute([$cls, $lw]);
    $wr = [];
    foreach ($st->fetchAll() as $r)
      $wr[] = ['rank'=>(int)$r['rank_no'], 'name'=>($r['name'] !== null && $r['name'] !== '') ? $r['name'] : 'Roll ' . $r['roll_no'], 'roll'=>$r['roll_no'], 'points'=>(int)$r['points'], 'me'=>(int)$r['student_id'] === $sid];
    // winners of weeks played under the old rules stay in the backend only (staff logins)
    if ($wr && (!pc_v2_on() || pc_week_mode($lw) === 2)) $lastWeek = ['week_start'=>$lw, 'rows'=>$wr];
    // last week's three awards (stars and awards, from stars_start)
    $lastAwards = null;
    if ($lw >= pc_stars_start($pdo)) {
      $st = $pdo->prepare("SELECT s.kind, s.student_id, st.roll_no, st.name FROM stars s JOIN students st ON st.id = s.student_id
                           WHERE s.class_code=? AND s.week_start=? AND s.kind IN ('C','R','B') AND s.voided_at IS NULL ORDER BY FIELD(s.kind,'C','R','B')");
      $st->execute([$cls, $lw]);
      $aw = [];
      foreach ($st->fetchAll() as $r) $aw[] = ['award'=>PC_AWARDS[$r['kind']], 'name'=>(string)$r['name'] !== '' ? $r['name'] : 'Roll ' . $r['roll_no'], 'me'=>(int)$r['student_id'] === $sid];
      $lastAwards = ['week_start'=>$lw, 'rows'=>$aw];
      $lastWeek = null;   // the awards replace last week's top 3
    }
    echo json_encode(['ok'=>true, 'class'=>$cls, 'week_start'=>$weekStart, 'week'=>$board('week'), 'all'=>$board('all'), 'last_week'=>$lastWeek, 'last_awards'=>$lastAwards]);
    exit;
  }

  if ($action === 'scratch') {
    if (pc_v2_on()) { echo json_encode(pc_status($pdo, $sid, $name)); exit; }   // scratch cards are retired under the new rules
    $no = (int)($d['card_no'] ?? 0);
    if (!$sid || $no < 1) { http_response_code(404); echo json_encode(['error'=>'no such card']); exit; }
    $chk = $pdo->prepare("SELECT card_no FROM rewards WHERE student_id=? AND card_no=?");
    $chk->execute([$sid, $no]);
    if (!$chk->fetch()) { http_response_code(404); echo json_encode(['error'=>'card not unlocked yet']); exit; }
    $pdo->prepare("UPDATE rewards SET scratched_at=NOW() WHERE student_id=? AND card_no=? AND scratched_at IS NULL")
        ->execute([$sid, $no]);
    $out = pc_status($pdo, $sid, $name);
    $k = $pdo->prepare("SELECT reward_key FROM rewards WHERE student_id=? AND card_no=?");
    $k->execute([$sid, $no]);
    $out['revealed'] = pc_card_view($pdo, $k->fetchColumn(), $no);
    echo json_encode($out);
    exit;
  }

  echo json_encode(pc_status($pdo, $sid, $name));
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error'=>'server: ' . $e->getMessage()]);
}
