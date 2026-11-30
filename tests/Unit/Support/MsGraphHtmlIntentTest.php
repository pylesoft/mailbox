<?php

declare(strict_types=1);

use Pyle\Mailbox\Support\MsGraphHtmlIntent;

it('rejects ambiguous attributes when comparing normalized Graph HTML', function (string $chosen, string $observed): void {
    expect(MsGraphHtmlIntent::matches($chosen, '<html><body>'.$observed.'</body></html>'))->toBeFalse();
})->with([
    'conflicting quoted attributes' => ['<img alt="Chosen">', '<img alt="Chosen" alt="Changed">'],
    'repeated equal attributes' => ['<img alt="Chosen">', '<img alt="Chosen" alt="Chosen">'],
    'case-insensitive names' => ['<img alt="Chosen">', '<img alt="Chosen" ALT="Changed">'],
    'single-quoted values' => ["<img alt='Chosen'>", "<img alt='Chosen' alt='Changed'>"],
    'mixed attribute whitespace' => ["<img alt='Chosen'>", "<img alt = 'Chosen'\nALT\t=Changed>"],
    'unquoted values' => ['<img alt=Chosen>', '<img alt=Chosen alt=Changed>'],
    'boolean attributes' => ['<input disabled>', '<input disabled disabled>'],
    'chosen attributes discarded by the parser' => ['<img alt="Chosen" alt="Changed">', '<img alt="Chosen">'],
    'raw-text opener attributes' => ['<p>Chosen</p><style media=screen>p{color:red}</style>', '<p>Chosen</p><style media=screen media=print>p{color:red}</style>'],
    'HTML quotes do not use backslash escaping' => ['<p title="literal \\" data-id=first>Chosen</p>', '<p title="literal \\" data-id=first data-id=second>Chosen</p>'],
    'CDATA is not opaque HTML text' => ['<p>Chosen</p><![CDATA[ignored><img alt="Chosen">]]>', '<p>Chosen</p><![CDATA[ignored><img alt="Chosen" alt="Changed">]]>'],
    'abrupt comment ending' => ['<p>Chosen</p><!--><img alt="Chosen"><!-- -->', '<p>Chosen</p><!--><img alt="Chosen" alt="Changed"><!-- -->'],
    'short dash comment ending' => ['<p>Chosen</p><!---><img alt="Chosen"><!-- -->', '<p>Chosen</p><!---><img alt="Chosen" alt="Changed"><!-- -->'],
    'alternate comment ending' => ['<p>Chosen</p><!-- ignored --!><img alt="Chosen"><!-- -->', '<p>Chosen</p><!-- ignored --!><img alt="Chosen" alt="Changed"><!-- -->'],
]);

it('preserves supported HTML normalization around literal attribute-like text', function (string $html): void {
    expect(MsGraphHtmlIntent::matches($html, '<html><body>'.$html.'</body></html>'))->toBeTrue();
})->with([
    'quoted greater-than sign' => '<p title="a > b and alt=first alt=second">Chosen</p>',
    'single-quoted literal text' => "<p title='literal alt=first alt=second' data-id=Chosen>Chosen</p>",
    'quoted markup' => '<p title="literal <img alt=first alt=second>">Chosen</p>',
    'unquoted slash value' => '<a href=/>Chosen</a>',
    'comments' => '<p>Chosen</p><!-- <img alt=first alt=second> -->',
    'script text' => '<p>Chosen</p><script>const html = "<img alt=first alt=second>";</script>',
    'style text' => '<p>Chosen</p><style>p::after { content: "<img alt=first alt=second>"; }</style>',
]);

it('preserves native parser error handling for raw-text normalization', function (string $html): void {
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        $document = new DOMDocument;
        $supported = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_COMPACT)
            && libxml_get_errors() === [];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    expect(MsGraphHtmlIntent::matches($html, '<html><body>'.$html.'</body></html>'))->toBe($supported);
})->with([
    'textarea text' => '<p>Chosen</p><textarea><img alt=first alt=second></textarea>',
    'raw-text closing-name boundary' => '<p>Chosen</p><script>const html = "</script-extra><img alt=first alt=second>";</script>',
]);

it('rejects incomplete markup instead of skipping ahead during normalization', function (string $html): void {
    expect(MsGraphHtmlIntent::matches('<p>Chosen</p>', '<html><body>'.$html.'</body></html>'))->toBeFalse();
})->with([
    '<p>Chosen</p><img alt="unfinished>',
    '<p>Chosen</p><img',
    '<p>Chosen</p><!-- unfinished',
    '<p>Chosen</p bogus=ignored>',
]);

it('keeps byte-identical HTML on the existing exact comparison path', function (): void {
    $html = '<img alt="Chosen" alt="Changed">';

    expect(MsGraphHtmlIntent::matches($html, $html))->toBeTrue();
});
