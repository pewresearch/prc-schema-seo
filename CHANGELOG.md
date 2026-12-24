# PRC Schema SEO Changelog

## 1.11.5

### Patch Changes

- 1897d43: The Analyze Reading Level ability now returns scores only for posts the caller can edit, or can read without a password. Drafts, private posts, revisions, and password-protected posts of other authors return "Post not found."

## 1.11.4

### Patch Changes

- c4ed0fa: Admin lists, data forms, and settings screens now run on DataViews 22.1, the version that ships with Gutenberg 24.5. Row and bulk actions in admin lists show text labels such as "Edit" and "Move to trash" instead of icons.
- 28124ae: The SEO, workflow (Watchers, Workflow, Working on), and Copy edit fields on the shared DataViews post lists are now declared once in PHP through the shell's Entity Fields bridge. Renders and value getters come from each plugin's field module. Schema SEO no longer loads a list provider script, and the duplicated SEO and workflow-stage options in the list boot data are gone.
- Updated dependencies [c4ed0fa]
    - @prc/components@1.3.5

## 1.7.0

### Minor Changes

- 936ee90: Image blocks have a new Sharing toggle. When it is on, visitors see a share button in the image's lower-right corner on hover. The button opens Facebook, X, Threads, Bluesky, and Download options. Shared links point to the page, and the social card shows that image.

### Patch Changes

- 867486e: The post publish pipeline now comes from `plugins/prc-shared/primitives/` instead of the `prc-post-publish-pipeline` plugin. These plugins no longer list that plugin in `Requires Plugins`. Publish, update, unpublish, and trash hooks fire the same way as before. The mu-plugin loader boots the pipeline once, so PRC Shared now runs it on the platform.
- 1d96db5: These plugins now require the renamed PRC Shared plugin, `prc-shared`, instead of `prc-scripts`.
- f8730c1: PRC Shared now loads the shared PRC primitives library for every PRC plugin when the plugins run outside PRC Platform. Plugins no longer bundle their own copy, so standalone installs need PRC Shared active.

All notable changes to the PRC Schema SEO plugin will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2025-11-20

### Added

Initial release of `prc-schema-seo` plugin.

### Features

- JSON-LD schema generation via Spatie library (Organization, Person, Article/NewsArticle variants, WebPage, CollectionPage)
- Automatic meta tag output (title, description, canonical, robots, Open Graph, Twitter card)
- Pattern token engine (static: `%post_title%`, `%site_name%`, `%categories%`; dynamic: `%primary_term:taxonomy%`, `%terms:taxonomy%`)
- Primary term management with filter overrides & fallbacks
- Editor preview panels (search, social, chat, internal)
- Site Editor sidebar for template defaults & noindex configuration
- Object caching (per post/term keys, 1h TTL, automatic invalidation)
- WP-CLI benchmarking commands: `wp prc-schema-seo benchmark` & `wp prc-schema-seo run`
- Batched taxonomy term prefetch optimization
- Stress test handling (large taxonomy cardinality)
- Internationalization (text domain, POT generation guidance)
- Filter/action API (e.g. `prc_schema_seo_meta_tags`, `prc_schema_seo_schema_data`)
- Secure bootstrap guards & sanitization/escaping patterns

### Performance

- Typical post: cold schema ~130ms / ≈2.4MB peak; warm <0.1ms
- Meta tags: cold 8–12ms; warm <1ms
- Heavy stress post (50 categories + 40 tags): cold schema ~119ms; warm ~0.01ms
- Stress meta: cold ~1ms; warm ~0.8ms; cold memory ~1.62MB
- Cache ratio often >10,000× on warm schema retrieval

### CLI

- Benchmark JSON output: cold_ms, warm_ms[], warm_avg_ms, cache_ratio, sizes, memory metrics
- Flags: `--post`, `--term`, `--taxonomy`, `--iterations`

### Documentation

- README covers tokens, filters, benchmarking, stress metrics

### Notes

- Future optimizations: `hrtime()` precision, static invariant schema node caching, optional light builder mode
