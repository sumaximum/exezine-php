<?php

declare(strict_types=1);

namespace Maxfi\Tests\Unit;

use Maxfi\MaxfiClient;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** @var MockTransport */
    protected $transport;

    /** @var list<float> */
    protected $sleeps = [];

    /**
     * @param array<string, mixed> $options
     */
    protected function client(array $options = [], string $key = 'sk_test_abc123'): MaxfiClient
    {
        $this->transport = new MockTransport();
        $this->sleeps = [];
        $sleeps = &$this->sleeps;

        return new MaxfiClient($key, $options + [
            'transport' => $this->transport,
            'sleep' => static function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            },
        ]);
    }
}
