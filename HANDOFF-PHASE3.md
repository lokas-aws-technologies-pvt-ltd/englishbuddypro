> **Superseded.** Read `HANDOFF-PHASE4.md` instead. This file is kept for history; the
> rewards revamp it describes as not built has since been built and deployed (20 Dec 2026).

# Handoff: English Buddy, phase 3

Written 16 Dec 2026 at the end of the phase 2 session, for the next Claude session.
**Read this first, then `REWARDS-PLAN.md`, `DEPLOY.md` and `AI-ROADMAP.md`.**
This file is not deployed (it is not in `.cpanel.yml`).

## 1. The project
- **English Buddy - AI Powered**: a free mobile web app for poor college students in
  India to practise reading office English sentences aloud. Run by iGiver.org.
- **Live:** https://training.igiver.org/englishbuddypro/ (GoDaddy cPanel).
- **Repo:** `lokas-aws-technologies-pvt-ltd/englishbuddypro`.
- **Students:** about **55 in total across 2 colleges**. Programme runs December 2026
  to **15 May 2027**.

## 2. The owner's rules (follow exactly)
1. **No code change unless the owner explicitly says so.** When asked for ideas,
   analysis or a plan, give no code. Docs and samples only when asked.
2. You may push straight to `main` (also push your session branch). Each deploy is
   done by the owner in cPanel: Git Version Control > **Update from Remote** >
   **Deploy HEAD Commit**.
3. Read `DEPLOY.md` and `.cpanel.yml` first. **Any new PHP file must be added to
   `.cpanel.yml`**, or it will not reach the live site.
4. `config.php` (keys and passwords) and `uploads/` live only on the server, never in git.
5. **Test locally before pushing**: MariaDB + `php -S` + Playwright, with Google and
   Azure **mocked**, so no real AI charges (section 7).
6. Claude cannot sign in to the live admin. Never ask the owner to paste passwords or
   keys into chat; say where a value lives and let them decide.
7. The data endpoint (`data_api.php`) is **strictly read-only**. Never add writes.
8. Never send the owner's email or other private details to outside services.
9. Plain, short English for the owner. Commit messages end with the trailer lines the
   session gives you.

## 3. Stack and files
- `index.html`: the student app (vanilla JS, one file).
- PHP + MySQL. The schema is created automatically in `db.php`; settings are in the
  `app_settings` table (`pc_setting` / `pc_set_setting`). India time (`Asia/Kolkata`).
- Backend tabs (staff sign in; roles **admin** and **teacher**, a teacher sees only
  their own class codes): Overview, Students, Student admin, Sentences, Leaderboard,
  Gifts, AI usage, Users, Developer (admin only).

| File | What it does |
|---|---|
| `score.php` / `score_gemini.php` | Azure / Gemini pronunciation checks; quiet phone score on limits or outages |
| `ai_lib.php` | engine switch, limits, pauses, `ai_calls` log |
| `points_lib.php` | points, ranks, weekly winners, tile colours |
| `rewards.php` | student status, leaderboard, scratch cards |
| `admin_students.php` | colour-coded student tiles, worst first |
| `admin_studentadmin.php` | roster switch, passwords, add students, slips |
| `admin_student.php` | one student: last 5 readings + date search, notes, reset/delete (admin) |
| `admin_dev.php` | Developer tab: health, failed AI checks by day, engine tests, data key |
| `data_api.php` | read-only JSON data endpoint (key set on the Developer tab) |
| `admin_lib.php` | shared backend helpers and tab list |

## 4. Live now (all deployed and confirmed by the owner)
- Student app with points, streaks, weekly top 3, leaderboard, keep-signed-in.
- Engine switch Google/Azure, daily and monthly limits, quiet fallback when an engine
  is busy or unreachable.
- Students page as colour tiles (grey not started, red, amber, green), worst first.
- Student admin tab; per-student page; Developer tab; read-only data endpoint.

## 5. Phase 3 work: the rewards revamp (NOT built yet)
The agreed plan is in **`REWARDS-PLAN.md`**. Building waits for the owner's go-ahead
on its open points. Decided so far:
- 100 sentences in 4 sets of 25, one set a month; pause = revision points plus 5
  challenge sentences; no finisher bonus. Budget **Rs 15,000 per college**.
- **Effort stars:** at most **one star per student per week**, earned by practising on
  **4+ days** (a day = **3 sentences attempted**, proper scored readings) **or** a weekly
  top-3 place. Monthly top places add one extra star. Levels: Bronze 10, Silver 20,
  Gold 21+.

### 5a. Discussed after the plan was last updated (not yet in REWARDS-PLAN.md)
Record these in `REWARDS-PLAN.md` once the owner confirms them.

