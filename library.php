<?php
/**
 * English Buddy - the sentence list for the app (public, read-only JSON).
 * GET -> { ok, ai_engine:'gemini'|'azure', sentences:[{ id, set, t, lvl, audio, words:[{w, meaning, audio}] }] }
 * Only sets up to sets_live (Sentences tab); each student's own unlocked sets come from rewards.php.
 * ai_engine is the pronunciation-check engine chosen on the AI usage page.
 * Only active sentences, in the order set in the backend. The app keeps its
 * built-in list as a fallback if this cannot be reached.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
try {
  require __DIR__ . '/db.php';
  $pdo = pc_pdo();
  $out = [];
  $live = pc_sets_live($pdo);   // sets not yet opened on the Sentences tab are not sent
  foreach (pc_sentences($pdo) as $r) {
    if ((int)$r['active'] !== 1 || (int)($r['set_no'] ?? 1) > $live) continue;
    $words = [];
    foreach (pc_focus_words($r) as [$w, $m]) $words[] = ['w' => $w, 'meaning' => $m, 'audio' => pc_word_audio($w)];
    $audio = ($r['audio'] && is_file(__DIR__ . '/' . $r['audio'])) ? $r['audio'] : null;
    $out[] = ['id' => (int)$r['id'], 'set' => (int)($r['set_no'] ?? 1), 't' => $r['text'], 'lvl' => $r['level'], 'audio' => $audio, 'words' => $words];
  }
  $engine = 'gemini';
  try { $engine = pc_setting($pdo, 'ai_engine', 'gemini') === 'azure' ? 'azure' : 'gemini'; } catch (Throwable $e) {}
  echo json_encode(['ok' => true, 'ai_engine' => $engine, 'sentences' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error' => 'server: ' . $e->getMessage()]);
}
