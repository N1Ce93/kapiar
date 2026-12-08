<?php

namespace App\Services\Monitoring;

use InvalidArgumentException;

class InstagramAccountUrl
{
    /** @return array{username:string,url:string} */
    public static function parse(string $input): array
    {
        $input = trim($input);
        if (preg_match('~^https?://~i', $input)) {
            $parts = parse_url($input);
            if (! is_array($parts) || ! in_array(strtolower($parts['host'] ?? ''), ['instagram.com', 'www.instagram.com'], true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                throw new InvalidArgumentException('Use an Instagram profile URL or @username.');
            }
            $input = trim($parts['path'] ?? '', '/');
        } else {
            $input = ltrim($input, '@');
        }

        $username = strtolower($input);
        if (! preg_match('/^[a-z0-9_](?:[a-z0-9_.]{0,28}[a-z0-9_])?$/D', $username)
            || str_contains($username, '..')
            || in_array($username, ['p', 'reel', 'reels', 'stories', 'explore', 'accounts', 'direct'], true)) {
            throw new InvalidArgumentException('Invalid Instagram username. Supply a profile, not a post or Reel URL.');
        }

        return ['username' => $username, 'url' => 'https://www.instagram.com/'.$username.'/'];
    }
}
