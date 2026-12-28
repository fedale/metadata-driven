# Plan: messages between members

Status: **approved** on 2026-12-28 with every recommended choice, less the images (see decision 13).
Phase 1 merged on 2026-12-28, branch `messaging_conversations` (see "Phase 1 as delivered"). Phase 2 merged on
2026-12-28, branch `messaging_reactions` (see "Phase 2 as delivered"). Phase 3 merged on 2026-12-28, branch
`messaging_references` (see "Phase 3 as delivered"). Phase 4 merged on 2026-12-28, branch `messaging_api`
(see "Phase 4 as delivered"). Phase 5 merged on 2026-12-28, branch `messaging_realtime`
(see "Phase 5 as delivered"). Phase 6 merged on 2026-12-28, branch `messaging_workflows`
(see "Phase 6 as delivered").

Asked on 2026-12-28: members of a workspace write to each other, with replies, reactions, an editor with
emoji, images attached to a message, references to real objects, views, workflows and records with `@`, all
of it callable from the API. The user took the recommended choices of the first proposal (decisions 1 to 5), then
approved the others, and took the images out: files of any type may come later, with a system of their own.

## Decisions

| # | Question | Choice |
|---|---|---|
| 1 | Queue | Redis, already behind Messenger. No RabbitMQ |
| 2 | Conversations | Between two members, and groups, from the first phase |
| 3 | Portal users | Not in this plan: members only |
| 4 | Who reads a conversation | Its participants only, no admin and no super admin, as for the notifications |
| 5 | Comments on a record | Later, as a third kind of conversation (see "Not in this plan") |
| 6 | Someone added to a group | Reads the whole history; the form says so before adding |
| 7 | Who may use messages | A new permission, `messages.use`, given to roles like `assistant.use` |
| 8 | Edit and delete | One's own messages, at any time. "Edited" is shown, earlier texts are not kept |
| 9 | How long messages are kept | Until deleted: no expiry |
| 10 | Bell and email | At once for a mention; for the rest, only if still unread after 5 minutes |
| 11 | Personal tokens and applications | They reach messages only if allowed explicitly |
| 12 | Emoji | A list of our own (about 150), no JavaScript library |
| 13 | Images | Not in this plan (the user, 2026-12-28): perhaps later, as part of a way to attach files of any type |

**Why Redis.** It already carries the workflows, imports and emails, with the worker, the retries and the
failed queue in place. RabbitMQ would add a server to run and back up. It would earn its place with other
systems reading the same queue, complex routing or very high volumes. Moving there later means another DSN
and `symfony/amqp-messenger`; the handlers would not change.

**What the queue does not do.** A message is written to PostgreSQL within the request. With the worker
stopped, messages are still sent and read; only the bell and the emails wait.

## What the user sees

- **An icon in the top bar**, next to the bell, with the number of unread messages. Shown to those holding
  `messages.use`.
- **`/messages`**: the conversations on the left, the latest first; the open one on the right. On a phone,
  one or the other.
- **New conversation**: one member or more. Choosing one member opens the conversation already held with
  them, if there is one. A group has a name.
- **A message** has a text. Its menu: reply, react, copy link, edit, delete.
- **A reply** quotes the start of the message it answers and leads to it. There are no separate threads.
- **A deleted message** leaves "Message deleted" in its place; its text and reactions are gone.
- **A group**: any participant adds members or leaves; whoever made it also renames it and removes others.
  If they leave or their account goes, that passes to the participant of longest standing.

### The editor

A text area writing Markdown: bold, italic, lists, code, links. Enter sends, Shift+Enter starts a line. It
works without JavaScript too, less the two aids:

- **Emoji**: a button opens the list. The system's own emoji keyboard works as well.
- **`@`**: opens the menu of references.

### References with `@`

| Kind | Name shown to | Leads to |
|---|---|---|
| Member | Every participant | Nothing; it notifies them |
| Object | Those who may read its records | `/o/<object>` |
| Grid view | The same | `/o/<object>/grid/<view>` |
| Record | Those whose read scope includes it | The record's page |
| Dashboard | Those who may open it | `/d/<name>` |
| Workflow | Those with `admin.workflows`, or its run permission | Its admin page, for the first only |

Members and records are found differently: only the conversation's participants are offered, while a record
takes two steps, its object first, then a search in it. A search across every object would cost a query
each.

