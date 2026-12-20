<?php
/**
 * English Buddy - database helper (Phase 1).
 * Reads DB credentials from config.php and creates the tables if missing.
 *
 * In config.php add:
 *   $DB_HOST = 'localhost';
 *   $DB_NAME = 'yourcp_englishbuddy';
 *   $DB_USER = 'yourcp_ebuser';
 *   $DB_PASS = 'the-db-password';
 */

/* India time (IST, UTC+5:30) everywhere: days, streaks, the weekly leaderboard (Monday)
   and the monthly AI limit all switch over at midnight in India, whatever time zone the
   hosting server uses. */
const PC_TZ_NAME   = 'Asia/Kolkata';
const PC_TZ_OFFSET = '+05:30';
date_default_timezone_set(PC_TZ_NAME);

function pc_pdo(){
  $DB_HOST='localhost'; $DB_NAME=''; $DB_USER=''; $DB_PASS='';
  if (is_file(__DIR__.'/config.php')) require __DIR__.'/config.php';
  if ($DB_NAME==='' || $DB_USER==='') throw new Exception('Database is not configured in config.php');
  $dsn = "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4";
  $pdo = new PDO($dsn, $DB_USER, $DB_PASS, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
  ]);
  // the database's own clock before switching (minutes from UTC), for the one-time move below
  $serverOffsetMin = (int)$pdo->query("SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())")->fetchColumn();
  $pdo->exec("SET time_zone = '" . PC_TZ_OFFSET . "'");
  pc_ensure_schema($pdo);
  pc_move_to_india_time($pdo, $serverOffsetMin);
  return $pdo;
}

/* Once: times saved before the switch were in the server's time zone; shift them to India
   time so history, streaks and "last practice" stay right. Runs one time only (flag in
   app_settings), under a lock so two visitors can't both do it. */
function pc_move_to_india_time($pdo, $serverOffsetMin) {
  if (pc_setting($pdo, 'tz_india') === '1') return;
  if (!(int)$pdo->query("SELECT GET_LOCK('eb_tz_move', 20)")->fetchColumn()) return;   // try again next request
  try {
    if (pc_setting($pdo, 'tz_india') === '1') return;
    $shift = 330 - $serverOffsetMin;                     // IST is UTC + 330 minutes
    $pdo->beginTransaction();
    if ($shift !== 0) {
      $cols = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
                           WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'datetime'")->fetchAll();
      foreach ($cols as $c) {
        $t = str_replace('`', '', $c['TABLE_NAME']); $col = str_replace('`', '', $c['COLUMN_NAME']);
        $pdo->exec("UPDATE `$t` SET `$col` = `$col` + INTERVAL $shift MINUTE WHERE `$col` IS NOT NULL");
      }
    }
    pc_set_setting($pdo, 'tz_india', '1');
    pc_set_setting($pdo, 'tz_india_shift_min', (string)$shift);   // for the record
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  } finally {
    $pdo->query("SELECT RELEASE_LOCK('eb_tz_move')");
  }
}

