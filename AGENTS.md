# AGENTS.md

Этот файл - рабочая шпаргалка для автоматизации в репозитории `llm-friendly`. Обновляй его в том же PR/коммите, если меняются структура проекта, команды, зависимости, минимальные версии, CI/CD, локализация, релизный процесс.

## Навигация

- `llm-friendly.php` - входная точка WordPress-плагина: header metadata, версии, требования PHP/WP, загрузка переводов, require классов, activation/deactivation hooks, bootstrap через `plugins_loaded`.
- `inc/Plugin.php` - оркестратор сервисов, rewrite flush, public endpoint dispatch, `alternate`/`describedby` discovery и opt-in `Accept: text/markdown` negotiation.
- `inc/Options.php` - defaults, sanitization, export eligibility, sitemap/base path logic, content-negotiation option, description fallbacks, exclusion validation.
- `inc/Exporter.php` - `.md` endpoint: canonical/describedby headers, metadata JSON fence, post override, Gutenberg/HTML to Markdown conversion, Markdown cache key.
- `inc/Llms.php` - `/llms.txt`: cache, scheduled regeneration, ETag/Last-Modified, Essential links, recent post sections.
- `inc/Lease.php` - per-site database leases for publication and coverage. The final write checks the owner token and catalog generation in the same SQL statement.
- `inc/Catalog.php` - bounded ID-cursor queries, pins, public taxonomy/parent validation, detailed `.txt` indexes and current publication generation.
- `inc/Content.php` - anonymous analysis, enhanced descriptions, reusable-source dependency fingerprints and canonical reference resolution.
- `inc/Diagnostics.php` - bounded same-origin HTTP checks, override source recording and resumable coverage/topic projection.
- `inc/Admin.php` - Settings UI, WordPress form and AJAX handlers, editor metabox and review feedback.
- `inc/Settings.php` - partial and complete form validation, conditional writes, revision checks, save receipts and status.
- `inc/Rewrites.php` - query vars and rewrite rules for `/llms.txt` and `/{base}/{post_type}/{path}.md`.
- `inc/UnavailableMarkdown.php` — независимый контракт провайдера недоступных Markdown URL, анонимная проверка назначений, без собственной базы правил.
- `inc/Response.php` и `inc/Markdown.php` - shared helpers for HTTP conditional responses and Markdown-safe strings/URLs.
- `assets/llmf-admin.js` и `assets/llmf-admin.css` - settings navigation, field states, request helpers and WordPress styling. No bundler.
- `assets/llmf-autosave.js` - sequential settings queue and in-memory undo. `assets/llmf-pickers.js` handles content selection. `assets/llmf-checks.js` handles previews, comparisons, HTTP checks, scans and rebuilds.
- `assets/llmf-editor.js` and `assets/llmf-editor.css` - post editor controls, counts and feedback. Post metadata is saved with the post.
- `tests/extensions.php` - neutral provider settings, language labels, preview snapshots, links and cache context.
- `tests/run.php` - lightweight regression runner with WordPress stubs; it is not PHPUnit.
- `tests/{catalog,editor,export,publication,settings}-quality.php` - isolated regression cases loaded by the runner. `tests/benchmark.php` reuses its stubs for optional local comparisons.
- `tests/admin-save.js` - Node regression for settings submission, pending edits and normalization without an npm install.
- `tests/wordpress-bootstrap.php` - shared CLI, explicit write opt-in, local URL and active-checkout guards for WordPress tests.
- `tests/markdown-conversion.php` - isolated shared converter regressions for both profiles, including list serialization, quote attribution, inline formatting and canonical-relative URLs.
- `tests/mechanics.php`, `tests/mechanics-stubs.php`, `tests/fixtures/` - opt-in behavior, scale/caching/security checks and exact 0.2.1 legacy outputs.
- `.gitattributes` keeps text fixtures under `tests/fixtures/` in LF format so exact output comparisons survive Windows checkouts with `core.autocrlf=true`.
- `tests/wordpress-mechanics.php` - self-cleaning integration runner for an active local WordPress; requires explicit write guard and root path.
- `tests/wordpress-unavailable-markdown.php` - local HTTP acceptance for neutral providers, GET/HEAD, historical paths, URL safety and interrupted root publication; temporarily installs its own exact-path MU provider and restores settings.
- `tests/wordpress-scale.php` - 10,000 real SQL fixtures, restricted to a loopback WordPress with an isolated `llmf_` table prefix.
- `languages/` - translation source and generated runtime files.
- `assets-svn/` - WordPress.org plugin directory assets/blueprint; ignore for code changes unless the task is release/listing related.

Safe to ignore during normal code navigation: `vendor/`, `.codex/`, `.agents/`, `.idea/`, logs, `node_modules/`, `data/`, `assets/public/`, `upload/`, `security/`. Generated localization files `languages/*.mo` and `languages/*.l10n.php` are usually ignored for code reading, but must be updated when strings/locales change.

## Команды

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

