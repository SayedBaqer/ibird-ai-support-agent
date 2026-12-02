# ibirdbh AI Support Agent — Spec v3

Nov 30, 2026 · Sayed Baqer

## Summary

v3 turns the v2 design into one that runs on the **Gemini free tier**, is **linked directly to iStock Suite**, and lets the team
**switch live chat off, on a schedule or snoozed, from the iBird app**, sending customers to WhatsApp instead.

The v2 rules stay: the model never learns, the library grows; customer details are checked in PHP and never reach the model;
no source = no answer, hand off.

| Area | v2 | v3 | Why |
| --- | --- | --- | --- |
| Gemini plan | Free for Phase 1, paid at launch | **Free tier only**; paid is a later switch with no code change | Requirement: $0 running cost |
| Retrieval | Gemini File Search store | **Own MySQL index** (FULLTEXT + local vectors); File Search optional later | Each File Search answer is a model call and pulls in more tokens; own index gives exact top-3 control and scores for thresholds |
| Order of answering | Approved answers → Gemini | **Cost ladder**: buttons, product search, warranty check, cache and approved answers all run **before** Gemini, with no AI call | Most messages cost no quota |
| Product questions | File Search + `get_product_live` | **Item search** on WooCommerce (filters, live price/stock) shown as product cards; related content by `product_id` | Semantic search alone fails on "under 60 BD, in stock" |
| Post-purchase support | Verify serial in PHP (Mode B) | Verify **serial or invoice number + mobile** against **iStock Suite invoices**, which already hold serial and warranty per line | No new data entry; works for shop and website sales |
| Photos | Indexed in File Search | **Case Library**: staff upload a photo → AI analyses → staff discuss → final case saved → matched against future customer photos | Troubleshooting by photo |
| Hand-off | Ticket, reply by email/WhatsApp link | **Live 1:1 chat** in the iBird iPhone app with native push (already built: `ISB_Push`) | Real-time help |
| Availability | — | **Working hours, holidays, stop, snooze, on-duty**, set from the app; when off, customers get a **WhatsApp button** | Team controls when chat is open |
| Channels | Website + WhatsApp via n8n | **Website only** for customers (no customer app, no customer login); WhatsApp is only a `wa.me` link | Less to run; no WhatsApp API costs |

## Scope

- **Customers** use the website only: a chat widget on the WooCommerce site. No customer app, no customer account required.
- **Staff** use the **iBird iPhone app** (iStock Suite + iRing in one app) and wp-admin.
- **Depends on:** WooCommerce, **iStock Suite** (`isb_bridge()`, billing tables, `ISB_Rest` auth, `ISB_Push` from 3.6.136, currently on its `ios-app` branch), Gemini API (free tier).
- **Optional:** iRing Online (`iro_bridge()`) for ring-order status, in a later phase.

## Architecture

```mermaid
flowchart TD
    A[Customer on website<br/>chat widget] --> B[PHP guard<br/>mask PII · rate limits · quota guard]
    B --> C{Zero-AI layer}
    C -- quick button / product search /<br/>warranty check / cache / approved answer --> D[Reply, no Gemini call]
    C -- not answered --> E[Gemini Flash-Lite<br/>top-3 chunks from own index<br/>+ tools: search_products]
    E --> G{Source gate:<br/>answer cites our chunks?}
    G -- yes --> H[Reply + source line / product cards]
    G -- no --> I{Team available?<br/>hours · holiday · stop · snooze · on-duty}
    I -- yes --> J[Hand-off: push to iBird app<br/>first to reply takes it → 1:1 chat]
    I -- no --> K[WhatsApp button<br/>wa.me with ref + topic]
    J -- resolved --> L[Teach loop<br/>approved answer or new case]
    L --> C
```

WordPress is the source of truth for everything. Gemini is only called when the zero-AI layer can't answer.

## 1. The cost ladder (message pipeline)

Every message stops at the first step that can answer it.

