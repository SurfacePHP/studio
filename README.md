<p align="center">
  <img src="branding/studio.png" alt="Surface Studio" width="100%">
</p>

<p align="center">
  <a href="https://github.com/SurfacePHP/surface/releases/latest">Get the SDK</a> ·
  <a href="#cross-platform-builds">GitHub Actions</a> ·
  <a href="#automation">Automation</a> ·
  <a href="LICENSE">MIT license</a>
</p>

Surface Studio is a local dashboard for [SurfacePHP](https://github.com/SurfacePHP/surface).
Run a PHP project, follow its build log and download the finished app from your browser.

## Start Studio

Install the [desktop SDK](https://github.com/SurfacePHP/surface/releases/latest)
for Linux x64, Windows x64 or Apple silicon. Studio is included.

```sh
surface studio
```

Open [127.0.0.1:8731](http://127.0.0.1:8731/) and create a project or import
a folder. Click **Run locally** to try it. When you're ready, stop the app
and open **Builds** to make a desktop ZIP.

Local work needs no account. To build for another OS, connect your own
GitHub repository and run the build on GitHub Actions. GitHub's usage limits apply.

## Run from this repository

Use PHP 8.4.1 or newer with PDO SQLite and mbstring, Composer and Bun 1.5+.

```sh
composer install
bun install --frozen-lockfile
bun run verify
php tests/studio.php
php start.php
```

`bun run verify` lints, checks formatting and types, and bundles the frontend.
Use `bun run format` to format sources or `bun run build` to rebuild.

Open `http://127.0.0.1:8731/`. Use `php start.php --no-open` to skip opening
a browser. Project commands use the SDK in `~/.surfacephp/sdk`. Override with
`SURFACE_STUDIO_SDK` or `SURFACE_INSTALL_DIR` to select a different SDK.

## SDK integration for contributors

For a combined checkout, clone this repository into `apps/studio` inside
SurfacePHP. After building Studio, run `./installer/surface studio` from the
SurfacePHP root. This uses `dist/surface-sdk-release` unless `SURFACE_STUDIO_SDK`
is set. Rebuild after editing frontend sources and clear `var/cache/prod`
after changing Symfony configuration.

Studio ships inside the desktop SDK ZIP. `surface studio` runs offline
with the bundled PHP runtime, dependencies and frontend. The SDK workflow
fetches the exact commit pinned in `scripts/studio-revision`.

Stop Studio with Ctrl+C before `surface upgrade` or `surface upgrade --rollback`.
The updater switches the SDK and installed Studio together. A failed SDK
download leaves the current installation in place. Rollback restores the previous
installation, including Studio if it was present. Projects, settings, logs and
builds remain in `~/.surfacephp/studio` (override with `SURFACE_STUDIO_DATA`).

Only import trusted local projects. Checks, previews and builds run as your
user. The local worker handles one task at a time. Stop a running app or Go
preview to free the worker. Logs show the latest 64 KiB. Removing a project
removes its history and logs, leaving the source and build outputs on disk.

## Release checklist

Save a profile under **Project settings** before queueing a build. Each job
captures the settings at queue time. `APP_` and `PUBLIC_` values are local
process variables stored in SQLite; never enter credentials there. Keep keys
and service account files outside the project. Open a successful task to
download its artifact.

- Desktop: Linux needs `zip`, Windows needs `tar.exe`, macOS uses `ditto`.
- Native Android: use the Linux SDK with its Android template, Android 36
  platform and build tools, and a JDK. Set `BUNDLETOOL_JAR` to the absolute
  path of bundletool-all for AAB. Development APKs use a debug key and
  development bundles are unsigned. For production, set a keystore and alias,
  then launch Studio with `STUDIO_STORE_PASS` and optionally `STUDIO_KEY_PASS`.
- iOS (experimental): requires macOS, Xcode, `SURFACE_SOURCE_ROOT` pointing
  to a SurfacePHP checkout with the device PHP toolchain built, a Keychain
  identity, matching provisioning profile and entitlements.
- Uploads require Fastlane and the corresponding JSON credentials. Confirm
  the application ID to send a production AAB to Google Play as an internal
  draft or an IPA to TestFlight. Check store requirements separately.
- Surface Go: use `adb reverse` from the log for USB or select the computer's
  private IPv4 address on a trusted LAN. Scan the QR while the task runs.
- Plugins: install Composer on PATH. Changes affect project files directly.

## Cross-platform builds

In **Project settings → GitHub** save `owner/repository` and a branch.
Use **Builds → Create workflow** to add `.github/workflows/surface-build.yml`
at the root of a trusted project. Review, commit and push it to both the
default branch and the selected branch. Existing files are never overwritten.
Enable GitHub Actions, install `gh`, and run `gh auth login` on the Studio host.
The separate Automation action still dispatches your existing `surface.yml`.

Select **Builds → Platform and format → Build with**. Local builds use the
working tree. GitHub Actions builds the pushed branch, using the pinned
Surface 1.0.0 SDK and a hosted Ubuntu, Windows or Apple Silicon macOS runner.
The workflow verifies the SDK against the signed release checksums before extraction.
Use local builds if the release has no `SHA256SUMS.sig`. Keep signature verification enabled.
Only the target, mode, label, application ID, version and build number are
sent as workflow inputs. Configure dependencies, custom icons, environment
variables and any additional build steps in the repository. The template
assumes a standalone app at repository root. Keep secrets out of the tree.
Runner usage can incur charges. Studio tracks one job at a time, downloads
the result and exposes it in the task log. Stopping tracking leaves the run
active; cancel it on GitHub. Artifacts expire on GitHub after seven days.

Desktop artifacts are ZIPs. iOS Simulator produces a zipped `.app`.
For a device IPA set GitHub Actions secrets `SURFACE_IOS_P12`,
`SURFACE_IOS_PROVISION`, `SURFACE_IOS_ENTITLEMENTS` (base64 files),
`SURFACE_IOS_PASSWORD` and `SURFACE_IOS_IDENTITY` (certificate name).
Use a matching profile, ID and entitlements. Production APK/AAB require
`SURFACE_ANDROID_KEYSTORE` (base64), `SURFACE_ANDROID_ALIAS`,
`STUDIO_STORE_PASS` and optionally `STUDIO_KEY_PASS`. Development AABs are
unsigned. Restrict signing secrets to trusted code and protected branches;
use a protected GitHub environment for signing. No store upload runs here.

## Static asset updates

Run `php tests/release.php` with PHP zip enabled. Add `--android` with
`SURFACE_STUDIO_SDK` and `BUNDLETOOL_JAR` set to test temporary signing.
The Updates page writes a signed manifest and ZIP files under `feeds` in
Studio data. Back up `keys` privately. Publish only the selected feed
directory over HTTPS, uploading ZIPs before `latest.json`. Rollback issues
a new revision; publish that manifest again.

Apps must integrate `src/AssetFeed.php`, pin the public key from the task
log, and call `AssetFeed::fetch()` with the HTTPS directory URL, key,
application ID, channel, runtime, last applied revision and a private writable
cache directory per app, channel and runtime. Requires PHP zip, sodium (or
sodium_compat) and HTTPS streams. The client verifies the feed, activates the
ZIP atomically and returns its path and revision, or null for an old revision.
Keep using the previous assets if an update throws. Persist the revision
after success. `AssetFeed::read($cache, 'app.css')` reads the current version
without extracting files; fall back to bundled assets on null. For offline
delivery call `AssetFeed::activate()` with signed JSON and a local ZIP path.
Limits: 16 MiB per file, 64 MiB per ZIP. Only images, CSS and WOFF2 files
are packaged. No executable code is updated.

## Automation

Copy `examples/surface.yml` into `.github/workflows/` in a trusted application
repository with a dedicated Linux runner labelled `surface`, Composer and
the Surface CLI. Authenticate `gh` locally. Automation dispatches the selected
remote branch; its job status indicates dispatch, not workflow completion.

Open **MCP** in the sidebar, choose a client and click **Test server** to
check the local handshake and workspace access. For Claude Code or Codex,
use **Copy command** and run the command once in your terminal (PowerShell
on Windows). It registers the server for your user account. For other clients,
merge **Copy config** into the indicated JSON file. Restart the client. The test does not modify
the client. Keep configuration local because it includes machine paths.

Use `projects` and `jobs` to find a job ID, then `job_log` with `{"id":4}`
to read the same diagnostic report as **Copy for agent** in the task dialog.
Reports mask common credentials on a best-effort basis. **Copy log** copies
the unfiltered output. Both include at most the latest 64 KiB of logs.

For MCP over stdio, run `php /absolute/path/to/mcp.php` with Studio running
and the same data directory. Project names and recent jobs are read-only
by default. `--allow-builds` permits checks and builds, including signing
with the saved profile. Enable this only for trusted clients and projects.
