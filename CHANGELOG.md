# Changelog

All notable changes to this project are documented here. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- The llm-json-php client keeps its cooldown, failure-count, credit-hold and daily-counter state under its own key prefix, `meta_writer_llm`, instead of the library default `llmjson` that other plugins share. Before, another plugin's failures on the same provider key and model could put meta-writer's route on cooldown, and the other way round. Uninstall deletes the prefixed rows (plain transients on a single site, site transients on multisite) and leaves other plugins' `llmjson.*` rows alone. State already written under `llmjson` is not migrated; it expires on its own (#28).
- Uninstall deletes the admin screens' per-user transients (`meta_writer_dry_*`, `meta_writer_post_msg_*`, `meta_writer_review_msg_*`, `meta_writer_settings_errors_*`) and their timeout rows. Before, they stayed in the options table until they expired or were read (#23).
- `examples/fit-and-measure.php` loads the plugin's own `bootstrap.php`, so it runs from a fresh clone without `composer install`, as the README says (#10).
- `POST /meta-writer/v1/posts/<id>/generate` answers 422 instead of 500 for a skipped post (`meta_writer_skipped`, for example `too_little_content` or `pending_exists`). Every other error from `Api::outcomeToResult()` now carries an explicit status too, and the storage, model-call and credit exception codes map to 500, 502 and 503 instead of falling through to 400 (#12).
- `POST /meta-writer/v1/posts/<id>/generate` and `/revert` answer 404 (`meta_writer_post_missing`) instead of 403 `rest_forbidden` for a post that does not exist, when the caller has the capability. A post the caller cannot read gets the same 404, so the answer never reveals a post they cannot see. The README's REST status list now says that a missing suggestion is 409 on accept or reject (404 only on GET), and that a dry run or queued post from `meta_writer_generate()` is a `WP_Error` with a 2xx status.
- README: the Composer install now works while the Packagist listing is
  pending. It gives commands that add this repository and llm-json-php as
  `vcs` sources with `"no-api": true`, so no GitHub token is needed, adds
  the steps that put the plugin in the site's plugins folder rather than
  `vendor/` (allowing and requiring `composer/installers`, and
  `installer-paths` when `composer.json` is not in the WordPress root), and
  says that the site must load the project's `vendor/autoload.php` for the
  plugin to find llm-json-php.

## [0.1.0] - 2026-11-18

### Added

- Suggestions for the SEO title and meta description of posts, made from
  the post's own title, excerpt and cleaned body through
  `indianopinion/llm-json-php`, or a caller of your own via
  `meta_writer_caller`.
- Review before write: a review screen (Tools > SEO suggestions) with
  inline edits, length counters and flags; accept, reject and revert from
  the screen, the post edit box, REST and WP-CLI.
- Manual values are never overwritten: a field is meta-writer's own only
  while it is byte-equal to what meta-writer wrote, with provenance kept
  per field.
- Targets for Yoast SEO, Rank Math, SEOPress and All in One SEO
  (experimental), plus a fallback that prints a description tag and title
  when no SEO plugin is active, and `migrate-target` to move off it.
- Length rules in characters a reader sees, deterministic shortening at
  sentence or word boundaries, one validation retry, a wrong-script check
  for thirteen scripts, duplicate and unsupported-detail flags.
- Dry run by default for bulk runs, a daily cap counted atomically in the
  database, and a kill switch that a constant can pin on.
- Optional integration with gen-queue (queued jobs with an idempotency
  key), spend-meter contract 1 (one pre-spend check and one record or
  release per call) and prompt-library (an editable default template with
  the built-in prompt as its fallback).
- `wp meta-writer` commands: generate, list, show, accept, reject, revert,
  status, kill, migrate-target and purge.

[Unreleased]: https://github.com/IndianOpinion/meta-writer/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/IndianOpinion/meta-writer/releases/tag/v0.1.0
