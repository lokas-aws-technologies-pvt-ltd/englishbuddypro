# Handoff: English Buddy, phase 4

Written 20 Dec 2026 at the end of the phase 3 session, for the next Claude session.
**Read this first, then `REWARDS-PLAN.md` (the agreed rules), `DEPLOY.md` (what is live
and how to check it) and `AI-ROADMAP.md`.** This file is not deployed.
`HANDOFF-PHASE3.md` is the older handoff, kept for history only.

## 1. The project
- **English Buddy - AI Powered**: a free mobile web app for poor college students in
  India to practise reading office English sentences aloud. Run by iGiver.org.
- **Live:** https://training.igiver.org/englishbuddypro/ (GoDaddy cPanel).
- **Repo:** `lokas-aws-technologies-pvt-ltd/englishbuddypro`.
- **Two colleges, one class code each (one leaderboard, one budget each):**
  - **MJC**: 30 students, practising since 11 Dec 2026.
  - **BMC**: 32 students, added 20 Dec 2026, roll numbers 1-32 in alphabetical order of
    name (not college roll numbers), slips handed out Mon 21 Dec.
- Programme runs to **15 May 2027**.

## 2. The owner's rules (follow exactly)
1. **No code change unless the owner explicitly says so.** When asked for ideas,
   analysis, a plan or a status, give no code. Docs and samples only when asked.
2. Plain, short English for the owner. Ask one section at a time when there are many
   questions (the owner prefers this); the multiple-choice question tool works well.
3. You may push straight to `main` (build on a `claude/...` branch first, merge when the
   owner says "merge"). The owner deploys in cPanel: Git Version Control > **Update from
   Remote** > **Deploy HEAD Commit**.
4. **Any new PHP file must be added to `.cpanel.yml`**, or it will not reach the site.
5. `config.php` (keys and passwords) and `uploads/` live only on the server, never in git.
6. **Test locally before pushing** (section 7), Google and Azure mocked, no real AI charges.
7. Claude cannot sign in to the live admin and does not drive the owner's browser. Never
   ask for passwords or keys; prepare files (e.g. a roster CSV) and give click-by-click steps.
8. `data_api.php` is **strictly read-only**. Never add writes.
9. Never send student names or the owner's details to outside services. Student data
   (exports, rating sheets) is analysed only inside the container.
10. Commit messages end with the trailer lines the session gives you.
11. When the owner asks for a status, give a short, sectioned one: live, to-do with dates,
    waiting on others, not built, open.

## 3. Stack and files
- `index.html`: the student app (vanilla JS, one file). PHP + MySQL; schema created in
  `db.php`; settings in `app_settings` (`pc_setting` / `pc_set_setting`). India time.
- Backend tabs: Overview, Students, Student admin, Leaderboard, **Stars & awards**,
  Sentences, Gifts & points, AI usage, Logins, Developer.

| File | What it does |
|---|---|
| `points_lib.php` | **All points, stars, awards and final-board rules** (old rules `pc_compute_v1`, new rules `pc_compute_v2`, `pc_status_v2`, `pc_save_star_weeks`, `pc_draw_breakthrough`, `pc_final_board`, `pc_freeze_final`) |
| `rewards.php` | student status and leaderboard for the app; saves finished weeks |
| `admin_sentences.php` | Sentences tab: sets table (Open/Close Set N), Import a set, 5 focus words, batched voice clips |
| `admin_stars.php` | Stars & awards tab: weekly stars/awards with ticks, Absent: draw again, standings; **Final prizes (15 May)** view with budget and CSV |
| `ai_lib.php` | engine switch, limits (only successful checks count; `passes_done` after 5 passes) |
| `score.php` / `score_gemini.php` | Azure / Gemini checks |
| `admin_studentadmin.php` | add students (paste/CSV), passwords, print slips |
| `data_api.php` | read-only JSON (now includes stars and band per student) |

New tables: `stars` (one row per sticker: kind W/C/R/B, handed_at, voided_at),
`star_weeks`, `final_rows` (frozen final board, paid_at).
Settings: `rules_v2_start` (default 2026-12-21), `rules_v2_applied`, `stars_start`
(set to 2026-12-21 on deploy), `stars_saved_for`, `final_at` (default 2027-05-15 23:59:59).

## 4. Live now (all deployed by the owner on 20 Dec 2026)
- **Part 1, new points rules** (from Mon 21 Dec, points restarted from zero): 10 for a
  practice day (3+ different sentences), 20 to pass a sentence (Azure 8+), 30 more to
  master it on another day; max 5 passes and 15 AI checks a day; Azure is the only judge
  (set automatically at the switch); scratch cards retired; old weeks' winners staff-only.
  "Next phrase" skips sentences passed today.
