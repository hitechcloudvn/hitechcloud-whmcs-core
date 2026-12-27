<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Tests\Support;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Route-based fake of the User API for Guzzle: register "METHOD /path" => body (array) or
 * callable(RequestInterface): array|Response. Every request is recorded; an unregistered route
 * fails the test with 404 so nothing silently "succeeds".
 */
final class MockApi
{
    /** @var array<string, mixed> */
    private array $routes = [];
    /** @var array<mixed>|callable|null answer for routes not registered (null = 404) */
    public $fallback = null;
    /** @var list<array{method: string, path: string, body: mixed, headers: array<string, list<string>>}> */
    public array $requests = [];

    /** @param array<mixed>|callable $response */
    public function on(string $route, $response): self
    {
        $this->routes[$route] = $response;

        return $this;
    }

    public function handler(): HandlerStack
    {
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->setHandler(function (RequestInterface $request) {
            $path = preg_replace('#^/api#', '', $request->getUri()->getPath()) ?? '';
            $raw = (string) $request->getBody();
            $this->requests[] = ['method' => $request->getMethod(), 'path' => $path, 'body' => $raw === '' ? null : json_decode($raw, true), 'headers' => $request->getHeaders()];
            $key = $request->getMethod() . ' ' . $path;
            $res = $this->routes[$key] ?? $this->fallback;
            if ($res === null) {
                return \GuzzleHttp\Promise\Create::promiseFor(new Response(404, ['Content-Type' => 'application/json'], (string) json_encode(['error' => ['route not mocked: ' . $key]])));
            }
            if (is_callable($res)) {
                $res = $res($request);
            }
            if (!$res instanceof Response) {
                $res = new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($res));
            }

            return \GuzzleHttp\Promise\Create::promiseFor($res);
        });

        return $stack;
    }

    /** @return list<string> "METHOD /path" of every request, in order */
    public function calls(): array
    {
        return array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], $this->requests);
    }

    /** @return mixed decoded JSON body of the last request to $route */
    public function bodyOf(string $route)
    {
        foreach (array_reverse($this->requests) as $r) {
            if ($r['method'] . ' ' . $r['path'] === $route) {
                return $r['body'];
            }
        }

        return null;
    }
}
