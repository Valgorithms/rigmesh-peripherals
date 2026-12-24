<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Driver;

use RuntimeException;
use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Peripherals\Model\InputEventKind;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * Cross-OS process wrapper around the native C11 rigmesh_hid_bridge binary.
 * Uses synchronous line-oriented pipes (proc_open with bypass_shell) and avoids POSIX-only APIs.
 */
final class NativeBridgeInjector implements BatchInputInjectorInterface
{
    private const int MAX_RESPONSE_HISTORY = 32;

    /** @var resource|null */
    private $proc = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    /** @var list<string> */
    private array $lastResponses = [];

    private bool $supportsMoveAbs = true;
    private readonly bool $useNoAck;
    private bool $noAckActive = false;

    public function __construct(
        private readonly string $binaryPath,
        private readonly bool $dryRun = true,
        ?bool $noAck = null,
    ) {
        $this->useNoAck = $noAck ?? !$this->dryRun;
    }

    public function driverName(): string
    {
        return $this->dryRun ? 'native-hid-bridge-dry-run' : 'native-hid-bridge';
    }

    public function provenance(): Provenance
    {
        return $this->dryRun ? Provenance::Simulated : Provenance::Measured;
    }

    public function inject(HidEvent $event): void
    {
        $cmd = $this->formatCommand($event);
        if ($cmd === null) {
            return;
        }
        $this->sendCommand($cmd, expectReply: $event->kind === InputEventKind::ReleaseAll);
    }

    /**
     * Dispatch a batch of HID events using a single pipe write/flush when NOACK mode is active
     * and no ReleaseAll barrier is present; otherwise falls back to sequential inject().
     *
     * @param list<HidEvent> $events
     */
    public function injectBatch(array $events): void
    {
        if ($events === []) {
            return;
        }
        $this->ensureStarted();
        if (!$this->noAckActive) {
            foreach ($events as $event) {
                $this->inject($event);
            }

            return;
        }
        foreach ($events as $event) {
            if ($event->kind === InputEventKind::ReleaseAll) {
                foreach ($events as $ev) {
                    $this->inject($ev);
                }

                return;
            }
        }

        $lines = [];
        foreach ($events as $event) {
            $cmd = $this->formatCommand($event);
            if ($cmd !== null) {
                $lines[] = $cmd;
            }
        }
        if ($lines === []) {
            return;
        }
        $written = @fwrite($this->pipes[0], implode("\n", $lines) . "\n");
        if ($written === false) {
            $this->close();

            return;
        }
        @fflush($this->pipes[0]);
    }

    private function formatCommand(HidEvent $event): ?string
    {
        return match ($event->kind) {
            InputEventKind::KeyDown => "KEY_DOWN {$event->code}",
            InputEventKind::KeyUp => "KEY_UP {$event->code}",
            InputEventKind::PointerMoveRel => "MOVE_REL {$event->dx} {$event->dy}",
            InputEventKind::PointerButton => ($event->pressed ? 'BTN_DOWN ' : 'BTN_UP ') . $event->code,
            InputEventKind::PointerWheel => "WHEEL {$event->wheelX} {$event->wheelY}",
            InputEventKind::GamepadState => sprintf(
                'GAMEPAD %d %d %d %d %d %d %d %d',
                $event->gamepadSlot,
                $event->gamepadButtons,
                $event->axes[0] ?? 0,
                $event->axes[1] ?? 0,
                $event->axes[2] ?? 0,
                $event->axes[3] ?? 0,
                $event->axes[4] ?? 0,
                $event->axes[5] ?? 0,
            ),
            InputEventKind::ReleaseAll => 'RELEASE_ALL',
            InputEventKind::PointerMoveAbs => $this->supportsMoveAbs
                ? 'MOVE_ABS ' . max(0, min(65535, $event->dx)) . ' ' . max(0, min(65535, $event->dy))
                : null,
            InputEventKind::ClipboardSync => null,
        };
    }

    public function releaseAll(): void
    {
        if (is_resource($this->proc)) {
            $this->sendCommand('RELEASE_ALL', expectReply: true);
        }
    }

    /**
     * @return list<string>
     */
    public function lastResponses(): array
    {
        return $this->lastResponses;
    }

    public function isNoAckActive(): bool
    {
        return $this->noAckActive;
    }

    public function close(): void
    {
        $this->noAckActive = false;
        if (!is_resource($this->proc)) {
            return;
        }
        @fwrite($this->pipes[0], "RELEASE_ALL\nQUIT\n");
        @fflush($this->pipes[0]);
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        $this->pipes = [];
        @proc_close($this->proc);
        $this->proc = null;
    }

    private function sendCommand(string $line, bool $expectReply = true): void
    {
        $this->ensureStarted();
        $written = @fwrite($this->pipes[0], $line . "\n");
        if ($written === false) {
            $wasNoAck = $this->noAckActive;
            $this->close();
            if (!$expectReply && $wasNoAck) {
                return;
            }
            throw new RuntimeException("Failed writing command '{$line}' to native HID bridge.");
        }
        @fflush($this->pipes[0]);

        if ($this->noAckActive && !$expectReply) {
            return;
        }

        $reply = fgets($this->pipes[1]);
        if (!is_string($reply)) {
            throw new RuntimeException('Native HID bridge closed stdout unexpectedly.');
        }
        $trimmed = trim($reply);
        $this->lastResponses[] = $trimmed;
        if (count($this->lastResponses) > self::MAX_RESPONSE_HISTORY) {
            array_shift($this->lastResponses);
        }
        if (str_starts_with($trimmed, 'ERR')) {
            if (str_starts_with($line, 'MOVE_ABS ') && str_contains($trimmed, 'unknown_command')) {
                $this->supportsMoveAbs = false;

                return;
            }
            throw new RuntimeException("Native HID bridge rejected command '{$line}': {$trimmed}");
        }
    }

    private function ensureStarted(): void
    {
        if (is_resource($this->proc)) {
            return;
        }
        if (!is_file($this->binaryPath)) {
            throw new RuntimeException("Native HID bridge binary not found: {$this->binaryPath}");
        }

        $cmd = [$this->binaryPath];
        if ($this->dryRun) {
            $cmd[] = '--dry-run';
        }
        $pipes = [];
        $proc = @proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            throw new RuntimeException("Failed to start native HID bridge: {$this->binaryPath}");
        }
        $ready = trim((string) fgets($pipes[1]));
        if (!str_starts_with($ready, 'READY')) {
            $stderr = trim((string) stream_get_contents($pipes[2]));
            foreach ($pipes as $p) {
                @fclose($p);
            }
            @proc_close($proc);
            throw new RuntimeException("Native HID bridge did not report READY (got '{$ready}'): {$stderr}");
        }
        $this->proc = $proc;
        $this->pipes = $pipes;
        $this->noAckActive = false;

        if ($this->useNoAck) {
            @fwrite($pipes[0], "NOACK 1\n");
            @fflush($pipes[0]);
            $ack = trim((string) fgets($pipes[1]));
            $this->noAckActive = ($ack === 'OK NOACK=1');
        }
    }
}
