<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Field-level encryption using AES-256-GCM.
 *
 * Used for: 2FA secrets, any sensitive column that must be
 * readable by the application but encrypted at rest.
 *
 * NOT for passwords — those use password_hash() / password_verify().
 *
 * Key must be 32 bytes (256 bits). Pass hex-encoded in config:
 *   ENCRYPTION_KEY=<64 hex chars>
 */
final class Encrypter
{
    private const ALGO = 'aes-256-gcm';
    private const TAG_LENGTH = 16;

    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== 32) {
            throw new \InvalidArgumentException('Encryption key must be exactly 32 bytes');
        }
    }

    public function encrypt(string $plaintext): string
    {
        $iv         = random_bytes(12); // 96-bit IV for GCM
        $tag        = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::ALGO,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed');
        }

        // Encode: iv (12) + tag (16) + ciphertext, base64
        return base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $ciphertext): string
    {
        $raw = base64_decode($ciphertext, true);
        if ($raw === false || strlen($raw) < 28) {
            throw new \RuntimeException('Invalid ciphertext');
        }

        $iv         = substr($raw, 0, 12);
        $tag        = substr($raw, 12, 16);
        $data       = substr($raw, 28);

        $plaintext  = openssl_decrypt(
            $data,
            self::ALGO,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            throw new \RuntimeException('Decryption failed — data may be tampered');
        }

        return $plaintext;
    }
}
