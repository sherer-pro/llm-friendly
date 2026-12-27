# Testing

## Implementation quality checks

The GitHub Actions workflow in `.github/workflows/quality.yml` runs the following checks on pushes and pull requests. The PHP matrix covers 7.4 and 8.4 with DOM and mbstring. The browser-independent JavaScript test uses Node 22 in CI. No application secrets, package installation or database are needed.

```bash
composer validate --strict
composer run lint
composer run test
node --check assets/llmf-admin.js
node --check assets/llmf-autosave.js
node --check assets/llmf-pickers.js
node --check assets/llmf-checks.js
node --check assets/llmf-editor.js
node tests/admin-save.js
```

The PHP runner includes the following suites. `export-quality.php` exercises override dependencies, nested blocks and canonical URLs. `publication-quality.php` injects lost ownership, a changed generation and failed option writes. `catalog-quality.php` exercises cached candidates, interrupted scans and partial topic updates. `settings-quality.php` checks exclusions, save failures, preview, status and REST limits. `editor-quality.php` covers metadata limits, concurrent changes, failed writes, deletion and review. The Node tests drive the production queue through controlled responses, conflicts, lost acknowledgements, retries and undo.

Run `php tests/benchmark.php` separately to compare a fresh page with cached candidate IDs. It uses 201 synthetic posts, 100 candidates per page, 17 samples per case and exclusion IDs outside that page. It checks document equality and cursor progression. A settings read counts a call to `get_option('llmf_options')`, which may hit an object cache. Timings are descriptive and have no pass threshold. For database measurements, the isolated SQL runner below reports medians of seven samples for the second page with 0, 500 and 5,000 exclusions. The last case exercises the supported upper bound, above the default of 500.

All three WordPress runners share `tests/wordpress-bootstrap.php`. They require CLI, explicit write opt-in, a local home/site/admin host and the exact active plugin entrypoint from the checkout being tested. Run one at a time on a disposable installation. The SQL runner also requires loopback and an isolated `llmf_` table prefix. Avoid an external object cache for request-local measurements.

For publication acceptance, warm both modes, withdraw a post and repeat the request with its old validator. A date-only request must return a fresh body and the current ETag must allow a bodyless 304. After restoring an autoloaded publication, verify that regeneration removes it from `alloptions` and exposes the new revision in the same request. While a worker is preparing to publish, attempt a second regeneration. It must fail while the first lease is valid. After a controlled takeover, resume the old write and check that only the new revision is visible. Perform takeover tests only on disposable data.

### Settings page acceptance

- Use an isolated site. Start with a published post, an enabled type, a disabled type and one exclusion. Add an exclusion before enabling the second type. Check anonymous URLs before and after confirmation. Disable the type, reload, re-enable it and verify that its IDs remain excluded. Confirm that an intentional clear is reversible.
- Type quickly and use an IME. Leave a URL unfinished while another save completes. Verify that the normalized value from the server never replaces newer input. Enter in the search, comparison and HTTP fields must invoke only their own action. Delay a search, press Escape and clear it. The results must remain closed. Use 21 or more matches with long, identical titles. Verify page continuation, ID labels, focus and position after pin movement.
- Simulate a disconnect before writing and after committing, then repeat with an HTML 503, a JSON 500, an expired nonce and changed permissions. Keep input and recovery local to the field. Compare the displayed state with a fresh server read. Open two tabs and edit against the same revision. Resolve a collision using each option. No unrelated field may be overwritten.
- Undo before dispatch, while waiting, after a successful write and after navigating to another section. Verify that an undo affects only its own field or related group. Reload or navigate away and back. No old undo action may survive, including when the page comes from the back/forward cache. Verify that the browser does not persist the history.
- Disable JavaScript. Confirm that unavailable actions are hidden. Submit with no type, correct the form without losing typed text, and verify a 303 redirect on success. Simulate a truncated form without the end marker. Verify zero writes. Rebuild separately and confirm that a success notice appears only once.
- With both channels separately enabled and disabled, compare the actual GET and HEAD responses with the dashboard. Check the old path and new path immediately after a change and after undo. Verify that a stale scan prompts a restart and that a delayed scan response cannot replace an HTTP report.
- In Classic and block editors check missing permissions, changed source, concurrent edits, clear, retry, a failed metadata write and a text change during save. Verify Unicode limits and one-time review. Compare cold, scheduled and admin-generated documents for two different administrator locales using the same site language.
- Check the keyboard, screen reader, visible focus, reduced motion, forced colors, zoom and touch input at 320, 390, 782, 783, 1024 and 1366 px. On a disposable copy compare the stored IDs, Markdown, public URLs and disabled fields across an upgrade and rollback.

