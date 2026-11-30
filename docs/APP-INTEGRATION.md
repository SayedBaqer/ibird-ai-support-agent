# Connecting the AI Support Agent to the iBird iPhone app

The iBird app (iStock Suite + iRing in one app) will show hand-off conversations and let staff
chat one to one with the customer. This page lists what the plugin must provide. The
notification side is already built in iStock Suite (`ISB_Push`, 3.6.136 and later).

## Rule

1. The AI can't answer, so the conversation is handed off. **Every** staff phone gets one alert.
2. The first staff member to reply **takes** the conversation (`assigned_user_id` = their WP user ID).
3. From then on, new customer messages notify **only that person's phones**. Nobody else is
   notified, and nobody else can reply unless an admin takes it over.
4. Released or closed conversations stop notifying.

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
| `GET /app/conversations/{id}/messages?after=<message id>` | `[{id, from: customer\|ai\|staff\|system, staff_name, text, summary, layer, at}]`. `system` = notes such as "Ali joined the chat"; `summary` = one line describing product cards the assistant showed. Reading marks the chat as read. |
| `POST /app/conversations/{id}/reply` `{text, client_uuid}` | Saves the staff message and sends it to the customer. If `assigned_user_id` is 0, sets it to the current user. If another user holds it, returns **409**, unless they are an admin and pass `take_over: true`. Ignores a repeated `client_uuid`. |
| `POST /app/conversations/{id}/release` | `assigned_user_id = 0`; the next customer message notifies everyone again |
| `POST /app/conversations/{id}/close` | `status = closed`. Release and close are allowed for the holder, an admin, or anyone when nobody holds the chat; otherwise **409** |
| `POST /app/conversations/{id}/save-case` | *Phase 3, not built yet.* Creates a **draft case** (Case Library, SPEC-v3 §4) from the conversation and its photos |

Answers from humans can also be offered as draft "approved answers" (see SPEC-v3 §5).

## 4. Availability: switching chat off from the app

Staff decide when customers can reach a person (SPEC-v3 §7). While chat is not online the plugin
creates **no hand-offs and fires no `aiagent_handoff` push**; the website shows a WhatsApp button instead.
Conversations already in hand-off continue.

| Method & path | Who | Does |
|---|---|---|
| `GET /app/availability` | staff | `{state, reason, until, next_open_at, changed_by, changed_at, on_duty: [{user_id, name, has_device}], me_on_duty, schedule, holidays, wait_minutes}` |
| `POST /app/availability/stop` | staff | Chat off until resumed |
| `POST /app/availability/snooze` `{minutes}` or `{until: "next_open"\|ISO time}` | staff | Off until that time, then back on automatically |
| `POST /app/availability/resume` | staff | Clears stop and snooze |
| `POST /app/duty` `{on: true\|false}` | staff | Sets the caller's on-duty switch. When iStock push is set up, turning it on from the app requires a registered push device (**409** `aiagent_no_device` otherwise); the wp-admin Inbox sends `source: "admin"` and skips this |
| `POST /app/availability/settings` `{schedule, holidays, wait_minutes, whatsapp_number}` | admin (`manage_options`) | Working hours (per weekday, one or more `["09:00","13:00"]` shifts), closed dates, wait limit, WhatsApp number |

`state` is one of `stopped`, `snoozed`, `holiday`, `closed_hours`, `no_staff`, `online`, checked in that
order (the first that applies wins; `online` only when nothing else does). Every change is written to
`availability_log`; the app shows it as a banner, e.g. *"Chat snoozed until 14:30 by Ali · Resume"*.

The website widget reads the same state from a public route (no auth, cached for 30 s):

| Method & path | Returns |
|---|---|
| `GET /widget/status` | `{online, state, next_open_at, whatsapp_url}`. No staff names |

## What the app will do once these exist

- A **Support** screen: hand-offs waiting, then *My chats*, then all chats; search by reference.
- One-to-one chat with the customer. Replies are sent through the outbox, so they also work
  when briefly offline.
- Tapping a `support` notification opens that conversation.
- *Customer left* badge with a **Continue on WhatsApp** button.
- **Availability** controls: status banner, Stop, Snooze (15 min / 30 min / 1 h / 2 h / until next
  opening / custom), Resume, my on-duty switch; working hours and holidays for admins.
- *Save as case* on a resolved chat.
