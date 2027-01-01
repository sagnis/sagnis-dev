# Sagnis development

Sagnis is an enhancement layer on top of WordPress Core, packaged as a complete WordPress-compatible release. It improves WordPress in ways not reachable through hooks and filters alone — while maintaining compatibility with the broader WordPress ecosystem.

This repository contains the Sagnis-owned **WordPress `7.2.0` source baseline** (WordPress compatibility version `7.2`) and packaging automation. See [SAGNIS.md](SAGNIS.md) for the dependency model, local build instructions, test ZIP packaging, CI, governance direction, and release gate, **[docs/sponsorship-readiness.md](docs/sponsorship-readiness.md)** for the public infrastructure sponsorship brief, **[docs/releasing.md](docs/releasing.md)** for the automated release workflow runbook (`release.yml` draft, environment approval, verification, and recovery), and **[docs/core-updates.md](docs/core-updates.md)** for signed native update architecture, threat model, verification, and rollback. The vector and raster brand asset library is in [branding/](branding/README.md).

**Current status:** early Alpha prerelease on the **`1.0.0` version train** (base `SAGNIS_VERSION` `1.0.0`; Alpha builds use full `<base>-build.<UTC>` tags/Build IDs, and the train publishes multiple Alpha builds, multiple Beta builds, and at most one Stable `v1.0.0`). First published Alpha `v1.0.0-build.20261223202905` updates via manual verified ZIPs (its signed manifest is now backfilled for rollback verification by newer clients); the current published Alpha is `v1.0.0-build.20261231084507` (Alpha 10) and includes signed native updates with manual ZIP fallback, WordPress.org core replacement blocked, the Multisite foundation for native and Playground/SQLite installs (including styled Multisite Playground demos, editable Add Site domain/path, Multisite object-cache/prefix hardening, and Alpha 10 security/performance/patch review hardening), initial Sagnis catalogs for `lt_LT`/`es_ES`/`ar`, and Sagnis auto-updates opt-in off by default. Packages produced by CI or `npm run package:test` are test builds for validation, not official releases. Native multilingual content publishing (#49 — per-language Multisite sites with per-site `WPLANG`, subdirectory/subdomain/custom-domain topologies on `SUBDOMAIN_INSTALL=false`, isolated site groups for switcher/`hreflang`/`x-default`, manual Create/Duplicate/Link/Unlink in the native editor, non-destructive deactivate + 301, read-only REST fields and WXR reconciliation, with zero new core patches) **ships starting in Alpha 11 test builds on this `1.0.0` train** — it is **not** included in the currently published Alpha 10 `1.0.0-build.20261231084507` or earlier builds (see [`docs/multilingual.md`](docs/multilingual.md), [`docs/multilingual-compatibility.md`](docs/multilingual-compatibility.md), and `docs/releases/1.0.0.md` for scope and limitations). Not production-ready.

## Security and licensing

- **Security reporting:** report suspected vulnerabilities privately via [GitHub Security Advisories](https://github.com/sagnis/sagnis-dev/security/advisories/new) — not public issues. See [SECURITY.md](SECURITY.md) for supported versions, response targets, and upstream coordination.
- **Licensing and attribution:** WordPress core is licensed under the GNU GPL version 2 or later (see `src/license.txt`), with copyright and upstream contributor attribution preserved. Sagnis-owned code is likewise licensed under the **GNU GPL version 2 or later (GPL-2.0-or-later)** (see the root [`LICENSE`](LICENSE) file). Bundled themes (and plugins or themes installed later from WordPress.org; the package ships zero plugins) retain their own licenses and upstream attribution. License notices for bundled third-party code remain in their respective directories.
- **Source offer and reproducible builds:** complete source, build scripts, pinned dependency locks, and Sagnis-specific patches are published in this public repository. See [SAGNIS.md](SAGNIS.md) (`npm ci` and `npm run build`) to build the corresponding production installation from source.

## Reporting bugs, requesting features, and contributing

Sagnis development happens on GitHub in this repository (no WordPress Trac ticket is required for Sagnis issues or pull requests):

- **Report a bug:** open a [bug report](https://github.com/sagnis/sagnis-dev/issues/new?template=bug_report.md) with Sagnis version/Build ID, WordPress compatibility version, environment, reproduction steps, and whether it also happens on unmodified WordPress.
- **Check plugin compatibility:** see the [plugin and drop-in compatibility list](docs/plugin-compatibility.md) for Sagnis issues and upstream Multisite restrictions.
- **Request a feature:** open a [feature request](https://github.com/sagnis/sagnis-dev/issues/new?template=feature_request.md) describing the problem/use case and why plugins or existing hooks cannot deliver it.
- **Upstream WordPress bugs:** non-security core defects that reproduce on unmodified WordPress can be tracked via our [Upstream WordPress issue candidate](https://github.com/sagnis/sagnis-dev/issues/new?template=upstream.md) template (`upstream` label) for coordinated Trac forwarding.
- **Security vulnerabilities:** report privately via [GitHub Security Advisories](https://github.com/sagnis/sagnis-dev/security/advisories/new), never in public issues or PRs. See [SECURITY.md](SECURITY.md).
- **Contribute code:** read [CONTRIBUTING.md](CONTRIBUTING.md) for engineering rules (hooks-first, minimal pristine-baseline core patches, `sagnis.` hook prefix, ecosystem compatibility), local build/test commands (`npm run test:sagnis`), and the pull request workflow.

The remainder of this file is the upstream WordPress development documentation retained for contributors.

---

# WordPress

Welcome to the WordPress development repository! Please check out the [contributor handbook](https://make.wordpress.org/core/handbook/) for information about how to open bug reports, contribute patches, test changes, write documentation, or get involved in any way you can.

* [Getting Started](#getting-started)
* [Credentials](#credentials)

## Getting Started

### Local development

WordPress is a PHP, MySQL, and JavaScript-based project, and uses Node for its JavaScript dependencies. A local development environment is available to quickly get up and running.

You will need a basic understanding of how to use the command line on your computer. This will allow you to set up the local development environment, to start it and stop it when necessary, and to run the tests.

You will need Node and npm installed on your computer. Node is a JavaScript runtime used for developer tooling, and npm is the package manager included with Node. If you have a package manager installed for your operating system, setup can be as straightforward as:

* macOS: `brew install node`
* Windows: `choco install nodejs`
* Ubuntu: `apt install nodejs npm`

If you are not using a package manager, see the [Node.js download page](https://nodejs.org/en/download/) for installers and binaries.

**Note:** WordPress currently only officially supports Node.js `24.x` and npm `11.x`.

You will also need a container environment such as [Docker Desktop](https://www.docker.com/products/docker-desktop) installed and running on your computer. The container environment is the virtualization software that powers the local development environment and can be installed just like any other regular application.

**Note:** WordPress currently only officially supports Docker but several container environments are available and should generally be compatible, such as [Colima](https://github.com/abiosoft/colima), [OrbStack](https://orbstack.dev/), [Podman Desktop](https://podman-desktop.io/), and [Rancher Desktop](https://rancherdesktop.io/).

#### Windows-specific instructions

For development on Windows, [Windows Subsystem for Linux (WSL)](https://learn.microsoft.com/en-us/windows/wsl/install) is recommended. This provides a Linux environment where the general development instructions can be used without modification.

After installing Docker Desktop, enable Docker's WSL integration under **Settings > Resources > WSL integration**. This only needs to be configured once.

If you use Docker Desktop directly from Windows without WSL, make sure it is using Linux containers. Right-click the Docker icon in the system tray and select **Switch to Linux containers...**. If that option is not available, or the menu shows **Switch to Windows containers...**, Docker is already using Linux containers. You can switch between container types later if another project requires Windows containers.

### Development Environment Commands

Ensure your container environment is running before using these commands.

#### To start the development environment for the first time

You can get started using the local development environment with these steps:

1. Go to https://github.com/WordPress/wordpress-develop and fork the repository to your own GitHub account. 
1. Then clone the forked repository to your computer using `git clone https://github.com/<your-username>/wordpress-develop.git`.
1. Navigate into the directory for the cloned repository using `cd wordpress-develop`.
1. Add the origin repo as an `upstream` remote via `git remote add upstream https://github.com/WordPress/wordpress-develop.git`.
1. Then you can keep your branches up to date via `git pull --ff upstream trunk`, for example.

Alternatively, if you have the [GitHub CLI](https://cli.github.com/) installed, you can simply run `gh repo fork WordPress/wordpress-develop --clone` ([docs](https://cli.github.com/manual/gh_repo_fork)). This command will:
1. Fork the repository to your account (use the `--org` flag to clone into an organization).
1. Clone the repository to your machine. 
1. Add `WordPress/wordpress-develop` as `upstream` and set it to the default `remote` repository

After this, remember to run `cd wordpress-develop`.

Once you have forked and cloned the repository to your computer, run the following commands in a terminal:

```
npm install
npm run build:dev
npm run env:start
npm run env:install
```
Your WordPress site will be accessible at http://localhost:8889. You can view or change the configuration settings in the `.env` file located in the root directory of the project.

#### To watch for changes

If you're making changes to WordPress core files, you should start the file watcher in order to build or copy the files as necessary:

```
npm run dev
```

To stop the watcher, press `ctrl+c`.

The watcher relies on the file system events of your operating system. Where these are not delivered, such as on a network drive or for a Windows drive accessed from WSL, set the `CHOKIDAR_USEPOLLING=1` environment variable to check the files for changes periodically instead.

The JavaScript files in `src/wp-admin/js` and `src/wp-includes/js` that are copied unchanged from `src/js/_enqueues` can be symlinked instead, so that changes to them take effect without the watcher:

```
npm run build:dev -- --symlink
```

The option also applies to the build that the watcher runs when it starts, as in `npm run dev -- --symlink`. Later builds with the option keep the links in place, while a build without it replaces them with copies again.

If the local environment then cannot load these files, which can happen with Docker Desktop after switching between links and copies, restart it with `npm run env:restart`.

#### To run a [WP-CLI](https://make.wordpress.org/cli/handbook/) command

```
npm run env:cli -- <command>
```

WP-CLI has [many useful commands](https://developer.wordpress.org/cli/commands/) you can use to work on your WordPress site. Where the documentation mentions running `wp`, run `npm run env:cli --` instead. For example:

```
npm run env:cli -- help
```

#### To run the tests

These commands run the PHP and end-to-end test suites, respectively:

```
npm run test:php
npm run test:e2e
```

You can pass extra parameters into the PHP tests by adding `--` and then the [command-line options](https://docs.phpunit.de/en/10.4/textui.html#command-line-options):

```
npm run test:php -- --filter <test name>
npm run test:php -- --group <group name or ticket number>
```

To run the JavaScript (QUnit) tests:

```
npm run grunt qunit:compiled
```

`qunit:compiled` builds first, then runs the suite. The QUnit runner loads scripts from the built `build/` directory, so a plain `npm run grunt qunit` requires a completed `npm run build` first; without a build, every test fails with a `jQuery is not defined` error.

#### To lint the workflow files

GitHub Actions workflows operate in a privileged software supply chain environment, therefore all workflow files must adhere to a high degree of quality and security standards.

All YAML workflow files within the `.github/workflows` directory are statically scanned when modified using [Actionlint](https://github.com/rhysd/actionlint) and [Zizmor](https://github.com/zizmorcore/zizmor). It's recommended that you install both of these tools locally using a package manager to run prior to submitting changes to workflow files.

- [Actionlint installations instructions](https://github.com/rhysd/actionlint/blob/main/docs/install.md)
- [Zizmor installation instructions](https://docs.zizmor.sh/installation/)

To run Actionlint:

```
actionlint
```

To run Zizmor for all workflow files (note the trailing period):

```
zizmor .
```

**Note:** A workflow run failure will not occur when issues are detected by Zizmor. Instead, the generated report is submitted to GitHub Code Scanning and surfaced through a status check. Some locally reported issues may be ignored based on the repository's configured Code Scanning settings.

#### Generating a code coverage report
PHP code coverage reports are [generated daily](https://github.com/WordPress/wordpress-develop/actions/workflows/test-coverage.yml) and [submitted to Codecov.io](https://app.codecov.io/gh/WordPress/wordpress-develop).

After the local container environment has [been installed and started](#to-start-the-development-environment-for-the-first-time), the following command can be used to generate a code coverage report. 

```
npm run test:coverage
```

The command will generate three coverage reports in HTML, PHP, and text formats, saving them in the `coverage` folder.

**Note:** A code coverage driver is required to generate a code coverage report. By default, xDebug is used, which can slow down PHPUnit significantly. PCOV is a faster alternative that is available for PHP 7.4 and higher. To use it, set `LOCAL_PHP_PCOV` to `true` and `LOCAL_PHP_XDEBUG` to `false` in your `.env` file.

Passing selection-based options such as `--group` or `--filter` can decrease the overall time required but will result in an incomplete report.

#### To restart the development environment

You may want to restart the environment if you've made changes to the configuration in the `docker-compose.yml` or `.env` files. Restart the environment with:

```
npm run env:restart
```

#### To stop the development environment

You can stop the environment when you're not using it to preserve your computer's power and resources:

```
npm run env:stop
```

#### To start the development environment again

Starting the environment again is a single command:

```
npm run env:start
```

#### Resetting the development environment

The development environment can be reset. This will destroy the database and attempt to remove the pulled container images.

```
npm run env:reset
```

### Apple Silicon machines and old MySQL/MariaDB versions

Older MySQL and MariaDB container images do not support Apple Silicon processors (M1, M2, etc.). This is true for:

- MySQL versions 5.7 and earlier
- MariaDB 5.5

When using these versions on an Apple Silicon machine, you must create a `docker-compose.override.yml` file with the following contents:

```
services:

  mysql:
    platform: linux/amd64
```

Additionally, the "Use Rosetta for x86/AMD64 emulation on Apple Silicon" setting in your container environment (if applicable) needs to be disabled for this workaround.

## Credentials

These are the default environment credentials:

* Database Name: `wordpress_develop`
* Username: `root`
* Password: `password`

To login to the site, navigate to http://localhost:8889/wp-admin.

* Username: `admin`
* Password: `password`

**Note:** With Codespaces, open the portforwarded URL from the ports tab in the terminal, and append `/wp-admin` to login to the site.

To generate a new password (recommended):

1. Go to the Dashboard
2. Click the Users menu on the left
3. Click the Edit link below the admin user
4. Scroll down and click 'Generate password'. Either use this password (recommended) or change it, then click 'Update User'. If you use the generated password be sure to save it somewhere (password manager, etc).
