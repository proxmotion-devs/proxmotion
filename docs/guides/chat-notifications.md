# Notifications to Telegram and Discord

The panel can write its events, and what administrators do, into one Telegram chat and one
Discord channel ([ADR 0082](../adr/0082-telegram-and-discord.md)). Only Owners set this up, under
*Panel settings → Notifications → Telegram and Discord*. [Türkçe](tr/chat-notifications.md)

Everyone in the chat reads everything sent there, whatever they may see in the panel. Messages hold
names of servers and administrators and error texts, never passwords or tokens. They are stored by
Telegram or Discord.

## Telegram

1. Write to **@BotFather** in Telegram, send `/newbot` and follow it. It answers with the bot's token.
2. Create a group, or open an existing one, and add the bot to it. In a channel the bot has to be an
   administrator.
3. Send any message in the group that starts with `/`, for example `/start`.
4. Open `https://api.telegram.org/bot<token>/getUpdates` in your browser. The number after
   `"chat":{"id":` is the chat ID. Those of groups start with `-`.
5. For a group with topics, `message_thread_id` in the same answer is the topic ID.
6. Enter the token and the chat ID in the panel, choose the events, and save.

## Discord

1. Open the settings of the channel, then *Integrations → Webhooks → New Webhook*.
2. *Copy Webhook URL*, enter it in the panel, choose the events, and save.

Whoever has this address can write to the channel. Delete the webhook in Discord if it gets out.

## What is sent

- **Events:** the same as by email, each once. They are sent even while *Send email notifications* is
  off. Repeated ones wait for *Repeat notifications after*.
- **Activity log:** off, or new entries collected once a minute. *Sign-ins, access, settings and the
  panel itself* leaves out work on servers. Up to 15 entries are listed, the rest are counted.

*Send a test message* shows the answer of the service. When messages do not arrive, *Errors* has an
entry with the last answer:

| Answer | Meaning |
|---|---|
| `HTTP 401` | The bot token is wrong or was revoked |
| `HTTP 400 … chat not found` | The chat ID is wrong, or the bot is not in the chat |
| `HTTP 403` | The bot was removed or may not write there |
| `HTTP 404` | Discord: the webhook was deleted |
| *The service could not be reached* | The panel's server cannot open HTTPS connections to it |