**Certificate (owner happy with the sample):** `docs/certificate/certificate.html`
(A4 portrait). Final PDF: `docs/certificate/English-Buddy-Effort-Certificate.pdf`.
Re-render with `node docs/certificate/render.js`.
- 30 numbered circles of **27 mm** on a winding path (zigzag like snakes and ladders),
  from "START HERE" at the bottom to circle 30 at the top; a plain line joins them.
- Bands: Bronze 1-10, Silver 11-20, Gold 21-30; "BRONZE DONE!" / "SILVER DONE!" flags.
- Line: "Be proud of your efforts in this journey." Name, class, roll no., college,
  signatures (class teacher, programme lead), level tick boxes.
- Owner asked: no ladder/road drawing, no "Finish" or "15 May" at the top.

**Stickers:** 1-inch round stickers. Preferred: plain **metallic gold dots, 25 mm,
540 for Rs 179 (about Rs 0.33 each)**, writable, so the teacher can initial each one.
Print the certificate at 100% (actual size) and test one sticker before buying more.

**Costs for 55 students:** stickers about Rs 360 (2 packs) to Rs 540 (3 packs);
certificates about Rs 1,100 (61 copies at about Rs 18); total about **Rs 1,500**,
about Rs 750 per college.

**Prize philosophy (owner's words):** reward the toppers, but motivate everybody,
reward effort, bring as many students as possible into the fold, tell them their
effort is recognised and they should keep trying.

**Proposal made in reply (awaiting the owner's decision), per college of ~27:**

| Part | What | Rs |
|---|---|---|
| Excellence | Weekly top 3 (40/20/20 x 21); monthly top 3 (300/200/150 x 4); all-time top 3 on 15 May (1,500/1,000/700) | 7,480 |
| Effort | Level gifts for everyone who reaches them (Bronze 75, Silver +100, Gold +150; est. 3,100) and a weekly lucky draw of Rs 50 among star earners outside the top 3 (1,050) | 4,150 |
| Growth | Monthly "Most improved" x 2 students x 4 months at Rs 150 | 1,200 |
| Stars and certificates | | 750 |
| Reserve | covers extra level gifts if more students keep going | 1,420 |
| **Total** | | **15,000** |

Free recognition ideas proposed: effort wall in the app (names of all star earners
each week, no scores), Monday class message naming all star earners, personal bests
and streaks, no bottom ranks (top 10 + "your rank"), welcome-back message, teacher
nudges from the red/grey tiles, a 15 May ceremony for everyone at Bronze or above.

**Questions the owner has not answered yet:**
1. Approve the four-part prize split above? Level gift amounts OK?
2. Weekly lucky draw OK?
3. Monthly and all-time boards: top 3 (proposal) or the earlier top 5 / top 10?
4. Which free recognition ideas to build in the app?
5. Must the 3 sentences a day be **different** sentences?
6. `REWARDS-PLAN.md` section 4, open points 1-8, 12 and 13.

## 6. Other open items
- Settings the owner meant to change in the backend (no code): Monthly limit 10,
  Checks per student per day 3.
- Offered, not requested: count only successful AI checks towards the daily limit.
- `AI-ROADMAP.md`: Phase 0 decisions and the Phase 1 go-ahead are still with the owner.
- Attendance feature: **on hold**.

## 7. Local testing (rebuild in a fresh container)
1. Install MariaDB and PHP (with pdo_mysql, curl). Start MariaDB:
   `mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld; mysqld_safe &`
2. Create database `eb` and user `eb` / `ebpass`.
3. Copy the repo to a scratch folder (never test inside the repo) and write a local
   `config.php` from `config.sample.php` with that database, `TEACHER_KEY='setup123'`,
   dummy Azure and Gemini keys.
4. Point the copies at the mock (only in the scratch copy, never commit this):
   - `score.php`: Azure endpoint -> `http://127.0.0.1:8098/azure/`
   - `tts_lib.php`: TTS URL -> `http://127.0.0.1:8098/tts`
   - `score_gemini.php`: Gemini URL -> `http://127.0.0.1:8098/gemini?key=...`
5. Run the mock: `php -S 127.0.0.1:8098 docs/dev/mock-router.php` (from a folder with
   a copy of it; it writes `hits_*` counters and reads `mode.json`, e.g.
   `{"azure":429}` to simulate a busy engine).
6. Run the site: `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099` in the scratch copy.
7. Create the first admin through the setup screen (passcode = `TEACHER_KEY`), add a
   test class, and drive it with Playwright (Chromium is pre-installed in the cloud
   container; do not run `playwright install`).
8. Check phone (about 390 px wide) and desktop for every screen you change.

The phase 2 test scripts lived in a temporary folder and are gone; write new ones.

## 8. Deploy checklist for every change
1. Test locally (section 7). 2. Update `DEPLOY.md` (and the plan docs if affected).
3. New PHP file? Add it to `.cpanel.yml`. 4. Commit with the trailer lines; push to
your branch and `main`. 5. Tell the owner: Update from Remote > Deploy HEAD Commit,
and what to check on the live site.
