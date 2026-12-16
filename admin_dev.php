<?php
/**
 * English Buddy - backend: Developer tab (admin only).
 * ---------------------------------------------------------------------------
 * 1. System health: deployed version, PHP, database, India time, which keys are
 *    set in config.php (shown as yes/no only, never the keys) and the one-time
 *    set-up steps.
 * 2. Failed AI checks for one day (today unless another date is picked): engine,
 *    the provider's HTTP code, time taken, audio length, student and error.
 * 3. Engine tests: the server makes a sample sentence with the Azure Indian
 *    voice, sends it to score_gemini.php or score.php with a one-time key, and
 *    shows the result. No student audio. A passed test ends that engine's rest.
 * 4. Settings: every stored app setting, read-only.
 * 5. Data access key for data_api.php (read-only JSON for reports and
 *    assistants): create (shown once, only its SHA-256 is stored), turn off,
 *    and whether student passwords and private staff notes are included.
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
require __DIR__ . '/ai_lib.php';
$me  = pc_require_admin();
$pdo = pc_db();

const DEV_SAMPLE = 'Please confirm your availability for Thursday.';
const DEV_PAGE   = 50;

/* ---------------- engine test ---------------- */
function dev_base_url() {
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
  $port  = (int)($_SERVER['SERVER_PORT'] ?? 0);
  $host  = (string)($_SERVER['SERVER_NAME'] ?? 'localhost');
  $p     = ($port && $port !== 80 && $port !== 443) ? ':' . $port : '';
  $dir   = rtrim(str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'])), '/');
  return ($https ? 'https' : 'http') . '://' . $host . $p . $dir . '/';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'test') {
  pc_csrf_check();
  $engine = ($_POST['engine'] ?? '') === 'azure' ? 'azure' : 'gemini';
  $res = ['engine' => $engine, 'at' => date('j M, g:i:s a')];
  try {
    require __DIR__ . '/tts_lib.php';
    $t0 = microtime(true);
    $wav = pc_tts_wav(DEV_SAMPLE);
    $res['tts_ms'] = (int)round((microtime(true) - $t0) * 1000);
    $tmp = tempnam(sys_get_temp_dir(), 'ebtest');
    file_put_contents($tmp, $wav);
    $url = dev_base_url() . ($engine === 'azure' ? 'score.php' : 'score_gemini.php');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
      CURLOPT_POSTFIELDS => ['audio' => new CURLFile($tmp, 'audio/wav', 'take.wav'), 'reference' => DEV_SAMPLE, 'language' => 'en-IN',
                             'class_code' => 'TEST', 'roll_no' => '', 'dev_test' => pc_ai_test_start($pdo, $engine)]]);
    $t0 = microtime(true);
    $body = curl_exec($ch);
    $res['ms'] = (int)round((microtime(true) - $t0) * 1000);
    $res['http'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    @unlink($tmp);
    if ($body === false) throw new Exception('The server could not call itself at ' . $url . ' (' . $cerr . '). Some hosts block this; the engine itself may still be fine.');
    $j = json_decode($body, true);
    $res['json'] = is_array($j) ? $j : null;
    $res['raw'] = is_array($j) ? null : mb_substr((string)$body, 0, 400);
    $res['ok'] = $res['http'] === 200 && is_array($j) && isset($j['pronunciation']);
  } catch (Throwable $e) {
    $res['ok'] = false; $res['err'] = $e->getMessage();
  }
  $_SESSION['dev_test'] = $res;
  pc_redirect('admin_dev.php#tests');
}
$test = $_SESSION['dev_test'] ?? null; unset($_SESSION['dev_test']);

