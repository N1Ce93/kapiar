<?php

namespace Tests\Unit;

use App\Services\Monitoring\InstagramAccountUrl;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class InstagramAccountUrlTest extends TestCase
{
    public function test_normalizes_usernames_and_profile_links(): void
    {
        foreach (['@Inform.ZP', 'inform.zp', 'https://www.instagram.com/Inform.ZP/?igsh=abc', 'https://instagram.com/inform.zp/'] as $input) {
            $this->assertSame(['username' => 'inform.zp', 'url' => 'https://www.instagram.com/inform.zp/'], InstagramAccountUrl::parse($input));
        }
    }

    public function test_rejects_non_profile_urls_and_unsafe_field_expansion(): void
    {
        foreach (['https://evil.com/inform.zp', 'https://instagram.com.evil.com/test', 'https://www.instagram.com/p/ABC/', 'https://instagram.com/reel/ABC', 'test){id}', 'a..b', 'a.', '.abc', '', 'https://user@instagram.com/test', str_repeat('a', 31)] as $input) {
            try {
                InstagramAccountUrl::parse($input);
                $this->fail('Accepted invalid input: '.$input);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