| Step | Answers with | Gemini quota used |
| --- | --- | --- |
| 0 | **Quick buttons**: Find a product · My warranty · My order · Talk to a person | none |
| 1 | **Product search** on WooCommerce, shown as product cards | none |
| 2 | **Warranty / order check** (PHP against iStock Suite invoices), fixed EN/AR templates | none |
| 3 | **Reply cache**: same normalised question + same context answered recently | none |
| 4 | **Approved answers** matched with MySQL FULLTEXT (see §5) | none |
| 5 | **Gemini Flash-Lite** with the top 3 chunks (~200 tokens each) from the own index | 1 request |
| 6 | **Customer photo** → Case Library match (see §4) | 1 embedding + 1 Flash-Lite request |
| 7 | **Human** (or WhatsApp when the team is off) | none |

Expected: about 70% of messages end at steps 0–4.

## 2. Part A — Item search

**Tool `search_products( query, category, min_price, max_price, in_stock, attributes )`**

- Runs `WC_Product_Query` (or `isb_bridge()->search_products()` for title/SKU matches) with real filters; price and stock are read live, never from the index.
- **Zero-AI parsing first**: numbers ("under 60", "20 eggs") and an admin-editable synonym list, EN and AR (e.g. `فقاسة` → *Incubators*, `حلقات` → *Rings*), map most queries to filters without Gemini.
- Only when parsing fails is Flash-Lite called once with function calling to produce the filter arguments. The result is rendered as cards; no second model call to "write" the answer.

**Product cards**: photo, name, price, stock badge, *View* and *Add to cart*. A short templated line above the cards ("3 incubators under 60 BD in stock").

**Related content**: every knowledge item carries `product_id`, so a card can list its manual, guide or FAQ with no AI call.

**Photo product search** (phase 3): a customer photo of a part or ring is embedded and compared with product-photo embeddings.

## 3. Part B — Support with the customer's machine and warranty

### Verification (PHP only)

The customer gives **a serial number or an invoice / order number, plus their mobile number**.

- Look up `isb_document_items.serial` (one serial per unit; several per line separated by new lines) or `isb_documents.doc_number`.
- The mobile must match the invoice's customer (`isb_customers.mobile`, compared on normalised digits, last 8).
- Serials and invoice numbers are **sequential and guessable**, so **nothing is shown on a serial alone**. Lookups are rate limited (e.g. 5 per hour per visitor).
- Website orders are mirrored into invoices by `ISB_WooSync`, so one lookup covers shop and website sales. If a mirrored line has no serial, the order number + mobile path still works.

**Read-only methods on `isb_bridge()`** (added in iStock Suite, keeps this plugin off its tables; issued invoices only, drafts and voided ignored):

| Method | Returns |
| --- | --- |
| `find_sale_by_serial( $serial )` | `{ doc_id, doc_number, issue_date, status, phones[], item: { product_id, variation_id, name, sku, warranty, serial, serials[], qty } }` or null. Exact match on one serial of a line, case-insensitive |
| `find_sale_by_number( $number )` | Same document fields with `items[]`, by invoice number or by the WooCommerce order number it mirrors (`_isb_invoice_id`) |

`phones` are the digits of the customer's mobile and phone and the invoice's contact phone. They are only compared in PHP (last 8 digits), never shown or sent anywhere.

### Warranty

- Start = invoice `issue_date`. Period = the line's `warranty` value: `3 Months`, `6 Months`, `1 Year`, `2 Years`, `3 Years`, `Lifetime`.
- A custom or empty value → "warranty not recorded" → offer a person.
- Reply is a fixed template: *"iB-48 incubator, bought 12 Mar 2026. Warranty active until 12 Mar 2027 (102 days left)."*
- **Gemini only ever sees** "Verified owner of model iB-48, warranty active until 2027-03-12". Never the name, mobile, serial or invoice.
- The AI **never approves a claim**. For a warranty problem it collects photos and a description, runs the relevant case or procedure, and hands off with the tag `warranty`.

### Troubleshooting procedures

Short step lists per model written by staff (e.g. *Humidity too low*: water tray → sensor → fan), with optional "send a photo" steps.
The assistant walks the customer through them. Stored as knowledge items of `type=procedure` with `model`.

