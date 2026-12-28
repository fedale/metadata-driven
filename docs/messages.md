# Messages

The members of a workspace write to each other on `/messages`: between two, or in a group. The icon next
to the bell opens it, with a dot while something is unread.

## Who may use them

The members holding the permission `messages.use`, which an admin gives to roles on the
[roles page](access.md#the-roles-page--adminroles) ("Messages between members"). Without it the icon and
the pages are not there, and nobody can write to you.

Whoever holds it sees the **names** of the others who do, to choose whom to write to; two with the same
name are told apart by their email. In a workspace made before the messages existed, `access:sync` creates
the permission: run it once in each (`workspace:run --all -- access:sync`).

**A conversation is read by its participants only.** No one else can open it, admins and super admins
included: to them it does not exist. Whoever runs the server can read the database, as for the records.

## Conversations

**New** asks for whom to write to, and the first message.

- **One member, no name**: the conversation between you two. There is one for each pair, whoever wrote
  first, so a new message goes to the one you already have.
- **Several members**, or one with a name: a group. It takes 50 members at most.

The list shows the 100 conversations with the latest messages. An open one shows its last 50 messages, with
**Earlier messages** above them. What is new shows as it is written, the list and the icon included, where the
installation has [real time](deployment.md#real-time), as the Docker one does; without it, the open conversation asks every
ten seconds and the icon every minute, while you look at the page. Read in one tab, a message stops counting in the others
within the minute.

### Groups

The number of members, at the top of a group, opens its page.

- Anyone in the group **adds** others. They read all of it, the earlier messages too.
- Anyone **leaves**. The group goes, with its messages, when the last one does.
- Whoever made it also **renames** it and **removes** others. Once they are gone, the member who joined first does.

## Messages

- A message is [Markdown](https://commonmark.org/help/), of 5,000 characters at most: `**bold**`, `*italic*`,
  lists, `` `code` ``, links, tables. HTML shows as text. An image from elsewhere is not loaded, only its
  description shows: its server would learn who read the message. A member sends 30 messages a minute at most.
- **Enter** sends and **Shift+Enter** starts a line; on a touch screen Enter starts a line.
- **Reply** quotes the start of a message, and leads to it.
- **Edit** and **Delete** are for your own messages, at any time. An edited one says so, without its earlier
  texts. A deleted one leaves "Message deleted" in its place, and in the replies quoting it: its text and its reactions are erased.
- **React** answers with an emoji: six at hand, all of them behind **…**. Click one already there to add yours, or to take
  it back; hovering it names who chose it. A reaction counts as nothing unread, and nobody is told of it. 60 a minute at most.
- The **🙂** button puts an emoji in what you write. The list is the application's, of about 160; the keyboard of your device
  writes any other, though not as a reaction.

## Naming things with `@`

Type `@` in a message, or use the **@** button, and go on typing: a menu offers what matches. The arrows move, Enter or
Tab chooses, Escape closes. It works while editing a message too, not on the form that starts a conversation.

| Kind | Whom its name shows to | Where it leads |
|---|---|---|
| Member | Everyone in the conversation, the only ones that can be mentioned | Nowhere: they are [told at once](#being-told) |
| Object | Whoever may read its records | Its records |
| Grid view | The same | The view |
| Record | Whoever may read it, [record policies](access.md) included | Its page |
| Dashboard | Whoever may open it | The dashboard |
| Workflow | Whoever manages the workflows, or may run it | Its admin page, for whoever manages them |

A record is found in two steps: choose its object with **›**, then look for it by name.

**Each reader sees names by their own permissions.** The message keeps what it names, not the name: a thing renamed shows its
new name, and one that a reader may not see shows as "Not available to you", as does one that was deleted. So naming a record tells
nothing about it to who may not read it. What you type by hand, though, is text for everyone.

A message names 30 things at most.

## From a script or an application

The same messages are read and written over the [REST API](api.md#messages), as the member who calls. It takes their
say-so each time: **Messages too** when making a [personal token](api.md#personal-tokens--accountapi-tokens), or the scopes
`messages:read` and `messages:write` when allowing an [application](api.md#scopes). A token or an application allowed for the
records opens no message, and a workspace key never does. The others see a message sent this way like any other.

An assistant connected to the [MCP server](mcp.md#messages) with the same say-so reads and writes them too. The
[assistant in the application](assistant.md) only sends, once you allow the text and whom it goes to: it reads no conversation.

## From a workflow

A [workflow](workflows.md#messages) sends messages with its `send_message` step, in the name of the member who activated
it. Next to its time such a message says "sent by the workflow" and which one. Otherwise it is theirs like any other: they can edit or
delete it, and the answers reach them.

## How long they are kept

Messages have no expiry. A [reset of the workspace](workspaces.md#resetting-a-workspace) deletes them.

## Being told

The icon counts what is unread. What is still unread **five minutes** after it was written also reaches the
[bell](notifications.md), and the email of those who chose it: once for each conversation, until you read it.
It says who wrote and in which group, never what.

A member **mentioned** with `@` is told at once instead, of each message that mentions them, unless they have read it already.

## When someone leaves

- **Removed from the workspace, or deactivated**: they read nothing any more. Their messages stay, with their
  name, and they find the conversations again if they come back. With nobody else left to read, a conversation
  can't be written to.
- **[Account deleted](access.md#deleting-your-account)**: their messages stay, by "Deleted account"; their reactions go.
  Conversations nobody else was in are deleted.

## Under the hood

| Part | Where |
|---|---|
| The tables | `core.conversation`, `core.conversation_participant`, `core.message` (migration `Version20270109100000`), `core.message_reaction` (`Version20270110100000`), with row-level security like every table of a workspace; members named by the id of their account |
| Who may read | `Conversations`, in the `Messaging` module: every page goes through it, and it reads a conversation as a participant's |
| Positions, revisions | A conversation counts its messages (`position`) and its changes (`revision`), given while its row is locked. Unread is one subtraction; an open page asks for what changed since its revision, and gets Turbo Streams (`conversation` Stimulus controller) |
| The text | `MessageMarkdown`, on `league/commonmark` |
| The references | In the text as `@[record:<object id>:<record id>]` (`ReferenceTokens`): ids, never names. `References` asks each module once for a page of messages, through `ReferenceProviderInterface` (tag `app.message_reference`): `ObjectReferences`, `ViewReferences` and `RecordReferences` in Record, `DashboardReferences`, `WorkflowReferences`. In the text area they are names, their tokens in a hidden field (`ReferenceText`, the `reference` Stimulus controller) |
| The API | `Messaging/UI/Api`: `ConversationApiController` and `MessageApiController`, through `Conversations` like the pages; `MessageJson`; `MessagingOpenApi`, their part of the OpenAPI document (`OpenApiPathsInterface`, tag `app.openapi_paths`). `ApiTokenScope` asks the scope by path, `MessagingAccess` checks the caller again |
| The MCP tools | `Messaging/UI/Mcp`, through `Conversations` too; `McpMessages` checks what the connection was given. Those that read are `NotForAssistant` |
| The workflows | `WorkflowMessages` (the contract's `WorkflowMessagesInterface`); `core.message.workflow` keeps the workflow's name (`Version20270112100000`) |
| The emoji | `Emoji`: the list, and what a reaction may be |
| Real time | After each change `Conversations` signals the participants "this conversation is at revision N", never a text (`RealtimeInterface`, see [Real time](architecture.md#real-time)). The open page then asks for what changed, `/messages/list` gives the list again, `/messages/count` the icon's count: each checks the reader as always |
| Being told | `NotifyUnread`, delayed on the `async` queue with the ids only, handled by `UnreadNotice` through `NotifierInterface`. `NotifyMentions`, not delayed, is for who is mentioned. Without the worker messages are still sent and read; only these wait |

## Not yet

Files and images may come later. Who is typing, who is there and who has read are not shown. See
[the plan](internal/messaging-plan.md).
