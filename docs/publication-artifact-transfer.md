# Publication artifact transfer

Plugin version **1.4.0.0** adds an editor-authenticated publication artifact
transfer protocol for Open Manuscript Studio.

The endpoint is available inside the press-scoped plugin API:

```text
POST /api/v1/omi-integration/publication-artifact
```

OMP remains the publication authority. A successful transfer creates or reuses
an OMP **Publication Format** and stores a Production proof file. New
OMI-managed publication formats are deliberately created **unapproved** and
**unavailable**, and transferred proof files are **not viewable**. The endpoint
does not publish the monograph, approve a format, make it available in the
catalog, or make the proof public.

## Capability discovery

`GET /api/v1/omi-integration` advertises:

```text
editor.publication-artifact.write
publication.html.write
publication.jats.write
publication.jats.images.write
publication.jats.svg.write
publication.pdf.write
publication.provenance.verify
```

The `publicationArtifacts` object declares the protocol, required provenance
model, available formats, and the native OMP authority boundary.
Its additive `jatsImageTransfer` field describes image admission. A scoped
inspection is still required before preparing any image URLs.

Supported formats are:

| Format | Media type | Maximum decoded size | OMP format label |
| --- | --- | ---: | --- |
| `html` | `text/html` | 8 MiB | HTML |
| `jats` | `application/xml` | 8 MiB | JATS XML |
| `pdf-print` | `application/pdf` | 32 MiB | PDF |
| `pdf-interactive` | `application/pdf` | 32 MiB | PDF (Interactive) |

HTML availability is conditional on the OMP HTML Monograph File plugin.

## Inspect before transfer

The client first sends:

```json
{
  "action": "inspect",
  "submissionId": 42,
  "manuscriptId": "omi-manuscript-id"
}
```

Inspection succeeds only when:

- the integration plugin is enabled for the current press;
- the current user is authenticated with an editorial role;
- the editor can access the submission in the Production stage;
- the target is the current unpublished publication version.

The response returns the current publication ID, supported submission locales,
eligible file genres, supported artifact formats, the required provenance
model, and the OMP publication-authority defaults.

## Transfer request

A transfer includes the exact artifact bytes as base64 plus the complete Studio
publication-build manifest:

```json
{
  "action": "transfer",
  "submissionId": 42,
  "publicationId": 51,
  "manuscriptId": "omi-manuscript-id",
  "locale": "en",
  "genreId": 1,
  "format": "pdf-print",
  "mediaType": "application/pdf",
  "fileName": "monograph.pdf",
  "artifactBase64": "...",
  "build": {
    "model": "omi-publication-build",
    "version": "0.1.0",
    "id": "urn:omi:publication-build:sha256:..."
  },
  "confirmed": true
}
```

The shortened `build` example above is illustrative only. The complete
`omi-publication-build@0.1.0` object is required.

## Provenance verification

Before any OMP publication format or proof is persisted, the plugin
independently verifies:

- the provenance model and version;
- OMI manuscript identity;
- committed revision and manuscript-state digest presence;
- publication-profile identity and digest;
- output format, media type and original filename;
- exact decoded byte length;
- SHA-256 digest of the transferred bytes;
- Studio generator and renderer identity;
- optional renderer-input provenance for PDF;
- the deterministic publication-build URN.

The build identifier is recalculated from canonical provenance data. A mismatch
returns HTTP 422 and leaves no OMP publication record or stored artifact behind.

The `.omi-build.json` data is verified as transfer provenance but is not
published as a separate OMP file. The receipt returns the verified build ID and
artifact SHA-256.

## OMP-native representation mapping

Each logical OMI artifact is mapped to a stable OMP Publication Format identity
using:

```text
manuscript ID + locale + publication format
```

The generated Publication Format:

- is digital (ONIX Product Form `DA`);
- is tied to the current Publication;
- receives a stable OMI-derived `urlPath`;
- starts with `isApproved = false`;
- starts with `isAvailable = false`.

The transferred file uses:

```text
SubmissionFile::SUBMISSION_FILE_PROOF
Application::ASSOC_TYPE_PUBLICATION_FORMAT
```

and starts with `viewable = false`.

An identical retry reuses the existing proof and does not create another file.
A changed build creates another non-viewable proof under the same logical
Publication Format while earlier proof history remains in OMP.

## Native editorial lock

Studio does not silently undo an OMP editor's approval decision.

If a changed artifact targets an OMI-managed Publication Format that is already
approved, available, or contains a viewable proof, the transfer is rejected
with HTTP 409. The editor must first reopen that representation in the native
OMP workflow before Studio can add a replacement proof.

An exact idempotent retry of an already transferred artifact is still safe and
returns the existing receipt without changing OMP state.

## Concurrency and authority

Immediately before persistence, the plugin locks the submission and publication
rows and repeats the authorization and publication-state checks. All actual OMP
object mutations use native OMP/PKP repositories or the Publication Format DAO.

This protocol never:

- publishes a monograph;
- approves a Publication Format;
- makes a Publication Format available;
- makes a proof viewable;
- changes an editorial decision;
- accepts a historical/non-current publication version;
- grants access based only on a submission ID;
- treats the OMI shared secret as an editor credential.

The editor authenticates through native OMP API/session authorization.

## EPUB 3 proof transfer

The EPUB format is advertised only when PHP ZipArchive is available. Initially the receiver accepts only the static six-entry EPUB 3 package emitted by Studio, with bounded archive sizes, exact resource paths, safe XML parsing and no active or external content. It checks the same SHA-256/build provenance as other formats, then creates an unpublished, unapproved and non-viewable native OMP Publication Format proof. It is not a general EPUB validator or a guarantee of scholarly export fidelity; the Studio transfer UI and richer EPUB export profile remain separate work.

### Reflowable scholarly EPUB profile

The receiver now permits bounded manifest-declared raster resources and static XHTML scholarly markup, including note links, tables, nested navigation and formatted text. It rejects missing or duplicate internal targets, unmanifested or unused raster images, mismatched raster media types, excessive image dimensions, active content and unsafe resource paths. External HTTP(S)/mailto links are navigational anchors only; no remote image or stylesheet fetch is allowed. This is a restricted acceptance profile, not a replacement for EPUBCheck.

## Native SVG and PNG images in JATS proofs

The additive `omi-jats-images/1` image transport applies to the existing JATS
1.4 **article** proof format, including an extracted chapter bound to its native
OMP chapter and publication format. It does not introduce BITS book transfer or
an OJS native-source repository into OMP. Full-volume PDF/EPUB handling retains
its existing behavior.

### Scoped capability and immutable image set

Generate a cryptographically random 32-byte value, encoded as 64 lowercase hex
characters, once when preparing a JATS proof. Send it as `jatsImageSet` with
`action: inspect`, the exact installation, press, submission and publication.
For a chapter, include its `chapterId`, `expectedSourceChapterId` and existing
`chapterPublicationFormatId`. Reuse this same value for fresh inspection,
validation, transfer and an exact retry.

The scoped inspection adds this object (the URL is illustrative):

```json
{
  "jatsImages": {
    "imageSet": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    "imageUrlTemplate": "https://press.example/index.php/press/omiIntegration/jatsImage/42/43/0/0/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/OMI_IMAGE_SHA256",
    "imageTransfer": {
      "protocol": "omi-jats-images/1",
      "mediaTypes": ["image/png", "image/jpeg", "image/gif", "image/webp", "image/tiff", "image/bmp", "image/svg+xml"],
      "maxBytes": 25165824,
      "maxImages": 100,
      "svg": {"profile": "omi-svg-static/1", "maxBytes": 4194304}
    }
  }
}
```

Replace only `OMI_IMAGE_SHA256` with the lowercase SHA-256 of the transferred
image bytes. Preserve the rest of the returned template exactly. The zero
chapter/format route components identify a standalone proof; chapter templates
carry the actual chapter and format IDs. Each preparation has its own image set
so an identical figure in two proof versions cannot accidentally select a proof
with different approval, visibility or payment settings.

For both `validate` and `transfer`, supply `jatsImageSet`, the inspected
`expectedWorkflowToken` and `jatsImages`. Each image has exactly these fields:

```json
{
  "sha256": "64 lowercase hexadecimal characters",
  "fileName": "figure.svg",
  "mediaType": "image/svg+xml",
  "contentBase64": "canonical base64 of the original UTF-8 SVG bytes"
}
```

Every supplied image must appear in an exact `graphic`, `inline-graphic` or
`media` `xlink:href` in the validated JATS; the declared image MIME subtype, if
present, must agree. Missing, duplicate, unreferenced and foreign-scope images,
noncanonical base64, unsafe names, media-type mismatches and SHA mismatches are
rejected before file staging. The count is limited to 100 images, the total
decoded image size to 24 MiB, and each SVG to 4 MiB. The existing 8 MiB JATS
document limit is separate.

Both successful validation and transfer echo `jatsImageSet` and the ordered
`jatsImageDigests` for a supplied image payload. A transfer receipt is issued
only after reading back the exact stored proof and private image bytes and
verifying their hashes, owner associations and static SVG profile. An unchanged
proof filename alone cannot produce a successful retry receipt. Validation
does not create files, proof rows, formats or image manifests.

### Shared static SVG profile and PNG fallback

`schemas/omi-svg-static-v1.json`, `StaticSvgDocument.php` and the shared
`tests/fixtures/omi-svg-static-v1.json` corpus match the Studio and OJS copies.
The validator accepts bounded static geometry, glyph-outline paths with holes,
Bezier curves, gradients, opacity, clips, masks, text and simple inline
presentation styles. It validates the original XML; it does not sanitize,
normalize, rewrite or rasterize accepted SVG bytes.