/* ---------------- 5. data access key (data_api.php) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['do'] ?? '', ['apikey', 'apioff', 'apiopts'], true)) {
  pc_csrf_check();
  $do = $_POST['do'];
  if ($do === 'apikey') {
    $key = bin2hex(random_bytes(24));                              // 48 characters
    pc_set_setting($pdo, 'data_api_key', hash('sha256', $key));    // only the fingerprint is kept
    pc_set_setting($pdo, 'data_api_key_made', date('Y-m-d H:i:s') . ' by ' . ($me['name'] ?: $me['username']));
    $_SESSION['dev_newkey'] = $key;                                // shown once, on the next page
  } elseif ($do === 'apioff') {
    pc_set_setting($pdo, 'data_api_key', '');
    pc_set_setting($pdo, 'data_api_key_made', '');
    pc_flash('Data access is off. The old key no longer works.');
  } else {
    pc_set_setting($pdo, 'data_api_passwords', !empty($_POST['passwords']) ? '1' : '0');
    pc_set_setting($pdo, 'data_api_notes', !empty($_POST['notes']) ? '1' : '0');
    pc_flash('Saved what the data key can read.');
  }
  pc_redirect('admin_dev.php#data');
}
$newKey = $_SESSION['dev_newkey'] ?? null; unset($_SESSION['dev_newkey']);
$apiOn = (string)pc_setting($pdo, 'data_api_key', '') !== '';
$apiMade = (string)pc_setting($pdo, 'data_api_key_made', '');
$apiPw = pc_setting($pdo, 'data_api_passwords', '0') === '1';
$apiNotes = pc_setting($pdo, 'data_api_notes', '0') === '1';
$apiUrl = dev_base_url() . 'data_api.php';

/* ---------------- 1. system health ---------------- */
$ver = null;
if (is_file(__DIR__ . '/version.txt')) {
  $parts = explode('|', trim((string)file_get_contents(__DIR__ . '/version.txt')), 3);
  if (count($parts) === 3) $ver = ['hash' => $parts[0], 'date' => $parts[1], 'msg' => $parts[2]];
}
$cfg = null;
if (is_file(__DIR__ . '/config.php')) $cfg = (function () { require __DIR__ . '/config.php'; return get_defined_vars(); })();
$keyState = function ($name, $env = null) use ($cfg) {
  $v = $cfg[$name] ?? null;
  if (($v === null || $v === '') && $env) $v = getenv($env) ?: null;
  if ($v === null || $v === '') return ['no', 'not set'];
  if (stripos((string)$v, 'PASTE_') === 0) return ['no', 'still the sample text'];
  return ['yes', 'set'];
};
$keys = [
  ['Database login', $keyState('DB_NAME')[0] === 'yes' && $keyState('DB_USER')[0] === 'yes' ? ['yes', 'set'] : ['no', 'not set'], 'DB_HOST / DB_NAME / DB_USER / DB_PASS'],
  ['Google Gemini key', $keyState('GEMINI_KEY', 'GEMINI_API_KEY'), '$GEMINI_KEY: Google scoring'],
  ['Azure Speech key', $keyState('AZURE_KEY', 'AZURE_SPEECH_KEY'), '$AZURE_KEY: Azure scoring, voice clips, engine tests'],
  ['Azure region', ($cfg['AZURE_REGION'] ?? getenv('AZURE_SPEECH_REGION')) ? ['yes', (string)($cfg['AZURE_REGION'] ?? getenv('AZURE_SPEECH_REGION'))] : ['no', 'not set'], '$AZURE_REGION (not secret, shown)'],
  ['Setup key', $keyState('TEACHER_KEY'), '$TEACHER_KEY: first admin set-up'],
  ['Voice generator secret', $keyState('GEN_SECRET'), '$GEN_SECRET: generate_audio.php (optional)'],
];
$gemModel = (string)($cfg['GEMINI_MODEL'] ?? '');

$dbNow = $pdo->query("SELECT NOW() n, @@session.time_zone tz, VERSION() v")->fetch();
$phpNow = date('Y-m-d H:i:s');
$skew = abs(strtotime($dbNow['n']) - strtotime($phpNow));
require_once __DIR__ . '/points_lib.php';
$weekStart = pc_week_start($pdo);
$steps = [
  ['Student password columns', pc_setting($pdo, 'schema_student_pw') === '1'],
  ['India time move (one-time)', pc_setting($pdo, 'tz_india') !== null && pc_setting($pdo, 'tz_india') !== ''],
  ['AI log: HTTP code and time columns', pc_setting($pdo, 'schema_ai_calls2') === '1'],
  ['Weekly winners saved up to last week', pc_setting($pdo, 'winners_saved_for', '') === $weekStart],
];
$uploads = __DIR__ . '/uploads';
$exts = ['curl', 'pdo_mysql', 'mbstring', 'json', 'openssl'];

