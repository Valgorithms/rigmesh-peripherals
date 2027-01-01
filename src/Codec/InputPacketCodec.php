<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Codec;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Peripherals\Model\InputEventKind;

/**
 * Compact 54-byte binary codec for low-latency encrypted UDP peripheral datagrams (RMHI v1).
 * ClipboardSync is intentionally excluded so it always travels over reliable RM01 RPC frames.
 */
final class InputPacketCodec
{
    public const string MAGIC = 'RMHI';
    public const int VERSION = 1;
    public const int PACKET_BYTES = 54;

    private const array KIND_TO_BYTE = [
        'pointer_move_rel' => 1,
        'pointer_move_abs' => 2,
        'pointer_button' => 3,
        'pointer_wheel' => 4,
        'key_down' => 5,
        'key_up' => 6,
        'gamepad_state' => 7,
        'release_all' => 8,
    ];

    private const array BYTE_TO_KIND = [
        1 => InputEventKind::PointerMoveRel,
        2 => InputEventKind::PointerMoveAbs,
        3 => InputEventKind::PointerButton,
        4 => InputEventKind::PointerWheel,
        5 => InputEventKind::KeyDown,
        6 => InputEventKind::KeyUp,
        7 => InputEventKind::GamepadState,
        8 => InputEventKind::ReleaseAll,
    ];

    public static function encode(HidEvent $event): string
    {
        $kindByte = self::KIND_TO_BYTE[$event->kind->value] ?? null;
        if ($kindByte === null) {
            throw new InvalidArgumentException("Event kind '{$event->kind->value}' cannot be sent as a raw UDP datagram.");
        }

        $axes = $event->axes;

        return pack(
            'a4CCJJnCCNNnnnnnnnnnn',
            self::MAGIC,
            self::VERSION,
            $kindByte,
            $event->seq,
            $event->timestampUs,
            $event->code & 0xFFFF,
            $event->pressed ? 1 : 0,
            $event->gamepadSlot & 0xFF,
            $event->dx & 0xFFFFFFFF,
            $event->dy & 0xFFFFFFFF,
            $event->wheelX & 0xFFFF,
            $event->wheelY & 0xFFFF,
            ($event->gamepadButtons >> 16) & 0xFFFF,
            $event->gamepadButtons & 0xFFFF,
            ((int) ($axes[0] ?? 0)) & 0xFFFF,
            ((int) ($axes[1] ?? 0)) & 0xFFFF,
            ((int) ($axes[2] ?? 0)) & 0xFFFF,
            ((int) ($axes[3] ?? 0)) & 0xFFFF,
            ((int) ($axes[4] ?? 0)) & 0xFFFF,
            ((int) ($axes[5] ?? 0)) & 0xFFFF,
        );
    }

    public static function decode(string $packet): HidEvent
    {
        if (strlen($packet) !== self::PACKET_BYTES) {
            throw new RuntimeException('Invalid RMHI datagram length: expected ' . self::PACKET_BYTES . ' bytes, got ' . strlen($packet) . '.');
        }
        if (!str_starts_with($packet, self::MAGIC)) {
            throw new RuntimeException('Invalid RMHI datagram magic.');
        }

        /** @var array<string, int> $u */
        $u = unpack(
            'Cver/Ckind/Jseq/Jts/ncode/Cpressed/Cslot/Ndx/Ndy/nwx/nwy/nbtn_hi/nbtn_lo/na0/na1/na2/na3/na4/na5',
            $packet,
            4,
        );
        if ($u['ver'] !== self::VERSION) {
            throw new RuntimeException("Unsupported RMHI version: {$u['ver']}");
        }

        $kind = self::BYTE_TO_KIND[$u['kind']] ?? null;
        if ($kind === null) {
            throw new RuntimeException("Unknown RMHI event kind byte: {$u['kind']}");
        }

        $gamepadButtons = (($u['btn_hi'] & 0xFFFF) << 16) | ($u['btn_lo'] & 0xFFFF);

        return new HidEvent(
            seq: $u['seq'],
            timestampUs: $u['ts'],
            kind: $kind,
            code: $u['code'],
            dx: self::toSignedInt32($u['dx']),
            dy: self::toSignedInt32($u['dy']),
            wheelX: self::toSignedInt16($u['wx']),
            wheelY: self::toSignedInt16($u['wy']),
            pressed: $u['pressed'] !== 0,
            gamepadSlot: $u['slot'],
            gamepadButtons: $gamepadButtons,
            axes: [
                self::toSignedInt16($u['a0']),
                self::toSignedInt16($u['a1']),
                self::toSignedInt16($u['a2']),
                self::toSignedInt16($u['a3']),
                self::toSignedInt16($u['a4']),
                self::toSignedInt16($u['a5']),
            ],
        );
    }

    private static function toSignedInt32(int $value): int
    {
        $v = $value & 0xFFFFFFFF;

        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    private static function toSignedInt16(int $value): int
    {
        $v = $value & 0xFFFF;

        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }
}
