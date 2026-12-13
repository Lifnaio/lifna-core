<?php

use App\Services\EnvFileParser;

test('parses KEY=value lines and skips comments, blank lines and export', function (): void {
    $result = (new EnvFileParser)->parse("# Stripe\n\nexport STRIPE_KEY=sk_live_123\nAPP_NAME=Lifna   # trailing comment\nURL=https://example.com/#anchor\n");

    expect($result['errors'])->toBe([])
        ->and($result['vars'])->toBe([
            'STRIPE_KEY' => 'sk_live_123',
            'APP_NAME' => 'Lifna',
            'URL' => 'https://example.com/#anchor',
        ]);
});

test('handles double and single quotes, escapes and multi-line values', function (): void {
    $text = "GREETING=\"hello # not a comment\"\nRAW='a\\nb'\nESCAPED=\"line1\\nline2 \\\"quoted\\\"\"\nPRIVATE_KEY=\"-----BEGIN-----\nabc\n-----END-----\"\nAFTER=1";
    $result = (new EnvFileParser)->parse($text);

    expect($result['errors'])->toBe([])
        ->and($result['vars']['GREETING'])->toBe('hello # not a comment')
        ->and($result['vars']['RAW'])->toBe('a\\nb')
        ->and($result['vars']['ESCAPED'])->toBe("line1\nline2 \"quoted\"")
        ->and($result['vars']['PRIVATE_KEY'])->toBe("-----BEGIN-----\nabc\n-----END-----")
        ->and($result['vars']['AFTER'])->toBe('1');
});

test('reports invalid lines with their line numbers', function (): void {
    $result = (new EnvFileParser)->parse("GOOD=1\nnot a pair\nlower_case=x\nEMPTY=\n=nokey\nOPEN=\"never closed");

    expect($result['vars'])->toBe(['GOOD' => '1'])
        ->and(array_column($result['errors'], 'line'))->toBe([2, 3, 4, 5, 6])
        ->and($result['errors'][1]['message'])->toContain('UPPER_SNAKE_CASE')
        ->and($result['errors'][4]['message'])->toContain('closing');
});

test('a repeated key keeps the last value and warns', function (): void {
    $result = (new EnvFileParser)->parse("A=1\nA=2");

    expect($result['vars'])->toBe(['A' => '2'])
        ->and($result['warnings'])->toHaveCount(1)
        ->and($result['warnings'][0]['line'])->toBe(2);
});

test('windows line endings parse the same as unix ones', function (): void {
    expect((new EnvFileParser)->parse("A=1\r\nB=2\r\n")['vars'])->toBe(['A' => '1', 'B' => '2']);
});

test('serialized variables parse back to the same values', function (): void {
    $vars = [
        'PLAIN' => 'sk_live_123',
        'URL' => 'https://user@example.com:8080/path?x=1&y=2',
        'SPACES' => 'hello world',
        'HASH' => 'abc # not a comment',
        'QUOTES' => 'say "hi" and \'bye\'',
        'BACKSLASH' => 'C:\\path\\n literal',
        'MULTILINE' => "-----BEGIN-----\nabc\n-----END-----",
        'EQUALS' => 'a=b=c',
    ];
    $parser = new EnvFileParser;

    $result = $parser->parse($parser->serialize($vars));

    expect($result['errors'])->toBe([])
        ->and($result['vars'])->toBe($vars);
});