## Local Syntax Check

Run:

```bash
composer run lint
```

If Composer is unavailable, run `php -l` against the plugin entrypoint and every PHP file in `inc/`.

## Lightweight Regression Tests

Run:

```bash
composer run test
```

These tests use WordPress stubs to cover Markdown helper safety, settings sanitization, `llms.txt` linked-list structure, discovery relations, Markdown canonical/noindex/Vary headers, content-negotiation decisions, export eligibility, and Gutenberg block conversion for links, files, embeds, details, nested content, and code fences.

`tests/markdown-conversion.php` runs isolated fixtures in both content profiles as part of the same suite. It covers old HTML-only lists, new list-item slots, empty lists, mixed three-level nesting, non-1 ordered starts, marker-width changes, multiline items, paragraphs after child lists, quote citations, linked/code labels, entities, delimiter whitespace, canonical-relative links/images in a subdirectory installation, unsafe destinations and old warmed cache entries. The captured 0.2.1 fixtures remain unchanged.

For conversion acceptance, parse the resulting Markdown with a CommonMark/GFM parser and compare list trees (item order/text, list type/start and parent), quote attribution and inline nodes with source HTML. An ordered child starting above 1 needs a blank line to prevent CommonMark treating its marker as paragraph text. Verify code samples become code nodes, links inside code remain links, and fragment-only references resolve to existing canonical HTML IDs from both HTTP responses and saved `.md` files. Keep public HTTP snapshots and temporary measurements in ignored local directories; do not run the database-writing WordPress suites without explicit authorization.

`tests/extensions.php` covers opt-in language labels, two independent providers, malformed values, inactive settings, AJAX and ordinary form submission, unsaved snapshots, safe destinations and cache revision changes.

### Language integration acceptance

1. Open a site without providers. Check that Integrations is absent and generated titles remain unchanged. Enable labels and check the site language in both index modes and the detailed catalog.
2. Register the example provider from README plus a language callback for two items. Compare trial modes, change a provider switch and undo it. Save with and without JavaScript. Check metadata, generated links and manual entries. Deactivate the provider, save a different setting and reactivate it to confirm that its switches survive.
3. Warm the root, catalog and Markdown caches. Change only a provider revision and a linked destination. Check the refreshed Markdown through the direct `.md` route and content negotiation, inspect the root cache status, and resume the stale coverage scan. Check that manual overrides and media URLs remain unchanged.
4. Deny a related item after warming the caches. Check that a direct request, index link, catalog entry and provider metadata no longer disclose it. Verify the same behavior through a server that forwards static-looking `.md` paths to WordPress.

## WordPress Integration Scenarios

Verify in a local WordPress 6.0+ install with PHP 7.4+:

