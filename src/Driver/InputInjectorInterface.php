<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Driver;

use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

interface InputInjectorInterface
{
    public function driverName(): string;

    public function provenance(): Provenance;

    public function inject(HidEvent $event): void;

    public function releaseAll(): void;

    public function close(): void;
}
