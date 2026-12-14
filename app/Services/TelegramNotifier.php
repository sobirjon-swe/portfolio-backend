<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers best-effort alerts to the owner's Telegram chat using a bounded
 * synchronous request. Callers save their records before notifying.
 */
class TelegramNotifier
{
    private const API = 'https://api.telegram.org';

    private const TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly ?string $botToken,
        private readonly ?string $chatId,
    ) {}

    /**
     * Whether credentials are present. Absent ones are a valid state — local
     * and CI runs have none — so nothing is logged when they are missing.
     */
    public function isConfigured(): bool
    {
        return filled($this->botToken) && filled($this->chatId);
    }

    /**
     * @param  array<string, string>  $fields  Label => value, rendered as lines.
     */
    public function notify(string $title, array $fields = [], ?string $body = null): bool
    {
        $lines = ['<b>'.self::escape($title).'</b>'];

        foreach ($fields as $label => $value) {
            if ($value === '') {
                continue;
            }

            $lines[] = self::escape($label).': '.self::escape($value);
        }

        if (filled($body)) {
            $lines[] = '';
            $lines[] = self::escape($body);
        }

        return $this->send(implode("\n", $lines));
    }

    public function send(string $text): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->post(self::API."/bot{$this->botToken}/sendMessage", [
                    'chat_id' => $this->chatId,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);

            if (! $response->successful() || $response->json('ok') !== true) {
                Log::warning('Telegram notification rejected', [
                    'status' => $response->status(),
                ]);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Telegram notification failed', ['exception_type' => $e::class]);

            return false;
        }
    }

    /**
     * Escape the three characters Telegram's HTML parse mode reserves. Without
     * this a message containing "<" is rejected as malformed markup.
     */
    private static function escape(string $value): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value);
    }
}
