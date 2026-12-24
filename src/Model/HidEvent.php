<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Model;

use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

/**
 * Normalized OS-agnostic USB HID / pointer / gamepad / clipboard event DTO.
 * Raw clipboard contents are excluded from toSafeSummaryArray() to keep logs/reports clean.
 */
final readonly class HidEvent
{
    /**
     * @param list<int> $axes up to 6 signed 16-bit axis values (-32768..32767)
     */
    public function __construct(
        public int $seq,
        public int $timestampUs,
        public InputEventKind $kind,
        public int $code = 0,
        public int $dx = 0,
        public int $dy = 0,
        public int $wheelX = 0,
        public int $wheelY = 0,
        public bool $pressed = false,
        public int $gamepadSlot = 0,
        public int $gamepadButtons = 0,
        public array $axes = [0, 0, 0, 0, 0, 0],
        public ?string $clipboardBytes = null,
    ) {
    }

    public function requiredScope(): ?CapabilityScope
    {
        return match ($this->kind) {
            InputEventKind::PointerMoveRel,
            InputEventKind::PointerMoveAbs,
            InputEventKind::PointerButton,
            InputEventKind::PointerWheel => CapabilityScope::InputPointer,
            InputEventKind::KeyDown,
            InputEventKind::KeyUp => CapabilityScope::InputKeyboard,
            InputEventKind::GamepadState => CapabilityScope::InputGamepad,
            InputEventKind::ClipboardSync => CapabilityScope::InputClipboard,
            InputEventKind::ReleaseAll => null,
        };
    }

    public function isContinuousState(): bool
    {
        return $this->kind === InputEventKind::PointerMoveRel
            || $this->kind === InputEventKind::PointerMoveAbs
            || $this->kind === InputEventKind::GamepadState;
    }

    /**
     * Full representation for authenticated peer-to-peer RPC frames.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'seq' => $this->seq,
            'timestamp_us' => $this->timestampUs,
            'kind' => $this->kind->value,
            'code' => $this->code,
            'dx' => $this->dx,
            'dy' => $this->dy,
            'wheel_x' => $this->wheelX,
            'wheel_y' => $this->wheelY,
            'pressed' => $this->pressed,
            'gamepad_slot' => $this->gamepadSlot,
            'gamepad_buttons' => $this->gamepadButtons,
            'axes' => array_slice(array_pad(array_map('intval', $this->axes), 6, 0), 0, 6),
            'clipboard_b64' => $this->clipboardBytes !== null ? base64_encode($this->clipboardBytes) : null,
        ];
    }

    /**
     * Redacted summary safe for status, logs, and telemetry (never includes raw clipboard bytes).
     *
     * @return array<string, mixed>
     */
    public function toSafeSummaryArray(): array
    {
        return [
            'seq' => $this->seq,
            'timestamp_us' => $this->timestampUs,
            'kind' => $this->kind->value,
            'code' => $this->code,
            'pressed' => $this->pressed,
            'gamepad_slot' => $this->gamepadSlot,
            'clipboard_bytes_len' => $this->clipboardBytes !== null ? strlen($this->clipboardBytes) : 0,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $kind = InputEventKind::tryFrom((string) ($data['kind'] ?? 'release_all')) ?? InputEventKind::ReleaseAll;
        $axes = [0, 0, 0, 0, 0, 0];
        if (isset($data['axes']) && is_array($data['axes'])) {
            for ($i = 0; $i < 6; $i++) {
                $axes[$i] = (int) ($data['axes'][$i] ?? 0);
            }
        }
        $clipboardBytes = null;
        if (isset($data['clipboard_b64']) && is_string($data['clipboard_b64'])) {
            $decoded = base64_decode($data['clipboard_b64'], true);
            $clipboardBytes = is_string($decoded) ? $decoded : null;
        }

        return new self(
            seq: (int) ($data['seq'] ?? 0),
            timestampUs: (int) ($data['timestamp_us'] ?? 0),
            kind: $kind,
            code: (int) ($data['code'] ?? 0),
            dx: (int) ($data['dx'] ?? 0),
            dy: (int) ($data['dy'] ?? 0),
            wheelX: (int) ($data['wheel_x'] ?? 0),
            wheelY: (int) ($data['wheel_y'] ?? 0),
            pressed: (bool) ($data['pressed'] ?? false),
            gamepadSlot: (int) ($data['gamepad_slot'] ?? 0),
            gamepadButtons: (int) ($data['gamepad_buttons'] ?? 0),
            axes: $axes,
            clipboardBytes: $clipboardBytes,
        );
    }
}