function pc_ensure_schema($pdo){
  $pdo->exec("CREATE TABLE IF NOT EXISTS students (
    id INT AUTO_INCREMENT PRIMARY KEY,
    class_code VARCHAR(40) NOT NULL,
    roll_no    VARCHAR(40) NOT NULL,
    name       VARCHAR(80) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_student (class_code, roll_no)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  $pdo->exec("CREATE TABLE IF NOT EXISTS attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id       INT NOT NULL,
    phrase_idx       INT NULL,
    difficulty       VARCHAR(10) NULL,
    engine           VARCHAR(10) NULL,
    overall          DECIMAL(4,1) NULL,
    fluency          DECIMAL(4,1) NULL,
    flow             DECIMAL(4,1) NULL,
    pronunciation    DECIMAL(4,1) NULL,
    completeness     DECIMAL(4,1) NULL,
    pace_wpm         INT NULL,
    pause_count      INT NULL,
    longest_pause_ms INT NULL,
    lead_ms          INT NULL,
    filler_count     INT NULL,
    mispronounced    TEXT NULL,
    skipped          TEXT NULL,
    duration_s       DECIMAL(6,2) NULL,
    lang             VARCHAR(10) NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_student_time (student_id, created_at)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // backend logins: admin sees everything, a teacher only their class codes
  $pdo->exec("CREATE TABLE IF NOT EXISTS staff (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username   VARCHAR(40) NOT NULL,
    name       VARCHAR(80) NULL,
    pass_hash  VARCHAR(255) NOT NULL,
    role       VARCHAR(10) NOT NULL DEFAULT 'teacher',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login DATETIME NULL,
    UNIQUE KEY uniq_user (username)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS staff_classes (
    staff_id   INT NOT NULL,
    class_code VARCHAR(40) NOT NULL,
    PRIMARY KEY (staff_id, class_code)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // app-wide switches (e.g. roster_only), changed from the backend
  $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
    k VARCHAR(40) NOT NULL PRIMARY KEY,
    v TEXT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // the practice sentences, managed in the backend. id = the permanent sentence number
  // (attempts.phrase_idx refers to it), so sentences are retired, never deleted.
  $pdo->exec("CREATE TABLE IF NOT EXISTS sentences (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    position   INT NOT NULL DEFAULT 0,
    text       VARCHAR(300) NOT NULL,
    level      VARCHAR(10) NOT NULL DEFAULT 'Easy',
    word1      VARCHAR(40) NULL, meaning1 VARCHAR(160) NULL,
    word2      VARCHAR(40) NULL, meaning2 VARCHAR(160) NULL,
    audio      VARCHAR(160) NULL,
    active     TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // one row per paid AI check (Google/Azure): usage, cost and the monthly limit
  $pdo->exec("CREATE TABLE IF NOT EXISTS ai_calls (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    engine        VARCHAR(10) NOT NULL,
    class_code    VARCHAR(40) NULL,
    roll_no       VARCHAR(40) NULL,
    ok            TINYINT(1) NOT NULL DEFAULT 1,
    audio_seconds DECIMAL(6,2) NULL,
    tokens_in     INT NULL,
    tokens_out    INT NULL,
    cost_usd      DECIMAL(10,6) NOT NULL DEFAULT 0,
    error         VARCHAR(200) NULL,
    KEY idx_time (created_at),
    KEY idx_student (class_code, roll_no, created_at)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // gifts behind the scratch cards, managed in the backend (card N = gift N, the last repeats)
  $pdo->exec("CREATE TABLE IF NOT EXISTS gifts (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    position    INT NOT NULL DEFAULT 0,
    name        VARCHAR(80) NOT NULL,
    description VARCHAR(200) NULL,
    image       VARCHAR(120) NULL,
    active      TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // scratch cards: one row per unlocked card; scratched_at set when revealed
  $pdo->exec("CREATE TABLE IF NOT EXISTS rewards (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id   INT NOT NULL,
    card_no      INT NOT NULL,
    reward_key   VARCHAR(20) NOT NULL,
    unlocked_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    scratched_at DATETIME NULL,
    UNIQUE KEY uniq_card (student_id, card_no)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // student passwords (readable, so teachers can re-download the class list) and a
  // wrong-password counter. Added to the existing students table once.
  if (pc_setting($pdo, 'schema_student_pw') !== '1') {
    $have = [];
    foreach ($pdo->query("SHOW COLUMNS FROM students") as $c) $have[$c['Field']] = true;
    if (empty($have['password']))        $pdo->exec("ALTER TABLE students ADD COLUMN password VARCHAR(12) NULL");
    if (empty($have['pw_fails']))        $pdo->exec("ALTER TABLE students ADD COLUMN pw_fails INT NOT NULL DEFAULT 0");
    if (empty($have['pw_locked_until'])) $pdo->exec("ALTER TABLE students ADD COLUMN pw_locked_until DATETIME NULL");
    pc_set_setting($pdo, 'schema_student_pw', '1');
  }
  // backend "Keep me signed in" (60 days): one row per device; only the SHA-256 of the key is stored
  $pdo->exec("CREATE TABLE IF NOT EXISTS staff_remember (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    staff_id   INT NOT NULL,
    selector   CHAR(24) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used  DATETIME NULL,
    UNIQUE KEY uniq_selector (selector),
    KEY idx_staff (staff_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // a phone's sign-in key after a correct password; only its SHA-256 is stored
  $pdo->exec("CREATE TABLE IF NOT EXISTS student_sessions (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used  DATETIME NULL,
    UNIQUE KEY uniq_token (token_hash),
    KEY idx_student (student_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // weekly top 3 of each class, saved when the week is over (points_lib.php), plus who was rewarded
  $pdo->exec("CREATE TABLE IF NOT EXISTS weekly_winners (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    class_code  VARCHAR(40) NOT NULL,
    week_start  DATE NOT NULL,
    rank_no     TINYINT NOT NULL,
    student_id  INT NULL,
    roll_no     VARCHAR(40) NOT NULL,
    name        VARCHAR(80) NULL,
    points      INT NOT NULL,
    rewarded_at DATETIME NULL,
    rewarded_by VARCHAR(120) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_winner (class_code, week_start, roll_no),
    KEY idx_week (week_start)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // private staff notes about a student (backend student page)
  $pdo->exec("CREATE TABLE IF NOT EXISTS student_notes (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    staff_id   INT NULL,
    staff_name VARCHAR(120) NULL,
    note       TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_student (student_id, created_at)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // sentence bank: a set number per sentence and up to 5 focus words, added once
  if (pc_setting($pdo, 'schema_sentence_sets') !== '1') {
    $have = $pdo->query("SHOW COLUMNS FROM sentences LIKE 'set_no'")->fetch();
    if (!$have) $pdo->exec("ALTER TABLE sentences ADD COLUMN set_no TINYINT NOT NULL DEFAULT 1 AFTER position,
      ADD COLUMN word3 VARCHAR(40) NULL AFTER meaning2, ADD COLUMN meaning3 VARCHAR(160) NULL AFTER word3,
      ADD COLUMN word4 VARCHAR(40) NULL AFTER meaning3, ADD COLUMN meaning4 VARCHAR(160) NULL AFTER word4,
      ADD COLUMN word5 VARCHAR(40) NULL AFTER meaning4, ADD COLUMN meaning5 VARCHAR(160) NULL AFTER word5");
    pc_set_setting($pdo, 'schema_sentence_sets', '1');
  }
  // AI log: the provider's HTTP code and how long the call took (Developer tab), added once
  if (pc_setting($pdo, 'schema_ai_calls2') !== '1') {
    $have = $pdo->query("SHOW COLUMNS FROM ai_calls LIKE 'http_status'")->fetch();
    if (!$have) $pdo->exec("ALTER TABLE ai_calls ADD COLUMN http_status SMALLINT NULL AFTER ok, ADD COLUMN ms INT NULL AFTER http_status");
    pc_set_setting($pdo, 'schema_ai_calls2', '1');
  }
  // stars and weekly awards (points_lib.php). One row per sticker: kind W = the weekly star
  // (4+ practice days), C / R / B = English Champion / Rising Star / Breakthrough Star (each a
  // gift and a bonus star). handed_at = the sticker (and gift) was handed over. voided_at = a
  // Breakthrough winner who was absent: no star, and that week's draw ran again.
  $pdo->exec("CREATE TABLE IF NOT EXISTS stars (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT NOT NULL,
    class_code  VARCHAR(40) NOT NULL,
    week_start  DATE NOT NULL,
    kind        CHAR(1) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handed_at   DATETIME NULL,
    handed_by   VARCHAR(120) NULL,
    voided_at   DATETIME NULL,
    voided_by   VARCHAR(120) NULL,
    UNIQUE KEY uniq_star (student_id, week_start, kind),
    KEY idx_class_week (class_code, week_start)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // the final board, saved once per class when the programme ends (final_at); never changes after
  $pdo->exec("CREATE TABLE IF NOT EXISTS final_rows (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    class_code     VARCHAR(40) NOT NULL,
    student_id     INT NOT NULL,
    roll_no        VARCHAR(40) NOT NULL,
    name           VARCHAR(80) NULL,
    stars          INT NOT NULL,
    band           VARCHAR(10) NOT NULL,
    place          INT NULL,
    points         INT NOT NULL,
    avg_ai         DECIMAL(4,2) NULL,
    ai_before      DECIMAL(4,2) NULL,
    ai_after       DECIMAL(4,2) NULL,
    prize_band     INT NOT NULL DEFAULT 0,
    prize_improved INT NOT NULL DEFAULT 0,
    frozen_at      DATETIME NOT NULL,
    paid_at        DATETIME NULL,
    paid_by        VARCHAR(120) NULL,
    UNIQUE KEY uniq_final (class_code, student_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS star_weeks (
    class_code VARCHAR(40) NOT NULL,
    week_start DATE NOT NULL,
    saved_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (class_code, week_start)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // which class-weeks are saved (also weeks with no winners), so each is saved once
  $pdo->exec("CREATE TABLE IF NOT EXISTS weekly_saved (
    class_code VARCHAR(40) NOT NULL,
    week_start DATE NOT NULL,
    saved_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (class_code, week_start)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* ---------------- student passwords and phone sign-in ---------------- */
const PC_PW_ALPHABET  = 'ABCDEFGHJKMNPQRTUVWXYZ2346789';   // no 0/O, 1/I/L, 5/S
const PC_PW_MAX_FAILS = 5;    // wrong passwords in a row before a wait
const PC_PW_LOCK_MIN  = 10;   // minutes to wait after that
const PC_MAX_SESSIONS = 5;    // phones kept signed in per student (oldest dropped)

/* A new 6-character password with at least one letter and one digit. */
function pc_make_password() {
  $a = PC_PW_ALPHABET; $n = strlen($a);
  do {
    $p = '';
    for ($i = 0; $i < 6; $i++) $p .= $a[random_int(0, $n - 1)];
  } while (!preg_match('/[A-Z]/', $p) || !preg_match('/[0-9]/', $p));
  return $p;
}
/* What a student typed, tidied: capitals ignored, spaces dropped. */
function pc_norm_password($p) { return strtoupper(preg_replace('/\s+/', '', (string)$p)); }

/* Give every student without a password one. $classes: null = all, or a list of class codes. */
function pc_fill_passwords($pdo, $classes = null, $onlyClass = '') {
  $sql = "SELECT id FROM students WHERE (password IS NULL OR password='')"; $p = [];
  if ($onlyClass !== '') { $sql .= " AND class_code=?"; $p[] = $onlyClass; }
  elseif ($classes !== null) {
    if (!$classes) return 0;
    $sql .= " AND class_code IN (" . implode(',', array_fill(0, count($classes), '?')) . ")"; $p = array_values($classes);
  }
  $st = $pdo->prepare($sql); $st->execute($p);
  $up = $pdo->prepare("UPDATE students SET password=? WHERE id=?");
  $n = 0;
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { $up->execute([pc_make_password(), $id]); $n++; }
  return $n;
}

/* "Passwords required" (default OFF until the class lists are handed out). */
function pc_passwords_required($pdo) { return pc_setting($pdo, 'student_passwords', '0') === '1'; }

/* A new sign-in key for this phone. Only its hash is kept; the oldest extra phones are dropped. */
function pc_new_session($pdo, $sid) {
  $token = bin2hex(random_bytes(24));
  $pdo->prepare("INSERT INTO student_sessions (student_id, token_hash, last_used) VALUES (?,?,NOW())")->execute([$sid, hash('sha256', $token)]);
  $st = $pdo->prepare("SELECT id FROM student_sessions WHERE student_id=? ORDER BY id DESC LIMIT 1000 OFFSET " . PC_MAX_SESSIONS);
  $st->execute([$sid]);
  $old = $st->fetchAll(PDO::FETCH_COLUMN);
  if ($old) $pdo->prepare("DELETE FROM student_sessions WHERE id IN (" . implode(',', array_map('intval', $old)) . ")")->execute();
  return $token;
}
/* Sign every phone of this student out (password reset, delete). */
function pc_end_sessions($pdo, $sid) { $pdo->prepare("DELETE FROM student_sessions WHERE student_id=?")->execute([$sid]); }

/* Is this sign-in key valid for this class code + roll number? Returns the student id or null. */
function pc_session_student($pdo, $code, $roll, $token) {
  $token = (string)$token;
  if ($token === '' || !preg_match('/^[a-f0-9]{48}$/', $token)) return null;
  $st = $pdo->prepare("SELECT s.id, ss.id AS sess, ss.last_used FROM student_sessions ss JOIN students s ON s.id = ss.student_id
                       WHERE ss.token_hash=? AND s.class_code=? AND s.roll_no=?");
  $st->execute([hash('sha256', $token), $code, $roll]);
  $r = $st->fetch();
  if (!$r) return null;
  if (!$r['last_used'] || strtotime($r['last_used']) < time() - 3600)   // note use about once an hour
    $pdo->prepare("UPDATE student_sessions SET last_used=NOW() WHERE id=?")->execute([$r['sess']]);
  return (int)$r['id'];
}
/* For the student endpoints: with passwords required, stop here unless the phone is signed in. */
function pc_require_student_session($pdo, $code, $roll, $token) {
  if (!pc_passwords_required($pdo)) return;
  if (pc_session_student($pdo, $code, $roll, $token)) return;
  http_response_code(401);
  echo json_encode(['error' => 'signin_needed']);
  exit;
}

/* App-wide switches stored in app_settings. */
function pc_setting($pdo, $k, $default = null) {
  $st = $pdo->prepare("SELECT v FROM app_settings WHERE k=?");
  $st->execute([$k]);
  $v = $st->fetchColumn();
  return $v === false ? $default : $v;
}
function pc_set_setting($pdo, $k, $v) {
  $pdo->prepare("INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v=VALUES(v)")->execute([$k, (string)$v]);
}
/* Roster only (default ON): students must be added in the backend before they can sign in. */
function pc_roster_only($pdo) { return pc_setting($pdo, 'roster_only', '1') === '1'; }

/* ---------------- points and gift settings (changed in the backend) ---------------- */
function pc_points_defaults() {
  return ['gift_steps'=>'100,250,450,700,1000', 'gift_step_after'=>'350', 'practice_cap'=>'60', 'pb_rate'=>'10', 'mastery_bonus'=>'20'];
}
/* Current points settings as numbers: steps (int[]), after, cap, pb_rate, mastery_bonus. */
function pc_points_settings($pdo) {
  $d = pc_points_defaults(); $v = [];
  foreach ($d as $k => $def) $v[$k] = pc_setting($pdo, $k, $def);
  $steps = array_values(array_filter(array_map('intval', explode(',', $v['gift_steps'])), function ($x) { return $x > 0; }));
  if (!$steps) $steps = array_map('intval', explode(',', $d['gift_steps']));
  return ['steps'=>$steps, 'after'=>max(1, (int)$v['gift_step_after']), 'cap'=>max(1, (int)$v['practice_cap']),
          'pb_rate'=>max(0, (int)$v['pb_rate']), 'mastery_bonus'=>max(0, (int)$v['mastery_bonus'])];
}

/* Active gifts in order. The first time, it starts with the original badge gifts (no pictures). */
function pc_active_gifts($pdo) {
  if ((int)$pdo->query("SELECT COUNT(*) FROM gifts")->fetchColumn() === 0) {
    $ins = $pdo->prepare("INSERT INTO gifts (position, name, description) VALUES (?,?,?)");
    foreach ([['Brave Beginner', 'For showing up and trying again.'], ['Smooth Talker', 'Your reading is flowing better.'],
              ['Office Ready', 'You sound ready for the office.'], ['Word Master', 'You have mastered tough office words.'],
              ['Gold Star', 'Another step up. Keep going!']] as $i => [$n, $d]) $ins->execute([$i + 1, $n, $d]);
  }
  return $pdo->query("SELECT id, position, name, description, image FROM gifts WHERE active=1 ORDER BY position, id")->fetchAll();
}
function pc_gift_image_url($file) { return $file ? 'uploads/gifts/' . rawurlencode($file) : null; }

/* ---------------- sentences ---------------- */
/* All sentences (active and retired) by id. The first time, loads the original 25. */
function pc_sentences($pdo) {
  if ((int)$pdo->query("SELECT COUNT(*) FROM sentences")->fetchColumn() === 0) {
    $ins = $pdo->prepare("INSERT INTO sentences (id, position, text, level, word1, meaning1, word2, meaning2, audio) VALUES (?,?,?,?,?,?,?,?,?)");
    foreach (require __DIR__ . '/sentences_seed.php' as $r) {
      $ins->execute([$r[0], $r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6], sprintf('audio/phrases/p%02d.mp3', $r[0])]);
    }
  }
  $out = [];
  foreach ($pdo->query("SELECT * FROM sentences ORDER BY position, id") as $r) $out[(int)$r['id']] = $r;
  return $out;
}
function pc_active_sentence_ids($pdo) {
  return array_keys(array_filter(pc_sentences($pdo), function ($r) { return (int)$r['active'] === 1; }));
}
/* Sentence bank: sets 1..sets_live are open to students (setting, set on the Sentences
   tab); a student sees set N+1 once she has mastered PC_SET_UNLOCK_PCT % of set N. */
const PC_SET_UNLOCK_PCT = 80;
const PC_MAX_FOCUS = 5;
function pc_sets_live($pdo) { return max(1, (int)pc_setting($pdo, 'sets_live', '1')); }
/* Focus words of a sentence row: [[word, meaning], ...]. */
function pc_focus_words($r) {
  $out = [];
  for ($k = 1; $k <= PC_MAX_FOCUS; $k++) if (isset($r['word' . $k]) && trim((string)$r['word' . $k]) !== '') $out[] = [$r['word' . $k], (string)($r['meaning' . $k] ?? '')];
  return $out;
}
function pc_word_slug($w) { return preg_replace('/[^a-z0-9]+/', '', strtolower((string)$w)); }
/* A hard word's Indian-voice clip, if one exists (original set or generated in the backend). */
function pc_word_audio($w) {
  $s = pc_word_slug($w);
  if ($s === '') return null;
  foreach (['audio/words/', 'uploads/audio/words/'] as $dir) if (is_file(__DIR__ . '/' . $dir . $s . '.mp3')) return $dir . $s . '.mp3';
  return null;
}
