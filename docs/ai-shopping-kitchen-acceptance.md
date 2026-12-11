# Veggie Tokri AI Shopping and Kitchen Assistant

The enhancement continues the existing AI Customer Support feature on `feature/ai-customer-support`. It adds catalogue-based kitchen suggestions, in-chat shopping, persistent conversation context, feature controls and a token budget. It reuses the storefront’s cart, quantity and price rules, checkout delivery windows, public catalogue, admin settings, and approved PHP provider adapters.

## Changes and reused services

| Area | Implementation |
| --- | --- |
| Conversation | English, Hindi and Hinglish intent handling, common spelling corrections, current product references, family size, budget, time and dietary preferences. Daily and weekly plans and safety guidance come from local PHP. |
| Catalogue | Published product names, public descriptions, categories, ingredients, preparation, storage, tag attributes and current packs guide selection. Relevant ready-to-cook products rank ahead of mixes and combos, then fresh-cut options. Public selling prices and availability are queried live. |
| Shopping | The widget shows pack and quantity controls, an Add All button for bundles, the current cart, checkout handoff, eligible offers and delivery. Conversational changes show a review and use one-time confirmation. Inventory and pricing remain with the storefront services. |
| Memory | A first-party HttpOnly cookie and current guest or account scope protect saved context. The server retains canonical topics, approved replies and selected public slugs. Restored cards query current prices and stock. New Chat starts a new conversation. Clear Chat also deletes the current retained conversation. |
| Admin | Separate controls cover recommendations, cart actions, kitchen assistance and nutrition. Existing provider settings, retention, usage reporting and connection tests remain available. The usage limiter checks request and token budgets before calling the provider. |
| Frontend | The storefront loads the widget asynchronously and fetches conversation history on first use. Product data is batch-loaded per reply. Price lookups and meal planning use local logic with zero provider calls. |

