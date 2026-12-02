# Connecting the AI Support Agent to the iBird iPhone app

> Building the app screens? Start with **[IBIRD-APP-GUIDE.md](IBIRD-APP-GUIDE.md)**: the same routes as a
> screen-by-screen guide with real example responses. This page is the short contract.

The iBird app (iStock Suite + iRing in one app) will show hand-off conversations and let staff
chat one to one with the customer. This page lists what the plugin must provide. The
notification side is already built in iStock Suite (`ISB_Push`, 3.6.136 and later).

## Rule

1. The AI can't answer and chat is on, so the conversation is handed off. Every phone of the staff
   switched **on duty** gets one alert (everyone, if nobody uses the duty switch).
2. The first staff member to reply **takes** the conversation (`assigned_user_id` = their WP user ID).
3. From then on, new customer messages notify **only that person's phones**. Nobody else is
   notified, and nobody else can reply unless an admin takes it over.
4. **Release** puts it back to the on-duty staff; **closed** conversations stop notifying.
5. While chat is off there are no new hand-offs (WhatsApp button instead), so no hand-off alerts.

iStock Suite (`ISB_Push`, 3.6.136+) does the sending and reads the on-duty list from
`AIA_Availability::on_duty_users()`.

## 1. Fire two actions (that's all the notifications need)

```php
// When the AI hands a conversation to humans (e.g. no citation, or the customer asks for a person):
do_action( 'aiagent_handoff', $conversation_id, $customer_name, $last_customer_message );

// Every new customer message in a conversation that is in hand-off:
do_action( 'aiagent_customer_message', $conversation_id, $assigned_user_id /* 0 = nobody yet */, $customer_name, $text );
```

iStock Suite sends them after the response has gone out, so the customer never waits. The push
payload is `{ "type": "support", "conversationId": <id> }`.

## 2. Store on each conversation

| Field | Meaning |
|---|---|
| `status` | `ai` / `handoff` / `closed` |
| `assigned_user_id` | 0 until a staff member replies |
| `updated_at` | for "changes since" polling |
| `ref` | short reference shown to the customer and in the WhatsApp text, e.g. `S-1042` |
| `customer_mobile` | asked before hand-off; used for *Continue on WhatsApp* |
| `last_seen_at` | last time the customer's widget checked in; older than 2 minutes = customer left |

## 3. REST routes for the app (namespace `aiagent/v1`)

Use the same auth as the iStock app, so the app's existing token works:

```php
'permission_callback' => function ( WP_REST_Request $r ) { return ( new ISB_Rest() )->auth( $r ) === true; }
```

| Method & path | Returns / does |
|---|---|
| `GET /app/conversations?filter=handoff\|mine\|all&since=&q=` | `[{id, ref, customer, status, assigned_user_id, assigned_name, last_text, last_at, unread, customer_left, whatsapp_url}]`. `q` searches by `ref` (customers quote it on WhatsApp). `whatsapp_url` opens the staff member's WhatsApp to the customer's mobile with a prefilled message. |
| `GET /app/conversations/{id}` | One conversation, same fields as the list (plus `customer_mobile`, `verified_model`, `topic`, `handoff_at`, `page_url`) |
| `GET /app/conversations/{id}/messages?after=<message id>` | `[{id, from: customer\|ai\|staff\|system, staff_name, text, summary, layer, photo_url, case_id, at}]`. `photo_url` (customer photo) needs the app token. `system` = notes such as "Ali joined the chat"; `summary` = one line describing product cards the assistant showed. Reading marks the chat as read. |
| `POST /app/conversations/{id}/reply` `{text, client_uuid}` | Saves the staff message and sends it to the customer. If `assigned_user_id` is 0, sets it to the current user. If another user holds it, returns **409**, unless they are an admin and pass `take_over: true`. Ignores a repeated `client_uuid`. |
| `POST /app/conversations/{id}/release` | `assigned_user_id = 0`; the next customer message notifies everyone again |
| `POST /app/conversations/{id}/close` | `status = closed`. Release and close are allowed for the holder, an admin, or anyone when nobody holds the chat; otherwise **409** |
| `POST /app/conversations/{id}/save-case` | Creates a **draft case** (Case Library, SPEC-v3 §4) from the conversation and the photos the customer agreed to share |

Answers from humans can also be offered as draft "approved answers" (see SPEC-v3 §5).

## 4. Availability: switching chat off from the app

Staff decide when customers can reach a person (SPEC-v3 §7). While chat is not online the plugin
creates **no hand-offs and fires no `aiagent_handoff` push**; the website shows a WhatsApp button instead.
Conversations already in hand-off continue.

