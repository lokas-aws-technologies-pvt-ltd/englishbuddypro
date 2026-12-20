<?php
/**
 * English Buddy - backend: sentences (admin only).
 * ---------------------------------------------------------------------------
 * Add, edit, reorder, retire and restore practice sentences, each with a set
 * number, a level and up to five focus (hard) words with a short meaning. The app
 * loads the active sentences of the open sets from library.php in this order.
 * Sentence bank: sets of 25 are opened to students one at a time ("Open Set N");
 * each student then unlocks the next open set after mastering 80% of the one before.
 * Bulk import: paste rows copied from the review spreadsheet (with its header row)
 * or lines "set | situation | sentence | word=meaning; word=meaning".
 * Every sentence keeps a permanent number (students' scores refer to it), so
 * sentences are retired rather than deleted. Saving creates an Indian-English
 * voice clip (Azure "Neerja") when an Azure key is set; otherwise the app uses
 * the phone's own voice for that sentence.
 * ---------------------------------------------------------------------------
 */
require __DIR__ . '/admin_lib.php';
require __DIR__ . '/tts_lib.php';
$me  = pc_require_admin();
$pdo = pc_db();
pc_sentences($pdo);                          // loads the original 25 the first time

const LEVELS = ['Easy', 'Medium', 'Hard'];
const MAX_SET = 30;
function level_for_set($n) { return $n <= 3 ? 'Easy' : ($n <= 6 ? 'Medium' : 'Hard'); }
function wkey($s) { return preg_replace('/[^a-z]/', '', strtolower((string)$s)); }
function in_sentence($word, $text) {        // same matching the app uses to underline a hard word
  $k = wkey($word);
  if ($k === '') return false;
  foreach (preg_split('/\s+/', $text) as $tok) if (wkey($tok) === $k) return true;
  return false;
}
function renumber_sentences($pdo) {
  $ids = $pdo->query("SELECT id FROM sentences WHERE active=1 ORDER BY position, id")->fetchAll(PDO::FETCH_COLUMN);
  $u = $pdo->prepare("UPDATE sentences SET position=? WHERE id=?");
  foreach ($ids as $i => $id) $u->execute([$i + 1, $id]);
}
/* Read and check the form. Returns the clean row or throws. */
function sentence_from_post() {
  $text = trim(preg_replace('/\s+/', ' ', (string)($_POST['text'] ?? '')));
  $level = in_array($_POST['level'] ?? '', LEVELS, true) ? $_POST['level'] : 'Easy';
  $set = max(1, min(MAX_SET, (int)($_POST['set_no'] ?? 1)));
  $words = [];
  for ($k = 1; $k <= PC_MAX_FOCUS; $k++) $words[$k] = [(string)($_POST['word' . $k] ?? ''), (string)($_POST['meaning' . $k] ?? '')];
  return check_sentence($text, $level, $set, $words);
}
/* Check one sentence; $words = [k => [word, meaning]]. Returns the clean row or throws. */
function check_sentence($text, $level, $set, $words) {
  $text = trim(preg_replace('/\s+/', ' ', (string)$text));
  if (mb_strlen($text) < 3 || mb_strlen($text) > 300) throw new Exception('The sentence should be 3 to 300 characters.');
  $row = ['text' => $text, 'level' => $level, 'set_no' => $set];
  for ($k = 1; $k <= PC_MAX_FOCUS; $k++) {
    $w = trim((string)($words[$k][0] ?? '')); $m = trim((string)($words[$k][1] ?? ''));
    if ($w === '') { $row['word' . $k] = null; $row['meaning' . $k] = null; continue; }
    if (!in_sentence($w, $text)) throw new Exception('Focus word "' . $w . '" is not in the sentence. Type it exactly as it appears.');
    if ($m === '') throw new Exception('Add a short meaning for "' . $w . '". Students tap the word to see it.');
    $row['word' . $k] = mb_substr($w, 0, 40); $row['meaning' . $k] = mb_substr($m, 0, 160);
  }
  return $row;
}
/* Make voice clips; returns a short note for the message. */
function make_voice($pdo, $id, $row, $textChanged) {
  if (!pc_tts_ready()) {
    if ($textChanged) $pdo->prepare("UPDATE sentences SET audio=NULL WHERE id=?")->execute([$id]);
    return ' No Azure key in config.php, so the app will use the phone\'s voice for it.';
  }
  try {
    if ($textChanged) $pdo->prepare("UPDATE sentences SET audio=? WHERE id=?")->execute([pc_tts_sentence($id, $row['text']), $id]);
    for ($k = 1; $k <= PC_MAX_FOCUS; $k++) if (!empty($row['word' . $k])) pc_tts_word($row['word' . $k]);
    return ' Indian-voice audio is ready.';
  } catch (Exception $e) {
    if ($textChanged) $pdo->prepare("UPDATE sentences SET audio=NULL WHERE id=?")->execute([$id]);
    return ' The voice clip could not be made (' . $e->getMessage() . '), so the app will use the phone\'s voice.';
  }
}

