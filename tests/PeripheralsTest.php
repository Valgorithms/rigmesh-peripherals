<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Peripherals\Codec\InputPacketCodec;
use Valgorithms\Rigmesh\Peripherals\Driver\NativeBridgeInjector;
use Valgorithms\Rigmesh\Peripherals\Driver\VirtualInputInjector;
use Valgorithms\Rigmesh\Peripherals\FocusRouter;
use Valgorithms\Rigmesh\Peripherals\InputLeaseManager;
use Valgorithms\Rigmesh\Peripherals\InputStateTracker;
use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Peripherals\Model\InputEventKind;
use Valgorithms\Rigmesh\Peripherals\Model\ScreenNode;
use Valgorithms\Rigmesh\Peripherals\PeripheralClient;
use Valgorithms\Rigmesh\Peripherals\PeripheralServer;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;
use Valgorithms\Rigmesh\Protocol\Enum\PeerTrustTier;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Transport\TcpTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\BlindRelayServer;
use Valgorithms\Rigmesh\Transport\Wan\RelayedTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportClient;

final class PeripheralsTest extends TestCase
{
    public function testHidEventRoundTripScopesRedactionAndBinaryCodec(): void
    {
        $clip = new HidEvent(
            seq: 1,
            timestampUs: 1000,
            kind: InputEventKind::ClipboardSync,
            clipboardBytes: 'super-secret-clipboard-text',
        );
        self::assertSame(CapabilityScope::InputClipboard, $clip->requiredScope());
        $restoredClip = HidEvent::fromArray($clip->toArray());
        self::assertSame('super-secret-clipboard-text', $restoredClip->clipboardBytes);
        $safe = $clip->toSafeSummaryArray();
        self::assertSame(strlen('super-secret-clipboard-text'), $safe['clipboard_bytes_len']);
        self::assertStringNotContainsString('super-secret', (string) json_encode($safe));

        $pad = new HidEvent(
            seq: 42,
            timestampUs: 999_999,
            kind: InputEventKind::GamepadState,
            code: 0,
            dx: -120,
            dy: 45,
            wheelX: -2,
            wheelY: 3,
            pressed: true,
            gamepadSlot: 2,
            gamepadButtons: 0x80010005,
            axes: [-32768, 32767, -1500, 0, 1234, -999],
        );
        self::assertSame(CapabilityScope::InputGamepad, $pad->requiredScope());
        $wire = InputPacketCodec::encode($pad);
        self::assertSame(InputPacketCodec::PACKET_BYTES, strlen($wire));
        $decoded = InputPacketCodec::decode($wire);
        self::assertSame(42, $decoded->seq);
        self::assertSame(999_999, $decoded->timestampUs);
        self::assertSame(InputEventKind::GamepadState, $decoded->kind);
        self::assertSame(-120, $decoded->dx);
        self::assertSame(45, $decoded->dy);
        self::assertSame(-2, $decoded->wheelX);
        self::assertSame(3, $decoded->wheelY);
        self::assertTrue($decoded->pressed);
        self::assertSame(2, $decoded->gamepadSlot);
        self::assertSame(0x80010005, $decoded->gamepadButtons);
        self::assertSame([-32768, 32767, -1500, 0, 1234, -999], $decoded->axes);

        try {
            InputPacketCodec::encode($clip);
            self::fail('Expected ClipboardSync to be rejected by binary UDP codec.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $badMagic = 'XXXX' . substr($wire, 4);
        $this->expectException(RuntimeException::class);
        InputPacketCodec::decode($badMagic);
    }

    public function testInputStateTrackerPanicChordAndReleaseAll(): void
    {
        $tracker = new InputStateTracker();
        $tracker->record('p1', new HidEvent(1, 10, InputEventKind::KeyDown, code: 0xE0, pressed: true));
        $tracker->record('p1', new HidEvent(2, 20, InputEventKind::KeyDown, code: 0xE2, pressed: true));
        self::assertFalse($tracker->isPanicChordActive('p1'));
        $tracker->record('p1', new HidEvent(3, 30, InputEventKind::KeyDown, code: 0x47, pressed: true));
        self::assertTrue($tracker->isPanicChordActive('p1'));
        $tracker->record('p1', new HidEvent(4, 40, InputEventKind::PointerButton, code: 0, pressed: true));
        $tracker->record('p1', new HidEvent(5, 50, InputEventKind::GamepadState, gamepadSlot: 1, gamepadButtons: 4, axes: [100, 0, 0, 0, 0, 0]));

        $releases = $tracker->buildReleaseEvents('p1');
        self::assertCount(5, $releases);
        self::assertSame([], $tracker->heldKeys('p1'));
        self::assertSame(0, $tracker->heldMouseButtons('p1'));
        self::assertSame([], $tracker->activeGamepadSlots('p1'));
    }

    public function testLeaseManagerFocusLockGamepadSlotsAndFocusRouter(): void
    {
        $leases = new InputLeaseManager();
        $l1 = $leases->acquire('p1', 'host', [CapabilityScope::InputKeyboard, CapabilityScope::InputGamepad], NetworkScope::Lan, 300, 60, true, 1000);
        self::assertSame('p1', $leases->activeFocusPeerId(1000));
        self::assertSame(0, $l1->gamepadSlot);

        // Second keyboard/pointer peer rejected while focus locked
        try {
            $leases->acquire('p2', 'host', [CapabilityScope::InputPointer], NetworkScope::Lan, 300, 60, true, 1005);
            self::fail('Expected focus lock conflict.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('focus lock', $e->getMessage());
        }

        // 3 more gamepad-only peers occupy slots 1..3; 5th peer rejected
        $l2 = $leases->acquire('p2', 'host', [CapabilityScope::InputGamepad], NetworkScope::WanDirect, 300, 60, false, 1005);
        $l3 = $leases->acquire('p3', 'host', [CapabilityScope::InputGamepad], NetworkScope::WanDirect, 300, 60, false, 1005);
        $l4 = $leases->acquire('p4', 'host', [CapabilityScope::InputGamepad], NetworkScope::WanDirect, 300, 60, false, 1005);
        self::assertSame([1, 2, 3], [$l2->gamepadSlot, $l3->gamepadSlot, $l4->gamepadSlot]);
        try {
            $leases->acquire('p5', 'host', [CapabilityScope::InputGamepad], NetworkScope::WanDirect, 300, 60, false, 1005);
            self::fail('Expected 5th gamepad slot rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('4 gamepad slots', $e->getMessage());
        }

        // Idle expiry frees p1 focus lock and slot 0
        self::assertFalse($leases->isLeaseActive($l1->leaseId, 1061));
        self::assertNull($leases->activeFocusPeerId(1061));

        // FocusRouter releases previous screen before switching across edge
        $releasedPeers = [];
        $router = new FocusRouter(
            [
                new ScreenNode('desktop', 'Desktop', 2560, 1440, ['right' => 'laptop']),
                new ScreenNode('laptop', 'Laptop', 1920, 1080, ['left' => 'desktop']),
            ],
            'desktop',
            static function (string $old) use (&$releasedPeers): void {
                $releasedPeers[] = $old;
            },
        );
        self::assertSame('laptop', $router->handleEdgeCrossing('right'));
        self::assertSame(['desktop'], $releasedPeers);
        self::assertNull($router->handleEdgeCrossing('top'));
    }

    public function testPeripheralServerLanWanDirectDatagramRelayScopesClipboardAndPanic(): void
    {
        $loop = new StreamSelectLoop();
        $hostId = DeviceIdentity::generate();
        $ownerId = DeviceIdentity::generate();
        $pointerGuestId = DeviceIdentity::generate();

        $injector = new VirtualInputInjector();
        $trust = new TrustStore();
        $trust->trust($ownerId->publicKey, 'owner-client', [
            CapabilityScope::InputPointer,
            CapabilityScope::InputKeyboard,
            CapabilityScope::InputGamepad,
            CapabilityScope::InputClipboard,
        ]);
        $trust->trust(
            $pointerGuestId->publicKey,
            'pointer-guest',
            [CapabilityScope::InputPointer],
            PeerTrustTier::TimeBoxedGuest,
        );

        // Default-closed check
        $closedServer = new PeripheralServer($injector, SharePolicy::localOnly(), $trust);
        try {
            $closedServer->listenTcp($hostId, '127.0.0.1:0', $loop);
            self::fail('Expected default-closed TCP listen rejection.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }

        // Clipboard disabled by default and size-cap checked
        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [
                CapabilityScope::InputPointer,
                CapabilityScope::InputKeyboard,
                CapabilityScope::InputGamepad,
                CapabilityScope::InputClipboard,
            ],
            wanEnabled: true,
            allowGuestSharing: true,
            maxConcurrentGuests: 2,
        );
        $panicPeers = [];
        $server = new PeripheralServer($injector, $policy, $trust, null, null, allowClipboard: false, maxClipboardBytes: 8, localPeerId: $hostId->peerId, onPanic: static function (string $p) use (&$panicPeers): void {
            $panicPeers[] = $p;
        });

        $clipRes = $server->processEvent($ownerId->peerId, new HidEvent(1, 1, InputEventKind::ClipboardSync, clipboardBytes: 'hi'), NetworkScope::Lan);
        self::assertFalse($clipRes['accepted']);
        self::assertStringContainsString('disabled', $clipRes['reason']);

        $clipEnabled = new PeripheralServer(new VirtualInputInjector(), $policy, $trust, null, null, allowClipboard: true, maxClipboardBytes: 4);
        self::assertFalse($clipEnabled->processEvent($ownerId->peerId, new HidEvent(1, 1, InputEventKind::ClipboardSync, clipboardBytes: '12345'), NetworkScope::Lan)['accepted']);
        self::assertTrue($clipEnabled->processEvent($ownerId->peerId, new HidEvent(2, 2, InputEventKind::ClipboardSync, clipboardBytes: '1234'), NetworkScope::Lan)['accepted']);

        // Split scope denial: pointer-only guest denied keyboard
        $kbDenied = $server->processEvent($pointerGuestId->peerId, new HidEvent(1, 1, InputEventKind::KeyDown, code: 0x04, pressed: true), NetworkScope::WanDirect);
        self::assertFalse($kbDenied['accepted']);

        // Stale continuous datagram drop
        self::assertTrue($server->processEvent($ownerId->peerId, new HidEvent(10, 10, InputEventKind::PointerMoveRel, dx: 5, dy: 0), NetworkScope::WanDirect)['accepted']);
        $stale = $server->processEvent($ownerId->peerId, new HidEvent(9, 11, InputEventKind::PointerMoveRel, dx: 1, dy: 0), NetworkScope::WanDirect);
        self::assertFalse($stale['accepted']);
        self::assertTrue($stale['dropped_stale']);

        // Live TCP + UDP datagram + BlindRelay round-trip
        $clientTrust = new TrustStore();
        $clientTrust->trust($hostId->publicKey, 'host', [CapabilityScope::InputPointer, CapabilityScope::InputKeyboard, CapabilityScope::InputGamepad]);

        $tcpAddr = $server->listenTcp($hostId, '127.0.0.1:0', $loop);
        $udpAddr = $server->listenUdp($hostId, '127.0.0.1:0', $loop);
        $relay = new BlindRelayServer(null, $loop);
        $relayUri = $relay->listen('127.0.0.1:0');

        $tcpClient = new PeripheralClient(new TcpTransportClient($tcpAddr, $ownerId, $clientTrust, 3.0, $loop));
        $udpTransport = new UdpTransportClient($udpAddr, $ownerId, $clientTrust, 3.0, $loop);
        $udpClient = new PeripheralClient($udpTransport);
        $relayClient = new PeripheralClient(new RelayedTransportClient($relayUri, $hostId->peerId, $ownerId, $clientTrust, 3.0, $loop));

        $tcpStatus = null;
        $relayStatus = null;
        $leaseOk = null;

        $server->connectRelay($relayUri, $hostId, [], $loop)->then(static function () use ($tcpClient, $udpClient, $relayClient, &$tcpStatus, &$relayStatus, &$leaseOk): void {
            $tcpClient->acquireLease([CapabilityScope::InputKeyboard, CapabilityScope::InputPointer])->then(static function ($lease) use (&$leaseOk, $tcpClient, $udpClient, $relayClient, &$tcpStatus, &$relayStatus): void {
                $leaseOk = $lease;
                $tcpClient->sendEvent(new HidEvent(1, 100, InputEventKind::KeyDown, code: 0x1A, pressed: true))->then(static function () use ($tcpClient, &$tcpStatus): void {
                    $tcpClient->status()->then(static function (array $s) use (&$tcpStatus): void {
                        $tcpStatus = $s;
                    });
                });
                $udpClient->sendEvent(new HidEvent(20, 200, InputEventKind::PointerMoveRel, dx: 12, dy: -4), preferDatagram: true);
                $relayClient->status()->then(static function (array $s) use (&$relayStatus): void {
                    $relayStatus = $s;
                });
            });
        });

        $loop->addTimer(0.5, static function () use ($server, $relay, $udpTransport, $loop): void {
            // Confirm panic chord triggers emergency stop + releaseAll
            $loop->stop();
        });
        $loop->run();

        self::assertNotNull($leaseOk);
        self::assertIsArray($tcpStatus);
        self::assertIsArray($relayStatus);
        self::assertTrue($relayStatus['ok']);

        // Confirm UDP datagram arrived & injected
        $sawMove = false;
        foreach ($injector->injectedEvents() as $ev) {
            if ($ev->kind === InputEventKind::PointerMoveRel && $ev->dx === 12 && $ev->dy === -4) {
                $sawMove = true;
            }
        }
        self::assertTrue($sawMove);

        // Live revoke releases held W key (0x1A)
        $beforeRel = $injector->releaseAllCount();
        $releasedOnRevoke = $server->revokePeer($ownerId->peerId);
        self::assertGreaterThanOrEqual(1, $releasedOnRevoke);
        self::assertGreaterThan($beforeRel, $injector->releaseAllCount());

        // Trigger panic chord Ctrl+Alt+ScrollLock
        $server->processEvent($ownerId->peerId, new HidEvent(30, 300, InputEventKind::KeyDown, code: InputStateTracker::HID_LEFT_CTRL, pressed: true), NetworkScope::Lan);
        $server->processEvent($ownerId->peerId, new HidEvent(31, 301, InputEventKind::KeyDown, code: InputStateTracker::HID_LEFT_ALT, pressed: true), NetworkScope::Lan);
        $server->processEvent($ownerId->peerId, new HidEvent(32, 302, InputEventKind::KeyDown, code: InputStateTracker::HID_SCROLL_LOCK, pressed: true), NetworkScope::Lan);
        self::assertTrue($policy->isEmergencyStopped());
        self::assertSame([$ownerId->peerId], $panicPeers);

        $udpTransport->close();
        $server->close();
        $relay->close();
    }

    public function testNativeBridgeInjectorDryRunEndToEnd(): void
    {
        $root = dirname(__DIR__);
        $candidates = [
            $root . '/native/hid_bridge/build/rigmesh_hid_bridge',
            $root . '/native/hid_bridge/build/Release/rigmesh_hid_bridge.exe',
            $root . '/native/hid_bridge/build/rigmesh_hid_bridge.exe',
        ];
        $bin = null;
        foreach ($candidates as $c) {
            if (is_file($c)) {
                $bin = $c;
                break;
            }
        }
        if ($bin === null) {
            self::markTestSkipped('Native rigmesh_hid_bridge binary not built in this job.');
        }

        $injector = new NativeBridgeInjector($bin, dryRun: true);
        try {
            $injector->inject(new HidEvent(1, 10, InputEventKind::KeyDown, code: 0x04, pressed: true));
            $injector->inject(new HidEvent(2, 20, InputEventKind::PointerMoveRel, dx: 15, dy: -8));
            $injector->inject(new HidEvent(3, 30, InputEventKind::PointerMoveAbs, dx: 32768, dy: 16384));
            $injector->inject(new HidEvent(4, 40, InputEventKind::KeyDown, code: 0x2D, pressed: true));
            $injector->inject(new HidEvent(5, 50, InputEventKind::KeyDown, code: 0x4C, pressed: true));
            $injector->inject(new HidEvent(6, 60, InputEventKind::PointerButton, code: 0, pressed: true));
            $injector->inject(new HidEvent(7, 70, InputEventKind::GamepadState, gamepadSlot: 0, gamepadButtons: 1, axes: [500, 0, 0, 0, 0, 0]));
            $injector->releaseAll();
            $responses = $injector->lastResponses();
            self::assertNotEmpty($responses);
            $joined = implode("\n", $responses);
            self::assertStringContainsString('OK MOVE_ABS x=32768 y=16384', $joined);
            self::assertMatchesRegularExpression('/OK KEY_DOWN hid=45 (?:evdev|scancode)=[1-9]\d*/', $joined);
            self::assertMatchesRegularExpression('/OK KEY_DOWN hid=76 (?:evdev|scancode)=[1-9]\d*/', $joined);
            self::assertStringContainsString('OK RELEASE_ALL released=5', $responses[count($responses) - 1]);
        } finally {
            $injector->close();
        }
    }

    public function testHandleDatagramBatchCoalescesPointerMovesWithoutReordering(): void
    {
        $hostId = DeviceIdentity::generate();
        $ownerId = DeviceIdentity::generate();
        $injector = new VirtualInputInjector();
        $trust = new TrustStore();
        $trust->trust($ownerId->publicKey, 'owner', [
            CapabilityScope::InputPointer,
            CapabilityScope::InputKeyboard,
        ]);
        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [CapabilityScope::InputPointer, CapabilityScope::InputKeyboard],
            wanEnabled: true,
        );
        $server = new PeripheralServer($injector, $policy, $trust, localPeerId: $hostId->peerId);

        $batch = [];
        for ($i = 1; $i <= 20; $i++) {
            $batch[] = [
                'peer_id' => $ownerId->peerId,
                'payload' => InputPacketCodec::encode(new HidEvent($i, $i * 10, InputEventKind::PointerMoveAbs, dx: $i * 100, dy: $i * 200)),
            ];
        }
        $batch[] = [
            'peer_id' => $ownerId->peerId,
            'payload' => InputPacketCodec::encode(new HidEvent(21, 210, InputEventKind::PointerButton, code: 0, pressed: true)),
        ];
        $batch[] = [
            'peer_id' => $ownerId->peerId,
            'payload' => InputPacketCodec::encode(new HidEvent(22, 220, InputEventKind::PointerMoveRel, dx: 5, dy: -3)),
        ];
        $batch[] = [
            'peer_id' => $ownerId->peerId,
            'payload' => InputPacketCodec::encode(new HidEvent(23, 230, InputEventKind::PointerMoveRel, dx: 7, dy: 10)),
        ];
        $batch[] = [
            'peer_id' => $ownerId->peerId,
            'payload' => InputPacketCodec::encode(new HidEvent(24, 240, InputEventKind::PointerButton, code: 0, pressed: false)),
        ];

        $accepted = $server->handleDatagramBatch($batch, NetworkScope::WanDirect);
        self::assertSame(4, $accepted);

        $events = $injector->injectedEvents();
        self::assertCount(4, $events);
        self::assertSame(InputEventKind::PointerMoveAbs, $events[0]->kind);
        self::assertSame(2000, $events[0]->dx);
        self::assertSame(4000, $events[0]->dy);
        self::assertSame(InputEventKind::PointerButton, $events[1]->kind);
        self::assertTrue($events[1]->pressed);
        self::assertSame(InputEventKind::PointerMoveRel, $events[2]->kind);
        self::assertSame(12, $events[2]->dx);
        self::assertSame(7, $events[2]->dy);
        self::assertSame(InputEventKind::PointerButton, $events[3]->kind);
        self::assertFalse($events[3]->pressed);
    }

    public function testNativeBridgeInjectorNoAckMode(): void
    {
        $root = dirname(__DIR__);
        $candidates = [
            $root . '/native/hid_bridge/build/rigmesh_hid_bridge',
            $root . '/native/hid_bridge/build/Release/rigmesh_hid_bridge.exe',
            $root . '/native/hid_bridge/build/rigmesh_hid_bridge.exe',
        ];
        $bin = null;
        foreach ($candidates as $c) {
            if (is_file($c)) {
                $bin = $c;
                break;
            }
        }
        if ($bin === null) {
            self::markTestSkipped('Native rigmesh_hid_bridge binary not built in this job.');
        }

        $injector = new NativeBridgeInjector($bin, dryRun: true, noAck: true);
        try {
            for ($i = 0; $i < 100; $i++) {
                $injector->inject(new HidEvent($i + 1, ($i + 1) * 10, InputEventKind::PointerMoveAbs, dx: $i * 500, dy: $i * 400));
            }
            self::assertTrue($injector->isNoAckActive());
            $injector->inject(new HidEvent(101, 1010, InputEventKind::KeyDown, code: 0x04, pressed: true));
            $injector->inject(new HidEvent(102, 1020, InputEventKind::PointerButton, code: 0, pressed: true));
            $injector->releaseAll();
            $responses = $injector->lastResponses();
            self::assertSame(['OK RELEASE_ALL released=2'], $responses);
        } finally {
            $injector->close();
        }
    }

    public function testNativeBridgeInjectorBatchAndServerBatch(): void
    {
        $root = dirname(__DIR__);
        $envBin = getenv('RIGMESH_HID_BRIDGE_BIN');
        $candidates = [
            is_string($envBin) && $envBin !== '' ? $envBin : '',
            $root . '/native/hid_bridge/build/rigmesh_hid_bridge',
            $root . '/native/hid_bridge/build/Release/rigmesh_hid_bridge.exe',
            $root . '/native/hid_bridge/build/rigmesh_hid_bridge.exe',
        ];
        $bin = null;
        foreach ($candidates as $c) {
            if ($c !== '' && is_file($c)) {
                $bin = $c;
                break;
            }
        }
        if ($bin === null) {
            self::markTestSkipped('Native rigmesh_hid_bridge binary not built in this job.');
        }

        $hostId = DeviceIdentity::generate();
        $ownerId = DeviceIdentity::generate();
        $trust = new TrustStore();
        $trust->trust($ownerId->publicKey, 'owner-batch', [
            CapabilityScope::InputPointer,
            CapabilityScope::InputKeyboard,
        ]);
        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [CapabilityScope::InputPointer, CapabilityScope::InputKeyboard],
            wanEnabled: true,
        );
        $injector = new NativeBridgeInjector($bin, dryRun: true, noAck: true);
        $server = new PeripheralServer($injector, $policy, $trust, localPeerId: $hostId->peerId);

        try {
            $injector->injectBatch([
                new HidEvent(1, 10, InputEventKind::PointerMoveAbs, dx: 1200, dy: 2400),
                new HidEvent(2, 20, InputEventKind::PointerMoveRel, dx: -5, dy: 8),
                new HidEvent(3, 30, InputEventKind::KeyDown, code: 0x04, pressed: true),
                new HidEvent(4, 40, InputEventKind::PointerButton, code: 0, pressed: true),
            ]);
            self::assertTrue($injector->isNoAckActive());
            $injector->releaseAll();
            self::assertSame(['OK RELEASE_ALL released=2'], $injector->lastResponses());

            // Verify ReleaseAll barrier inside injectBatch() falls back cleanly
            $injector->injectBatch([
                new HidEvent(5, 50, InputEventKind::KeyDown, code: 0x05, pressed: true),
                new HidEvent(6, 60, InputEventKind::ReleaseAll),
            ]);
            $lastResp = $injector->lastResponses();
            self::assertSame('OK RELEASE_ALL released=1', end($lastResp));

            // Verify PeripheralServer::handleDatagramBatch() uses injectBatch() and tracks held inputs
            $batch = [
                ['peer_id' => $ownerId->peerId, 'payload' => InputPacketCodec::encode(new HidEvent(10, 100, InputEventKind::PointerMoveAbs, dx: 300, dy: 400))],
                ['peer_id' => $ownerId->peerId, 'payload' => InputPacketCodec::encode(new HidEvent(11, 110, InputEventKind::PointerMoveAbs, dx: 900, dy: 800))],
                ['peer_id' => $ownerId->peerId, 'payload' => InputPacketCodec::encode(new HidEvent(12, 120, InputEventKind::KeyDown, code: 0x06, pressed: true))],
                ['peer_id' => $ownerId->peerId, 'payload' => InputPacketCodec::encode(new HidEvent(13, 130, InputEventKind::PointerButton, code: 0, pressed: true))],
            ];
            self::assertSame(3, $server->handleDatagramBatch($batch, NetworkScope::WanDirect));
            $injector->releaseAll();
            $lastResp = $injector->lastResponses();
            self::assertSame('OK RELEASE_ALL released=2', end($lastResp));
        } finally {
            $injector->close();
        }
    }
}
