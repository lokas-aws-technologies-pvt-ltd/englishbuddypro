# Deploying via cPanel Git Version Control

## One-time setup
1. cPanel > Git Version Control > **Create**.
2. Toggle **Clone a Repository** ON.
3. Clone URL: `https://github.com/lokas-aws-technologies-pvt-ltd/englishbuddypro.git`
4. Repository Path: e.g. `/home/vna10l90oed1/repositories/englishbuddypro`
   (a fresh folder, NOT your web folder).
5. Create. cPanel clones the repo there.

## Point it at your web folder
Two options:

**A. Auto-deploy with .cpanel.yml (recommended)**
- Edit `.cpanel.yml` in the repo: set `DEPLOYPATH` to the real document root for
  `training.igiver.org/englishbuddypro` (check cPanel > Domains for the subdomain root).
- In Git Version Control, open the repo and click **Update from Remote**, then **Deploy HEAD Commit**.
  cPanel runs the tasks and copies the files into your web folder.

**B. No .cpanel.yml**
- Set the Repository Path in step 4 directly to the web folder (must be empty first).
  Then a pull updates the live files directly.

## First run
On the server, copy `config.sample.php` to `config.php` and fill in your
Azure + Gemini keys. This file is git-ignored, so pulls never touch it.

## Each update
Claude pushes a new version to GitHub. In cPanel: open the repo >
**Update from Remote** (pull) > **Deploy HEAD Commit** (if using .cpanel.yml). Done.

## Progress tracking / teacher analytics (one-time, optional)
Each finished attempt is saved to a MySQL database so students see their streak
and teachers can see who is practising. It is **optional** — if you skip this,
the app simply doesn't log (practice and scoring still work).

1. cPanel > **MySQL Databases**:
   - Create a database, e.g. `englishbuddy`.
   - Create a user with a strong password.
   - Add the user to the database with **ALL PRIVILEGES**.
   - Note the cPanel-prefixed names (e.g. `vna10l90oed1_englishbuddy`,
     `vna10l90oed1_ebuser`).
2. In `config.php` fill in `$DB_HOST` (`localhost`), `$DB_NAME`, `$DB_USER`,
   `$DB_PASS` (see `config.sample.php`).
3. Deploy. The `students` and `attempts` tables are created automatically on the
   first logged attempt — nothing else to run.
4. Students sign in once (class code + roll number, plus a password once
   "Passwords required" is on; see below). A "Change" button in Settings lets
   them switch.

## Backend (admin.php): logins, overview, students
Open `https://training.igiver.org/englishbuddypro/admin.php`.

1. **First time:** create the admin account. It asks for the setup passcode,
   which is `$TEACHER_KEY` in `config.php`, so only someone with server access
   can become admin. Choose your own username and password.
2. **Students** (built for phones): pick a class (a teacher with one class
   goes straight to it; the last class picked is remembered), type in
   **Find** (name or roll number), and tap a student's tile to open their
   page. Tiles are colour coded from the last 7 days (today and the 6 days
   before), with days practised and average score on each tile:
   **green** = practised on 3+ days and average 6.5+; **red** = no reading
   in 7 days, or average below 5; **amber** = in between; **grey** = never
   started. A legend shows how many are in each colour. Tiles are sorted
   worst first: grey, red, amber, green; within a colour, no practice in 7
   days first, then the lowest average. (The three numbers
   are `PC_TILE_*` at the end of `points_lib.php`.) Name, roll and class are changed there (history moves with the
   student). **Reset progress** and **Delete** are on the student page,
   admin only.
   **Student admin:** the admin adds students one at a time, or pastes /
   uploads a whole class (one per line: roll number, then name), and has the
   two sign-in switches. Admins and teachers (own classes only) get the
   student passwords: CSV, print slips, make missing passwords. Teachers
   cannot add, reset or delete students.
3. **Logins:** create a login per teacher and give it class codes. A teacher
   sees and manages only those classes. The password is shown once; they can
   change it under My account. Admins can reset passwords.
4. **Overview:** class progress (the old teacher dashboard), limited to the
   classes the signed-in person may see, with a class filter.

**Roster-only sign-in (ON by default):** a student can sign in only if they
are on the Students list. Students who already practised are on it
automatically; new students must be added first. Admins can switch it off on
the Student admin tab. Students who were removed are asked to sign in again.