const VOICE_BATCH = 15;
function insert_sentence($pdo, $row) {
  $pos = (int)$pdo->query("SELECT COALESCE(MAX(position),0)+1 FROM sentences WHERE active=1")->fetchColumn();
  $pdo->prepare("INSERT INTO sentences (position, set_no, text, level, word1, meaning1, word2, meaning2, word3, meaning3, word4, meaning4, word5, meaning5) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
      ->execute([$pos, $row['set_no'], $row['text'], $row['level'], $row['word1'], $row['meaning1'], $row['word2'], $row['meaning2'], $row['word3'], $row['meaning3'], $row['word4'], $row['meaning4'], $row['word5'], $row['meaning5']]);
  return (int)$pdo->lastInsertId();
}
/* Rows pasted from the review spreadsheet (tab-separated, with its header row: "Set",
   "Sentence", "Focus word 1", "Meaning 1" ...) or lines "set | situation | sentence |
   word=meaning; word=meaning". Returns [rows, errors]; nothing is imported if any line fails. */
function parse_import($text) {
  $lines = preg_split('/\r\n|\r|\n/', trim($text)); $rows = []; $errs = []; $map = null;
  foreach ($lines as $i => $line) {
    if (trim($line) === '') continue;
    $no = 'line ' . ($i + 1);
    try {
      if (strpos($line, "\t") !== false) {
        $c = array_map('trim', explode("\t", $line));
        if ($map === null) {   // the header row
          $map = [];
          foreach ($c as $j => $hd) {
            $hl = strtolower($hd);
            if ($hl === 'set') $map['set'] = $j; elseif ($hl === 'sentence') $map['text'] = $j;
            elseif (preg_match('/^focus word (\d)$/', $hl, $m)) $map['w' . $m[1]] = $j; elseif (preg_match('/^meaning (\d)$/', $hl, $m)) $map['m' . $m[1]] = $j;
          }
          if (!isset($map['set'], $map['text'])) throw new Exception('copy the header row too (it needs "Set" and "Sentence" columns)');
          continue;
        }
        $set = (int)($c[$map['set']] ?? 0); $t = $c[$map['text']] ?? ''; $words = [];
        for ($k = 1; $k <= PC_MAX_FOCUS; $k++) $words[$k] = [$c[$map['w' . $k] ?? -1] ?? '', $c[$map['m' . $k] ?? -1] ?? ''];
      } else {
        $c = array_map('trim', explode('|', $line));
        if (count($c) < 4) throw new Exception('expected: set | situation | sentence | word=meaning; word=meaning');
        $set = (int)$c[0]; $t = $c[2]; $words = []; $k = 0;
        foreach (array_filter(array_map('trim', explode(';', $c[3]))) as $wm) { $k++; $parts = array_map('trim', explode('=', $wm, 2)); $words[$k] = [$parts[0], $parts[1] ?? '']; }
        if ($k > PC_MAX_FOCUS) throw new Exception('more than ' . PC_MAX_FOCUS . ' focus words');
      }
      if ($set < 1 || $set > MAX_SET) throw new Exception('set number missing or not 1-' . MAX_SET);
      $rows[] = check_sentence($t, level_for_set($set), $set, $words);
    } catch (Exception $e) { $errs[] = $no . ': ' . $e->getMessage(); }
  }
  return [$rows, $errs];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  pc_csrf_check();
  $do = (string)($_POST['do'] ?? '');
  try {
    if ($do === 'add') {
      $row = sentence_from_post();
      $id = insert_sentence($pdo, $row);
      pc_flash('Added sentence #' . $id . '.' . make_voice($pdo, $id, $row, true));
    } elseif ($do === 'voice_all') {
      if (!pc_tts_ready()) throw new Exception('Add $AZURE_KEY and $AZURE_REGION to config.php first.');
      $made = 0; $failed = 0; $left = 0;
      foreach (pc_sentences($pdo) as $id => $r) {
        if ((int)$r['active'] !== 1) continue;
        $missing = !$r['audio'] || !is_file(__DIR__ . '/' . $r['audio']);
        foreach (pc_focus_words($r) as [$w]) if (!pc_word_audio($w)) $missing = true;
        if (!$missing) continue;
        if ($made + $failed >= VOICE_BATCH) { $left++; continue; }   // a few at a time, so the page does not time out
        try {
          if (!$r['audio'] || !is_file(__DIR__ . '/' . $r['audio'])) $pdo->prepare("UPDATE sentences SET audio=? WHERE id=?")->execute([pc_tts_sentence($id, $r['text']), $id]);
          foreach (pc_focus_words($r) as [$w]) pc_tts_word($w);
          $made++;
        } catch (Exception $e) { $failed++; $lastErr = $e->getMessage(); }
      }
      pc_flash($made || $failed ? "Voice clips made for $made sentence" . ($made === 1 ? '' : 's') . ($failed ? "; $failed failed (" . $lastErr . ')' : '') . '.' . ($left ? " $left more to go: press the button again." : '') : 'Every sentence already has its voice clips.', $failed ? 'err' : 'ok');
    } elseif ($do === 'sets_live') {
      $n = max(1, min(MAX_SET, (int)($_POST['n'] ?? 1)));
      $st = $pdo->prepare("SELECT COUNT(*) FROM sentences WHERE active=1 AND set_no=?"); $st->execute([$n]);
      if (!(int)$st->fetchColumn()) throw new Exception('Set ' . $n . ' has no sentences yet.');
      pc_set_setting($pdo, 'sets_live', (string)$n);
      pc_flash('Sets 1 to ' . $n . ' are open. Each student moves to the next set after mastering ' . PC_SET_UNLOCK_PCT . '% of the one before.');
    } elseif ($do === 'import') {
      [$rows, $errs] = parse_import((string)($_POST['rows'] ?? ''));
      if (!$rows && !$errs) throw new Exception('Nothing to import. Paste the rows first.');
      $have = []; foreach (pc_sentences($pdo) as $r) $have[mb_strtolower($r['text'])] = true;
      $added = 0; $skipped = 0; $sets = [];
      if (!$errs) {
        foreach ($rows as $row) {
          if (isset($have[mb_strtolower($row['text'])])) { $skipped++; continue; }
          insert_sentence($pdo, $row); $have[mb_strtolower($row['text'])] = true; $added++; $sets[$row['set_no']] = true;
        }
        ksort($sets);
        pc_flash("Imported $added sentence" . ($added === 1 ? '' : 's') . ($sets ? ' into set' . (count($sets) > 1 ? 's ' : ' ') . implode(', ', array_keys($sets)) : '') . ($skipped ? "; $skipped already here, skipped" : '') . '. Students do not see a set until you open it. Next: make the voice clips.');
      } else {
        pc_flash('Nothing imported. Fix these lines and paste again: ' . implode(' · ', array_slice($errs, 0, 6)) . (count($errs) > 6 ? ' · and ' . (count($errs) - 6) . ' more' : ''), 'err');
      }
    } else {
      $id = (int)($_POST['id'] ?? 0);
      $st = $pdo->prepare("SELECT * FROM sentences WHERE id=?"); $st->execute([$id]); $s = $st->fetch();
      if (!$s) throw new Exception('That sentence no longer exists.');
      if ($do === 'edit') {
        $row = sentence_from_post();
        $changed = $row['text'] !== $s['text'];
        $pdo->prepare("UPDATE sentences SET text=?, level=?, set_no=?, word1=?, meaning1=?, word2=?, meaning2=?, word3=?, meaning3=?, word4=?, meaning4=?, word5=?, meaning5=?, updated_at=NOW() WHERE id=?")
            ->execute([$row['text'], $row['level'], $row['set_no'], $row['word1'], $row['meaning1'], $row['word2'], $row['meaning2'], $row['word3'], $row['meaning3'], $row['word4'], $row['meaning4'], $row['word5'], $row['meaning5'], $id]);
        pc_flash('Saved sentence #' . $id . '.' . make_voice($pdo, $id, $row, $changed));
      } elseif ($do === 'voice') {
        $r = ['text' => $s['text']]; for ($k = 1; $k <= PC_MAX_FOCUS; $k++) $r['word' . $k] = $s['word' . $k] ?? null;
        pc_flash('Sentence #' . $id . ':' . make_voice($pdo, $id, $r, true), pc_tts_ready() ? 'ok' : 'err');
      } elseif ($do === 'up' || $do === 'down') {   // moves within its own set only
        renumber_sentences($pdo);
        $p = (int)$pdo->query("SELECT position FROM sentences WHERE id=" . $id)->fetchColumn();
        $q = $pdo->prepare("SELECT id, position FROM sentences WHERE active=1 AND set_no=? AND position " . ($do === 'up' ? '< ? ORDER BY position DESC' : '> ? ORDER BY position') . " LIMIT 1");
        $q->execute([(int)$s['set_no'], $p]);
        if ($other = $q->fetch()) {
          $pdo->prepare("UPDATE sentences SET position=? WHERE id=?")->execute([(int)$other['position'], $id]);
          $pdo->prepare("UPDATE sentences SET position=? WHERE id=?")->execute([$p, (int)$other['id']]);
        }
      } elseif ($do === 'retire') {
        if ((int)$pdo->query("SELECT COUNT(*) FROM sentences WHERE active=1")->fetchColumn() <= 1) throw new Exception('Keep at least one sentence.');
        $pdo->prepare("UPDATE sentences SET active=0 WHERE id=?")->execute([$id]);
        renumber_sentences($pdo);
        pc_flash('Retired sentence #' . $id . '. Students no longer see it; their past scores stay.');
      } elseif ($do === 'restore') {
        $pos = (int)$pdo->query("SELECT COALESCE(MAX(position),0)+1 FROM sentences WHERE active=1")->fetchColumn();
        $pdo->prepare("UPDATE sentences SET active=1, position=? WHERE id=?")->execute([$pos, $id]);
        pc_flash('Brought back sentence #' . $id . ' at the end of the list.');
      }
    }
  } catch (Exception $e) { pc_flash($e->getMessage(), 'err'); }
  $anchor = $do === 'add' ? '#add' : (isset($id) ? '#s' . (int)$id : '');
  pc_redirect('admin_sentences.php' . ($do === 'edit' && isset($e) ? '?edit=' . (int)$id : '') . $anchor);
}

/* ------------------------------ page ------------------------------ */
$all = pc_sentences($pdo);
$stats = [];
foreach ($pdo->query("SELECT phrase_idx, COUNT(*) n, ROUND(AVG(overall),1) avg FROM attempts WHERE phrase_idx IS NOT NULL GROUP BY phrase_idx") as $r) $stats[(int)$r['phrase_idx']] = $r;
$active = array_filter($all, function ($r) { return (int)$r['active'] === 1; });
$retired = array_filter($all, function ($r) { return (int)$r['active'] !== 1; });
$editId = (int)($_GET['edit'] ?? 0);
$tts = pc_tts_ready();
$missingVoice = 0;
foreach ($active as $r) if (!$r['audio'] || !is_file(__DIR__ . '/' . $r['audio'])) $missingVoice++;
$live = pc_sets_live($pdo);
$setInfo = [];
foreach ($active as $r) { $n = (int)$r['set_no']; if (!isset($setInfo[$n])) $setInfo[$n] = ['n' => 0, 'novoice' => 0]; $setInfo[$n]['n']++; if (!$r['audio'] || !is_file(__DIR__ . '/' . $r['audio'])) $setInfo[$n]['novoice']++; }
ksort($setInfo);
$bySet = [];
foreach ($active as $id => $r) $bySet[(int)$r['set_no']][$id] = $r;   // keeps the student order inside each set
ksort($bySet);

function sentence_form($r, $do, $id = 0) {
  $v = function ($k) use ($r) { return h($r[$k] ?? ''); };
  ob_start(); ?>
  <form method="post" class="stack" style="gap:10px">
    <?= pc_csrf_field() ?><input type="hidden" name="do" value="<?= $do ?>"><?php if ($id): ?><input type="hidden" name="id" value="<?= (int)$id ?>"><?php endif; ?>
    <div class="row">
      <div class="f" style="flex-basis:420px"><label class="fl">Sentence</label><input type="text" name="text" required maxlength="300" value="<?= $v('text') ?>" placeholder="e.g. Please share the agenda before the meeting."></div>
      <div class="f s" style="flex-basis:90px"><label class="fl">Set</label><input type="number" name="set_no" min="1" max="<?= MAX_SET ?>" value="<?= (int)($r['set_no'] ?? 1) ?>"></div>
      <div class="f s"><label class="fl">Level</label><select name="level"><?php foreach (LEVELS as $l): ?><option<?= ($r['level'] ?? 'Easy') === $l ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    </div>
    <?php for ($k = 1; $k <= PC_MAX_FOCUS; $k++): ?>
    <div class="row">
      <div class="f s" style="flex-basis:150px"><label class="fl">Focus word <?= $k ?></label><input type="text" name="word<?= $k ?>" maxlength="40" value="<?= $v('word' . $k) ?>"<?= $k === 1 ? ' placeholder="e.g. agenda"' : '' ?>></div>
      <div class="f"><label class="fl">Meaning <?= $k ?></label><input type="text" name="meaning<?= $k ?>" maxlength="160" value="<?= $v('meaning' . $k) ?>"<?= $k === 1 ? ' placeholder="e.g. a list of things to discuss"' : '' ?>></div>
    </div>
    <?php endfor; ?>
    <div class="row" style="justify-content:space-between;align-items:center">
      <span class="hint">Focus words must appear in the sentence; students tap them for the meaning and sound. Up to <?= PC_MAX_FOCUS ?>.</span>
      <div><button class="btn primary" type="submit"><?= $do === 'add' ? 'Add sentence' : 'Save' ?></button><?php if ($do === 'edit'): ?> <a class="btn" href="admin_sentences.php#s<?= (int)$id ?>">Cancel</a><?php endif; ?></div>
    </div>
  </form>
  <?php return ob_get_clean();
}

pc_page_start('Sentences', 'sentences', $me);
?>
<style>
  .stext{ font-size:15.5px; font-weight:600; }
  .swords{ font-size:13px; color:var(--muted); margin-top:3px; }
  .swords b{ color:var(--accent); font-weight:600; }
  .lvl{ font-size:11px; font-weight:700; letter-spacing:.06em; text-transform:uppercase; padding:2px 8px; border-radius:999px; border:1px solid; }
  .lvl.Easy{ color:var(--good); } .lvl.Medium{ color:var(--warn); } .lvl.Hard{ color:var(--crit); }
  .snum{ font-family:var(--mono); font-size:12px; color:var(--dim); white-space:nowrap; }
  audio.mini{ height:30px; width:150px; vertical-align:middle; }
  details.setgrp{ border-top:1px solid var(--line); }
  details.setgrp:first-of-type{ margin-top:12px; }
  details.setgrp > summary{ cursor:pointer; padding:12px 4px; font-size:15px; list-style:none; display:flex; flex-wrap:wrap; align-items:center; gap:6px 8px; }
  details.setgrp > summary::-webkit-details-marker{ display:none; }
  details.setgrp > summary::before{ content:'\25B8'; color:var(--accent); width:12px; }
  details.setgrp[open] > summary::before{ content:'\25BE'; }
  details.setgrp > table{ margin-bottom:12px; }
  #list [hidden]{ display:none !important; }
  @media (max-width:640px){ .stext{ font-size:15px; } }
</style>
<div class="stack">
  <div class="card">
    <div class="row" style="align-items:center;justify-content:space-between">
      <div style="flex:1 1 320px">
        <b><?= count($active) ?> sentences</b> in the app<?= $retired ? ' · ' . count($retired) . ' retired' : '' ?>
        <div class="hint">Students see them in this order, set by set. Each keeps its number (#) for good, so past scores stay correct.
          <?= $tts ? 'Voice clips are made automatically when you save.' : 'No Azure key in config.php: new or edited sentences use the phone\'s voice.' ?></div>
      </div>
      <?php if ($tts && $missingVoice): ?>
      <form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="voice_all"><button class="btn" type="submit">Make missing voice clips (<?= $missingVoice ?>)</button></form>
      <?php endif; ?>
    </div>
  </div>

  <div class="card" id="sets">
    <div class="section-t">Sentence sets · <?= PC_SET_UNLOCK_PCT ?>% of a set mastered opens the next one for that student</div>
    <table class="list"><thead><tr><th>Set</th><th class="num">Sentences</th><th>Students</th><th></th></tr></thead><tbody>
      <?php foreach ($setInfo as $n => $si): ?>
        <tr><td><b>Set <?= $n ?></b> <span class="hint"><?= h(level_for_set($n)) ?></span></td><td class="num"><?= $si['n'] ?></td>
          <td><?= $n <= $live ? '<span class="pill on">open</span>' : '<span class="pill">not open yet</span>' ?><?= $si['novoice'] ? ' <span class="pill brand">' . $si['novoice'] . ' without voice clip</span>' : '' ?></td>
          <td class="act"><?php if ($n === $live + 1 && $n > 1): ?><form method="post" class="inline" onsubmit="return confirm(<?= h(json_encode('Open Set ' . $n . ' to students? Each student sees it after mastering ' . PC_SET_UNLOCK_PCT . '% of Set ' . ($n - 1) . '. Check its sentences and voice clips first.')) ?>)"><?= pc_csrf_field() ?><input type="hidden" name="do" value="sets_live"><input type="hidden" name="n" value="<?= $n ?>"><button class="btn sm primary" type="submit">Open Set <?= $n ?></button></form>
          <?php elseif ($n === $live && $n > 1): ?><form method="post" class="inline" onsubmit="return confirm(<?= h(json_encode('Close Set ' . $n . '? Students who reached it go back to Set ' . ($n - 1) . ' until it is opened again. Their scores stay.')) ?>)"><?= pc_csrf_field() ?><input type="hidden" name="do" value="sets_live"><input type="hidden" name="n" value="<?= $n - 1 ?>"><button class="btn sm" type="submit">Close Set <?= $n ?></button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <p class="hint" style="margin-top:8px">Open sets one at a time, after the trainer and you have checked them. Students see only Set 1 and the sets they have unlocked; mastered means passed on the AI check on two different days (new rules).</p>
  </div>

  <div class="card" id="list">
    <div class="row" style="align-items:center;gap:8px">
      <div class="f" style="flex:1 1 260px"><input type="search" id="sq" placeholder="Search a sentence, focus word, meaning or #number" autocomplete="off" aria-label="Search sentences"></div>
      <button class="btn sm" type="button" id="openAll">Open all</button>
      <button class="btn sm" type="button" id="closeAll">Close all</button>
    </div>
    <div class="hint" id="sqNote" style="margin-top:6px">Click a set to see its sentences. The arrows move a sentence within its set.</div>
    <?php foreach ($bySet as $sn => $rows): $si = $setInfo[$sn]; $cnt = count($rows); $k = 0; ?>
    <details class="setgrp" data-set="<?= $sn ?>"<?= isset($rows[$editId]) ? ' open' : '' ?>>
      <summary><b>Set <?= $sn ?></b> <span class="hint"><?= h(level_for_set($sn)) ?></span> · <?= $cnt ?> sentence<?= $cnt === 1 ? '' : 's' ?>
        <?= $sn <= $live ? '<span class="pill on">open</span>' : '<span class="pill">not open yet</span>' ?>
        <?= $si['novoice'] ? '<span class="pill brand">' . $si['novoice'] . ' without voice clip</span>' : ($tts ? '<span class="pill">voice clips ready</span>' : '') ?>
        <span class="pill brand found" hidden></span></summary>
    <table class="list cards">
      <thead><tr><th>Sentence</th><th class="hideS">Voice</th><th class="hideS">Readings</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $id => $r): $k++;
        $q = mb_strtolower($r['text'] . ' #' . $id . ' ' . implode(' ', array_map(function ($wm) { return $wm[0] . ' ' . $wm[1]; }, pc_focus_words($r)))); ?>
        <?php if ($editId === $id): ?>
        <tr id="s<?= $id ?>" data-q="<?= h($q) ?>"><td colspan="4"><div class="snum" style="margin-bottom:6px">Editing #<?= $id ?> · changing the words a lot? Retire it and add a new one instead, so old scores stay meaningful.</div><?= sentence_form($r, 'edit', $id) ?></td></tr>
        <?php else: $st = $stats[$id] ?? null; $hasVoice = $r['audio'] && is_file(__DIR__ . '/' . $r['audio']); ?>
        <tr id="s<?= $id ?>" data-q="<?= h($q) ?>">
          <td>
            <div class="snum"><?= $k ?>. &nbsp;#<?= $id ?> &nbsp;<span class="pill">Set <?= (int)$r['set_no'] ?></span> <span class="lvl <?= h($r['level']) ?>"><?= h($r['level']) ?></span></div>
            <div class="stext"><?= h($r['text']) ?></div>
            <div class="swords"><?= implode(' &nbsp;·&nbsp; ', array_map(function ($wm) { return '<b>' . h($wm[0]) . '</b> – ' . h($wm[1]); }, pc_focus_words($r))) ?></div>
          </td>
          <td class="hideS"><?= $hasVoice ? '<audio class="mini" controls preload="none" src="' . h($r['audio']) . '"></audio>' : '<span class="pill">phone voice</span>' ?></td>
          <td class="hideS num"><?= $st ? (int)$st['n'] . ' · avg ' . h($st['avg']) : '<span class="hint">none yet</span>' ?></td>
          <td class="act">
            <a class="btn sm" href="admin_sentences.php?edit=<?= $id ?>#s<?= $id ?>">Edit</a>
            <?php foreach (['up' => '↑', 'down' => '↓'] as $dir => $arrow): if (($dir === 'up' && $k === 1) || ($dir === 'down' && $k === $cnt)) continue; ?>
            <form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="<?= $dir ?>"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn sm" type="submit" title="Move <?= $dir ?> within Set <?= $sn ?>"><?= $arrow ?></button></form>
            <?php endforeach; ?>
            <?php if ($tts): ?><form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="voice"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn sm" type="submit" title="Make the voice clip again">New voice</button></form><?php endif; ?>
            <form method="post" class="inline" onsubmit="return confirm(<?= h(json_encode('Retire sentence #' . $id . '? Students stop seeing it; their past scores stay.')) ?>)"><?= pc_csrf_field() ?><input type="hidden" name="do" value="retire"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn sm danger" type="submit">Retire</button></form>
          </td>
        </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
    </details>
    <?php endforeach; ?>
    <p class="hint" id="sqNone" hidden style="margin-top:10px">No sentence matches that search.</p>
  </div>
<script>
(function () {
  var groups = [].slice.call(document.querySelectorAll('details.setgrp')), box = document.getElementById('sq'),
      note = document.getElementById('sqNote'), none = document.getElementById('sqNone'), noteText = note.textContent, keep = {};
  function openFromHash() {            // after Edit, Save or an arrow, open the set holding that sentence
    var m = /^#s(\d+)$/.exec(location.hash); if (!m) return;
    var row = document.getElementById('s' + m[1]); if (!row) return;
    var g = row.closest('details'); if (g) { g.open = true; row.scrollIntoView({ block: 'center' }); }
  }
  function search() {
    var q = box.value.trim().toLowerCase(), total = 0;
    groups.forEach(function (g) {
      var n = 0, badge = g.querySelector('.found');
      [].forEach.call(g.querySelectorAll('tbody tr'), function (tr) {
        var hit = !q || tr.getAttribute('data-q').indexOf(q) !== -1; tr.hidden = !hit; if (hit) n++;
      });
      if (q) { if (!(g.dataset.set in keep)) keep[g.dataset.set] = g.open; g.hidden = !n; g.open = n > 0; badge.hidden = !n; badge.textContent = n + ' found'; }
      else { g.hidden = false; badge.hidden = true; if (g.dataset.set in keep) g.open = keep[g.dataset.set]; }
      total += n;
    });
    if (!q) keep = {};
    note.textContent = q ? total + ' sentence' + (total === 1 ? '' : 's') + ' found' : noteText;
    none.hidden = !(q && !total);
  }
  box.addEventListener('input', search);
  box.addEventListener('keydown', function (e) { if (e.key === 'Escape') { box.value = ''; search(); } });
  document.getElementById('openAll').onclick = function () { groups.forEach(function (g) { if (!g.hidden) g.open = true; }); };
  document.getElementById('closeAll').onclick = function () { groups.forEach(function (g) { g.open = false; }); };
  window.addEventListener('hashchange', openFromHash); openFromHash();
})();
</script>

  <div class="card" id="import">
    <div class="section-t">Import a set</div>
    <form method="post" class="stack" style="gap:10px"><?= pc_csrf_field() ?><input type="hidden" name="do" value="import">
      <label class="fl" for="imp_rows">Paste the rows from the review spreadsheet <b>with its header row</b> (select the cells in Excel or Google Sheets and copy), or one line per sentence: <code>set | situation | sentence | word=meaning; word=meaning</code></label>
      <textarea id="imp_rows" name="rows" rows="8" style="width:100%;font-family:var(--mono);font-size:12.5px"></textarea>
      <div class="row" style="justify-content:space-between;align-items:center"><span class="hint">Every line is checked first (focus words must be in the sentence, each with a meaning); if any line has a problem, nothing is imported. Sentences already here are skipped. Imported sets stay closed until you open them.</span>
        <button class="btn primary" type="submit">Import</button></div>
    </form>
  </div>

  <div class="card" id="add">
    <div class="section-t">Add a sentence</div>
    <?= sentence_form(['level' => 'Easy', 'set_no' => max(array_keys($setInfo) ?: [1])], 'add') ?>
  </div>

  <?php if ($retired): ?>
  <div class="card">
    <div class="section-t">Retired · students don't see these</div>
    <table class="list"><tbody>
      <?php foreach ($retired as $id => $r): ?>
      <tr id="s<?= $id ?>"><td><span class="snum">#<?= $id ?></span> <?= h($r['text']) ?></td>
        <td class="act"><form method="post" class="inline"><?= pc_csrf_field() ?><input type="hidden" name="do" value="restore"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn sm" type="submit">Bring back</button></form></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  </div>
  <?php endif; ?>
</div>
<?php pc_page_end();
