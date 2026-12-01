<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams\Tests\Fixtures;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMessages;

class MessageHandler implements HandlesMessages
{
    /** @var array<int, Message> */
    public static array $messages = [];

    public function handleMessage(Message $message): void
    {
        static::$messages[] = $message;
    }
}
