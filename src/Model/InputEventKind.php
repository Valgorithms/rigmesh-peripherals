<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Model;

enum InputEventKind: string
{
    case PointerMoveRel = 'pointer_move_rel';
    case PointerMoveAbs = 'pointer_move_abs';
    case PointerButton = 'pointer_button';
    case PointerWheel = 'pointer_wheel';
    case KeyDown = 'key_down';
    case KeyUp = 'key_up';
    case GamepadState = 'gamepad_state';
    case ClipboardSync = 'clipboard_sync';
    case ReleaseAll = 'release_all';
}
