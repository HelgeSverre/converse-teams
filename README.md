# Microsoft Teams driver for Laravel Converse

[![Latest Version on Packagist](https://img.shields.io/packagist/v/helgesverre/converse-teams.svg)](https://packagist.org/packages/helgesverre/converse-teams)
[![Tests](https://github.com/HelgeSverre/converse-teams/actions/workflows/tests.yml/badge.svg)](https://github.com/HelgeSverre/converse-teams/actions/workflows/tests.yml)
[![License](https://img.shields.io/packagist/l/helgesverre/converse-teams.svg)](LICENSE.md)

Run your [Laravel Converse](https://github.com/laravel/converse) bots in Microsoft Teams. The same bot class that answers in Slack and Telegram answers in Teams personal chats, group chats and channels.

```php
Converse::bot('support', SupportBot::class)->connection('slack', 'teams');
```

The driver talks to Teams over plain HTTP and needs no Microsoft SDK.

> [!WARNING]
> This driver was built from Microsoft's documentation and the Teams SDK source and has not yet run against a live Teams tenant. See [Unverified behavior](#unverified-behavior) before relying on it.

## Requirements

- PHP 8.4+
- Laravel Converse 1.0+
- A Microsoft 365 tenant where you can upload custom apps

## Installation

```bash
composer require helgesverre/converse-teams
```

The package registers a `teams` driver and a `teams` connection. Nothing needs publishing.

## Creating the Teams bot

1. Open **Tools → Bot management** in the [Teams Developer Portal](https://dev.teams.microsoft.com/tools) and create a bot.
2. Set its endpoint address to `https://your-app.com/converse/{bot}/teams`, where `{bot}` is the name you gave `Converse::bot()`.
3. Add a client secret.
4. Run the setup command and paste the bot ID, tenant ID and secret:

```bash
php artisan converse:setup teams
```

Setup checks the credentials against Microsoft and writes them to `.env`:

```dotenv
TEAMS_APP_ID=
TEAMS_APP_SECRET=
TEAMS_TENANT_ID=
```

5. Add the bot to an app in the Developer Portal and install the app in Teams.

## Usage

Bind a bot to the connection in `routes/bot.php`:

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('support', SupportBot::class)->connection('teams');
```

Everything below is the standard Converse API.

### Messages

```php
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Markdown;

class SupportBot implements HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send(Markdown::make("**Got it.** Looking into `{$message->text()}`."));
    }
}
```

The bot's own @mention is removed from `$message->text()`. Markdown is sent in Teams' extended Markdown mode, so tables, fenced code and task lists render.

### Cards and buttons

```php
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;

$thread->send(
    Card::make('Deploy to production?')->add(Actions::make(
        Button::make('deploy')->withLabel('Deploy')->withValue('v2.4.0')->primary(),
        Button::make('cancel')->withLabel('Cancel')->danger(),
    )),
);
```

```php
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Contracts\HandlesActions;

public function handleAction(Action $action): void
{
    if ($action->actionId() === 'deploy') {
        $action->thread()->send("Deploying {$action->value()}…");
    }
}
```

Cards render as Adaptive Cards. To send one you built yourself:

```php
Card::make('Fallback text')->withRaw('teams', $adaptiveCard);
```

### Private replies

```php
$thread->sendEphemeral('Only you can see this.', $message->user());
```

In channels and group chats this is a Teams targeted message. In a personal chat it is an ordinary message.

### Commands

List your command names on the connection in `config/converse.php`:

```php
'connections' => [
    'teams' => [
        'commands' => ['summarize'],
    ],
],
```

A message that starts with `summarize` or `/summarize` then reaches `handleCommand()` instead of your message handlers. To have Teams suggest the command when someone types `/`, declare it in the [app manifest](#app-manifest).

### Reactions

```php
use Laravel\Converse\Enums\Emoji;

$thread->addReaction($message->id(), Emoji::Eyes);
$thread->addReaction($message->id(), '1f389_partypopper');
```

Every `Emoji` case maps to a Teams reaction. Any ID from Microsoft's [reactions reference](https://learn.microsoft.com/microsoftteams/platform/agents-in-teams/teams-reactions-reference) also works as a string.

### Images

Images that people paste into a message arrive as attachments, and Converse downloads them for your bot:

```php
$message->attachments()->first()?->contents();
```

To send one:

```php
use Laravel\Converse\Attachment;

$thread->sendAttachment(Attachment::fromPath(storage_path('charts/weekly.png')), 'This week');
$thread->sendAttachment(Attachment::fromUrl('https://example.com/weekly.png', 'weekly.png', 'image/png'));
```

Teams shows PNG, JPEG and GIF up to 1024×1024 pixels. Image bytes are limited to 1 MB; send a public HTTPS URL for anything larger.

Documents are not supported. Microsoft requires a certificate credential for file transfers and rejects client secrets, which is what this driver authenticates with.

### Users and channels

```php
$thread->getUser($message->user());                // name and sign-in name
Converse::connection('teams')->getChannel($id);    // channel name
Converse::connection('teams')->findChannel('Engineering/Releases');
```

These need no extra permissions. The bot can look up users who have written in a conversation it is part of, and channels in teams it has received an activity from. `findChannel()` takes a channel name, or `Team/Channel` when several teams share one.

### Starting a conversation

```php
Converse::directMessage('teams', $user->id())->send('Your export is ready.');
```

The app must already be installed for that user.

## How Teams maps to Converse

| Teams | Converse thread |
| --- | --- |
| Personal chat | The chat, as a direct message |
| Group chat | The chat |
| Channel post and its replies | One thread per post |

| Converse feature | Supported |
| --- | --- |
| Messages, mentions, edits, deletes | Yes |
| Markdown, cards, buttons, selects | Yes |
| Reactions, in and out | Yes |
| Ephemeral messages | Yes |
| Typing status | Yes |
| Commands | Yes |
| Open a direct message | Yes |
| Images, in and out | Yes |
| Get a user, get and find a channel | Yes |
| Message history, find a user by name | With [Microsoft Graph](#microsoft-graph) |
| Documents and other files | No |

## Configuration

Set any of these under `converse.connections.teams`:

| Key | Default | |
| --- | --- | --- |
| `app_id` | `TEAMS_APP_ID` | The bot's app ID |
| `app_secret` | `TEAMS_APP_SECRET` | Client secret |
| `tenant_id` | `TEAMS_TENANT_ID` | Activities from any other tenant are rejected. Empty accepts every tenant |
| `service_url` | `https://smba.trafficmanager.net/teams` | Used until Teams has sent the bot an activity for a conversation. GCC and sovereign clouds use a different host |
| `graph` | `TEAMS_GRAPH`, off | Read message history and find users through Microsoft Graph |
| `commands` | `[]` | Command names, without the slash |

### App manifest

Private replies and slash commands are switched on in the `bots` section of the Teams app manifest:

```json
{
    "bots": [
        {
            "botId": "{{TEAMS_APP_ID}}",
            "scopes": ["personal", "team", "groupChat"],
            "supportsTargetedMessages": true,
            "commandLists": [
                {
                    "scopes": ["personal", "team", "groupChat"],
                    "triggers": ["slash"],
                    "commands": [{ "title": "summarize", "description": "Summarize the conversation" }]
                }
            ]
        }
    ]
}
```

In channels and group chats Teams only delivers messages that @mention the bot. To receive every message, add the `ChannelMessage.Read.Group` and `ChatMessage.Read.Chat` resource-specific permissions to the manifest.

### Microsoft Graph

Teams bots cannot read past messages or search the directory through the bot API. With `TEAMS_GRAPH=true` the driver uses Microsoft Graph for both:

| Feature | Permission on the app | Granted by |
| --- | --- | --- |
| Channel history | `ChannelMessage.Read.Group` | The manifest, when the app is installed in a team |
| Group chat history | `ChatMessage.Read.Chat` | The manifest, when the app is installed in a chat |
| Personal chat history | `Chat.Read.All` | An administrator |
| Find a user by email or name | `User.Read.All` | An administrator |

The first two are resource-specific permissions and go in the manifest:

```json
{
    "webApplicationInfo": { "id": "{{TEAMS_APP_ID}}", "resource": "https://RscBasedStoreApp" },
    "authorization": {
        "permissions": {
            "resourceSpecific": [
                { "name": "ChannelMessage.Read.Group", "type": "Application" },
                { "name": "ChatMessage.Read.Chat", "type": "Application" }
            ]
        }
    }
}
```

While `graph` is off, Converse reads history from the messages it has stored itself. Once it is on, a missing permission fails the call.

Users in Graph history carry their Entra object ID unless they have already written to the bot, in which case they carry the same ID as in live messages.

## Security

Every request to the webhook is checked before it reaches your bot:

- The bearer token is an RS256 JWT signed by a Bot Connector key that is endorsed for Teams.
- Its issuer is `https://api.botframework.com` and its audience is your app ID.
- It is within its validity period, with five minutes of clock skew.
- Its `serviceurl` claim matches the activity, and the URL is HTTPS. The bot only ever sends its own token to a URL that passed this check.
- The activity comes from your tenant.

Signing keys are cached for 24 hours and refetched when Microsoft rotates them.

If you discover a security issue, please [report it privately](https://github.com/HelgeSverre/converse-teams/security/advisories/new) instead of opening an issue.

## Unverified behavior

These points come from documentation and have not been confirmed against a live tenant:

- The payload Teams sends when a card button is clicked.
- The reaction endpoint. The Teams SDK calls `/reactions/`; a note in Microsoft's docs shows `/reaction/`.
- Whether every activity type carries a tenant ID. Activities without one are rejected while `tenant_id` is set.
- Whether button clicks in channels carry the channel ID that callback buttons rely on.
- How @mentions render. Messages containing one are sent in Teams' default Markdown mode, not extended mode.
- Image download and upload, and how Teams delivers images posted in channels.
- Member and channel lookups: whether the member endpoint accepts a chat ID and an Entra object ID.
- Personal chat history, which only works when Teams sends the chat ID with an activity (a preview field).
- Everything under [Microsoft Graph](#microsoft-graph), including whether a user found there can be messaged by Entra object ID and whether Graph message IDs match the bot API's.

## Testing

```bash
composer test
```

## Changelog

See [CHANGELOG](CHANGELOG.md).

## Credits

- [Helge Sverre](https://github.com/HelgeSverre)

## License

The MIT License (MIT). See [LICENSE](LICENSE.md).
