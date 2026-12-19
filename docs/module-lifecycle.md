# Module release and deployment lifecycle

This guide describes what changes at each layer when a module is released or
updated.

## The five layers

| Layer | Purpose | How it changes |
| --- | --- | --- |
| Module repository | Source code, tests, migrations, and release tags | Maintainer passes `reusable-module-ci.yml` and pushes tag `vX.Y.Z` |
| Packagist | Public Composer package metadata and release source | Publisher submits repository and verifies tag + commit SHA sync |
| Registry source (git) | `modules.json` allowlist and unsigned `registry.json` / `packages.json` | `rebuild.yml` opens per-module PRs (`chore/registry-rebuild-<slug>`) |
| Registry publish artifact (`dist/`) | Signed `registry.json` (`packages_sha256` + Ed25519 signature) | `pages.yml` signs `dist/registry.json` inside `registry-publish` on `master` |
| KoAkademy application & Swarm | Declared package versions in `composer.json` / `composer.lock` and deployed image | Maintainer runs Composer, commits lockfile, builds image, migrates, rolls replicas |

The Marketplace sits beside these layers. It reads the signed catalog and the
modules installed in the current application. It can enable or disable an
installed module, but it is not a package manager and does not replace the
application image.

## Releasing a new module version

1. **Match manifests and pass CI:** Ensure `module.json` and `composer.json`
   agree on package identity and version, and pass module/host CI via
   `.github/workflows/reusable-module-ci.yml`.
2. **Tag and publish to Packagist:** Create and push `vX.Y.Z` matching
   `module.json`. Submit new repositories to [Packagist](https://packagist.org/packages/submit)
   with GitHub sync enabled so the package, version, and source commit SHA are
   available.
3. **Allowlist and automated rebuild:** New modules first open a PR adding
   their repository to `modules.json`. Once allowlisted, `registry-dispatch.yml`
   dispatches `module-released` (and daily `rebuild.yml` acts as a fallback).
   - `rebuild.yml` polls Packagist and tag CI on `repository_dispatch`, runs
     `scripts/rebuild-registry.php --module=<repo>` (which verifies Packagist
     version and `source.reference` commit SHA automatically), and opens an
     unsigned PR on `chore/registry-rebuild-<slug>`.
   - First-party (`yukazakiri/*`) rebuild PRs enable auto-merge (`--auto
     --squash`) once `REGISTRY_BOT_TOKEN` is configured, Packagist is verified,
     and tag CI passes.
   - Third-party rebuild PRs stay open for manual maintainer review before
     merging to `master`.
4. **Publish-time signing:** Merging to `master` triggers
   `.github/workflows/pages.yml` in the protected `registry-publish`
   environment. It signs `dist/registry.json` (with `packages_sha256`),
   validates and verifies `dist/registry.json`, and deploys `dist/` to GitHub
   Pages without committing any signature back to git.

Maintainer documentation for the core application lives in the `koakademy`
repository at `docs/src/content/docs/maintainers/module-registry.mdx`.

### Emergency local signing fallback

Under normal operations, signing happens exclusively in the protected
`registry-publish` environment. In an emergency or air-gapped recovery scenario,
a signed copy can be generated locally into a separate output file without
committing signatures to git:

```sh
php scripts/sign-registry.php registry.json /secure/registry/registry-private.key /tmp/registry-signed.json packages.json
php scripts/validate-registry.php /tmp/registry-signed.json packages.json
php scripts/verify-registry.php /tmp/registry-signed.json registry-public-key.txt packages.json
```

## Installing or updating it in KoAkademy

The KoAkademy application owns the version that actually runs. After the
package release is visible on Packagist and the catalog release is public,
update the application repository:

```sh
composer update koakademy/announcement --with-dependencies
php artisan test --compact
git add composer.json composer.lock
git commit -m "chore(modules): update announcement"
git push
```

If the application does not declare the package yet, use
`composer require koakademy/announcement:^1.1` to add it and generate the
lockfile.

The application image pipeline then performs the normal Composer install and
frontend build. Dokploy/Swarm must roll out that new image. After deployment:

```sh
php artisan migrate --force
php artisan modules:sync-permissions
php artisan modules:validate --all
php artisan optimize:clear
php artisan optimize
```

Run the migration/cache commands through the deployment’s release/one-off
container so all Swarm replicas start from the same database and optimized
configuration.

## What existing deployments do

An existing deployment remains on its old module version until all of these
occur:

1. The standalone module release is published to Packagist.
2. The signed registry catalog is published via Pages.
3. The KoAkademy application lockfile is updated.
4. A new application image is built and deployed.

Refreshing the Marketplace page can show the newer catalog version, but it
does not mutate `vendor/`, rebuild assets, run Composer, or restart Swarm.

## Enabling through the Marketplace

When a module is already installed in the image, the Marketplace can show it
and an administrator can enable it. If the module is not installed in the
image:

1. Add the Composer package to the application.
2. Build and deploy the image.
3. Run migrations and clear caches.
4. Open Marketplace and enable the installed module.

For existing installations that already have legacy source-tree modules
enabled, remove the bundled `Modules/` copy in the same tested dependency
migration that installs its packaged replacement.

## Rollback

Roll back the application image and Composer lockfile together. If the new
module ran an irreversible migration, follow that module’s documented rollback
procedure instead of assuming that `composer install` reverses database
changes. Registry entries are historical metadata; removing a catalog entry
does not remove code from an image or undo a database migration.
