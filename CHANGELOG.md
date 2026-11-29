# Changelog

Release notes for Elementeer. The ops-engine reads the section of the tag being released (for example `v2.4.1` reads `## 2.4.1`) and posts it as the release body. Older history is in the changelog section of `readme.txt`.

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