- Settings sanitization: save valid and invalid `post_types`, `base_path`, `sitemap_url`, `excluded_posts`, `site_author_override`, and long custom Markdown blocks.
- Essential links: save valid and invalid `llms_essential_links` lines (`Title | URL | Notes`), confirm the offending line is identified and the prior list remains intact, site-relative URLs are expanded in `llms.txt`, configured front page/posts page/privacy policy links appear when available, and the section appears after "Main links" and before recent post-type sections.
- Custom llms.txt notes: submit ATX and setext headings in `llms_custom_markdown`; confirm heading markers are removed while fenced-code headings remain untouched.
- Sitemap validation: verify site-relative and same-site absolute sitemap URLs are saved, the dashboard rejects external URLs without replacing a saved value, and `llmf_allow_external_sitemap_url` can explicitly allow them.
- Markdown sanitization: as a user without `unfiltered_html`, save `<script>`/unsafe HTML in `llms_custom_markdown` and `_llmf_md_content_override`; verify that forbidden markup cannot become public and that an editor rejection retains the draft and the last good version. Check the length caps and Markdown line breaks.
- Per-post descriptions: save `_llmf_llms_description` through the editor metabox, verify the 500-character default cap, and confirm it appears on the same linked line in `llms.txt` and in the plugin-defined Markdown export JSON metadata.
- Exclusion validation: reject new IDs for another type, non-public posts and duplicates. Check the default limit of 500. Temporarily hide an already excluded post, save the full form, republish and verify the exclusion is still effective. Repeat after explicitly removing that exclusion.
- REST/editor permissions: a user can save `_llmf_md_content_override` and `_llmf_llms_description` only for posts they can edit.
- Public REST reads: overrides and descriptions are absent from normal and `_fields=meta` responses, including password-protected/excluded posts and disabled Markdown exports. Authenticated `context=edit` reads and writes remain available to permitted editors.
- Markdown override preservation: multiline Markdown, fenced code blocks, blank lines, headings, lists, and escaped Markdown characters survive Classic Editor and Gutenberg metabox saves.
- Click the post type card or its checkbox to change a type. Outside the card, clicking an empty gap must leave the choice untouched. Clicking Remove must never also toggle an exclusion.
- Markdown metadata: `.md` exports include `description`, `author`, and `publisher`; description falls back from per-post LLM description to Yoast SEO meta, explicit excerpt, then generated content summary; author uses `site_author_override` before post author display name.
- Public endpoints: disabled Markdown, disabled `llms.txt`, excluded posts, password-protected posts, and non-public post types return 404.
- llms.txt structure: every generated list item in an H2 file-list section starts with a valid Markdown link, summaries remain on that same line, and post types without exportable items do not create empty sections or placeholder bullets.
- Discovery and headers: frontend HTML advertises `/llms.txt` with `rel="describedby"`; supported singular views also advertise their `.md` representation with `rel="alternate"`. `.md` and `/llms.txt` include `Content-Type`, `X-Content-Type-Options`, `ETag`, and `Last-Modified`; `.md` combines canonical and describedby relations in one `Link` header and sends `X-Robots-Tag: noindex` when `md_send_noindex` is enabled; neither endpoint sends `nofollow`.
- Content negotiation: with `enabled_content_negotiation` disabled, canonical URLs always keep their normal HTML behavior. With it enabled, explicit `Accept: text/markdown` GET and HEAD requests for eligible singular posts return the same representation and validators as `.md`; `q=0`, wildcard-only Accept, POST, REST, feeds, previews, 404s, attachments, drafts, private/password-protected/excluded posts, and unselected post types do not negotiate Markdown.
- Cache variation: when content negotiation is enabled, verify `Vary: Accept` is merged with existing values on HTML and Markdown responses. Test the actual page cache, reverse proxy, and CDN with alternating HTML and Markdown requests to the same URL and confirm neither variant leaks into the other cache key.
- Conditional responses: negotiated and explicit `.md` responses return `304` for matching ETags; metadata-only changes are not hidden by `If-Modified-Since`.
- Apache/FastCGI conditional responses: after a metadata-only update, an IMS-only request returns `200` with the new body and no Last-Modified header; an old ETag also returns `200`, while the current ETag returns `304`. Ordinary GET/HEAD responses retain Last-Modified.
- Shared Markdown context: use a public Query Loop containing post titles/excerpts and synthetic private/password-protected records. Warm the Markdown cache first as an editor and then anonymously; neither result may contain protected content. Repeat with a valid post password cookie, and confirm the original user/cookie is restored after a render exception.
- Check a canonical provider in both index modes and in the Markdown JSON and HTTP Link header. Check a malformed URL, a URL with user information, and a cross-origin canonical. Relative links and HTTP redirect targets must remain unchanged.
- Compare a denied export in the authenticated diagnostics and in a public request. Provider reasons must stay in the dashboard. Verify that changing provider data updates cached output even when the post remains untouched.
- Check a dynamic block, a skipped block nested inside a group, a figure with a disclosure inside and outside the caption, and a widget with JSON script data. Check both content profiles and a manual override.
- Developer filters: verify `llmf_markdown_cache_ttl` changes Markdown transient lifetime and `llmf_debug_headers_enabled` adds the expected `X-LLMF-*` diagnostics to `/llms.txt` responses only when enabled.
- AI crawler diagnostics: verify the settings page shows OAI-SearchBot, GPTBot, ChatGPT-User without a robots.txt snippet, Googlebot/Search AI features, Google-Extended, and the configured sitemap URL. Confirm the UI separates discovery, indexing, crawler access, and training/licensing permissions and does not modify `robots.txt` automatically.
- Server routing: test pretty permalinks on Apache and Nginx, ensure `.md` and `/llms.txt` reach WordPress before static-file rules, and re-save Permalinks after endpoint/base-path changes.
- URL safety: unsafe link/image protocols are omitted, while URLs with spaces or parentheses remain valid Markdown destinations.
- Markdown conversion: verify buttons, file/download blocks, embeds, details blocks, group/columns/media-text containers, nested lists, and code containing backticks preserve useful text and URLs.
- AJAX exclusions: verify missing/invalid nonce, insufficient capability, invalid post type, duplicate/excluded results, and one-character multibyte searches return the expected errors or filtered results. Check that a newly checked exportable post type can be searched before saving the settings form.
- Cache behavior: test manual and automatic regeneration, metadata changes, trash/delete/untrash and status changes. A previously valid map can serve during a routine update only while visibility and settings remain valid. Expect `503` when replacement is blocked and no valid map remains. Confirm Markdown transient keys change when metadata changes.
- Privacy invalidation: warm llms.txt, then make a listed post private, draft, password-protected, trashed, or deleted. Verify immediate removal and rejection of the old ETag in both auto/manual modes, including real admin requests with Settings API sanitization registered.
- Administrative regeneration: verify a valid administrator nonce rebuilds cache/revision without changing user settings. An active lock returns a retryable `503` instead of a success redirect. Reject forged cache fields in settings input.
- Credential-bearing URLs: reject userinfo in sitemap URLs, including with the external sitemap opt-in filter enabled, and omit userinfo URLs from Markdown links/images and Essential links.

