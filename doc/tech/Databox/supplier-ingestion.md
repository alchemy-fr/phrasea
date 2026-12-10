---
title: 'Supplier deliveries'
---

# Automatic ingestion of supplier deliveries

The assets delivered by the suppliers, on a server (SFTP, FTP, S3) or through the API, are taken
in charge without any manual step: each supplier gets its own integration, whose configuration
holds its server, its folder layout, its field mapping and its default values. The operators
maintain it in the integration form, without code.

## Features

| Feature | Mechanism |
| --- | --- |
| Automatic folder polling | The **Remote inbox** integration (`core.remote_inbox`) polls the incoming folder of the supplier every `pollInterval` minutes (SFTP, FTP or S3), and takes a file once its transfer is complete (unmodified for `stableDelay` seconds, size unchanged since the previous poll). |
| Event-triggered ingestion | The webhook of the **Asset import** integration (`core.asset_import`) and `POST /asset-imports` import the JSON/NDJSON instructions sent by the supplier or its PIM as soon as they arrive (see [Asset import](./import.md)). The S3 events of a bucket are also consumed by the [Databox indexer](./indexer/01_intro.md) (`s3_amqp` locations). |
| Supplier-specific folder structures | One integration per supplier, with its own incoming, processed and failed folders; `pathPatterns` read fields from the path of each file (brand, season, SKU…), `collectionPath` builds the destination collection from them (the tree of the supplier by default). |
| Automatic checksum validation | A checksum per file (`checksum` field of an entry or of a manifest row, `<file>.sha256` / `<file>.md5` sidecar): the file is compared once transferred or downloaded, and a mismatch refuses it (moved to the failed folder for an inbox, quarantined for a URL). `checksum.required` refuses the files without one. |
| Automatic retry of failed transfers | A transfer cut by the server (connection, timeout, S3 5xx) is retried by Messenger up to 3 times; the files of an import which failed or never ended are taken again by the next polls (3 attempts); the `retry-failed` action of the integration (`POST /integrations/{id}/actions/retry-failed`) puts the refused files back in place and takes them again. |
| Error notifications | An import with failed entries, or which failed, is notified once (`asset_import:failed`, email and in-app, digest per workspace) to the owner of the integration and to the addresses of `notify.emails`; an unreachable server is notified to the owner (`user:exception`), and the integration is disabled after 3 errors (re-enabling it clears them). The errors of each entry are listed in the Imports tab, written next to each refused file (`<file>.error.txt`) and next to its manifest (`<manifest>.errors.csv`). |

## One integration per supplier

The operator creates, in the integrations of the workspace, a **Remote inbox** (server
deliveries) or an **Asset import** (API deliveries) per supplier, named after it. Both share the
**import profile**, edited in the integration form:

- `collectionId`, `privacy`: the destination and the privacy of the assets;
- `keyTemplate`: the unique key of the asset, from the fields of the entry (`{sku}-{view}`): a
  file delivered again with the same key is skipped, never imported twice;
- `mapping`: the fields of the supplier written to the fields of the entry (`name`,
  `externalId`, `attributes.<slug>` with an optional locale, `path`…), with an optional
  separator turning a value into a list (keywords);
- `defaults.attributes`: the values of the attributes the supplier does not give;
- `checksum`: the algorithm of a bare digest, and whether a checksum is required;
- `notify.emails`: the addresses told of the failed imports.

A new supplier with the same conventions is set up by **duplicating** the integration of a
similar one, then changing its server and its folders. A change of the profile applies to the
next deliveries.

## Example: SFTP delivery

The supplier ACME delivers by SFTP in `incoming/`:

```
incoming/
├── SS27/
│   ├── manifest.csv
│   ├── AB12_front.jpg
│   ├── AB12_front.jpg.sha256
│   ├── AB12_back.jpg
│   └── AB12_back.jpg.xml
└── misc/
    └── banner.png
```

`manifest.csv` lists the files of the delivery: they are imported together once all of them are
there (the missing ones fail after `manifest.timeout` hours). The manifest goes first, or at the
latest within `stableDelay` seconds of the last file: the files below its folder wait for it while
it is being written, but a file which is stable before its manifest comes is imported alone,
without the fields of the manifest.

```csv
file;sku;Description;Keywords;checksum
AB12_front.jpg;AB12;Front view;summer, linen;
AB12_back.jpg;AB12;Back view;summer, linen;md5:5d41402abc4b2a76b9719d911017c592
```

`AB12_front.jpg.sha256` is the output of `sha256sum`; `AB12_back.jpg.xml` gives fields of its
own, which win over the manifest:

```xml
<asset>
    <Description>Back view, model Lina</Description>
</asset>
```

The configuration of the integration:

```json
{
  "source": {
    "protocol": "sftp",
    "sftp": {"host": "sftp.acme.com", "username": "phrasea", "privateKey": "${ACME_SFTP_KEY}"}
  },
  "incomingDir": "incoming",
  "processedDir": "processed",
  "failedDir": "failed",
  "pathPatterns": ["^(?<season>[^/]+)/(?<sku>[A-Z0-9]+)_(?<view>[a-z]+)\\."],
  "collectionPath": "ACME/{season}",
  "keyTemplate": "acme-{sku}-{view}",
  "mapping": [
    {"field": "Description", "target": "attributes.description", "locale": "en"},
    {"field": "Keywords", "target": "attributes.keywords", "split": ","},
    {"field": "sku", "target": "externalId"}
  ],
  "defaults": {"attributes": [{"attribute": "credit", "value": "ACME"}]},
  "checksum": {"required": true},
  "notify": {"emails": ["dam-team@example.com"]}
}
```

The two pictures become the assets `acme-AB12-front` and `acme-AB12-back` in the collection
`ACME/SS27`, then move with their sidecars and the manifest to `processed/<date>/SS27/`.
`misc/banner.png` has no checksum: refused (`checksum.required`), it is moved to
`failed/<date>/misc/` with `banner.png.error.txt`. The imports, their counts and their errors
are followed in the Imports tab of the workspace.

## Example: API delivery

The PIM of the supplier posts its instructions to the webhook of its **Asset import**
integration, with the same profile:

```bash
curl -X POST "https://api-databox.example.com/integrations/asset-import/<integration ID>/imports" \
  -H "Authorization: ApiKey <security key>" \
  -H "Content-Type: application/x-ndjson" \
  --data-binary $'{"sku": "AB12", "Description": "Front view", "sourceUrl": "https://cdn.acme.com/AB12_front.jpg", "checksum": "sha256:2cf2…9824"}\n'
# 202 {"id": "<import ID>"}
```

The file is downloaded by the ingest workflow and compared with its checksum: a mismatch puts the
asset in [quarantine](./quarantine.md).

## See also

- [Asset import](./import.md): formats, entry, processing, API and webhook;
- [Integrations](./integration/01_integrations.md#remote-inbox-integration-coreremote_inbox):
  the configuration of the Remote inbox;
- [Notifications](./notifications.md);
- [Secrets & variables](./integration/01_integrations.md#secrets--variables): the passwords and
  keys of the servers.
