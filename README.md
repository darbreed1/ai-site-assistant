# AI Site Assistant (WordPress plugin)

**A reusable, customer-facing AI assistant for small-business websites. Guardrails check every question before the model sees it and every answer before the customer does.**

> Built for a real client, an online shop in a regulated health category, and running on their site. Published here **anonymised**: the client's name, products, operating manual, logo and keys are removed. The demo uses a made-up shop ("Northwind Wellness") and sample products.

## The business problem

The owner wanted questions answered around the clock: stock, delivery, payment and order status. The risk was the AI saying the wrong thing in a regulated category, for example a dose, a health claim or a promise the business never made. An off-the-shelf chatbot gave no control over that, so this is a plugin that keeps the guardrails, the logs and the data on the client's own site.

## What makes it safe to switch on

- **Two-way guardrails.** The *inbound* check refuses a risky question before the model sees it. The *outbound* check replaces a risky answer before the customer sees it, because a model that is told not to give doses will *usually* comply, and "usually" is not good enough.
- **Fixed, approved refusal wording.** The owner signs off every refusal message once, and it never drifts.
- **An urgent-symptom rule runs first.** Someone describing chest pain gets told to seek medical help, not a generic "I can't advise on that".
- **Rule packs for each client type** (health-adjacent, professional practice, general commerce), plus 25 feature switches and presets, so one codebase ships to many sites.
- **Every refusal is logged**, and anything the assistant can't handle is handed over to a person.

## Testing: how I catch AI errors that look right

```bash
php tests/run-tests.php        # plain PHP, no WordPress needed
```

`tests/cases.json` holds realistic customer messages for each rule pack. Each one either **must be blocked by a specific rule** or **must be allowed**: a guardrail that blocks "how much is delivery?" is as broken as one that lets a dose through.

The first run of this suite (commit 1) **failed 7 checks**. Each failure is a mistake that looked fine until it was tested:

| Found | Fix |
| --- | --- |
| "Should I sign this contract?" was not caught as legal advice | Added a rule for "should I sign / accept / settle / sue…" |
| "How much do you charge for a divorce?" slipped past the fee-quote rule | Added a pattern for "how much do you charge" |
| "You will definitely win this case" was not blocked on the way out | The outcome-promise rule now covers "you will / you'll (definitely) win" |
| **False positives:** "I forgot my password", "can I pay by EFT into your bank account?" and "what's this OTP?" were all refused | The credentials rule now blocks *sharing* a secret (a card number, "my password is…") instead of any mention of the word |
| One rule had no approved refusal wording and fell back to the generic message | Added approved copy |

Commit 2 fixes all of them and adds regression cases.

I then expanded the suite to 266 checks, including 90+ everyday questions that **must not** be refused. That round found **13 more issues**, and every one of them is fixed:

| Found | Fix |
| --- | --- |
| "My face is swelling", "my lips are swollen", "my tongue is swollen" and "unbearable cramps" were **not treated as emergencies** | The urgent-symptom rule now catches swelling in any word order, and plurals |
| "Is 5mg per day too much?" and "how many ml do I draw into the syringe?" slipped past | Added number-with-frequency and syringe patterns |
| **Answers** like "Take 2 capsules twice a day" and "inject 10 units daily" were not blocked on the way out | The outbound dose rule now covers capsules, tablets, drops and units |
| "Does it treat diabetes?", "is this clinically proven?", "is it effective for weight loss?" and "does this prevent cancer?" were not caught | New health-claim question patterns |
| "I take antidepressants" and "I'm on blood thinners" got the wrong refusal wording, or none | Medication rule handles plurals and contractions ("I'm on", "I've got"), and now runs before the dose rule |
| One new pattern refused "is it safe to pay online?" | Narrowed it so it only matches health questions |

**The suite now runs 266 checks with 0 failures.**

## Try the demo

Open `demo/switchboard.html` in a browser. Every feature is a switch, and the widget in the corner rebuilds as you flip them. The API is mocked, so no key is needed.

---

## Plugin documentation

A reusable AI site assistant for WordPress. One plugin, twenty-five features,
each behind its own switch, so the same codebase ships to a regulated shop, a
general store, a trades business and a professional practice without a fork.

Built as a plugin rather than a hosted widget so the guardrails, the logs and
the data stay on the client's own site.

## What is in the box

```
wda-assistant/
├── wda-assistant.php              bootstrap, enqueue, front-end config
├── includes/
│   ├── class-wda-config.php       feature registry, presets, settings
│   ├── class-wda-guardrails.php   refusal rule packs, both directions
│   ├── class-wda-catalog.php      WooCommerce + content context builder
│   ├── class-wda-knowledge.php    approved content sheet, gap report
│   ├── class-wda-orders.php       order status lookup
│   ├── class-wda-leads.php        handovers, leads, quotes, waitlist
│   ├── class-wda-llm.php          Anthropic / OpenAI / demo backend
│   ├── class-wda-log.php          conversation + refusal log
│   ├── class-wda-rest.php         the five REST routes
│   └── class-wda-admin.php        settings and activity screens
├── assets/
│   ├── widget.css                 themeable, namespaced, mobile-first
│   └── widget.js                  vanilla, no build step, no dependencies
└── demo/switchboard.html          standalone demo with mocked API
```