The old shared teacher passcode no longer opens the dashboard; `teacher.php`
now needs a login.

## India time
The app runs on India time (IST, UTC+5:30) whatever time zone the GoDaddy server
uses. Days, streaks, the daily practice-point limit, the weekly leaderboard
(Monday 12:00 am) and the monthly AI limit (the 1st) all switch over at midnight
in India. Times shown in the backend are India time.

The first visit after deploying this moves the times already saved (practice,
sign-ins, gifts, AI checks) from the server's time zone to India time, once
(flag `tz_india` in `app_settings`). Nothing to do by hand.

## Backend on phones
The backend fits phone screens (tested at 360 and 390 px wide): all tabs show
as buttons on two rows, forms stack, Students, Logins, Gifts and Sentences
rows turn into cards with big buttons underneath, and nothing scrolls sideways.
Computers look the same as before.

## Backend: Keep me signed in (60 days)
The backend sign-in page has a **"Keep me signed in on this device for 60
days"** box. Ticked, that phone or computer stays signed in for 60 days, even
after closing the browser. Unticked, the sign-in ends when the browser closes
or after a while with nothing clicked (the server's session timeout).

- Tick it only on your own device, never on a shared college computer.
- **Sign out** forgets that device straight away.
- Changing your own password signs out your other kept devices (not the one
  you are using). An admin resetting someone's password, or removing their
  login, signs out all their devices.
- The cookie holds a random key; only its hash is stored (`staff_remember`
  table, created automatically). Nothing to set up.

## Student passwords (backend: Student admin tab)
Every student has a 6-character password of capital letters and digits, for
example `K7M3QP`. Confusing characters (0/O, 1/I/L, 5/S) are never used, and
capitals don't matter when typing.

- **Made automatically** when a student is added (one at a time or a pasted list).
  Students added before this update: click **Make missing passwords** once.
- **Download list (CSV)** opens in Excel: class, roll no, name, password.
  **Print slips** gives one cut-out slip per student with the app address,
  class code, roll number and password. Pick a class first to get just that
  class. Teachers only get their own classes.
- **New password** on a student's own page (Students tab, tap their tile)
  makes a new one, shows it, and signs that student's phones out.
- **Passwords required** (admin only) is **OFF** after deploy, so nobody is
  locked out. With it off, students can still sign in with class code and roll
  number only. Hand out the slips, then turn it **ON**. Phones already signed in
  are then asked for the password once.
- After 5 wrong passwords in a row, that student waits 10 minutes.
- Passwords are stored readable in the database, so the list can be downloaded
  again at any time. A correct sign-in gives the phone a private sign-in key
  (only its hash is stored); with passwords required, saving practice, gifts
  and AI checks all need that key.
- The database changes itself on first use (new `password`, `pw_fails`,
  `pw_locked_until` columns on `students` and a `student_sessions` table).
  Nothing to run by hand.

**After deploying:** Student admin tab > pick class > Make missing passwords >
Print slips (or Download list) > hand them out > turn on Passwords required.

## Class leaderboards
Points are the same as the students' gift bar (practice, personal bests and
mastery), worked out on the server in `points_lib.php`. Two boards per class:

- **This week:** points earned since Monday. It starts again every Monday, so
  everyone has a fresh chance at the top 3.
- **All time:** the full gift-bar total.

Top 3 get 🥇 🥈 🥉 and gold, silver and bronze rows. Equal points share a rank
(e.g. 1, 2, 2, 4).

- **Students (app):** "Class leaderboard" link on the gift card, closed by
  default. A student sees only their own class (the server takes the class from
  their sign-in). Shows the top 10 with name and roll number; students with no
  points are left out. Their own row says "You", and if they are below the top
  10 it is shown underneath. With passwords required, only signed-in phones can
  see it.
- **Backend (Leaderboard tab):** teachers see their own classes, the admin any
  class. Every student is listed, with "not started" for those with no points.
  **Full screen (projector)** opens a big view for the class (students with
  points only, refreshes every minute).
- Nothing to set up. New files: `points_lib.php`, `admin_leaderboard.php`
  (both in `.cpanel.yml`).

