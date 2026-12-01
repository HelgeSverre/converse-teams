<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Microsoft Teams Connection
    |--------------------------------------------------------------------------
    |
    | These values come from the Microsoft Entra app registration behind your
    | Teams bot. The service URL is only used for messages the bot starts on
    | its own, before Teams has told it which regional endpoint to talk to.
    |
    | Message history and finding users by name read Microsoft Graph, which
    | needs extra permissions on the app. They stay off until you enable it.
    |
    */

    'driver' => 'teams',
    'app_id' => env('TEAMS_APP_ID'),
    'app_secret' => env('TEAMS_APP_SECRET'),
    'tenant_id' => env('TEAMS_TENANT_ID'),
    'service_url' => env('TEAMS_SERVICE_URL', 'https://smba.trafficmanager.net/teams'),
    'graph' => env('TEAMS_GRAPH', false),
    'commands' => [],

];