/* ---------------- 2. failed AI checks, one day ---------------- */
$today = date('Y-m-d');
$day = (string)($_GET['day'] ?? '');
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]) || $day > $today) $day = $today;
$dayNext = date('Y-m-d', strtotime($day . ' +1 day'));
$dayPrev = date('Y-m-d', strtotime($day . ' -1 day'));
$page = max(1, (int)($_GET['page'] ?? 1));
$st = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(ok=0),0) bad FROM ai_calls WHERE created_at >= ? AND created_at < ?");
$st->execute([$day, $dayNext]); $dayCount = $st->fetch();
$logTotal = (int)$dayCount['bad'];
$pages = max(1, (int)ceil($logTotal / DEV_PAGE)); $page = min($page, $pages);
$st = $pdo->prepare("SELECT a.*, s.id sid, s.name FROM ai_calls a LEFT JOIN students s ON s.class_code=a.class_code AND s.roll_no=a.roll_no
                     WHERE a.ok=0 AND a.created_at >= ? AND a.created_at < ? ORDER BY a.created_at DESC, a.id DESC LIMIT " . DEV_PAGE . " OFFSET " . (($page - 1) * DEV_PAGE));
$st->execute([$day, $dayNext]); $log = $st->fetchAll();
$lq = function ($d, $pg = 1) use ($today) {
  $q = [];
  if ($d !== $today) $q['day'] = $d;
  if ($pg > 1) $q['page'] = $pg;
  return 'admin_dev.php' . ($q ? '?' . http_build_query($q) : '') . '#log';
};

/* ---------------- 4. settings ---------------- */
$settings = $pdo->query("SELECT k, v FROM app_settings WHERE k NOT IN ('ai_test_key', 'data_api_key') ORDER BY k")->fetchAll();
$about = [
  'ai_enabled' => 'AI checks on (1) or off (0)', 'data_api_key_made' => 'When the data access key was made, and by whom', 'data_api_passwords' => 'Data key includes student passwords (1 = yes)', 'data_api_notes' => 'Data key includes private staff notes (1 = yes)', 'ai_engine' => 'Pronunciation check engine', 'ai_monthly_limit' => 'Monthly AI limit, USD (0 = none)',
  'ai_student_daily' => 'AI checks per student per day (0 = none)', 'ai_rest_until_gemini' => 'Google resting until (time)', 'ai_rest_until_azure' => 'Azure resting until (time)',
  'student_passwords' => 'Passwords required (1 = yes)', 'roster_only' => 'Only students on the roster can sign in', 'tz_india' => 'India time move done',
  'schema_student_pw' => 'Set-up step done', 'schema_ai_calls2' => 'Set-up step done', 'winners_saved_for' => 'Weekly winners saved before this week',
];

function yn($ok, $yes = 'yes', $no = 'no') { return '<span class="yn ' . ($ok ? 'y' : 'n') . '">' . ($ok ? '✓ ' . h($yes) : '✗ ' . h($no)) . '</span>'; }
function money($v) { $v = (float)$v; return $v == 0 ? '$0' : '$' . number_format($v, $v < 0.01 ? 5 : 4); }

pc_page_start('Developer', 'dev', $me);
?>
<style>
  .yn{ font-weight:600; white-space:nowrap; } .yn.y{ color:var(--good); } .yn.n{ color:var(--crit); }
  .kv{ display:grid; grid-template-columns:minmax(150px,240px) 1fr; gap:6px 14px; font-size:14px; }
  .kv dt{ color:var(--muted); } .kv dd{ margin:0; min-width:0; word-break:break-word; }
  .mono{ font-family:var(--mono); font-size:12.5px; }
  .filters{ display:flex; flex-wrap:wrap; gap:6px; margin-bottom:12px; }
  .filters a{ border:1px solid var(--line); border-radius:999px; padding:5px 11px; font-size:13px; text-decoration:none; color:var(--ink); }
  .filters input[type=date]{ border:1px solid var(--line); border-radius:8px; padding:4px 8px; font:inherit; font-size:13px; }
  .filters{ align-items:center; }
  .filters a.on{ background:var(--ink); color:#fff; border-color:var(--ink); }
  .bad{ color:var(--crit); font-weight:600; }
  .err-t{ font-family:var(--mono); font-size:12px; color:var(--crit); word-break:break-word; }
  .tres{ border:1px solid var(--line); border-radius:var(--r-sm); padding:12px 14px; margin-top:12px; background:var(--ground); }
  .tres.ok{ border-color:var(--good); background:var(--good-soft); } .tres.fail{ border-color:var(--crit); background:var(--crit-soft); }
  .pager{ display:flex; gap:8px; align-items:center; margin-top:12px; font-size:13px; }
  @media (max-width:640px){ .kv{ grid-template-columns:1fr; gap:2px; } .kv dd{ margin-bottom:8px; } }
</style>
<div class="stack">

  <div class="card">
    <div class="section-t">1 · System health</div>
    <dl class="kv">
      <dt>Deployed version</dt>
      <dd><?php if ($ver): ?><b class="mono"><?= h($ver['hash']) ?></b> · <?= h($ver['date']) ?><br><span class="hint"><?= h($ver['msg']) ?></span>
          <?php else: ?><span class="bad">Unknown.</span> <span class="hint">version.txt is written by each cPanel deploy (see .cpanel.yml). Deploy once to see it.</span><?php endif; ?></dd>
      <dt>PHP</dt><dd><?= h(PHP_VERSION) ?> · <?php foreach ($exts as $x) echo yn(extension_loaded($x), $x, $x . ' missing') . ' '; ?></dd>
      <dt>Upload limits</dt><dd class="mono">upload_max_filesize <?= h(ini_get('upload_max_filesize')) ?> · post_max_size <?= h(ini_get('post_max_size')) ?> · max_execution_time <?= h(ini_get('max_execution_time')) ?>s</dd>
      <dt>Database</dt><dd><?= yn(true, 'connected') ?> · <?= h($dbNow['v']) ?></dd>
      <dt>India time</dt><dd>Web server <b><?= h($phpNow) ?></b> (<?= h(date_default_timezone_get()) ?>) · database <b><?= h($dbNow['n']) ?></b> (<?= h($dbNow['tz']) ?>) · <?= yn($skew < 120, 'in step', 'differ by ' . round($skew / 60) . ' min') ?></dd>
      <dt>uploads folder</dt><dd><?= is_dir($uploads) ? yn(is_writable($uploads), 'writable', 'not writable') : '<span class="hint">not created yet (made on first voice clip or gift picture)</span>' ?></dd>
    </dl>

    <div class="section-t" style="margin-top:18px">Keys in config.php (yes / no only, the keys are never shown)</div>
    <table class="list cards"><tbody>
      <?php foreach ($keys as [$label, $state, $note]): ?>
        <tr><td><b><?= h($label) ?></b><div class="sub"><?= h($note) ?></div></td><td data-l=""><?= $state[0] === 'yes' ? yn(true, $state[1]) : yn(false, '', $state[1]) ?></td></tr>
      <?php endforeach; ?>
      <tr><td><b>Gemini model</b><div class="sub">score_gemini.php default unless $GEMINI_MODEL is set</div></td><td class="mono"><?= h($gemModel !== '' ? $gemModel . ' (from config.php)' : 'default') ?></td></tr>
    </tbody></table>

    <div class="section-t" style="margin-top:18px">One-time set-up steps (run automatically)</div>
    <table class="list cards"><tbody>
      <?php foreach ($steps as [$label, $done]): ?><tr><td><?= h($label) ?></td><td data-l=""><?= yn($done, 'done', 'not yet') ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </div>

  <div class="card" id="log">
    <div class="section-t">2 · Failed AI checks · <?= h($day === $today ? 'today' : date('D j M Y', strtotime($day))) ?></div>
    <form class="filters" method="get" action="admin_dev.php#log">
      <a href="<?= h($lq($dayPrev)) ?>">← Previous day</a>
      <input type="date" name="day" value="<?= h($day) ?>" max="<?= h($today) ?>" aria-label="Date">
      <button class="btn sm" type="submit">Show</button>
      <?php if ($day !== $today): ?><a href="<?= h($lq($dayNext)) ?>">Next day →</a><a href="<?= h($lq($today)) ?>">Today</a><?php endif; ?>
    </form>
    <p class="hint"><b><?= number_format($logTotal) ?></b> failed of <?= number_format((int)$dayCount['n']) ?> AI check<?= (int)$dayCount['n'] === 1 ? '' : 's' ?> on this day.</p>
    <?php if ($log): ?>
    <table class="list cards"><thead><tr><th>Time</th><th>Engine</th><th class="num">HTTP</th><th class="num">Took</th><th class="num">Audio</th><th>Student</th><th>Error</th></tr></thead><tbody>
      <?php foreach ($log as $r): ?>
        <tr>
          <td class="num"><b><?= h(date('g:i:s a', strtotime($r['created_at']))) ?></b></td>
          <td data-l="Engine"><?= $r['engine'] === 'azure' ? 'Azure' : 'Google' ?></td>
          <td class="num" data-l="HTTP"><?= $r['http_status'] !== null ? (int)$r['http_status'] : '–' ?></td>
          <td class="num" data-l="Took"><?= $r['ms'] !== null ? number_format((int)$r['ms']) . ' ms' : '–' ?></td>
          <td class="num" data-l="Audio"><?= $r['audio_seconds'] !== null ? h($r['audio_seconds']) . ' s' : '–' ?></td>
          <td data-l="Student"><?php if ($r['class_code'] === 'TEST'): ?><span class="pill brand">engine test</span>
              <?php elseif ($r['sid']): ?><a href="admin_student.php?id=<?= (int)$r['sid'] ?>"><?= h($r['name'] ?: 'Roll ' . $r['roll_no']) ?></a> <span class="sub"><?= h($r['class_code'] . ' #' . $r['roll_no']) ?></span>
              <?php else: ?><?= h(($r['class_code'] ?: '–') . ' #' . ($r['roll_no'] ?: '–')) ?><?php endif; ?></td>
          <td class="err-t"><?= h((string)$r['error']) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php if ($pages > 1): ?>
    <div class="pager">
      <?php if ($page > 1): ?><a class="btn sm" href="<?= h($lq($day, $page - 1)) ?>">← Newer</a><?php endif; ?>
      <span class="hint">Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?><a class="btn sm" href="<?= h($lq($day, $page + 1)) ?>">Older →</a><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <p class="hint" style="margin-top:8px">HTTP is the code the AI provider answered with (429 = too many / quota, 402 = billing, 401/403 = key or region, – = no answer, e.g. could not reach it). Took is how long the server waited. Failures recorded before 12 Dec 2026 have no HTTP code or time.</p>
  </div>

  <div class="card" id="tests">
    <div class="section-t">3 · Engine tests</div>
    <p class="hint" style="margin-top:0">The server makes the sentence "<?= h(DEV_SAMPLE) ?>" with the Azure Indian voice, sends it to the engine for a real pronunciation check and shows the answer. No student audio is used. It works even when that engine is not the chosen one, is resting or AI is switched off, and a passed test ends any rest. Each test is a real AI check: it costs a fraction of a cent (or a few seconds of Azure F0's free hours) and is listed in the log as "engine test".</p>
    <div class="row">
      <form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="test"><input type="hidden" name="engine" value="gemini"><button class="btn" type="submit">Test Google (Gemini)</button></form>
      <form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="test"><input type="hidden" name="engine" value="azure"><button class="btn" type="submit">Test Microsoft Azure</button></form>
    </div>
    <?php if ($test): $j = $test['json'] ?? null; ?>
      <div class="tres <?= !empty($test['ok']) ? 'ok' : 'fail' ?>">
        <b><?= $test['engine'] === 'azure' ? 'Microsoft Azure' : 'Google (Gemini)' ?>: <?= !empty($test['ok']) ? 'working ✓' : 'not working ✗' ?></b>
        <span class="hint"> · <?= h($test['at']) ?></span>
        <?php if (!empty($test['err'])): ?>
          <p class="err-t"><?= h($test['err']) ?></p>
        <?php else: ?>
          <p class="hint" style="margin:6px 0">Sample voice made in <?= (int)($test['tts_ms'] ?? 0) ?> ms · check answered HTTP <?= (int)$test['http'] ?> in <?= number_format((int)$test['ms']) ?> ms<?= $j && isset($j['_engine']) ? ' · scored by ' . h($j['_engine']) : '' ?><?= $j && isset($j['_costUsd']) ? ' · cost ' . money($j['_costUsd']) : '' ?></p>
          <?php if (!empty($test['ok'])): ?>
            <p style="margin:4px 0">Pronunciation <b><?= h(round($j['pronunciation'])) ?></b> · completeness <b><?= h(round($j['completeness'])) ?></b> · fluency <b><?= h(round($j['fluency'])) ?></b> (out of 100)</p>
            <?php if (!empty($j['words'])): ?><p class="mono" style="margin:4px 0"><?php foreach ($j['words'] as $wd) echo h($wd['word']) . ' ' . (int)round($wd['accuracy']) . ($wd['errorType'] !== 'None' ? ' (' . h($wd['errorType']) . ')' : '') . ' · '; ?></p><?php endif; ?>
          <?php elseif ($j): ?>
            <p class="err-t"><?= h(($j['error'] ?? 'no score') . (isset($j['reason']) ? ' [' . $j['reason'] . ']' : '')) ?></p>
          <?php else: ?>
            <p class="err-t"><?= h((string)($test['raw'] ?? '')) ?></p>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="section-t">4 · Settings (read-only; change them on their own pages)</div>
    <table class="list cards"><thead><tr><th>Setting</th><th>Value</th><th>Meaning</th></tr></thead><tbody>
      <?php foreach ($settings as $s): $v = (string)$s['v']; ?>
        <tr><td class="mono"><b><?= h($s['k']) ?></b></td>
            <td class="mono" data-l="Value"><?= h(mb_strimwidth($v, 0, 120, '…')) ?><?php if (strpos($s['k'], 'ai_rest_until_') === 0 && (int)$v > 0): ?> <span class="hint">(<?= h(date('j M, g:i a', (int)$v)) ?><?= (int)$v > time() ? ', resting' : ', over' ?>)</span><?php endif; ?></td>
            <td class="hint" data-l=""><?= h($about[$s['k']] ?? '') ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  </div>

  <div class="card" id="data">
    <div class="section-t">5 · Data access key (read-only)</div>
    <p class="hint" style="margin-top:0">For reports and assistants that cannot sign in here: <span class="mono"><?= h($apiUrl) ?></span> returns the app's data as JSON (leaderboards, weekly winners, students, readings, AI checks, any table). It only reads: the database connection is read-only and nothing is ever changed. Never included: staff password hashes, sign-in tokens, the engine-test key.</p>
    <?php if ($newKey): ?>
      <div class="flash ok" style="margin:10px 0">
        <b>Your new key, shown only this once.</b> Copy it now and keep it somewhere safe; it cannot be shown again (only a fingerprint is stored). Anyone with it can read all the data below.
        <div class="mono" style="margin:8px 0;font-size:15px;word-break:break-all;user-select:all"><?= h($newKey) ?></div>
        Use it as <span class="mono">?key=…</span> on the address, or send it in a header: <span class="mono">X-Api-Key</span> or <span class="mono">Authorization: Bearer</span>. A header is safer: addresses can end up in server logs.
      </div>
    <?php endif; ?>
    <table class="list cards"><tbody>
      <tr><td><b>Status</b></td><td data-l=""><?= $apiOn ? yn(true, 'on' . ($apiMade !== '' ? ' · key made ' . $apiMade : '')) : yn(false, '', 'off (no key)') ?></td></tr>
    </tbody></table>
    <div class="row" style="margin-top:10px">
      <form method="post" class="inline" onsubmit="return confirm(<?= h(json_encode($apiOn ? 'Make a new key? The old key stops working at once.' : 'Make a data access key? Anyone who has it can read all the app data.')) ?>)"><?= pc_csrf_field() ?><input type="hidden" name="do" value="apikey"><button class="btn primary" type="submit"><?= $apiOn ? 'Make a new key' : 'Make a key' ?></button></form>
      <?php if ($apiOn): ?><form method="post" class="inline" onsubmit="return confirm('Turn data access off? The key stops working at once.')"><?= pc_csrf_field() ?><input type="hidden" name="do" value="apioff"><button class="btn danger" type="submit">Turn off</button></form><?php endif; ?>
    </div>
    <form method="post" style="margin-top:14px">
      <?= pc_csrf_field() ?><input type="hidden" name="do" value="apiopts">
      <div class="section-t">Also include (off unless you tick)</div>
      <label style="display:block;margin:6px 0"><input type="checkbox" name="passwords" value="1"<?= $apiPw ? ' checked' : '' ?>> Student passwords (the 6-character sign-in passwords)</label>
      <label style="display:block;margin:6px 0"><input type="checkbox" name="notes" value="1"<?= $apiNotes ? ' checked' : '' ?>> Private staff notes on students</label>
      <button class="btn" type="submit">Save</button>
    </form>
    <p class="hint" style="margin-top:10px">Try: <span class="mono">data_api.php?r=leaderboard&amp;class=MJC&amp;period=week</span> · <span class="mono">?r=winners</span> · <span class="mono">?r=leaderboard&amp;period=all</span> · <span class="mono">?r=help</span> lists everything.</p>
  </div>
</div>
<?php pc_page_end();
