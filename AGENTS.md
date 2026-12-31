# PRC Schema SEO (`@prc/schema-seo`)

Outputs meta tags, canonical URLs, JSON-LD, redirects and Parse.ly metadata for the site. Editors set the values in the block editor, and other PRC plugins change them with filters.

## Code map

- Bootstrap: `prc-schema-seo.php`, then `includes/class-plugin.php`
- PHP: `includes/` (JSON-LD in `includes/schema/`, admin screens in `includes/admin/`). JavaScript: `src/`.
- REST: `includes/class-rest-api.php` (the `prc_seo_data` field), and `prc-schema-seo/v1` routes in `includes/class-redirect-on-slug-change.php`, `includes/class-qr-attachment.php` and `includes/class-search-console.php`
- Abilities: `includes/class-reading-score.php`, `includes/ai-experiment/class-seo-ai-ability.php`. WP-CLI (`wp prc seo`): `includes/cli/`
- Depends on: `prc-shared`, Safe Redirect Manager (creates the slug redirects), wp-parsely filters, `prc-wp-admin-dataview` hooks, and a filter from `prc-schema-sitemap`
- Used by: `prc-taxonomies`, `prc-apple-news`, `prc-related-posts`, `prc-email-builder`, `prc-religious-projections`, `prc-religious-landscape-study`, `prc-chart-builder`, and others

## Rules: do not break

- `includes/class-cache-keys.php` owns the cache groups and keys. Add each new post-level key to `post_level_keys()`. If you do not, the entry stays stale after a save until it expires. Change the date in the group name when you change the shape of cached data.
- SEO values are one array in the `_prc_seo_data` meta key. `sanitize_seo_data()` in `includes/class-metadata.php` keeps only the fields it lists. A new field is lost on save until you add it there.
- `get_seo_data()` in `includes/class-metadata.php` returns and caches raw values. Call `resolve_for_display()` when you print them. Do not cache the resolved text under the same key.
- The canonical filter in `includes/class-meta-tags.php` runs at priority 100. Nelio A/B Testing resets canonicals at 50, so a lower priority loses the canonical URL.
- `includes/class-parsely-integration.php` prints its own Parse.ly tags on front page, term and archive views, and returns an empty array from `wp_parsely_metadata` there. If you remove one part, the page has two sets of tags or none.
- Post type archive meta tags and JSON-LD are cached per post type. A plugin that serves many routes from one archive must turn that off with `prc_schema_seo_cache_post_type_archive_meta_tags` and `prc_schema_seo_cache_post_type_archive_schema`. If it does not, one route shows the data of another.
- `includes/class-indexnow.php` submits URLs wherever `PRC_PLATFORM_INDEXNOW_KEY` is set, unless the filter `prc_schema_seo_indexnow_enabled` returns false. The class does not check the environment type. Set the key only where URLs must go to search engines.

## Test

- PHP: `npm run test:php -- prc-schema-seo` (needs a WordPress test install and database)
- Other PHP tests are standalone scripts. Run one at a time: `php tests/prc-schema-seo/phpunit/test-redirect-on-slug-change.php`
- JS unit (Jest): `npx wp-scripts test-unit-js tests/prc-schema-seo/unit`
- E2E (dev-env must run): `npx playwright test tests/prc-schema-seo/e2e`
- Build: `npx turbo build --filter=@prc/schema-seo`
- Add a changeset (`npx changeset`) when you change source files.

## Docs

- Developer docs: `docs/plugins/prc-schema-seo/`
- User guide: https://docs.pewresearch.org/plugins/prc-schema-seo/user-guide/ (`docs/plugins/prc-schema-seo/user-guide.md`)
