<?php

namespace Afsunday\HttpLens;

use Afsunday\HttpLens\Support\Masker;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Chooses what is saved from a domain's request and response bodies.
 *
 * The messages passed in are copies, so reading them never changes the real call.
 */
abstract class Extractor
{
    /**
     * Get what to save from a request body.
     */
    public function request(string $body, RequestInterface $request): mixed
    {
        return HttpLens::parseContent('request', $body, $request->getHeaderLine('Content-Type'));
    }

    /**
     * Get what to save from a response body.
     */
    public function response(string $body, ResponseInterface $response, RequestInterface $request): mixed
    {
        return HttpLens::parseContent('response', $body, $response->getHeaderLine('Content-Type'));
    }

    /**
     * Make XML readable, including XML sent as text inside XML, and hide the given tags.
     *
     * @param  array<int, string>  $hide
     */
    protected function xml(string $body, array $hide = []): string
    {
        $masker = new Masker($hide, (string) config('httplens.obfuscation_mask'));

        return $masker->maskText(html_entity_decode($masker->maskText($body), ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }
}