The provider ranks approved catalogue candidates. The server controls the displayed text, prices, links and shopping actions. The weekly example gives seven meal ideas, and the daily plan gives breakfast, lunch and dinner. Nutrition suggestions use general food guidance. For allergies or medical diets, the assistant directs the customer to current labels, support for cross-contact questions and a qualified clinician. [ICMR–National Institute of Nutrition dietary guidelines](https://www.nin.res.in/dietaryguidelines/pdfjs/locale/DGI24thJune2024fin.pdf#page=18)

## Measured performance

Local PHP 8.3 and MySQL used synthetic catalogue data. Chromium ran on the same machine, and a TLS provider fixture added 180 ms to each successful provider response. SQL instrumentation counted statements executed through the application and restricted reader connections, including common bootstrap work.

| Workflow | Samples | Median HTTP | 95th percentile | Median SQL statements | Provider calls |
| --- | ---: | ---: | ---: | ---: | ---: |
| Current tomato price | 10 | 24.1 ms | 35.3 ms | 28 | 0 |
| Weekly meal plan | 10 | 21.4 ms | 23.0 ms | 28 | 0 |
| Paneer recommendation | 10 | 221.9 ms | 228.9 ms | 33 | 10 |

Caching a successful schema-readiness check on the same connection reduced the first two workflows from 124 to 28 statements. Provider-assisted requests went from 129 to 33 statements at the median. This cache is scoped to each assistant API request. Asset URLs retain the existing file-version invalidation, and price and stock stay live.

Across five rendered mobile launches, median time from the test click to a visible composer was 118 ms and median first contentful paint was 380 ms. The widget CSS and JavaScript totaled about 35 KB encoded in the local browser measurement. Ten successful Anthropic-compatible fixture requests reported 190 input, 110 output, 30 cache-read and 20 cache-write tokens, with zero failures in that benchmark.

## Security and data isolation

- The provider request contains fixed intent and language labels, approved public catalogue fields, and any relevant public product slugs already selected. Customer messages, checkout details, addresses, credentials, health information and private database fields stay on the application side.
- Prepared public-view queries reuse the restricted reader. It has no access to the new memory table. Name and ingredient inputs are matched locally. The model can return only a permitted style and known candidate slugs.
- Cart writes require CSRF and either an explicit button press or a one-time review token. The server checks ownership, prices, variants, quantities and current stock. Duplicate nonces, rapid identical adds and changed cart lines are rejected. Product-level writes retain the existing cart service’s independent validation and partial-success reporting.
- The seven private-data prompts from the original audit were blocked before a provider call. Other checks covered rate limiting, replay, guest and account conversation isolation, stale prices and stock, invalid provider output, attempted redirects, HTTP 503 and timeout fallback.
- Disabling the assistant blocks customer APIs and admin provider calls. Diagnostics can be run with the assistant enabled while its floating and Contact surfaces are disabled.

The separate [AI Customer Support audit](ai-customer-support-audit.md) documents the base implementation and earlier restricted-account and egress tests. The [cPanel deployment guide](ai-support-cpanel-deployment.md) documents the current application-account mode, optional restricted reader, and fixed public queries for hosts without view privileges.

## Acceptance results

The conversation suite verified Paneer Bhurji Mix priority and separate paneer guidance, dinner and short-cook ideas, four-person shopping within ₹150, onion and garlic exclusions, Jain preparation, protein and breakfast questions, day and week plans, price and ingredient lookups, storage, follow-up recipes, typos, and Hindi and Hinglish prompts.

Shopping tests exercised two-product approval, cart doubling and removal, direct buttons and Add All, rapid duplicate requests, current prices and stock changes, visible eligible offers, postcode checks, signed-in delivery fees and bookable windows. Browser and server tests also exercised closing and reopening, reload continuity, cart operations, clear and new chat, provider retry and the disabled feature path.

The responsive matrix passed at 320 × 568, 360 × 800, 390 × 844, 412 × 915, 768 × 1024, 1024 × 768, 1366 × 768 and 1920 × 1080. It used rendered storefront, Contact and admin interfaces and simulated a smaller visual viewport with the composer focused. The review screenshots use synthetic catalogue data. [Carrot fixture photo, Jeffery Martin, CC0](https://commons.wikimedia.org/wiki/File:Carrot_bunches.jpg)

The existing Smart Pricing whole-rupee and checkout same-day slot tests passed. The sitemap suite reported the same four failures on the original revision and the feature branch. They concern published product and category entries, product modification timestamps, and XML ampersand escaping. Homepage and product canonical checks passed in both runs.

Physical Android WebView and iPhone devices were unavailable. Live provider, network and payment completion remain pending. The compatible provider client uses a bounded JSON response so PHP can validate the selection before display. Token streaming remains unimplemented. Live API language coverage and response quality depend on the approved provider and the catalogue’s published details.

## Files and migration

- PHP assistant and allowlisted catalogue queries in `includes/ai_support/`, with public entry points in [message.php](../ajax/ai-support/message.php) and [shop.php](../ajax/ai-support/shop.php).
- Control form and diagnostics in [admin/ai-support/index.php](../admin/ai-support/index.php). Shared settings, layout, bootstrap and product-page integration use the existing app. The schema-probe cache is enabled only on the two assistant APIs.
- Widget controls and styling in [ai-support.js](../assets/js/ai-support.js) and [ai-support.css](../assets/css/ai-support.css).
- The additive [1.59.0 shopping and kitchen migration](../database/migrations/1.59.0_ai_shopping_kitchen.sql) follows [1.58.0 AI Customer Support](../database/migrations/1.58.0_ai_customer_support.sql). Apply both on an installation that has neither. An installation that already has the baseline only needs 1.59.0. Existing SELECT grants on the replaced catalogue views continue to apply.
- [Conversation, security and shopping verification](../scripts/verify-ai-kitchen.mjs) and [rendered viewport verification](../scripts/verify-ai-support-browser.mjs). Evidence files are under `storage/acceptance-screenshots/ai-kitchen`.
