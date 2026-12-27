=== LLM Friendly ===
Contributors: skreep
Tags: llms.txt, markdown, ai, llm, export
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.5.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Publish llms.txt, Markdown exports and optional structured catalogs for selected public WordPress content.

== Description ==

LLM Friendly gives your WordPress site predictable, machine-readable entry points for AI assistants, search/indexing bots, internal knowledge tools, and readers who prefer plain text.

The plugin works without a specific theme, archive status or redirect plugin. Independent integrations can supply replacements for unavailable Markdown URLs: the plugin validates the destination and returns a permanent redirect or a generic 410 response. It does not include a redirect manager or store redirect rules.

Instead of asking crawlers to infer your site structure from HTML alone, the plugin publishes a focused `/llms.txt` index and optional Markdown versions of selected public content. You stay in control of what is exposed, how dense the index should be, which endpoints should be noindexed, and which posts or pages should be excluded.

= What the plugin creates =

1. `/llms.txt`

The generated llms.txt file includes the site title and description, main links, sitemap and RSS references, an Essential section for important pages or curated resources, and recent items grouped by selected post type. Items can link to Markdown exports when Markdown is enabled, or to canonical HTML URLs when it is not.

2. Markdown exports

For selected public, publicly queryable post types, the plugin exposes `.md` endpoints under:

`/{base}/{post_type}/{path}.md`

Each Markdown export includes a stable, plugin-defined JSON metadata block with title, URL, published and modified dates, language, description, author, and publisher, followed by a Markdown conversion of the post content. Frontend pages advertise `/llms.txt` with a `describedby` link, while supported singular views also receive alternate Markdown links.

An optional content-negotiation mode can return the same representation from canonical singular URLs when a client explicitly sends `Accept: text/markdown`. The mode is disabled by default and uses `Vary: Accept`, so it should only be enabled when every page cache, reverse proxy, and CDN respects that header.

= Why site owners use it =

* Give AI tools a concise map of your most useful public content.
* Offer Markdown versions of posts, pages, and safe public custom post types without changing the canonical HTML experience.
* Ask search engines to skip indexing `/llms.txt` and `.md` files with separate noindex controls enabled by default.
* Add short AI-facing descriptions from a per-post field, SEO meta description, excerpt, or generated content summary.
* Exclude individual items from both `/llms.txt` and Markdown exports without changing their WordPress visibility.
* Preview generated llms.txt content before relying on the public endpoint.
* Review practical AI crawler policy guidance for OAI-SearchBot, GPTBot, ChatGPT-User, Googlebot/Search AI features, and Google-Extended.

= Language labels and integrations =

Enable language labels to show a language tag beside generated titles in llms.txt and detailed catalogs. The setting is off by default. The plugin uses your site language unless a provider supplies a language for an individual post. Providers can also add checkboxes to the Integrations panel, adjust automatically converted links and declare cache dependencies. The Integrations section saves active switches automatically. No language plugin is required.

= Key features =

Choose the index structure and content processing mode independently. Both settings default to legacy behavior.

* Independent index structure (legacy/structured) and content processing (legacy/enhanced) controls, with a preview of trial modes alongside saved settings.
* A short structured root map, up to 100 ordered pinned selections, detailed content-type/topic indexes and bounded cursor pagination under /{base}/catalog/.
* Paragraph-based enhanced summaries, improved lists/tables/media/code conversion, published reusable-block dependency tracking and manual override review status.
* Administrator-only HTTP availability checks and a resumable coverage scan, with conversion warnings and a clear distinction between exportable content and inclusion in the short map.
* Switching back retains new selections and manual content. Existing export URLs, JSON metadata and Essential links remain supported.

