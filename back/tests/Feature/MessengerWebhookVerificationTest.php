<?php

namespace Tests\Feature;

use Tests\TestCase;

class MessengerWebhookVerificationTest extends TestCase
{
    private const URI = '/api/webhooks/messenger';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.messenger_webhook.verify_token' => 'test-messenger-key',
            'services.whatsapp_webhook.verify_token' => 'test-whatsapp-key',
        ]);
    }

    public function test_returns_the_challenge_as_plain_text(): void
    {
        $this->get(self::URI . '?hub.mode=subscribe&hub.verify_token=test-messenger-key&hub.challenge=001234')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertContent('001234');
    }

    public function test_rejects_the_whatsapp_token(): void
    {
        $this->get(self::URI . '?hub.mode=subscribe&hub.verify_token=test-whatsapp-key&hub.challenge=123')
            ->assertForbidden();
    }

    public function test_requires_a_challenge(): void
    {
        $this->get(self::URI . '?hub.mode=subscribe&hub.verify_token=test-messenger-key')
            ->assertBadRequest();
    }

    public function test_refuses_verification_when_no_messenger_token_is_configured(): void
    {
        config(['services.messenger_webhook.verify_token' => null]);

        $this->get(self::URI . '?hub.mode=subscribe&hub.verify_token=test-messenger-key&hub.challenge=123')
            ->assertServiceUnavailable();
    }
}