### Weekly winners (saved every Monday)
- When a week (Monday to Sunday) is over, each class's **top 3 for that week is
  saved** in the `weekly_winners` table. It never changes afterwards, even if
  students are deleted or the points rules change. Ties share a place, so a
  week can have more than 3 winners (1, 2, 3, 3). Students with 0 points that
  week are never winners.
- It is saved by the first visit after Monday (a student opening the
  leaderboard in the app, or anyone opening the Leaderboard tab). No scheduled
  task needed. The first time, every earlier week since the class started is
  saved too.
- **Backend: Leaderboard tab, "Weekly winners".** Weeks newest first (8 shown,
  "Show all" for the rest), with **Mark rewarded** next to each winner. The
  tick saves the date and who ticked it; **Undo** removes it. Teachers see and
  tick their own classes, the admin all. **Download winners (CSV)** has every
  week for the classes you can see, with the rewarded date and name.
- **Students (app):** the leaderboard card shows "Last week's top 3" for their
  class, with "You" on their own name.
- Tables `weekly_winners` and `weekly_saved` are created automatically.

## Sentences (backend: Sentences tab, admin only)
The app loads its sentences from the server (`library.php`), in the order set
here. The first time, the original 25 are loaded with their existing audio.

- **Add / edit:** sentence, level (Easy, Medium, Hard), up to two hard words,
  each with a short meaning. Hard words must appear in the sentence (the app
  underlines them by matching the word).
- **Voice:** on save, an Indian-English clip (Azure "Neerja") is made for the
  sentence and its hard words, using `$AZURE_KEY` / `$AZURE_REGION` from
  `config.php` (audio only; scoring uses Google). Editing the text makes a new
  clip. Without a key, those sentences use the phone's own voice.
  "Make missing voice clips" fills any gaps, e.g. after adding the key.
  Clips are saved in `uploads/audio/` (server only, never overwritten by deploys).
- **Reorder, retire, bring back.** Every sentence keeps its number (#) for good,
  so students' scores, mastery and the Overview stay correct; sentences are
  retired, never deleted. Changing a sentence a lot? Retire it and add a new one.
- If the server can't be reached, the app uses its built-in 25 sentences.
- `generate_audio.php` (the original one-time audio generator) is no longer
  needed.

## Gifts and points (backend: Gifts & points tab, admin only)
Students earn points for practising and more for improving; a full bar unlocks a
scratch card. Everything is set in the backend, no code edits needed:

- **Points rules:** gift steps (default 100, 250, 450, 700, 1000), then every +N
  (default 350); daily practice points (default 60); points per +1.0 personal
  best (default 10); mastery bonus (default 20). "Use defaults" restores them.
  Only the best 2 tries of a sentence count each day; very short takes earn
  nothing; personal bests and mastery have no daily limit.
- **Gifts:** card 1 = gift 1, card 2 = gift 2 ... the last gift repeats. Each
  gift has a name, a short line and a picture (JPG/PNG/GIF/WebP under 3 MB,
  shrunk to 512 px). Reorder, edit, replace or remove pictures, remove gifts.
  A won gift is stored on the student's card, so later edits never change it.
- Pictures are saved in `uploads/gifts/` on the server (not in GitHub; deploys
  never touch it). That folder must be writable by PHP; it is created
  automatically and blocks scripts from running.
- **Unopened gifts:** who has a gift waiting to be scratched.
- Old colour-theme gifts (from before) still show in students' collections but
  no longer change the app's colours.
- Settings > "Preview a scratch card" in the app shows the effect without saving.

## AI usage and spending limit (backend: AI usage tab, admin only)
Every paid AI pronunciation check is recorded (when, class, roll number, audio
length, tokens, estimated cost, success or error). Before each check the server
applies the limits set on this page:

- **AI pronunciation checks On / Off.**
- **Monthly limit (USD)**, default $5; 0 = no limit. Once this month's
  estimated spend reaches it, checks pause until the 1st of next month.
- **Checks per student per day**, default 0 (no limit).

When a limit applies, students still practise and get their free phone score,
with a short "pronunciation check is resting for now" note and no error.
The page shows this month's spend against the limit with a month-end forecast,
checks per day for 30 days, usage by class, the students using it most, and
recent failed checks (e.g. a missing Gemini key). Costs are estimates from
Google's usage counts ($0.30 text / $0.50 audio input, $2.50 output per million
tokens, including "thinking" tokens); the Google bill is the final figure.
Azure checks are estimated at $1.30 per hour of audio.