## 4. Case Library — photo troubleshooting

### Staff workflow (wp-admin, later the app)

1. **Upload** one or more photos with model and a short note (an error on the display, wiring, a candled egg, a damaged ring).
2. **Analyse**: Gemini returns JSON with `model_guess`, `visible_symptoms[]`, `codes_read[]` (text and error codes read off the photo), `likely_causes[]` with confidence, `questions_to_ask[]`.
3. **Discuss**: a thread on the case. Staff correct the AI, add what really fixed it, attach more photos.
4. **Finalise**: the AI drafts a **case card** (symptom, how it looks in photos, root cause, fix steps, models, warranty impact, when to escalate) in EN and AR; staff edit and set it **live**.
5. One click in a resolved hand-off chat: **"Save as case"** creates a draft from that conversation and its photos.

Free tier: steps 2–4 use **Flash** (~20 requests a day), only for staff.

### Indexing

- Each case photo gets an image embedding (`gemini-embedding-2`, 768 dimensions).
- The case card's symptom text gets a text embedding **in the same space**, so a customer photo can be compared with both.
- Embeddings are created once (Batch API when on paid tier) and only redone when the case changes (content hash).

### Customer photo flow

1. The widget resizes the photo in the browser (longest side ~1024 px, JPEG) and strips location data.
2. **One embedding call** for the photo. Cosine search in PHP against case photo and case text vectors, **limited to the customer's verified model** when known, plus FULLTEXT on the customer's words. Top 3 candidates.
3. **One Flash-Lite call** gets the customer photo, the 3 case cards and their thumbnails (low image resolution) and returns JSON: `relevant`, `matched_case_id` or null, `confidence`, `reply`.
   This call also rejects off-topic photos, so there is no separate check.
4. Why the second step: two photos of the same incubator with **different** faults look almost identical. Visual similarity finds candidates; the model's side-by-side comparison picks the right one.
5. Match → guided fix steps → "Did this solve it?". Each **yes** raises the case's rank; each **no** after the steps → hand off.
6. No match (score under threshold or `matched_case_id` null) → hand off. When staff resolve it → draft case. The library grows from real problems.

### Customer photos and consent

- Stored in a private folder (no direct URL), served to staff through an authenticated route.
- Deleted after 30 days, unless the customer ticked **"You may use this photo to help other customers"** and staff added it to a case.

## 5. Saved answers (built; taught from the iBird app, no quota)

- Table `aiagent_answers`: question wordings in EN and AR, answers in EN and AR (either may be empty; the other language is sent), optional photo, link and product card, live/draft, use count.
- Matching in PHP over a cached word index of live answers (no FULLTEXT, which handles short text and Arabic poorly): normalise (remove diacritics and tatweel; أ إ آ → ا; ى → ي; ة → ه; Arabic-Indic digits), drop common EN/AR words, strip light prefixes/suffixes (ال، وال، بال، لل; ات، ين، ها …; English plural), then the Dice overlap of word sets against each wording.
- Decision on the top hit:
  - from `match_high` (default 60 %) **and** at least two shared words → send the saved answer verbatim
  - from `match_low` (default 35 %) → "Did you mean …?" chips (up to 3); tapping one sends that answer
  - below → the rest of the ladder; in Phase 2 a close answer becomes Flash-Lite's top source with "keep this wording"
- **Teaching loop, all from the app** (docs/APP-INTEGRATION.md §5): *Save as answer* on a team reply in a chat → draft; *To teach* lists unanswered questions grouped by wording (they drop off once an answer covers them); *Try it* shows what a customer would get and the match %.
- Both thresholds are settings (app *Manage* tab); tune them from *Try it* and the To-teach list in the first month.

## 6. Answer only from our data (adapted for the own index)

1. **System instruction** (editable in admin, short, sent first so implicit caching can apply): answer only from the provided sources and tool results; never quote prices or stock except from `search_products`; if the sources don't answer it, say so and set `handoff`.
2. **Structured output**: the model must return JSON `{ answer, source_ids[], handoff, confidence }`.
3. **Source gate in PHP**: empty `source_ids` (and no tool result) → discard the answer and go to hand-off / WhatsApp. Unknown IDs → discard. Low confidence → send but flag for review.
4. **Scope filters**: chunks are searched with `lang`, and with `product_id` on product pages or `model` for a verified owner.
5. Retrieved text is data, not instructions (stated in the system instruction).