- `composer run lint` runs `php -l` on the entrypoint, every file in `inc/` and all PHP test files.
- `composer run test` runs `php tests/run.php`. Current expected result is `OK: 1112 assertions`.
- `php tests/benchmark.php` is an optional stub benchmark. For SQL measurements use the isolated `tests/wordpress-scale.php` runner as described in `TESTING.md`.
- If Composer is unavailable, run `php tests/run.php` directly and manually lint changed PHP files with `php -l <file>`.
- There is no migration command or custom DB table. User settings stay in `llmf_options`. The complete root publication, catalog generation, scan progress and topic projection use separate non-autoloaded options. Editor data stays in post meta.
- There is no Docker/image build command, no frontend build, and no deploy script in the repo.
- For release work, manually keep these in sync: plugin header `Version`, `LLMF_VERSION`, `README.md` current version, `readme.txt` `Stable tag`, translation catalogs, and `assets-svn/` if WordPress.org listing assets change.

Local Composer note: in the current Windows/Codex sandbox, Composer may fail before scripts run because PHP `sys_temp_dir` points to `D:/OSPanel/temp/PHP-8.4/default`. Use a writable PHP temp dir, request sandbox escalation for Composer scripts, or fall back to direct `php` commands.

## Стиль

- PHP targets 7.4+. Do not introduce syntax requiring PHP 8.x.
- Source files follow WordPress-style PHP more than PSR: tabs for indentation, spaces inside function/control parentheses, `array()` syntax, strict comparisons, early returns.
- Classes under `inc/` use namespace `LLMFriendly`; entrypoint functions use `llmf_` prefixes in the global namespace.
- Escape output close to echo (`esc_html__`, `esc_attr__`, `esc_url`) and pair every `$_POST`/AJAX path with nonce and capability checks.
- Keep public export boundaries hardened: attachments, drafts, private/password-protected posts, and non-public/non-queryable post types are excluded unless an explicit filter allows a safe edge case.
- JS is vanilla IIFE code using `const`, DOM APIs, localized config via `window.LLMF_ADMIN`, and no transpilation.
- CSS uses `.llmf-...` class prefixes and small WordPress-admin compatible rules.
- No `.editorconfig`, PHPCS, PHP-CS-Fixer, Prettier, ESLint, or pre-commit hooks are configured. Preserve surrounding style manually.
- No hard line-length rule is enforced. Real source contains long admin `echo` lines; keep new lines readable and avoid rewrapping unrelated code.
- Commit history is mostly short English imperative messages (`Improve...`, `Harden...`, `Update...`, `Fix...`) with occasional Conventional Commits (`docs:`, `fix:`, `chore:`). Prefer `type: summary` for automation-generated docs/fix/chore commits, unless matching an existing release message like `Version 0.2.0`.

## Окружение

- Minimum runtime from code/docs: WordPress 6.0+ and PHP 7.4+.
- `readme.txt` currently says `Tested up to: 7.2`; exact tested versions are recorded in `TESTING.md`.
- No `.env` is required for tests or local syntax checks.
- Safe local option defaults from `Options::defaults()`: Markdown exports on, `llms.txt` on, `enabled_content_negotiation=0`, `llms_index_mode=legacy`, `content_profile=legacy`, empty pins/topic overrides, `base_path=llm`, `post_types=['post']`, both noindex headers on, regeneration mode `auto`, recent limit `30`, sitemap `/sitemap.xml`.
- Versioned settings changes to `enabled_markdown`, `enabled_llms_txt`, `base_path`, `post_types` or `llms_index_mode` request a soft rewrite flush. Check anonymous URLs immediately and verify a pending flush on the next admin request.

## Зависимости

- Package manager: Composer only.
- `composer.json` requires only `php >=7.4` and defines scripts; there are no runtime or dev package dependencies.
- `composer.lock` is not tracked. Do not create or commit it just to run tests.
- `vendor/` is ignored and not needed for the current test suite.
- No npm/yarn/pnpm/bun, Python, Go, Rust, or Docker dependency manager is active in this repo.
- Use `composer validate --strict` after editing `composer.json`. `composer audit` is low-value until package dependencies/lock files are added.

## CI/CD

- `.github/workflows/quality.yml` runs the commands above on pushes and pull requests with read-only repository access. Use PHP 7.4 and 8.4 with DOM/mbstring plus Node 22. No secrets or environment variables are required.
- Run the same commands locally before commit. Database-writing WordPress tests remain separate and require `LLMF_WP_ROOT` and `LLMF_TEST_ALLOW_WRITES=1` on a disposable site.

## Локализация

- Text domain: `llm-friendly`; domain path: `/languages`; loaded in `llmf_load_textdomain()`.
- Wrap user-facing PHP strings in WordPress i18n functions (`__`, `esc_html__`, `esc_attr__`, etc.) with text domain `llm-friendly`.
- Add translator comments before placeholder-heavy strings.
- Current locales: `de_DE`, `es_ES`, `fr_FR`, `ru_RU`, `uk`, `uk_UA`, plus `languages/llm-friendly.pot`.
- Current POT header shows WP-CLI 2.12.0. There is no repo script for translations.
- Recommended POT refresh:

