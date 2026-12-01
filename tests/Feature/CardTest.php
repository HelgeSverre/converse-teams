<?php

declare(strict_types=1);

use HelgeSverre\ConverseTeams\AdaptiveCardRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('renders the card envelope with a title and subtitle', function (): void {
    $card = AdaptiveCardRenderer::render(Card::make('Deploy')->withSubtitle('Production'));

    expect($card)->toBe([
        'type' => 'AdaptiveCard',
        '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
        'version' => '1.5',
        'body' => [
            ['type' => 'TextBlock', 'text' => 'Deploy', 'style' => 'heading', 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true],
            ['type' => 'TextBlock', 'text' => 'Production', 'isSubtle' => true, 'wrap' => true],
        ],
    ]);
});

it('renders content elements', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(
        Text::make('Build **passed**'),
        Image::make('https://example.com/a.png', 'Chart'),
        Image::make('https://example.com/b.png'),
        Link::make('Open [logs]', 'https://example.com/logs (1)'),
        Fields::make(Field::make('Branch', 'main'), Field::make('Commit', 'abc123')),
        Section::make(Text::make('Nested')),
    ))['body'];

    expect($body)->toBe([
        ['type' => 'TextBlock', 'text' => 'Build **passed**', 'wrap' => true],
        ['type' => 'Image', 'url' => 'https://example.com/a.png', 'altText' => 'Chart'],
        ['type' => 'Image', 'url' => 'https://example.com/b.png', 'altText' => 'Card image'],
        ['type' => 'TextBlock', 'text' => '[Open (logs)](https://example.com/logs%20%281%29)', 'wrap' => true],
        ['type' => 'FactSet', 'facts' => [['title' => 'Branch', 'value' => 'main'], ['title' => 'Commit', 'value' => 'abc123']]],
        ['type' => 'Container', 'items' => [['type' => 'TextBlock', 'text' => 'Nested', 'wrap' => true]]],
    ]);
});

it('renders a divider as a separator on the next element', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(
        Text::make('Above'),
        Divider::make(),
        Text::make('Below'),
        Divider::make(),
    ))['body'];

    expect($body)->toBe([
        ['type' => 'TextBlock', 'text' => 'Above', 'wrap' => true],
        ['type' => 'TextBlock', 'text' => 'Below', 'wrap' => true, 'separator' => true],
    ]);
});

it('renders tables with a header row and caption', function (): void {
    $cell = fn (string $text): array => ['type' => 'TableCell', 'items' => [['type' => 'TextBlock', 'text' => $text, 'wrap' => true]]];

    $body = AdaptiveCardRenderer::render(Card::make()->add(
        Table::make()->withHeaders(['Name', 'Status'])->row(['api', 'up'])->withCaption('Services'),
    ))['body'];

    expect($body)->toBe([
        ['type' => 'TextBlock', 'text' => 'Services', 'weight' => 'Bolder', 'wrap' => true],
        [
            'type' => 'Table',
            'firstRowAsHeaders' => true,
            'columns' => [['width' => 1], ['width' => 1]],
            'rows' => [
                ['type' => 'TableRow', 'cells' => [$cell('Name'), $cell('Status')]],
                ['type' => 'TableRow', 'cells' => [$cell('api'), $cell('up')]],
            ],
        ],
    ]);
});

it('renders buttons as submit actions carrying their id and value', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->add(Actions::make(
        Button::make('approve')->withLabel('Approve')->withValue('42')->primary(),
        Button::make('reject')->withLabel('Reject')->danger(),
        Button::make('later')->withLabel('Later'),
        LinkButton::make('Docs', 'https://example.com/docs'),
    )))['body'];

    expect($body)->toBe([[
        'type' => 'ActionSet',
        'actions' => [
            ['type' => 'Action.Submit', 'title' => 'Approve', 'data' => ['converse' => ['id' => 'approve', 'value' => '42']], 'style' => 'positive'],
            ['type' => 'Action.Submit', 'title' => 'Reject', 'data' => ['converse' => ['id' => 'reject', 'value' => null]], 'style' => 'destructive'],
            ['type' => 'Action.Submit', 'title' => 'Later', 'data' => ['converse' => ['id' => 'later', 'value' => null]]],
            ['type' => 'Action.OpenUrl', 'title' => 'Docs', 'url' => 'https://example.com/docs'],
        ],
    ]]);
});

it('renders selects as choice sets with a submit action each', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->add(Actions::make(
        Select::make('priority')->withLabel('Priority')->withPlaceholder('Pick one')->option('High', 'high')->option('Low', 'low'),
        RadioSelect::make('size')->option('Small', 's'),
    )))['body'];

    expect($body)->toBe([
        ['type' => 'Input.ChoiceSet', 'id' => 'priority', 'style' => 'compact', 'label' => 'Priority', 'placeholder' => 'Pick one', 'choices' => [['title' => 'High', 'value' => 'high'], ['title' => 'Low', 'value' => 'low']]],
        ['type' => 'Input.ChoiceSet', 'id' => 'size', 'style' => 'expanded', 'choices' => [['title' => 'Small', 'value' => 's']]],
        [
            'type' => 'ActionSet',
            'actions' => [
                ['type' => 'Action.Submit', 'title' => 'Priority', 'data' => ['converse' => ['select' => 'priority']]],
                ['type' => 'Action.Submit', 'title' => 'Submit', 'data' => ['converse' => ['select' => 'size']]],
            ],
        ],
    ]);
});

it('sends a raw Teams payload verbatim', function (): void {
    $raw = ['type' => 'AdaptiveCard', 'version' => '1.6', 'body' => []];

    expect(AdaptiveCardRenderer::render(Card::make('Ignored')->withRaw('teams', $raw)))->toBe($raw);
});

it('swaps callback buttons for registered callback tokens', function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');

    $card = Card::make()->add(Actions::make(Button::make('deploy')->withLabel('Deploy')->withCallbackUrl('https://example.com/callback')));

    $rendered = app(ThreadContext::class)->for(new Thread('teams', 'a:chat'), fn (): array => AdaptiveCardRenderer::render($card));

    expect($rendered['body'][0]['actions'][0]['data']['converse']['value'])->toStartWith(CallbackRegistry::PREFIX);
});

it('rejects cards without content', function (): void {
    AdaptiveCardRenderer::render(Card::make()->add(Divider::make())->withFallback('Fallback'));
})->throws(InvalidCardException::class, 'A Teams card must contain visible content or actions.');

it('rejects cards over the Teams message size limit', function (): void {
    AdaptiveCardRenderer::render(Card::make()->withChildren(...array_fill(0, 30, Text::make(str_repeat('a', 3000)))));
})->throws(InvalidCardException::class, 'Teams card exceeds the 80000 byte message limit.');