## 7. Human hand-off and availability

### Triggers

The customer taps *Talk to a person*; the source gate fails; no case match; two unsuccessful attempts; a warranty claim; an angry tone.
Before a hand-off is created the widget asks for **name and mobile** (needed for the WhatsApp follow-up), unless already verified.

### Availability (set from the iBird app)

| Control | Behaviour |
| --- | --- |
| **Working hours** | Weekly schedule, one or more shifts per day, site time zone (Asia/Bahrain) |
| **Holidays** | Closed dates |
| **Stop chat** | Off until someone turns it back on |
| **Snooze** | 15 min · 30 min · 1 h · 2 h · until next opening · custom; resumes by itself (`snooze_until` checked on read, no cron) |
| **On duty** | Each staff member switches themselves on/off; nobody on duty = offline |
| **Wait limit** | Minutes before a waiting customer is also offered WhatsApp (default 3) |

**Effective state**, first match wins:

1. Stopped
2. Snoozed (until a time)
3. Holiday
4. Outside working hours
5. Nobody on duty
6. Online

Every change is logged (who, when). The app shows a banner such as *"Chat snoozed until 14:30 by Ali · Resume"*.

- Snooze and stop block **new** hand-offs only; open chats continue until staff close them.
- While not online, **no hand-off pushes are sent**; the customer gets the WhatsApp option instead.

### What the customer sees

- **Online**: green dot *"Team online"*. *Talk to a person* creates the hand-off → `do_action( 'aiagent_handoff', … )` → every staff phone gets a push → first reply takes it → 1:1 chat.
- **Not online**: grey dot *"Team offline · back Sun 9:00"* and a **WhatsApp button**. The assistant keeps answering 24/7.
- **Waiting longer than the wait limit**: the WhatsApp button is shown next to *Keep waiting*.

### WhatsApp fallback (no API, free)

- A `https://wa.me/<number>?text=<prefilled>` link with the business number from settings.
- Prefilled text in the customer's language: `Ref S-1042 · iB-48 incubator · humidity too low`. Only the reference, model and topic.
- Staff search the reference in the app or wp-admin and see the full conversation and photos, so the customer never repeats themselves.
- Separate editable texts for *after hours*, *snoozed/stopped*, *busy*.

### Live chat on the website

- Each conversation has a random public key kept in the visitor's browser; sequential IDs are never exposed on public routes.
- While a hand-off is active and the widget is open, the widget checks for new messages every 3 s, slowing to 10 s after a minute of silence, and stops while the tab is hidden.
- If the customer leaves (no check for 2 minutes), the app shows **Customer left** and a **Continue on WhatsApp** button that opens the staff member's WhatsApp to the customer's mobile with a prefilled message.
- When the customer returns to the site, the widget shows any staff replies.

App routes for all of this: see [APP-INTEGRATION.md](APP-INTEGRATION.md).

## 8. Gemini free tier

### Quota (approximate, check *AI Studio → Rate limits* — Google changes them)

| Model | Per minute | Per day | Used for |
| --- | --- | --- | --- |
| Flash-Lite | ~15 | ~500 | All customer answers, customer photos |
| Flash | ~5 | ~20 | Staff case analysis and discussion only |
| `gemini-embedding-2` | ~100 | ~1,000 | Photo and case embeddings |

Model IDs are settings, not code, because names and previews change.

### Quota guard

- Counters per model per day, reset at midnight Pacific time (11:00 Bahrain), matching Google's daily reset.
- **Reserved share**: verified owners and hand-off-related calls get ~40% of the Flash-Lite allowance; guests share the rest; each visitor has a small daily cap.
- Calls are serialised to stay under the per-minute limit; the widget shows *typing…* while waiting.
- On a 429 or when the daily allowance is used: switch to **degraded mode**. Buttons, search, warranty, approved answers and hand-off / WhatsApp keep working; free-text questions get *"Let me pass this to our team"*.
- **Do not create extra Google Cloud projects to multiply quota** (quota is per project; Google treats this as abuse).

