<?php

namespace wedevstudios\quickforms\tests\Support;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use wedevstudios\quickforms\helpers\Compat;

/**
 * A payment provider's API played back from recorded responses (their shapes as in the providers' API references).
 * Routes match a method and a path pattern; their handlers read {@see self::$state}, which a test changes as the
 * provider would (paid, failed, refunded). Every request is kept for assertions.
 */
final class FakeProvider
{
    /** @var array<string, mixed> */
    public array $state = [];

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /** @var list<array{method: string, pattern: string, handler: callable}> */
    private array $routes = [];

    public static function install(): self
    {
        $fake = new self();
        Compat::$httpHandler = static fn(RequestInterface $request, array $options): PromiseInterface => $fake->handle($request);

        return $fake;
    }

    public static function uninstall(): void
    {
        Compat::$httpHandler = null;
    }

    /**
     * @param callable(RequestInterface, array<string, string>): array<mixed> $handler Returns the JSON body, or
     *   [status, body]; it gets the request and the path pattern's named groups
     */
    public function on(string $method, string $pattern, callable $handler): self
    {
        $this->routes[] = ['method' => $method, 'pattern' => $pattern, 'handler' => $handler];

        return $this;
    }

    /**
     * Answers a request in place of the route that answers it now, as when a provider starts refusing.
     */
    public function instead(string $method, string $pattern, callable $handler): self
    {
        array_unshift($this->routes, ['method' => $method, 'pattern' => $pattern, 'handler' => $handler]);

        return $this;
    }

    /**
     * @return list<array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    public function requestsTo(string $method, string $pathPattern): array
    {
        return array_values(array_filter($this->requests, static fn(array $r) => $r['method'] === $method && preg_match("#$pathPattern#", (string)parse_url($r['url'], PHP_URL_PATH)) === 1));
    }

    private function handle(RequestInterface $request): PromiseInterface
    {
        $body = (string)$request->getBody();
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }
        $this->requests[] = ['method' => $request->getMethod(), 'url' => (string)$request->getUri(), 'headers' => $headers, 'body' => $body];

        $path = $request->getUri()->getPath();
        foreach ($this->routes as $route) {
            if ($route['method'] === $request->getMethod() && preg_match('#^' . $route['pattern'] . '$#', $path, $matches) === 1) {
                $result = ($route['handler'])($request, array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY));
                [$status, $data] = isset($result[0], $result[1]) && is_int($result[0]) ? $result : [200, $result];

                return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR)));
            }
        }

        throw new RuntimeException('No recorded response for ' . $request->getMethod() . ' ' . $request->getUri());
    }
}
