<?php

namespace App\Generation;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * The body of a streamed Claude answer, which has to be read to its end within a time limit counted from now, the
 * moment the answer started (DECISIONS.md §20). The limit is checked before every read. A read itself waits at most
 * the transport's idle limit (`read_timeout`), so an answer that went completely silent ends by that limit instead.
 */
final class AnswerTimeLimit implements StreamInterface
{
    use StreamDecoratorTrait;

    private readonly float $deadline;

    public function __construct(
        private readonly StreamInterface $stream,
        private readonly float $seconds,
    ) {
        $this->deadline = microtime(true) + $seconds;
    }

    public function read(int $length): string
    {
        if (microtime(true) >= $this->deadline) {
            throw GenerationFailed::incomplete('content', 'yanıt başladıktan sonra '.self::seconds($this->seconds).' sn içinde tamamlanmadı.');
        }

        return $this->stream->read($length);
    }

    private static function seconds(float $seconds): string
    {
        return rtrim(rtrim(number_format($seconds, 1, ',', ''), '0'), ',');
    }
}