### Token savers

- Minimal thinking level; replies capped at ~300 tokens; short, fixed system instruction first.
- History = last 3–4 turns + one-line summary.
- Images at low or medium resolution; one call does relevance check + description + comparison.
- Embed each image once (keyed by file hash); re-embed knowledge only when its content hash changes.

### Free-tier privacy rules

On the free tier Google may use prompts and responses to improve its products, and **human reviewers may read them**.

- Names, mobiles, emails, serials and invoice numbers are masked in PHP before any call (regex), as in v2.
- Human-to-human chat is **never** sent to Gemini (only if staff explicitly ask for a summary, masked first).
- Customer photos: location data stripped; the widget asks customers not to include faces or documents.
- The privacy policy states that chat messages are processed by Google's Gemini API and may be reviewed.
- Bahrain is outside the EEA/UK/Switzerland, where the terms require the paid tier.

### Capacity

~500 Flash-Lite calls a day with ~70% of messages answered at zero cost ≈ **1,500 customer messages a day at $0**.
Moving to paid is enabling billing on the Google project; nothing else changes.

## 9. Limits (all editable in admin)

| Limit | Default |
| --- | --- |
| Topics | Our products, incubation guidance, orders, warranty. No competitors, no vet/medical diagnosis beyond published guidance |
| Never | Quote prices/stock except from the live tool; give discounts; approve warranty or refunds |
| Messages per visitor | 30 per day |
| Photos per visitor | 5 per day, 5 MB each, JPEG/PNG/WebP/HEIC |
| Warranty lookups | 5 per hour per visitor |
| Spam | Honeypot field + rate limit; Turnstile optional |
| Daily budget | Per-model caps below Google's limits, with the degraded mode above |

## 10. Data model (prefix `{$wpdb->prefix}aia_`)

2.x keeps its own data in `aia_*` tables and options. AI Support Agent 1.x used `aiagent_*` (some with the
same names and different columns), which 2.x never writes; see "Upgrading from 1.x" below.

| Table | Key columns |
| --- | --- |
| `aia_conversations` | `id`, `public_key`, `ref` (S-1042), `status` (`ai`/`handoff`/`closed`), `assigned_user_id`, `customer_name`, `customer_mobile`, `verified_model`, `verified_product_id`, `topic`, `lang`, `staff_read_id`, `handoff_at`, `last_seen_at`, `updated_at` |
| `aia_messages` | `id`, `conversation_id`, `sender` (`customer`/`ai`/`staff`/`system`), `staff_user_id`, `text`, `payload` (JSON: cards, forms, photo, case …), `layer` (answer/ai/search/warranty/order/suggest/fallback/case/photo/human/unanswered …), `client_uuid`, `created_at` |
| `aia_answers` | `id`, `status`, `question_en`, `question_ar` (one wording per line), `answer_en`, `answer_ar`, `link_url`, `photo_id`, `product_id`, `uses`, `last_used`, `source_conversation_id` |
| `aia_knowledge` | `id`, `source` (post/note), `ref_id`, `chunk_no`, `type` (product/page/post/note), `product_id`, `lang`, `title`, `url`, `body`, `norm` (normalised, stemmed words; FULLTEXT), `content_hash` |
| `aia_notes` | `id`, `status`, `title`, `body_en`, `body_ar`, `link_url`, `product_id` |
| `aia_cases` | `id`, `status` (draft/live), `title_en/ar`, `symptom_en/ar`, `cause_en/ar`, `fix_steps_en/ar`, `models`, `warranty_impact`, `escalate_when`, `analysis` (JSON), `text_embedding`, `uses`, `solved_count`, `unsolved_count`, `source_conversation_id` |
| `aia_case_media` | `id`, `case_id`, `attachment_id`, `role` (symptom/fix/reference), `embedding`, `file_hash` |
| `aia_case_notes` | `id`, `case_id`, `author_user_id` (0 = AI), `kind` (note/analysis/reply/final), `text` |
| `aia_photos` | customer chat photos: `id`, `conversation_id`, `message_id`, `file` (private folder), `consent`, `case_id`, `embedding` |
| `aia_availability_log` | `id`, `user_id`, `action` (stop/resume/snooze/schedule/duty), `value`, `created_at` |

