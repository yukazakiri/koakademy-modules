# Contributing modules

Thank you for contributing a KoAkademy module. Each module lives in its own
repository and is added to this registry through a reviewed metadata change.
The registry is intentionally separate from module source code so the public
catalog can be signed at publish time and applications can consume packages
through Packagist.

## Module requirements

A module repository must provide:

- `module.json` with a unique `name`, `alias`, `composer_package`, `version`,
  `description`, `author`, `license`, `repository`, `homepage`, and at least
  one service-provider class in `providers`.
- `composer.json` with the same package identity, PSR-4 autoloading, Laravel
  provider discovery, runtime requirements, and a compatible open-source
  license.
- Database migrations, authorization rules, tests, and upgrade notes when the
  module changes persisted data.
- A public semver Git tag whose name is `v` followed by the manifest version.
  For example, manifest `1.2.3` must be released as tag `v1.2.3`.
- A passing module CI workflow (using `.github/workflows/reusable-module-ci.yml`
  from this repository) before the registry pull request is opened.
- Evidence from a compatible KoAkademy host showing navigation, authorization,
  tenant isolation, migrations, and disabled-module behavior. Use the
  [extension starter](https://github.com/yukazakiri/koakademy/pull/486) as a workbench.

Keep the module’s provider class and Composer package name stable after the
first public release. Changing either one can make an installed module look
like a different package or prevent an existing application from booting.

## Contributor workflow

1. **Match manifests and pass module/host CI.** Use a Composer vendor namespace
   you control (`koakademy/*` requires maintainer authorization). Ensure
   `composer.json`'s `name` matches `module.json`'s `composer_package` and pass
   `composer validate --strict` plus module and host integration CI via
   `yukazakiri/koakademy-modules/.github/workflows/reusable-module-ci.yml@master`.
2. **Tag `vX.Y.Z` and publish/sync to Packagist.** Create and push the `vX.Y.Z`
   tag matching `module.json`, [submit the public repository to Packagist](https://packagist.org/packages/submit),
   configure GitHub synchronization, and verify the package, version, and
   source commit SHA are visible on Packagist.
3. **Open a PR adding your repository to `modules.json`.** Add your public
   GitHub repository URL to the `modules.json` allowlist and include the
   Packagist link, release tag and commit SHA, CI results, compatibility,
   migrations, permissions, and rollback notes.

After the allowlist PR is reviewed and merged:

- `.github/workflows/rebuild.yml` runs on `module-released` dispatch, daily
  schedule, or manual `workflow_dispatch`.
- `scripts/rebuild-registry.php` automatically verifies the new release on
  Packagist (`https://packagist.org/packages/{package}.json` version and
  `source.reference` commit SHA) and opens an unsigned per-module pull request
  on `chore/registry-rebuild-<slug>`.
- Committed `registry.json` and `packages.json` remain unsigned in git.
- First-party (`yukazakiri/*`) rebuild PRs are eligible for automatic squash
  merge once `Registry CI`, automated Packagist verification, and module tag CI
  pass (using `REGISTRY_BOT_TOKEN`). Third-party modules always remain open for
  manual maintainer review.

## Maintainer review and publish-time signing

Maintainers do not sign `registry.json` in git during normal releases. When a
pull request merges to `master`:

1. `Registry CI` (`.github/workflows/ci.yml`) validates `composer.json`, lints
   PHP scripts, runs `composer test`, and runs `composer registry-validate`.
2. `.github/workflows/pages.yml` runs its `build` job inside the protected
   `registry-publish` GitHub Environment (restricted to `master`), validates the
   catalog, signs `dist/registry.json` (binding `dist/packages.json` via
   `packages_sha256`) using `REGISTRY_SIGNING_PRIVATE_KEY`, validates and
   verifies `dist/registry.json`, and uploads `dist/` to GitHub Pages without
   committing any signature back to git.

The private key must never be committed, pasted into an issue, or stored in a
module repository. Keep `registry-public-key.txt` unchanged unless performing a
planned key rotation across every application’s `MODULE_REGISTRY_PUBLIC_KEY`.

### Emergency local fallback (optional)

If you need to test or sign an artifact locally outside GitHub Pages (using a
throwaway test key or an air-gapped workstation key):

```sh
composer install
php scripts/update-module.php \
    --module=/path/to/module-repository \
    --archive=/tmp/module-v1.2.3.zip \
    --tag=v1.2.3 \
    --source-ref="$MODULE_COMMIT"
php scripts/validate-registry.php
# Emergency offline signing to a separate output artifact:
php scripts/sign-registry.php registry.json /secure/registry/registry-private.key /tmp/registry-signed.json packages.json
php scripts/verify-registry.php /tmp/registry-signed.json registry-public-key.txt packages.json
```

Do not commit a locally signed `registry.json` back to `master`; git stores
the unsigned source catalog.

## Pull request checklist

- [ ] The module repository has a public `vX.Y.Z` tag matching `module.json` and `composer.json`.
- [ ] Packagist exposes the same package name, version, and source commit SHA.
- [ ] The module CI checks (and host integration checks, if configured) pass.
- [ ] Only source metadata (`modules.json`, or unsigned `registry.json` / `packages.json` if rebuilt locally) is included.
- [ ] The pull request does not contain a private signing key or committed `signature`.
- [ ] Migrations, permissions, compatibility, and rollback impact are described.

## Updating an existing module

Use the same release flow for every new version: tag `vX.Y.Z`, ensure
Packagist syncs, let `rebuild.yml` propose and merge the catalog update, and
then update the KoAkademy application:

```sh
composer update koakademy/announcement --with-dependencies
php artisan test --compact
git add composer.json composer.lock
git commit -m "chore(modules): update announcement"
git push
```

If the package is not yet declared by the application, use `composer require`
instead:

```sh
composer require koakademy/announcement:^1.1
```

The application image build must install the updated lockfile. For a running
Docker Swarm deployment, deploy that new image, run `php artisan migrate
--force` when the module includes migrations, clear/rebuild application cache,
and roll all replicas. The Marketplace does not run Composer in the live
container.

### Important legacy-module note

If a module still exists as source under the KoAkademy application’s local
`Modules/` directory, publishing a standalone package does not automatically
replace that source. The application must first be migrated to the Composer
package and the local copy removed in a separately tested change. Until that
migration is complete, updates to the standalone repository affect only
applications that actually install the standalone package.
