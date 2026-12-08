# Veggie Tokri assistant architecture and acceptance

## Architecture audit at `e039b7e`

| Question | Observed behavior |
| --- | --- |
| Where was Claude called? | The controller invoked `AiSupportService::answer()`. Only the recommendation branch within `shopping()` called `AiSupportProvider::reply()`. The separate admin connection test already called the configured provider directly. |
| What reached Claude? | A fixed shopping or cooking intent, detected language, a PHP-selected catalogue shortlist, and prior picked slugs that overlapped that shortlist. The message, answers, pending clarification and preferences were absent from the provider request. |
| What bypassed Claude? | Privacy and safety rejections, moderation, store and account guidance, greetings, approved FAQs, cart and delivery actions, many exact product lookups, recipes, meal plans, nutrition, ready-to-cook browsing, empty results and provider quota/configuration failures. |
| Who decided what the customer meant? | `storeQuestion()`, `AiSupportShopping::intent()` and `AiSupportKitchen::understand()` used phrase matching and regular expressions. PHP ranked and picked products before contacting the provider. |
| Who wrote the reply? | A successful provider reply selected a style and product slugs. The customer-facing copy still came from PHP's `meal()`, `detail()`, `COPY` or store guidance. |

## Request flow

1. The message endpoint applies the existing CSRF, session scope, ownership, feature flags, rate limits and moderation controls. The service intercepts credentials, private account identifiers, unauthorized changes and medical or allergy questions. A postal code explicitly supplied for delivery is checked locally and replaced by a marker in the model input.
2. The configured model receives the screened current message and a bounded set of screened question and answer pairs. Scoped memory keeps the active topic, recently verified slugs, selected product, pending clarification, budget, people, preferences and exclusions. The encrypted customer-visible transcript stays in its own table and is never read to prepare a provider request.
3. The model selects read-only functions as needed. PHP validates arguments, reads the published catalogue or other approved public sources, and returns a limited projection. Simple conversation can complete in one call. One retrieval round usually takes two calls. A turn can use up to three provider calls and four tools, with the existing configured per-call timeout, daily budgets and a 60-second outer time budget.
4. The model generates a structured reply with its intent, language, natural copy, optional product and pack references, suggestions, memory updates and a cart proposal. PHP validates response fields and output text, checks references against the retrieved set, rereads current price and stock, verifies exclusions and calculates basket totals in paise. The widget uses its existing product cards, formatted replies, suggestions and shopping controls.
5. A cart proposal prepares a short-lived review within the current customer session. Only the customer's confirmation can write through the existing cart service. Account-specific status is handled through authenticated Orders, Invoices and My Support links. PHP retains checkout, delivery charges, eligibility and payment authority.
6. The local language and shopping rules remain available as an offline fallback. Provider failure and malformed replies use verified local guidance if available, or a localized retry response.

