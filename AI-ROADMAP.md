# English Buddy: AI pronunciation checks, plan (Phases 0 to 3)

Status: **plan only.** Nothing in Phases 1 to 3 is built yet. Each phase starts
only when the project owner says "go ahead". Written 12 December 2026, from the
developer handoff "Pronunciation scoring and cost control" (v1.0) and the
discussion that followed. This file is not deployed to the live site.

---

## 1. Where things stand today (already live in the code)

| Item | Status |
|---|---|
| Every reading is scored on the phone first (free) | Done |
| AI check only for readings scoring 7+ and sentences not yet mastered | Done |
| Students keep the phone score if AI fails | Done for HTTP 429 (too many / quota) and 503 (overloaded): quiet "resting" note, no error |
| AI usage page: engine switch Google (Gemini) / Microsoft Azure | Done. Pages left open on phones are handed to the chosen engine by the server |
| AI on/off, monthly limit (USD), checks per student per day | Done. Daily counts reset at midnight India time |
| After a provider says "too many": that engine rests (Google: its retry time, max 6 h; Azure: about 1 min) | Done |
| Google vs Azure card (checks, failed, cost, last successful check per engine) | Done |
| Monthly limit counts both engines together | Done |
| Server cannot reach Google or Azure (address lookup, connection, time-out): quiet phone score, engine rests 1 min | Done (12 Dec 2026, after "Could not resolve host" errors for Azure on the live server) |
| Developer tab: system health, AI call log (HTTP code, time taken), engine test buttons (Google, Azure), settings | Done (12 Dec 2026). Engine tests use no student audio and end a rest when they pass |

**Known gaps in the live code** (Phase 1 fixes them):
- A Gemini **402 billing error** still shows students the red error box.
- When Azure F0's 5 free hours run out, Azure may answer 403. The code treats 403 as
  "key rejected" and shows the red box (to be confirmed with a test).
- Azure F0 handles **one check at a time**. In class, most checks get "busy", and today
  that pauses Azure for 60 seconds for everyone (students see no error, but few AI checks).
- Every Azure check is logged at the paid rate ($1.30/hour of audio), even on F0, so free
  checks use up the monthly limit.
- Error logs keep up to 200 characters of the provider's reply.
- Nobody has confirmed a successful live Azure pronunciation check yet.

**Current setup** (12 Dec 2026): engine = Microsoft Azure; Azure resource
`azure-engbuddy`, Central India, **F0** tier; Google billing case pending (Gemini
earlier reported free-tier quota errors, then 402).

---

## 2. Phase 0: decisions (no code)

### 2.1 Programme lead: may student audio go to Gemini?
What is sent to the AI company: the **voice recording** and the **sentence text**. No
name, roll number or class. Our server does not keep the recording.

| | Gemini free tier | Gemini paid tier | Azure (F0 or S0) |
|---|---|---|---|
| Cost | Free, about 500 checks/day | ≈ $0.0008 per check | F0 free 5 h/month; S0 ≈ $0.0018 per 5-second check |
| Recordings used to improve the provider's products? | **Yes**, may be reviewed by people | No | No |
| Provider's rule on personal data | **Don't send it** on unpaid services | Allowed under data terms | Allowed |
| Where processed | Not guaranteed | Not guaranteed | Central India |

Options:
- **A. Azure only.** Simplest privacy story; dearer once free hours run out.
- **B. Azure + Gemini paid.** Recommended if Gemini is wanted; Gemini paid is the cheapest paid route.
- **C. Gemini free allowed.** Not recommended for real students; fine for synthetic or staff test audio.

Also to confirm:
- **Age.** Are all students 18+? Under India's DPDP Act 2023, under-18s need a parent's consent, and Google restricts use involving under-18s.
- **Consent notice** in the app, wording approved by whoever advises Lokas or the colleges on legal matters. Draft:
  *"When your reading is smooth, your voice recording is sent to Microsoft Azure
  [and Google] for a pronunciation check. It is not stored by English Buddy."*

