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
**Earlier messages** above them, and gets what is new every ten seconds while you look at it.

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
  texts. A deleted one leaves "Message deleted" in its place, and in the replies quoting it: its text is erased.

Messages have no expiry. A [reset of the workspace](workspaces.md#resetting-a-workspace) deletes them.

## Being told

The icon counts what is unread. What is still unread **five minutes** after it was written also reaches the
[bell](notifications.md), and the email of those who chose it: once for each conversation, until you read it.
It says who wrote and in which group, never what.

## When someone leaves

- **Removed from the workspace, or deactivated**: they read nothing any more. Their messages stay, with their
  name, and they find the conversations again if they come back. With nobody else left to read, a conversation
  can't be written to.
- **[Account deleted](access.md#deleting-your-account)**: their messages stay, by "Deleted account".
  Conversations nobody else was in are deleted.

## Under the hood

| Part | Where |
|---|---|
| The tables | `core.conversation`, `core.conversation_participant`, `core.message` (migration `Version20270109100000`), with row-level security like every table of a workspace; members named by the id of their account |
| Who may read | `Conversations`, in the `Messaging` module: every page goes through it, and it reads a conversation as a participant's |
| Positions, revisions | A conversation counts its messages (`position`) and its changes (`revision`), given while its row is locked. Unread is one subtraction; an open page asks for what changed since its revision, and gets Turbo Streams (`conversation` Stimulus controller) |
| The text | `MessageMarkdown`, on `league/commonmark` |
| Being told | `NotifyUnread`, delayed on the `async` queue with the ids only, handled by `UnreadNotice` through `NotifierInterface`. Without the worker messages are still sent and read; only this waits |

## Not yet

Reactions and an emoji list; naming records, objects, views, dashboards and workflows with `@`; the API; messages shown
as they are sent, over Mercure: see [the plan](internal/messaging-plan.md). Files and images may come later.