### Pronunciation check engine: Google or Azure (same page)
- **Pronunciation check engine: Google (Gemini) / Microsoft Azure.** Default
  Google. Change it and press Save: phones use the new engine from their next
  reading. A page already open on a phone is handed over by the server too
  (`score_gemini.php` passes the check to `score.php` and the other way round).
- Azure needs `$AZURE_KEY` and `$AZURE_REGION` in `config.php` (they are already
  there for the Indian voice clips). Use the Azure Speech resource on the
  **Standard (S0)** tier: the free F0 tier allows only 5 hours a month and few
  checks at once.
- **When Google or Azure says "too many requests" / "quota used up"** (HTTP 429,
  or 503 overloaded), students get the quiet phone score, not a red error. The
  server rests that engine until the time Google gives (at most 6 hours), or
  about a minute for Azure, so it doesn't keep asking. The page shows
  "Resting until …" and lists it under failed checks. Switching engine ends
  any rest on the engine you switch to.
- **When the server cannot reach Google or Azure at all** (address not found,
  connection or time-out failed, e.g. "Could not resolve host"), students also
  get the quiet phone score. That engine rests for 1 minute, and the Developer
  tab's AI call log shows the error and how long the server waited. An engine
  test on the Developer tab still shows the error in full.
- The monthly limit counts both engines together.
- **Google vs Azure** card: checks, failed checks and cost for each engine,
  today and this month, plus each engine's last successful check (the quickest
  way to see which engine is really doing the work). The failed-checks list
  also says which engine failed.
- Other errors (wrong key, wrong region) still show the red box on the phone
  and on this page, so they get noticed and fixed.

## Student page (backend: click a student's name)
Tap a student's tile on the Students tab, or click a name on the backend leaderboard or the weekly
winners list. It opens one page for that student (teachers: their own classes
only):
1. Class, roll, password, date added, last practice, sign-in state, phones
   signed in.
2. Summary: points and rank (all time and this week), readings, days
   practised and streak, 7-day average vs the 7 days before, sentences
   mastered, personal bests, AI checks today / this month.
3. Last 30 days chart: readings per day and the average score.
4. Skills: last 7 days vs all time (overall, confidence, flow, pronunciation,
   completeness, pace, pauses, filler words, start delay).
5. Sentences, weakest first, with mastered and pronunciation-mastered marks.
6. Words to practise (most often mispronounced or skipped).
7. Gift cards won, points to the next card, weekly wins with the
   "Mark rewarded" tick.
8. Readings: the last 5, or pick a date (with Previous day / Next day /
   Latest) to see every reading of that day. Download readings (CSV) gives
   every reading.
9. Actions: new password, unlock, sign out of all phones, print this
   student's slip, change name / roll / class. Admin only: **Reset progress**
   (clears practice, points and gifts) and **Delete student**, each with a
   confirm step.
10. **Staff notes:** private, never shown to students. Anyone who can see the
    student can add one; you can delete your own (admins any). Deleting a
    student deletes their notes.

The numbers come from the same code as the student's gift bar and the
leaderboard (`points_lib.php`), so they always agree.

## Developer tab (backend, admin only)
1. **System health:** the deployed version (from `version.txt`, written by
   `.cpanel.yml` on each deploy; the file is blocked from the web), PHP and
   database versions, India time check, `uploads` folder, which
   `config.php` keys are set (yes / no only, never the values; the Azure
   region is shown), one-time set-up steps.
2. **Failed AI checks:** today's failures (and how many checks there were in
   all). Pick another date, or use Previous day / Next day. Each row: time,
   engine, HTTP code, how long the server waited, audio length, student
   (class and roll, links to the student page; "engine test" for tests) and
   the error. Successful checks are not listed; their totals are on the AI
   usage page.
3. **Engine tests:** "Test Google (Gemini)" / "Test Microsoft Azure". The
   server makes the sentence "Please confirm your availability for Thursday."
   with the Azure Indian voice and sends it to that engine for a real check.
   No student audio. Works even when the engine is not the chosen one, is
   resting or AI is switched off; a passed test ends that engine's rest. Each
   test is a real check (a fraction of a cent, or a few seconds of Azure F0's
   free hours) and is logged as "engine test".