The text stores `@[record:<object id>:<record id>]`: **the kind and the ids, never the name**. The name is
worked out for each reader when the page is made. So a rename shows at once, and naming a record tells
nothing to someone who may not read it: they see "Not available to you". The same is shown for something
deleted, so the two can't be told apart. A form view or a form is not a reference of its own: it has no
page without its object.

## Data

Three tables in `core`, in one migration, each with `workspace_id`, its trigger, and row-level security, as
`core.notification`. They join `WorkspaceScope::TABLES` and the reset's list in `WorkspaceProvisioner`.

| Table | Columns, besides `id` and `workspace_id` |
|---|---|
| `conversation` | `kind` (`direct`, `group`), `name`, `direct_key`, `owner_id`, `last_position`, `revision`, `created_at`, `last_message_at` |
| `conversation_participant` | `conversation_id`, `user_id`, `joined_at`, `last_read_position`, `notified_position` |
| `message` | `conversation_id`, `author_id`, `position`, `revision`, `reply_to_id`, `body`, `created_at`, `edited_at`, `deleted_at` |
| `message_reaction` | `message_id`, `user_id`, `emoji`; unique together |

- **Members are named by the id of their account**, not by email: a change of email needs no listener.
- **`direct_key`**, the two ids in order, is unique in the workspace: two people opening the conversation at
  the same moment get the same one.
- **`position`** counts a conversation's messages, given while its row is locked. Unread is
  `last_position - last_read_position`, with no count over the messages. Sending marks the conversation read.
- **`revision`** grows with every change (sent, edited, deleted, reacted), and a message keeps the one of its
  last change. An open page asks for "what changed since revision N", and gets edits and reactions too.
- **A deleted account**: `author_id` becomes null ("Deleted account"), its participations and reactions go.
- **A member removed from the workspace** reads nothing more, as they can't sign in to it. Their messages
  stay, and they find the conversations again if they are added back.

## Code

A module `Messaging` with the usual layers. It uses the contracts of User, Access and Notification,
and knows neither records nor dashboards nor workflows.

- **References** go through a port in its `Contract`, `ReferenceProviderInterface`, tagged like the blocks'
  `BlockProviderInterface`: search, and names and addresses for a list of ids **in one call**, so that a page
  of messages asks once per kind. Record, Dashboard and Workflow each implement it; Record's rests on
  `RecordLookupInterface`, already limited to the reader's scope. `deptrac.modules.yaml` allows them
  `MessagingContract`.
- **Every read and write goes through one check**, "is a participant", in the application layer: pages and
  API alike. A conversation of others is a 404, as an unknown one.
- **Markdown** through `league/commonmark`: raw HTML escaped, unsafe links refused, `![]()` shown as text (a
  remote image would tell its server who reads the message). Links elsewhere are allowed, with
  `rel="noopener nofollow"`: people wrote them, unlike the assistant's.
- **Reactions**: the server accepts the emoji of the list only.
- **Limits**: 5,000 characters a message, 50 participants a group, 30 messages a minute per member (a rate
  limiter, shared by pages and API).
- **Worker mode**: a memo of names or participants implements `ResetInterface`, with a case in
  `WorkerModeTest`: here a leak would show private messages.

### Notifications

After the message is saved, a `NotifyUnread` message goes to the `async` transport, with the workspace and
message ids only, never the text:

- **a mention**: handled at once;
- **anything else**: delayed by 5 minutes, and dropped if the conversation was read meanwhile.

The handler calls `NotifierInterface::notify()`: the bell, and the email for those who chose it. A member
gets one per conversation until they read it (`notified_position`), however many messages come in. It says
who wrote and in which conversation, in the reader's language, and leaves the text out: an email outlives a
deleted message, and leaves the workspace.

## API

| Method and path | What it does |
|---|---|
| `GET /api/v1/conversations` | One's own, the latest first, with the unread count |
| `POST /api/v1/conversations` | Open one, or make a group |
| `GET`, `PATCH /api/v1/conversations/<id>` | Read it; rename a group |
| `POST`, `DELETE /api/v1/conversations/<id>/participants[/<user>]` | Add; remove or leave |
| `GET /api/v1/conversations/<id>/messages` | By page, or `?since=<revision>` |
| `POST /api/v1/conversations/<id>/messages` | Send |
| `POST /api/v1/conversations/<id>/read` | Mark read up to a position |
| `PATCH`, `DELETE /api/v1/messages/<id>` | Edit, delete one's own |
| `PUT`, `DELETE /api/v1/messages/<id>/reactions/<emoji>` | React, take it back |

