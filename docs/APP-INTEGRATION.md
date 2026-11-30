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

## 3. REST routes for the app (namespace `aiagent/v1`)

Use the same auth as the iStock app, so the app's existing token works:

```php
'permission_callback' => function ( WP_REST_Request $r ) { return ( new ISB_Rest() )->auth( $r ) === true; }
```

| Method & path | Returns / does |
|---|---|
| `GET /app/conversations?filter=handoff\|mine\|all&since=` | `[{id, customer, status, assigned_user_id, assigned_name, last_text, last_at, unread}]` |
| `GET /app/conversations/{id}/messages?after=<message id>` | `[{id, from: customer\|ai\|staff, staff_name, text, at}]` |
| `POST /app/conversations/{id}/reply` `{text, client_uuid}` | Saves the staff message and sends it to the customer. If `assigned_user_id` is 0, sets it to the current user. If another user holds it, returns **409**, unless they are an admin and pass `take_over: true`. Ignores a repeated `client_uuid`. |
| `POST /app/conversations/{id}/release` | `assigned_user_id = 0`; the next customer message notifies everyone again |
| `POST /app/conversations/{id}/close` | `status = closed` |

Answers from humans can also be offered as draft "approved answers" (see SPEC-v2).

## What the app will do once these exist

- A **Support** screen: hand-offs waiting, then *My chats*, then all chats.
- One-to-one chat with the customer. Replies are sent through the outbox, so they also work
  when briefly offline.
- Tapping a `support` notification opens that conversation.
