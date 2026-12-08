<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PrivacyPolicyTest extends TestCase
{
    public function test_policy_is_public_and_does_not_call_external_services(): void
    {
        Http::preventStrayRequests();

        $this->get('/privacy-policy')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertSee('<html lang="uk">', false)
            ->assertSee('Політика конфіденційності')
            ->assertSee('Instagram і Meta')
            ->assertSee('Gmail')
            ->assertSee('Відкликання доступу та видалення даних')
            ->assertSessionMissing('site_access_granted');

        Http::assertNothingSent();
    }

    public function test_policy_displays_configured_owner_and_contact(): void
    {
        config([
            'app.name' => 'News Monitor',
            'privacy.owner' => 'Власник моніторингу',
            'privacy.contact_email' => 'privacy@example.com',
        ]);

        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('News Monitor')
            ->assertSee('Власник моніторингу')
            ->assertSee('href="mailto:privacy@example.com"', false);
    }

    public function test_policy_has_no_fake_contact_when_configuration_is_empty(): void
    {
        config(['privacy.owner' => null, 'privacy.contact_email' => null]);

        $this->get('/privacy-policy')
            ->assertOk()
            ->assertSee('адміністратор цього екземпляра сервісу')
            ->assertSee('зверніться до адміністратора')
            ->assertDontSee('mailto:')
            ->assertDontSee('privacy@example.com');
    }

    public function test_policy_escapes_configured_values(): void
    {
        config([
            'privacy.owner' => '<script>alert("owner")</script>',
            'privacy.contact_email' => 'privacy@example.com" onclick="alert(1)',
        ]);

        $this->get('/privacy-policy')
            ->assertOk()
            ->assertSee('<script>alert("owner")</script>')
            ->assertDontSee('<script>', false)
            ->assertDontSee('" onclick="', false);
    }

    public function test_access_page_links_to_public_policy(): void
    {
        $this->get('/access')
            ->assertOk()
            ->assertSee('href="'.route('privacy-policy').'"', false)
            ->assertSee('Політика конфіденційності');
    }
}
