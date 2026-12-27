# LLM Friendly

LLM Friendly is a WordPress plugin that exposes:

- `/llms.txt` -- an LLM-friendly index of your site
- Markdown exports for selected post types under `/{base}/{post_type}/{path}.md`

Current version: **0.5.0**

Version 0.5.0 introduces a redesigned settings page, automatic saving with page-scoped undo, clearer public checks and safer Markdown editing. See the changelog in [readme.txt](readme.txt) for the release details.

The goal is to make your site easier to navigate and consume for LLMs, indexing bots, and power users who prefer plain text.

## Features

- Works independently of your theme and site-specific plugins. Optional providers can resolve unavailable Markdown URLs to validated permanent redirects or generic withdrawal responses; LLM Friendly does not store redirect rules or provide a redirect manager.
- Generates a compact `llms.txt` v2-compatible index with main links, an Essential section for key site resources, latest content, optional LLM descriptions, and an optional custom Markdown notes block.
- Exposes `.md` endpoints for selected public, publicly queryable post types (posts, pages, custom post types) with Gutenberg-to-Markdown conversion, plugin-defined JSON metadata, canonical and `describedby` `Link` relations, and per-post Markdown overrides through the "Markdown override (LLM Friendly)" editor metabox.
- Optionally returns the same Markdown representation from canonical singular URLs when a client explicitly sends `Accept: text/markdown`; this mode is disabled by default and sends `Vary: Accept` when enabled.
- Configurable base path for Markdown exports (e.g. `llm`) and per-post-type enable/disable toggles; changing the base path requires updating rewrite rules.
- Manual or automatic regeneration of the cached `llms.txt`, complete with ETag/Last-Modified headers.
- Optional `X-Robots-Tag: noindex` headers for both `llms.txt` and Markdown exports. `/llms.txt` is controlled by `llms_send_noindex`; `.md` endpoints are controlled by `md_send_noindex`; both are enabled by default.
- Toggle excerpts in `llms.txt` via `llms_show_excerpt` to add one-line summaries under each item. The summary uses the per-post llms.txt description first, then SEO meta description, explicit excerpt, and a generated content summary.
- Exclude specific items from both `llms.txt` and Markdown exports through the per-post-type exclusion picker in Settings -> LLM Friendly.
- Outputs `<link rel="describedby" type="text/markdown">` for `/llms.txt` on frontend pages and `<link rel="alternate" type="text/markdown">` on supported singular views.
- Optional site title/description/author overrides and a same-site sitemap URL for generated outputs.
- AI crawler diagnostics for OAI-SearchBot, GPTBot, ChatGPT-User, Googlebot/Search AI features, Google-Extended, and the configured sitemap URL. The plugin does not edit `robots.txt` automatically.

## Requirements

- WordPress 6.0+
- PHP 7.4+

If requirements are not met, the plugin shows an admin warning and does not run.

## Installation

1. Upload the plugin folder to `wp-content/plugins/llm-friendly/`
2. Activate "LLM Friendly" in WordPress Admin -> Plugins
3. Open Settings -> LLM Friendly and configure:
   - Enable llms.txt
   - Enable Markdown exports
   - Select post types
   - Set base path (optional)
4. Wait for **Saved** and use **Checks → Check availability** to test the public URLs. With JavaScript disabled, submit **Save changes** at the bottom of the page.

### Saving and undo

In **Content**, choose exclusions before enabling a new type. The plugin publishes the selection and its exclusions together. Disabling a type retains its exclusions. Removing an exclusion can make the item available again. Search matches are paginated and include item IDs.

Switches, list changes and ordering save automatically. Short text saves after a brief pause or on leaving the field. Finish editing paths and the sitemap with Enter or by leaving the field. Leave a multiline field to apply the complete text. A failed save keeps the input visible. Use **Retry** after a connection failure. If another window saved changes, compare the two values before applying your own or accepting the saved value.

**Undo** applies to settings changed on the current page. You can switch sections without losing it. Leaving, closing or reloading this page clears the undo history. Without JavaScript, changes require explicit submission and there is no undo. Preview, HTTP checks, coverage and manual regeneration have separate actions. A check can cause a missing or obsolete public map to be rebuilt even in manual mode.

