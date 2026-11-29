# Telegram AI Assistant for WordPress

A WordPress plugin that turns a Telegram bot into a support assistant for a website.
Visitors ask questions in Telegram; the bot finds relevant pages on the site and answers with an LLM — **Claude** (Anthropic API) or any **OpenAI-compatible** API (Groq, Google Gemini, OpenRouter, a local Ollama) — grounded in the site content. The same bot handles subscriptions, a menu managed from wp-admin, and broadcasts delivered through a reliable queue.

> Built as a portfolio project, based on the architecture of a production Telegram bot I developed for a manufacturer's dealer network (subscriptions, admin broadcasts, delivery queue), extended with an LLM layer.

## Features

- **AI answers grounded in your site (RAG without a vector DB).** For each question the plugin extracts keywords, searches posts/pages with `WP_Query`, ranks them, and passes the best matches to the LLM as context. The system prompt forbids inventing facts; the answer ends with links to the source pages.
- **Live chat with a manager (human handoff).** When a question needs a person, the AI adds a hidden tag and the client gets a "Talk to a manager" button (also in the menu and as `/manager`). In a managers supergroup with Topics each client gets a topic: the first manager who writes there takes the client, messages of any type (text, photos, voice, files) go both ways, `/end` or the Close button returns the client to the AI. Without a group, managers get request cards with a "Take" button in their private chat with the bot. Unanswered requests and forgotten chats are handled by cron; the history is on the **Manager chats** tab.
- **Conversation memory.** The last messages of each user (within 24 hours) are sent with the question; `/reset` starts over.
- **Cost and abuse control.** Per-user hourly rate limit, max tokens setting, token usage statistics.
- **Nested menu from wp-admin.** A visual editor on the **Menu** tab: buttons that send text, a link button or files from the media library (PDF catalogs, price lists), and submenus up to 3 levels with a "Back" button. Each button can have a `/command`; commands are pushed to the Telegram "Menu" list with `setMyCommands`. Files are uploaded once and then re-sent by `file_id`. Bot admins get a "Broadcast" button in the main menu.
- **Subscribers.** Stored in a custom table; users who block the bot are unsubscribed automatically.
- **Broadcasts with a delivery queue.**
  - From wp-admin (text) or from Telegram: an admin sends `/broadcast` and then any post (text, photo, video, document). It is copied to every subscriber with `copyMessage`.
  - **"Send to bot" button** for posts (editor sidebar and posts list, post types chosen in settings). Pressing it again removes the previous message from every chat with `deleteMessage` and sends the current version, so subscribers never see outdated copies.
  - **Image and price.** The post goes out as a photo with a caption: featured image, else the first image in the content, else the first product gallery image. For WooCommerce products the caption includes the price (sale price with the old one, "from …" for variable products). The image file is uploaded once (works on a local site too) and the returned `file_id` is reused for every other subscriber; an image Telegram rejects falls back to a text message.
  - **Formatting is kept.** Post HTML is converted to Telegram HTML (`Telegram_Html`): bold, italic, underline, strikethrough, code and links survive, everything else becomes plain text; the excerpt is cut by words on a DOM tree, so a tag is never left open. If Telegram rejects the markup, the message is re-sent as plain text.
  - Delivered by WP-Cron in batches, ~25 msg/s, with retries and exponential backoff, `429 retry_after` handling, and a lock against parallel runs.
- **Secure webhook.** REST endpoint protected with Telegram's `secret_token` header (`hash_equals`), idempotent processing of re-sent updates.
- **Local development without a public URL.** `wp tgai poll` runs the bot with long polling.
- **WP-CLI tools** for the webhook, the queue, and testing the AI from the terminal.

## How it works

```mermaid
flowchart LR
    U[Telegram user] -->|message| TG[Telegram Bot API]
    TG -->|webhook + secret header| WH[REST /wp-json/tgai/v1/webhook]
    WH --> H[Update_Handler]
    H -->|commands, menu| TG
    H -->|free-text question| A[Assistant]
    A --> KB[Knowledge_Base<br/>WP_Query keyword search]
    A --> C[(Conversation history)]
    A -->|system prompt + context + history| LLM[Claude / OpenAI-compatible API]
    LLM --> A --> TG
    H -->|/broadcast| Q[(Delivery queue)]
    CRON[WP-Cron every minute] --> Q -->|batches, retries| TG
```

| Class | Responsibility |
| --- | --- |
| `Webhook_Controller` | REST route, secret header check, always answers 200 |
| `Update_Handler` | Routing: subscriptions, commands, menu, admin broadcast, AI, managers |
| `Menu` | Menu tree: cleaning, per-user navigation, keyboards, commands, sending files |
| `Handoff`, `Tickets` | Live chat with managers: forum topics or private cards, take/close, relaying messages, timeouts |
| `Assistant` | Retrieval + history + prompt + rate limit, friendly fallback on API errors |
| `Knowledge_Base` | Keyword extraction (EN/UK stopwords, simple stemming), ranking, context |
| `Llm_Client` | Anthropic Messages API and OpenAI Chat Completions (Groq, Gemini, OpenRouter, Ollama), role normalisation, token usage |
| `Telegram_Client` | Bot API on the WP HTTP API, long-message splitting, typed errors |
| `Broadcast_Queue` | Queue, batching, backoff, 400/403/429 handling, lock, stored `message_id` for later deletion |
| `Telegram_Html` | Post HTML → safe Telegram HTML subset, word-limited without broken tags |
| `Post_Broadcast` | "Send to bot" button: editor panel, list action, REST endpoint, re-send logic |
| `Subscribers`, `Conversation` | Custom tables via `$wpdb` with prepared queries |
| `Admin`, `Cli`, `Installer` | wp-admin screens, WP-CLI, schema with `dbDelta` |

