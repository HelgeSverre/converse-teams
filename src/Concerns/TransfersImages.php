<?php

declare(strict_types=1);

namespace HelgeSverre\ConverseTeams\Concerns;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

/** @see https://learn.microsoft.com/microsoftteams/platform/bots/how-to/agents-inline-images */
trait TransfersImages
{
    /** @var array<int, string> */
    protected const array SERVICE_HOSTS = [
        'smba.trafficmanager.net',
        'smba.infra.gcc.teams.microsoft.com',
        'smba.infra.gov.teams.microsoft.us',
        'smba.infra.dod.teams.microsoft.us',
    ];

    protected const string IMAGE_PATH = '~/v3/attachments/([\w.-]+)/views/original$~i';

    protected const string IMAGE_FALLBACK_TYPE = 'image/png';

    /** @var array<int, string> */
    protected const array IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif'];

    protected const int MAX_IMAGE_BYTES = 1048576;

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $url = (string) $attachment->url();

        if ($this->imageId($url) === null) {
            throw new AttachmentException('Refusing to download a Teams attachment from an untrusted host.');
        }

        return $this->downloader()->fetch($url, ['Authorization' => 'Bearer '.$this->accessToken()], $maxBytes, $timeout);
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        if ($attachment->type() !== AttachmentType::Image) {
            throw new AttachmentException('Teams bots can only send images with a client secret. Sending files needs a certificate credential.');
        }

        return $this->forThread($thread, function () use ($thread, $attachment, $caption): SentMessage {
            $result = $this->api('POST', $thread, $this->activitiesPath($thread), [
                ...($caption === null ? ['type' => 'message'] : $this->activity($caption instanceof Card ? $caption->fallbackText() : $caption)),
                'attachments' => [[
                    'contentType' => $attachment->mediaType(),
                    'contentUrl' => $this->imageUrl($attachment),
                    'name' => $attachment->label(),
                ]],
            ]);

            return new SentMessage($thread, (string) ($result['id'] ?? ''), $result);
        });
    }

    protected function imageUrl(Attachment $attachment): string
    {
        if (! $attachment->hasContents() && ! $attachment->isStored()) {
            return Str::startsWith((string) $attachment->url(), 'https://')
                ? (string) $attachment->url()
                : throw new AttachmentException('Teams needs image bytes or a public HTTPS image URL.');
        }

        if (! in_array($attachment->mediaType(), static::IMAGE_TYPES, true)) {
            throw new AttachmentException("Teams cannot display [{$attachment->mediaType()}] images. Send a PNG, JPEG or GIF.");
        }

        $contents = $attachment->contents();

        if (strlen($contents) > static::MAX_IMAGE_BYTES) {
            throw new AttachmentTooLargeException('Teams images sent as bytes are limited to 1 MB. Send a public HTTPS image URL instead.');
        }

        return 'data:'.$attachment->mediaType().';base64,'.base64_encode($contents);
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return Collection<int, Attachment>
     */
    protected function attachments(array $activity): Collection
    {
        return collect((array) ($activity['attachments'] ?? []))
            ->filter(fn (mixed $attachment): bool => is_array($attachment)
                && Str::startsWith((string) ($attachment['contentType'] ?? ''), 'image/')
                && $this->imageId((string) ($attachment['contentUrl'] ?? '')) !== null)
            ->map(fn (array $attachment): Attachment => new Attachment(
                type: AttachmentType::Image,
                mimeType: Str::contains((string) $attachment['contentType'], '*') ? static::IMAGE_FALLBACK_TYPE : (string) $attachment['contentType'],
                name: isset($attachment['name']) ? (string) $attachment['name'] : null,
                id: $this->imageId((string) $attachment['contentUrl']),
                url: (string) $attachment['contentUrl'],
            ))
            ->values();
    }

    protected function imageId(string $url): ?string
    {
        $hosts = [...static::SERVICE_HOSTS, (string) parse_url($this->defaultServiceUrl(), PHP_URL_HOST)];

        if (! $this->downloader()->trusted($url, $hosts)) {
            return null;
        }

        return preg_match(static::IMAGE_PATH, (string) parse_url($url, PHP_URL_PATH), $match) === 1 ? $match[1] : null;
    }
}
