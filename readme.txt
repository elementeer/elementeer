=== Elementeer ===
Contributors: elementeer
Tags: elementor, mcp, ai, rest-api, template-management
Requires at least: 6.0
Tested up to: 6.5
Stable tag: 2.7.0
Requires PHP: 8.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-native REST API for Elementor template management. Connect Claude, Cursor, and other MCP clients directly to your Elementor library.

== Description ==

Elementeer MCP Plugin exposes your Elementor template library through a secure, capability-scoped REST API at `/wp-json/elementeer/v1/`. It is the WordPress-side counterpart to the `@elementeer/mcp` Node.js MCP server.

**Key features:**

* Full CRUD for `elementor_library` templates — without the 401 / empty-response bug
* Dedicated `library-operations:import` REST path for local-site imports from curated or local sources
* Authentication via `X-Elementeer-Key` header (Bearer fallback)
* Capability-scoped API keys (`site-audit:read`, `library-operations:read`, `library-operations:write`, etc.)
* Governance controls — enable/disable capabilities site-wide, set key limits, require approval
* Activation mode detection: standalone-free, standalone-pro, vamerli-embedded, vamerli-agency
* Admin UI to generate and revoke keys

**Why not use the default WP REST API?**

The default `/wp-json/wp/v2/elementor_library` endpoint returns 401 or empty results for unauthenticated requests, even with application passwords — because Elementor's own REST modifications intercept the endpoint. Elementeer MCP uses direct `WP_Query` calls to bypass this, reading `_elementor_data` and `_elementor_template_type` post meta directly.

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/elementeer/`, or install the plugin through the WordPress Plugins screen.
2. Click "Activate Plugin".
3. Ensure Elementor is installed and active (the plugin will display an error notice if not).
4. Go to **Settings → Elementeer MCP** to generate your first API key.
5. Copy the key and add it to your MCP server config.

== MCP Server Setup ==

```bash
npm install -g @elementeer/mcp
elementeer-mcp init
# Edit ~/.elementeer/config.json with your site URL and API key
```

Add to Claude Desktop or your MCP client:
```json
{
  "mcpServers": {
    "elementeer": { "command": "elementeer-mcp" }
  }
}
```

== Frequently Asked Questions ==

= Why do I get "elementeer_insufficient_scope" instead of "elementeer_invalid_key"? =

This is intentional and important for debugging. If your key is valid but lacks a required capability (e.g., `library-operations:write`), the error code is `elementeer_insufficient_scope` — not `elementeer_invalid_key`. This allows MCP clients to give you accurate guidance: "add the required write capability to your key" rather than "check your API key".

= Is this compatible with Elementor Free? =

Yes. Elementor Pro is detected and reported but not required.

= How does library import work? =

Use the dedicated `/wp-json/elementeer/v1/library/import` endpoint with a `library-operations:import` key capability. The route creates or stages a local `elementor_library` template on the current site and stores source metadata for curated library workflows. It does not add cloud sync behavior.

= Can I use this with Vamerli Studio? =

Yes. When Vamerli Studio is active alongside this plugin, the activation mode switches to `vamerli-embedded` or `vamerli-agency`, unlocking additional governance features.

== Changelog ==

= 2.7.0 =
* Adds the addon tool descriptor contract: addons declare their tools, route prefix and tool errors at registration, and the registry validates them.
* Accepts only absolute tool routes under the addon's own prefix; a relative route is rejected with `addon_tool_route_out_of_scope` and the addon stays registered.
* Isolates addon registration failures so one failing addon no longer breaks the others; failures are listed in `/addons/detailed`.
* Adds the `addon-gateway:invoke` capability scope for the MCP addon gateway.

= 2.6.0 =
* Fixes the wizard routes, which failed on every call because the assessment was requested without its REST request (`wizard_health` returned the raw WordPress error page).
* Answers a REST callback that throws with a structured JSON error (`elementeer_exception`) instead of an HTML error page.
* Returns `post_modified` and `post_modified_gmt` in `get_page_data`.
* Returns one `content_hash` (SHA-256, canonical form v1, 64 characters instead of 32) with a `content_hash_spec` description.
* Reads WPML translation status through its filters: reports `unknown` when WPML returns nothing, corrects `coverage_percent`; `outdated` is not available.
* Runs every test file in `tests/` through a directory suite.

= 2.5.2 =
* Adds `PUT /pages/{id}/status` REST route for updating Elementor page publication status (`publish`, `draft`, `pending`, `private`) with capability checks, snapshot capture, and Elementor CSS cache clearing.

= 2.5.1 =
* Exports the canonical Forgejo base URL and release notes in the release workflow so the packaged plugin archive attaches to both canonical Forgejo and the public GitHub mirror.

= 2.5.0 =
* Adds native Elementor builder introspection and widget control schema validation endpoints.
* Adds page structure and theme shell ownership endpoints.
* Adds strict Theme Builder display-condition conflict checks with overlap detection.
* Adds additive REST endpoints aligned with Elementeer 2.5 native delivery.

= 2.4.1 =
* No functional change to the plugin. The release object is written by the ops-engine; the release workflows no longer create it.

= 2.3.1 =
* No functional change to the plugin. This release exists because the GitHub
  release workflow was invalid and never ran: `release-github.yml` called
  `test-plugin.yml` as a reusable workflow without that file declaring
  `workflow_call`, so GitHub rejected the calling file while parsing it.
  Every release run since 2026-05-24 ended after 0 seconds with no job ever
  starting. The tag for 2.3.0 reached GitHub; the release object never did.
* `actionlint` now runs over the workflow files themselves. A workflow that
  never starts reports nowhere, so the check has to live outside it.

= 2.3.0 =
* Granular mutation: `PATCH /pages/{id}/widgets/{widget_id}` and the template
  equivalent change a single field without replacing `_elementor_data`.
  A text edit costs 91 bytes instead of ~6 KB.
* `ElementorDocument`: one write-capable traversal path for the whole plugin.
  Ally consumes it too, so there is no second traversal to keep in sync.
* Conflict safety: a write without the `contentHash` of the state you read is
  rejected; a stale hash ends in `TARGET_CHANGED`. No silent merge.
* Dry run on every mutating route: resolved target IDs, before and after values,
  unmatched IDs and the expected new hash, without writing.
* Snapshots: every mutating write in the enforced profile takes one first.
  Change sessions roll back across all touched objects.
* `Ally::apply_single_fix()` is a real implementation instead of a placeholder.
* Distribution: the plugin ZIP is now built from an allowlist. Earlier builds
  could ship the PHPUnit tree, tests and build scripts into the package.

= 2.2.4 =
* See repository history.

= 2.0.1 =
* Complete parallel development of five advanced feature domains
* Media operations enhancement: AI alt‑text generation, stock image search
* Addon ecosystem expansion: addon‑specific analysis, widget usage tracking, overlap detection
* Performance analysis enhancement: Core Web Vitals, critical CSS generation, comprehensive reporting
* Accessibility enhancement: WCAG compliance scanning, auto‑fixes, Ally integration
* Snapshot & versioning implementation: template snapshots, version history, comparisons, auto‑versioning
* Authentication fixes: wildcard capability support, Elementor compatibility improvements
* Plugin naming standardization: renamed to "Elementeer" (no "MCP" in plugin name)
* ReleaseChain integration: comprehensive testing workflow for SkillWeave ReleaseChain

= 0.2.0 =
* Adds page data routes for reading and updating Elementor-built pages
* Adds theme builder, site context, media sideload, assessment, and change queue routes
* Expands governance and capability handling for the new domain model
* Improves admin key handling and copy UX
* Keeps backward-compatible capability aliases for existing keys

= 0.1.0 =
* Initial release
* Full CRUD for elementor_library templates
* Capability-scoped API key authentication
* Governance settings
* Admin UI

== Upgrade Notice ==

= 2.0.1 =
Recommended update. Adds five advanced feature domains, improves Elementor compatibility, and includes comprehensive testing workflow for ReleaseChain.

= 0.2.0 =
Recommended update. Adds the page and workflow routes required for the newer Elementeer Free and Advanced flows.

= 0.1.0 =
Initial release — no upgrade needed.
