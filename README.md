# ibird-ai-support-agent
AI Support Agent WordPress plugin — iBird Bahrain

## Status: Phase 1 + 1b (no AI calls yet)

Website support chat that answers without Gemini, plus live hand-off to the team:

- **Chat widget** on every page (EN / Arabic RTL, switchable). A ~2 KB launcher; the chat itself loads only when opened. Hidden on cart and checkout by default.
- **Find a product**: WooCommerce search that understands budgets ("incubator under 60", «فقاسة أقل من 60»), "in stock", and a word → category list. Results as product cards with *View* / *Add to cart*.
- **My warranty**: serial, invoice or order number **+ the mobile used at purchase**, checked against iStock Suite invoices (serial and warranty per line). Nothing is shown unless the mobile matches.
- **My order**: WooCommerce order status by order number + mobile.
- **Talk to a person**: hand-off to the team when chat is open, with push to the iBird app (iStock Suite `ISB_Push`) and an optional e-mail copy. Otherwise a **WhatsApp** button with the chat reference prefilled.
- **Availability**: working hours, holidays, stop, snooze and on-duty, controlled from the iBird app (REST) or wp-admin.
- **Saved answers** (taught from the iBird app or wp-admin): question wordings + your exact reply in EN / AR, with an optional photo, link or product. Sent word for word on a close match; offered as *"Did you mean …?"* chips when nearly close.
- **Training from the iPhone app** ([APP-INTEGRATION §5–6](docs/APP-INTEGRATION.md)): *Save as answer* on a team reply, *To teach* (questions the assistant couldn't answer), *Try it*, answer editor with camera photo, settings and stats.
- **wp-admin**: *AI Support → Inbox* (reply, release, close, continue on WhatsApp, availability bar), *Answers* (list, editor, To teach, Try a question) and *Settings*.

Gemini answers and the photo Case Library are Phases 2–3 ([SPEC-v3](docs/SPEC-v3.md) §14).

## Requirements

- WordPress 6.0+, PHP 7.4+, WooCommerce.
- **iStock Suite** with the read-only sales lookups `isb_bridge()->find_sale_by_serial()` / `find_sale_by_number()` for the warranty check, and 3.6.136+ (`ISB_Push`) for hand-off alerts on phones. Without them the chat still works: warranty shows "ask our team", and hand-offs appear in the wp-admin Inbox (and the optional e-mail).

## Install

1. Copy this folder to `wp-content/plugins/ibird-ai-support-agent` and activate.
2. *AI Support → Settings*: WhatsApp number, working hours, holidays, product-search words.
3. Each staff member switches **on duty** (iBird app, or *I'm on duty* in the Inbox). With nobody on duty, customers get the WhatsApp button.

## Docs

- **[iBird app guide](docs/IBIRD-APP-GUIDE.md)** — hand this to the iBird iPhone app team: the Support, Train and Manage screens, every route with real example responses, pushes, errors, EN/AR labels and an acceptance checklist.
- [Spec v3](docs/SPEC-v3.md) — **current plan.** Gemini free tier, zero-AI answer layer first, item search, warranty check from iStock Suite invoices, photo Case Library, live 1:1 hand-off in the iBird app with availability / snooze and WhatsApp fallback.
- [App integration](docs/APP-INTEGRATION.md) — what the plugin provides to the iBird iPhone app: hand-off pushes, one-to-one chat and availability REST routes.
- [Spec v2](docs/SPEC-v2.md) — superseded by v3 (Gemini File Search, Approved Answers layer, citation gate).
