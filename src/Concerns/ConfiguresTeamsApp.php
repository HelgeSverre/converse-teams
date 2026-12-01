<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams\Concerns;

use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\error;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

trait ConfiguresTeamsApp
{
    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'A Microsoft 365 tenant where you can upload custom apps',
            'A Microsoft Entra app registration with a client secret',
        ];
    }

    public function setup(Setup $setup): void
    {
        callout('Register your Teams bot', [
            Element::numberedList([
                'Open Bot management in the '.Element::link('https://dev.teams.microsoft.com/tools', 'Teams Developer Portal').' and create a bot',
                'Set its endpoint address to `'.$setup->webhookUrl().'`',
                'Add a client secret and paste the values below',
            ]),
        ]);

        while (true) {
            $teams = $this->withConfig([
                'app_id' => $this->askForIdentifier('What is the bot (app) ID?'),
                'tenant_id' => $this->askForIdentifier('What is the tenant ID?'),
                'app_secret' => Str::trim(password(label: 'What is the client secret?', required: true)),
            ]);

            try {
                $teams->accessToken();

                break;
            } catch (DriverException) {
                error('Microsoft rejected these credentials.');
            }
        }

        $setup->writeEnvironment([
            'app_id' => $teams->token('app_id'),
            'app_secret' => $teams->token('app_secret'),
            'tenant_id' => $teams->token('tenant_id'),
        ]);

        $setup->finish('Teams is ready', 'Add the bot to an app in the Developer Portal, install it in Teams and send it a message.');
    }

    protected function askForIdentifier(string $label): string
    {
        return Str::lower(Str::trim(text(
            label: $label,
            placeholder: '00000000-0000-0000-0000-000000000000',
            required: true,
            validate: fn (string $value): ?string => Str::isUuid(Str::trim($value)) ? null : 'This should be a UUID.',
        )));
    }
}
