<?php

namespace App\Modules\Platform\Support;

use App\Modules\Platform\Notifications\AlertMail;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Sends one alert through one channel. Throws when the service refuses (bad token, unknown
 * chat) or cannot be reached, so the caller can report it or show it on the settings page.
 * The training company (is_sample) never sends: the settings page's test says why.
 */
class AlertSender
{
    public function __construct(private TenantContext $context) {}

    public const LINE_PUSH_URL = 'https://api.line.me/v2/bot/message/push';

    public const TELEGRAM_URL = 'https://api.telegram.org/bot%s/sendMessage';

    public const TELEGRAM_PHOTO_URL = 'https://api.telegram.org/bot%s/sendPhoto';

    public const TELEGRAM_ALBUM_URL = 'https://api.telegram.org/bot%s/sendMediaGroup';

    /** Pictures sent with one alert: a LINE push takes 5 messages. */
    public const PHOTOS = 4;

    /**
     * @param  array<string, mixed>  $config  from AlertSettings::channels()
     * @param  list<string>  $photos  public addresses of pictures, sent after the text (so a picture the
     *                                service refuses never keeps the text from arriving); LINE and Telegram fetch them themselves,
     *                                so only https ones are sent there
     */
    public function send(string $channel, array $config, string $title, string $body, ?string $url = null, array $photos = []): void
    {
        if ($this->context->tenant()?->is_sample) {
            throw new RuntimeException(__('alerts.sample_company'));
        }

        $text = trim($title."\n".$body.($url ? "\n".$url : ''));
        $photos = array_slice($photos, 0, self::PHOTOS);
        $fetchable = array_values(array_filter($photos, fn (string $photo) => str_starts_with($photo, 'https://')));

        try {
            match ($channel) {
                'line' => $this->line($config, $text, $fetchable),
                'telegram' => $this->telegram($config, $text, $fetchable),
                'mail' => Notification::route('mail', $config['recipients'])->notifyNow(new AlertMail($title, $body, $url, $photos)),
            };
        } catch (ConnectionException) {
            // Not the exception itself: its message carries the URL, and Telegram's has the bot token in it.
            throw new RuntimeException(__('alerts.unreachable', ['channel' => __("alerts.channels.{$channel}")]));
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $photos
     */
    private function line(array $config, string $text, array $photos): void
    {
        $push = fn (array $messages) => $this->check('LINE', Http::withToken($config['token'])->timeout(10)
            ->post(self::LINE_PUSH_URL, ['to' => $config['to'], 'messages' => $messages]));

        $push([['type' => 'text', 'text' => mb_substr($text, 0, 5000)]]);
        if ($photos !== []) {
            $push(array_map(fn (string $photo) => ['type' => 'image', 'originalContentUrl' => $photo, 'previewImageUrl' => $photo], $photos));
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $photos
     */
    private function telegram(array $config, string $text, array $photos): void
    {
        $this->check('Telegram', Http::timeout(10)->post(sprintf(self::TELEGRAM_URL, $config['token']), [
            'chat_id' => $config['chat_id'],
            'text' => mb_substr($text, 0, 4096),
            'disable_web_page_preview' => true,
        ]));

        // One picture is a photo; two or more an album (sendMediaGroup takes 2-10).
        match (count($photos)) {
            0 => null,
            1 => $this->check('Telegram', Http::timeout(10)->post(sprintf(self::TELEGRAM_PHOTO_URL, $config['token']), [
                'chat_id' => $config['chat_id'], 'photo' => $photos[0],
            ])),
            default => $this->check('Telegram', Http::timeout(10)->post(sprintf(self::TELEGRAM_ALBUM_URL, $config['token']), [
                'chat_id' => $config['chat_id'],
                'media' => array_map(fn (string $photo) => ['type' => 'photo', 'media' => $photo], $photos),
            ])),
        };
    }

    private function check(string $service, Response $response): void
    {
        if ($response->failed()) {
            $message = $response->json('message') ?? $response->json('description') ?? $response->body();
            throw new RuntimeException("{$service} {$response->status()}: ".mb_substr((string) $message, 0, 200));
        }
    }
}