Scripts, event handlers, foreign content, DTD/entity declarations, processing
instructions, external references, unsafe CSS, recursive references and
excessive resources are rejected. Node, nesting, geometry, reference expansion,
viewport, mask-region and mask-work limits are enforced before output. Features
outside this conservative native profile, including filters, patterns, `use`,
embedded `image` and stylesheet elements, require safe client-side PNG
preparation. Malformed or unsafe content and exceeded resource limits must fail
before rasterization; they are not reasons to retry a dangerous SVG as PNG.

Studio preserves the exact SVG when this capability/profile is compatible. It
can send verified PNG bytes when a safe graphic needs raster fallback or when a
receiver advertises compatible raster transport without native SVG. An older
OMP plugin with no scoped image template cannot safely receive managed JATS
figures: the client must require an upgrade or prepare an image-free proof,
rather than guess an endpoint or report success for missing images.

### Private storage and native catalog access

OMP's native dependent-file download branch runs before its normal catalog
payment/restricted-access gate. Consequently these images **never receive a
native dependent `SubmissionFile` row**. They are private PKP FileService
objects under the exact submission directory, in
`omi-jats-assets/<imageSet>/<random-name>.<extension>`.

Plugin-owned, context-scoped settings bind each immutable image set to its
submission, publication, chapter, publication format, parent proof, proof SHA,
template and image SHA/MIME/length/file IDs. The setting key includes the
submission ID, so transfers under independent submission-row locks cannot
overwrite another submission's use of the same nonce. Manifest checks read
through the native settings DAO without its cached `getSetting` path. Native
settings APIs persist the metadata within the same transaction as the proof;
the plugin performs no direct SQL metadata mutations.

The image wrapper resolves the exact set and redirects to **the parent proof's
normal `catalog/download` URL**, with the image set and digest as selectors. It
does not return image bytes or redirect to an image file ID. Only after OMP's
native parent-proof price, purchase and registration checks does the
`CatalogBookHandler::download` hook verify the complete owner chain. It also
requires a published publication, an approved and available digital format,
and a viewable proof. Wrong scope, missing or renamed proof identity, a changed
JATS link, corrupted bytes or a stale manifest fail closed with 404.

The hook serves the same bounded SVG or raster byte snapshot it validated,
with the declared MIME, `nosniff`, private/no-store caching, no-referrer and a
sandboxed CSP disallowing external resource loads. A low-level `File::download`
hook denies all reserved private asset paths, preventing a raw-file route from
skipping the parent check. The implementation uses the source-verified OMP 3.5
hook ordering and PKP FileService `fileSize`/`readStream` APIs:

- [OMP catalog download authorization and hook](https://github.com/pkp/omp/blob/3_5_0-6/pages/catalog/CatalogBookHandler.php)
- [Pinned PKP FileService](https://github.com/pkp/pkp-lib/blob/c4c0aa8c5293254ad253544aea230b1b607d5249/classes/services/PKPFileService.php)
- [Pinned native plugin settings DAO](https://github.com/pkp/pkp-lib/blob/c4c0aa8c5293254ad253544aea230b1b607d5249/classes/plugins/PluginSettingsDAO.php)

Private assets are staged outside the database transaction and removed after
rollback or an unchanged retry. Deleting the exact parent proof triggers
owner-checked cleanup; a cloned or corrupted manifest cannot delete another
proof's assets, including a sibling image set in the same submission. Cleanup
requires the enabled plugin's lifecycle hook. Disabling/removing it does not
turn these private file objects into public dependent files, but may leave
assets for administrator-controlled retention/cleanup. It must not be used as
a way to bypass native approval or download policy.

### Verification and remaining acceptance checks

The standalone regressions execute the actual validator, payload verifier,
access hooks, wrapper, receiver, manifest and rollback code. They cover the
shared SVG corpus, exact SVG/PNG readback, no-write validation, native owner
checks, raw-file denial, nonce selection, immutable retry, corrupted proof and
image bytes, staged-file cleanup, cloned/foreign owners, and failures during
native proof creation, metadata writes and commit. Package completeness guards
require the new helpers and schema.

The existing OMP 3.5.0-4/-5/-6/-7 compatibility matrix additionally runs
`.github/actions/jats-images-native.php` against installed disposable OMP,
using real native repositories, settings, chapter records and storage. This
fixture checks SVG and PNG proofs, actual no-write validation, no dependent
image rows, retry cleanup, corrupted proof rejection, parent routing, the raw
file guard, byte-snapshot hook and native proof-deletion cleanup. Its direct
post-authorization hook invocation does not exercise a complete HTTP purchase
or restricted-catalog session; those remain deployment acceptance checks.

The public wrapper intentionally cannot render images for an unpublished OMP
Production proof, because native catalog download requires a published
publication even for an editor. Studio's local preparation preview remains
available. Reader-plugin rendering, print/PDF fidelity, browser caching and
full HTTP access/payment scenarios require their own end-to-end acceptance.
The native test changes approval and visibility only inside its disposable
fixture. Production transfers preserve OMP's approval and publication authority;
they do not approve a format, make a proof viewable or publish a monograph.
