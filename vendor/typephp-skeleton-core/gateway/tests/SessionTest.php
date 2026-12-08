<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Gateway\Session;

final class SessionTest extends TestCase
{
    public function testSessionCarriesUidNodeAndClaims(): void
    {
        $session = new Session('42', 'u1', 'gateway#0', ['device' => 'web']);

        self::assertSame('42', $session->connectionId());
        self::assertSame('u1', $session->uid());
        self::assertSame('gateway#0', $session->nodeId());
        self::assertSame(['device' => 'web'], $session->claims());
    }
}
