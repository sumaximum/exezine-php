<?php

declare(strict_types=1);

namespace Maxfi\Tests\Unit;

use Maxfi\Exception\ConnectionException;
use Maxfi\HttpClient\CurlTransport;
use Maxfi\HttpClient\Request;

final class CurlTransportTest extends \PHPUnit\Framework\TestCase
{
    public function testRefusesToDisableTlsVerification(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CurlTransport([CURLOPT_SSL_VERIFYPEER => false]);
    }

    public function testRefusesToFollowRedirects(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CurlTransport([CURLOPT_FOLLOWLOCATION => true]);
    }

    public function testUnreachableHostIsAConnectionErrorThatWasNotSent(): void
    {
        $transport = new CurlTransport();
        // Port 9 on localhost (discard) is closed in CI containers: connection refused.
        $request = new Request('GET', 'http://127.0.0.1:9/v1/balance', ['Accept' => 'application/json'], null, 2.0, 1.0);
        try {
            $transport->send($request);
            self::fail('expected exception');
        } catch (ConnectionException $e) {
            self::assertFalse($e->wasRequestSent());
            self::assertNull($e->getHttpStatus());
        }
    }
}
