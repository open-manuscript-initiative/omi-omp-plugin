# Installation

## Requirements

- Open Monograph Press 3.5.x
- PHP 8.3 or 8.4, matching the installed OMP release requirements (primary target: OMP 3.5.0-7 / PHP 8.4)
- HTTPS for production use
- Open Manuscript Studio for Studio-side integration

## Recommended installation

Download the release `.tar.gz` asset and install it as a Site Administrator through OMP's plugin administration interface. PKP's external-plugin installation flow expects the archive to contain a single directory whose name matches the plugin directory.

This plugin is packaged as:

```text
studioIntegration/
├── StudioIntegrationPlugin.php
├── StudioIntegrationApiHandler.php
├── StudioIntegrationApiController.php
├── StudioIntegrationNativeApiController.php
├── version.xml
├── classes/
├── locale/
└── templates/
```

The filesystem location after installation is:

```text
plugins/generic/studioIntegration/
```

Only Site Administrators should install or upgrade plugin packages.

## Configuration

After enabling the generic plugin, configure:

- **Studio URL** — HTTPS base URL of Open Manuscript Studio;
- **Installation ID** — stable identifier for this OMP installation;
- **Shared secret** — high-entropy integration secret shared with the Studio server;
- **Token lifetime** — short launch assertion lifetime; 300 seconds is recommended.

Use a random secret of at least 32 bytes. Leave it blank on subsequent saves to keep the current value. The form never returns stored secrets. See [the configuration guide](README.md#external-services-and-data) for connection requirements and data flows.

## Upgrade

Use the release package matching the supported OMP branch. Back up the OMP database and files before application/plugin upgrades as required by normal PKP administration practice.

The native PKP `install.xml` and `upgrade.xml` callbacks check the required OMP runtime files, templates, assets and locales for missing, empty or unreadable content before a successful plugin version is recorded. The PHP process needs write access during native installation or upgrade; a complete read-only runtime tree is supported. An incomplete package must be reinstalled from the complete release archive after the administrator corrects permissions. If PKP cannot copy or execute the descriptors themselves, this guard cannot intercept the failure. It checks file presence/readability, not content hashes or all mixed-version files. It does not change permissions automatically.

When the plugin entry points remain loadable, a missing required runtime file disables manuscript launch and returns `PLUGIN_INSTALLATION_INCOMPLETE` (HTTP 503) from integration API requests. The settings dialog shows a localized warning and prevents writes; if the settings form or template is unavailable it displays a diagnostic instead. The launcher is disabled when its assets are available. Detailed errors are written to the PHP administrator log; public errors omit filesystem paths. The OMP core still owns permissions and the workflow. Missing primary entry points or a failure before plugin discovery may instead leave a route unavailable; no plugin can intercept every such failure. A fresh request after restoring the package is required; stale pages should be reloaded.

The plugin does not install independent database tables. Review forms, review comments, assignments, revisions and files remain native OMP/PKP records.

## Workflow behavior

- Reviewer launches are bound to the current incomplete review assignment.
- Reviewer writeback is rejected after the assignment is completed.
- Reviewer attachments are stored as native PKP review-attachment submission files associated with the concrete review assignment.
- Author revision uploads are accepted only for the current OMP review stage and current review round.
- OMP remains responsible for completing reviews and triggering the related notifications, logs and invitation finalization.

## Plugin Gallery

The official PKP Plugin Gallery is a separate distribution channel. Until a release is accepted there, install the plugin as an external plugin from this repository's release assets. Gallery inclusion must declare explicit OMP compatibility and a published package/checksum accepted by PKP maintainers.

## Security

Studio must never receive direct OMP database credentials or filesystem access. All exchange occurs through OMP application-level endpoints and PKP authorization objects. See `SECURITY.md` for details.

### Native lifecycle CI

The OMP 3.5.0-4/-5/-6/-7 compatibility matrix exercises a disposable local `omp-ci` database and a separate unprivileged OS user. It installs the candidate via PKP's extensionless-upload path, tests upgrades from source packages rebuilt from the exact v1.6.0 and v1.7.0 tag commits and the SHA-256-pinned published v1.9.0 archive, checks installed versions, file SHA-256 and ownership, renders settings and tests permission denial and recovery. Loopback HTTP tests use two artificial host names and root/subdirectory layouts, verify native and primary routes, exact assets, unsigned rejection, a signed nonexistent submission, and controlled failure/recovery with an unreadable adapter. These are CI fixtures, not Plesk or production certification. Historical packages are reconstructed from pinned source, not byte-for-byte verified published archives.
