<?php

declare(strict_types=1);

use Pyle\Mailbox\Support\MsGraphHtmlIntent;

it('does not equate an HTML5 character reference with its literal spelling', function (): void {
    expect(MsGraphHtmlIntent::matches('<p>&NewLine;</p>', '<html><body><p>&amp;NewLine;</p></body></html>'))->toBeFalse();
});

it('does not accept changed table row grouping', function (string $observed): void {
    $chosen = '<table><tr><td>X</td></tr><tr><td>Y</td></tr></table>';

    expect(MsGraphHtmlIntent::matches($chosen, '<html><body>'.$observed.'</body></html>'))->toBeFalse();
})->with([
    '<table><tbody><tr><td>X</td></tr></tbody><tr><td>Y</td></tr></table>',
    '<table><tr><td>X</td></tr><tbody><tr><td>Y</td></tr></tbody></table>',
    '<table><tbody></tbody><tr><td>X</td></tr><tr><td>Y</td></tr></table>',
]);

it('does not erase an added empty table group', function (): void {
    expect(MsGraphHtmlIntent::matches('<table></table>', '<html><body><table><tbody></tbody></table></body></html>'))->toBeFalse();
});

it('preserves literal less-than text through the Graph wrapper', function (string $html): void {
    expect(MsGraphHtmlIntent::matches($html, '<html><body>'.$html.'</body></html>'))->toBeTrue();
})->with(['<p>1 < 2</p>', '<p>1 <3</p>']);

it('preserves meaningful document scaffolding whitespace', function (string $chosen, string $observed): void {
    expect(MsGraphHtmlIntent::matches($chosen, $observed))->toBeFalse();
})->with([
    'between head and body' => ['<html style="white-space:pre"><head></head><body>Chosen</body></html>', "<html style=\"white-space:pre\"><head></head>\n<body>Chosen</body></html>"],
    'styled head' => ['<html><head style="display:block;white-space:pre"></head><body>Chosen</body></html>', "<html><head style=\"display:block;white-space:pre\">\n</head><body>Chosen</body></html>"],
    'after html' => ['<p>Chosen</p>', "<html><body><p>Chosen</p></body></html>\n"],
]);

it('allows ignored leading document whitespace without trimming body text', function (): void {
    expect(MsGraphHtmlIntent::matches('<p>Chosen</p>', "\n<html><body><p>Chosen</p></body></html>"))->toBeTrue()
        ->and(MsGraphHtmlIntent::matches('<p>Chosen</p>', "<html><body>\n<p>Chosen</p></body></html>"))->toBeFalse();
});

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

it('preserves literal raw text when Graph adds its wrapper', function (string $html): void {
    expect(MsGraphHtmlIntent::matches($html, '<html><body>'.$html.'</body></html>'))->toBeTrue();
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

it('preserves valid large HTML and divider comments through wrapper normalization', function (string $html): void {
    expect(MsGraphHtmlIntent::matches($html, '<html><body>'.$html.'</body></html>'))->toBeTrue();
})->with([
    'unquoted attribute' => fn (): string => '<p title='.str_repeat('a', 250000).'>Chosen</p>',
    'quoted attribute' => fn (): string => '<p title="'.str_repeat('a', 250000).'">Chosen</p>',
    'long comment' => fn (): string => '<p>Chosen</p><!--'.str_repeat('a', 250000).'-->',
    'literal less-than text' => fn (): string => '<p>'.str_repeat('<0', 125000).'</p>',
    'divider comment' => '<p>Chosen</p><!-- -------- footer -------- -->',
]);

it('keeps distinct lexical intent distinct through Graph verification', function (string $chosen, string $observed): void {
    expect(MsGraphHtmlIntent::matches($chosen, '<html><body>'.$observed.'</body></html>'))->toBeFalse();
})->with([
    'HTML5 nonbreaking entity' => ['<p>&NoBreak;</p>', '<p>&amp;NoBreak;</p>'],
    'self-closing nonvoid scope' => ['<div style="color:red"/>One<p>Two</p>', '<div style="color:red"></div>One<p>Two</p>'],
    'literal textarea markup' => ['<textarea><IMG ALT=Chosen></textarea>', '<textarea><img alt="Chosen"></textarea>'],
    'leading textarea newline' => ["<textarea>\nChosen</textarea>", '<textarea>Chosen</textarea>'],
    'numeric attribute values' => ['<p data-id="01">Chosen</p>', '<p data-id="1">Chosen</p>'],
    'boolean and empty attributes' => ['<input disabled>', '<input disabled="">'],
    'unquoted trailing slash' => ['<img src=x/>', '<img src="x"/>'],
    'entity spelling in attributes' => ['<a title="&NewLine;">Chosen</a>', '<a title="&amp;NewLine;">Chosen</a>'],
    'raw-text case' => ['<style>p{content:"<IMG>"}</style>', '<style>p{content:"<img>"}</style>'],
]);

it('supports the explicit Graph transformations without changing other tokens', function (string $chosen, string $observed): void {
    expect(MsGraphHtmlIntent::matches($chosen, $observed))->toBeTrue();
})->with([
    'attribute order and quoting' => ['<p title=Chosen data-id="01">Text</p>', '<html><body><P DATA-ID=\'01\' TITLE="Chosen">Text</P></body></html>'],
    'independent nested tables' => ['<table><tr><td><table><tr><td>Chosen</td></tr></table></td></tr></table>', '<html><body><table><tbody><tr><td><table><tbody><tr><td>Chosen</td></tr></tbody></table></td></tr></tbody></table></body></html>'],
    'complete document' => ['<html lang="en"><head><style>p{color:red}</style></head><body class="mail"><p>Chosen</p><img src="cid:chosen"></body></html>', '<html lang=en><head><style>p{color:red}</style></head><body class=mail><p>Chosen</p><img data-outlook-trace="F:0|T:1" src="cid:chosen"></body></html>'],
    'explicit table grouping' => ['<table><tbody><tr><td>Chosen</td></tr></tbody></table>', '<html><body><table><tbody><tr><td>Chosen</td></tr></tbody></table></body></html>'],
]);

it('fails closed for unsupported normalization contexts', function (string $html): void {
    expect(MsGraphHtmlIntent::matches($html, '<html><body>'.$html.'</body></html>'))->toBeFalse();
})->with([
    'duplicate body' => '<body><p>Chosen</p></body>',
    'foreign content' => '<svg><text>Chosen</text></svg>',
    'script escaped state' => '<script><!-- <script>chosen</script> --></script>',
    'table text' => '<table>Chosen<tr><td>Text</td></tr></table>',
    'table cell without row' => '<table><td>Chosen</td></table>',
    'unclosed element' => '<p>Chosen',
    'vertical tab attribute separator' => "<p title=Chosen\vdata-id=1>Text</p>",
    'incomplete attribute' => '<p title=',
    'trailing attribute whitespace' => '<p title ',
]);
