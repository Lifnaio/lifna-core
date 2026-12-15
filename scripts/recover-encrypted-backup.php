#!/usr/bin/env php
<?php

declare(strict_types=1);

const LIFNA_BACKUP_MAGIC = "LIFNA-BK1\0";
// Pod archives: the 8-byte backup id follows and the key is derived from the master key for it.
const LIFNA_POD_BACKUP_MAGIC = "LIFNA-BK2\0";
const LIFNA_BACKUP_HEADER_BYTES = 24;

[$options] = [getopt('', ['key-file:', 'input:', 'output:'])];
if (! isset($options['key-file'], $options['input'], $options['output'])) {
    fwrite(STDERR, "Usage: recover-encrypted-backup.php --key-file=/secure/key --input=backup.enc --output=backup.sql.gz\n");
    exit(2);
}
if (! extension_loaded('sodium')) {
    fwrite(STDERR, "PHP Sodium is required.\n");
    exit(2);
}
$encodedKey = trim((string) @file_get_contents($options['key-file']));
$key = base64_decode($encodedKey, true);
if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
    fwrite(STDERR, "The key file does not contain a valid base64-encoded 32-byte key.\n");
    exit(2);
}
$input = @fopen($options['input'], 'rb');
$output = @fopen($options['output'], 'xb');
if (! is_resource($input) || ! is_resource($output)) {
    fwrite(STDERR, "Could not open input or create output (output must not already exist).\n");
    exit(2);
}
chmod($options['output'], 0600);
try {
    $magic = fread($input, strlen(LIFNA_BACKUP_MAGIC));
    if ($magic === LIFNA_POD_BACKUP_MAGIC) {
        $id = unpack('P', (string) fread($input, 8))[1] ?? 0;
        if (! is_int($id) || $id < 1) {
            throw new RuntimeException('Invalid Pod backup id.');
        }
        $key = sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $id, 'LifnaBk2', $key);
    } elseif ($magic !== LIFNA_BACKUP_MAGIC) {
        throw new RuntimeException('Unrecognised encrypted backup format.');
    }
    $header = fread($input, LIFNA_BACKUP_HEADER_BYTES);
    if ($header === false || strlen($header) !== LIFNA_BACKUP_HEADER_BYTES) {
        throw new RuntimeException('Invalid encrypted backup header.');
    }
    $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
    $final = false;
    while (! feof($input)) {
        $chunk = fread($input, 1024 * 1024 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
        if ($chunk === false || $chunk === '') {
            continue;
        }
        $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);
        if ($pulled === false) {
            throw new RuntimeException('Backup authentication failed.');
        }
        if (fwrite($output, $pulled[0]) !== strlen($pulled[0])) {
            throw new RuntimeException('Could not write recovered backup.');
        }
        if ($pulled[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
            if (! feof($input)) {
                throw new RuntimeException('Backup has trailing data.');
            }
            $final = true;
        }
    }
    if (! $final) {
        throw new RuntimeException('Backup is incomplete.');
    }
} catch (Throwable $e) {
    fclose($input);
    fclose($output);
    @unlink($options['output']);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
fclose($input);
fclose($output);
fwrite(STDOUT, "Recovered backup written with mode 0600.\n");