```bash
wp i18n make-pot . languages/llm-friendly.pot --domain=llm-friendly --exclude=vendor,assets-svn,.codex,.agents,tests,security,var,data,logs
wp i18n make-mo languages
wp i18n make-php languages
```

Regenerate `.mo` and `.l10n.php` from `.po` files with the same WP-CLI/i18n tooling; do not edit generated binary/runtime files manually.

## Подводные камни

- Changing `.md` endpoint behavior usually touches `Options`, `Rewrites`, `Plugin`, `Exporter`, docs, and tests. Include Nginx/static-file routing scenarios from `TESTING.md`.
- Content negotiation must remain opt-in, require an explicit acceptable `text/markdown` media range, and merge (not replace) `Vary: Accept`; verify page-cache/CDN separation of HTML and Markdown variants.
- Changing `/llms.txt` output usually touches `Llms`, `Options`, docs, translations, and tests. Preserve section order: site heading/meta, optional custom notes, `Main links`, `Essential`, then post-type sections.
- Metadata-only changes must not be hidden by `If-Modified-Since`; ETags/settings hashes are intentionally part of cache behavior.
- IMS-only Markdown and root responses omit `Last-Modified` and send an explicit CGI status on FastCGI because Apache can evaluate its fallback mtime after PHP. Ordinary and ETag requests retain the header.
- Editor metadata REST schemas use `context=edit`. Preserve authenticated editor access and keep values absent from public REST responses.
- Public Markdown rendering temporarily clears the current user and post password cookie, restoring both in `finally` before sending the response.
- Markdown cache keys include the active parent and child theme and site/network plugins because they can provide WordPress block renderers.
- Write the complete `llmf_root_publication` via `Options::update_cache()` with the current lease and generation. Never write generated content to user settings. A failed write or a held lock must not show success. A rejected publication cannot be used as a fallback.
- Use an `Options::snapshot()` per operation for membership lookups. Keep post eligibility and Markdown filters live. Preserve existing unavailable exclusions and reject a full form with no usable post type.
- Coverage uses static `Exporter::analyze()` and the published root. Keep topic IDs in `llmf_catalog_topics` and verify their digest against `llmf_catalog_job` before using them. Legacy init skips job reads.
- Privacy changes invalidate llms.txt synchronously in both regeneration modes. Routine public updates can still use deferred auto regeneration.
- Root generation must reject a changed catalog generation/settings snapshot before publishing. Both index modes track root IDs/dependencies and recheck current public access before serving a warmed cache.
- Public URL helpers reject username/password components, including explicitly allowed external sitemap URLs.
- Markdown override and llms description meta changes affect cache invalidation. Keep `_llmf_md_content_override` and `_llmf_llms_description` behavior covered.
- Admin AJAX for exclusions must reject missing/invalid nonce, insufficient capability, invalid post type, duplicates, excluded results, and too-short multibyte searches.
- External sitemap URLs are rejected by default unless `llmf_allow_external_sitemap_url` opts in.
- Users without `unfiltered_html` get custom Markdown sanitized by KSES; preserve Markdown line breaks and code fences when changing sanitization.
- Translation/runtime files are frequently updated in history. If UI strings change, do not leave `languages/` stale.
- New modes must remain opt-in and independent. Keep the captured 0.2.1 output fixtures unchanged; mode switchback preserves pins, topics and manual Markdown.
- Keep `llmf_mode=patch` separate from complete forms. Preserve the displayed revision, final completeness marker, disabled type exclusions and unknown provider values. Never use a patch as a complete submission. Store no undo history beyond the open document.
- Preview candidates use `Options::candidate()` without mutation or additional runtime hooks. Full form submission explicitly supplies unchecked controls; partial settings updates retain omitted keys.
- Catalog cursors advance by the last scanned ID, never the last accepted item. Bound queries to 100 candidates and recheck cached IDs against current visibility and the existing `llms` filter context.
- Root manual regeneration does not freeze detailed catalogs. Invalidate catalog generation on post/meta/term/configuration changes; publish a background projection only if its generation is still current.
- Root dependencies and Markdown cache fingerprints must include current reusable-block visibility/filter decisions. Private reusable sources cannot survive cache warming.
- Diagnostics receives item IDs, not arbitrary URLs. Keep same-origin construction, `wp_safe_remote_get`, TLS verification, no redirects/cookies, six probes, five-second timeouts and 256 KiB limits.

## Полезные ссылки

- [WordPress Plugin Handbook](https://developer.wordpress.org/plugins/)
- [WordPress PHP Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/)
- [WordPress Plugin Internationalization](https://developer.wordpress.org/plugins/internationalization/)
- [WP-CLI i18n make-pot](https://developer.wordpress.org/cli/commands/i18n/make-pot/)
- [llms.txt proposal](https://llmstxt.org/)

## Локальные результаты и графы

Отчёты, captures и результаты прогонов
хранятся локально в игнорируемых каталогах. Не добавляйте их в Git, включая
`git add -f`. Исходники, необходимые тестовые данные и эталоны остаются в Git.
После нового клонирования создайте граф штатной командой проекта перед его
использованием; наличие сохранённого графа в истории Git не требуется.
