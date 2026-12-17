<?php
/**
 * English Buddy - AI usage and spending limits (shared by score_gemini.php and score.php).
 * ---------------------------------------------------------------------------
 * Before a paid AI check, pc_ai_gate() says whether it may run:
 *   - AI checks switched off in the backend            -> 'paused'
 *   - this month's cost has reached the monthly limit  -> 'budget'
 *   - this student used today's AI checks              -> 'student_daily' (only checks that worked count)
 *   - new points rules: today's passes are all earned  -> 'passes_done'
 *   - Google/Azure itself said "too many" a moment ago -> 'provider_limit'
 * Which AI does the checking (Google Gemini or Microsoft Azure) is one switch on
 * the AI usage page: pc_ai_engine(). Both score endpoints hand over to the right one.
 * When blocked, the app quietly shows the free phone score instead.
 * Every check is recorded with pc_ai_log() for the backend's AI usage page.
 * If the database is not set up, nothing is limited or recorded.
 * ---------------------------------------------------------------------------
 */
function pc_ai_db() {
  static $pdo = false;
  if ($pdo !== false) return $pdo;
  $pdo = null;
  try { require_once __DIR__ . '/db.php'; $pdo = pc_pdo(); } catch (Throwable $e) { $pdo = null; }
  return $pdo;
}
function pc_ai_settings($pdo) {
  return ['enabled'       => pc_setting($pdo, 'ai_enabled', '1') === '1',
          'monthly_limit' => max(0, (float)pc_setting($pdo, 'ai_monthly_limit', '5')),    // USD; 0 = no limit
          'student_daily' => max(0, (int)pc_setting($pdo, 'ai_student_daily', '0')),      // checks; 0 = no limit
          'engine'        => pc_ai_engine($pdo)];
}
/* 'gemini' (Google, the default) or 'azure' (Microsoft). */
function pc_ai_engine($pdo) {
  if (!$pdo) return 'gemini';
  try { return pc_setting($pdo, 'ai_engine', 'gemini') === 'azure' ? 'azure' : 'gemini'; } catch (Throwable $e) { return 'gemini'; }
}
/* Used at the top of score_gemini.php / score.php: if the backend switch names the other
   engine, returns that file to run instead (a page left open on a phone may still call the
   old one), else null. The caller does the require at top level so its variables stay global. */
function pc_ai_route($thisEngine) {
  if (defined('PC_AI_ROUTED')) return null;
  define('PC_AI_ROUTED', 1);
  if (pc_ai_is_test($thisEngine)) return null;   // an engine test from the Developer tab runs on the engine it names
  $want = pc_ai_engine(pc_ai_db());
  return $want === $thisEngine ? null : __DIR__ . ($want === 'azure' ? '/score.php' : '/score_gemini.php');
}
/* ---------------- engine tests (backend Developer tab) ----------------
   The Developer tab makes a one-time key, then posts a sample recording to score.php or
   score_gemini.php with it. A valid key runs that engine even if it is not the chosen one,
   skips the limits (it is the check that the engine works again) and ends any rest.
   The key works once, for 2 minutes; only its SHA-256 is stored. */
function pc_ai_test_start($pdo, $engine) {
  $tok = bin2hex(random_bytes(16));
  pc_set_setting($pdo, 'ai_test_key', $engine . '|' . hash('sha256', $tok) . '|' . (time() + 120));
  return $tok;
}
function pc_ai_is_test($engine) {
  static $seen = [];
  if (array_key_exists($engine, $seen)) return $seen[$engine];
  $tok = (string)($_POST['dev_test'] ?? '');
  $pdo = $tok !== '' ? pc_ai_db() : null;
  if (!$pdo) return $seen[$engine] = false;
  $v = explode('|', (string)pc_setting($pdo, 'ai_test_key', ''));
  $ok = count($v) === 3 && $v[0] === $engine && hash_equals($v[1], hash('sha256', $tok)) && (int)$v[2] >= time();
  if ($ok) pc_set_setting($pdo, 'ai_test_key', '');   // single use
  return $seen[$engine] = $ok;
}

/* Google/Azure answered "too many requests / quota used up": stop sending checks to that
   engine for a while, so students get quiet phone scores instead of errors. */
