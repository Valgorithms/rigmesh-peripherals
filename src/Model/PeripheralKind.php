<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Model;

enum PeripheralKind: string
{
    case Pointer = 'pointer';
    case Keyboard = 'keyboard';
    case Gamepad = 'gamepad';
    case Clipboard = 'clipboard';
}