## Security Hardening Verification: 0.2.1

Verified on 2026-10-06 with WordPress 7.1.2, PHP 8.4.19 and Apache/FastCGI at the local test site. PHP cURL retained TLS verification. The integration run passed 65 checks, including setup and cleanup checks.

| Finding | Confirmed behavior |
| --- | --- |
| SEC-01 | Public REST responses omit editor metadata for public, password-protected and excluded posts, including `_fields=meta` and disabled exports. Permitted editor reads and writes still work; subscriber edit-context reads return 403. |
| SEC-02 | A privileged Query Loop control can read synthetic private/password-protected excerpts, but editor-first Markdown cache warming cannot publish either excerpt. User and password-cookie state is restored after exceptions, including an initially absent cookie. |
| SEC-03 | Private, draft, password, trash, delete and exclusion changes immediately remove warmed content in both auto and manual modes. Old llms.txt ETags return the new 200 response, and the revoked Markdown endpoint returns 404. |
| SEC-04 | Missing/invalid nonces and insufficient capability return 403. Successful administrator regeneration advances the cache revision without changing user settings; a held lock returns 503. Ordinary settings cannot inject cache contents. |
| SEC-05 | Metadata-only changes update ETags. IMS-only GET/HEAD requests return 200 without Last-Modified; an explicit CGI Status prevents Apache's fallback condition handling and stays internal. Matching ETags return empty 304 responses and take precedence over IMS. HTML and negotiated Markdown retain Vary: Accept. |
| SEC-06 | WordPress-backed URL sanitization rejects userinfo, including with external sitemap opt-in. Generated sitemap and Markdown link destinations omit it. Safe opted-in external URLs remain supported. |

The run restored the exact raw settings baseline before refreshing cache, preserved every user setting during that refresh, restored rewrite rules and related cron events, and removed all fixture posts/users and their Markdown caches. The final public llms.txt response returned 200 without fixture markers.

The lightweight suite also passed 208 assertions on PHP 7.4.33. Production caches/CDNs, Nginx routing and other WordPress versions remain outside this integration verification.

## Opt-in Mechanics Verification

Version 0.3.0 adds independent `legacy/structured` index and `legacy/enhanced` content modes. Run the required reproducible gates:

```bash
composer validate --strict
composer run lint
composer run test
node --check assets/llmf-admin.js
```

The lightweight suite includes exact synthetic 0.2.1 output fixtures for the root map, Markdown metadata/body and Gutenberg conversion. It checks missing-key defaults without migration writes, partial settings preservation, mode switchback, pinned ordering/caps, public taxonomy and parent validation, forged query values, filtered cursor progression, current privacy/filter checks on cached IDs/dependencies, reusable-block changes and override review states. It also covers description priority, multibyte preview limits, tables/captions/media/code, anonymous exception restoration, new action capabilities/nonces and bounded HTTP checks. Its 10,000-record traversal is separate from the real SQL test below.

### Active WordPress integration

Run `tests/wordpress-mechanics.php` against a disposable/local WordPress with this checkout active. PHP cURL must be available. PowerShell example:

