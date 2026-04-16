<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\Container;
use FluxImporter\Core\Exceptions\ContainerNotFoundException;
use PHPUnit\Framework\TestCase;

final class ContainerTest extends TestCase
{
    public function test_get_resolves_registered_factory(): void
    {
        $container = new Container();
        $container->set('greeting', static fn (): string => 'hello');

        self::assertSame('hello', $container->get('greeting'));
    }

    public function test_get_memoises_resolved_instance(): void
    {
        $container = new Container();
        $container->set('obj', static fn (): object => new \stdClass());

        self::assertSame($container->get('obj'), $container->get('obj'));
    }

    public function test_has_returns_true_when_registered(): void
    {
        $container = new Container();
        $container->set('x', static fn (): int => 1);

        self::assertTrue($container->has('x'));
        self::assertFalse($container->has('y'));
    }

    public function test_get_throws_when_unknown(): void
    {
        $this->expectException(ContainerNotFoundException::class);

        (new Container())->get('missing');
    }

    public function test_factory_receives_container_for_dependency_resolution(): void
    {
        $container = new Container();
        $container->set('a', static fn (): int => 2);
        $container->set('b', static fn (Container $c): int => $c->get('a') * 10);

        self::assertSame(20, $container->get('b'));
    }
}