| Method & path | Who | Does |
|---|---|---|
| `GET /app/availability` | staff | `{state, online, until, next_open_at, last_action, changed_by, changed_at, on_duty: [{user_id, name, has_device}], me_on_duty, me_has_device, push_ready, schedule, holidays, wait_minutes, timezone}` |
| `POST /app/availability/stop` | staff | Chat off until resumed |
| `POST /app/availability/snooze` `{minutes}` or `{until: "next_open"\|ISO time}` | staff | Off until that time, then back on automatically |
| `POST /app/availability/resume` | staff | Clears stop and snooze |
| `POST /app/duty` `{on: true\|false}` | staff | Sets the caller's on-duty switch (optional `source`: `focus`, `shortcut`, `admin`; logged). In an automatic duty mode it holds until the caller's schedule next starts or ends a shift. When iStock push is set up, turning it on from the app requires a registered push device (**409** `aiagent_no_device` otherwise); the wp-admin Inbox sends `source: "admin"` and skips this |
| `POST /app/duty/mode` `{mode: "manual"\|"shop"\|"mine", hours?: {sat: [["09:00","17:00"]], …}, combine?: bool}` | staff | `combine` (automatic modes): on duty only inside the hours **and** while the phone's last Focus / Shortcuts signal (`POST /app/duty` with `source` `focus`/`shortcut`) said available; that signal stays until the phone sends another (returned as `me_duty_combine`, `me_phone_available`). How the caller's duty is decided: the switch, the shop's working hours, or their own shifts (`hours`, same shape as `schedule`; shop holidays count as off). Clears any manual override. **400** `aiagent_no_hours` for `mine` with no shifts; **409** `aiagent_no_device` as above. Availability now also returns `me_duty_mode`, `me_duty_hours`, `me_duty_override_until`, `me_next_duty_change`, and `mode` per `on_duty` entry. Duty is worked out when read (no cron), so hand-off pushes follow the schedule |
| `POST /app/availability/settings` `{schedule, holidays, wait_minutes, whatsapp_number}` | admin (`manage_options`) | Working hours (per weekday, one or more `["09:00","13:00"]` shifts), closed dates, wait limit, WhatsApp number |

`state` is one of `stopped`, `snoozed`, `holiday`, `closed_hours`, `no_staff`, `online`, checked in that
order (the first that applies wins; `online` only when nothing else does). Every change is written to
`availability_log`; the app shows it as a banner, e.g. *"Chat snoozed until 14:30 by Ali · Resume"*.

The website widget reads the same state from a public route (no auth, cached for 30 s):

| Method & path | Returns |
|---|---|
| `GET /widget/status` | `{online, state, next_open_at, whatsapp_url}`. No staff names |

## 5. Training the assistant from the app

The assistant learns from **saved answers**: a question (several wordings, English and/or Arabic)
and the team's exact reply, with an optional photo, link and product. The website sends a saved
answer word for word when a customer's question matches it closely, and offers it as a
*"Did you mean …?"* chip when it is only close. No AI is involved, so a new answer works on the
website the moment it is saved.

Any staff member can train. GET routes carry `ETag` / `X-Ibird-Hash` and answer **304** to
`X-Ibird-Have` / `If-None-Match`, like the app's other screens.

| Method & path | Returns / does |
|---|---|
| `GET /app/answers?q=&status=live\|draft&page=&per_page=` | `{items: [Answer], total, page, pages}`, drafts first, then newest |
| `POST /app/answers` `{question_en: [..], question_ar: [..], answer_en, answer_ar, link_url, product_id, status}` | Creates; **201** with the Answer. Needs one wording and one answer text (either language). Wordings may also be one string with a line per wording |
| `GET /app/answers/{id}` | One Answer |
| `POST /app/answers/{id}` (also `PUT`/`PATCH`) | Changes only the fields sent, e.g. `{status: "live"}` to publish a draft |
| `DELETE /app/answers/{id}` | Deletes the answer and its photo |
| `POST /app/answers/{id}/photo` | Multipart field `photo`, **or** the raw image as the body with `Content-Type: image/jpeg\|png\|webp`. Max 8 MB; replaces the previous photo. Send JPEG from the camera (not HEIC) |
| `DELETE /app/answers/{id}/photo` | Removes the photo |
| `POST /app/answers/from-message` `{message_id}` | **Save as answer** on a team reply in a chat: creates a **draft** whose question is the customer's message before it and whose answer is that reply, in the chat's language. **201** with the Answer, ready to edit |
| `GET /app/teach/unanswered?days=30` | **To teach**: `[{key, text, lang, count, last_at, conversation_id, message_id}]`, customer questions the assistant couldn't answer, grouped by wording, most frequent first. A question drops off by itself once a live answer covers it |
| `POST /app/teach/dismiss` `{key}` | Hides one To-teach item for good |
| `POST /app/test` `{text, lang, intent?}` | **Try it**: what a customer would get now, nothing saved. `{layer, text, payload, unanswered, answer_id, candidates: [{id, question, score}], thresholds: {send, suggest}}`. `layer` is `answer`, `suggest`, `search`, `button`, `handoff` or `fallback` |