### 2.2 Budget owner
- Monthly cap for paid checks. Options discussed: **$10** (owner's figure) or **₹500** (handoff).
- Paid checks off until approved? (The handoff says yes.)

### 2.3 Azure set-up
One Azure **subscription** is enough. What may be added is a second **Speech resource** in it.

| Choice | In Azure | Free 5 h? | Code |
|---|---|---|---|
| 1. F0 only (now) | 1 resource on F0 | Yes | None |
| 2. Upgrade it to S0 | Same resource, tier changed | No, as far as we know (check pricing) | None |
| 3. **F0 + a second S0 resource** (chosen direction) | 2 resources, same subscription, both Central India | Yes, used first | Phase 1 |

- Only **one** free F0 Speech resource is allowed per subscription.
- Don't create extra subscriptions to get more free hours; Microsoft's terms forbid it.

### 2.4 Settings to change now (no code)
- AI usage → **Monthly limit: 10** (or the approved amount).
- AI usage → **Checks per student per day: 3** while on F0 only, so 5 hours last the month (see section 6).

---

## 3. Phase 1: Azure F0 first, S0 when busy (about 1 session)

**Routing for each smooth reading** (engine = Azure):
1. Try the **F0 slot**. If free, use F0 (free).
2. F0 slot busy, or F0 answers "too many requests": send the same recording to **S0
   straight away**, in the same request. The phone doesn't wait.
3. F0's monthly hours used up: send everything to S0 until F0 resets.
4. S0 budget reached, or no S0 key: F0 only, otherwise the quiet phone score.

**Build list:**
- **F0 slot:** one Azure F0 slot held in the database; it frees itself after 30 seconds if a request crashes. No 60-second pauses for "busy".
- **Optional setting:** "Wait up to N seconds for F0 before S0" (0 = straight to S0; 2 suggested, since an F0 check takes about 1 to 2 seconds).
- **Hard S0 budget cap:** the cost is reserved before each S0 call, inside a database transaction, so 30 checks at once can't go past the limit. This is the "absolute ceiling".
- **F0 logged as $0.** The monthly limit counts only paid checks.
- **Billing and quota errors are quiet:** Gemini 402, Azure quota used up and other billing errors give the quiet phone score. That route pauses until an admin test succeeds, and a red banner appears in the backend.
- **"Test engine" buttons** (F0, S0, Gemini separately). *Google and Azure buttons are built on the Developer tab (12 Dec 2026); Phase 1 adds the S0 button once there is an S0 resource.* Original plan: the server creates a sample sentence with the Azure Indian voice, scores it, shows the result and logs the usage. No student audio is used. This meets the handoff's first milestone and is the way to re-enable a paused route.
- **Google vs Azure card** shows F0 and S0 as separate rows.
- **Logs:** short reason codes instead of raw provider replies.

**The owner does:**
1. Create a Speech resource on **S0**, same subscription, **Central India**.
2. Add its key to `config.php` (exact line given at release). Keep the F0 key.
3. Confirm the S0 monthly budget.

**Tests (local, fake F0 and S0 servers, no real charges):**
- 30 readings at once: at most 1 on F0, the rest on S0, no errors, no duplicate charges.
- Budget almost used, 2 checks at once: only 1 allowed.
- F0 quota exhausted: everything goes to S0. S0 budget reached: quiet phone score.
- 402 / 403 quota: quiet for students, banner for admin, the Test button re-enables the route.
- Earlier test suites still pass.

---

## 4. Phase 2: automatic routing across all providers (2 to 3 sessions)

- **Per-provider switches and priority order** on the AI usage page, e.g. Azure F0 → Azure S0 → Gemini paid. Each provider starts **off** and is enabled after its Test button passes.
- **Free allowance tracking:**
  - Azure F0: audio seconds used this month against 18,000 (5 h), with the reset date. Check against Azure Monitor.
  - Gemini free (only if Phase 0 allows it): requests per day, resetting at midnight Pacific time; use the lower of the approved limit and the real quota shown in AI Studio.
- **One scoring address `score_auto.php`.** The app sends one reading ID per reading, so a resend never charges twice. The old addresses `score.php` and `score_gemini.php` keep working with the same controls.
- **Shared provider functions** (Azure, Gemini), so every path enforces the same checks. Each provider's error code (402, 403, 429, network) is kept apart internally.
- **Paid budget across all paid providers**, reserved before each call; paid routing switches off automatically at the cap.
- **Free capacity is re-checked on every reading**, so paid use stops as soon as free capacity returns.
- **"Checking pronunciation…"** shown while waiting; the label shows the provider actually used.

---

## 5. Phase 3: dashboard, scoring comparison, release (1 to 2 sessions)

- **AI usage dashboard:** remaining free allowance and reset times, spend by college (INR and USD), why checks fell back to the phone score, warnings at 75% and 90% of the budget. Actual billed amounts entered by hand next to the estimates.
- **Scoring comparison page (trainer):** the same 50 to 100 approved samples scored by each engine side by side, with differences near the 8/10 mastery line. The trainer approves before engines are mixed for points and rewards. Note: F0 and S0 are the same Azure model, so mixing those two is safe; Azure and Gemini are not.
- **Staging copy:** a separate folder on GoDaddy with its own database (the owner creates it in cPanel). Changes are tried there before the live site.
- **Release checklist:**
  1. Back up the live files and database, note the Git revision, confirm `config.php` is not deployed.
  2. Run the tests, then a small pilot, then the 30-student test. The budget owner approves before any paid traffic.
  3. If something goes wrong: switch off the affected route, or switch AI off entirely (phone scores keep working), and go back to the last tested build. Keep the usage records.

---

## 6. Numbers used in this plan (estimates; check against current price lists)

- A smooth reading is about **5 seconds** of audio.
- **Gemini paid:** about **$0.0008** per check (from our own usage figures).
- **Azure S0:** about **$1.30 per hour** of audio, so about **$0.0018** per 5-second check.
- **Azure F0:** 5 hours a month, about **3,600** checks of 5 seconds; one check at a time.

| Demand (50 students) | Checks/day | F0 alone lasts |
|---|---|---|
| 10 checks each | 500 | about 7 days |
| 5 checks each | 250 | about 14 days |
| 2 checks each | 100 | the whole month |

| Budget | Checks per month (approx.) |
|---|---|
| $10 on Azure S0 | 5,500 |
| $10 on Gemini paid | 12,500 |
| ₹500 on Azure S0 | 3,000 |
| ₹500 on Gemini paid | 7,000 |
| F0 + $10 S0 | about 9,000, roughly 6 per student per day |

Full demand at 10 checks a day for 55 students is about 16,500 checks a month, so
some readings will always get only the phone score unless the budget grows.

---

## 7. Not in this plan
- Attendance: **on hold**.
- Developer view in the admin: built separately (12 Dec 2026), see section 1. Quick switches (part 5) not requested.

## 8. Changes to this plan
Record the date and the decision here as Phase 0 answers come in.

| Date | Decision |
|---|---|
| 12 Dec 2026 | Direction for Azure: F0 first, S0 immediately when F0 is busy (instead of the phone waiting). |
| 12 Dec 2026 | Developer tab built (health, AI call log, Google/Azure engine tests, settings). Phase 1 itself still waits for a go-ahead. |
