# Registry CI and publishing

## Local checks and contributor CI

Run PHP 8.5 with Sodium and ZIP:

```sh
composer install
composer validate --strict
composer lint
composer test
composer registry-validate
```

The primary workflow (`.github/workflows/ci.yml`) runs on pushes, pull
requests, and manual dispatch. It installs the committed Composer lockfile,
caches Composer downloads, lints all PHP scripts and tests, runs the offline
regression suite, and validates both unsigned source indexes (`registry.json`
and `packages.json`).

Git (`master` and PRs) keeps `registry.json` unsigned (no `signature` or
`packages_sha256`). Contributor CI contains no private signing secrets,
application servers, or live module APIs; the test suite uses temporary
archives, mocked GitHub/Packagist responses, and throwaway keys.

## Reusable module CI

`.github/workflows/reusable-module-ci.yml` provides a single shared CI
definition (`contract` and optional `host` jobs) consumed by eligible
`koakademy-module-*` repositories. Module repositories call it with a thin
`ci.yml` workflow and emit `module-released` dispatches via a thin
`registry-dispatch.yml` workflow on `v*` tags.

## Release discovery

The rebuild workflow (`.github/workflows/rebuild.yml`) runs daily, manually
(`workflow_dispatch`), or on a `module-released` `repository_dispatch`. It uses
a two-job `prepare` -> `rebuild` matrix (`max-parallel: 1`), processing one
module per isolated workspace on branch `chore/registry-rebuild-<slug>`.

- On `repository_dispatch`, `rebuild.yml` performs bounded backoff polling
  (up to ~6 minutes in 30s intervals) for Packagist synchronization and tag CI
  completion before rebuilding.
- `scripts/rebuild-registry.php` validates `module.json` and `composer.json`
  from the immutable commit archive and automatically verifies that
  `https://packagist.org/packages/{composer_package}.json` exposes the matching
  version and `source.reference` commit SHA.
- Existing bot-owned unsigned PRs on `chore/registry-rebuild-<slug>` may be
  updated on newer tags or re-evaluated for auto-merge; branches with human
  maintainer commits or signatures are preserved untouched.
- **Auto-merge policy:** First-party (`https://github.com/yukazakiri/*`) rebuild
  PRs enable `gh pr merge --auto --squash` only when `REGISTRY_BOT_TOKEN` is
  configured, `packagist_verified == true`, and `tag_ci_passed == true`.
  Third-party modules never auto-merge and always await manual maintainer
  review.

## Publish-time signing and GitHub Pages

`.github/workflows/pages.yml` separates the unsigned source catalog in git from
the signed published artifact:

1. Its `build` job runs in the protected `registry-publish` GitHub Environment
   (restricted to `master`).
2. It validates `registry.json` and `packages.json`, copies `packages.json` and
   `registry-public-key.txt` to `dist/`, and writes
   `${{ secrets.REGISTRY_SIGNING_PRIVATE_KEY }}` to a `0600` temp file outside
   the repository (cleaned up in an `if: always()` step).
3. It runs `scripts/sign-registry.php` to produce `dist/registry.json` (binding
   `dist/packages.json` via `packages_sha256`), validates and verifies
   `dist/registry.json`, and uploads `dist/` via `actions/upload-pages-artifact`
   without committing signatures back to git.

The local Docker container still signs its own snapshot on startup via
`scripts/ensure-signing-key.php` and persists keys in `registry-data`. Do not
replace the production `registry-public-key.txt` with a local development key.

## Remaining operational requirements

- Configure the protected `registry-publish` GitHub Environment on `master`
  with secret `REGISTRY_SIGNING_PRIVATE_KEY`.
- Configure repository secret `REGISTRY_BOT_TOKEN` (GitHub App installation
  token or fine-grained PAT with `contents:write` + `pull_requests:write`),
  enable "Allow GitHub Actions to create and approve pull requests", and enable
  "Allow auto-merge" in repository settings.
- Protect `master` and require `Registry CI` before merging PRs.
- Roll back the host image and lockfile together; the registry never installs
  code in an already-running school application.