`Answer` = `{id, status, question_en: [..], question_ar: [..], answer_en, answer_ar, link_url, product_id, photo: {id, url, thumb} | null, uses, last_used, source_conversation_id, updated_at, updated_by}`.

Matching (for the Try-it screen's explanation): words are compared after removing common words and
unifying Arabic letter forms. An answer is **sent as is** from `match_high` % overlap (default 60) when
at least two words are shared, and **suggested** from `match_low` % (default 35). Adding more wordings
is the easiest way to make an answer match more often.

## 6. Managing the assistant from the app

| Method & path | Who | Returns / does |
|---|---|---|
| `GET /app/settings` | staff | `{enabled, brand_name, greeting_en, greeting_ar, offline_en, offline_ar, whatsapp_number, wait_minutes, notify_email, synonyms, match_high, match_low, hide_on_checkout, defaults: {greeting_en, …}, can_edit, warranty, push_ready}`. Empty texts mean "use the default" shown in `defaults` |
| `POST /app/settings` | admin | Changes only the fields sent; answers with the new settings. `synonyms` is the product-search word list, one rule per line: `word, word => category-slug` |
| `GET /app/stats?days=7` | staff | `{days, chats, customer_messages, handoffs, unanswered, replies_by_layer: {answer, search, warranty, order, suggest, fallback, …}, answers_live, answers_draft, top_answers: [{id, question, uses}]}` |

Working hours, holidays and the WhatsApp number also save through `POST /app/availability/settings` (§4).

## What the app will do once these exist

**Support tab**

- **Chats**: hand-offs waiting, then *My chats*, then all chats; search by reference.
- One-to-one chat with the customer. Replies are sent through the outbox, so they also work
  when briefly offline. Long-press a team reply → **Save as answer** (§5, `from-message`) → editor.
- Tapping a `support` notification opens that conversation.
- *Customer left* badge with a **Continue on WhatsApp** button.
- **Availability** controls: status banner, Stop, Snooze (15 min / 30 min / 1 h / 2 h / until next
  opening / custom), Resume, my on-duty switch; working hours and holidays for admins.

**Train tab**

- **To teach** list at the top with a count badge. Tap one → answer editor with the question filled
  in (in its language); swipe to dismiss.
- **Answers** list with search and a Live / Draft filter; drafts from chats show first.
- **Answer editor**: wordings as a list of chips (add / remove), answer text in English and Arabic
  (either may be empty), photo from the camera or library, optional link and product, Live / Draft switch.
- **Try it**: a text box and EN / ع switch; shows the reply exactly as a customer would see it, which
  layer answered, and the closest saved answers with their match %. One tap from a poor result to
  "Teach this".

**Manage tab** (admins edit, staff read)

- This week's numbers from `/app/stats`: chats, answered by saved answers / search / checks,
  hand-offs, unanswered; top answers.
- Settings: greeting and offline texts (EN / AR, with the defaults as placeholders), WhatsApp number,
  wait limit, product-search words, how strict matching is (two sliders), chat on the website on/off.

*Save as case* (photo Case Library) comes with Phase 3.

## 7. Chats from the iBird Store app (2.0.8)

The store app uses the public widget routes. `POST /widget/conversations` also takes
`source: "app"` with the item the customer picked from their orders: `item_name`, `order_number`,
`serial`, `warranty`, `warranty_state`, `product_id`, `topic` (`warranty` for a claim). With the
store app's `X-Shop-Token` (checked by iStock Suite) the chat is linked to the customer's account:
name and mobile are filled in, so `/handoff` needs no form.

The app list (`/app/conversations`) adds `source`, `context` (one line: claim · item · order · serial ·
warranty), `priority` (1 = claim on a running warranty, from a signed-in customer) and
`customer_account`; hand-offs with priority sort first. A staff reply to a linked customer fires
`do_action( 'aiagent_staff_reply', $conversation_id, $customer_user_id, $public_key, $staff_first_name, $text )`;
iStock Suite 3.6.142+ turns it into a push to the customer's store app (type `aichat`, `key`).
