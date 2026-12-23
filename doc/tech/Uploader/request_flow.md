---
title: Request Flow
---

# Request Flow

An upload goes through three stages: the files are sent to the storage, the batch is committed, then the destination reads the files and acknowledges them. The destination is notified of the commit (push mode), or lists the commits itself (pull mode).

## Upload

1. The client creates a multipart upload per file (`POST /uploads`): the API answers the part size and the presigned URLs of the parts.
2. The browser sends the parts straight to S3, several at a time; the API never receives the content.
3. Once a file is sent, `POST /assets` (with the `uploadId` and the `ETag` of each part) completes the upload. The API checks the size and the content of the stored object, then records the asset. A file can also be sent in the request itself (`multipart/form-data`, `file` field), within `UPLOAD_MAX_FILE_SIZE`.
4. Once every file is recorded and the form is valid, `POST /commit` (`target`, `files`, `formData`) stores the commit right away, and queues the notification of the target.

The client sends the files while the user fills in the form. See [API reference](./api.md#commits) for the checks of the commit.

An import from a URL (`POST /downloads`) skips the first three steps: the worker downloads the file, then commits it alone (see [API reference](./api.md#imports-from-a-url)).

## Notification of the target

In push mode, the worker (`App\Consumer\Handler\AssetConsumerNotifyHandler`) sends:

```http
POST {targetUrl}
Authorization: {authorizationScheme} {authorizationKey}
Content-Type: application/json

{
    "assets": ["<asset id>", "<asset id>"],
    "publisher": "<user id of the sender>",
    "commit_id": "<commit id>",
    "token": "<token of the commit>",
    "base_url": "<UPLOADER_API_URL>"
}
```

- The scheme defaults to `ApiKey`. For a commit sent through an upload link, the publisher is the creator of the link.
- No request is sent when the target has no URL (pull mode) or when its key is `avoid`.
- The destination answers a 2xx within 60 seconds. Any other outcome is a delivery error: see [Delivery errors](#delivery-errors).
- Nothing is sent to a disabled target, nor for an acknowledged commit: the commits of a disabled target wait until it is enabled again.
- The request reaches the private network only for the origins of `DATABOX_API_URL` and `UPLOADER_TARGET_PRIVATE_ORIGINS`; to these origins, it does not follow redirections. See [Targets on the private network](./02_setup.md#targets-on-the-private-network).
- The notification is queued once per commit (`Commit::$notifyDispatchedAt`, `CommitNotifier::notifyOnce`): a retried `POST /commit` does not notify the target again, unless the first notification could not be queued. An admin can send it again with the "trigger again" action of the Commits (`CommitNotifier::notifyAgain`).

### Delivery errors

Every error is recorded (`App\Entity\TargetDeliveryError`: target, commit, status, message, first 2 000 characters of the answer, attempt) by `App\Consumer\TargetDeliveryReporter`, and listed in the admin (Uploads > Delivery errors). The authorization key is never recorded. What happens next depends on the error:

| Error | Examples | What happens |
|---|---|---|
| **Not retryable**: the target refuses the request | `3xx`, `4xx` (`401`, `403`, `404`…) except `408`, `425` and `429` | Not sent again, no failed message. Counts towards disabling the target. The owner of the target is notified at once (`target:delivery_rejected`). |
| **Retryable**: the same request may pass later | `5xx`, `408`, `425`, `429`, network error, timeout, target on a private network that is not allowed | The message fails and the worker retries it. Once the retries are exhausted, it is kept with the failed messages of the admin and the owner is notified (`target:delivery_failed`, grouped in one email when several commits fail). Does not count towards disabling the target. |

- **Disabling**: a target that refuses 3 commits in a row (`TargetDeliveryReporter::MAX_CONSECUTIVE_ERRORS`) is disabled, and the third notification says so. Uploads to it are then refused. A commit the target accepts resets the count, as does a change of its URL, authorization key or authorization scheme. The count is kept in SQL (`TargetRepository`), several workers sending commits at once.
- **Owner**: the user notified (email and in-app) is the `ownerId` of the target, its creator unless changed. A target without owner is disabled the same way, but nobody is notified. The notifications give the status of the answer only, never the URL of the target nor the body of the answer.
- **Sending again**: a commit that was not delivered has its `notifyDispatchedAt` set back to null. Enabling the target again, or changing the URL, authorization key or authorization scheme of an enabled target, sends every such commit, the oldest first (`App\Listener\Doctrine\TargetListener`, `ResendPendingCommits`). If the target still refuses them, it is disabled again after 3 errors and the others keep waiting.
- A commit whose retries were exhausted while the target stays unchanged is not sent again by itself: retry its failed message, or use "trigger again".
- The errors are deleted after 90 days (`app:target:purge-delivery-errors`, run every day by the scheduler).

## Reading and acknowledging

The `token` of the notification is the credential of the destination for this commit only: `Authorization: AssetToken <token>`, on `base_url`.

- `GET /commits/{id}`: the commit, with its files (`assets`), its form data (`formData`), the language of the form (`formLocale`) and the sender (`userId`).
- `GET /assets/{id}`: a file, with its name, type, size and `url`, a signed URL of the storage valid for `UPLOADER_REQUEST_SIGNATURE_TTL` seconds. The content is read from this URL.
- `POST /assets/{id}/ack`: acknowledges one file. Acknowledging the last file of a commit acknowledges the commit.
- `POST /commits/{id}/ack`: acknowledges the commit and all its files at once.

The acknowledgements are processed by the worker. Once a commit is acknowledged, its sender is notified if they asked for it ("Notify me when done"), and its files are deleted (see [Retention and cleanup](./configuration.md#retention-and-cleanup)).

### Databox

Databox receives the notification on the `incoming-commit` URL of its Uploader integration, checks the key, then reads the commit. Each file is ingested by the `incoming-uploader-file` workflow, which downloads it, creates the asset and acknowledges the file.

```mermaid
sequenceDiagram
    actor User
    participant Client as Uploader client
    participant S3 as Storage (S3)
    participant API as Uploader API
    participant Worker as Uploader worker
    participant Databox as Databox API

    User->>Client: Select the files, fill in the form
    loop For each file
        Client->>API: POST /uploads
        API-->>Client: part size, part URLs
        Client->>S3: PUT each part
        Client->>API: POST /assets (uploadId, parts)
        API->>S3: complete the upload, check the content
        API-->>Client: asset
    end
    Client->>API: POST /commit (target, files, formData)
    API-->>Client: true
    API->>Worker: notify the target
    Worker->>Databox: POST /integrations/uploader/{integrationId}/incoming-commit (ApiKey)
    Databox-->>Worker: 200
    Databox->>API: GET /commits/{id} (AssetToken)
    API-->>Databox: files, form data, sender
    loop For each file, workflow incoming-uploader-file
        Databox->>API: GET /assets/{id} (AssetToken)
        API-->>Databox: name, type, size, signed url
        Databox->>S3: GET signed url
        Note over Databox: creates the asset as the sender
        Databox->>API: POST /assets/{id}/ack (AssetToken)
    end
    Note over API: the last file acknowledges the commit
```

### Phraseanet

Phraseanet receives the notification on its enqueue endpoint (`OAuth` scheme), then fetches the files with the token of the commit.

```mermaid
sequenceDiagram
    participant Client as Uploader client
    participant API as Uploader API
    participant Worker as Uploader worker
    participant Phraseanet
    participant S3 as Storage (S3)

    Client->>API: POST /commit
    API-->>Client: true
    API->>Worker: notify the target
    Worker->>Phraseanet: POST /api/v1/upload/enqueue/ (OAuth)
    Phraseanet-->>Worker: 200
    loop For each file
        Phraseanet->>API: GET /assets/{id} (AssetToken)
        API-->>Phraseanet: name, type, size, signed url
        Phraseanet->>S3: GET signed url
    end
    Phraseanet->>API: POST /commits/{id}/ack (AssetToken)
```

## Pull mode

A target without URL is never notified. The destination lists its commits with an access token carrying the `commit:list` scope (or of an admin): `GET /commits?target=<target id>&acknowledged=false`, the Pull mode URL shown in the admin plus the `acknowledged` filter. Each commit holds its `token`: the destination then reads and acknowledges its files as in push mode.

```mermaid
sequenceDiagram
    participant Client as Uploader client
    participant API as Uploader API
    participant Destination
    participant S3 as Storage (S3)

    Client->>API: POST /commit (target without URL)
    API-->>Client: true
    Note over API: nothing is pushed
    loop At its own pace
        Destination->>API: GET /commits?target={id}&acknowledged=false (Bearer, commit:list)
        API-->>Destination: unacknowledged commits, with their token
        loop For each file of each commit
            Destination->>API: GET /assets/{id} (AssetToken)
            API-->>Destination: name, type, size, signed url
            Destination->>S3: GET signed url
        end
        Destination->>API: POST /commits/{id}/ack (AssetToken)
    end
```

A commit that is never acknowledged keeps its files until `ASSET_DAYS_RETENTION` days have passed.

---

For more on the uploader setup and configuration, see [Uploader Setup](./02_setup.md) and [Uploader Configuration](./configuration.md).