* llms.txt endpoint with cached generation, ETag/Last-Modified support, v2-compatible linked lists, main links, sitemap/RSS references, an Essential section, selected post-type sections, optional item descriptions, and an optional custom Markdown notes block.
* Markdown exports for selected public, publicly queryable post types with Gutenberg/HTML-to-Markdown conversion, plugin-defined JSON metadata, canonical/describedby Link headers, alternate Markdown discovery links, and transient-based body caching.
* Optional `Accept: text/markdown` content negotiation on canonical singular URLs with `Vary: Accept`; disabled by default for cache safety.
* Settings overview with export status, indexing settings, last HTTP check and copy actions for the map URL and Markdown URL pattern.
* Configurable Markdown base path, for example `/llm/post/example.md`, with post type controls for posts, pages, and safe public custom post types.
* Paginated content search with per-type exclusions and a chance to review exclusions before enabling a type.
* Separate noindex header controls for `/llms.txt` and Markdown exports.
* Auto or manual llms.txt regeneration; manual rebuilds are available from Checks.
* Live llms.txt preview that uses saved settings and does not update the public cache.
* Optional excerpts/descriptions in llms.txt. Description priority is: per-post LLM description, SEO meta description, explicit excerpt, then a generated content summary.
* Per-post "Markdown override (LLM Friendly)" metabox for custom Markdown or Gutenberg block markup, plus a one-line llms.txt description field.
* Optional site title, site description, and author overrides for generated metadata.
* Same-site sitemap URL validation. External sitemap URLs are rejected unless a developer explicitly allows them with a filter.
* AI crawler diagnostics with policy examples and documentation links for OAI-SearchBot, GPTBot, ChatGPT-User, Googlebot/Search AI features, and Google-Extended. The plugin does not edit robots.txt automatically.
* Hardened public export boundaries: attachments, drafts, private content, password-protected posts, and non-public/non-queryable post types are excluded by default.
* KSES sanitization for users without `unfiltered_html`, length caps for custom Markdown fields, and developer filters for edge cases.

= Requirements =

* WordPress 6.0+
* PHP 7.4+

On an incompatible installation, an admin notice explains why the plugin was disabled.

== Installation ==

1. Upload the plugin to the /wp-content/plugins/ directory, or install it through the WordPress plugins screen.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Go to Settings -> LLM Friendly.
4. Enable llms.txt and/or Markdown exports, choose post types, configure base path (optional).
5. Wait for the saved status. Open Checks to verify public addresses. With JavaScript disabled, click Save changes.
6. If you changed the base path or endpoints, re-save Permalinks if your server has custom rewrite rules.

== Frequently Asked Questions ==

= How do I save or undo a setting? =

Settings save automatically. Finish editing a URL or multiline block by leaving its field. When enabling another content type, review exclusions first and confirm that type. Use Undo while the same settings page is open. Leaving or reloading the page clears the undo history. If someone else changes a setting, review the saved and entered values before choosing which to apply. Without JavaScript, use Save changes. Undo and interactive checks require JavaScript.

= Does a preview or comparison change the site? =

Preview shows saved settings. Try other modes compares trial choices without applying them. Public address checks can rebuild a missing or stale llms.txt, including in manual mode. The post editor saves Markdown and description fields when you save the post.

= Will the new modes turn on when I update? =

No. Index structure and content processing both default to legacy. Enable them independently in Settings -> LLM Friendly after comparing trial output. Switching back preserves pins, topic selections and manual Markdown. There is no destructive data migration.

= How do I reach the complete structured catalog? =

Enable structured index mode and llms.txt. Follow Content catalog from /llms.txt, or open /{base}/catalog/index.txt. Follow Next page links even when a filtered page has no items. Topic indexes are built in background batches; type indexes remain available while the scan runs. Catalog entries use canonical HTML when Markdown is disabled.

= Why can diagnostics say Unable to check? =

WordPress may block loopback requests or fail local TLS or DNS checks. This status means the check could not complete. Confirm the endpoint from a separate browser session or HTTP client.

= Where is llms.txt stored? =

The plugin serves llms.txt dynamically via WordPress. It is not a physical file on disk.

= Markdown exports return 404. Why? =

Most often this is a rewrite or web-server routing issue. If you run Nginx in front of Apache, make sure .md requests are routed to WordPress (not handled as static files).
When you change the base path, flush permalinks and confirm that `.md` and `/llms.txt` are not short-circuited by static file rules.

= How do I keep Markdown out of search results? =

Enable the "Send noindex header for Markdown exports" option (stored as `md_send_noindex`) to emit the header on all Markdown responses.

= How do I enable Accept: text/markdown? =

Enable "Serve Markdown when a client explicitly requests it" in the Markdown exports panel. The option is stored as `enabled_content_negotiation` and is off by default. Before enabling it, verify that page caches, reverse proxies, and CDNs respect `Vary: Accept`; otherwise a cached Markdown response could be served to an HTML visitor or vice versa.

= Does llms.txt improve Google AI visibility or grant AI usage rights? =

