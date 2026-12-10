# OMI OMP Integration Plugin

Open Monograph Press integration plugin for connecting OMP with the Open Manuscript Initiative and Open Manuscript Studio.

## Status

Current source version: **1.8.1.0**. Bound volume and chapter publication workflows require Studio **1.0.0-rc.6** or newer. Native production acceptance remains pending. Targeting **OMP 3.5.x**, **PHP 8.3 and 8.4**, and the OMI Integration API v1. Native Studio writeback requires plugin **1.5.0.0** or newer.

Profile identifier:

```text
omi-integration/1/omp
```

The plugin follows OMP/PKP workflow authority instead of emulating OJS behavior. OMP remains the system of record for press configuration, submission workflow state, review rounds, reviewer assignments, review completion, notifications, event logs and publication state.

## Architecture

The plugin is a thin adapter. OMP and Open Manuscript Studio remain separate applications with separate databases.

```text
OMP
  |
  | OMI OMP Integration Plugin
  | HTTPS + signed requests
  v
OMI Integration API v1
  |
  v
Open Manuscript Studio
```

Studio must not read the OMP database or private file storage directly.

## Implemented capabilities

- signed, short-lived launch assertions;
- role-scoped editor, author and reviewer access;
- press and monograph metadata reads;
- contributor reads for authorized editorial/author contexts, including preferred public name, structured affiliations/ROR, biography, competing interests, publication-list visibility and CRediT roles;
- submission-file listing and protected binary transfer with native PKP author-stage filtering;
- reviewer file access constrained by PKP `ReviewFilesDAO`;
- reviewer launch and file access bound to one assigned OMP chapter, exposed to Studio as a standalone article;
- native PKP review-form definition and response persistence;
- assignment-scoped reviewer attachment upload using `SUBMISSION_FILE_REVIEW_ATTACHMENT` and `ASSOC_TYPE_REVIEW_ASSIGNMENT`;
- current-review-round author revision upload using `SUBMISSION_FILE_REVIEW_REVISION` or `SUBMISSION_FILE_INTERNAL_REVIEW_REVISION` and `ASSOC_TYPE_REVIEW_ROUND`;
- author-context discovery for the current writable native OMP review round;
- signed Studio service writeback for reviewer attachments, author revisions, review-form responses and `review-result-v2`;
- review comments with author-visible and editor-only separation;
- capability discovery for OMP-specific reviewer recommendation support;
- OMP-native review completion authority retained in OMP;
- provenance-verified Production artifact transfer for HTML, JATS XML, print PDF and interactive PDF;
- native OMP Publication Format / proof-file persistence without automatic approval, availability, viewability or publication.

Capabilities are advertised only when implemented safely. All OMP-native endpoints remain under the single public `omi-integration` API handler; PKP's router sees one registered handler path, while the primary controller composes the native route set internally.

## OMP-specific workflow rules

The connector preserves monograph semantics and PKP authorization boundaries. In particular:

- reviewer launch is bound to the current incomplete `ReviewAssignment`;
- a reviewer launch is issued only when its native PKP file grants resolve to exactly one OMP chapter;
- the reviewer receives only that chapter's article metadata, never the parent monograph or sibling chapters;
- reviewer reads and writes are bound to the current OMP review stage and round;
- author revision uploads are rejected for historical review rounds;
- completed reviewer assignments are read-only for writeback;
- reviewer recommendations are not synthesized from OJS identifiers or free-text values;
- review completion is not performed by the integration endpoint because native OMP completion also triggers notifications, logging and invitation finalization.

## Compatibility

| Component | Supported |
| --- | --- |
| Open Monograph Press | 3.5.x |
| PHP | 8.3, 8.4 (primary: OMP 3.5.0-6 / PHP 8.4) |
| Plugin type | Generic plugin |
| Package directory | `plugins/generic/studioIntegration` |
| License | GPL-3.0 |

See `PKP_COMPATIBILITY.md` for the detailed compatibility and authority matrix.

## Installation

The preferred manual package is the `.tar.gz` release asset. Site Administrators can upload it through the OMP plugin administration interface. The archive contains a single top-level `studioIntegration/` directory, as expected by PKP plugin installation.

See `INSTALL.md` for configuration and upgrade instructions.

## Security

Launch assertions use HMAC-SHA256, short expiration windows and role-specific scopes. Reviewer identity and file access are checked server-side against OMP/PKP objects. Studio never receives OMP database credentials or direct private-file-storage access.

See `SECURITY.md` for the security model and vulnerability reporting guidance.

## Plugin Gallery readiness