4. **Settings:** every stored setting, read-only, with its meaning.

## Read-only data access (`data_api.php`, for reports and assistants)
A key-protected address that returns the app's data as JSON, for a scheduled
report or an assistant that cannot sign in to the backend. **It only reads:**
the database connection is put in read-only mode (the database itself refuses
any write), GET only, and none of the app's set-up or "save the weekly
winners" steps run there.

**The key:** Developer tab (admin only) > **5 · Data access key** > **Make a
key**. The key is shown **once**; copy it then. Only its SHA-256 fingerprint is
stored (in the database, `app_settings` row `data_api_key`); it is not in git
or `config.php`, and nobody can read it back. **Make a new key** replaces it
(the old one stops working at once); **Turn off** ends access. Until a key is
made, the address answers 403.

Send the key as `?key=...`, or in a header `X-Api-Key: ...` or
`Authorization: Bearer ...` (a header keeps it out of server logs).

| Address | Gives |
|---|---|
| `data_api.php` | what is available |
| `?r=leaderboard&class=MJC&period=week` | This week board (also `all`, `lastweek`, or `&week=2026-12-07`); leave out class for every class |
| `?r=winners[&class=MJC]` | saved weekly winners with the rewarded tick; if last week is not saved yet, its top 3 is worked out (`"saved": false`) |
| `?r=students[&class=MJC]` | roster with readings, last practice, points, ranks, tile colour |
| `?r=student&id=3` | one student, every reading, gift cards, weekly wins |
| `?r=readings`, `?r=ai_calls` | with `&from=`, `&to=` (dates), `&limit=`, `&offset=` |
| `?r=classes`, `?r=table&name=attempts` | class list; any app table |

**Never returned:** staff password hashes, sign-in tokens (`student_sessions`,
`staff_remember`), the engine-test key, the data key's fingerprint.
**Off unless ticked** on the Developer tab: student passwords, private staff
notes.

## Student progress view
The "My progress" link under the gift opens the student's day streak, best
streak, sentences tried and mastered, a 7-day chart of tries per day (tap a day
for its tries and average), this week's average vs last week, and the gifts
they have won. It is closed by default so the gift stays the only goal on
screen. It comes from the same `rewards.php` call - nothing to set up. Without
the server the app falls back to the on-phone "Your session" card.

## Student settings (fixed) and AI scoring
Students have no switches. For everyone:

- Every reading is scored on the phone first (free). It also goes to **Google
  Gemini** (`score_gemini.php`), or to **Microsoft Azure** (`score.php`) when
  that engine is chosen on the AI usage page, for a pronunciation check, but only when the
  phone score is 7 or more, and not on a sentence whose pronunciation the
  student has already mastered (8+ on AI twice). If the AI check fails, the
  student still gets the phone score.
- Language is English (India); sound with results is on; light mode only.
- **`$GEMINI_KEY` must be set in `config.php`** on the server, or the AI check
  fails and students only get phone scores (or `$AZURE_KEY` / `$AZURE_REGION`
  when Azure is the engine).
- Developer info (backend contract, cost per attempt) is hidden. Add `?dev=1`
  to the app's address to see it.
- To tune: AI_GATE in index.html; PC_PRON_MASTER_SCORE / PC_PRON_MASTER_TIMES
  in rewards.php. These checks run in the app, so they save money in normal
  use but are not a hard spending cap.

## Indian voice audio (one-time)
The app plays pre-generated Indian-English MP3s (Azure "Neerja") for the hard
words and the Listen button, falling back to the browser voice if a clip is missing.

To create the clips:
1. In `config.php` add: `$GEN_SECRET = 'a-long-random-string';`
2. Deploy, then open once in a browser:
   `https://training.igiver.org/englishbuddypro/generate_audio.php?key=a-long-random-string`
3. It writes `audio/phrases/*.mp3` and `audio/words/*.mp3` using your Azure key
   (a few thousand characters — free tier). When it reports errors=0, you're done.
4. Delete `generate_audio.php` or leave it behind the secret.

