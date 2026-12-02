# iBird app: Support, Train and Manage screens

**For the iBird iPhone app team.** Everything the app needs to add customer support to the app,
using the **AI Support Agent 2.x** WordPress plugin on the iBird website (it replaces 1.x in place).
The server side is built and tested; this page is the whole contract. No other document is needed.

## What the app adds

| Tab | Who | What it does |
|---|---|---|
| **Support** | all staff | Website chats handed to the team: a list, one-to-one chat with the customer, and the switch for when customers can reach a person (stop, snooze, on duty, working hours) |
| **Train** | all staff | Teach the website assistant: questions it couldn't answer, saved answers (text in English / Arabic + photo from the camera), knowledge notes, **photo cases** (photos → AI analysis → discussion → case card), and "Try it" to see what a customer would get |
| **Manage** | admins edit, staff read | This week's numbers, the assistant's settings, Gemini (key, limits, today's use) and plugin updates |

How it fits together: customers chat on the website. The assistant answers what it can (saved
answers, product search, warranty and order checks, Gemini answers from your own products, pages and
notes, and photo checks against solved cases). When a customer asks for a person, the chat is
**handed off** to the team and every staff phone gets a push. The first staff member to reply
**takes** the chat; from then on only their phones are notified. When the team is off (outside hours,
stopped, snoozed, nobody on duty) customers get a WhatsApp button instead, and no pushes are sent.

---

## 1. Connecting

| | |
|---|---|
| Base URL | `https://YOUR-SITE/wp-json/aiagent/v1` (same site as the iStock routes `…/isb/v1`) |
| Auth | The app's existing iStock token, header **`X-Tic-Token: <token>`**. Same token as every other iStock / iRing screen; nothing new to log in to |
| Format | JSON in and out (`Content-Type: application/json`), except photo upload |
| Dates | ISO 8601 UTC, e.g. `2026-11-30T11:44:58Z`. Show in the phone's time zone |
| Errors | `{ "code": "aiagent_taken", "message": "Sayed is handling this conversation.", "data": { "status": 409 } }`. `message` is written for people: show it as is |
| Is the plugin installed? | `GET /app/settings`. **404** (`rest_no_route`) = plugin not installed or inactive → hide the three tabs |

**Caching.** The Train and Manage GET routes (`/app/answers…`, `/app/teach/unanswered`, `/app/settings`,
`/app/stats`) send `ETag` and `X-Ibird-Hash`, exactly like `/isb/v1/app/summary`. Send the last hash
back as `X-Ibird-Have` (or `If-None-Match`) and you get a bodiless **304** when nothing changed.
Chats use `since` / `after` instead (see §3).

**Who is an admin.** `GET /app/settings` returns `can_edit: true` for WordPress administrators.
Use it to show or hide admin-only controls (settings, working hours, take over).

## 2. Notifications

Already sent by iStock Suite (`ISB_Push`, 3.6.136+) to the phones the app registers for iStock
pushes. **Nothing new to register.**

| Event | Who gets it | Title / body |
|---|---|---|
| A chat is handed off | staff switched **on duty** in the app (everyone if nobody uses the duty switch) | `💬 Ali needs help` / the customer's last message (140 chars) |
| New customer message, nobody has replied yet | the same on-duty staff | `💬 Ali` / the message |
| New customer message after someone replied | **only that person's phones** (even if they went off duty) | `💬 Ali` / the message |
| After **Release** | back to the on-duty staff | `💬 Ali` / the message |
| Chat closed | nobody | |

Payload: `{ "type": "support", "conversationId": 42 }` → open the chat screen for conversation 42.

No new hand-offs (so no hand-off pushes) while chat is off (stopped, snoozed, holiday, outside
hours, nobody on duty): customers get the WhatsApp button instead. Chats already handed off carry on
and keep notifying as above.

**Built in the iBird app** (iring-online `native/`, build 115+): Support / Train / Manage as in this guide,
including chat photos, Save as case, knowledge notes, photo cases, Gemini in Try it, AI use, knowledge
index and updates. QA mock of these routes: `native/tools/qa/mock-aia-server.js`.

## 3. Support tab

### 3.1 Availability banner (top of the tab)

`GET /app/availability`:

```json
{
  "state": "online",
  "online": true,
  "until": null,
  "next_open_at": null,
  "last_action": "resume",
  "changed_by": "Sayed",
  "changed_at": "2026-11-30T11:44:57Z",
  "on_duty": [ { "user_id": 1, "name": "Sayed", "has_device": true } ],
  "me_on_duty": true,
  "me_has_device": true,
  "push_ready": true,
  "schedule": { "sat": [["09:00","13:00"],["16:00","21:00"]], "sun": [["09:00","21:00"]], "mon": [], "tue": [], "wed": [], "thu": [], "fri": [] },
  "holidays": ["2026-12-16"],
  "wait_minutes": 3,
  "timezone": "Asia/Bahrain"
}
```

Banner text by `state` (first match wins on the server):

| `state` | Banner (EN) | Banner (AR) | Main button |
|---|---|---|---|
| `online` | Chat is on | المحادثة مفعّلة | Stop · Snooze |
| `stopped` | Chat stopped | المحادثة متوقفة | **Resume** |
| `snoozed` | Snoozed until {until} | مؤجلة حتى {until} | **Resume** |
| `holiday` | Holiday · opens {next_open_at} | عطلة · تفتح {next_open_at} | Stop |
| `closed_hours` | Outside working hours · opens {next_open_at} | خارج أوقات العمل · تفتح {next_open_at} | Stop |
| `no_staff` | Nobody on duty | لا يوجد موظف مناوب | (turn on "I'm on duty") |

Under it: *last change by {changed_by} {changed_at}* and *On duty: names*.

| Action | Call | Response |
|---|---|---|
| Stop | `POST /app/availability/stop` `{}` | the availability object |
| Snooze | `POST /app/availability/snooze` with `{"minutes": 15\|30\|60\|120}`, `{"until": "next_open"}` or `{"until": "2026-11-30T14:30:00Z"}` | the availability object (`state: "snoozed"`, `until`) |
| Resume | `POST /app/availability/resume` `{}` | the availability object |
| I'm on duty | `POST /app/duty` `{"on": true\|false}` | the availability object. **409 `aiagent_no_device`** when push is set up (`push_ready`) but none of this user's phones is registered for pushes: ask them to allow notifications, register, retry. `me_has_device` tells you in advance (`null` = push not installed) |
| Working hours (admins) | `POST /app/availability/settings` `{"schedule": {...}, "holidays": ["2026-12-16"], "wait_minutes": 3, "whatsapp_number": "97317000000"}` | the availability object. **400** with a message on a bad shift or date |

Snooze sheet: 15 min · 30 min · 1 hour · 2 hours · Until next opening · Pick a time.
Snooze ends by itself; nothing to do when it expires. Stop and snooze only block **new** hand-offs;
open chats carry on.

Working-hours editor (admins): per weekday, 0–4 shifts of `HH:MM`–`HH:MM` (a shift may run past
midnight, e.g. `20:00`–`02:00`); empty day = closed. Holidays: list of dates.

### 3.2 Chats list

`GET /app/conversations?filter=handoff|mine|all&since=&q=`

- **Waiting** (`filter=handoff`): handed off, nobody replied yet. Badge on the tab = this count.
- **My chats** (`filter=mine`): chats I'm handling.
- **All** (`filter=all`): last 100 chats, any status.
- `q`: search by reference (`S-1042`, customers quote it on WhatsApp), name or mobile.
- `since`: ISO time; only chats changed after it (use the newest `updated_at` you have).

```json
[
  {
    "id": 1,
    "ref": "S-1001",
    "customer": "Ali",
    "customer_mobile": "33334444",
    "status": "handoff",
    "assigned_user_id": 0,
    "assigned_name": "",
    "last_text": "My iB-48 shows E2 on the display",
    "last_at": "2026-11-30T11:44:58Z",
    "unread": 3,
    "customer_left": false,
    "whatsapp_url": "https://wa.me/97333334444?text=Hello%20Ali%2C%20this%20is%20Sayed%20from%20iBird%20about%20your%20website%20chat%20%28Ref%20S-1001%29.",
    "lang": "en",
    "verified_model": "iBird iB-48 Egg Incubator",
    "topic": "Can I return an opened incubator?",
    "handoff_at": "2026-11-30T11:44:58Z",
    "page_url": "https://YOUR-SITE/shop/",
    "updated_at": "2026-11-30T11:44:58Z"
  }
]
```

Row: name, `ref`, `last_text`, time of `last_at`, `unread` badge, tags: *Waiting* / *with {assigned_name}* /
*closed*, **Customer left** when `customer_left`, model when `verified_model` is set (the customer
passed the warranty check for that machine). `status` is `ai` (still with the assistant),
`handoff` or `closed`.

### 3.3 Chat screen

Header: customer, `ref`, mobile, model, *You are handling this chat* / *{name} is handling this chat* /
*Waiting for a reply*. Buttons: **Continue on WhatsApp** (opens `whatsapp_url`; offer it especially
when `customer_left`), **Release** (holder or admin), **Close**.
One conversation: `GET /app/conversations/{id}` (same fields as a list row).

Messages: `GET /app/conversations/{id}/messages?after=<last message id>`. Reading marks the chat read.

```json
[
  { "id": 3, "from": "customer", "staff_name": "", "text": "🛡 IBX-0007 · •••• 4444", "summary": "", "layer": "customer", "at": "…" },
  { "id": 4, "from": "ai", "staff_name": "", "text": "iBird iB-48 Egg Incubator, bought 22/08/2026. Warranty active until 22/08/2027 (265 days left).\nSerial: IBX-0007\n\nNeed help with it? Describe the problem, or talk to our team.", "summary": "", "layer": "warranty", "at": "…" },
  { "id": 5, "from": "system", "staff_name": "", "text": "Thanks Ali! Your chat is with our team now. Someone will reply here shortly.", "summary": "", "layer": "handoff", "at": "…" },
  { "id": 6, "from": "customer", "staff_name": "", "text": "My iB-48 shows E2 on the display", "summary": "", "layer": "customer", "at": "…" },
  { "id": 7, "from": "system", "staff_name": "", "text": "Sayed joined the chat.", "summary": "", "layer": "handoff", "at": "…" },
  { "id": 8, "from": "staff", "staff_name": "Sayed", "text": "Hi Ali, please check the sensor cable behind the fan.", "summary": "", "layer": "human", "at": "…" }
]
```

| `from` | Show as |
|---|---|
| `customer` | Customer bubble (left in English, right in Arabic) |
| `ai` | Assistant bubble, lighter style; show `summary` (e.g. *Products shown: …*) in small text under it |
| `staff` | Team bubble with `staff_name` |
| `system` | Small centred note |

Text is plain (keep line breaks). Customers may write in Arabic: use natural text alignment per bubble.

Two more fields on a message:

- `photo_url`: the customer sent a photo (`text` may then be empty or a caption). Load it **with the
  app token** (`X-Tic-Token` header), or as `photo_url + "?t=<token>"` where an image view can't send
  headers. Customer photos are private: never cache them outside the app.
- `case_id`: the assistant matched the customer's photo to that saved case (§4.6); `summary` says which.

Header button **Save as case** → `POST /app/conversations/{id}/save-case` → **201** with a draft case
(the customer's photos they agreed to share, and the chat as the first note) → open the case (§4.6).
Photos the customer didn't agree to share are left out, and the note says so.

**Reply**: `POST /app/conversations/{id}/reply`

```json
{ "text": "Hi Ali, please check the sensor cable behind the fan.", "client_uuid": "6F1C2B9E-0A7D-4C55-9D3E-1B2A3C4D5E6F" }
```

→ the saved message (`from: "staff"`). Make a new `client_uuid` (8–64 letters, digits, `-`) per
message and keep it across retries: a repeated `client_uuid` is ignored, so the outbox can resend safely.

- The first reply **takes** the chat (others now see *with {name}*; the customer sees *Sayed joined the chat*).
- **409 `aiagent_taken`** (`data.assigned_user_id`): someone else is handling it. Admins may resend with
  `"take_over": true` after asking *"Take over this chat?"*.
- **409 `aiagent_closed`**: the chat is closed; it reopens with the assistant if the customer writes again.

`POST /app/conversations/{id}/release` → `{ "ok": true }`: back to *Waiting*, the next customer
message alerts everyone. `POST /app/conversations/{id}/close` → `{ "ok": true }`: the customer sees
*This chat was closed by our team*. Both answer **409** when someone else holds the chat and you're not an admin.

**Save as answer**: long-press a **team** bubble → `POST /app/answers/from-message {"message_id": 8}` →
**201** with a **draft** answer (question = the customer's message before it, answer = that reply,
in the chat's language) → open the answer editor (§4.3). Only `staff` messages can be used
(400 `aiagent_bad_message` otherwise).

### 3.4 Refresh

| Where | How often |
|---|---|
| Chat screen open | `messages?after=` every 3 s; every 10 s after a minute without new messages |
| Support tab open | list every 10 s with `since`; availability every 30 s |
| Background | none; pushes bring the user back |

## 4. Train tab

### 4.1 To teach

`GET /app/teach/unanswered?days=30` → questions customers asked that the assistant couldn't answer,
grouped by wording, most asked first:

```json
[ { "key": "1347dae3c6727af4", "text": "Can I return an opened incubator?", "lang": "en", "count": 2,
    "last_at": "2026-11-30T11:44:58Z", "conversation_id": 1, "message_id": 1 } ]
```

- Tap → answer editor with this text as the first wording, in `lang` (English or Arabic field).
- Swipe → **Dismiss**: `POST /app/teach/dismiss {"key": "1347dae3c6727af4"}` → `{ "ok": true }` (hidden for good).
- An item disappears by itself once a live answer covers it.
- Show the count as a badge on the Train tab.

### 4.2 Answers list

`GET /app/answers?q=&status=live|draft&page=1&per_page=50` → `{ "items": [Answer], "total": 12, "page": 1, "pages": 1 }`.
Drafts first, then newest. Row: first wording, answer preview, photo thumbnail, *Draft* tag, *used N times*.

`Answer`:

```json
{
  "id": 2,
  "status": "live",
  "question_en": ["Can I return an opened incubator?", "return policy"],
  "question_ar": ["هل يمكن إرجاع فقاسة مفتوحة؟"],
  "answer_en": "Yes, within 7 days if it is not damaged. Keep the box.",
  "answer_ar": "نعم خلال 7 أيام إذا لم يكن متضرراً. احتفظ بالكرتون.",
  "link_url": "",
  "product_id": 0,
  "product_ids": [],
  "photo": { "id": 25, "url": "https://YOUR-SITE/wp-content/uploads/2026/11/aiagent-answer-2.jpg", "thumb": "https://…-150x150.jpg" },
  "uses": 4,
  "last_used": "2026-11-30T12:02:10Z",
  "source_conversation_id": 0,
  "updated_at": "2026-11-30T11:45:11Z",
  "updated_by": "Sayed"
}
```

### 4.3 Answer editor

| Field | Control | Notes |
|---|---|---|
| `question_en`, `question_ar` | list of wordings (chips: add / remove) | **At least one wording in total.** More wordings = matches more often. Tip text: *Add the ways customers ask it* |
| `answer_en`, `answer_ar` | multi-line text, Arabic field right-to-left | **At least one.** If one language is empty the other is sent |
| photo | camera / library | see below |
| `link_url` | URL (optional) | manual, video, page |
| `product_ids` | product picker, **one or several** (optional) | the customer also sees those products' cards (up to 4). Send a list `[10, 11]`; `[]` clears. The older single `product_id` still works. Product IDs are the WooCommerce IDs the app already uses for stock |
| `status` | Live / Draft switch | Draft = saved but not used on the website |

- New: `POST /app/answers` with the fields → **201** Answer.
- Save: `POST /app/answers/{id}` with **only the fields that changed** (`PUT`/`PATCH` also accepted).
  E.g. publish a draft: `{"status": "live"}`.
- Delete: `DELETE /app/answers/{id}` → `{ "ok": true }` (photo deleted too).
- **400 `aiagent_bad_answer`**: show `message` (*Add at least one question wording.* / *Add the answer in English or Arabic.*).

**Photo** (after the answer exists, so save first for a new answer):

- `POST /app/answers/{id}/photo` as **multipart** with field `photo`, **or** the raw image as the body
  with `Content-Type: image/jpeg` (also `image/png`, `image/webp`).
- Convert HEIC to **JPEG** on the phone, longest side about 1600 px, quality ~0.8. Max 8 MB.
- → the updated Answer (`photo.url`, `photo.thumb`). A new photo replaces the old one.
- Remove: `DELETE /app/answers/{id}/photo` → the updated Answer.
- 413 too large, 415 wrong type, 400 upload failed: show `message`.

### 4.4 Try it

A text box, an EN / ع switch, and a *Search products* toggle (sends `"intent": "search"`).

`POST /app/test {"text": "return", "lang": "en"}` → what a customer would get **now**; nothing is saved:

```json
{
  "layer": "suggest",
  "text": "Did you mean:",
  "payload": { "type": "suggest", "suggest": [ { "id": 2, "q": "Can I return an opened incubator?" } ] },
  "unanswered": false,
  "answer_id": 0,
  "candidates": [ { "id": 2, "question": "Can I return an opened incubator?", "score": 0.667 } ],
  "thresholds": { "send": 60, "suggest": 35 }
}
```

Optional `"use_ai": false` tests without Gemini (no quota used); by default Gemini is tried when
it would be on the website.

Show the reply like the website would: `text`, then by `payload.type`:
`ai` → Gemini answer: source links (`payload.sources[]: {title, url}`), photo, product cards;
`answer` → photo (`payload.photo`), link (`payload.link`), product card (`payload.items`);
`products` → product cards (`payload.items`: name, price, image, in stock);
`suggest` → the chips (`payload.suggest[].q`);
`form` → *Customer is asked for {payload.form}* (warranty / order / handoff);
`whatsapp` → *Customer gets the WhatsApp button*.

Then explain it in one line using `layer`:

| `layer` | Line |
|---|---|
| `ai` | Gemini answered from our sources (`ai.used` lists them, `ai.confidence`); if `ai.status` is `handoff`, `error` or `skipped`, show `ai.reason` / `ai.error` |
| `answer` | Sent saved answer #{answer_id} |
| `suggest` | Close to a saved answer: shown as "Did you mean" |
| `search` | Product search |
| `button` | Opened a form (warranty / order / talk to a person) or greeted |
| `handoff` | Team is off: WhatsApp button |
| `fallback` | **Not answered**: button *Teach this* → editor with this text |

List `candidates` with their match as a percentage (`score × 100`) against `thresholds`:
sent as is from `send` %, suggested from `suggest` %. Tap a candidate → open that answer to add the
customer's wording.

### 4.5 Knowledge notes

Longer reference text Gemini may answer from (returns policy, delivery, care guides, manual pages).
Products, pages and posts are read automatically; notes are for everything else.

| Method & path | Does |
|---|---|
| `GET /app/notes?q=` | `[Note]` |
| `POST /app/notes` `{title, body_en, body_ar, link_url, product_ids, status}` | **201** Note. Needs a title and the text in English or Arabic |
| `GET` · `POST` · `DELETE /app/notes/{id}` | One note; change only the fields sent; delete |
| `GET /app/knowledge` | `{counts: {product: {items, chunks}, page: …, note: …}, rebuilding, last_build, ai: {…}}` |
| `POST /app/knowledge` (admin) | Rebuild the index in the background |

`Note` = `{id, status, title, body_en, body_ar, link_url, product_id, product_ids, updated_at, updated_by}`. A note linked to several products (e.g. one cleaning guide for three incubators) is used on each of their pages. `link_url`
is shown to customers as the source of an answer.

Screen: list with search; editor with title, English and Arabic text (multi-line, Arabic right-to-left),
link, product, Live / Draft.

### 4.6 Photo cases

Solved problems with photos. A customer who sends a similar photo on the website gets the fix steps
and *"Did this solve it?"*. The flow on the phone:

1. **New case** (or *Save as case* from a chat) → **add photos** from the camera.
2. **Analyse** → the AI reads the photos (error codes, readings, damage) and posts its findings.
3. **Discuss** → tell the AI what you found or what fixed it; it answers looking at the photos.
4. **Finalise** → the AI drafts the case card in English and Arabic from photos and discussion.
5. Check and edit the card → switch to **Live**.

| Method & path | Does |
|---|---|
| `GET /app/cases?q=&status=live\|draft` | `[Case summary]` drafts first |
| `POST /app/cases` `{note?, title_en?, models?, …}` | **201** new draft case |
| `GET /app/cases/{id}` | Full case (below) |
| `POST /app/cases/{id}` | Change only the fields sent, e.g. `{"status": "live"}`. **400 `aiagent_bad_case`** when going live without a title and fix steps |
| `DELETE /app/cases/{id}` | Deletes the case and its photos |
| `POST /app/cases/{id}/photos` | Multipart `photo` (+ `role`: `symptom` / `fix` / `reference`) or the raw image body. **201** `{id, role, url, thumb, embedded}` |
| `DELETE /app/cases/{id}/photos/{photo id}` | Removes one photo |
| `POST /app/cases/{id}/analyze` | `{analysis, note, case}`. **400 `aiagent_no_photo`** without photos |
| `POST /app/cases/{id}/discuss` `{text}` | `{notes: [your note, AI reply]}`; if the AI is unavailable: `{notes: [your note], error}` |
| `POST /app/cases/{id}/finalize` | The case with the drafted card (still draft) |
| `POST /app/conversations/{id}/save-case` | **201** draft case from a chat (§3.3) |
| `GET /app/photos/{id}` | A customer's chat photo (auth; `?t=<token>` allowed) |

```json
{
  "id": 1, "status": "live",
  "title_en": "E2 error: humidity sensor", "title_ar": "خطأ E2: حساس الرطوبة", "models": "iB-48",
  "symptom_en": "Display shows E2", "symptom_ar": "تظهر E2",
  "cause_en": "Sensor cable loose", "cause_ar": "كابل الحساس مفكوك",
  "fix_steps_en": "1. Unplug the incubator.\n2. Reconnect the sensor cable.", "fix_steps_ar": "1. افصل الفقاسة.\n2. أعد توصيل كابل الحساس.",
  "warranty_impact": "Covered", "escalate_when": "If E2 stays after reconnecting",
  "photos": 1, "uses": 5, "solved_count": 4, "unsolved_count": 0, "matchable": true,
  "analysis": { "model_guess": "iB-48", "codes_read": ["E2"], "visible_symptoms": ["E2 on display"],
                "likely_causes": [ { "cause": "Humidity sensor unplugged", "confidence": 0.7 } ],
                "questions_to_ask": ["When did it start?"], "summary": "Display shows E2." },
  "media": [ { "id": 1, "role": "symptom", "url": "https://…/aiagent-case-1.png", "thumb": "https://…-150x150.png", "embedded": true } ],
  "notes": [
    { "id": 1, "from": "staff", "name": "Sayed", "kind": "note", "text": "Customer says the display shows E2", "at": "…" },
    { "id": 2, "from": "ai", "name": "AI", "kind": "analysis", "text": "Display shows E2.\nRead on the photo: E2\n…", "at": "…" },
    { "id": 3, "from": "staff", "name": "Sayed", "kind": "note", "text": "The sensor cable was loose. Reconnecting it fixed E2.", "at": "…" }
  ]
}
```

Screens: **list** (thumbnail, title, model, Live/Draft, *solved 4 · not 0*); **case** with a photo strip
(+ camera), the discussion as a chat (staff right, AI left; buttons *Analyse* and *Finalise* above the
input), and the card editor (EN / AR fields, models, Live switch). `matchable: false` on a live case
means its photos aren't indexed yet (no Gemini key or quota): show a warning.
Analyse, discuss and finalise use the daily **vision** allowance (default 15): on **503
`aiagent_quota`** say *"Today's AI photo allowance is used up; try after 11:00"*.

## 5. Manage tab

**This week**: `GET /app/stats?days=7`

```json
{
  "days": 7, "chats": 41, "customer_messages": 96, "handoffs": 6, "unanswered": 9,
  "replies_by_layer": { "answer": 30, "search": 22, "warranty": 8, "order": 5, "suggest": 7, "fallback": 9, "button": 11, "handoff": 2 },
  "answers_live": 24, "answers_draft": 3,
  "top_answers": [ { "id": 2, "question": "Can I return an opened incubator?", "uses": 14 } ]
}
```

Cards: chats · answered by saved answers (`answer`) · product search (`search`) · warranty / order
checks · handed to the team (`handoffs`) · not answered (`unanswered`, tap → To teach) · top answers.

**Settings**: `GET /app/settings`

```json
{
  "enabled": 1, "brand_name": "iBird",
  "greeting_en": "", "greeting_ar": "", "offline_en": "", "offline_ar": "",
  "whatsapp_number": "97317000000", "wait_minutes": 3, "notify_email": "",
  "synonyms": "فقاسة, فقاسات, حاضنة, incubator, incubators => incubators\nحلقة, حلقات, رينج, ring, rings => rings",
  "match_high": 60, "match_low": 35, "hide_on_checkout": 1,
  "defaults": { "greeting_en": "Hi! I can find products, …", "greeting_ar": "مرحباً! …", "offline_en": "Our team is offline right now. …", "offline_ar": "فريقنا غير متصل الآن. …" },
  "can_edit": true, "warranty": true, "push_ready": true
}
```

| Setting | Control |
|---|---|
| `enabled` | Chat on the website (switch) |
| `greeting_en` / `greeting_ar` | first message customers see; empty = `defaults.*` (show as placeholder) |
| `offline_en` / `offline_ar` | shown with the WhatsApp button when the team is off; empty = default |
| `whatsapp_number` | international digits, e.g. `97317000000` |
| `wait_minutes` | 1–60: after this long waiting for the team, the customer is also offered WhatsApp |
| `synonyms` | product-search words, one rule per line `word, word => category-slug` (multi-line text) |
| `match_high` / `match_low` | two sliders, *Send saved answer from* (20–100 %) and *Suggest from* (10–100 %, must be lower) |
| `notify_email` | optional e-mail copy of every hand-off |
| `hide_on_checkout` | hide the chat on cart and checkout |

More fields in the same object (Gemini, all editable by admins):

| Setting | Control |
|---|---|
| `ai_enabled` | Answer with Gemini from our data (switch) |
| `gemini_key` | **write-only**: send it to set (empty string removes it); never returned. `ai.key_set` says whether one is saved |
| `ai_rules` | Extra rules for the assistant (multi-line) |
| `ai_limit_chat` / `ai_limit_vision` / `ai_limit_embed` | Daily caps: chat answers, staff photo analyses, photo matches |
| `ai_visitor_day` / `ai_reserved_pct` | AI answers per visitor per day; % of chat answers kept for customers who verified a machine |
| `ai_model_chat` / `ai_model_vision` / `ai_model_embed` | Model IDs (admins only; defaults follow Google's "latest" models) |
| `case_match` | % photo similarity before a case is considered (40–99, default 70) |
| `photo_days` | Days customer photos are kept (unless shared and used in a case) |

`ai` (read-only) = `{enabled, key_set, models, quota: {day, resets_in_minutes, purposes: {chat|vision|embed: {used, limit, tokens, paused_until}}, last_error}}`.
Show today's use as three small bars; `paused_until` means Google said the free quota is used up.

**Updates**: `GET /app/update` (`?fresh=1` asks GitHub now) → `{installed, latest, update_ready, notes, can_update}`;
`POST /app/update` (admin) installs the latest release → `{success, updated, message}`. New releases also
install by themselves in the background unless that is switched off in wp-admin.

Save (admins): `POST /app/settings` with only the changed fields → the new settings.
`can_edit: false` → read-only screen. **400 `aiagent_bad_setting`** when *Suggest* ≥ *Send*.
`warranty: false` means the website can't check warranties (iStock Suite needs updating);
`push_ready: false` means hand-off pushes aren't set up (APNs key in iStock Suite). Show either as a warning.

## 6. All routes

| Method & path | Tab | Who |
|---|---|---|
| `GET /app/availability` | Support | staff |
| `POST /app/availability/stop` · `/snooze` · `/resume` | Support | staff |
| `POST /app/duty` | Support | staff |
| `POST /app/availability/settings` | Support | admin |
| `GET /app/conversations` · `GET /app/conversations/{id}` | Support | staff |
| `GET /app/conversations/{id}/messages` | Support | staff |
| `POST /app/conversations/{id}/reply` · `/release` · `/close` | Support | staff |
| `POST /app/answers/from-message` | Support → Train | staff |
| `GET /app/teach/unanswered` · `POST /app/teach/dismiss` | Train | staff |
| `GET /app/answers` · `POST /app/answers` | Train | staff |
| `GET` · `POST` · `DELETE /app/answers/{id}` | Train | staff |
| `POST` · `DELETE /app/answers/{id}/photo` | Train | staff |
| `POST /app/test` | Train | staff |
| `GET` · `POST /app/notes` · `GET` · `POST` · `DELETE /app/notes/{id}` | Train | staff |
| `GET /app/cases` · `POST /app/cases` · `GET` · `POST` · `DELETE /app/cases/{id}` | Train | staff |
| `POST /app/cases/{id}/photos` · `DELETE /app/cases/{id}/photos/{pid}` | Train | staff |
| `POST /app/cases/{id}/analyze` · `/discuss` · `/finalize` | Train | staff |
| `POST /app/conversations/{id}/save-case` · `GET /app/photos/{id}` | Support | staff |
| `GET /app/stats` · `GET /app/settings` · `GET /app/knowledge` · `GET /app/update` | Manage | staff |
| `POST /app/settings` · `POST /app/knowledge` · `POST /app/update` | Manage | admin |

## 7. Errors

| HTTP | `code` | Show |
|---|---|---|
| 401 | `isb_forbidden` / `aiagent_forbidden` | session expired → the app's usual re-login |
| 403 | `aiagent_forbidden` | *Only an administrator can …* (the `message`) |
| 404 | `aiagent_not_found` | item was deleted → refresh the list |
| 404 | `rest_no_route` | plugin not installed → hide the tabs |
| 409 | `aiagent_taken` | someone else is handling the chat (admins: offer take over) |
| 409 | `aiagent_closed` | chat closed |
| 409 | `aiagent_no_device` | allow notifications on this phone, then retry |
| 400 | `aiagent_bad_*`, `aiagent_empty`, `aiagent_upload` | show `message` next to the field |
| 413 / 415 | `aiagent_upload` | photo too large / not JPEG, PNG or WebP |
| 503 | `aiagent_quota` | today's AI allowance for that task is used up (resets 11:00 Bahrain) |
| 503 | `aiagent_paused` / `aiagent_busy` | Google said the free quota is used up / too many requests this minute: try later |
| 503 | `aiagent_no_key` / `aiagent_gemini` | no Gemini key / Google returned an error (`message` says which) |
| 400 | `aiagent_no_photo`, `aiagent_bad_case`, `aiagent_bad_note` | show `message` |

## 8. Labels (EN / AR)

| Key | English | العربية |
|---|---|---|
| Support tab | Support | الدعم |
| Train tab | Train | التدريب |
| Manage tab | Manage | الإدارة |
| Waiting | Waiting | بالانتظار |
| My chats | My chats | محادثاتي |
| All | All | الكل |
| Customer left | Customer left | غادر العميل |
| Continue on WhatsApp | Continue on WhatsApp | المتابعة على واتساب |
| Release | Release | إرجاع للانتظار |
| Close chat | Close chat | إغلاق المحادثة |
| Save as answer | Save as answer | حفظ كإجابة |
| Stop chat | Stop chat | إيقاف المحادثة |
| Snooze | Snooze | تأجيل |
| Resume | Resume | استئناف |
| I'm on duty | I'm on duty | أنا مناوب |
| Working hours | Working hours | أوقات العمل |
| Holidays | Holidays | العطل |
| To teach | To teach | بحاجة لتعليم |
| Saved answers | Saved answers | الإجابات المحفوظة |
| Customer asks | Customer asks | يسأل العميل |
| Our answer | Our answer | إجابتنا |
| Add wording | Add wording | أضف صيغة |
| Live / Draft | Live / Draft | مفعّلة / مسودة |
| Try it | Try it | جرّب |
| Teach this | Teach this | علّم هذه |
| Dismiss | Dismiss | تجاهل |
| Knowledge notes | Knowledge notes | ملاحظات المعرفة |
| Photo cases | Photo cases | حالات بالصور |
| Analyse | Analyse | حلّل |
| Finalise | Finalise | اعتمد |
| Save as case | Save as case | حفظ كحالة |
| Solved / not solved | Solved / not solved | حُلّت / لم تُحل |
| Today's AI use | Today's AI use | استخدام الذكاء الاصطناعي اليوم |
| Update now | Update now | حدّث الآن |

## 9. Acceptance checklist

- [ ] Tabs hidden when `GET /app/settings` is 404.
- [ ] A website chat asking for a person shows in **Waiting** and its push opens the chat.
- [ ] Replying takes the chat; a second staff member gets the 409 message; an admin can take over.
- [ ] Replies sent while offline go out once (no duplicates) when the phone reconnects.
- [ ] Release puts the chat back in Waiting; Close shows *closed* to the customer.
- [ ] *Customer left* appears ~2 minutes after the customer leaves the website; **Continue on WhatsApp** opens WhatsApp to them.
- [ ] Snooze 15 min → the website shows the WhatsApp button; it comes back by itself after 15 min.
- [ ] Stop / Resume; "I'm on duty" off for everyone → banner *Nobody on duty*.
- [ ] Admin edits working hours; a bad time shows the server's message.
- [ ] **Save as answer** on a team reply → draft opens in the editor with question and answer filled.
- [ ] A question asked twice on the website appears in **To teach** with count 2; teaching it removes it.
- [ ] Answer with a camera photo → the website shows the photo with the answer.
- [ ] **Try it**: "return" shows *Did you mean*; a full question shows the saved answer; nonsense shows *Not answered* with *Teach this*.
- [ ] Manage: staff see settings read-only; admin changes the greeting and the website shows it.
- [ ] Arabic UI: all screens right-to-left; Arabic answers right-aligned.
- [ ] A customer photo in a chat shows in the app (token header or `?t=`), and **Save as case** opens a draft case with it.
- [ ] Photo case: add a camera photo → Analyse shows codes read from the photo → Discuss → Finalise fills the card in EN and AR → Live.
- [ ] A customer sending a similar photo on the website gets the fix steps; *Yes, solved* raises `solved_count`.
- [ ] Knowledge note added in the app → **Try it** with a question about it shows a Gemini answer with the note as source.
- [ ] Manage shows today's AI use; with the allowance at 0, Analyse shows the "used up" message.
- [ ] Manage → Updates shows installed / latest; *Update now* (admin) installs a newer release.

## 10. Try the routes without the app

```bash
SITE=https://YOUR-SITE/wp-json/aiagent/v1
TOKEN=…   # the app's iStock token

curl -H "X-Tic-Token: $TOKEN" "$SITE/app/availability"
curl -H "X-Tic-Token: $TOKEN" "$SITE/app/conversations?filter=handoff"
curl -H "X-Tic-Token: $TOKEN" -H 'Content-Type: application/json' \
     -d '{"text":"return policy","lang":"en"}' "$SITE/app/test"
curl -H "X-Tic-Token: $TOKEN" -H 'Content-Type: image/jpeg' \
     --data-binary @photo.jpg "$SITE/app/answers/2/photo"
```

Plugin source and the full design: `SayedBaqer/ibird-ai-support-agent` (`docs/SPEC-v3.md`,
`docs/APP-INTEGRATION.md`).