A message gives its `body` as written, and `references`: each with its kind, ids, and the name and address
for this reader, null when not available to them.

**Who may call it.** Someone who is a person, holding `messages.use`:

- **A workspace key** acts as a role, not as a person: 403.
- **A personal token** needs a new choice on its form, "Messages too", off by default. The tokens that exist
  were made to read records, and must not open private messages overnight.
- **An application** needs one of two new scopes, `messages:read` and `messages:write`. `ApiTokenScope` today
  asks `records:write` for any write: it must ask the scope of the path instead.
- **A portal's application**: 403.

`OpenApiDocument` belongs to the Record module: it needs a port for other modules to add their paths.

## Real time

Until phase 5, an open conversation asks for changes every 10 seconds, and the icon's count every minute, as
the bell; neither while the tab is hidden.

Phase 5 adds **Mercure**. Its hub is already a module of the FrankenPHP image (checked in the running
stack), so production gets no new container. Development uses the hub container that the Flex recipe of
`symfony/mercure-bundle` adds.

- **What is pushed is a signal**, "conversation X is at revision N", never a text. The page then asks the
  application, which checks the participant again. An old subscription gives nothing away.
- **One private topic per member and workspace**, its JWT in a cookie made for that topic: joining a
  conversation needs no new subscription. Anonymous subscribers are refused.
- **It is published by the request, after the response** (`kernel.terminate`), not by the queue: a long import
  holding the worker would hold the chat. A failure is logged, and the periodic check covers it.
- **With the hub connected** the periodic check slows to one a minute. Without one (`MERCURE_URL` empty) all
  works as before.
- **The bell** uses the same topic, closing the "Not yet" of notifications.md.
- **To settle in this phase**: an address inside the Docker network for `worker` to publish to (today's
  internal listener, 8081, answers within its own container only), and the cookie on workspaces with a
  domain of their own.

## Phases

One branch each, with its tests, its docs, the texts in English and Italian and this plan updated; the
user's review before the next one.

| # | Branch | What it brings | Migration |
|---|---|---|---|
| 1 | `messaging_conversations` | The module, permission, conversations and groups, text messages in Markdown, replies, edit and delete, unread, the page and icon, bell and email | Three tables |
| 2 | `messaging_reactions` | The emoji list, reactions | `message_reaction` |
| 3 | `messaging_references` | `@`: the port, its providers, the menu. Mentions notify at once | None |
| 4 | `messaging_api` | The endpoints, the token's choice, the scopes, OpenAPI | The token's choice |
| 5 | `messaging_realtime` | Mercure, for the messages and the bell | None |
| 6 | `messaging_workflows` | A workflow step that sends a message, MCP tools | `core.message.workflow` |

After phase 1 it can already be used; phases 4 and 5 don't depend on each other. The top bar is also being
changed by the [blocks plan](blocks-plan.md): merge its open branch before starting phase 1.

### Tests that matter most

- A conversation and a message of others answer 404 to a member, an admin and a super admin, on the
  pages and on the API; and so across workspaces.
- A reference shows its name to who may read it, and the same words to who may not and for a deleted one.
- Two requests opening the same direct conversation make one; two sending together get two positions.
- Ten unread messages make one notification; a conversation read in time makes none.
- A key, a portal's application, and a token or application without the choice are refused.
- HTML, `javascript:` links and remote images in a text do nothing.

### Docs

A new `docs/messages.md`; `docs/README.md`, `access.md` (the permission, deleting an account), `api.md`,
`notifications.md`, `workspaces.md` (what a reset erases), `glossary.md` and `architecture.md`; in phase 5
`deployment.md` and `getting-started.md`.

## Phase 1 as delivered

As planned, but for:

- **Three tables**: `message_reaction` comes with the reactions, in phase 2, with a migration of its own.
- **No `owner_id`**: who manages a group is its participant of longest standing who may still sign in, worked out
  when asked. Nothing is handed over when they go.
- **A conversation starts with a message**, asked by the form: there are no empty ones.
- **Someone added to a group** has its last message unread, so the icon and the bell tell them of it.
- **Whom one may write to** is whoever holds `messages.use`: they see each other's names, which the sharing of
  dashboards avoids. The email shows only to tell two of the same name apart.
- **An edit bumps the replies** to the message too: an open page shows the quote of a message deleted as such.
- **The list on the left** is renewed when the open conversation changes; another one's messages show in the icon
  within the minute.
