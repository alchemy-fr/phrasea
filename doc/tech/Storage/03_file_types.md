# Allowed file types and file serving

Files are uploaded by browsers straight to the storage, then served from it through signed URLs. Three rules keep a file from becoming a script running on the storage origin (stored XSS), or from being handed to a media tool as something else: the upload checks the couple formed by the declared MIME type and the file extension, the content of the file is checked against the declared type, and every signed URL forces the response headers from the type known by the application.

## Allowed file types (upload)

`ALLOWED_FILE_TYPES` (`.env` of the stack, shared by Databox, Uploader and Expose) lists MIME types, each with the extensions allowed **for this type**. `DATABOX_ALLOWED_FILE_TYPES`, `UPLOADER_ALLOWED_FILE_TYPES` and `EXPOSE_ALLOWED_FILE_TYPES`, empty by default, replace it for one application. The value retained is passed as `ALLOWED_FILE_TYPES` to the API, worker and client containers of the application (`alchemy_storage.upload.allowed_types` in the Symfony configuration):

```dotenv
UPLOADER_ALLOWED_FILE_TYPES='image/*(.jpg,.jpeg,.png),application/pdf(.pdf),audio/*(.mp3,.wav),application/x-indesign(.indd),text/csv'
```

The default `ALLOWED_FILE_TYPES` accepts images (JPEG, PNG, GIF, BMP, TIFF, HEIC, WebP, SVG, Photoshop, DNG, EMF/WMF, EPS), documents (PDF, Word, Excel and PowerPoint with their templates, macro-enabled and add-in variants, OpenDocument text and spreadsheet, RTF, Works, CSV, text, HTML, XML, web archives), Adobe formats (Illustrator, InDesign, InCopy, After Effects, Premiere), audio and video, including the output formats of the renditions that Databox publishes to Expose (`webm`, `ogv`, `ogg`, `oga`, `apng`); its value is in the `.env` of the stack and in the [Databox configuration](../Databox/configuration.md#upload).

- An upload is accepted when one entry matches its MIME type **and** lists its extension: `text/html` with a `.jpg` name, or `image/jpeg` with a `.pdf` name, are refused (`400`).
- An extension listed under an entry that matches none of its types can never be accepted there: `.indd` under `image/*` refuses every InDesign file (`application/x-indesign`), list it under `application/x-indesign` or `application/*`. The refusal names the misplaced extension and the entries it is listed under. When the Symfony MIME database knows the types of the extension (`.ai` under `image/*`: `application/illustrator`, `application/postscript`…), a warning (`Allowed file types: ".ai" is listed under image/*, which matches none of its types…`) is also logged when uploads are checked. The `application/*` types libmagic gives to some images and media (`application/postscript` for `.epsf`, `application/ogg`) count as types of these extensions; the types given by `PREFERRED_FILE_TYPES` count too (`.indd`, `application/x-indesign` with the default value, see below). Extensions unknown to the MIME database (`.indb`, `.sketch`…) and the `application/octet-stream` entry are not checked: their refusal only names the entries they are listed under.
- `*` only stands for the subtype (`image/*`). A main type wildcard (`*/*`, `*/jpeg`) is refused: every upload then fails with a configuration error (`500`, logged). List the actual types instead (`application/x-indesign(.indd)`).
- An entry without extensions (`text/csv`) accepts the extensions registered for the uploaded type in the Symfony MIME database.
- Entries are separated by commas; the extensions of an entry are written with or without their dot, in any case.
- A file without extension (letters and digits after the last dot, 2 to 6 of them), or whose type is neither declared nor guessable from its extension, is refused.
- An empty value accepts every file.

The check applies to every way a file enters an application:

- multipart uploads (`POST /uploads`) and presigned `PUT` URLs (expose `upload` mode), on the declared type when they are created, then on the type of the content (see below);
- files sent in the request (`file` field of databox assets and renditions, uploader `POST /assets`, expose `file` mode, Phraseanet renditions), on the type of the content (see below);
- databox files given by URL (`sourceFile`, CSV import, webhooks…), on the declared type or the type of the extension when the file is created, then on the type of the content when it is imported;
- files coming from the uploader into databox, and files the uploader downloads from a URL.

The clients read the same variable to filter the file picker. The allowed types of Expose must cover what Databox publishes: the types allowed in Databox plus the output formats of the renditions (`webm`, `ogg`, `apng`, `tiff`…). The default `ALLOWED_FILE_TYPES` does; an `EXPOSE_ALLOWED_FILE_TYPES` or a `DATABOX_ALLOWED_FILE_TYPES` set apart must keep it so.

Browsers do not always know the type of a file: the databox and uploader clients fall back to the type of the extension (`.indd` → `application/x-indesign`). A client sending `application/octet-stream` needs an `application/octet-stream(.ext)` entry: such files are always served as attachments (see below).

### Type of an extension

When a file comes without type, the APIs take the first type registered for its extension in the Symfony MIME database. For some extensions, that first type is not the usual one: Symfony lists `audio/x-ms-wmv` before `video/x-ms-wmv` for `.wmv`, `application/mp4` before `video/mp4` for `.mp4`, and only `application/vnd.3gpp.pic-bw-small` for `.psb` (Photoshop large documents). It gives `.ait` (Illustrator templates) and `.aep` (After Effects projects) the types of unrelated formats, lists the obsolete `application/mspowerpoint` and `application/msexcel` first for `.pot`, `.pps`, `.xlt` and `.xlw`, and knows no type at all for `.indd`, `.indt`, `.idml`, `.idms` (InDesign documents, templates, packages and snippets), `.icml` (InCopy), `.prproj` (Premiere), `.psdt` (Photoshop templates) and `.ppa` (PowerPoint add-ins). `PREFERRED_FILE_TYPES` (shared by every API and worker, same syntax as the allowed types) gives the usual type of such extensions, put first among their types:

```dotenv
PREFERRED_FILE_TYPES='video/x-ms-wmv(.wmv),video/mp4(.mp4),image/vnd.adobe.photoshop(.psb,.psdt),application/x-indesign(.indd,.indt),application/illustrator(.ait),application/vnd.adobe.aftereffects.project(.aep),application/vnd.adobe.indesign-idml-package(.idml),application/vnd.adobe.indesign-idms(.idms),application/vnd.adobe.incopy-icml(.icml),application/vnd.adobe.premiere-project(.prproj),application/vnd.ms-powerpoint(.ppa,.pot,.pps),application/vnd.ms-excel(.xlt,.xlw)'
```

- Each entry is a type without wildcard with the extensions it is the usual type of. A type Symfony does not register for the extension is added to its types.
- An empty value keeps the order of Symfony. A missing variable takes the default of `Alchemy\StorageBundle\Util\PreferredMimeTypes` (the value above).
- It applies to every guess from an extension: uploads without type, the check of the extensions listed under a type that does not match them (see above), the container types resolved from the extension (see below), and the renditions (`MimeTypeGuesser` of rendition-factory, autowired with `MimeTypesInterface`).

The clients keep their own table (`@alchemy/api`, `@alchemy/ui`).

### Family of a type

Databox builds the renditions of a file with the transformations of its family (`image`,
`animation`, `video`, `audio`, `document`, `unknown`), told by its MIME type
(`Alchemy\RenditionFactory\FileFamilyGuesser`): the `image/`, `video/` and `audio/` types, then a
list of the other types the modules can read (PDF and Office documents converted by
`document_to_pdf`, plain text and CSV, PostScript, Photoshop, Illustrator, InDesign, MXF…). An
animated GIF, WebP or SVG is an `animation`. Any other type is `unknown`: `Main` keeps the file as
is, and the definitions without an `unknown` family build nothing from it ("No build config defined
for family").

`DATABOX_FILE_TYPE_FAMILIES` (`FILE_TYPE_FAMILIES` in the API and workers, empty by default) forces
the family of some types, for a type the list misses or to send a type to other transformations:

```dotenv
DATABOX_FILE_TYPE_FAMILIES='application/x-xfig(unknown),application/vnd.visio(document)'
```

- Each entry is a type without wildcard and parameters, with one family. The family is taken as
  is: a type forced to `image` is never told an `animation`, and a type forced to `unknown` only goes
  through the `unknown` family of a definition (`Main` keeps the file as is).
- A type forced to a family whose modules cannot read it gets its rendition skipped as an
  unsupported source: the content still decides (`document_to_pdf` only converts the formats it
  recognizes, ImageMagick only reads the formats its policy allows, see
  [Formats read by ImageMagick](../Databox/Renditions.mdx#formats-read-by-imagemagick)).
- It also gives the `@family` built-in attribute (`image` for `animation`, `other` for `unknown`;
  text and EPUB files are always documents) and tells which files a clip may crop or cut. Run
  `bin/console fos:elastica:populate` after changing it, for the `@family` of the existing assets.
  The clients do not read it: their own table (`getFileFamily()` of `@alchemy/ui`) keeps the
  default families.
- An invalid entry or family stops the API and workers at boot.

## Content check

The first bytes of the content (64 KiB) are inspected with libmagic (`Alchemy\StorageBundle\Upload\ContentTypeDetector`):

- **Forbidden formats**, whatever the declared type: HLS playlists (`#EXTM3U`) and ffconcat scripts (`ffconcat version`), even after a BOM or blank lines. ffmpeg would read the files or URLs they list.
- **Families**: the detected type must belong to the family of the declared one: image (including SVG, Photoshop, PostScript), audio/video (one family: libmagic cannot tell an audio-only MP4 or OGG from a video), document (PDF, RTF, text, CSV, Office including its macro-enabled, add-in and binary formats, Works, OpenDocument), or other. A JPEG declared `video/mp4`, or an HTML page declared `image/jpeg`, is refused. A file declared without type or as `application/octet-stream` claims nothing and is not compared.
- **Containers**: libmagic sometimes only knows the container of a format. These detected types are accepted for a more precise declared type: `application/zip` for OOXML, OpenDocument and InDesign packages (`.idml`), the main OOXML type of each application (`…wordprocessingml.document`, `…spreadsheetml.sheet`, `…presentationml.presentation`, given to every OOXML file) for its templates, slideshows, add-ins, macro-enabled documents and binary workbooks (`.dotx`, `.ppsx`, `.docm`, `.xlsb`…), `application/x-ole-storage`, `application/CDFV2` and `application/vnd.ms-office` for legacy Office and Works documents, `text/xml` for SVG, InDesign snippets (`.idms`) and InCopy documents (`.icml`), `application/gzip` for compressed SVG (`.svgz`) and Premiere projects (`.prproj`), `application/pdf` for Illustrator, `application/postscript` for Illustrator files older than CS, `message/rfc822` and `text/plain` (saved by Word) for web archives (`.mht`), `text/plain` for CSV and for JSON (libmagic only recognizes a whole JSON document), `image/tiff` for the camera raw formats built on TIFF (DNG, CR2, NEF, ARW…), `video/x-ms-asf` and `application/vnd.ms-asf` for WMA audio and WMV video (both in the ASF container), and `application/octet-stream` (nothing recognized) for raw HEVC/H.264 streams, for Windows metafiles (`image/emf`, `image/wmf`) and for any declared type outside the image, audio/video and document families (InDesign, After Effects…). When the retained type is still a container and the extension of the file names a format it holds, the type of the extension wins: a `.wma` sent as `video/x-ms-asf` (or without type) becomes `audio/x-ms-wma`, a `.wmv` becomes `video/x-ms-wmv`, a `.docm` sent without type becomes `application/vnd.ms-word.document.macroenabled.12`, an `.indd` sent without type `application/x-indesign`. What libmagic returns for each allowed format is recorded in `ContentTypeDetectorTest`.
- **Allowed types**: the detected type (the declared one when only its container or nothing was recognized) must be allowed for the file name. An SVG named `.jpg` is refused when `image/svg+xml` is not allowed for `.jpg`.

Where it runs:

- Files received by an API (direct uploads, uploader, expose, Phraseanet, imports by URL): a refused file is not stored, the request answers `400`, the job or the message fails with the reason. An accepted file is stored with the type of its content, resolved as for multipart uploads below (a `.wma` is `audio/x-ms-wma`, not its `video/x-ms-asf` container; a databox import by URL keeps the type declared by the client, if any), and its extension follows that type; the type libmagic detected is kept apart (`file.detected_type` in databox) to check a later download of the same file.
- Multipart uploads, when the request using the upload completes it (databox assets, renditions, message attachments, logos, entity images, integrations, imports; uploader assets; expose assets and sub-definitions): the API reads the first bytes of the stored object (ranged `GetObject`). A refused object is deleted with the upload and the request answers `400`. The type of an accepted upload becomes the type of the content (the declared one when only its container or nothing was recognized): the resource gets this type, not the declared one. The object is stored on S3 as `application/octet-stream`, never with the declared type.
- Expose presigned `PUT` URLs (`upload` mode, kept for external clients): the URL binds neither the size nor the content, which are checked once it expired (`CheckPresignedUpload`, 1 hour after the expiry of the URL): the asset or sub-definition gets the real size and the type of the content, or is deleted with its file when the content is refused. Until then, the declared size and type are served. Databox publishes its renditions to Expose as multipart uploads.
- Databox asset source files, whatever their origin (multipart upload, URL, uploader, new version): the [Content Check integration](../Databox/integration/01_integrations.md#content-check-integration-corecontent_check) (`core.content_check`) of the workspace, created with every workspace from the administration, whose job runs during the asset ingest, after the import of the source and before the integrations that declare it in their needs. It stores the detected type on the file (`file.detected_type`). A refused file is marked as such (`file.content_rejected`): its analysis fails with a message giving both types (`Declared type "image/jpeg", content is "text/html"`), the asset is quarantined, its URL is not served, and the job fails, so that none of the integrations needing it (renditions, analyses…) runs. With its `fixMimeType` option, a file declared with a type of another family is checked as if no type was declared and gets the type of its content instead of being refused. Later analyses do not lift the refusal. Bypassing the quarantine (`POST /assets/{id}/quarantine-bypass`, granted by the `bypassQuarantine` capability) does, and the next ingest keeps that decision.

Files already stored before this check are not inspected again; running the asset ingest workflow again checks their content.

Legitimate files declared with a wrong type by a client are refused too.

## Response headers of signed URLs (read)

`Alchemy\StorageBundle\Storage\UrlSigner::getSignedUrl($path, $options)` (and the CloudFront generator) always force `Content-Type`, and `Content-Disposition` when needed, from the MIME type known by the application (`type` option, the one stored in the database, never the one stored on the object):

| Known type                                                            | `inline: true` requested               | Otherwise                                         |
|-----------------------------------------------------------------------|----------------------------------------|---------------------------------------------------|
| `image/*` except `image/svg+xml` and `image/svg+xml-compressed`, `video/*`, `audio/*`, `application/pdf` | `Content-Type: <type>`, displayed inline | `Content-Type: <type>`, `attachment`              |
| anything else: SVG, HTML, XML, text, unknown or missing type          | `application/octet-stream`, `attachment` | `application/octet-stream`, `attachment`          |

`download: true` always produces an attachment. The list lives in `Alchemy\StorageBundle\Storage\InlineContentTypePolicy`.

Consequence: SVG, HTML, text… originals and renditions are downloaded instead of being displayed by the browser. Image renditions of such files (thumbnails, previews) are still displayed.

With S3/MinIO, the headers are the `response-content-type` and `response-content-disposition` overrides of the presigned `GetObject` request: they are part of the signature and cannot be removed from the URL. For CloudFront, see [CloudFront](./02_cloudfront.md#forced-response-headers).

## Recommendations

These settings live in the infrastructure, outside Phrasea:

- **Serve the storage on its own registrable domain** (e.g. `phrasea-files.com` for an application on `phrasea.com`), not on a subdomain of the applications (the default `minio.${PHRASEA_DOMAIN}`): a file served by mistake would then share neither cookies nor same-site status with the applications.
- **Add security headers** on the responses of the storage or of its CDN:
  - `X-Content-Type-Options: nosniff`, so that browsers do not guess a type other than the forced one;
  - `Content-Security-Policy: sandbox; default-src 'none'`, so that a document opened from the storage can neither run scripts nor load anything. Images, videos and PDF opened directly are not affected; if an application displays files in an `<iframe>` or `<object>` (PDF viewer), check it still works before enabling it.
