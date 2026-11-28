<?php

use App\Services\EncryptedExportStream;
use App\Services\EncryptedExportWriter;

test('export producer chunks can be encrypted without a plaintext staging file', function (): void {
    $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
    $encrypted = fopen('php://temp', 'w+b');
    $writer = new EncryptedExportWriter($encrypted, $key);
    $writer->push('first chunk');
    $writer->push(str_repeat('second chunk', 10000));
    $writer->finish();
    expect(fn () => $writer->push('late'))->toThrow(RuntimeException::class);

    rewind($encrypted);
    $output = fopen('php://temp', 'w+b');
    (new EncryptedExportStream)->decrypt($encrypted, $output, $key);
    rewind($output);
    expect(stream_get_contents($output))->toBe('first chunk' . str_repeat('second chunk', 10000));
});

test('encrypted export streams round trip and reject tampering and truncation', function (): void {
    $service = new EncryptedExportStream;
    $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
    $plain = str_repeat('sensitive export data', 10000);
    $input = fopen('php://temp', 'w+b');
    $encrypted = fopen('php://temp', 'w+b');
    fwrite($input, $plain);
    rewind($input);
    $service->encrypt($input, $encrypted, $key);
    rewind($encrypted);
    $ciphertext = stream_get_contents($encrypted);
    expect($ciphertext)->not->toContain('sensitive export data');

    $output = fopen('php://temp', 'w+b');
    rewind($encrypted);
    $service->decrypt($encrypted, $output, $key);
    rewind($output);
    expect(stream_get_contents($output))->toBe($plain);

    foreach ([substr($ciphertext, 0, -1), substr_replace($ciphertext, chr(ord($ciphertext[35]) ^ 1), 35, 1)] as $invalid) {
        $bad = fopen('php://temp', 'w+b');
        fwrite($bad, $invalid);
        rewind($bad);
        expect(fn () => $service->decrypt($bad, fopen('php://temp', 'w+b'), $key))->toThrow(RuntimeException::class);
    }
});
