# Rewards revamp: plan (not built yet)

Status: **waiting for confirmation** of the open points in section 4. Nothing below is
in the code yet. Last updated 16 Dec 2026.

## 1. The 100-sentence journey (agreed)
- Target: 100 sentences in 4 sets of 25, one set a month.
- Mastered = 8 or more on two different days (today's rule).
- Earlier sets stay open, so a student who falls behind can catch up.
- When a student has mastered every sentence opened so far ("paused"):
  - no new curriculum sentences until the next set opens;
  - they keep earning **weekly points from revision** (the daily practice cap
    stops point-farming);
  - **5 challenge sentences** unlock: normal points, but they do not count towards
    the 25 a month or the 100.
- **No finisher bonus.**
- App message when paused (draft): "All 25 mastered! Next set opens 1 Feb. Keep your
  streak and weekly points going: revise, or try a challenge sentence."

## 2. Prizes and budget (agreed: Rs 15,000 per college)
Each college's weekly, monthly and all-time prizes come from its own Rs 15,000.
Proposed split for one college (the other mirrors it):

| Prize | Gifts | Amounts | Total | Share |
|---|---|---|---|---|
| Weekly top 3 x ~21 weeks (21 Dec to 15 May) | 63 | Rs 50 / 30 / 30 | Rs 2,310 | 15% |
| Monthly top 5 x 4 months (Jan to Apr) | 20 | Rs 300 / 250 / 200 / 150 / 150 | Rs 4,200 | 28% |
| All-time top 10 (frozen 15 May, 11:59 pm) | 10 | 1st 1,500 · 2nd 1,200 · 3rd 1,000 · 4th-10th 600 each | Rs 7,900 | 53% |
| Reserve (missed week, delivery) | | | Rs 590 | 4% |
| **Total** | | | **Rs 15,000** | |

## 2b. Effort stars (agreed in principle, 16 Dec 2026)
For students who keep trying but are not weekly toppers or mastering many sentences.

- **Every week:** the **top 3 by points** get a physical gift (amounts in section 2).
  **Everyone else who practised on at least 5 days that week** gets a **star**.
- A "day" counts if the student did at least 3 proper readings that day (readings too
  short or empty to score do not count, so tapping through does not earn a star).
- Stars are **stickers** stuck on the back of an **English Buddy certificate**, handed
  out by the teacher. Suggest giving the certificate at the start, with the empty star
  spaces printed, so students see the goal from day one.
- App: shows "Stars: 4 · Practised 3 of 5 days this week" and "You earned a star!
  Collect it from your teacher."
- Backend: a "Stars due this week" list per class with a "Handed over" tick (like the
  weekly winners), so the teacher knows whom to give a sticker.
- Cost: stickers + one printed certificate per student, about Rs 50-80 each
  (about Rs 1,500-2,000 per college), found by trimming the weekly gifts or reserve.
- Optional: a monthly **Most improved** prize (biggest rise in a student's own average
  score), about Rs 150 per college per month.

**Certificate levels (proposed):** at the end of the programme the certificate shows
a level by stars collected, so a student who stops part-way still has something to
show. With about 21 weeks left, a student can earn up to about 21 stars, so
suggested levels: **Bronze 5+ stars, Silver 10+, Gold 15+**.

## 3. What would be built (after confirmation)
1. Sentences tab: a set number (1-4) per sentence, opening date per set, and
   challenge sentences.
2. Student app: only opened sets; "18 / 25 this month · 43 / 100 overall"; the pause
   message; revision points; challenge sentences.
3. Leaderboards: a Monthly board (saved at month end, like weekly winners) and a Final
   board frozen on 15 May, in the app and the backend.
4. Rewards tracker in the backend: every weekly / monthly / final winner, gift amount,
   "Mark rewarded" tick, and Rs spent vs Rs 15,000 per college.
5. Data endpoint (data_api.php): monthly and final boards added.

## 4. Open points to confirm
1. **Calendar:** Set 1 = the current 25 (December); Sets 2, 3, 4 open 1 Jan, 1 Feb,
   1 Mar; then a catch-up stretch to 15 May?
2. **Monthly prizes:** Jan-Apr only, or December too? (December adds Rs 1,050 per
   college; other amounts would need trimming.)
3. **Weekly prizes start:** week of 21 Dec, or the current week?
4. **Ranking:** monthly by sentences mastered that month; all-time by total sentences
   mastered; points as the tie-break. Weekly stays by points. OK?
5. **Ties broken** so each board gives exactly 3 or 5 gifts (keeps the budget fixed)?
6. **Sentences to write:** 75 curriculum sentences (Sets 2-4) and challenge sentences
   (suggest 5 per set, 20 in total). Claude to draft all for review?
7. **In-app scratch cards** (virtual, earned by points): keep alongside the physical
   prizes, or retire?
8. **Colleges:** is each college exactly one class code, or can a college have several
   class codes that share one leaderboard and one budget?
9. **Stars for the weekly top 3:** do the top 3 also get a star (if they practised 5+
   days), or only the gift?
10. **Star threshold:** 5 practice days in the week (3+ proper readings a day). Too high
    for struggling students? Alternative: 4 days.
11. **Certificate:** how many star spaces (about 21 weeks left, so up to ~21 stars)?
    Use Bronze / Silver / Gold levels (5 / 10 / 15 stars)?
12. **Scratch cards:** retire them now that stars exist (see point 7)?
13. **Most improved** monthly prize: yes or no?

## 5. Decision log
| Date | Decision |
|---|---|
| 16 Dec 2026 | Pause = no new sentences, not no points: revision points continue, plus 5 challenge sentences. No finisher bonus. |
| 16 Dec 2026 | Budget is Rs 15,000 per college. |
| 16 Dec 2026 | Effort stars: weekly top 3 get a gift; everyone else who practised 5+ days that week gets a star sticker for their certificate. |
