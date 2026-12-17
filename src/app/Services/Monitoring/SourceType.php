<?php

namespace App\Services\Monitoring;

use App\Models\InstagramAccount;
use App\Models\MonitoredSite;
use App\Models\TelegramChannel;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

enum SourceType: string
{
    case Sites = 'sites';
    case Telegram = 'telegram';
    case Instagram = 'instagram';

    public function model(): MonitoredSite|TelegramChannel|InstagramAccount
    {
        return match ($this) {
            self::Sites => new MonitoredSite,
            self::Telegram => new TelegramChannel,
            self::Instagram => new InstagramAccount,
        };
    }

    public function normalize(string $input): string
    {
        if ($this === self::Sites) {
            $url = preg_match('~^(https?)://~i', $input, $match)
                ? strtolower($match[0]).substr($input, strlen($match[0]))
                : 'https://'.$input;
            $base = UrlHelper::normalizeBaseUrl($url);
            if (! filter_var($url, FILTER_VALIDATE_URL) || ! SiteHttp::validUrl($url) || strlen($base) > 255) {
                throw ValidationException::withMessages(['address' => 'Вкажіть адресу публічного сайту, наприклад https://example.com/news/.']);
            }

            return $base;
        }

        try {
            if (preg_match('~^(?:t\.me|(?:www\.)?instagram\.com)/~i', $input)) {
                $input = 'https://'.$input;
            }
            if ($this === self::Instagram) {
                return InstagramAccountUrl::parse($input)['username'];
            }

            $username = TelegramChannelUrl::parse($input)['username'];
            if (strlen($username) > 32 || ! preg_match('/[a-z]/', $username)) {
                throw new InvalidArgumentException;
            }

            return $username;
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['address' => $this === self::Telegram
                ? 'Вкажіть @username або посилання на публічний канал t.me.'
                : 'Вкажіть @username або посилання на профіль Instagram, а не на допис.']);
        }
    }

    public function ensureNew(string $address): void
    {
        $exists = $this === self::Sites
            ? MonitoredSite::whereIn('base_url', [$address, rtrim($address, '/')])->exists()
            : $this->model()->newQuery()->where('username', $address)->exists();
        if ($exists) {
            throw ValidationException::withMessages(['address' => 'Це джерело вже є у списку.']);
        }
    }
}
