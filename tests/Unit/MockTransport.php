<?php

declare(strict_types=1);

namespace Maxfi\Tests\Unit;

use Maxfi\Exception\ConnectionException;
use Maxfi\HttpClient\Request;
use Maxfi\HttpClient\Response;
use Maxfi\HttpClient\TransportInterface;

/**
 * Transport that replays queued responses and records every request.
 */
final class MockTransport implements TransportInterface
{
    /** @var list<Response|ConnectionException> */
    private $queue = [];

    /** @var list<Request> */
    public $requests = [];

    /**
     * @param array<string, mixed>|list<mixed>|string $body
     * @param array<string, string>                   $headers
     */
    public function push(int $status, $body = [], array $headers = []): self
    {
        $raw = \is_string($body) ? $body : (string) json_encode($body);
        $this->queue[] = new Response($status, $headers + ['Content-Type' => 'application/json'], $raw);

        return $this;
    }

    public function pushNetworkError(bool $sent = true, bool $timeout = false): self
    {
        $this->queue[] = new ConnectionException('simulated network failure', $sent, $timeout);

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException('MockTransport: no response queued for ' . $request->getMethod() . ' ' . $request->getUrl());
        }
        if ($next instanceof ConnectionException) {
            throw $next;
        }

        return $next;
    }

    public function last(): Request
    {
        $last = end($this->requests);
        if ($last === false) {
            throw new \LogicException('MockTransport: no requests were sent');
        }

        return $last;
    }

    /**
     * @return array<string, mixed>
     */
    public function lastJson(): array
    {
        $decoded = json_decode((string) $this->last()->getBody(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    public function remaining(): int
    {
        return \count($this->queue);
    }
}