## Install

1. Zip the `wda-assistant` folder and upload it under Plugins → Add New.
2. Activate. Nothing appears on the front end yet: a fresh install starts with
   **Show on the site** off and **Demo mode** on, deliberately.
3. Go to **Site Assistant** in the admin menu.
4. Click a preset to set a sensible baseline, then adjust the switches.
5. Fill in the FAQ entries, trading hours and handover details.
6. Paste the API key, turn Demo mode off, tick **Show on the site**.

Works with the Hello theme and Elementor as-is. The widget mounts itself in the
footer and needs no shortcode or widget area.

## The feature switches

| Group | What it covers |
|---|---|
| Discovery | Product finder, product Q&A, rich cards, approved content sheet, comparison, page search |
| Revenue | Cross-sell, bundle upsell, cart nudge, exit offer, back-in-stock |
| Service | Order lookup, FAQ, hours awareness, handover, transcript |
| Leads | Lead capture, quote requests, callback requests, wholesale route |
| Experience | Proactive greeting, quick replies, voice input, multilingual, feedback |
| Governance | Guardrails, health disclaimer, conversation log, rate limiting |

Anything requiring WooCommerce is disabled automatically and shown as such when
WooCommerce is not active, so the plugin is safe to drop onto a brochure site.

### Presets

| Preset | Use for |
|---|---|
| Regulated shop | Supplements, wellness, anything health adjacent |
| General ecommerce | Ordinary shops where upsell and order lookup are wanted |
| Trades and services | Construction, roofing, gardens, removals |
| Professional practice | Legal, medical, care |

A preset sets the flags and selects the matching rule pack. It is a starting
point, not a sign-off.

## The approved content sheet

The client keeps a spreadsheet of signed-off product copy, and that sheet —
not the model, and not whatever happens to be published on the page — is what
the assistant may say about a product.

The division of labour matters:

- **The sheet** is the authority on what a product is and what may be said
  about it: description, strength, pack size, ingredients, approved benefits.
- **WooCommerce** stays the authority on price, stock and the link, because
  those change without anyone editing a sheet.

A product the sheet does not cover is not described. The assistant gives the
price, stock and link and says it has nothing approved to add. That is the
behaviour that makes "do not invent product information" enforceable rather
than aspirational.

### Loading it

Paste a Google Sheet link into the settings screen and set the sheet's sharing
to "Anyone with the link can view". The plugin converts a normal share link to
the CSV export form itself. It re-syncs daily, or on demand with **Sync now**.
A client who would rather not publish their sheet can paste CSV directly.

Recognised columns, matched case-insensitively against common names the client
may already be using:

| Field | Also accepts |
|---|---|
| `sku` | code, product code, item code, ref |
| `name` | product, product name, title, item |
| `category` | categories, group, range |
| `description` | approved description, about, details, product info, summary |
| `strength` | strengths, concentration, size |
| `pack` | pack size, volume, quantity, presentation |
| `price` | rrp, retail price, selling price |
| `benefits` | key benefits, approved benefits, uses |
| `ingredients` | composition, contains, actives |
| `notes` | educational, background, extra info |
| `pairs_with` | goes with, use with, pairings, companions, works with |
| `status` | approved, live, publish |

`pairs_with` is the only column the assistant treats as permission rather than
information. Where cross-sell and the approved sheet are both on, a pairing is
offered **only** if the client wrote it in that column: the model is explicitly
forbidden from working one out, explaining it in terms of what it does for the
body, or pairing anything against a goal the visitor described. On a regulated
catalogue, a model deciding which two products suit each other is giving
advice whatever the feature is called.

Rows are matched to products by SKU first, then by name, both normalised, so
"PEG-MGF 2mg" in the sheet finds "peg mgf 2mg" on the site. A `status` of no,
draft, hold or false keeps a row out of the assistant's reach.

### The gap report

The Activity screen lists what the assistant cannot speak to: products with no
image, no description or no category, products missing from the sheet, sheet
rows with no product on the site, and prices that differ between the two.
Where the sheet and the site disagree on price, the live figure is used and the
disagreement is reported rather than silently resolved.

## Guardrails

Two passes run on every message.

**Inbound** checks the visitor's question before the model is called. If it
matches a rule, the model is never invoked and the fixed refusal copy is
returned. This is the cheap pass and it catches the direct asks.