The repository and release package follow the PKP generic-plugin package layout and release conventions. Inclusion in the official PKP Plugin Gallery is a separate PKP review process and is not implied by this repository. A Gallery submission must declare the supported OMP releases and reference a published `.tar.gz` asset whose checksum matches the Gallery metadata.

## Remaining roadmap

- broader editor/author component synchronization beyond the assignment-scoped reviewer flow;
- native reviewer recommendation support if/when the host OMP version exposes it;
- automated OMP installation-level integration tests in addition to PHP/package CI.

## Publication artifacts from Studio (1.4.0+)

Version 1.6.0 adds EPUB 3 proof transfer (requires PHP ZipArchive), complete-volume import, series and publication-format metadata, and chapter printed page writeback. Compatible Studio functionality is required; the native plugin does not publish automatically. Releases require successful PHP and native OMP integration CI for the exact main commit.

`POST /api/v1/omi-integration/publication-artifact` accepts provenance-bound
HTML, JATS XML, print PDF and interactive PDF builds for the current unpublished
Production version. The plugin verifies the complete
`omi-publication-build@0.1.0` manifest, exact artifact bytes and SHA-256 digest
before storing anything.

The OMP mapping deliberately preserves native editorial authority: a new
Publication Format is unapproved and unavailable, and its proof is not
viewable. A changed Studio artifact is rejected once the native representation
has been approved, made available, or made viewable, until an editor reopens it
in OMP.

See [Publication artifact transfer](docs/publication-artifact-transfer.md).

## License

GNU General Public License v3.0. See `LICENSE`.

## Related specifications

See the Open Manuscript Initiative documentation for the Integration Architecture, OMI Integration API v1 and OMP Integration Profile v1.


## Direct submissions from Studio (1.3.0)

`GET /api/v1/omi-integration/submission-options` exposes the current context's
public supported submission languages, active unrestricted sections/series,
enabled file components, acceptance state and author-facing terms. It is available
only when the integration plugin is enabled in the context.

Updated Studio clients use these options to prepare DOCX and OMI files and create
new submissions through the **native PKP 3.5 author API**. The author must supply
their own destination API key. The plugin shared secret is not an author
credential. This endpoint does not create submissions, grant roles or bypass
native validation. The author's explicit final confirmation invokes native
submission completion, including its standard editorial workflow.

Deploy the corresponding Studio direct-submission update and database migration
alongside this plugin. For OMP, an individual study becomes a new authored-work
submission, not a chapter added to an existing volume.

See [Studio's direct submission guide](https://github.com/open-manuscript-initiative/open-manuscript-studio/blob/main/docs/direct-publishing-submissions.md)
for configuration, recovery and validation instructions. Real PKP 3.5 author-flow
verification is required before production rollout; no production submissions
were created while developing this endpoint.


## PKP 3.5.0-6 compatibility

The compatibility CI matrix now includes the official `3_5_0-6` tag alongside
`3_5_0-4` and `3_5_0-5`. The smoke test verifies the actual application's
`dbscripts/xml/version.xml` against the selected target before loading the
plugin; a green job for another version cannot substitute for -6 evidence.

The -6 source review covers PKP submission-API anonymization, contributor/ROR
and ORCID changes, stricter context/file access and publication versioning.
The adapter uses authorized repository objects and its own projections, not
subclasses of the changed protected PKP schema mappers. See the
[shared review](https://github.com/open-manuscript-initiative/open-manuscript-studio/blob/main/docs/pkp-3.5.0-6-review.md)
and retain the per-version installation/workflow CI results. This matrix
extension does not publish a new plugin package or certify production upgrades.

See [role-specific OMP assignment return](docs/role-writeback.md) for the unreleased assignment/translation parity workflow and deployment prerequisites.

Work statistics: version 1.7.0.0 adds read-only, HMAC-authenticated work-context lookup for Studio 1.0.0-rc.6 participant statements. Signed assignment bindings retain native article/issue or chapter/volume identity; quantities and downloadable statements are computed in Studio. Native publication and payment approval remain separate.

### Multi-document EPUB 3 proof profile

The publication artifact receiver accepts the bounded Studio EPUB profile with the legacy `article.xhtml` or sequential `chapter-1.xhtml` … `chapter-100.xhtml` documents, optional `back.xhtml`, hierarchical navigation, up to 100 manifested raster images and at most one cover-image property. Manifest and spine must correspond exactly to the package files; every local fragment must resolve in its actual document. ZIP paths, resource sizes, image signatures/dimensions, XML and active content restrictions remain enforced. Entry size is limited to 16 MiB, aggregate uncompressed content to 32 MiB and transfer bytes to 32 MiB. No extraction or external resource loading is performed. Studio must still pass EPUBCheck before transfer; the plugin does not independently certify EPUB conformance. Approval, availability and publication remain native editorial decisions.