## Requirements

- WordPress 6.5+, PHP 8.1+
- A Telegram bot token from [@BotFather](https://t.me/BotFather)
- For AI answers, one of:
  - a free [Groq](https://console.groq.com/keys) or [Google AI Studio](https://aistudio.google.com/apikey) key (OpenAI-compatible mode);
  - an Anthropic API key;
  - a local [Ollama](https://ollama.com) — no key at all.
- HTTPS for webhook mode (or `wp tgai poll` locally)

## Installation

1. Copy the `tg-ai-assistant` folder to `wp-content/plugins/` and activate the plugin.
2. **Telegram AI → Settings**: add the bot token, your Telegram ID as admin, pick an AI provider and add its key, and choose which content types the bot can search.
3. **Telegram AI → Status → Set webhook** (on a public HTTPS site), or run `wp tgai poll` locally.
4. Send `/start` to your bot.

Keeping secrets out of the database is recommended:

```php
// wp-config.php
define( 'TGAI_BOT_TOKEN', '123456:ABC...' );
define( 'TGAI_ANTHROPIC_API_KEY', 'sk-ant-...' );  // provider "Anthropic"
define( 'TGAI_OPENAI_API_KEY', 'gsk_...' );        // provider "OpenAI-compatible"
```

| Provider | API base URL | Example model |
|---|---|---|
| Groq (free tier) | `https://api.groq.com/openai/v1` | `openai/gpt-oss-120b` |
| Google Gemini (free tier) | `https://generativelanguage.googleapis.com/v1beta/openai` | a Flash model from the Gemini docs |
| OpenRouter | `https://openrouter.ai/api/v1` | any `:free` model |
| Ollama (local) | `http://localhost:11434/v1` | `qwen2.5:7b` |

Subscribers are listed on **Telegram AI → Subscribers** (search, status filter, CSV export).

## Bot commands

| Command | Who | Action |
| --- | --- | --- |
| `/start` | everyone | Subscribe and show the menu |
| `/help` | everyone | Help |
| `/reset` | everyone | Forget the conversation |
| `/stop` | everyone | Unsubscribe from news |
| `/broadcast` | admins | Next message is sent to all subscribers (`/cancel` to abort). Editing that message later updates it for everyone |
| `/delete` | admins | As a reply to a broadcast message: delete it in every chat (within 48 hours) |
| `/stats` | admins | Subscribers, queue and AI usage |
| `/manager` | everyone | Call a manager |
| `/end` | client, managers | Finish the conversation with a manager |
| `/bindgroup` | admins, in a group | Make this group the managers group |

Any other text is answered by the AI (or with the welcome message if AI is off).

## WP-CLI

```bash
wp tgai poll                  # run locally with long polling (removes the webhook)
wp tgai webhook set|delete|info
wp tgai queue run|status
wp tgai ask "Do you build online stores?"   # shows found pages and the AI answer
```

## Tests

The core logic (message splitting, keyword extraction, role normalisation, update routing, AI flow, queue retries and 403/429 handling) is covered by dependency-free tests with WordPress stubs:

```bash
php tests/run.php
```

Integration tests run against a real WordPress install and a **separate, empty** test database (the WordPress test suite drops every table in it). They cover table creation, the webhook secret check, subscriber storage and webhook update handling. Outgoing HTTP is blocked, so they never call Telegram or the AI API.

```bash
composer install
cp tests/wp-tests-config-sample.php tests/wp-tests-config.php   # set ABSPATH and the test DB
composer test
```

## Extending

Add your own documents to the AI context, e.g. ACF fields or WooCommerce products:

```php
add_filter( 'tgai_knowledge_documents', function ( array $docs, string $question ) {
    $docs[] = [
        'id'    => 0,
        'title' => 'Delivery terms',
        'url'   => home_url( '/delivery/' ),
        'text'  => get_field( 'delivery_terms', 'option' ),
    ];
    return $docs;
}, 10, 2 );
```

Change the text of post messages (e.g. add stock status):

```php
add_filter( 'tgai_post_announcement', function ( string $text, WP_Post $post ) {
    return $text . "\n\n🚚 Free delivery this week";
}, 10, 2 );
```

## Design decisions

- **No vector database.** Keyword search over WordPress content covers small and medium sites with zero infrastructure. The `tgai_knowledge_documents` filter is the place to plug in embeddings later.
- **Queue instead of sending in the request.** A webhook must answer quickly, and Telegram limits bulk sending. Every delivery is a row with its own status, attempts and error, so nothing is lost and failures are visible.
- **Topics for managers.** One topic per client keeps parallel conversations apart without any state in the bot: the topic ID is the routing key. The private-chat mode exists so the feature works right after installation.
- **`copyMessage` for broadcasts.** One code path supports every message type the admin can send.
- **Manual post sending instead of auto-send on publish.** Editors fix typos after publishing; a button with replace-on-resend is safer than an automatic hook. Telegram lets bots delete messages only within 48 hours, so older copies stay and the failure is recorded in the queue.
- **Plain-text answers.** LLM Markdown often breaks Telegram's strict parser, so the model is asked for plain text.

## Roadmap

- Embeddings-based retrieval for large sites
- Streaming answers via message editing
- Album (media group) broadcasts

## License

MIT © Tymur Liutsko
