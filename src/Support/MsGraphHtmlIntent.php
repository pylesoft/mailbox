<?php

declare(strict_types=1);

namespace Pyle\Mailbox\Support;

/** @phpstan-type HtmlToken array{tag: string, attributes: array<string, string|null>, text: string} */
final class MsGraphHtmlIntent
{
    private const WHITESPACE = " \t\n\f\r";

    private const VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    private const RAW_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    public static function matches(#[\SensitiveParameter] string $expected, #[\SensitiveParameter] string $observed): bool
    {
        $expected = str_replace("\r\n", "\n", $expected);
        $observed = str_replace("\r\n", "\n", $observed);
        if ($expected === $observed) {
            return true;
        }
        if (max(strlen($expected), strlen($observed)) > 262_144) {
            return false;
        }
        $chosen = self::canonical($expected, false, false);
        if ($chosen === null) {
            return false;
        }
        $actual = self::canonical($observed, true, ! $chosen['hasTbody'], $chosen['imageTraceAttributes']);
        if ($actual === null) {
            return false;
        }
        if (! $chosen['explicitHead'] && $actual['whitespaceHead']) {
            $actual['content']['head'] = '';
        }

        return $chosen['content'] === $actual['content'];
    }

    /**
     * @param  list<bool>  $chosenImageTraceAttributes
     * @return array{content: array<string, array<string, string|null>|string>, explicitHead: bool, whitespaceHead: bool, hasTbody: bool, imageTraceAttributes: list<bool>}|null
     */
    private static function canonical(#[\SensitiveParameter] string $html, bool $provider, bool $implicitTables, array $chosenImageTraceAttributes = []): ?array
    {
        if (! mb_check_encoding($html, 'UTF-8') || str_contains($html, "\0")) {
            return null;
        }
        $tokens = self::tokens($html);
        if ($tokens === null) {
            return null;
        }
        $explicitHead = false;
        $htmlAttributes = $bodyAttributes = $headAttributes = [];
        $beforeBody = '';
        $head = [];
        $cursor = 0;
        self::skipWhitespace($tokens, $cursor);
        if (($tokens[$cursor]['tag'] ?? null) === 'html') {
            $last = count($tokens) - 1;
            if ($tokens[$last]['tag'] !== '/html') {
                return null;
            }
            $htmlAttributes = $tokens[$cursor++]['attributes'];
            self::skipWhitespace($tokens, $cursor);
            if (($tokens[$cursor]['tag'] ?? null) === 'head') {
                $explicitHead = true;
                $headAttributes = $tokens[$cursor++]['attributes'];
                while ($cursor < $last && $tokens[$cursor]['tag'] !== '/head') {
                    $token = $tokens[$cursor++];
                    if ($token['tag'] !== 'meta' || ! self::isCharsetMeta($token['attributes'])) {
                        $head[] = $token;
                    }
                }
                if ($cursor >= $last) {
                    return null;
                }
                $cursor++;
                while (isset($tokens[$cursor]) && self::isWhitespace($tokens[$cursor])) {
                    $beforeBody .= $tokens[$cursor++]['text'];
                }
            }
            if (($tokens[$cursor]['tag'] ?? null) !== 'body' || ($tokens[$last - 1]['tag'] ?? null) !== '/body') {
                return null;
            }
            $bodyAttributes = $tokens[$cursor]['attributes'];
            $tokens = array_slice($tokens, $cursor + 1, $last - $cursor - 2);
        }
        $headContent = self::canonicalTokens($head, false, false, true);
        $bodyContent = self::canonicalTokens($tokens, $provider, $implicitTables, false, $chosenImageTraceAttributes);
        if ($headContent === null || $bodyContent === null) {
            return null;
        }
        $hasTbody = false;
        $imageTraceAttributes = [];
        foreach ($tokens as $token) {
            if ($token['tag'] === 'tbody') {
                $hasTbody = true;
            }
            if ($token['tag'] === 'img') {
                $imageTraceAttributes[] = array_key_exists('data-outlook-trace', $token['attributes']);
            }
        }

        return [
            'content' => ['htmlAttributes' => $htmlAttributes, 'headAttributes' => $headAttributes, 'head' => $headContent,
                'beforeBody' => $beforeBody, 'bodyAttributes' => $bodyAttributes, 'body' => $bodyContent],
            'explicitHead' => $explicitHead,
            'whitespaceHead' => $headAttributes === [] && array_filter($head, fn (array $token): bool => ! self::isWhitespace($token)) === [],
            'hasTbody' => $hasTbody,
            'imageTraceAttributes' => $imageTraceAttributes,
        ];
    }

    /** @return list<HtmlToken>|null */
    private static function tokens(#[\SensitiveParameter] string $html): ?array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($html);
        while ($offset < $length) {
            $found = preg_match('~<[a-z!/?]~i', $html, $candidate, PREG_OFFSET_CAPTURE, $offset);
            if ($found === false) {
                return null;
            }
            $end = $found === 1 ? $candidate[0][1] : $length;
            if ($end > $offset) {
                $tokens[] = ['tag' => '#text', 'attributes' => [], 'text' => substr($html, $offset, $end - $offset)];
                $offset = $end;

                continue;
            }
            if (substr_compare($html, '<!--', $offset, 4) === 0) {
                $end = strpos($html, '-->', $offset + 4);
                if ($end === false) {
                    return null;
                }
                $comment = substr($html, $offset + 4, $end - $offset - 4);
                if (str_starts_with($comment, '>') || str_starts_with($comment, '->') || str_contains($comment, '<!--')
                    || str_contains($comment, '--!>') || str_ends_with($comment, '<!-')) {
                    return null;
                }
                $tokens[] = ['tag' => '#comment', 'attributes' => [], 'text' => $comment];
                $offset = $end + 3;

                continue;
            }
            if (preg_match('~\G</([a-z][a-z0-9:-]*)[ \t\n\f\r]*+>~i', $html, $match, offset: $offset) === 1) {
                $tokens[] = ['tag' => '/'.strtolower($match[1]), 'attributes' => [], 'text' => ''];
                $offset += strlen($match[0]);

                continue;
            }
            if (preg_match('~\G<([a-z][a-z0-9:-]*)~i', $html, $match, offset: $offset) !== 1) {
                return null;
            }
            $tag = strtolower($match[1]);
            $offset += strlen($match[0]);
            $attributes = self::attributes($html, $offset);
            if ($attributes === null) {
                return null;
            }
            if (substr_compare($html, '/>', $offset, 2) === 0 && in_array($tag, self::VOID_ELEMENTS, true)) {
                $offset++;
            }
            if (($html[$offset] ?? null) !== '>') {
                return null;
            }
            $offset++;
            $tokens[] = ['tag' => $tag, 'attributes' => $attributes, 'text' => ''];
            if (in_array($tag, self::RAW_ELEMENTS, true)) {
                $end = $offset;
                do {
                    $end = stripos($html, '</'.$tag, $end);
                    if ($end === false) {
                        return null;
                    }
                    $boundary = $end + strlen($tag) + 2;
                    if (str_contains(self::WHITESPACE.'>/', $html[$boundary] ?? "\0")) {
                        break;
                    }
                    $end = $boundary;
                } while ($end < $length);
                $text = substr($html, $offset, $end - $offset);
                if ($tag === 'script' && (str_contains($text, '<!--') || stripos($text, '<script') !== false)) {
                    return null;
                }
                $tokens[] = ['tag' => '#text', 'attributes' => [], 'text' => $text];
                $offset = $end;
            }
        }

        return $tokens;
    }

    /** @return array<string, string|null>|null */
    private static function attributes(#[\SensitiveParameter] string $html, int &$offset): ?array
    {
        $attributes = [];
        $length = strlen($html);
        while ($offset < $length) {
            $spaces = strspn($html, self::WHITESPACE, $offset);
            $offset += $spaces;
            if ($offset >= $length) {
                return null;
            }
            if ($html[$offset] === '>' || substr_compare($html, '/>', $offset, 2) === 0) {
                ksort($attributes, SORT_STRING);

                return $attributes;
            }
            $size = strcspn($html, self::WHITESPACE."/=\"'<>`\0", $offset);
            if ($spaces === 0 || $size === 0) {
                return null;
            }
            $name = strtolower(substr($html, $offset, $size));
            if (array_key_exists($name, $attributes)) {
                return null;
            }
            $offset += $size;
            $afterName = $offset;
            $offset += strspn($html, self::WHITESPACE, $offset);
            $value = null;
            if (($html[$offset] ?? null) === '=') {
                $offset++;
                $offset += strspn($html, self::WHITESPACE, $offset);
                $quote = $html[$offset] ?? '';
                if ($quote === '"' || $quote === "'") {
                    $end = strpos($html, $quote, ++$offset);
                    if ($end === false) {
                        return null;
                    }
                    $value = substr($html, $offset, $end - $offset);
                    $offset = $end + 1;
                } else {
                    $size = strcspn($html, self::WHITESPACE."\"'=<>`\0", $offset);
                    if ($size === 0) {
                        return null;
                    }
                    $value = substr($html, $offset, $size);
                    $offset += $size;
                }
            } else {
                $offset = $afterName;
            }
            $attributes[$name] = $value;
        }

        return null;
    }

    /**
     * @param  list<HtmlToken>  $tokens
     * @param  list<bool>  $chosenImageTraceAttributes
     */
    private static function canonicalTokens(#[\SensitiveParameter] array $tokens, bool $provider, bool $implicitTables, bool $head, array $chosenImageTraceAttributes = []): ?string
    {
        $output = '';
        $pendingText = null;
        $stack = [];
        $imageIndex = 0;
        foreach ($tokens as $token) {
            $tag = $token['tag'];
            $parent = $stack === [] ? '' : $stack[array_key_last($stack)]['tag'];
            if ($tag === '#text' || $tag === '#comment') {
                if ($tag === '#text' && (($head && $parent === '') || in_array($parent, ['table', 'thead', 'tbody', 'tfoot', 'tr', 'colgroup'], true))
                    && ! self::isWhitespace($token)) {
                    return null;
                }
            } elseif (str_starts_with($tag, '/')) {
                $frame = array_pop($stack);
                if ($frame === null || $frame['tag'] !== substr($tag, 1)) {
                    return null;
                }
                if ($frame['omit']) {
                    if ($frame['rows'] === 0) {
                        return null;
                    }

                    continue;
                }
            } else {
                if (in_array($tag, ['html', 'head', 'body', 'svg', 'math', 'template', 'noscript', 'plaintext', 'frameset', 'frame'], true)) {
                    return null;
                }
                if ($head && $parent === '' && ! in_array($tag, ['base', 'link', 'meta', 'title', 'style', 'script'], true)) {
                    return null;
                }
                if (! self::supportsTableContext($tag, $parent)) {
                    return null;
                }
                $omit = false;
                if ($parent === 'tbody' && $tag === 'tr') {
                    $rowGroup = array_key_last($stack);
                    $stack[$rowGroup]['rows']++;
                }
                if ($provider && $implicitTables && $parent === 'table' && $tag === 'tr') {
                    $table = array_key_last($stack);
                    if ($table === null || $stack[$table]['bodies'] !== 0) {
                        return null;
                    }
                    $stack[$table]['directRows'] = true;
                }
                if ($provider && $implicitTables && $tag === 'tbody') {
                    $table = array_key_last($stack);
                    if ($table === null || ++$stack[$table]['bodies'] !== 1 || $stack[$table]['directRows']) {
                        return null;
                    }
                    $omit = $token['attributes'] === [];
                }
                if ($tag === 'img') {
                    if ($provider && ($chosenImageTraceAttributes[$imageIndex] ?? true) === false
                        && ($token['attributes']['data-outlook-trace'] ?? null) === 'F:0|T:1') {
                        unset($token['attributes']['data-outlook-trace']);
                    }
                    $imageIndex++;
                }
                if (! in_array($tag, self::VOID_ELEMENTS, true)) {
                    if (count($stack) >= 256) {
                        return null;
                    }
                    $stack[] = ['tag' => $tag, 'omit' => $omit, 'bodies' => 0, 'directRows' => false, 'rows' => 0];
                }
                if ($omit) {
                    continue;
                }
            }
            if ($tag === '#text') {
                $pendingText = ($pendingText ?? '').$token['text'];

                continue;
            }
            if ($pendingText !== null) {
                $output .= serialize(['tag' => '#text', 'attributes' => [], 'text' => $pendingText]);
                $pendingText = null;
            }
            $output .= serialize($token);
        }
        if ($pendingText !== null) {
            $output .= serialize(['tag' => '#text', 'attributes' => [], 'text' => $pendingText]);
        }

        return $stack === [] ? $output : null;
    }

    private static function supportsTableContext(string $tag, string $parent): bool
    {
        $children = match ($parent) {
            'table' => ['caption', 'colgroup', 'thead', 'tbody', 'tfoot', 'tr'],
            'thead', 'tbody', 'tfoot' => ['tr'],
            'tr' => ['td', 'th'],
            'colgroup' => ['col'],
            default => null,
        };
        if ($children !== null && ! in_array($tag, $children, true)) {
            return false;
        }
        $parents = match ($tag) {
            'tr' => ['table', 'thead', 'tbody', 'tfoot'],
            'td', 'th' => ['tr'],
            'caption', 'colgroup', 'thead', 'tbody', 'tfoot' => ['table'],
            default => null,
        };

        return $parents === null || in_array($parent, $parents, true);
    }

    /** @param list<HtmlToken> $tokens */
    private static function skipWhitespace(#[\SensitiveParameter] array $tokens, int &$cursor): void
    {
        while (isset($tokens[$cursor]) && self::isWhitespace($tokens[$cursor])) {
            $cursor++;
        }
    }

    /** @param HtmlToken $token */
    private static function isWhitespace(#[\SensitiveParameter] array $token): bool
    {
        return $token['tag'] === '#text' && strspn($token['text'], self::WHITESPACE) === strlen($token['text']);
    }

    /** @param array<string, string|null> $attributes */
    private static function isCharsetMeta(#[\SensitiveParameter] array $attributes): bool
    {
        return count($attributes) === 2 && strtolower($attributes['http-equiv'] ?? '') === 'content-type'
            && strtolower($attributes['content'] ?? '') === 'text/html; charset=utf-8';
    }
}
