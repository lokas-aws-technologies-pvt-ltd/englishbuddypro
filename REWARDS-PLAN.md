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

## 2b. Effort stars (agreed, 16 Dec 2026)
For students who keep trying but are not weekly toppers or mastering many sentences.

**The rule: at most one star per student per week.**
- A student earns the week's star by **either**:
  - practising on **at least 4 days** that week, **or**
  - finishing in the **weekly top 3** (they also get the gift from section 2).
  Doing both still gives **one** star, not two.
- A practice "day" counts if the student **attempted at least 3 sentences** that day,
  each a proper scored reading (readings too short or empty to score do not count, so
  tapping through does not earn a star).
- **Monthly top 5:** each gets **one extra star** that month (on top of the weekly stars).
- Most a student can earn: about **21 weekly + 4 monthly = 25 stars**.

**Example week:**

| Student | That week | Gift | Star |
|---|---|---|---|
| Priya | 1st place, practised 6 days | Yes | 1 |
| Kiran | 3rd place, practised 3 days | Yes | 1 (top place counts) |
| Ravi | 4 days, not top 3 | No | 1 |
| Meena | 4 days, low scores | No | 1 |
| Arjun | 3 days | No | 0 |

**Certificate:** stars are **stickers** stuck on a printed **Certificate of Effort**
(A4 landscape), given at the start so students see the goal from day one. It has
**3 rows of 10 star spots** (30 in all): Bronze row = stars 1-10, Silver row = 11-20,
Gold row = 21-30. Name, class, roll no., college, programme dates, and signature lines
for the class teacher and programme lead.

**Levels** (ticked by the teacher on 15 May):

| Stars | Level |
|---|---|
| 10 | Bronze (first row full) |
| 20 | Silver (second row full) |
| 21 or more | Gold |

**Why one star a week:** toppers are not rewarded twice for the same week (they already
get the gift); about 21 of the 25 possible stars come from regular practice, so a weak
student who turns up every week can reach Silver or Gold; the 30 spots never run out;
teachers tick yes or no per student per week.

- App: shows "Stars: 4 · Practised 2 of 4 days this week" and "You earned a star!
  Collect it from your teacher."
- Backend: a "Stars due" list per class (weekly stars and monthly extra stars) with a
  "Handed over" tick (like the weekly winners), so the teacher knows whom to give a
  sticker.
- Cost: stickers + one printed certificate per student, about Rs 50-80 each
  (about Rs 1,500-2,000 per college), found by trimming the weekly gifts or reserve.
- Optional: a monthly **Most improved** prize (biggest rise in a student's own average
  score), about Rs 150 per college per month.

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
9. ~~Stars for the weekly top 3~~ Decided: one star a week at most (section 2b).
10. ~~Star threshold~~ Decided: 4 practice days, 3 sentences attempted a day.
    Still to confirm: must the 3 be **different** sentences, or does reading the same
    sentence 3 times count?
11. ~~Certificate~~ Decided: 3 rows of 10 spots; Bronze 10, Silver 20, Gold 21+.
12. **Scratch cards:** retire them now that stars exist (see point 7)?
13. **Most improved** monthly prize: yes or no?

## 5. Decision log
| Date | Decision |
|---|---|
| 16 Dec 2026 | Pause = no new sentences, not no points: revision points continue, plus 5 challenge sentences. No finisher bonus. |
| 16 Dec 2026 | Budget is Rs 15,000 per college. |
| 16 Dec 2026 | Effort stars: weekly top 3 get a gift; everyone else who practised 5+ days that week gets a star sticker for their certificate. |
| 16 Dec 2026 | Stars changed: one star per week at most, for 4+ practice days (3 sentences attempted a day) or a weekly top-3 place; monthly top 5 get one extra star. Certificate: 3 rows of 10 (30 spots); levels Bronze 10, Silver 20, Gold 21+. |