function pc_ai_provider_pause($pdo, $engine, $seconds) {
  if (!$pdo) return;
  $seconds = max(60, min(6 * 3600, (int)$seconds));
  try { pc_set_setting($pdo, 'ai_rest_until_' . $engine, (string)(time() + $seconds)); } catch (Throwable $e) {}
}
function pc_ai_resting_until($pdo, $engine) {
  $t = (int)pc_setting($pdo, 'ai_rest_until_' . $engine, '0');
  return $t > time() ? $t : 0;
}
function pc_ai_month_cost($pdo) {
  return (float)$pdo->query("SELECT COALESCE(SUM(cost_usd),0) FROM ai_calls WHERE created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetchColumn();
}
/* null = allowed; otherwise the reason code. */
function pc_ai_gate($pdo, $class, $roll, $engine = null) {
  $s = pc_ai_settings($pdo);
  if (!$s['enabled']) return 'paused';
  if ($engine !== null && pc_ai_resting_until($pdo, $engine)) return 'provider_limit';
  if ($s['monthly_limit'] > 0 && pc_ai_month_cost($pdo) >= $s['monthly_limit']) return 'budget';
  if ($s['student_daily'] > 0 && $class !== '' && $roll !== '') {
    // only checks that worked count: one that failed at Google/Azure does not use up the student's day
    $st = $pdo->prepare("SELECT COUNT(*) FROM ai_calls WHERE class_code=? AND roll_no=? AND ok=1 AND created_at >= CURDATE()");
    $st->execute([$class, $roll]);
    if ((int)$st->fetchColumn() >= $s['student_daily']) return 'student_daily';
  }
  if ($class !== '' && $roll !== '' && pc_ai_passes_done($pdo, $class, $roll)) return 'passes_done';
  return null;
}
/* New points rules (points_lib.php): once a student has earned today's passes, further AI
   checks cannot earn anything, so they are not sent. False under the old rules. */
function pc_ai_passes_done($pdo, $class, $roll) {
  try {
    require_once __DIR__ . '/points_lib.php';
    pc_points_init($pdo);
    if (!pc_v2_on()) return false;
    $st = $pdo->prepare("SELECT a.id, a.phrase_idx, a.overall, a.duration_s, a.engine, a.created_at
                         FROM attempts a JOIN students s ON s.id = a.student_id
                         WHERE s.class_code=? AND s.roll_no=? AND a.created_at >= ? ORDER BY a.created_at, a.id");
    $st->execute([$class, $roll, pc_v2_start()]);
    $c = pc_compute($st->fetchAll(), 2);
    return (int)($c['passDay'][date('Y-m-d')] ?? 0) >= PC_V2_PASSES_PER_DAY;
  } catch (Throwable $e) { return false; }   // never block scoring because of this
}
/* $GLOBALS['AI_HTTP'] (the provider's HTTP code) and $GLOBALS['AI_T0'] (microtime before the
   call) are set by the score endpoints around the provider call; both are optional. */
function pc_ai_log($pdo, $engine, $class, $roll, $ok, $cost, $audioSec, $tin, $tout, $error = null) {
  if (!$pdo) return;
  $http = isset($GLOBALS['AI_HTTP']) ? (int)$GLOBALS['AI_HTTP'] : null;
  $ms   = isset($GLOBALS['AI_T0']) ? (int)round((microtime(true) - $GLOBALS['AI_T0']) * 1000) : null;
  try {
    $pdo->prepare("INSERT INTO ai_calls (engine, class_code, roll_no, ok, http_status, ms, audio_seconds, tokens_in, tokens_out, cost_usd, error) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$engine, $class !== '' ? $class : null, $roll !== '' ? $roll : null, $ok ? 1 : 0, $http ?: null, $ms,
                   $audioSec !== null ? round($audioSec, 2) : null, $tin, $tout, round((float)$cost, 6), $error !== null ? mb_substr($error, 0, 200) : null]);
  } catch (Throwable $e) { /* recording must never break scoring */ }
  if ($ok && $engine !== '' && pc_ai_is_test($engine)) pc_set_setting($pdo, 'ai_rest_until_' . $engine, '0');   // a passed test ends a rest
}
/* Reply that tells the app to fall back to the phone score without an error box. */
function pc_ai_blocked($reason) {
  http_response_code(429);
  echo json_encode(['error' => 'AI check not available (' . $reason . ')', 'fallback' => true, 'reason' => $reason]);
  exit;
}
