# Changelog

Release notes for Elementeer. The ops-engine reads the section of the tag being released (for example `v2.4.1` reads `## 2.4.1`) and posts it as the release body. Older history is in the changelog section of `readme.txt`.

## 2.7.0 — 2026-12-18

- Add the addon tool descriptor contract (`addon-tool-descriptor-v1`): an addon declares its tools (`tools`), its `route_prefix` and its `tool_errors` when it registers, and the registry validates them. The route prefix resolves from the explicit `route_prefix`, then the `controllers.rest` segment, then the slug.
- Accept only absolute tool routes under the addon's own prefix (`/wp-json/elementeer/v1/<prefix>/<subpath>`). A namespace-relative route is rejected with `addon_tool_route_out_of_scope` and reported in `tool_errors`; the addon stays registered and the site keeps running. Addons that declared relative routes must declare absolute ones (ThemeCanal Updater 0.11.1 does).
- Isolate addon registration failures: one failing addon no longer breaks the others, and its failure is reported in `/addons/detailed`.
- Register the additive `addon-gateway:invoke` capability scope that the MCP addon gateway requires.

## 2.6.0 — 2026-12-13

- Fix the wizard routes: `Wizards::get_cached_assessment()` called `Assessment::get_assessment()` without its required `WP_REST_Request`, a fatal error on every wizard route (`wizard_health` returned the raw WordPress error page). The request is now passed through, the cached value is plain data and a `WP_Error` is propagated.
- Answer a REST callback that throws with a structured JSON error (`elementeer_exception`, HTTP 500, route, exception class, message) instead of the HTML error page. File and line are included only under `WP_DEBUG`.
- Return `post_modified` and `post_modified_gmt` in `get_page_data`.
- Return one `content_hash` per page: SHA-256 over a key-order-independent canonical form bound to the page id, described by the new `content_hash_spec` (`algorithm: sha256`, `length: 64`, `canonical_form: v1`). The value is 64 characters instead of the previous 32, so callers that stored or compared the old hash must refresh it.
- Read WPML translation status through its filters instead of `function_exists()`, so translated posts are no longer all reported as missing. A post for which WPML returns nothing is now `unknown` rather than `missing`; the summary gains an additive `total_unknown` and `coverage_percent` is translated over translated plus missing. The status `outdated` is not produced, because WPML does not deliver it through these filters.
- Run every `*Test.php` in `tests/` through a directory suite in `phpunit.xml.dist`.

## 2.5.2 — 2026-11-29

- Add `PUT /pages/{id}/status` REST route to update Elementor page post status (`publish`, `draft`, `pending`, `private`) with `content-structure:write` authorization, snapshot capture, and Elementor CSS cache clearing.

## 2.5.1 — 2026-11-29

- Export the canonical Forgejo base URL and release notes file in the release workflow so the packaged plugin archive attaches to both canonical Forgejo and the public GitHub mirror.

## 2.5.0 — 2026-11-29

- Native Elementor builder introspection and widget control schema validation endpoints.
- Page structure and theme shell ownership endpoints for deterministic layout and canvas control.
- Strict Theme Builder display-condition conflict checks (`409` overlap detection) to prevent ambiguous template routing.
- Additive REST endpoints aligned with Elementeer 2.5 native delivery.

## 2.4.1 — 2026-11-18

- No functional change to the plugin.
- The release object, its title and its body are written by the ops-engine on the canonical Forgejo and on the GitHub mirror; no workflow of the repository creates or edits it any more.
- The plugin declares its release destinations in `.ops.yaml`.

