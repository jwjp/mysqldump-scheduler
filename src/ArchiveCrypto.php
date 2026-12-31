<?php

declare(strict_types=1);

namespace MySQLDumpScheduler;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Chunked AES-256-GCM for archived dumps. The key never belongs in a manifest. */
final class ArchiveCrypto
{
    public const CHUNK = 1048576;
    private const MAGIC = 'MDS1';
    private const HEADER_LENGTH = 18;

    public static function loadKey(string $path): string
    {
        if (is_link($path)) {
            throw new InvalidArgumentException('settings.ini: encrypt-key-file must be a real file, not a link.');
        }
        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved) || !is_readable($resolved)) {
            throw new InvalidArgumentException('settings.ini: encrypt-key-file must point to an existing readable file.');
        }
        $size = filesize($resolved);
        if ($size === false || $size > 66) {
            throw new InvalidArgumentException('settings.ini: encrypt-key-file must contain 32 raw bytes or 64 hex characters.');
        }
        $contents = file_get_contents($resolved);
        if ($contents === false) {
            throw new InvalidArgumentException('settings.ini: encrypt-key-file must point to an existing readable file.');
        }
        $hex = $contents;
        if (str_ends_with($hex, "\r\n")) {
            $hex = substr($hex, 0, -2);
        } elseif (str_ends_with($hex, "\n")) {
            $hex = substr($hex, 0, -1);
        }
        if (strlen($contents) === 32) {
            return $contents;
        }
        if (strlen($hex) === 64 && ctype_xdigit($hex)) {
            $key = hex2bin($hex);
            if ($key !== false && strlen($key) === 32) {
                return $key;
            }
        }
        throw new InvalidArgumentException('settings.ini: encrypt-key-file must contain 32 raw bytes or 64 hex characters.');
    }

    public static function encryptFile(string $source, string $destination, string $key): void
    {
        self::assertKey($key);
        clearstatcache(true, $source);
        if (is_link($source) || !is_file($source)) {
            throw new RuntimeException('Cannot encrypt a missing dump.');
        }
        $size = filesize($source);
        if ($size === false || $size === 0) {
            throw new RuntimeException('Refusing to encrypt an empty dump.');
        }
        if (is_link($destination) || file_exists($destination)) {
            throw new RuntimeException('Refusing to overwrite an encrypted dump.');
        }
        $input = fopen($source, 'rb');
        $output = @fopen($destination, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('Cannot encrypt the dump.');
        }
        $base = random_bytes(8);
        $header = self::MAGIC . chr(1) . chr(0) . pack('N', self::CHUNK) . $base;
        try {
            if (fwrite($output, $header) !== strlen($header)) {
                throw new RuntimeException('Cannot write the encrypted dump.');
            }
            $index = 0;
            while (!feof($input)) {
                $plain = fread($input, self::CHUNK);
                if ($plain === false) {
                    throw new RuntimeException('Cannot read the dump for encryption.');
                }
                if ($plain === '') {
                    break;
                }
                $nonce = $base . pack('N', $index);
                $tag = '';
                $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::MAGIC . pack('N', $index), 16);
                if ($cipher === false || strlen($tag) !== 16) {
                    throw new RuntimeException('Cannot encrypt the dump.');
                }
                $written = fwrite($output, $cipher . $tag);
                if ($written !== strlen($cipher) + 16) {
                    throw new RuntimeException('Cannot write the encrypted dump.');
                }
                $index++;
            }
            if ($index === 0 || !fflush($output)) {
                throw new RuntimeException('Cannot finish the encrypted dump.');
            }
        } catch (Throwable $error) {
            fclose($input);
            fclose($output);
            if (!is_link($destination) && is_file($destination)) {
                @unlink($destination);
            }
            throw $error;
        }
        fclose($input);
        fclose($output);
    }

    public static function decryptFile(string $source, string $destination, string $key): void
    {
        self::assertKey($key);
        clearstatcache(true, $source);
        if (is_link($source) || !is_file($source)) {
            throw new RuntimeException('The encrypted dump is missing.');
        }
        $size = filesize($source);
        if ($size === false || $size < self::HEADER_LENGTH + 17) {
            throw new RuntimeException('The encrypted dump is truncated.');
        }
        if (is_link($destination) || file_exists($destination)) {
            throw new RuntimeException('Refusing to overwrite a decrypted dump.');
        }
        $input = fopen($source, 'rb');
        $output = @fopen($destination, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('Cannot decrypt the dump.');
        }
        try {
            $header = fread($input, self::HEADER_LENGTH);
            if (!is_string($header) || strlen($header) !== self::HEADER_LENGTH
                || substr($header, 0, 4) !== self::MAGIC
                || ord($header[4]) !== 1
                || ord($header[5]) !== 0
                || unpack('N', substr($header, 6, 4))[1] !== self::CHUNK
            ) {
                throw new RuntimeException('The encrypted dump has an unrecognized header.');
            }
            $base = substr($header, 10, 8);
            $remaining = $size - self::HEADER_LENGTH;
            $index = 0;
            $writtenBytes = 0;
            while ($remaining > 0) {
                if ($remaining <= 16) {
                    throw new RuntimeException('The encrypted dump is truncated.');
                }
                $cipherLength = $remaining > self::CHUNK + 16 ? self::CHUNK : $remaining - 16;
                $payload = fread($input, $cipherLength + 16);
                if (!is_string($payload) || strlen($payload) !== $cipherLength + 16) {
                    throw new RuntimeException('The encrypted dump is truncated.');
                }
                $nonce = $base . pack('N', $index);
                $plain = openssl_decrypt(substr($payload, 0, $cipherLength), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($payload, $cipherLength, 16), self::MAGIC . pack('N', $index));
                if ($plain === false) {
                    throw new RuntimeException('The encrypted dump failed authentication.');
                }
                if (fwrite($output, $plain) !== strlen($plain)) {
                    throw new RuntimeException('Cannot write the decrypted dump.');
                }
                $writtenBytes += strlen($plain);
                $remaining -= $cipherLength + 16;
                $index++;
            }
            if ($writtenBytes === 0 || !fflush($output)) {
                throw new RuntimeException('The encrypted dump is empty.');
            }
        } catch (Throwable $error) {
            fclose($input);
            fclose($output);
            if (!is_link($destination) && is_file($destination)) {
                @unlink($destination);
            }
            throw $error;
        }
        fclose($input);
        fclose($output);
    }

    private static function assertKey(string $key): void
    {
        if (strlen($key) !== 32) {
            throw new RuntimeException('The archive encryption key must be 32 bytes.');
        }
    }
}
