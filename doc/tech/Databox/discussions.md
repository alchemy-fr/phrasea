---
title: 'Discussions'
---

# Discussions

Every asset has a discussion: a thread of messages (`App\Entity\Discussion\Thread`,
`App\Entity\Discussion\Message`) keyed by the asset (`asset:<asset ID>`, the `threadKey` of the
asset) and created by its first message. The client shows it in the **Discussion** tab of the
asset panel; messages may carry attachments (files, [annotations](./annotations.md)) and
mention users.

## Discussion mode of a workspace

Who reads and posts in the discussions of the assets of a workspace depends on its
**discussion mode** (`discussionMode` of the workspace, `App\Entity\Core\DiscussionModeEnum`,
stored in its `config` under `discussion`), set in the workspace settings (client and
administration) or with the MCP tools `create_workspace` / `update_workspace`:

| Mode         | Effect                                                                                       |
| ------------ | -------------------------------------------------------------------------------------------- |
| `disabled`   | No discussion: the tab is hidden and the API refuses to read or post. The messages are kept. |
| `open`       | Default. Every authenticated user who reads an asset reads its discussion and posts in it.   |
| `restricted` | Reading and posting also require the extra permissions below.                                |

Switching from one mode to another deletes nothing: disabling, then enabling the discussions
again brings back the existing threads.

## Permissions

In every mode, reading or posting requires an **authenticated** user who **reads the asset**:
anonymous visitors of a public asset do not see its discussion.

In the `restricted` mode, two [extra permissions](./access-control.md#extra-permissions) are
required on top of it, granted to users or groups on the **workspace**, a **collection**
(inherited by its sub-collections) or the **asset** itself:

| Constant               | Value | Label in the client   | Effect                                           |
| ---------------------- | ----- | --------------------- | ------------------------------------------------ |
| `PERM_DISCUSSION_READ` | 10    | "Read discussions"    | Read the messages, follow the thread in realtime |
| `PERM_DISCUSSION_POST` | 11    | "Post in discussions" | Post messages; requires 10 as well               |

As for the quarantine, the permissions of an asset are looked for on the asset, on its
workspace and on its reference collection (and its parents), not on the other collections
holding it. The owner of the asset, the owner of the workspace and the users granted `OWNER`
on the asset, the workspace or the collection always read and post.

The voters:

- `AssetVoter::DISCUSSION_READ` and `AssetVoter::DISCUSSION_POST` decide for an asset, from the
  mode of its workspace, `READ` on the asset and, in the `restricted` mode, the metadata 10 and
  11 (`AssetContainerVoterInterface::ASSET_DISCUSSION_READ` / `_POST` on the containers);
- `ThreadVoter`: `READ` (list the messages, read one) is `DISCUSSION_READ` on the asset of the
  thread, `EDIT` (post) is `DISCUSSION_POST`;
- `ThreadMessageVoter`: `READ` is `READ` on the thread; `EDIT` and `DELETE` are reserved to the
  author, as long as they may still post in the thread.

The administrators are granted everything by the API (`AdminVoter`), but the capabilities
below follow the mode: a disabled discussion is hidden from them too.

## API

| Endpoint                            | Permission                                                |
| ----------------------------------- | --------------------------------------------------------- |
| `GET /threads/{threadId}/messages`  | `READ` on the thread                                      |
| `GET /messages/{id}`                | `READ` on the message (its thread)                        |
| `POST /messages`                    | `EDIT` on the thread (given by `threadKey` or `threadId`) |
| `PATCH` / `DELETE` `/messages/{id}` | author still allowed to post                              |

`GET /assets/{id}` returns `capabilities.readDiscussion` and `capabilities.postDiscussion`, and
`thread` only to the users who may read the discussion. The client shows the tab when
`readDiscussion` is true, and the message composer when `postDiscussion` is true.

## Notifications

A new message notifies the participants of the thread (its author and the users mentioned in
it), the followers of the asset and of its collections
(`App\Consumer\Handler\Discussion\PostDiscussionMessageHandler`), but only the ones who may
read the discussion **when the notification is sent**, checked with their own permissions
(`App\Service\Notification\UserPermissionChecker`): a mentioned user who may not read it is
neither subscribed nor notified, and a follower who lost that right is no longer notified. See
[Notifications](./notifications.md).

## Realtime

The channel of a thread (`private-thread-{objectKey}.{id}`) is granted to whoever may read the
discussion, the thread existing or not yet (`App\Realtime\EntityChannelAuthorizer`). See
[Realtime](./realtime.md).
