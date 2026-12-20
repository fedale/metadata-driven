# The assistant on any LLM — plan

Asked on 2026-12-20: the keys of the [assistant in the application](../assistant.md) should not
be tied to the LLM used. Decided the same day (options below, the user's choice in bold):

1. **How**: **(a) our own two adapters behind one DSN**, on stable dependencies; (b) Symfony AI
   (`symfony/ai-platform`, 1.0.0-BETA1 on that day), to be looked at again once it is stable;
   (c) only the neutral variable, Claude alone.
2. **Where the key lives**: **(a) one for the installation**, as before; (b) a default with a
   provider and key per workspace.
3. **The conversations already kept**: **(a) converted by a migration**; (b) deleted.

## What changes

- **One variable**, `ASSISTANT_DSN`, in the vault (`secrets:set`) or `.env.local`, replacing
  `ANTHROPIC_API_KEY` and `app.assistant.model`:
  `<provider>://<key>@<host>[:port][/path]?model=<model>`, `default` for the provider's own
  host, `tls=0` for a server spoken to over plain http (a local one).
  - `anthropic://KEY@default?model=claude-opus-5-5` (the model is optional here: that one);
  - `openai://KEY@default?model=<model>`; `openai://KEY@api.mistral.ai/v1?model=<model>`;
    `openai://@localhost:11434/v1?model=<model>&tls=0` (Ollama).
- **Two adapters** behind the `ChatModel` port (was `ClaudeModel`), chosen by the DSN's scheme:
  - `anthropic`: the Messages API through `anthropic-ai/sdk`, as in phase 4 (streaming, the
    server-side fallback on refusals, the prompt cached, thinking blocks sent back).
  - `openai`: the Chat Completions protocol, streamed, on Symfony's HttpClient (no library):
    OpenAI and the servers speaking it (Mistral, Groq, OpenRouter, Ollama, vLLM, LM Studio,
    Gemini's compatible endpoint). `max_completion_tokens` on OpenAI's own host, `max_tokens`
    elsewhere. A request is never retried by the client (a retry would bill twice).
- **A neutral format of our own** for the conversations (`Conversation`): messages
  `{role: user|assistant, content}`, the content a string or blocks `text {text}`,
  `tool_call {id, name, input}`, `tool_result {call_id, content, is_error}`, and
  `provider {provider, data}`, a block only one provider reads (Claude's thinking, with its
  signature), sent back to it as it came and left out for any other. An adapter turns the
  format into its API's and back; a message left empty is skipped and messages of the same
  role in a row merged. Stop reasons: `end`, `tool_calls`, `max_tokens`, `refusal`.
- **A migration** converting the conversations kept (and their pending calls) to the format.
- **The admin page** names the provider and model in use, or why there is none (no DSN, one not
  understood).
- **The budget** stays in tokens, as each provider counts them (a token costs differently with
  each: the plans' numbers are the installation's to set).

Tests: each adapter against a mocked HTTP client (the requests it sends, streamed answers, tool
calls, usage, refusals, errors), the DSN parsed, the migration's conversion, the loop and the
panel through a scripted model as before.

Not in this plan: a provider and key per workspace; Symfony AI (later, once stable); the
Responses API of OpenAI; images or files in a conversation.

## As delivered

- `ASSISTANT_DSN` (`Infrastructure\Model\AssistantDsn`), the port `Application\ChatModel`
  (`configured()`, `describe()`, `name()`, `reply()`), `ConfiguredChatModel` choosing the adapter;
  `Anthropic\AnthropicChat` (the phase 4 adapter, converting the format) and `OpenAi\OpenAiChat`
  (Chat Completions over HttpClient, its stream read by hand: a reply's calls assembled from
  their pieces, a reply calling tools that ends on `stop` taken as calling them, the usage from
  `stream_options.include_usage`). An unparseable call's arguments become an empty object (the
  tool then says what it misses).
- The format in `Domain\Block`; `Block::forProvider()` leaves other providers' blocks out, skips
  empty messages, merges two of the same role.
- The history's label is the model's name (`ChatModel::name()`), passed to
  `McpCallers::asAssistant()`.
- Migration `Version20261223100000`, run again harmlessly; its conversion is tested
  (`ConversationFormatMigrationTest`; PHPStan scans `migrations/` for it).
- The admin page names the model, or why there is none.

