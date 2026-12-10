<?php
/**
 * English Buddy - student sign-in.
 * POST JSON { class_code, roll_no, password?, token? }
 *
 *  - With a password: checks it (capitals ignored). Right -> { ok:true, name, token }:
 *    the token keeps this phone signed in and goes with every later request.
 *    Wrong -> { ok:false, error:"wrong_password", tries_left }. After 5 wrong tries in a
 *    row -> { ok:false, error:"locked", wait_min } for 10 minutes.
 *  - Without a password (a phone that is already signed in, checking on start-up):
 *    { ok:true } if the token is still valid, or if passwords are not required yet;
 *    otherwise { ok:false, error:"password_needed" }.
 *  - Not on the class list (roster only on) -> { ok:false, error:"not_on_roster" }.
 * "Passwords required" is switched on in the backend (Students page).
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error'=>'POST only']); exit; }
$d = json_decode(file_get_contents('php://input'), true);
if (!is_array($d)) $d = [];
$code  = substr(trim((string)($d['class_code'] ?? '')), 0, 40);
$roll  = substr(trim((string)($d['roll_no'] ?? '')), 0, 40);
$pass  = substr(pc_norm_pw_raw($d['password'] ?? ''), 0, 40);
$token = (string)($d['token'] ?? '');
if ($code === '' || $roll === '') { http_response_code(400); echo json_encode(['error'=>'missing class_code / roll_no']); exit; }

function pc_norm_pw_raw($p) { return strtoupper(preg_replace('/\s+/', '', (string)$p)); }
function out($a) { echo json_encode($a); exit; }

try {
  require __DIR__ . '/db.php';
  $pdo = pc_pdo();
  $required = pc_passwords_required($pdo);
  $st = $pdo->prepare("SELECT id, class_code, roll_no, name, password, pw_fails, pw_locked_until,
                              (pw_locked_until IS NOT NULL AND pw_locked_until > NOW()) AS locked,
                              GREATEST(1, CEIL(TIMESTAMPDIFF(SECOND, NOW(), pw_locked_until) / 60)) AS wait_min
                       FROM students WHERE class_code=? AND roll_no=?");
  $st->execute([$code, $roll]);
  $s = $st->fetch();

  if (!$s) {
    if (pc_roster_only($pdo) || $required) out(['ok'=>false, 'error'=>'not_on_roster']);
    out(['ok'=>true, 'name'=>'', 'open'=>true]);   // open sign-in: anyone may practise
  }
  $who = ['name'=>(string)$s['name'], 'class_code'=>$s['class_code'], 'roll_no'=>$s['roll_no'], 'required'=>$required];

  // a password was typed: check it (also before passwords are required, so typos are caught)
  if ($pass !== '') {
    if ((int)$s['locked']) out(['ok'=>false, 'error'=>'locked', 'wait_min'=>(int)$s['wait_min']]);
    if ((string)$s['password'] === '') out(['ok'=>false, 'error'=>'no_password']);
    if (!hash_equals(strtoupper((string)$s['password']), $pass)) {
      $fails = (int)$s['pw_fails'] + 1;
      if ($fails >= PC_PW_MAX_FAILS) {
        $pdo->prepare("UPDATE students SET pw_fails=0, pw_locked_until=NOW() + INTERVAL " . PC_PW_LOCK_MIN . " MINUTE WHERE id=?")->execute([$s['id']]);
        out(['ok'=>false, 'error'=>'locked', 'wait_min'=>PC_PW_LOCK_MIN]);
      }
      $pdo->prepare("UPDATE students SET pw_fails=? WHERE id=?")->execute([$fails, $s['id']]);
      out(['ok'=>false, 'error'=>'wrong_password', 'tries_left'=>PC_PW_MAX_FAILS - $fails]);
    }
    $pdo->prepare("UPDATE students SET pw_fails=0, pw_locked_until=NULL WHERE id=?")->execute([$s['id']]);
    out(['ok'=>true, 'token'=>pc_new_session($pdo, (int)$s['id'])] + $who);
  }

  // no password: a phone checking it is still signed in
  if (pc_session_student($pdo, $s['class_code'], $s['roll_no'], $token)) out(['ok'=>true, 'signed_in'=>true] + $who);
  if ($required) out(['ok'=>false, 'error'=>'password_needed'] + $who);
  out(['ok'=>true] + $who);
} catch (Throwable $e) {
  http_response_code(500); echo json_encode(['error'=>'server: '.$e->getMessage()]);
}
