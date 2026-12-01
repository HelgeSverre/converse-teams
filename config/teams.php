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
    */

    'driver' => 'teams',
    'app_id' => env('TEAMS_APP_ID'),
    'app_secret' => env('TEAMS_APP_SECRET'),
    'tenant_id' => env('TEAMS_TENANT_ID'),
    'service_url' => env('TEAMS_SERVICE_URL', 'https://smba.trafficmanager.net/teams'),
    'commands' => [],

];