No special Google Search treatment is promised. Google states that llms.txt and Markdown are not specially used for AI Overviews or AI Mode; normal crawling, indexing, and snippet eligibility still apply. Discovery files, noindex directives, crawler access rules, and training or licensing permissions are separate controls. Publishing llms.txt or Markdown does not grant usage rights.

= How do I configure the llms.txt Essential section? =

Use Settings -> LLM Friendly -> llms.txt -> "Essential links". Add one item per line as `Title | URL | Notes`; URLs may be absolute or site-relative. The plugin also adds configured front page, posts page, and privacy policy links when available.

= Can I ship a custom Markdown body, description, or exclude a single item? =

Yes. Open the post editor and use the "Markdown override (LLM Friendly)" metabox. In Gutenberg it appears with the editor's additional panels/metaboxes. The override accepts plain Markdown or block markup, and the llms.txt description field provides a one-line summary for llms.txt and Markdown metadata. If you want to hide a specific entry from llms.txt and Markdown exports, go to Settings -> LLM Friendly -> llms.txt -> "Excluded items", search by title, and add it to the exclusion list.

= Can I use an external sitemap URL? =

By default, the sitemap field accepts site-relative paths and same-site absolute URLs. External sitemap URLs are rejected unless a developer opts in with the `llmf_allow_external_sitemap_url` filter.

= Can a non-publicly-queryable post type be exported? =

Not by default. Public Markdown and llms.txt exports require public, non-attachment, publicly queryable post types. Developers can explicitly opt in safe edge-case types with the `llmf_exportable_post_type` filter.

== Developer Notes ==

* `llmf_resolve_unavailable_markdown` accepts `null`, `array( 'status' => 410 )`, or `array( 'status' => 301, 'target_post_id' => 123 )` for unavailable Markdown URLs. Available exports bypass it. Destinations are validated anonymously and must remain public, password-free and on the same origin; eligible Markdown is preferred over HTML. Providers own their rules and lifecycle. Historical URLs must reach WordPress through the web server.
* `llmf_can_export_post` can deny a post for `markdown`, `llms`, or `llms_search` contexts.
* `llmf_exportable_post_type` can explicitly opt in a public edge-case post type that is safe to expose even though WordPress marks it as not publicly queryable.
* `llmf_markdown_override_max_length` changes the per-post Markdown override length cap. Default: 200000 characters; absolute maximum: 500000.
* `llmf_llms_description_max_length` changes the per-post llms.txt description length cap. Default: 500 characters; absolute maximum: 2000.
* `llmf_markdown_metadata` filters the JSON metadata array emitted at the top of each Markdown export.
* `llmf_markdown_cache_ttl` changes the transient TTL for cached Markdown export bodies. Default: 3600 seconds.
* `llmf_llms_essential_links` filters curated link items emitted in the llms.txt Essential section.
* `llmf_debug_headers_enabled` enables diagnostic X-LLMF-* headers for llms.txt responses when returning `true`.
* `llmf_max_excluded_posts_per_type` changes the per-post-type exclusion cap. Default: 500; absolute maximum: 5000.
* `llmf_allow_external_sitemap_url` allows an external sitemap URL when returning `true`.
* Users without `unfiltered_html` have custom Markdown sanitized with WordPress KSES. Heading markers are removed from the custom llms.txt notes block so user-provided notes cannot break the required llms.txt section order.

== Changelog ==

= 0.5.0 =
* Redesigned Settings with separate sections for content, Markdown, llms.txt, checks and crawler guidance.
* Added automatic saving, undo within the open page and recovery when a save fails or another tab changes the settings. The Save changes button is available without JavaScript.
* Preserved exclusions when a content type is disabled. Review exclusions before enabling a type. Search includes additional pages and item IDs, and pin controls retain keyboard focus during reorder.
* Added clearer GET and HEAD results, comparison of saved and trial modes, and separate controls for resuming a coverage scan and rebuilding llms.txt.
* Improved save feedback and review in Classic Editor and Gutenberg. Preserved unchanged manual Markdown, significant spaces, code examples and backslashes.
* Made public index text follow the site language. Added optional language labels and developer hooks for integration settings, converted links and cache dependencies.
* Updated all six bundled locales and verified WordPress 6.0 and 7.2.