## New points rules from 21 Dec 2026 (Part 1 of the rewards revamp)
The rules switch on by themselves at midnight starting **Mon 21 Dec 2026, India time**.
Deploying earlier is safe: until then the app behaves exactly as before. The full plan
is in `REWARDS-PLAN.md`.

**What changes at the switch**
- **Points restart from zero** and are worked out by the new rules (`points_lib.php`,
  `pc_compute_v2`): **10** for a day with 3 different sentences read, **20** to pass a
  sentence (the AI check scores 8+), **30 more** to master it (passed again on another
  day). The phone score earns no points of its own. Personal-best points, the "best 2
  tries" rule and the 60-point daily cap are gone.
- **Only Azure can pass a sentence** (`PC_V2_JUDGES`). At the switch the engine is set
  to Microsoft Azure automatically. Keep it there; if it is changed to Google, students
  can still practise but nobody can pass a sentence.
- **Daily limits per student:** at most **5 passes** earn points (after that her
  readings are not sent to AI), and "Checks per student per day" on the AI usage tab is
  the ceiling on all her AI checks. It is set to **15** automatically at the switch if
  it was 0. Only checks that worked count; a try that scores below 8 uses a check but
  not a pass.
- **Scratch cards are retired.** No new cards unlock; cards already won stay on the
  student's page in the backend. The Gifts tab still shows the old rules and gifts.
- **Student app:** the gift card becomes "Your points" with today's progress ("Today: 2
  of 3 sentences · Passes today: 1 of 5") and one next step. Mastered sentences are
  still skipped, and "New phrase" / "Next phrase" also skip a sentence passed today
  (it cannot earn more until another day).
- **Leaderboards:** "All time" means since the restart. The app no longer shows "Last
  week's top 3" for weeks played under the old rules; those winners (weeks of 7 and 14
  Dec) stay on the backend's Leaderboard tab > Weekly winners, for admin and teachers.
- **Weeks already played keep their old points.** Each saved week is scored by the
  rules it was played under.

**To move the date** (for example if the release is not ready): add the setting
`rules_v2_start` (a Monday, `YYYY-MM-DD`) in the `app_settings` table. Without it the
date is 21 Dec 2026. Moving it back after the switch is not supported.

**Check after the switch (Mon 21 Dec)**
1. AI usage tab: engine is Microsoft Azure, "Checks per student per day" is 15.
2. Open the app as a student: the card says "Your points", 0 points, "Today: 0 of 3
   sentences".
3. Read 3 different sentences: +10 points. A smooth reading that the AI scores 8+:
   "sentence passed", +20.
4. Leaderboard tab > Weekly winners: the week of 14 Dec is listed.

Not built yet (later parts): stars and the "Stars due" list, the three weekly awards,
the sentence bank, bands and final prizes.

## Stars and weekly awards (Part 2 of the rewards revamp)
New backend tab **Stars & awards** (`admin_stars.php`, in `.cpanel.yml`). New tables
`stars` and `star_weeks` are created automatically.

**When it starts.** The first time the new code runs, the start date is set to the next
Monday (or today, if today is a Monday): deploying on Sunday 20 Dec means stars count from
**Mon 21 Dec**, and the first stars and awards appear on **Mon 28 Dec**. The admin can
change the start date on the Stars & awards tab until the first week has been saved.

**What happens every Monday** (on the first visit after midnight, India time), for each
class and the week that just ended:
- **Weekly star** for every student with 4 or more practice days (a practice day = 3 or
  more different sentences read that day).
- **English Champion:** most points that week, among star earners; not won the week before.
  Ties: higher average AI score, then roll number.
- **Rising Star:** biggest rise in average AI (Azure) score over the week before, among
  star earners with at least 3 AI-scored readings in both weeks; not won the week before.
  If nobody qualifies, there is no Rising Star that week.
- **Breakthrough Star:** a random draw among star earners with 10 stars or fewer (before
  that week); each student wins it once, until everyone in the draw has won; not won the
  week before. **Absent: draw again** on the tab gives it to someone else.
- One award per student per week. Each award = a gift (Rs 40) and a bonus star.

**On the tab:** each week's awards and star earners with **Gift and star given** /
**Star given** ticks (and "Mark all weekly stars given"); totals still to hand over; and
each student's stars, band (Bronze 5-10, Silver 11-20, Gold 21+), stickers still to give
and practice days so far this week. Teachers see only their own classes.

