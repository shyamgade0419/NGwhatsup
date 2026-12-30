<?php

declare(strict_types=1);

namespace OpenWA\Tests;

use OpenWA\WebhookSignature;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase
{
    private const BODY = '{"event":"message.received"}';

    public function testAcceptsTheSignatureOfTheRawBody(): void
    {
        $hex = hash_hmac('sha256', self::BODY, 'secret');

        self::assertTrue(WebhookSignature::verify(self::BODY, 'sha256=' . $hex, 'secret'));
        self::assertTrue(WebhookSignature::verify(self::BODY, 'sha256=' . strtoupper($hex), 'secret'));
    }

    public function testRefusesAnythingElse(): void
    {
        $signature = 'sha256=' . hash_hmac('sha256', self::BODY, 'secret');

        self::assertFalse(WebhookSignature::verify(self::BODY . ' ', $signature, 'secret'));
        self::assertFalse(WebhookSignature::verify(self::BODY, $signature, 'other'));
        self::assertFalse(WebhookSignature::verify(self::BODY, null, 'secret'));
        self::assertFalse(WebhookSignature::verify(self::BODY, substr($signature, 7), 'secret'));
        self::assertFalse(WebhookSignature::verify(self::BODY, $signature . "\n", 'secret'));
        self::assertFalse(WebhookSignature::verify(self::BODY, 'sha256=' . hash_hmac('sha256', self::BODY, ''), ''));
    }
}