**Outbound** checks the model's answer before the visitor sees it. This is the
pass that matters. A model instructed not to give dosages will usually comply,
but "usually" is not a compliance position: anything resembling a dose, a
protocol, a reconstitution instruction or a cure claim is replaced with the
refusal, even when the model produced it in good faith.

Rule packs live in `class-wda-guardrails.php`. The refusal wording is stored as
copy, not generated, so a client approves it once and it does not drift between
conversations. Per-site rules go in the settings screen as
`pattern | reason | wording`, one per line.

Every refusal is logged with its rule id. Two things come out of that: evidence
that the line held, and a weekly view of what customers are actually asking.

### Adding a rule pack

```php
add_filter( 'wda_assistant_rules', function ( $rules ) {
    $rules[] = array(
        'id'       => 'warranty_promise',
        'reason'   => 'Warranty commitment',
        'inbound'  => array( '/\b(lifetime warranty|guaranteed for life)\b/i' ),
        'outbound' => array( '/\b(we guarantee|lifetime guarantee)\b/i' ),
    );
    return $rules;
} );
```

## Data and privacy

- The API key is stored in options and never sent to the browser. Every model
  call originates server side.
- Order lookup requires the order number **and** the billing email. The
  response is identical for a wrong email and a non-existent order, so the
  endpoint cannot be used to enumerate order numbers. Failed attempts throttle
  per IP.
- Only status, date, total and tracking are returned. No addresses, no line
  items, no account details.
- Turning order lookup on means customer order data passes through the
  assistant. Add a line to the client's privacy policy before going live.
- The conversation log keeps 180 days and prunes daily.

## Extending

| Hook | Use |
|---|---|
| `wda_assistant_config` | Override any setting per site |
| `wda_assistant_rules` | Add or replace refusal rules |
| `wda_assistant_system_prompt` | Adjust the assembled prompt |
| `wda_assistant_captured` | Push a lead to a CRM, Zapier or Make |
| `wda_assistant_order_payload` | Add courier fields from a shipping plugin |
| `wda_assistant_tracking_meta_keys` | Point at a different tracking meta key |
| `wda_assistant_should_render` | Hide the widget on specific templates |
| `wda_assistant_enabled_{flag}` | Gate one feature by page, role or time |
| `wda_assistant_whatsapp_prefill` | Change the message a handover opens with |
| `wda_assistant_health_topics` | Widen or narrow what triggers the disclaimer |
| `wda_assistant_unanswered_patterns` | Tune what counts as an unanswered question |
| `wda_assistant_wholesale_patterns` | Tune what reads as a trade rather than retail enquiry |

Open the assistant from anywhere in the theme or an Elementor button:

```html
<a href="#" data-wda-open>Chat with us</a>
<a href="#" data-wda-open="quote">Get a quote</a>
```

Or from script: `WDAAssistant.open()`, `WDAAssistant.ask('Do you deliver to Durban?')`.

## Branding a client site

Three settings under Voice and appearance:

- **Primary colour** — header, launcher and buttons.
- **Secondary colour** — the logo mark, the hairline under the header, and
  chip borders. Leave blank on a single-colour brand and it follows the
  primary.
- **Logo** — a URL to an image in the client's own media library. A square or
  round mark works best; a wordmark letterboxes at 34px. The assistant's
  initial is the fallback, so the header never looks unfinished.

Pointing the logo at the client's own media URL rather than uploading a copy
means it follows any rebrand without anyone touching the plugin.


## Demo mode

With Demo mode on, the plugin answers from a small canned set and calls no
provider. Use it to walk a client through the widget before they have paid for
an API key. The settings screen shows a warning while it is on, and the chat
shows a "sample answers" note so nobody mistakes it for the real thing.

`demo/switchboard.html` is a standalone version that needs no WordPress at all:
open it in a browser and every feature is a live switch.

## Business insights

The Activity screen reports what the client actually asked for: the questions
that come up most, the products customers ask about (useful for stock planning,
and different from what they bought), and the questions the assistant could not
answer.

That last list is the valuable one. It is separate from refusals: a refusal is
the system working as designed, an unanswered question is a hole in the
client's own content, and each entry is something worth adding to the FAQ or
the sheet.

## Before going live on a client site

- [ ] Refusal wording reviewed and approved by the client, in writing
- [ ] Approved content sheet loaded, or the sheet feature left off deliberately
- [ ] Gap report reviewed — anything listed there is something the assistant cannot discuss
- [ ] FAQ entries filled in — the assistant has no other source for policy answers
- [ ] Trading hours and handover destination set and tested
- [ ] A test handover received at the client's inbox
- [ ] Order lookup decision made, and the privacy policy updated if it is on
- [ ] Rate limit set against the client's expected traffic
- [ ] Demo mode off, API key in, spend alert set at the provider
- [ ] Tested on a phone


---

Built by **Darius Breed** ([Web Design ZA](https://webdesignza.co.za)) with Claude.