**In the app:** the points card shows "Stars: 4 · Practised 2 of 4 days this week" and
"You earned a star! Collect it from your teacher" while stickers are not yet ticked. The
leaderboard shows last week's three awards instead of last week's top 3.

**Check on Mon 28 Dec:** Stars & awards tab lists the week of 21 Dec with its star
earners and awards; a student's app shows their stars.

## Final prizes on 15 May (Part 4 of the rewards revamp)
On the **Stars & awards** tab, the switch **Final prizes (15 May)**. A new table
`final_rows` is created automatically. No new files.

**Before the end:** the board shows "If the programme ended today": every student's
stars, band and place in the band, the prize they would get, the most improved list, and
the budget (weekly awards so far + final prizes vs Rs 15,000; certificates and stickers
not counted). It changes every day. CSV download for planning.

**The end of the programme** is **Sat 15 May 2027, 11:59 pm** (India time). The admin can
change it on that page until it has passed. At that moment:
- The last week (Mon 10 to Sat 15 May) is saved at once, counting only up to the end, with
  its stars and awards. No weeks after it are saved.
- Each class's final board is saved and **never changes again**. Staff tick **Prize given**
  for each prize; the CSV lists who was paid.

**Rules used** (from `REWARDS-PLAN.md` section 6): stars decide the band (Bronze 5-10,
Silver 11-20, Gold 21+); points (since 21 Dec) decide the place in the band (ties: more
stars, then higher average AI score, then roll number). Gold: Rs 2,000 for 1st, Rs 1,000
for everyone else. Silver: Rs 500 / 400 / 350, Rs 300 for everyone else. Bronze: Rs 250
each for the top 10. Most improved, Silver and Bronze only: Rs 500 / 300 / 200 for the
biggest rise in average AI score between the first and the last active weeks (an active
week has 3+ AI-scored readings; at least 4 active weeks needed; the first 3 and last 3
weeks are compared, or 2 and 2 when there are 4 or 5). Ties: more practice days.

**If the ceremony is on 15 May itself**, set the end earlier on that page (for example
Fri 14 May, 11:59 pm), so the board is final before the ceremony.

## Sentence bank (Part 3 of the rewards revamp)
No new files. On first load the `sentences` table gets a set number and focus words 3-5
(added automatically). Every existing sentence is Set 1. **Nothing changes for students
until a new set is imported and opened.**

**Sentences tab**
- **Sentence sets** table: how many sentences each set has, whether it is open, and how
  many still lack a voice clip. **Open Set N** opens the next set; **Close Set N** closes
  the last one (scores stay).
- **Import a set**: paste the rows from the review spreadsheet *with its header row*
  (select the cells in Excel or Google Sheets and copy), or lines
  `set | situation | sentence | word=meaning; word=meaning`
  (`docs/sentences/sets-2-to-5-draft.txt` is in this format). Every line is checked
  first; if any line fails, nothing is imported. Duplicates are skipped. Level is set from
  the set (1-3 Easy, 4-6 Medium, 7+ Hard).
- Each sentence has a **Set** field and up to **5 focus words**.
- **Make missing voice clips** now does 15 sentences per click (press again until done).
- **Sentence list (added 20 Dec, deployed):** one fold per set (click to open; Open all /
  Close all), a search box (sentence, focus word, meaning or `#number`; matching sets open
  with "N found"), and the arrows move a sentence only within its own set. After Edit,
  Save or an arrow the page reopens that set at the sentence.

**How students see sets:** Set 1, plus each open set they have unlocked by mastering
**80%** (20 of 25) of the set before. Mastered = passed on the AI check on two different
days (new rules, since 21 Dec), so every student starts again from Set 1. The app shows
"Set 1: 12 of 25 mastered" and "8 more to open Set 2", and a message when a new set opens.

**Phone score:** one short breath (up to 1.2 s) at each comma, semicolon or colon is no
longer counted as a pause, so longer sentences are not marked down for natural breathing.
(Affects Set 1 sentence 21, which has a comma.)

**Sets 2-5: approved, imported and voiced on 20 Dec 2026.** For later sets: import the approved rows, press Make missing voice
clips until every set shows no missing clips, read a few in the app, then press
**Open Set 2** (and later Open Set 3, ...).
