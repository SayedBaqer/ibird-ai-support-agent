# ibird-ai-support-agent
**AI Support Agent 2.x**: the iBird website support chat (WordPress plugin), with training and live support from the iBird iPhone app.

## What it does

- **Chat on every page** (EN / Arabic RTL). A ~2 KB launcher; the chat loads when opened; hidden on cart and checkout.
- **Answers without AI first:** quick buttons, product search with cards ("incubator under 60", «فقاسة أقل من 60»), warranty check (serial / invoice / order number + mobile, from iStock Suite invoices), order status, and **saved answers** taught by the team (word for word, or *"Did you mean …?"*).
- **Gemini answers (free tier)** for what saved answers don't cover: one Flash-Lite call per question, only from your products, pages, posts and knowledge notes, with the source shown. No source, no answer: the customer is offered a person. Phone numbers, e-mails, serials and invoice numbers are masked before anything is sent. Daily caps keep it inside the free tier; when they're used up the chat keeps working without AI.
- **Photo troubleshooting:** customers send a photo; it is compared with **photo cases** the team solved (photos → AI analysis → discussion → case card in EN and AR), double-checked by Gemini, and the fix steps are sent with *"Did this solve it?"*.
- **Talk to a person:** live 1:1 chat in the iBird app (push via iStock Suite), with working hours, holidays, stop, snooze and on-duty; otherwise a **WhatsApp** button with the chat reference.
- **Trained and managed from the iBird app** ([app guide](docs/IBIRD-APP-GUIDE.md)) or wp-admin (*AI Support → Inbox · Answers · Cases · Knowledge · Settings*).
- **Updates itself from GitHub releases** (like iStock Suite and iRing).

## Requirements

- WordPress 6.0+, PHP 7.4+, WooCommerce.
- **iStock Suite** with `isb_bridge()->find_sale_by_serial()` / `find_sale_by_number()` for warranty checks, and 3.6.136+ (`ISB_Push`) for hand-off pushes to phones. Without them the chat still works (warranty: "ask our team"; hand-offs in the wp-admin Inbox).
- A free **Gemini API key** (Google AI Studio → Get API key) for Gemini answers and photo cases. Without a key everything else works.

## Install, or update from 1.x

The plugin lives in the folder **`ai-support-agent`** with the main file `ai-support-agent.php`, exactly like AI Support Agent 1.x.

- **Sites running 1.x** update to 2.x like any release (1.x installs new releases automatically). On the first run 2.x copies what 1.x learned: the Gemini key, WhatsApp number, notification e-mail, widget position, retention, persona and active rules, **taught examples → saved answers**, **manual chunks → knowledge notes**; it removes 1.x's scheduled jobs and reads the 1.x serial register as a warranty fallback. 1.x tables are left untouched (2.x uses its own `aia_*` tables); 1.x chat history is not converted. *Settings → Status* shows what was carried over.
- **New sites:** upload `ai-support-agent.zip` from the latest release (Plugins → Add New → Upload) and activate.

Then: *AI Support → Settings*: WhatsApp number, working hours and holidays, Gemini key (*Test connection*), product-search words. Each staff member switches **on duty** (iBird app, or *I'm on duty* in the Inbox).

## Releasing

Same as iStock Suite and iRing:

1. Bump the version in `ai-support-agent.php` (header `Version:` and `AIA_VERSION`) and push. **That's it:** `.github/workflows/release.yml` sees the new version, lints, builds `ai-support-agent.zip` and publishes release `vX.Y.Z` automatically (on pushes to `main` or `claude/**` branches). It does nothing if that version is already released or is not higher than the latest release.
2. Other ways, all still work: *AI Support → Settings → Updates → **Publish vX.Y.Z to GitHub*** from the site, pushing a tag `vX.Y.Z`, or *Actions → Release → Run workflow*.
3. Sites see it under Plugins and, unless switched off (*Settings → Updates*), install it in the background.

⚠️ Every release here reaches live sites automatically, including sites still on 1.x. Test on a staging site before bumping the version.

## Docs

- **[iBird app guide](docs/IBIRD-APP-GUIDE.md)**: hand this to the iBird iPhone app team. Support, Train and Manage screens, every route with real example responses, pushes, errors, EN/AR labels and an acceptance checklist.
- [Spec v3](docs/SPEC-v3.md): the design (free tier, answer ladder, warranty from iStock Suite, Case Library, hand-off and availability).
- [App integration](docs/APP-INTEGRATION.md): the short contract with the iBird app and iStock Suite push.
- [Spec v2](docs/SPEC-v2.md): superseded by v3.
