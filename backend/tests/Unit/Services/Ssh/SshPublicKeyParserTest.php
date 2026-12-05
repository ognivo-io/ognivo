<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Ssh;

use App\Services\Ssh\SshPublicKeyParser;
use App\ValueObjects\Ssh\ParsedSshPublicKey;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SshPublicKeyParserTest extends TestCase
{
    private SshPublicKeyParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new SshPublicKeyParser;
    }

    public function test_parses_known_ed25519_key_and_computes_exact_fingerprint(): void
    {
        $raw = '  ssh-ed25519   AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl   deploy@ognivo.example  ';

        $parsed = $this->parser->parse($raw);

        $this->assertInstanceOf(ParsedSshPublicKey::class, $parsed);
        $this->assertSame('ssh-ed25519', $parsed->type);
        $this->assertSame(
            'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl deploy@ognivo.example',
            $parsed->publicKey
        );
        $this->assertSame('SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU', $parsed->fingerprint);
        $this->assertNull($parsed->bits);
    }

    public function test_parses_dynamically_generated_ed25519_key_without_comment(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $publicKeyBytes = sodium_crypto_sign_publickey($keypair);
        $wire = $this->packWireString('ssh-ed25519').$this->packWireString($publicKeyBytes);
        $blob = base64_encode($wire);

        $parsed = $this->parser->parse("ssh-ed25519 {$blob}");

        $this->assertSame('ssh-ed25519', $parsed->type);
        $this->assertSame("ssh-ed25519 {$blob}", $parsed->publicKey);
        $this->assertSame($this->expectedFingerprint($wire), $parsed->fingerprint);
        $this->assertNull($parsed->bits);
    }

    public function test_parses_ecdsa_nistp256_nistp384_and_nistp521_keys(): void
    {
        $curves = [
            ['ecdsa-sha2-nistp256', 'nistp256', 'prime256v1', 32],
            ['ecdsa-sha2-nistp384', 'nistp384', 'secp384r1', 48],
            ['ecdsa-sha2-nistp521', 'nistp521', 'secp521r1', 66],
        ];

        foreach ($curves as [$type, $nistCurve, $opensslCurve, $coordLength]) {
            $wire = $this->generateEcdsaWireKey($type, $nistCurve, $opensslCurve, $coordLength);
            $blob = base64_encode($wire);

            $parsed = $this->parser->parse("{$type} {$blob} ecdsa-user");

            $this->assertSame($type, $parsed->type);
            $this->assertSame("{$type} {$blob} ecdsa-user", $parsed->publicKey);
            $this->assertSame($this->expectedFingerprint($wire), $parsed->fingerprint);
            $this->assertNull($parsed->bits);
        }
    }

    public function test_parses_rsa_3072_and_4096_bit_keys(): void
    {
        foreach ([3072, 4096] as $bits) {
            $wire = $this->generateRsaWireKey($bits);
            $blob = base64_encode($wire);

            $parsed = $this->parser->parse("ssh-rsa {$blob} rsa-{$bits}");

            $this->assertSame('ssh-rsa', $parsed->type);
            $this->assertSame("ssh-rsa {$blob} rsa-{$bits}", $parsed->publicKey);
            $this->assertSame($this->expectedFingerprint($wire), $parsed->fingerprint);
            $this->assertSame($bits, $parsed->bits);
        }
    }

    public function test_rejects_rsa_keys_under_3072_bits(): void
    {
        $wire = $this->generateRsaWireKey(2048);
        $blob = base64_encode($wire);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('3072');

        $this->parser->parse("ssh-rsa {$blob} weak-2048");
    }

    public function test_rejects_ssh_dss_keys(): void
    {
        $wire = $this->packWireString('ssh-dss').$this->packWireString(str_repeat("\x01", 32));
        $blob = base64_encode($wire);

        $this->expectException(InvalidArgumentException::class);

        $this->parser->parse("ssh-dss {$blob} legacy-dsa");
    }

    public function test_rejects_unsupported_ecdsa_curve(): void
    {
        $wire = $this->packWireString('ecdsa-sha2-nistp192')
            .$this->packWireString('nistp192')
            .$this->packWireString("\x04".str_repeat("\x01", 48));
        $blob = base64_encode($wire);

        $this->expectException(InvalidArgumentException::class);

        $this->parser->parse("ecdsa-sha2-nistp192 {$blob}");
    }

    public function test_rejects_empty_and_whitespace_only_input(): void
    {
        foreach (['', '   '] as $input) {
            try {
                $this->parser->parse($input);
                $this->fail('Expected InvalidArgumentException for empty SSH key.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_rejects_private_key_headers(): void
    {
        $samples = [
            "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjE=\n-----END OPENSSH PRIVATE KEY-----",
            '-----BEGIN RSA PRIVATE KEY-----',
            'some-label PRIVATE KEY payload',
        ];

        foreach ($samples as $sample) {
            try {
                $this->parser->parse($sample);
                $this->fail('Expected InvalidArgumentException for private key input.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Private keys', $e->getMessage());
            }
        }
    }

    public function test_rejects_embedded_newlines_and_control_characters(): void
    {
        $valid = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

        $invalidInputs = [
            $valid."\n".$valid,
            $valid."\r\n",
            "ssh-ed25519\tAAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl",
            $valid."\x00",
            $valid." \x1B[31mcomment",
            $valid."\x7F",
        ];

        foreach ($invalidInputs as $input) {
            try {
                $this->parser->parse($input);
                $this->fail('Expected InvalidArgumentException for embedded newline or control character.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_rejects_leading_authorized_keys_options(): void
    {
        $baseKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

        $options = [
            'command="id" '.$baseKey,
            'no-pty '.$baseKey,
            'from="192.0.2.1" '.$baseKey,
        ];

        foreach ($options as $input) {
            try {
                $this->parser->parse($input);
                $this->fail('Expected InvalidArgumentException for leading authorized_keys option.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Unsupported or invalid SSH public key type', $e->getMessage());
            }
        }
    }

    public function test_rejects_corrupted_or_non_canonical_base64(): void
    {
        $invalidInputs = [
            'ssh-ed25519 not-valid-base64!!!',
            'ssh-ed25519 QR==', // non-zero unused trailing bits
            'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJ', // bad length / missing padding
            'ssh-ed25519',
        ];

        foreach ($invalidInputs as $input) {
            try {
                $this->parser->parse($input);
                $this->fail("Expected InvalidArgumentException for corrupted key: {$input}");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_rejects_wire_type_mismatch(): void
    {
        $rsaWire = $this->generateRsaWireKey(3072);
        $rsaBlob = base64_encode($rsaWire);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wire type mismatch');

        $this->parser->parse("ssh-ed25519 {$rsaBlob}");
    }

    public function test_rejects_ecdsa_inner_curve_mismatch(): void
    {
        $wire = $this->packWireString('ecdsa-sha2-nistp256')
            .$this->packWireString('nistp384')
            .$this->packWireString("\x04".str_repeat("\x01", 64));
        $blob = base64_encode($wire);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('curve mismatch');

        $this->parser->parse("ecdsa-sha2-nistp256 {$blob}");
    }

    public function test_rejects_trailing_bytes_and_invalid_wire_lengths(): void
    {
        $validEd25519Wire = base64_decode('AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl', true);
        $this->assertIsString($validEd25519Wire);

        $withTrailingBytes = base64_encode($validEd25519Wire."\x00");
        $wrongEd25519Len = base64_encode($this->packWireString('ssh-ed25519').$this->packWireString(str_repeat("\x01", 31)));
        $truncated = base64_encode(substr($validEd25519Wire, 0, -4));

        foreach ([
            "ssh-ed25519 {$withTrailingBytes}",
            "ssh-ed25519 {$wrongEd25519Len}",
            "ssh-ed25519 {$truncated}",
        ] as $input) {
            try {
                $this->parser->parse($input);
                $this->fail('Expected InvalidArgumentException for malformed wire payload.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    private function generateRsaWireKey(int $bits): string
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($resource);

        $details = openssl_pkey_get_details($resource);
        $this->assertIsArray($details);
        $this->assertArrayHasKey('rsa', $details);

        $exponent = $this->encodeMpint($details['rsa']['e']);
        $modulus = $this->encodeMpint($details['rsa']['n']);

        return $this->packWireString('ssh-rsa')
            .$this->packWireString($exponent)
            .$this->packWireString($modulus);
    }

    private function generateEcdsaWireKey(string $type, string $nistCurve, string $opensslCurve, int $coordLength): string
    {
        $resource = openssl_pkey_new([
            'curve_name' => $opensslCurve,
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $this->assertNotFalse($resource);

        $details = openssl_pkey_get_details($resource);
        $this->assertIsArray($details);
        $this->assertArrayHasKey('ec', $details);

        $x = str_pad($details['ec']['x'], $coordLength, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], $coordLength, "\x00", STR_PAD_LEFT);
        $point = "\x04".$x.$y;

        return $this->packWireString($type)
            .$this->packWireString($nistCurve)
            .$this->packWireString($point);
    }

    private function encodeMpint(string $unsignedBytes): string
    {
        $trimmed = ltrim($unsignedBytes, "\x00");
        if ($trimmed === '') {
            return '';
        }

        if (ord($trimmed[0]) >= 0x80) {
            return "\x00".$trimmed;
        }

        return $trimmed;
    }

    private function packWireString(string $data): string
    {
        return pack('N', strlen($data)).$data;
    }

    private function expectedFingerprint(string $wirePayload): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $wirePayload, true)), '=');
    }
}