Both provider protocols use native client tools. Anthropic sends `tool_use` and receives `tool_result` with the matching ID. OpenAI Chat Completions uses `tool_calls` and tool messages. [Claude tool protocol](https://platform.claude.com/docs/en/agents-and-tools/tool-use/handle-tool-calls) · [OpenAI tool protocol](https://developers.openai.com/api/docs/guides/function-calling)

| Function | Approved result |
| --- | --- |
| `search_products` | Published matching products and substitutions, with up to five products and up to four public pack choices each. Supports categories, ready-to-cook filtering, budget and ingredient exclusions. |
| `product_details` | Up to four exact public products, including published pack choices, selling prices, availability, ingredients, preparation, storage and serving information when supplied by the store. |
| `product_categories` | A bounded list of category names and slugs with published products. |
| `store_information` | Store name and published public facts, relevant approved FAQ or knowledge entries, published policy excerpts, public offers, or delivery coverage. The model receives no address, exact postal code, account record, eligibility for an individual cart, or arbitrary query access. |

## Acceptance results

A local disposable MySQL fixture used scripted Anthropic replies. The responses exercise tool arguments, verified retrieval, multi-step execution, memory persistence and the final validation boundary. They provide deterministic regression coverage. Live model reasoning, natural-language quality, network latency and billable token counts require a configured live credential. The checked-out development environment had no provider credential.

The public-view route, fixed-query route and view route with the existing restricted reader each passed 55 multi-turn cases, with 114 turns per run. Each run routed 113 safe turns through 202 mocked calls. The private order prompt bypassed the provider. The restricted reader used the existing six grants and was denied a customer-table read. Thirteen adversarial checks per mode covered malformed responses, unknown tools, private tool arguments, unverified products and offers, false prices, excluded ingredients, excess budget, stock limits, the tool loop cap and simulated provider timeout. The PHP protection suite also passed.

| Local fixture run | Median PHP time | P95 PHP time | Simulated input tokens | Simulated output tokens |
| --- | ---: | ---: | ---: | ---: |
| Public views | 26.34 ms | 39.64 ms | 49,465 | 17,325 |
| Fixed public queries | 26.84 ms | 36.80 ms | 49,465 | 17,325 |

Times measure local PHP plus MySQL with the in-process transport. The scripted provider reports the token counters. They do not estimate live latency or cost.

Desktop and 390 × 844 Chromium passed the fallback storefront checks for transcript reload, navigation, minimizing, reopening, persistent guest history, OTP sign-in and logout, two-account isolation, redaction, cart confirmation and cancellation, product price changes, legacy replies, clear chat and expiration. Chromium also passed a separate mocked-transport shopping flow with a budget basket, a saved ambiguity, a reply clicked after refresh, a recipe, an exclusion-aware alternative and a switch to secure support.

### Representative public-view cases

All model calls in this table used the scripted provider. The verifier writes every turn to JSONL with its actual fixture context, tool arguments, verified output, final response, elapsed time and token fields.

| Customer message | Relevant context | Calls and intent | Tool and verified facts | Customer-facing result | PHP time | Mock tokens in / out |
| --- | --- | --- | --- | --- | ---: | ---: |
| ₹150 mein 4 logo ke liye sabji batao. | New conversation | 2, budget | `search_products`, Bhindi ₹55 and Aloo Gobi ₹68 | Two packs beside roti, with an item total of ₹123 before delivery | 29.42 ms | 500 / 165 |
| Isko kaise banaye? | Two kits, four people, ₹150 | 1, clarify | Existing choices in scoped context | “Bhindi Masala Kit ya Aloo Gobi Kit, kaunsa banana hai?” | 13.20 ms | 205 / 110 |
| Gobhi wala | Pending question about which kit to prepare | 2, recipe | `product_details`, verified cumin, cauliflower and potato preparation | Sauté cumin, add the vegetables and spices, then cook covered until tender | 24.64 ms | 500 / 165 |
| Bhindi pasand nahi. | Recipe for Aloo Gobi just discussed | 1, conversation | Scoped preference updated to exclude bhindi and okra | “Theek hai, aage se bhindi ke bina options dekhenge.” | 13.73 ms | 205 / 110 |
| Kuch aur batao. | Four people, ₹150, bhindi excluded | 2, budget | `search_products`, Aloo Gobi ₹68 and spinach ₹34 | Aloo Gobi with palak, item total ₹102 before delivery | 26.10 ms | 500 / 165 |
| Meri complaint ka kya hua? | Prior shopping conversation | 1, support | PHP supplies the sign-in or My Support link | Directs the customer to My Support for their complaint updates | 9.67 ms | 205 / 110 |
| 452001 | The customer asked about delivery coverage | 2, delivery | `store_information`; PHP checked the supplied postal code, exposing only the coverage result | Confirms delivery coverage and offers the existing delivery panel | 36.12 ms | 500 / 165 |

## File inventory

| Area | Files |
| --- | --- |
| Conversation and public retrieval | [context.php](../includes/ai_support/context.php), [conversation.php](../includes/ai_support/conversation.php), [tools.php](../includes/ai_support/tools.php), [public_data.php](../includes/ai_support/public_data.php), [service.php](../includes/ai_support/service.php), [kitchen.php](../includes/ai_support/kitchen.php) |
| Provider, memory and business execution | [provider.php](../includes/ai_support/provider.php), [memory.php](../includes/ai_support/memory.php), [settings.php](../includes/ai_support/settings.php), [shopping.php](../includes/ai_support/shopping.php), [store.php](../includes/ai_support/store.php) |
| Integration and rendering | [bootstrap.php](../includes/bootstrap.php), [message.php](../ajax/ai-support/message.php), [ai-support.js](../assets/js/ai-support.js), [admin AI support](../admin/ai-support/index.php) |
| Verification | [conversation verifier](../scripts/verify-ai-conversation.php), [scenario data](../scripts/data/ai-conversation-cases.php), [fixture seed](../scripts/fixtures/seed-ai-conversation.php), [protection checks](../scripts/test-ai-support-protection.php) |

## Staging update

No new schema migration is required for this change. Staging still needs the existing AI migrations through `1.61.0_ai_support_transcript.sql`, the same private Sodium key used by existing transcripts, and its own configured provider credential. Follow the [cPanel AI Support guide](ai-support-cpanel-deployment.md) for the appropriate public-view or fixed-query setup.

1. Take the normal staging backup, then run `git branch --show-current` and `git diff --check` in this checkout. The branch should be `feature/ai-customer-support`.
2. Set `STAGING_SSH` to the staging SSH account and `STAGING_ROOT` to that account's staging document root. Preview the listed file copy. Remove `--dry-run` only when the destination is verified and the staging update is authorized.

   ```bash
   rsync -av --dry-run --relative \
     ./admin/ai-support/index.php ./ajax/ai-support/message.php \
     ./assets/js/ai-support.js ./includes/bootstrap.php \
     ./includes/ai_support/context.php ./includes/ai_support/conversation.php \
     ./includes/ai_support/kitchen.php ./includes/ai_support/memory.php \
     ./includes/ai_support/provider.php ./includes/ai_support/public_data.php \
     ./includes/ai_support/service.php ./includes/ai_support/settings.php \
     ./includes/ai_support/shopping.php ./includes/ai_support/store.php \
     ./includes/ai_support/tools.php \
     "${STAGING_SSH}:${STAGING_ROOT%/}/"
   ```

3. In staging Admin → AI Customer Support, run **Test API connection** with the saved model. Allow at least 900 maximum response tokens for the smoke test. Existing saved limits stay as configured. The daily request limit counts provider calls, so a tool-assisted turn usually spends two request units.
4. In a new chat, send the six shopping and support turns from the table above. Refresh between the clarification and the answer. Check the application against staging catalogue prices and confirm the conversation stayed scoped to the current customer. A successful admin diagnostic verifies connectivity. The chat smoke also verifies that the configured gateway accepts native tools.
5. To run the full verifier, use a fresh disposable database with the storefront schema and AI migrations through 1.61.0. Export `APNI_TOKRI_DISPOSABLE_DB=1`, `APNI_TOKRI_TEST_DB_NAME` for that database, and `AI_TEST_KEY_FILE` for a private 32-byte fixture key outside the document root. The verifier validates the active database before use.

   ```bash
   php scripts/verify-ai-conversation.php --seed > ai-mocked-views.jsonl
   php scripts/verify-ai-conversation.php --queries > ai-mocked-queries.jsonl
   php scripts/test-ai-support-protection.php
   ```

   For live verification, configure the isolated fixture with an authorized staging provider credential through the existing encrypted settings, give the fixture an appropriate request and token budget, then run `php scripts/verify-ai-conversation.php --live > ai-live.jsonl`. Use `--seed --live` only on a fresh disposable database that already has the authorized provider configuration. The live verifier rejects the synthetic key.

## Remaining limitations

- Live provider tool compatibility, semantic quality and actual billing are still unverified from this checkout.
- Stock, selling price, quantities, exclusions and totals are checked against current catalogue records. General cooking prose and public-policy paraphrases also depend on the model and the available published information. The assistant gives separate guarded guidance for allergies and medical diets.
- The privacy screen combines existing denied-request rules and pattern-based redaction. Ambiguous or sensitive inputs can be routed to local support. Personal records are never available to the model's tools.