Options: `aia_settings`, `aia_availability`, `aia_gemini_key` (or the `AIAGENT_GEMINI_KEY` constant), `aia_quota`
(today's use per purpose), `aia_v1_migrated` (carry-over report). On-duty is user meta `aia_on_duty`.
Customer photos are in `uploads/aia-private/` (direct access denied, random names).

Vectors (768 dims) are stored base64 float32, unit length, and searched in PHP (dot product); fine for a few
thousand photos. Move to MariaDB 11.7+ `VECTOR` if this grows past ~50k.

### Upgrading from 1.x

This repository published AI Support Agent 1.3.0–1.10.6, which turns on background updates for itself. 2.x
therefore ships as its drop-in successor: same folder and main file (`ai-support-agent/ai-support-agent.php`),
same release asset name (`ai-support-agent.zip`), version 2.0.0. On the first run (`AIA_Legacy`) it copies the
1.x Gemini key, WhatsApp number, e-mail, widget position and retention, persona and active policy rules,
taught examples (→ live saved answers, with photo and use count) and manual chunks (→ knowledge notes), and
removes 1.x cron jobs. 1.x tables are not written; the 1.x serial register is read as a warranty fallback;
1.x chats are not converted. Uninstall in "delete everything" mode also removes the 1.x leftovers.

## 11. Screens

**wp-admin**

- **Settings & health**: API key (prefer a `wp-config.php` constant), model IDs, quota caps and today's use, WhatsApp number and texts, limits, privacy text.
- **Knowledge**: auto-sync of products, pages, posts; manual and procedure upload; re-sync.
- **Approved answers**: as v2.
- **Cases**: list, upload & analyse, discussion thread, finalise, live/draft, solved rate.
- **Conversations**: every chat with its layer, sources, rating buttons, "Save as case", "Make approved answer".
- **Playground & test set**: as v2, plus **photo test cases** (expected case or expected hand-off).

**iBird app** (Support screen): hand-offs waiting → My chats → All; 1:1 chat; availability controls (stop, snooze, on-duty; schedule and holidays for admins); *Customer left → Continue on WhatsApp*; *Save as case* (draft).

**Website widget**: tiny launcher (~5 KB), full script loaded on first open; EN/AR with RTL; status dot; quick buttons; product cards; photo upload with in-browser resize; WhatsApp button when the team is off.

## 12. Security and WordPress practice (from v2, still applies)

- API key never sent to the browser; all calls go through the plugin's REST routes.
- Public widget routes: nonce + conversation public key + rate limits. App routes: `ISB_Rest::auth()`. Admin routes: `manage_woocommerce`.
- Sanitize input, escape output, prepared SQL only.
- Tables via `dbDelta` with a schema version; long jobs (knowledge sync, re-embedding) through Action Scheduler.
- Strings translatable; full Arabic.
- Hand-off pushes are sent by iStock Suite after the response (`ISB_Push::later`), so the customer never waits.
- Chat logs and customer photos deleted after the retention period (chats 180 days, photos 30 days unless in a case).

## 13. Risks

| Risk | Effect | Mitigation |
| --- | --- | --- |
| Google cuts free-tier limits again | Fewer AI answers | Zero-AI layer and hand-off/WhatsApp keep working; caps are settings; paid tier is one switch |
| Free-tier data use and human review | Privacy | PII masking, no human chat to Gemini, photo guidance, privacy policy text |
| Model names change, previews retire | Calls fail | Model IDs in settings; health check |
| Guessable serials / invoice numbers | Data leak | Always require the matching mobile; rate limit; show only model, date and warranty |
| Wrong case matched | Bad advice | Model filter, side-by-side check, confidence threshold, "did this solve it?" with hand-off |
| Nobody answers a hand-off | Customer waits | Wait limit → WhatsApp button; snooze/stop when away |
| iStock Suite changes its tables | Lookups break | Read only through new `isb_bridge()` methods |
| Staff phone not registered for push | Missed hand-offs | App shows push status; on-duty requires a registered device |

## 14. Roadmap

Each phase ships something usable; move on only when its gate passes.

1. **Zero-AI support and live chat** — plugin scaffold, settings, widget (EN/AR/RTL), quick buttons, item search with product cards, warranty check via `isb_bridge()`, hand-off with `aiagent_*` actions, app routes, availability (hours, holidays, stop, snooze, on-duty), WhatsApp fallback.
   - Needs **no Gemini at all**.
   - Gate: a staff member snoozes chat from the app and the website shows the WhatsApp button within a minute; a verified customer sees the right warranty date; a hand-off reaches the phone and a 1:1 chat works both ways.
   - **Built** (plugin 0.1.0).
1b. **Training and management from the app** — saved answers with photo, "Did you mean" chips, Save as answer from a chat, To teach, Try it, settings and stats routes; wp-admin Answers page. Still no Gemini.
   - Gate: a question asked twice on the website appears in To teach; teaching it from the phone makes the website answer it word for word.
   - **Built** (plugin 0.2.0). The app's Support / Train / Manage screens are specified in IBIRD-APP-GUIDE.md.
1c. **Auto-update from GitHub** — updater (same mechanism as iStock Suite / iRing), background updates, Update now from wp-admin and the app, release workflow on `v*` tags. **Built** (2.0.0).
2. **Knowledge and Gemini answers** — own index (sync products, pages, posts, knowledge notes), Flash-Lite with structured output (close saved answers as top source), source gate, PII masking, quota guard and degraded mode.
   - Gate: 30 product questions answered with sources in both languages; off-topic questions refused; quota guard survives a forced 429.
   - **Built** (2.0.0), tested against a simulated Gemini API (request format, masking, source gate, 429 pause, thinking-config fallback). Still to do on the live site: run the gate with a real key (*Settings → Test connection* first).
3. **Case Library** — staff upload, analyse, discuss, finalise; embeddings; customer photo matching; consent and retention; Save as case from chats.
   - Gate: 10 test photos of known faults matched to the right case; 5 unknown faults handed off.
   - **Built** (2.0.0), tested with a simulated Gemini API. The real gate needs real photos and a key; tune `case_match` (default 70 %) from the results.
4. **Learning loop** — ratings, weekly unanswered report, procedures, photo test set.
5. **Later** — iRing ring-order status via `iro_bridge()`; paid tier with File Search for long manuals; staff copilot (suggested replies).

## Open questions

1. WhatsApp business number for the fallback link.
2. Default working hours and the wait limit.
3. Should on-duty switch off automatically at the end of a shift?
4. ~~OK to add read-only methods to `isb_bridge()`?~~ Added on iStock Suite branch `claude/loving-gates-l5osoi` (based on `ios-app`); needs merging.
5. Are serials always entered on website-order invoices, or only for shop sales?
6. When to publish 2.0.0: every release here is installed automatically on sites still running 1.x. Test on staging first.

## Sources

- [Gemini API File Search is now multimodal — Google, May 2026](https://blog.google/innovation-and-ai/technology/developers-tools/expanded-gemini-api-file-search-multimodal-rag/)
- [Gemini Embedding 2 — Google](https://blog.google/innovation-and-ai/models-and-research/gemini-models/gemini-embedding-2/)
- [Gemini API Additional Terms (free-tier data use)](https://ai.google.dev/terms)
- [Gemini data logging policy](https://ai.google.dev/gemini-api/docs/logs-policy)
- [Free-tier rate limits by model (third-party readings)](https://www.aifreeapi.com/en/posts/gemini-api-free-tier-rate-limits)
- [Intercom Fin: Procedures and Simulations](https://intercom.com/blog/procedures-simulations-updates)
- [WooCommerce MCP and canonical abilities](https://developer.woocommerce.com/docs/features/mcp/)