```powershell
$env:LLMF_WP_ROOT = 'D:/OSPanel/home/sherer.loc/public'
$env:LLMF_TEST_ALLOW_WRITES = '1'
$env:LLMF_HTTP_RESOLVE = 'sherer.loc:443:127.0.1.11' # Optional local DNS override
php -d "sys_temp_dir=$env:TEMP" tests/wordpress-mechanics.php
```

The script temporarily changes plugin configuration/rewrite rules and creates only uniquely named fixture posts, categories and users. It never changes existing posts/users. It snapshots raw plugin options, internal publication/job state, rewrite rules and plugin cron events, restores them in `finally`, deletes owned fixtures/caches, refreshes the original root without altering user settings and checks the clean public response. On a local Sherer Site Core installation requiring 2FA, only newly created fixture users are enrolled through its existing service; fixture recovery/enrollment notices are deleted on cleanup. Credentials are not printed or written to fixture files. TLS verification remains enabled.

The fixture set contains ten fixed content questions with identifiable facts and sources: Classic paragraphs, headings, an older Gutenberg list, nested lists, a simple table, code, an image/caption, a relative link, a complex table and a reusable block. All ten source URLs must be found through the type index and must preserve their answer fact in Markdown. This is deterministic content/navigation acceptance, not an evaluation of a third-party LLM's answers.

| Scope | Evidence from the runner |
| --- | --- |
| Content discovery | Ten source/fact checks, pretty catalog routes, numeric term routes, nonempty topic projection and hierarchical parent scope |
| HTTP | GET/HEAD equivalence, ETag 304, IMS-only metadata refresh and explicit Accept/Vary negotiation |
| Public boundaries | Private/draft/password/excluded items, forged direct query vars, warmed catalog/root revocation in manual mode |
| Dependencies | Changed/hidden reusable sources, filtered nested container fallback and manual override source state |
| Permissions | Anonymous and five standard roles; valid comparison access only for administrators and invalid diagnostic nonces denied |
| Compatibility | Switchback preserves pins, disables direct catalog access and repeated activation hooks preserve settings/historical overrides |
| Cleanup | Fixture post/user/term deletion, exact raw settings/rewrite/plugin-cron restoration, setting-preserving cache refresh and clean root |

### Real 10,000-record SQL traversal

`tests/wordpress-scale.php` requires a separate loopback WordPress with an isolated table prefix beginning `llmf_`. It deliberately refuses the normal local site's prefix. Configure `LLMF_WP_ROOT` and `LLMF_TEST_ALLOW_WRITES=1` as above, then run:

```bash
php tests/wordpress-scale.php
```

The runner inserts 10,000 uniquely marked records of a temporary process-local public type, walks real `WP_Query` ID cursors, rejects the entire first page and every thirteenth later record, checks SQL LIMIT/no count queries, and deletes only its marked rows in `finally`. Plugin settings and scan jobs are not saved. Expected result: 101 bounded pages, 9,138 eligible records, no gaps/duplicates, completed cleanup. This tests query shape and complete traversal; it is not a production latency benchmark or a simulation of concurrent writes during pagination.

### Browser acceptance

On an isolated site, verify new mode choices, pin search/add/reorder/removal, trial comparison, autosave, fallback form submission, switchback and coverage start/continue. Check that disabled buttons recover after errors, result text is inserted through safe DOM APIs, and endpoint errors remain distinct from an environment unable to complete a check. Compare desktop and 390 px layouts for horizontal overflow and access to the controls. Live local TLS or an unusual loopback port may prevent WordPress's own safe HTTP probes; cURL endpoint success does not turn that diagnostic limitation into an availability pass.

Verified on 2026-10-06:

| Environment / check | Result |
| --- | --- |
| PHP 8.4.19 | Composer strict validation, complete PHP lint, 439 assertions and admin JavaScript syntax passed |
| PHP 7.4.33 | 439 assertions and PHP lint, including generated translation runtime files, passed |
| WordPress 7.1.2 / PHP 8.4.19 / Apache FastCGI / HTTPS | 89 integration checks passed; TLS verification retained |
| WordPress 6.0 / PHP 7.4.33 / built-in loopback HTTP server | 89 integration checks passed |
| WordPress 6.0 real SQL traversal | 10,000 fixture records, 101 bounded pages and 9,138 eligible records, without gaps/duplicates; fixture rows removed |
| Six plugin locales | New strings translated; placeholder consistency and generated catalog/runtime files checked |
| WordPress 6.0 browser UI | Search/add/reorder/remove pins, unsaved comparison, save/reload, mode switchback with retained pin order and coverage start/continue passed |
| Responsive layout | Desktop comparison has two columns; the 390 px viewport has one. Document scroll width equals client width in both layouts (1,265 px desktop, 375 px mobile, excluding the scrollbar) |

