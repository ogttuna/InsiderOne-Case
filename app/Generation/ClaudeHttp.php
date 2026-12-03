<?php

namespace App\Generation;

use GuzzleHttp\Client as Guzzle;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The HTTP transport the SDK uses for one Claude attempt, with that attempt's time limits (DECISIONS.md §20). The SDK
 * itself enforces no timeout, so without this a call could wait forever. Error statuses come back as responses, so
 * the SDK turns them into its typed exceptions; a streamed answer is read as it arrives.
 *
 * Guzzle's `timeout` covers a plain request whole, but a streamed one only until its headers arrive. For a streamed
 * answer, `$answerSeconds` is therefore enforced here: counted from the moment the answer started, the body has to
 * be read to its end within that time.
 */
final readonly class ClaudeHttp implements ClientInterface
{
    /**
     * @param  array<string, mixed>  $options  Guzzle request options (timeouts, `stream`)
     */
    public function __construct(
        private Guzzle $guzzle,
        private array $options,
        private ?float $answerSeconds = null,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $response = $this->guzzle->send($request, [...$this->options, 'http_errors' => false, 'allow_redirects' => false]);

        return $this->answerSeconds === null
            ? $response
            : $response->withBody(new AnswerTimeLimit($response->getBody(), $this->answerSeconds));
    }
}
