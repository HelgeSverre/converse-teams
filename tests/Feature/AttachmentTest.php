<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;

const TEAMS_IMAGE_URL = 'https://smba.trafficmanager.net/amer/v3/attachments/0-weu-d3-abc/views/original';

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
    $this->chat = new Thread('teams', 'a:chat', directMessage: true);
});

function sentActivity(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/activities'))->first()[0]->data();
}

it('exposes pasted images as attachments', function (): void {
    $payload = payload('personal-message');
    $payload['attachments'] = [
        ['contentType' => 'text/html', 'content' => '<img src="'.TEAMS_IMAGE_URL.'">'],
        ['contentType' => 'image/*', 'contentUrl' => TEAMS_IMAGE_URL],
        ['contentType' => 'image/jpeg', 'contentUrl' => TEAMS_IMAGE_URL, 'name' => 'photo.jpg'],
        ['contentType' => 'image/png', 'contentUrl' => 'https://evil.test/v3/attachments/1/views/original'],
        ['contentType' => 'image/png', 'contentUrl' => 'https://smba.trafficmanager.net/amer/v3/conversations'],
        'broken',
    ];

    [$message] = iterator_to_array($this->driver->events($payload), false);
    [$pasted, $named] = $message->attachments()->all();

    expect($message->attachments())->toHaveCount(2)
        ->and($pasted->type())->toBe(AttachmentType::Image)
        ->and($pasted->mimeType())->toBe('image/png')
        ->and($pasted->id())->toBe('0-weu-d3-abc')
        ->and($pasted->url())->toBe(TEAMS_IMAGE_URL)
        ->and($pasted->name())->toBeNull()
        ->and($named->mimeType())->toBe('image/jpeg')
        ->and($named->name())->toBe('photo.jpg');
});

it('downloads an image with the connector token', function (): void {
    fakeConnector(['smba.trafficmanager.net/amer/v3/attachments/*' => Http::response('PNGDATA')]);

    $contents = $this->driver->downloadAttachment(new Attachment(AttachmentType::Image, url: TEAMS_IMAGE_URL), 1024, 10);

    expect($contents)->toBe('PNGDATA');

    Http::assertSent(fn (Request $request): bool => $request->url() === TEAMS_IMAGE_URL && $request->hasHeader('Authorization', 'Bearer connector-token'));
});

it('refuses to send its token anywhere but the Teams attachment endpoint', function (string $url): void {
    Http::fake();

    $this->driver->downloadAttachment(new Attachment(AttachmentType::Image, url: $url), 1024, 10);
})->with([
    'https://evil.test/v3/attachments/1/views/original',
    'http://smba.trafficmanager.net/amer/v3/attachments/1/views/original',
    'https://smba.trafficmanager.net.evil.test/v3/attachments/1/views/original',
    'https://smba.trafficmanager.net/amer/v3/conversations/a/activities',
    'https://contoso.sharepoint.com/personal/report.pdf',
])->throws(AttachmentException::class, 'untrusted host');

it('sends image bytes as a data URI with a caption', function (): void {
    fakeConnector();

    $sent = $this->driver->sendAttachment($this->chat, Attachment::fromContents('PNGDATA', 'weekly chart.png', 'image/png'), Markdown::make('**Weekly**'));

    expect($sent->id())->toBe('1700000000001')
        ->and(sentActivity())->toBe([
            'type' => 'message',
            'text' => '**Weekly**',
            'textFormat' => 'extendedmarkdown',
            'attachments' => [[
                'contentType' => 'image/png',
                'contentUrl' => 'data:image/png;base64,'.base64_encode('PNGDATA'),
                'name' => 'weekly chart.png',
            ]],
        ]);
});

it('sends a hosted image by its URL', function (): void {
    fakeConnector();

    $this->driver->sendAttachment($this->chat, Attachment::fromUrl('https://contoso.com/charts/weekly.png', 'weekly.png', 'image/png'));

    expect(sentActivity())->toBe([
        'type' => 'message',
        'attachments' => [['contentType' => 'image/png', 'contentUrl' => 'https://contoso.com/charts/weekly.png', 'name' => 'weekly.png']],
    ]);
});

it('captions an image with the fallback text of a card', function (): void {
    fakeConnector();

    $this->driver->sendAttachment($this->chat, Attachment::fromContents('GIF', 'a.gif', 'image/gif'), Card::make('Deploy finished'));

    expect(sentActivity())->toMatchArray(['text' => Card::make('Deploy finished')->fallbackText(), 'textFormat' => 'plain']);
});

it('refuses attachments Teams cannot show', function (Attachment $attachment, string $class, string $message): void {
    fakeConnector();

    expect(fn () => $this->driver->sendAttachment($this->chat, $attachment))->toThrow($class, $message);

    Http::assertNothingSent();
})->with([
    'a document' => [fn (): Attachment => Attachment::fromContents('%PDF', 'report.pdf', 'application/pdf'), AttachmentException::class, 'can only send images'],
    'an unsupported format' => [fn (): Attachment => Attachment::fromContents('RIFF', 'a.webp', 'image/webp'), AttachmentException::class, 'cannot display [image/webp]'],
    'an oversized image' => [fn (): Attachment => Attachment::fromContents(str_repeat('a', 1048577), 'a.png', 'image/png'), AttachmentTooLargeException::class, 'limited to 1 MB'],
    'an insecure URL' => [fn (): Attachment => Attachment::fromUrl('http://contoso.com/a.png', 'a.png', 'image/png'), AttachmentException::class, 'public HTTPS image URL'],
]);