All ten fixed source/fact questions passed in each WordPress integration environment. Browser diagnostics correctly reported an inability to complete the safe HTTP probes on the isolated loopback port; those probes were not recorded as availability passes. The integration runners restored the local site's original settings/rewrite/plugin-cron state and removed their fixture data. The separate minimum-version site and its twelve isolated database tables were removed after browser acceptance; its loopback server was stopped.

Production page caches/CDNs, Nginx/static-file routing, multisite, a live Yoast installation and other PHP/WordPress combinations remain outside this run. The real SQL test does not establish production latency or behavior under concurrent writes.

## Unavailable representations

The independent `tests/unavailable-markdown.php` provider checks no-provider behavior, the neutral context, anonymous validation, Markdown/HTML selection, withdrawal, invalid results and forbidden destinations. In WordPress, verify GET/HEAD, an unknown historical base, current routes, the legacy blog alias, disabled/excluded exports, stale conditional requests and a self-targeting provider. Available exports must bypass the hook. Verify server routing of historical `.md` paths before treating an HTTP 404 as a plugin result. A site integration should separately verify its own rule storage, lifecycle and cache invalidation.

## Release 0.4.1 verification

With the same local write guard used above, run `php tests/wordpress-unavailable-markdown.php`. This runner accepts only loopback hosts or the explicitly authorized `sherer.loc`. It temporarily installs a uniquely named MU provider for one exact fixture path at a time, then removes its provider, records and options and restores original plugin settings, rewrite rules and plugin cron events. Run local integration suites sequentially.

The audit reproduced two defects: a same-host HTTPS-to-HTTP destination was accepted, and withdrawing a post during legacy root generation could be overwritten by that worker publishing its stale snapshot. The fixes enforce the site's origin, reject browser-normalized path escapes, abort outdated root generation, and revalidate cached root IDs/dependencies in both modes. The root settings hash changes once to rebuild caches created before visibility tracking was enabled for legacy output. The public filter signature, legacy output fixtures and saved user settings are preserved.

For a cold request-local object cache with 51 tracked posts on sherer.loc, the added visibility check initially required 52 SQL queries. The final implementation required two queries, including one batched post lookup; each post batch is limited to 100 IDs. This is a query-count comparison, not a production latency benchmark.

Verified on 2026-10-30:

| Environment / check | Result |
| --- | --- |
| Final PHP 8.4.19 / PHP 7.4.33 gates | 520 assertions on each; Composer strict validation/lint, PHP 7.4 lint of all 26 PHP files including generated translations, JavaScript syntax and Git whitespace checks passed |
| Independent WordPress 6.0 / PHP 7.4.32 / standard Twenty Twenty-Two theme | 89 mechanics checks and 49 unavailable-URL HTTP checks passed; no Site Core or custom theme installed |
| Independent WordPress home in `/subsite` | The same 49 HTTP checks passed with the WordPress base-path boundary enabled |
| Isolated `llmf_audit_` SQL tables | 10,000 records, 101 bounded pages, 9,138 eligible records, no gaps/duplicates; fixture cleanup completed |
| WordPress 7.1.4 / PHP 8.4.19 / sherer.loc | 89 mechanics and 50 unavailable-URL HTTP checks passed, including HTTPS downgrade rejection and publication-withdrawal interleavings |
| Site Core integration | Its 69 lifecycle checks passed with LLM Friendly 0.4.1 |
| Browser / authenticated administrator | Settings change survived reload; Gutenberg preserved multiline Markdown, a fenced PHP block and the description after save/reload; fixture removed and original settings restored |

HTTP acceptance covers missing providers, available-export bypass, current/historical/legacy/encoded paths, tracking queries, GET/HEAD, Markdown/HTML fallback, forbidden destinations, malformed provider responses, 410 privacy, no-store headers, stale validators, and interrupted publication in both index modes. Existing mechanics acceptance covers authenticated/public REST, role/nonce failures, warmed-cache revocation, opt-in negotiation and content conversion.

Production caches/CDNs, Nginx routing, multisite and third-party redirect providers other than the independent fixture and Site Core were not exercised. The controlled publication interleaving does not constitute an exhaustive stress test of all concurrent writes.
