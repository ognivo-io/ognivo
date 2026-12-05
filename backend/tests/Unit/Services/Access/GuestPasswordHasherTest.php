<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Access;

use App\Services\Access\GuestPasswordHasher;
use InvalidArgumentException;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class GuestPasswordHasherTest extends TestCase
{
    private GuestPasswordHasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hasher = new GuestPasswordHasher;
    }

    public function test_generates_20_char_unambiguous_url_safe_plaintext_by_default(): void
    {
        $generated = [];

        for ($i = 0; $i < 50; $i++) {
            $password = $this->hasher->generatePlaintext();

            $this->assertSame(20, strlen($password));
            $this->assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789_-]{20}$/', $password);
            $this->assertDoesNotMatchRegularExpression('/[0O1lI+\/=]/', $password);

            $generated[] = $password;
        }

        $this->assertCount(50, array_unique($generated));
        $this->assertSame(32, strlen($this->hasher->generatePlaintext(32)));
    }

    public function test_rejects_invalid_plaintext_length(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->hasher->generatePlaintext(0);
    }

    public function test_hashes_and_verifies_sha512_crypt_with_configured_and_explicit_rounds(): void
    {
        $plaintext = $this->hasher->generatePlaintext();
        $hashA = $this->hasher->hash($plaintext);
        $hashB = $this->hasher->hash($plaintext);

        $this->assertStringStartsWith('$6$rounds=100000$', $hashA);
        $this->assertGreaterThanOrEqual(100, strlen($hashA));
        $this->assertMatchesRegularExpression('/^\$6\$rounds=100000\$[A-Za-z0-9.\/]{16}\$[A-Za-z0-9.\/]{86}$/', $hashA);
        $this->assertNotSame($hashA, $hashB);

        $this->assertTrue($this->hasher->verify($plaintext, $hashA));
        $this->assertTrue($this->hasher->verify($plaintext, $hashB));
        $this->assertFalse($this->hasher->verify('WrongPasswordValue99', $hashA));
        $this->assertFalse($this->hasher->verify('', $hashA));
        $this->assertFalse($this->hasher->verify($plaintext, ''));
        $this->assertFalse($this->hasher->verify($plaintext, '*0'));

        config(['provisioning.password_hash_rounds' => 500]);
        $clampedLow = $this->hasher->hash($plaintext);
        $this->assertStringStartsWith('$6$rounds=1000$', $clampedLow);

        config(['provisioning.password_hash_rounds' => 100000]);
        $customRoundsHash = $this->hasher->hash($plaintext, 10000);
        $this->assertStringStartsWith('$6$rounds=10000$', $customRoundsHash);
        $this->assertTrue($this->hasher->verify($plaintext, $customRoundsHash));
    }

    public function test_rejects_empty_plaintext_and_invalid_rounds(): void
    {
        try {
            $this->hasher->hash('');
            $this->fail('Expected InvalidArgumentException for empty plaintext.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->hasher->hash('ValidSecretPass23', 500);
    }

    public function test_does_not_leak_plaintext_or_hash_across_sinks(): void
    {
        $harness = SecretLeakHarness::capture();

        try {
            $plaintext = $this->hasher->generatePlaintext();
            $hash = $this->hasher->hash($plaintext);

            $this->assertTrue($this->hasher->verify($plaintext, $hash));
            $this->assertFalse($this->hasher->verify('DifferentPass234', $hash));

            $harness->assertNoSecretLeaks([$plaintext, $hash]);
        } finally {
            $harness->cleanup();
        }
    }
}
