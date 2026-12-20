# The assistant in the application

A chat panel at the side of every page of a workspace. A member writes to it ("which deals close
this month?", "create the project Apollo", "add a due date to tasks"). It answers with the
workspace's own data and makes the changes asked for. It runs on Claude, through the installation's
key to the Claude API, and uses the same tools as the [MCP server](mcp.md). Those tools are called
inside the application, **as the member who is writing**: it sees what they may see and changes
what they may change, nothing else.

Nothing changes without the member's yes. Before a tool writes a record, runs a workflow or
changes the model, the panel shows what the assistant wants to do and waits for **Allow** or
**Decline**. A tool that only reads runs without asking.

## Setting it up

### The key — on the installation

The assistant calls the Claude API with one key for the whole installation, kept in the secrets
vault:

```bash
symfony console secrets:set ANTHROPIC_API_KEY            # the dev vault
APP_RUNTIME_ENV=prod symfony console secrets:set ANTHROPIC_API_KEY   # production
```

`.env.local` works too (`ANTHROPIC_API_KEY=...`). Without a key the assistant cannot be turned on
anywhere, and the settings page says why. The requests, and the token budgets below, are charged
to the Claude API account that owns the key.

The model and its limits are parameters in `config/services.yaml`:

| Parameter | Default | What it sets |
|---|---|---|
| `app.assistant.model` | `claude-opus-5-5` | The Claude model. Its thinking is adaptive (the model's default) and a refusal goes to the API's server-side fallback model (`fallbacks: "default"`) |
| `app.assistant.max_tokens` | `16000` | The longest reply to one request |
| `app.assistant.max_steps` | `25` | Requests to the model for one message of the member: a long chain of tool calls stops there and says so |
| `app.assistant.conversations_per_member` | `50` | Conversations kept per member and workspace, the oldest deleted beyond that |

### Several servers — `LOCK_DSN`

Only one answer runs at a time in a conversation: a second message sent while the first is being
answered gets a 409. This uses [symfony/lock](https://symfony.com/doc/current/lock.html) with
`LOCK_DSN`, which defaults to `flock` (files under `var/`). That is enough on one server. With
several web servers, point it at a store they share, such as the database
(`LOCK_DSN=postgresql+advisory://...`) or Redis.

### Turning it on — `/admin/settings/assistant`

**The assistant is off** in every workspace until an admin turns it on: **Settings → Assistant**
in the admin's sidebar (`/admin/settings/assistant`, permission `admin.settings`). The same page
shows the tokens used this month against the plan's budget.

Then give `assistant.use` ("Talk to the assistant of the application") to the roles that should
have it, on the roles page. Turned on, a button in the top bar opens the panel for the members
holding it. Others see no button, and the panel's addresses answer them 403 (404 while the
assistant is off).

`assistant.use` is a base permission, created by `access:sync`. A workspace made before the
assistant existed gets it at the next `symfony console access:sync`.

## Using it

The panel stays open from page to page. It keeps the conversation that was open, and the list
above it holds the member's other conversations. **New conversation** starts afresh. The bin
deletes the conversation shown.

The reply is shown as it is written. Each tool the assistant calls is listed under it with its
state: running, done, failed, declined. When it wants to change something, the panel lists every
call of that reply: what it does, its arguments, and **replaces or deletes** for the calls that do.
**Allow** runs them all. **Decline** runs none, and the assistant is told so. Writing a new message
instead declines them as well.

Replies are formatted (bold, lists, tables, links). Links lead to the workspace only: a page of
its own (a record, a list) is a link, and an address anywhere else is shown as plain text, its
address in a tooltip. An image is shown as its description and never loaded. Text the assistant
read in a record could otherwise make it write an image or a link whose address sends data to
another site: an image would send it on its own, a link at a click.

What a tool may do is what the member may do. An object they may not read is not listed. A field
restricted to them is not in the answers. A write they may not make fails, and the assistant reads
why. The tools that change the model (an object, a field, a form, a view, the navigation, a role,
a draft package) need `admin.metadata` (`admin.roles` for roles), as on the admin pages. See
[the tools](mcp.md#the-tools).

### In a record's history

A record the assistant writes is the member's change, made through the assistant. Its
[history](history.md) says "by the assistant `Claude`, in the application" (path `assistant`, its
reference the conversation), with the member as author.

## The month's budget — `config/packages/plans.yaml`

Each plan gives a workspace a number of tokens a month, `assistant_tokens_per_month`:

```yaml
parameters:
    app.plans:
        starter:
            assistant_tokens_per_month: 2000000
        business:
            assistant_tokens_per_month: 20000000
        unlimited:
            assistant_tokens_per_month: ~        # no limit
```

See [Plans](workspaces.md#plans) for choosing a workspace's plan.

Every token of every request counts: the input, the input read from or written to the cache, and
the output (thinking included). The count is per workspace and calendar month, shared by all its
members. Once the budget is used up, the assistant says so and answers again next month. A
request already sent finishes, so the count can go a little past the budget.

## Conversations and privacy

A conversation belongs to the member who started it, in that workspace. No one else can list,
read or delete it, admins included. It is kept in `core.assistant_conversation`: the messages
as sent to the Claude API, with the tools' results, which can hold record data. Deleting an
account deletes its conversations in every workspace. A [workspace reset](workspaces.md) keeps
the conversations and the month's usage (`core.assistant_usage`).

What a member writes, and what the tools read for them, is sent to Anthropic's Claude API under
the installation's API agreement. Turn the assistant on only where that suits the workspace's
data.

## When something goes wrong

The panel shows a notice instead of a reply in these cases:

- **the Claude API is busy** (rate limit, overloaded): try again in a moment;
- **the key is refused**: the installation's key is wrong or revoked;
- **the assistant declined to answer**: the model refused, and its server-side fallback did not
  answer either. Nothing of that reply is kept;
- **the reply was cut off** (`max_tokens`): the tool calls it held did not run;
- **too many steps for one message**: tell it how to go on;
- **the month's budget is used up**.

A tool's result longer than 100 KB is cut before it goes to the model.
