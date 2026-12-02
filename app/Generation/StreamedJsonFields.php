<?php

namespace App\Generation;

/**
 * Follows a JSON object while it is still being streamed and reports, piece by piece, the decoded text of selected
 * string fields (such as `sms.text`).
 *
 * It is tolerant: it never fails on incomplete or invalid input, because its output is only for display while the
 * answer arrives. The finished answer is parsed strictly elsewhere. Escape sequences are decoded only once they are
 * complete, and a surrogate pair split across chunks is joined, so a piece never carries half a character.
 */
final class StreamedJsonFields
{
    /**
     * Open objects and arrays, innermost last.
     *
     * @var list<array{array: bool, path: string, key: string, expectsKey: bool}>
     */
    private array $stack = [];

    private bool $inString = false;

    private bool $stringIsKey = false;

    /** The watched field the current string belongs to, if any. */
    private ?string $field = null;

    private string $key = '';

    private bool $escaped = false;

    /** Hex digits of a `\uXXXX` escape being read. */
    private ?string $unicode = null;

    private ?int $highSurrogate = null;

    /**
     * @param  list<string>  $fields  dotted paths of the string fields to report
     */
    public function __construct(private readonly array $fields) {}

    /**
     * @return list<array{field: string, text: string}> the new text of each watched field, in order
     */
    public function feed(string $chunk): array
    {
        $pieces = [];
        $length = strlen($chunk);

        for ($i = 0; $i < $length; $i++) {
            $char = $chunk[$i];

            if (! $this->inString) {
                $this->structural($char);

                continue;
            }

            $text = $this->stringChar($char);

            if ($this->field !== null && $text !== '') {
                $last = array_key_last($pieces);

                if ($last !== null && $pieces[$last]['field'] === $this->field) {
                    $pieces[$last]['text'] .= $text;
                } else {
                    $pieces[] = ['field' => $this->field, 'text' => $text];
                }
            }
        }

        return $pieces;
    }

    private function structural(string $char): void
    {
        $top = array_key_last($this->stack);

        switch ($char) {
            case '{':
            case '[':
                $this->stack[] = ['array' => $char === '[', 'path' => $this->valuePath(), 'key' => '', 'expectsKey' => true];
                break;
            case '}':
            case ']':
                array_pop($this->stack);
                break;
            case ':':
            case ',':
                if ($top !== null && ! $this->stack[$top]['array']) {
                    $this->stack[$top]['expectsKey'] = $char === ',';
                }
                break;
            case '"':
                $this->inString = true;
                $this->escaped = false;
                $this->unicode = null;
                $this->highSurrogate = null;
                $this->stringIsKey = $top !== null && ! $this->stack[$top]['array'] && $this->stack[$top]['expectsKey'];

                if ($this->stringIsKey) {
                    $this->key = '';
                    $this->field = null;
                } else {
                    $path = $this->valuePath();
                    $this->field = in_array($path, $this->fields, true) ? $path : null;
                }
                break;
            default:
                // Whitespace, numbers, literals or stray text: nothing to report.
        }
    }

    /**
     * The path a value at the current position would have, e.g. `email.subject`.
     */
    private function valuePath(): string
    {
        $top = array_key_last($this->stack);

        if ($top === null) {
            return '';
        }

        $frame = $this->stack[$top];

        if ($frame['array']) {
            return $frame['path'].'[]';
        }

        return $frame['path'] === '' ? $frame['key'] : "{$frame['path']}.{$frame['key']}";
    }

    /**
     * Consumes one byte inside a string. A key's text is kept as the current key; a value's text is returned.
     */
    private function stringChar(string $char): string
    {
        $text = $this->decode($char);

        if (! $this->stringIsKey) {
            return $text;
        }

        $this->key .= $text;

        if (! $this->inString && $this->stack !== []) {
            $this->stack[array_key_last($this->stack)]['key'] = $this->key;
        }

        return '';
    }

    /**
     * Decodes one byte inside a string and returns the text it completes (possibly empty).
     */
    private function decode(string $char): string
    {
        if ($this->unicode !== null) {
            $this->unicode .= $char;

            if (strlen($this->unicode) < 4) {
                return '';
            }

            $hex = $this->unicode;
            $this->unicode = null;

            return ctype_xdigit($hex) ? $this->codePoint((int) hexdec($hex)) : $this->pendingSurrogate()."\u{FFFD}";
        }

        if ($this->escaped) {
            $this->escaped = false;

            if ($char === 'u') {
                $this->unicode = '';

                return '';
            }

            return $this->pendingSurrogate().match ($char) {
                'b' => "\x08",
                'f' => "\f",
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                default => $char, // \" \\ \/ and anything invalid
            };
        }

        if ($char === '\\') {
            $this->escaped = true;

            return '';
        }

        if ($char === '"') {
            $this->inString = false;

            return $this->pendingSurrogate();
        }

        return $this->pendingSurrogate().$char;
    }

    private function codePoint(int $code): string
    {
        if ($code >= 0xD800 && $code <= 0xDBFF) {
            $pending = $this->pendingSurrogate();
            $this->highSurrogate = $code;

            return $pending;
        }

        if ($code >= 0xDC00 && $code <= 0xDFFF) {
            if ($this->highSurrogate === null) {
                return "\u{FFFD}";
            }

            $combined = 0x10000 + (($this->highSurrogate - 0xD800) << 10) + ($code - 0xDC00);
            $this->highSurrogate = null;

            return (string) mb_chr($combined, 'UTF-8');
        }

        return $this->pendingSurrogate().mb_chr($code, 'UTF-8');
    }

    /**
     * A high surrogate not followed by a low one cannot be shown; it becomes U+FFFD.
     */
    private function pendingSurrogate(): string
    {
        if ($this->highSurrogate === null) {
            return '';
        }

        $this->highSurrogate = null;

        return "\u{FFFD}";
    }
}