- **Part 2, stars and weekly awards**: star for 4+ practice days a week; English
  Champion (most points, 4+ days), Rising Star (biggest rise in own AI average, 3+ AI
  readings both weeks), Breakthrough Star (draw, 10 stars or fewer, won once until all in
  the draw have, absent = draw again); one award a week, no back-to-back; each award Rs 40
  gift + bonus star. **First stars and awards: Mon 28 Dec** (for the week of 21 Dec).
- **Part 4, final prizes**: daily projection on the Stars & awards tab; board frozen at
  `final_at`. Bands Bronze 5-10, Silver 11-20, Gold 21+; prizes per `REWARDS-PLAN.md` §6;
  most improved Silver/Bronze only. Budget Rs 15,000 per college, thin reserve accepted.
- **Not tested** against real Azure, real phones or the real midnight/Monday switches.
  First real checks: Mon 21 Dec (points) and Mon 28 Dec (stars). If the owner reports a
  problem, ask for a screenshot.

## 5. Open work
1. **Part 3, sentence bank: built and merged to `main` on 20 Dec 2026** (see `DEPLOY.md`,
   "Sentence bank"; ask the owner whether it is deployed). Sets, up to 5 focus words,
   per-student unlock at 80% mastered, Open/Close set and Import on the Sentences tab,
   free breath at commas in the phone score. **Sets 2-5 are drafted in `docs/sentences/`
   but not imported**: they wait for the trainer's review and the owner's approval, then
   import, make voice clips, Open Set 2. Next content job: draft Sets 6-12 (§8 ladder).
   Note: everyone restarts Set 1 mastery under the new rules (since 21 Dec).
2. **Two-week data check, due Mon 4 Jan 2027** (a scheduled reminder was set in the
   phase 3 session; it may not reach a new session, so raise it yourself). Ask the owner
   for a fresh database export (same kind as the 16 Dec CSV). Report: practice days made
   of very short readings (< ~0.25 s per word), wasted AI checks (phone 7+ but Azure < 8),
   whether a minimum reading length is needed (option C), and a short summary of points,
   passes, stars, awards and AI cost per college. No code unless the owner says so.
3. **Final date:** if the 15 May ceremony is on the 15th, the owner should set the end to
   Fri 14 May 11:59 pm on the Final prizes view.
4. **Phone score checking words:** decided "not now"; revisit after item 2.
5. `AI-ROADMAP.md`: Phase 0 decisions and Phase 1 still with the owner. Attendance: on hold.
6. Watch AI cost (monthly limit $10, Azure only, two colleges).

## 6. Material made for the owner
- **Guides** (sources in `docs/guides/`, render PDFs with
  `node docs/guides/render-pdf.js <html> <pdf>`; the student guide is one A4 page, staff
  guide two): student guide and staff guide, also shared as private claude.ai pages
  (student https://claude.ai/artifact/Q34jxbqwsgnf6yen6teE7j, staff
  https://claude.ai/artifact/UCpQCj3J6kcPYdzKDmvp1U). Keep them in step with any rule change.
- **Certificate** (`docs/certificate/`, A4, 30 circles of 27 mm, 25 mm stickers).
- First-week report and example journey pages exist only as claude.ai pages from the
  phase 3 session.
- BMC interview ratings sheet was analysed (coarse bands, many blank forms); the owner
  said to ignore scores.

## 7. Local testing (rebuild in a fresh container)
1. `apt-get update && apt-get install -y mariadb-server` (update first, or the package is
   not found). `mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld; mysqld_safe &`.
   Create database `eb`, user `eb` / `ebpass`. The servers stop between turns at times:
   restart them when a test says "connection refused".
2. Copy the app files to a scratch folder; write `config.php` from `config.sample.php`
   with that database and `TEACHER_KEY='setup123'`.
3. In the scratch copy only: Azure URL in `score.php` -> `http://127.0.0.1:8098/azure/`,
   Gemini URL in `score_gemini.php` -> `http://127.0.0.1:8098/gemini?key=`. Run
   `php -S 127.0.0.1:8098 docs/dev/mock-router.php` and
   `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099` in the scratch copy.
4. Create the admin via the setup screen, then test with Playwright (Chromium is
   pre-installed; never run `playwright install`). Check phone width (390 px).
5. To test past weeks, set `rules_v2_start`, `stars_start` and `final_at` in
   `app_settings` and insert attempts with past `created_at`. Useful checks: points for a
   student across the 5-pass limit; old vs new rules at the boundary; stars and awards over
   3 weeks (no Champion twice running, Breakthrough once only); Absent redraw; final board
   frozen and unchanged after new readings. The phase 3 test scripts were in a temporary
   folder and are gone.

## 8. Deploy checklist for every change
1. Test locally. 2. Update `DEPLOY.md` and `REWARDS-PLAN.md` if affected. 3. New PHP file?
Add it to `.cpanel.yml`. 4. Commit on a branch, push; merge to `main` when the owner says.
5. Tell the owner: Update from Remote > Deploy HEAD Commit, and what to check on the site.
