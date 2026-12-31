<?php

declare(strict_types=1);

use MySQLDumpScheduler\ArchiveCrypto;

return [
    'archive crypto round-trips chunks and rejects tampering' => function (): void {
        $root = tempDir();
        try {
            $key = random_bytes(32);
            $source = $root . '/plain.sql';
            $encrypted = $root . '/plain.sql.enc';
            $restored = $root . '/restored.sql';
            $plain = str_repeat("SELECT 1;\n", 300000);
            file_put_contents($source, $plain);
            ArchiveCrypto::encryptFile($source, $encrypted, $key);
            assertTrue(filesize($encrypted) > strlen($plain));
            ArchiveCrypto::decryptFile($encrypted, $restored, $key);
            assertSameValue($plain, file_get_contents($restored));
            $tampered = (string) file_get_contents($encrypted);
            $tampered[40] = $tampered[40] === 'A' ? 'B' : 'A';
            file_put_contents($encrypted, $tampered);
            assertThrows(fn() => ArchiveCrypto::decryptFile($encrypted, $root . '/nope.sql', $key), 'authentication');
            assertTrue(!is_file($root . '/nope.sql'));
        } finally {
            removeTree($root);
        }
    },
    'archive crypto accepts a hex key file and refuses a symlink' => function (): void {
        $root = tempDir();
        try {
            $key = random_bytes(32);
            $path = $root . '/archive.key';
            file_put_contents($path, bin2hex($key) . "\n");
            assertSameValue($key, ArchiveCrypto::loadKey($path));
            file_put_contents($path, $key);
            assertSameValue($key, ArchiveCrypto::loadKey($path));
            $other = $root . '/other.key';
            file_put_contents($other, $key);
            $link = $root . '/linked.key';
            if (!@symlink($other, $link)) {
                return;
            }
            assertThrows(fn() => ArchiveCrypto::loadKey($link), 'not a link');
        } finally {
            removeTree($root);
        }
    },
];
