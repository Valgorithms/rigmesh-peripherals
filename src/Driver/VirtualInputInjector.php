<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Driver;

use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * In-memory simulated HID injector for offline unit and integration tests.
 */
final class VirtualInputInjector implements InputInjectorInterface
{
    /** @var list<HidEvent> */
    private array $injected = [];

    private int $releaseAllCount = 0;

    public function driverName(): string
    {
        return 'virtual-memory';
    }

    public function provenance(): Provenance
    {
        return Provenance::Simulated;
    }

    public function inject(HidEvent $event): void
    {
        $this->injected[] = $event;
    }

    public function releaseAll(): void
    {
        $this->releaseAllCount++;
    }

    public function close(): void
    {
    }

    /**
     * @return list<HidEvent>
     */
    public function injectedEvents(): array
    {
        return $this->injected;
    }

    public function releaseAllCount(): int
    {
        return $this->releaseAllCount;
    }

    public function clear(): void
    {
        $this->injected = [];
        $this->releaseAllCount = 0;
    }
}
