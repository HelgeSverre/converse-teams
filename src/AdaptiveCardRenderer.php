<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardRenderer;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\ButtonStyle;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Routing\CallbackRegistry;

/**
 * @implements CardRenderer<array<int, array<string, mixed>>>
 * @implements ActionRenderer<array<string, mixed>>
 */
class AdaptiveCardRenderer implements ActionRenderer, CardRenderer
{
    public const string CONTENT_TYPE = 'application/vnd.microsoft.card.adaptive';

    public const string DATA_KEY = 'converse';

    protected const string SCHEMA = 'http://adaptivecards.io/schemas/adaptive-card.json';

    protected const string VERSION = '1.5';

    /** @see https://learn.microsoft.com/microsoftteams/platform/bots/how-to/format-your-bot-messages */
    protected const int MAX_BYTES = 80000;

    /** @return array<string, mixed> */
    public static function render(Card $card): array
    {
        $card = Container::getInstance()->make(CallbackRegistry::class)->prepare($card, 'teams');

        if (array_key_exists('teams', $card->raw())) {
            return $card->raw()['teams'];
        }

        $body = [];

        if ($card->title() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->title(), 'style' => 'heading', 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true];
        }

        if ($card->subtitle() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->subtitle(), 'isSubtle' => true, 'wrap' => true];
        }

        $body = [...$body, ...new static()->elements($card->children())];

        if ($body === []) {
            throw new InvalidCardException('A Teams card must contain visible content or actions.');
        }

        $payload = ['type' => 'AdaptiveCard', '$schema' => static::SCHEMA, 'version' => static::VERSION, 'body' => $body];

        if (strlen((string) json_encode($payload)) > static::MAX_BYTES) {
            throw new InvalidCardException('Teams card exceeds the '.static::MAX_BYTES.' byte message limit.');
        }

        return $payload;
    }

    /** @return array<int, array<string, mixed>> */
    public function renderText(Text $text): array
    {
        return [['type' => 'TextBlock', 'text' => $text->text(), 'wrap' => true]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderImage(Image $image): array
    {
        return [['type' => 'Image', 'url' => $image->url(), 'altText' => $image->alt() ?? 'Card image']];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderDivider(Divider $divider): array
    {
        return [];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderLink(Link $link): array
    {
        return [['type' => 'TextBlock', 'text' => static::link($link->label(), $link->url()), 'wrap' => true]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderFields(Fields $fields): array
    {
        return [[
            'type' => 'FactSet',
            'facts' => $fields->children()->map(fn (Field $field): array => ['title' => $field->label(), 'value' => $field->value()])->values()->all(),
        ]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderTable(Table $table): array
    {
        $rows = $table->rows()->prepend($table->headers())->filter()->values();

        return [
            ...($table->caption() === null ? [] : [['type' => 'TextBlock', 'text' => $table->caption(), 'weight' => 'Bolder', 'wrap' => true]]),
            [
                'type' => 'Table',
                'firstRowAsHeaders' => $table->headers() !== [],
                'columns' => array_fill(0, (int) $rows->max(fn (array $row): int => count($row)), ['width' => 1]),
                'rows' => $rows->map(fn (array $row): array => [
                    'type' => 'TableRow',
                    'cells' => array_map(fn (string $value): array => [
                        'type' => 'TableCell',
                        'items' => [['type' => 'TextBlock', 'text' => $value, 'wrap' => true]],
                    ], array_values($row)),
                ])->all(),
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderSection(Section $section): array
    {
        return [['type' => 'Container', 'items' => $this->elements($section->children())]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderActions(Actions $actions): array
    {
        $elements = $actions->children()->map(fn (ActionElement $action): array => $action->renderWith($this));
        $inputs = $elements->filter(fn (array $element): bool => $element['type'] === 'Input.ChoiceSet')->values();

        return [
            ...$inputs->all(),
            [
                'type' => 'ActionSet',
                'actions' => [
                    ...$elements->reject(fn (array $element): bool => $element['type'] === 'Input.ChoiceSet')->values()->all(),
                    ...$inputs->map(fn (array $input): array => static::submit($input['label'] ?? 'Submit', ['select' => $input['id']]))->all(),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function renderButton(Button $button): array
    {
        return [
            ...static::submit($button->label(), ['id' => $button->id(), 'value' => $button->value()]),
            ...match ($button->style()) {
                ButtonStyle::Primary => ['style' => 'positive'],
                ButtonStyle::Danger => ['style' => 'destructive'],
                ButtonStyle::Default => [],
            },
        ];
    }

    /** @return array<string, mixed> */
    public function renderLinkButton(LinkButton $button): array
    {
        return ['type' => 'Action.OpenUrl', 'title' => $button->label(), 'url' => $button->url()];
    }

    /** @return array<string, mixed> */
    public function renderSelect(Select $select): array
    {
        return $this->choiceSet($select, 'compact');
    }

    /** @return array<string, mixed> */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->choiceSet($select, 'expanded');
    }

    /** @return array<string, mixed> */
    protected function choiceSet(Select $select, string $style): array
    {
        return [
            'type' => 'Input.ChoiceSet',
            'id' => $select->id(),
            'style' => $style,
            ...($select->label() === null ? [] : ['label' => $select->label()]),
            ...($select->placeholder() === null ? [] : ['placeholder' => $select->placeholder()]),
            'choices' => $select->options()->map(fn (Option $option): array => ['title' => $option->label(), 'value' => $option->value()])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected static function submit(string $title, array $data): array
    {
        return ['type' => 'Action.Submit', 'title' => $title, 'data' => [static::DATA_KEY => $data]];
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return array<int, array<string, mixed>>
     */
    protected function elements(Collection $elements): array
    {
        $rendered = [];
        $separate = false;

        foreach ($elements as $element) {
            $blocks = $element->renderWith($this);

            if ($element instanceof Divider) {
                $separate = true;

                continue;
            }

            if ($separate && $blocks !== []) {
                $blocks[0]['separator'] = true;
                $separate = false;
            }

            $rendered = [...$rendered, ...$blocks];
        }

        return $rendered;
    }

    protected static function link(string $label, string $url): string
    {
        return '['.strtr($label, ['[' => '(', ']' => ')']).']('.strtr($url, ['(' => '%28', ')' => '%29', ' ' => '%20']).')';
    }
}