= 0.4.4 =
* Refresh Markdown when reusable blocks in manual overrides change or become unavailable. Preserve surrounding text in nested blocks and resolve relative links against the canonical page.
* Keep withdrawn content out of llms.txt during concurrent updates and failed cache writes. Retry delayed automatic builds and use ETags to validate changes within the same second.
* Speed up catalogs with large exclusion lists and limit recent-post queries to 100 candidates at a time.
* Count coverage against the published map without rendering dynamic blocks during scans.
* Keep existing exclusions when posts temporarily become unavailable. Retain unsaved edits made while an earlier save is in progress and report failed saves.
* Use public HTML links when Markdown is unavailable and keep description limits consistent across the editor and REST API.

= 0.4.3 =
* Scope cached Markdown to the active theme and plugins so it reflects the available dynamic block renderers.

= 0.4.2 =
* Preserve Markdown list structure, quote citations, inline formatting, and canonical-relative links.
* Render public exports with the source post as the WordPress context and support optional HTML for empty sources.
* Preserve literal backslashes in Markdown overrides and descriptions saved through the editor or REST.
* Validate diagnostics and comparison IDs, reject malformed Accept headers, and use consistent HEAD handling across text endpoints.
* Load bundled translations on init and verify compatibility with WordPress 7.2 RC3.

= 0.4.1 =
* Prevent an interrupted llms.txt generation from restoring content withdrawn during that generation; recheck cached visibility in both index modes.
* Batch cached visibility lookups to avoid a separate SQL query for every indexed item.
* Require redirect destinations to retain the site's origin and reject paths that can escape a WordPress subdirectory after URL normalization.
* Expand independent provider and real HTTP regression coverage, document optional redirect integrations, and declare minimum requirements in plugin headers.

= 0.4.0 =
* Add a provider-neutral hook for unavailable Markdown URLs, validated permanent redirects and withdrawal responses.


= 0.3.0 =

* Add independent opt-in structured catalog and enhanced content processing modes; legacy behavior remains the default.
* Add ordered pinned materials, public topic indexes and complete content catalogs with bounded cursor pagination.
* Improve descriptions and Markdown conversion for lists, tables, captions, media, links and code; track reusable source changes.
* Show manual Markdown review status without replacing existing overrides.
* Add unsaved output comparison, administrator-only HTTP diagnostics and resumable coverage scans.
* Revalidate cached catalog entries and reusable dependencies against current public access rules.
* Update all six translations and verify WordPress 6.0/7.1.2 with PHP 7.4/8.4.

= 0.2.1 =

* Restrict editor metadata to authenticated REST edit contexts.
* Render shared Markdown without visitor privileges or post password cookies.
* Immediately revoke cached llms.txt entries when posts become non-public, password-protected, or deleted, including manual mode.
* Fix administrative cache regeneration and report a held regeneration lock as a retryable error.
* Prevent metadata updates from being hidden by Apache/FastCGI conditional responses.
* Reject credentials in sitemap and other published URLs.

= 0.2.0 =

* Align llms.txt item sections with the v2 linked-list format and omit empty sections.
* Add `describedby` discovery for llms.txt and combined canonical/describedby Markdown Link headers.
* Add opt-in `Accept: text/markdown` content negotiation with `Vary: Accept`.
* Update crawler guidance for ChatGPT-User and current Google/OpenAI documentation.
* Clarify that JSON metadata is plugin-defined and that discovery, indexing, crawler access, and usage rights are separate controls.

== Upgrade Notice ==

= 0.5.0 =
Settings save automatically with undo until you leave the page. Existing settings, exclusions and manual Markdown are retained. Check public addresses after updating.

= 0.4.4 =
Update to keep withdrawn content out of cached exports. The first request may rebuild llms.txt. Existing settings and manual Markdown are preserved.

= 0.4.3 =
Refreshes cached Markdown when the active theme or plugin set changes.

= 0.4.2 =
Improves Markdown conversion and preserves backslashes in editor overrides and descriptions. Includes request validation and WordPress 7.2 compatibility testing.

= 0.4.1 =
Privacy hardening for cached llms.txt and validated optional redirects. Works independently of themes and redirect providers; existing settings and legacy output are preserved.

= 0.3.0 =

New catalog and enhanced content modes are optional. Existing installations retain legacy behavior, settings, export URLs and manual Markdown. Compare output before enabling either mode.

== Screenshots ==

1. Settings overview with links to choose content and check public addresses.
2. Markdown export controls, indexing settings and the current URL pattern.
3. Content types and per-type exclusions.
4. HTTP checks, coverage scan and llms.txt rebuild controls.