- **`X-Sec-Purpose: prefetch`**: a page Turbo fetches ahead does not mark a conversation read.

## Phase 2 as delivered

As planned, but for:

- **No names and no search** in the emoji list: seven groups under a heading. Screen readers name an emoji by themselves.
- **A reaction tells nobody**: neither the icon nor the bell. An open page shows it within ten seconds.
- **Without JavaScript** the six at hand work; the whole list needs it.
- The list is on the page of a conversation, not on the forms that start one or edit a message.

## Phase 3 as delivered

As planned, but for:

- **The text area shows names**, not tokens: a hidden field says what each stands for, and the server puts the tokens in when
  the form comes back. Editing turns them into names again; what the writer may no longer see stays a token.
- **Only participants can be mentioned**, checked when a message is sent or edited: a token written by hand names nobody else.
- **30 references a message** at most.
- **A mention is told of each message**, even with an earlier one still unread; the notice of the unread then does not repeat it.
- **Members' own dashboards** can be named too, seen by those they are shared with.
- The menu is on the page of a conversation and on the form that edits a message, not on the form that starts one.

## Phase 4 as delivered

As planned, but for:

- **`GET /api/v1/conversations/members`**, not planned: whom one may write to, since `to` takes ids.
- **A conversation starts with a message** here too: `POST /conversations` needs a `body`.
- **Reading over the API marks nothing read**: `POST …/read` does, so a script that watches hides nothing from its member.
- **`?since=`** gives the changes by revision, `limit` at a time, those of one revision never split.
- **The messages' scopes imply nothing on the records**, nor the other way round. With them alone the records, the MCP server
  and the names of what a message names are refused; before, any token of an application read the records.
- **They are not suggested** by the 401's challenge nor by the MCP server's metadata: claude.ai asks for every scope suggested.
- **The port of the OpenAPI document** is `OpenApiPathsInterface`, in `Shared/Api`: neither Record nor Messaging knows the other.

## Phase 5 as delivered

As planned, but for:

- **The image had no hub any more**: rebuilding FrankenPHP for DuckDNS had left Mercure out. The `Dockerfile` puts it back.
- **`symfony/mercure` without its bundle**, whose recipe writes in `.env` and brings a development container. Development
  has no hub: its pages ask as before.
- **The two points left open**: the hub listens on port 8082 of the web server's container, where `worker` publishes, and
  each host of the application passes the browsers on to it. So the cookie belongs to the workspace's own host, a domain
  of its own included.
- **The key** comes from `APP_SECRET` unless given: an installation gets real time with an update.
- **The cookie is made when a page connects** (`GET /realtime`), not on every page.
- **The list on the left** follows at once too, not only the open conversation.
- **Reading in one tab** lowers the count of the others within the minute, not at once.

Checked on the production image with two browsers: a message showed in 0.1 s, a mention lit the bell in 1.8 s through the
worker, a member listening to another's topic did not get the other's notification, and with the hub out of reach messages were sent
in 0.3 s and showed within about a minute. Not checked there: a workspace's own domain.

## Phase 6 as delivered

Two choices were the user's (2026-12-28):

- **A workflow writes in the name of whoever activated it**, with "sent by the workflow X" next to the time: no sender of the
  application's own, so the answers reach a person. They need `messages.use`, and to be in the group written to, on activation and at
  each run.
- **The assistant in the application only sends**, after the member's yes: what the others wrote is not sent to its model.

The rest:

- **`send_message`** takes `to` (roles, members: one conversation each) or `group`, a `text` and a `link`. The values of a
  record are written as text: they add no format and no mention. A bare address still becomes a link, showing itself.
- **Four MCP tools**: `list_message_recipients`, `list_conversations`, `read_conversation`, `send_message`. They take what the API
  takes, a token with the messages or the scopes; nothing suggests these scopes to claude.ai, as in phase 4.
- **Members and groups by name** in the tools, so that who allows a message reads whom it goes to.
- **No limit a minute** for the workflows' messages, which have those of the runs.

## Not in this plan

- **Comments on a record**: a kind `record`, its readers those of the record instead of a list of
  participants. It is why the participant check is in one place.
- Files and images in a message (decision 13): `metadata:files:gc` will keep them by itself, given a foreign key to
  `core.file`.
- Portal users; a search in the messages; separate threads; "is typing", presence
  and who has read; an admin's export for legal requests; end-to-end encryption (who runs the server can
  read the database, as for the records).
