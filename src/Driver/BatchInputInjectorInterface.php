<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Driver;

use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;

/**
 * Optional extension for HID injectors that can flush multiple events in a single batch write.
 */
interface BatchInputInjectorInterface extends InputInjectorInterface
{
    /**
     * @param list<HidEvent> $events
     */
    public function injectBatch(array $events): void;
}
