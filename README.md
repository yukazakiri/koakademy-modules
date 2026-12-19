# KoAkademy Module Registry

This repository stores the source catalog (`modules.json`, unsigned
`registry.json`, and `packages.json`) and publishes the signed Marketplace
catalog (`dist/registry.json`) at build time via GitHub Pages. Public Composer
packages are distributed through [Packagist](https://packagist.org/). The
generated `packages.json` remains available as a legacy Composer index for
existing installations, and publish-time signing binds its exact bytes via
`packages_sha256`.

After a public release is available on Packagist, install it in a compatible host:

```sh
composer require koakademy/forms:^1.10
```

The registry is metadata and distribution infrastructure. It does not execute
Composer or install PHP code in an already-running KoAkademy container. A
module becomes available to an application when the application image is
built with the package in `composer.lock`; the Marketplace then reports the
catalog entry and controls whether that installed module is enabled.

## Add or update a module (3-step contributor flow)

1. **Match manifests and pass module/host CI.** Create a standalone module
   repository with `module.json`, `composer.json` (matching `composer_package`
   to `name`), a Laravel service provider, and tests wired to
   `.github/workflows/reusable-module-ci.yml`.
2. **Tag `vX.Y.Z` and publish/sync to Packagist.** Tag `vX.Y.Z` matching
   `module.json`, publish to Packagist, and confirm the package version and
   source commit SHA are visible there.
3. **Open a PR adding your repository to `modules.json`.** Include the Packagist
   link, release tag/commit, CI results, compatibility, migrations,
   permissions, and rollback notes.

Use the [KoAkademy extension starter and SDK](https://github.com/yukazakiri/koakademy/pull/486)
for a working package, tenant policies, permissions, frontend integration, and
contributor CI.

### Automated rebuilds & review policy

`.github/workflows/rebuild.yml` runs on `module-released` `repository_dispatch`,
daily schedule, and manual `workflow_dispatch`:

- On `repository_dispatch`, it polls Packagist and module tag CI with bounded
  backoff before running `scripts/rebuild-registry.php --module=<repo>`.
- `scripts/rebuild-registry.php` resolves the highest stable semver tag to an
  immutable commit, validates `module.json` / `composer.json` inside that
  commit's ZIP without executing module code, and automatically verifies that
  `https://packagist.org/packages/{package}.json` exposes the matching version
  and `source.reference` commit SHA.
- Changed catalogs open or update unsigned per-module pull requests on
  `chore/registry-rebuild-<slug>` (preserving branches that have human
  maintainer commits or signatures).
- **First-party (`yukazakiri/*`):** Auto-merge (`gh pr merge --auto --squash`)
  is enabled when `REGISTRY_BOT_TOKEN` is configured and both Packagist
  verification and tag CI pass.
- **Third-party:** Never auto-merged; left open for manual maintainer review.

### Publish-time signing

`registry.json` in git stays unsigned (no `signature` or `packages_sha256`).
When changes merge to `master`, `.github/workflows/pages.yml` executes its
`build` job inside the protected `registry-publish` GitHub Environment:

1. Validates unsigned `registry.json` and `packages.json`.
2. Copies `packages.json` and `registry-public-key.txt` to `dist/`.
3. Signs `dist/registry.json` (binding `dist/packages.json` via
   `packages_sha256`) using `REGISTRY_SIGNING_PRIVATE_KEY` in a `0600` temp file.
4. Runs `validate-registry.php` and `verify-registry.php` on `dist/registry.json`
   and uploads `dist/` to GitHub Pages without committing signatures to git.

`scripts/sign-registry.php` remains available solely as an emergency local
fallback for generating a signed artifact outside git:

```sh
php scripts/sign-registry.php registry.json /secure/registry/registry-private.key /tmp/registry-signed.json packages.json
php scripts/verify-registry.php /tmp/registry-signed.json registry-public-key.txt packages.json
```

### Manual rebuild (optional)

```sh
composer install
php scripts/rebuild-registry.php
php scripts/validate-registry.php
```

Use `--module=<repo-or-slug>` to target a single allowlisted module or
`--skip-packagist` for offline diagnostics.

## Verify locally

```sh
composer install
composer validate --strict
composer lint
composer test
composer registry-validate
```

The regression suite uses temporary fixture archives, mocked GitHub/Packagist
responses, and throwaway signing keys. It needs no network, application
server, or secrets after dependencies are installed. PHP 8.5 with Sodium and
ZIP is required.

## Delivery lifecycle

The complete release and container update sequence is documented in
[`docs/module-lifecycle.md`](docs/module-lifecycle.md) (and core host maintainer
docs live in `koakademy` at
`docs/src/content/docs/maintainers/module-registry.mdx`). In short:

1. Pass module CI and tag `vX.Y.Z`, ensuring Packagist syncs.
2. `rebuild.yml` opens a per-module unsigned PR (auto-merging eligible
   first-party updates; requiring manual review for third-party modules).
3. Merging to `master` signs `dist/registry.json` in `pages.yml`
   (`registry-publish`) and publishes to GitHub Pages.
4. Update the KoAkademy application Composer requirement and lockfile.
5. Build and deploy a new application image, run migrations, and roll replicas.

## Signing & local container

The registry uses Ed25519. The private key is never committed. A container
deployment runs `scripts/ensure-signing-key.php` on first start, stores the
keypair in the persistent `REGISTRY_KEY_DIR`, signs the catalog, and exposes
the matching public key as `registry-public-key.txt`. Restarts reuse the same
key; a mismatched existing key fails rather than rotating silently.

```sh
docker compose -f docker-compose.yml up --build
```

The container serves the catalog and legacy Composer index on port `8080` and
persists keys in the `registry-data` volume.

## Maintainer references

- [Contributing and release procedure](CONTRIBUTING.md)
- [Module lifecycle and deployment guide](docs/module-lifecycle.md)
- [CI and Pages publishing](OSS_CI.md)
- [Security and signing-key reporting](SECURITY.md)
- [Open-source maintenance checklist](OSS_DOCS.md)