The post editor saves manual Markdown and descriptions with the post. Review a manual version against the current source once per change. Check the field messages if the post saved but the plugin reports that a value needs attention.

## Development

- Run `composer validate --strict` to validate the manifest.
- Run `composer run lint` to syntax-check the plugin PHP files.
- Run `composer run test` to execute lightweight regression tests for Markdown conversion, `llms.txt` format, headers, and sanitization.
- Run `node --check` on each script in `assets/` and `node tests/admin-save.js` to check the settings queue. No package installation is needed.
- See [TESTING.md](https://github.com/sherer-pro/llm-friendly/blob/main/TESTING.md) for WordPress integration and performance checks and [REMEDIATION-PLAN.md](https://github.com/sherer-pro/llm-friendly/blob/main/REMEDIATION-PLAN.md) for the implementation review.

## Usage

### Opt-in mechanics and compatibility

Two independent settings control the new behavior. Both default to `legacy`, including when an existing installation has no new keys:

| Setting | Legacy behavior | Opt-in behavior |
| --- | --- | --- |
| `llms_index_mode` | Existing recent-content `/llms.txt` | `structured`: a short navigation map with detailed catalog indexes |
| `content_profile` | Existing descriptions and Markdown conversion | `enhanced`: paragraph-based descriptions, improved static conversion and reusable-source tracking |

Both content profiles preserve old/new Gutenberg and Classic list items, nested list types and numbering, quote citations, inline code and emphasis. Exported relative links and image sources resolve against the canonical HTML page, including fragment-only links. A link inside a code element stays clickable with a code-formatted label. These conversion fixes do not change saved settings or manual Markdown overrides; a converter revision selects fresh Markdown cache entries.

Existing `.md` URLs, custom base paths, the `/blog/` alias, content negotiation, JSON metadata fields, developer filters and existing AJAX response shapes remain supported. No content is rewritten on update. Switching either mode back preserves pinned IDs, taxonomy selections, Essential links and manual Markdown. Partial settings updates retain omitted values; the complete admin form still clears unchecked controls deliberately.

Use **llms.txt → Try other modes** to compare saved settings with a trial combination of index structure and content profile. The comparison does not save plugin settings, rebuild public caches, change rewrite rules or start background jobs. Select an item ID to inspect a particular Markdown export. Long previews are truncated for display without truncating the actual output.

### Language labels and integrations

Turn on **Show language labels in llms.txt and catalogs** to prefix generated post and page titles with their language, for example `PT-BR · Introduction`. It is off by default. Without a provider, the site language applies to each item. Manual Essential links, custom Markdown and the URLs of the index and exports remain unchanged. The Markdown metadata language is independent of this display preference.

The **Integrations** panel appears only when a theme or plugin registers supported controls. These switches use automatic saving and page-scoped undo. Deactivating a provider hides its controls while retaining saved choices for when it returns.

### Structured catalog

The root map keeps the existing section order: site metadata, custom notes, Main links, Essential, then content-type sections. It adds no more than 50 automatic links, including up to 10 pinned items and up to five recently modified items per type. Duplicate automatically added destinations are omitted. Existing notes and manually curated Essential links keep their existing limits and are not shortened to fit the automatic-link budget; the comparison warns when the resulting root is large. The legacy item-count and excerpt controls continue to apply to legacy mode.

Select and order up to 100 pinned public items in settings. Only items in selected types that pass existing export eligibility and the `llms` filter context are listed publicly. Hidden, excluded or deleted pins remain harmless stored selections and are skipped. The full pinned list and all selected content types remain reachable through the catalog.

Catalog routes use the current base path and require both `enabled_llms_txt` and `llms_index_mode=structured`:

```text
/{base}/catalog/index.txt
/{base}/catalog/essential.txt
/{base}/catalog/{post_type}/index.txt
/{base}/catalog/{post_type}/{taxonomy}/index.txt
/{base}/catalog/{post_type}/{taxonomy}/{term_id}.txt
```

Each content page scans at most 100 published, password-free candidates in ascending ID order. Follow the generated Next page link: its `llmf_after` cursor advances past the last scanned candidate even when filters reject an entire page. An empty filtered page can therefore still have a next page. Hierarchical types support `llmf_parent=0` for root items or a valid public parent ID for its direct children. Topic routes use numeric term IDs; only explicitly selected public, publicly queryable taxonomies are accepted. Categories are selected by default where applicable; an explicitly empty selection disables topics for that type.

Nonempty topic indexes are projected by a resumable background job in batches of 100. Until the projection completes, topic indexes link to the immediately available type index. The job resumes through WP-Cron or the Continue scan button. Detailed indexes update automatically even in manual root-regeneration mode. First content pages cache IDs for five minutes; arbitrary cursor pages are not cached. Every cached ID is checked against current visibility and filters before rendering. When Markdown is disabled, catalog entries link to canonical HTML.

Catalog responses support GET/HEAD, ETags, nosniff and the existing llms.txt noindex setting. Use ETags for conditional validation; metadata changes are not hidden by date-only validation. Route `.txt` catalog paths through WordPress alongside `.md` and `/llms.txt`, and re-save Permalinks if custom server routing requires it.

### Enhanced content and diagnostics

Enhanced description priority is custom LLM description, a resolved Yoast SEO description, explicit excerpt, then the first meaningful content paragraph or list item. Derived summaries use up to 30 words within the existing description cap. Code, service markup and unexecuted shortcodes are skipped. The Yoast API is optional; unresolved template tokens are skipped with a warning. The editor and diagnostics show the chosen description source.

Enhanced Markdown also preserves simple table cell formatting, media source URLs, multiple images and captions. Complex table spans remain as restricted safe HTML with a warning. Published reusable `core/block` references are tracked with bounded traversal, cycle detection and current visibility/filter checks. Changed or hidden dependencies select a fresh Markdown cache entry without requiring a parent edit. Analysis does not execute shortcodes or arbitrary dynamic blocks; unsupported content is reported for review. DOM-based HTML conversion requires PHP's DOM extension; environments without it retain the limited fallback.

Manual Markdown remains authoritative. Saving a changed override or checking **I reviewed this override against the current source** records a source fingerprint. An older override without a fingerprint is shown as unconfirmed; changes to the source or reusable dependencies mark it as needing review. Nothing overwrites a manual version automatically. The fingerprint is internal post meta and is not a new public REST field. Rendering, comparison and analysis use an anonymous context and restore the caller and password cookie, including exception paths.

**Checks** requires an administrator capability and a valid nonce. Availability checks use saved settings and at most six anonymous same-origin GET/HEAD requests constructed by the plugin: five seconds and 256 KiB per request, with TLS verification and no redirects, cookies or supplied credentials. A blocked local environment is reported as Unable to check, not as an available endpoint. Coverage distinguishes exportable content from content absent from the short map and reports description sources, conversion warnings, override review states and progress. It scans only published, password-free candidates of selected types; it is not an inventory of private or draft content. Technical details are available separately.

Coverage counts links in the last valid published map. Before the first publication that count is zero. A changed map restarts the count. The scan inspects source blocks without rendering dynamic blocks. Use the individual preview to inspect rendered Markdown. When a manual Gutenberg override references reusable blocks, the exported body follows their current visibility and contents. The editor's review status still follows the original source.

### Publication and cache behavior

Settings remain in `llmf_options`. The plugin stores the root document, revision, settings hash, post IDs and reusable dependencies together in the non-autoloaded `llmf_root_publication` option. On upgrade the first request can rebuild the map. The next settings save drops the obsolete embedded cache fields. No database migration command is required.

In both modes, the plugin rechecks public access before serving a cached map. If Markdown is unavailable for an otherwise eligible item, the index uses its public HTML permalink when possible. A withdrawn or inconsistent document cannot be served. If a valid replacement cannot be published, clients receive HTTP 503 with `Retry-After`. An ETag can validate a cached response. A date alone cannot establish that the map is unchanged within the same second.

Manual regeneration controls routine changes to the root file. Detailed indexes and Markdown update independently. Automatic jobs recheck the selected mode and can retry a failed rebuild after 30, 60 and 120 seconds, subject to WP-Cron execution.

### Existing controls

- Open `https://example.com/llms.txt`
- Open a Markdown export, for example:
  - `https://example.com/llm/post/hello-world.md`
  - `https://example.com/llm/page/about.md`
- Enable `llms_show_excerpt` to include short descriptions in `llms.txt`:
  - Settings -> LLM Friendly -> llms.txt -> "Show excerpts in llms.txt"
- Control whether `/llms.txt` sends a noindex header:
  - Settings -> LLM Friendly -> llms.txt -> "Send X-Robots-Tag: noindex for /llms.txt"
- Enable `md_send_noindex` to keep Markdown exports out of search indices:
  - Settings -> LLM Friendly -> Markdown -> "Send noindex header for Markdown exports"
- Optionally enable Markdown content negotiation:
  - Settings -> LLM Friendly -> Markdown -> "Serve Markdown when a client explicitly requests it"
  - Confirm that every page cache, reverse proxy, and CDN in front of WordPress respects `Vary: Accept` before enabling it.
- Add curated resources to the `llms.txt` Essential section:
  - Settings -> LLM Friendly -> llms.txt -> "Essential links"
  - Use one line per item: `Title | URL | Notes`; URLs may be absolute or site-relative. The Essential section also includes configured front page, posts page, and privacy policy links when available.
- Use the "Markdown override (LLM Friendly)" editor metabox to replace the generated Markdown with your own content or block markup; in Gutenberg it appears with the editor's additional panels/metaboxes.
- Use the "llms.txt description (overrides excerpt)" field in the same metabox to provide a one-line AI-facing summary for both `llms.txt` and Markdown metadata.
- Use **Content → Exclusions** in Settings -> LLM Friendly to search by title and exclude specific entries from both `llms.txt` and Markdown exports.
- Keep at least one post type selected when saving or comparing settings. Use the export switches to disable output. An excluded post that temporarily becomes unavailable stays checked without its title until you remove it.
- Use "Author override" in Settings -> LLM Friendly -> Site metadata when Markdown metadata should attribute posts to a company or publication rather than individual WordPress authors.
- Use a site-relative or same-site absolute sitemap URL. External sitemap URLs are rejected by default unless a site owner opts in with the `llmf_allow_external_sitemap_url` filter.
- To change the base path for exports (default `llm`), update "Base path" and re-save Permalinks if your server uses custom rewrites.

Note: if you are running Nginx in front of Apache (or have aggressive static rules), make sure `.md`, `/llms.txt` and structured catalog `.txt` requests are routed to WordPress (not treated as static files).

If Markdown endpoints return 404 after changing the base path, flush permalinks and confirm that your web server does not short-circuit `.md` requests. On Nginx, ensure the PHP location block handles `.md` and `/llms.txt` before static file rules.

## Discovery, indexing, and usage policy

- `llms.txt`, Markdown endpoints, `alternate`, and `describedby` help agents discover and retrieve public content.
- `X-Robots-Tag: noindex` controls whether a generated representation should appear as a separate search result; it does not block fetching.
- `robots.txt` controls automated crawler access. LLM Friendly reports policy choices but never edits it.
- Training and licensing permissions are a separate legal and technical layer. Publishing Markdown or `llms.txt` does not grant usage rights.
- Google states that `llms.txt` and Markdown are not specially used for AI Overviews or AI Mode; normal Search crawling, indexing, and snippet eligibility still apply.

The JSON block at the top of each Markdown export is a stable, plugin-defined metadata contract. It is not YAML frontmatter or JSON-LD. Use `llmf_markdown_metadata` to extend its fields without changing the representation format.

## Security notes

- Post types must be public and publicly queryable by default. Attachments are never exportable, and custom post types with `publicly_queryable => false` must be explicitly opted in with `llmf_exportable_post_type`.
- Password-protected content should not be exported.
- Editor override and description metadata are available only in REST `context=edit` to users who can edit the post.
- Shared Markdown is rendered as an anonymous visitor without a post password cookie, even when requested by a logged-in editor.
- Closing access or deleting a published post immediately invalidates llms.txt, including manual regeneration mode.
- URLs containing username/password information are rejected before public output.
- Markdown uses ETags for conditional validation. IMS-only Markdown requests omit Last-Modified to prevent Apache/FastCGI from hiding metadata changes behind a 304 response.
- Custom Markdown in `llms.txt` is capped at 20,000 characters, per-post Markdown overrides are capped at 200,000 characters, and per-post llms.txt descriptions are capped at 500 characters by default.
- Length-related filters are bounded defensively: Markdown overrides cannot exceed 500,000 characters, llms.txt descriptions cannot exceed 2,000 characters, and exclusion lists cannot exceed 5,000 items per post type.
- Heading markers are removed from the custom `llms.txt` notes block so user-provided notes cannot break the required `llms.txt` section order.
- Users without `unfiltered_html` have custom Markdown sanitized with WordPress KSES.
- Exclusion lists are validated server-side and capped at 500 items per post type by default.

## Developer filters

- `llmf_can_export_post( $allowed, $post, $context, $settings = null )` can deny a post for `markdown`, `llms`, or `llms_search`. Keep a previous denial. Export checks receive effective settings. Explicit exclusion-list validation and reusable-block checks omit the fourth argument. A provider deriving exclusions from other posts should apply them to export checks only.
- `llmf_post_canonical_url( $url, $post, $settings )` supplies the absolute HTTP(S) source URL used for generated index references, Markdown metadata and its HTTP canonical link. Invalid URLs fall back to the permalink. Relative links still resolve against the page that contains them. This hook cannot change routing or redirect a visitor.
- `llmf_export_denial_reasons( $reasons, $post, $context, $settings )` appends localized plain-text reasons to authenticated per-post diagnostics or preview warnings after an export has already been denied. The default `not_exportable` warning stays in place. Public responses do not include the reasons.
- `llmf_markdown_block( $markdown, $block, $post, $settings )` can supply Markdown for a parsed Gutenberg block before the built-in converter runs. Preserve an earlier string. Return `null` to keep conversion, an empty string to skip the block, or trusted Markdown with escaped user-provided text. Callbacks run in the public rendering context for both profiles. Manual overrides take precedence. Include any external block data in `llmf_cache_context` so cached Markdown stays current.
- `llmf_post_language( $tag, $post, $settings )` supplies an item language for both JSON metadata and generated index labels. Return a language tag such as `fr` or `pt-BR`. Underscores become hyphens and malformed values fall back to the site language.
- `llmf_markdown_link_url( $url, $post, $settings )` receives an absolute HTTP(S) hyperlink resolved against the source page. Return a safe absolute HTTP(S) URL. Invalid values keep the original destination. Media sources, fragment-only links, manual overrides and metadata URLs bypass this hook.
- `llmf_cache_context( $context, $surface, $post, $settings )` adds provider dependencies to cache keys. Append a namespaced value to the array. Use a stable JSON-serializable revision that changes with any external data affecting eligibility or output. The surface is `llms`, `catalog` or `markdown`, with a post only for Markdown. Changing a catalog revision also makes the existing topic scan stale. Resume the scan to rebuild topics. Active integration switches already participate in all three keys.
- `llmf_exportable_post_type` can explicitly opt in a public edge-case post type that is safe to expose even though WordPress marks it as not publicly queryable.
- `llmf_markdown_override_max_length` changes the per-post Markdown override length cap.
- `llmf_llms_description_max_length` changes the per-post llms.txt description length cap.
- `llmf_markdown_metadata( $meta, $post, $settings )` filters the JSON metadata array emitted at the top of each Markdown export.
- `llmf_markdown_cache_ttl` changes the transient TTL for cached Markdown export bodies.
- `llmf_markdown_template_html( $html, $post, $settings )` supplies public HTML for a template that replaces nonempty stored content. Return an empty string to keep block conversion. The callback runs anonymously before cache lookup. Sanitized HTML is part of the cache key. Manual Markdown takes priority.
- `llmf_markdown_fallback_html( $html, $post, $settings )` lets a provider supply public HTML when the post content and Markdown override are both empty. The callback runs anonymously with the source post in block context. The sanitized fragment participates in the cache key. Supply HTML that can be converted directly without running shortcodes or block templates.
- `llmf_llms_essential_links( $items, $settings )` filters curated link items emitted in the `llms.txt` Essential section.
- `llmf_debug_headers_enabled` enables diagnostic `X-LLMF-*` headers for `llms.txt` responses when returning `true`.
- `llmf_max_excluded_posts_per_type` changes the per-post-type exclusion cap.
- `llmf_allow_external_sitemap_url` allows an external sitemap URL when returning `true`.

### Registering settings

Use `llmf_settings_sections( $sections )` on all requests, including cron and public requests. The callback should be cheap and deterministic. It must not read LLM Friendly options recursively. IDs begin with a lowercase ASCII letter and contain up to 64 lowercase letters, digits, hyphens or underscores. Sections sort by integer `order` (default 100), then ID. Provide translated plain text. Only checkboxes are supported. If a control disappears while a page is open, saving that control reports a provider error. Stored settings of inactive providers are retained.

```php
add_filter( 'llmf_settings_sections', static function ( $sections ) {
    $sections['example_library'] = array(
        'title' => __( 'Library', 'example-library' ),
        'order' => 20,
        'fields' => array(
            'edition' => array(
                'type' => 'checkbox',
                'label' => __( 'Include edition in metadata', 'example-library' ),
                'default' => true,
            ),
        ),
    );
    return $sections;
} );

add_filter( 'llmf_markdown_metadata', static function ( $meta, $post, $settings = null ) {
    if ( ! empty( $settings['extensions']['example_library']['edition'] ) ) {
        $meta['edition'] = sanitize_text_field( get_post_meta( $post->ID, 'public_edition', true ) );
    }
    return $meta;
}, 10, 3 );
```

Consume the supplied `$settings` snapshot in each callback so the comparison uses the correct trial modes and saved integration choices. Values are integers 0 or 1. The ordinary preview reads saved settings. When supporting earlier plugin versions, make trailing arguments optional and check for `method_exists( '\\LLMFriendly\\Options', 'settings_sections' )`. Providers own public visibility checks for any related objects or links they add.

## License

GPL-3.0-or-later

## Локальные результаты и графы

Отчёты, captures и результаты прогонов
хранятся локально в игнорируемых каталогах. Не добавляйте их в Git, включая
`git add -f`. Исходники, необходимые тестовые данные и эталоны остаются в Git.
После нового клонирования создайте граф штатной командой проекта перед его
использованием; наличие сохранённого графа в истории Git не требуется.

## Unavailable Markdown URL resolution

`llmf_resolve_unavailable_markdown( $resolution, $context )` lets independent integrations supply a replacement for an unavailable `.md` URL. LLM Friendly stores no redirect rules and assumes no custom post status. Without a provider, responses are unchanged. The hook also covers historical base paths returning a WordPress 404; the server must route these requests to WordPress.

The context contains `request_url` (origin-relative request URI), `post_type`, `path` and `source_post_id` (zero when unknown). Recognized endpoints provide the parsed type/path; historical endpoints may leave them empty. Providers return `null`, `array( 'status' => 410 )`, or `array( 'status' => 301, 'target_post_id' => 123 )`, with integer values. Valid available exports bypass this hook.

Resolution and validation run anonymously. A destination must be published, password-free and publicly exportable. Enabled, selected and eligible Markdown is preferred; otherwise its public HTML permalink is used. Destinations must keep the site's scheme, host and port and remain within its WordPress base path; dot-segment and backslash paths are rejected. Invalid responses, missing/private destinations and self redirects are ignored. No HTTP lookups are performed.

Only GET/HEAD are handled. Redirect and withdrawal responses send `Cache-Control: no-store, max-age=0`; HEAD omits the body. A 410 has a generic Markdown body without source titles or content. Existing content-negotiation, index generation and export eligibility remain unchanged.
