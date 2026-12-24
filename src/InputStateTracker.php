<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals;

use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Peripherals\Model\InputEventKind;

/**
 * Tracks held keys, mouse buttons, and active gamepad slots per peer so any disconnect,
 * focus switch, lease expiry, revocation, or panic chord cleanly releases all held inputs.
 */
final class InputStateTracker
{
    public const int HID_LEFT_CTRL = 0xE0;
    public const int HID_RIGHT_CTRL = 0xE4;
    public const int HID_LEFT_ALT = 0xE2;
    public const int HID_RIGHT_ALT = 0xE6;
    public const int HID_SCROLL_LOCK = 0x47;

    /** @var array<string, array<int, true>> */
    private array $heldKeys = [];

    /** @var array<string, int> */
    private array $heldMouseButtons = [];

    /** @var array<string, array<int, true>> */
    private array $activeGamepads = [];

    private int $syntheticSeq = 1;

    public function record(string $peerId, HidEvent $event): void
    {
        if ($event->kind === InputEventKind::KeyDown) {
            $this->heldKeys[$peerId][$event->code] = true;
        } elseif ($event->kind === InputEventKind::KeyUp) {
            unset($this->heldKeys[$peerId][$event->code]);
        } elseif ($event->kind === InputEventKind::PointerButton) {
            $mask = $this->heldMouseButtons[$peerId] ?? 0;
            $bit = 1 << ($event->code & 31);
            if ($event->pressed) {
                $mask |= $bit;
            } else {
                $mask &= ~$bit;
            }
            $this->heldMouseButtons[$peerId] = $mask;
        } elseif ($event->kind === InputEventKind::GamepadState) {
            $slot = max(0, min(3, $event->gamepadSlot));
            if ($event->gamepadButtons !== 0 || array_filter($event->axes, static fn (int $a): bool => $a !== 0) !== []) {
                $this->activeGamepads[$peerId][$slot] = true;
            } else {
                unset($this->activeGamepads[$peerId][$slot]);
            }
        } elseif ($event->kind === InputEventKind::ReleaseAll) {
            $this->clearPeer($peerId);
        }
    }

    /**
     * @return list<int>
     */
    public function heldKeys(string $peerId): array
    {
        $keys = array_keys($this->heldKeys[$peerId] ?? []);
        sort($keys);

        return $keys;
    }

    public function heldMouseButtons(string $peerId): int
    {
        return $this->heldMouseButtons[$peerId] ?? 0;
    }

    /**
     * @return list<int>
     */
    public function activeGamepadSlots(string $peerId): array
    {
        $slots = array_keys($this->activeGamepads[$peerId] ?? []);
        sort($slots);

        return $slots;
    }

    public function isPanicChordActive(string $peerId): bool
    {
        $keys = $this->heldKeys[$peerId] ?? [];
        $ctrl = isset($keys[self::HID_LEFT_CTRL]) || isset($keys[self::HID_RIGHT_CTRL]);
        $alt = isset($keys[self::HID_LEFT_ALT]) || isset($keys[self::HID_RIGHT_ALT]);
        $scrollLock = isset($keys[self::HID_SCROLL_LOCK]);

        return $ctrl && $alt && $scrollLock;
    }

    /**
     * Build neutralizing KeyUp / PointerButton(up) / zero GamepadState events for a peer and clear state.
     *
     * @return list<HidEvent>
     */
    public function buildReleaseEvents(string $peerId): array
    {
        $events = [];
        $ts = (int) (hrtime(true) / 1_000);

        foreach ($this->heldKeys($peerId) as $keyCode) {
            $events[] = new HidEvent(
                seq: $this->syntheticSeq++,
                timestampUs: $ts,
                kind: InputEventKind::KeyUp,
                code: $keyCode,
                pressed: false,
            );
        }

        $buttons = $this->heldMouseButtons($peerId);
        for ($bit = 0; $bit < 32; $bit++) {
            if (($buttons & (1 << $bit)) !== 0) {
                $events[] = new HidEvent(
                    seq: $this->syntheticSeq++,
                    timestampUs: $ts,
                    kind: InputEventKind::PointerButton,
                    code: $bit,
                    pressed: false,
                );
            }
        }

        foreach ($this->activeGamepadSlots($peerId) as $slot) {
            $events[] = new HidEvent(
                seq: $this->syntheticSeq++,
                timestampUs: $ts,
                kind: InputEventKind::GamepadState,
                gamepadSlot: $slot,
                gamepadButtons: 0,
                axes: [0, 0, 0, 0, 0, 0],
            );
        }

        $this->clearPeer($peerId);

        return $events;
    }

    /**
     * @return array<string, list<HidEvent>>
     */
    public function buildReleaseAllPeers(): array
    {
        $peers = array_unique(array_merge(
            array_keys($this->heldKeys),
            array_keys($this->heldMouseButtons),
            array_keys($this->activeGamepads),
        ));

        $out = [];
        foreach ($peers as $peerId) {
            $evs = $this->buildReleaseEvents($peerId);
            if ($evs !== []) {
                $out[$peerId] = $evs;
            }
        }

        return $out;
    }

    private function clearPeer(string $peerId): void
    {
        unset($this->heldKeys[$peerId], $this->heldMouseButtons[$peerId], $this->activeGamepads[$peerId]);
    }
}
