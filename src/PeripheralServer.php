<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals;

use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Peripherals\Codec\InputPacketCodec;
use Valgorithms\Rigmesh\Peripherals\Driver\InputInjectorInterface;
use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Peripherals\Model\InputEventKind;
use Valgorithms\Rigmesh\Protocol\Dto\IceCandidate;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Transport\TcpTransportServer;
use Valgorithms\Rigmesh\Transport\Wan\RelayPeerEndpoint;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportServer;

/**
 * Policy-guarded LAN/WAN remote peripheral host server.
 *
 * Supports:
 * - Encrypted TCP (NetworkScope::Lan) via listenTcp()
 * - Encrypted UDP RPC + 54-byte binary RMHI datagrams (NetworkScope::WanDirect) via listenUdp()
 * - End-to-end encrypted blind relay (NetworkScope::WanRelayed) via connectRelay()
 *
 * Enforces split HID CapabilityScopes, default-disabled clipboard with size cap,
 * stale continuous-state sequence drops, Ctrl+Alt+ScrollLock panic chord emergency stop,
 * live revocation checks, and release-all anti-stuck-input cleanup.
 */
final class PeripheralServer
{
    public const int DEFAULT_MAX_CLIPBOARD_BYTES = 65_536;

    public readonly InputStateTracker $stateTracker;
    public readonly InputLeaseManager $leases;

    private ?TcpTransportServer $tcpServer = null;
    private ?UdpTransportServer $udpServer = null;
    private ?RelayPeerEndpoint $relayEndpoint = null;

    /** @var array<string, array<string, int>> peerId => [eventKind => lastSeq] */
    private array $lastContinuousSeq = [];

    private int $droppedStaleDatagrams = 0;
    private int $panicTriggers = 0;
    private ?string $lastClipboardSha256 = null;
    private int $lastClipboardBytes = 0;

    /** @var (callable(string): void)|null */
    private $onPanic;

    /**
     * @param (callable(string): void)|null $onPanic invoked with triggering peerId when panic chord fires
     */
    public function __construct(
        private readonly InputInjectorInterface $injector,
        private readonly SharePolicy $policy,
        private readonly TrustStore $trustStore,
        ?InputStateTracker $stateTracker = null,
        ?InputLeaseManager $leases = null,
        private readonly bool $allowClipboard = false,
        private readonly int $maxClipboardBytes = self::DEFAULT_MAX_CLIPBOARD_BYTES,
        private readonly string $localPeerId = 'local',
        ?callable $onPanic = null,
    ) {
        $this->stateTracker = $stateTracker ?? new InputStateTracker();
        $this->leases = $leases ?? new InputLeaseManager();
        $this->onPanic = $onPanic;
    }

    public function listenTcp(DeviceIdentity $identity, string $uri = '127.0.0.1:0', ?LoopInterface $loop = null): string
    {
        if (!$this->policy->networkEnabled) {
            throw new RuntimeException('Cannot start peripheral TCP listener: SharePolicy disables network sharing.');
        }

        $server = new TcpTransportServer(
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::Lan),
            loop: $loop,
        );
        $addr = $server->listen($uri);
        $this->tcpServer = $server;

        return $addr;
    }

    public function listenUdp(
        DeviceIdentity $identity,
        string $uri = '127.0.0.1:0',
        ?LoopInterface $loop = null,
        bool $enableStunResponder = false,
    ): string {
        if (!$this->policy->networkEnabled || !$this->policy->wanEnabled) {
            throw new RuntimeException('Cannot start peripheral UDP listener: SharePolicy disables WAN/network sharing.');
        }

        $server = new UdpTransportServer(
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::WanDirect),
            loop: $loop,
            codec: null,
            datagramHandler: function (string $payload, string $peerId): void {
                $this->handleDatagram($payload, $peerId, NetworkScope::WanDirect);
            },
            enableStunResponder: $enableStunResponder,
            datagramBatchHandler: function (array $batch): void {
                $this->handleDatagramBatch($batch, NetworkScope::WanDirect);
            },
        );
        $addr = $server->listen($uri);
        $this->udpServer = $server;

        return $addr;
    }

    /**
     * @param list<IceCandidate> $candidates
     * @return PromiseInterface<void>
     */
    public function connectRelay(
        string $relayUri,
        DeviceIdentity $identity,
        array $candidates = [],
        ?LoopInterface $loop = null,
    ): PromiseInterface {
        if (!$this->policy->networkEnabled || !$this->policy->wanEnabled) {
            throw new RuntimeException('Cannot connect peripheral server to blind relay: SharePolicy disables WAN/network sharing.');
        }

        $endpoint = new RelayPeerEndpoint(
            relayUri: $relayUri,
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::WanRelayed),
            timeoutSeconds: 5.0,
            loop: $loop,
        );
        $this->relayEndpoint = $endpoint;

        return $endpoint->connect($candidates);
    }

    public function isListening(): bool
    {
        return ($this->tcpServer !== null && $this->tcpServer->address() !== null)
            || ($this->udpServer !== null && $this->udpServer->address() !== null)
            || $this->relayEndpoint !== null;
    }

    public function tcpAddress(): ?string
    {
        return $this->tcpServer?->address();
    }

    public function udpAddress(): ?string
    {
        return $this->udpServer?->address();
    }

    public function handleDatagram(string $payload, string $remotePeerId, NetworkScope $networkScope = NetworkScope::WanDirect): bool
    {
        try {
            $event = InputPacketCodec::decode($payload);
        } catch (Throwable) {
            return false;
        }

        $result = $this->processEvent($remotePeerId, $event, $networkScope);

        return $result['accepted'];
    }

    /**
     * Decode and process a batch of encrypted UDP datagrams while coalescing consecutive
     * pointer moves from the same peer (latest-wins for abs, summed delta for rel) without
     * ever reordering across discrete events (clicks, keys, wheel, gamepad, release-all).
     *
     * @param list<array{payload: string, peer_id: string}> $datagrams
     */
    public function handleDatagramBatch(array $datagrams, NetworkScope $networkScope = NetworkScope::WanDirect): int
    {
        /** @var list<array{peer_id: string, event: HidEvent}> $coalesced */
        $coalesced = [];

        foreach ($datagrams as $item) {
            try {
                $event = InputPacketCodec::decode($item['payload']);
            } catch (Throwable) {
                continue;
            }
            $peerId = $item['peer_id'];
            $lastIdx = count($coalesced) - 1;
            if ($lastIdx >= 0 && $coalesced[$lastIdx]['peer_id'] === $peerId) {
                $prev = $coalesced[$lastIdx]['event'];
                if ($prev->kind === InputEventKind::PointerMoveAbs && $event->kind === InputEventKind::PointerMoveAbs) {
                    if ($event->seq >= $prev->seq || $event->seq === 0 || $prev->seq === 0) {
                        $coalesced[$lastIdx]['event'] = $event;
                    }
                    continue;
                }
                if ($prev->kind === InputEventKind::PointerMoveRel && $event->kind === InputEventKind::PointerMoveRel) {
                    $coalesced[$lastIdx]['event'] = new HidEvent(
                        seq: max($prev->seq, $event->seq),
                        timestampUs: max($prev->timestampUs, $event->timestampUs),
                        kind: InputEventKind::PointerMoveRel,
                        dx: max(-2000, min(2000, $prev->dx + $event->dx)),
                        dy: max(-2000, min(2000, $prev->dy + $event->dy)),
                    );
                    continue;
                }
            }
            $coalesced[] = ['peer_id' => $peerId, 'event' => $event];
        }

        if (!$this->injector instanceof \Valgorithms\Rigmesh\Peripherals\Driver\BatchInputInjectorInterface) {
            $accepted = 0;
            foreach ($coalesced as $entry) {
                if ($this->processEvent($entry['peer_id'], $entry['event'], $networkScope)['accepted']) {
                    $accepted++;
                }
            }

            return $accepted;
        }

        $accepted = 0;
        /** @var list<HidEvent> $toInject */
        $toInject = [];
        foreach ($coalesced as $entry) {
            $peerId = $entry['peer_id'];
            $event = $entry['event'];
            $res = $this->validateAndTrackEvent($peerId, $event, $networkScope);
            if ($res['stop_batch']) {
                if ($toInject !== []) {
                    $this->injector->injectBatch($toInject);
                    $toInject = [];
                }
                if ($res['handled_by_release']) {
                    $accepted++;
                }

                return $accepted;
            }
            if ($res['accepted']) {
                $accepted++;
                if ($res['needs_inject']) {
                    $toInject[] = $event;
                }
                if ($res['panic']) {
                    if ($toInject !== []) {
                        $this->injector->injectBatch($toInject);
                        $toInject = [];
                    }
                    $this->triggerPanic($peerId);

                    return $accepted;
                }
            }
        }
        if ($toInject !== []) {
            $this->injector->injectBatch($toInject);
        }

        return $accepted;
    }

    public function handleFrame(Frame $frame, string $remotePeerId, NetworkScope $networkScope = NetworkScope::Lan): Frame
    {
        if ($this->policy->isEmergencyStopped()) {
            $this->releaseAllPeers();

            return new Frame(['error' => 'Emergency stop is active on this machine.']);
        }

        if (!$this->trustStore->isTrusted($remotePeerId)) {
            $this->releasePeer($remotePeerId);

            return new Frame(['error' => 'untrusted, expired, or revoked peer']);
        }

        $op = (string) ($frame->header['op'] ?? '');
        try {
            return match ($op) {
                'peripheral_lease_acquire' => $this->handleLeaseAcquire($frame, $remotePeerId, $networkScope),
                'peripheral_lease_release' => $this->handleLeaseRelease($frame, $remotePeerId),
                'peripheral_event' => $this->handleEventFrame($frame, $remotePeerId, $networkScope),
                'peripheral_release_all' => $this->handleReleaseAllFrame($remotePeerId),
                'peripheral_status' => new Frame(['ok' => true, ...$this->status()]),
                default => new Frame(['error' => "unsupported peripheral op: {$op}"]),
            };
        } catch (Throwable $e) {
            return new Frame(['error' => PrivacySanitizer::sanitizeString($e->getMessage())]);
        }
    }

    /**
     * Process and authorize a single HID event. Returns ['accepted' => bool, 'dropped_stale' => bool, 'reason' => string].
     *
     * @return array{accepted: bool, dropped_stale: bool, reason: string}
     */
    public function processEvent(
        string $remotePeerId,
        HidEvent $event,
        NetworkScope $networkScope = NetworkScope::Lan,
        ?string $applicationId = null,
    ): array {
        $res = $this->validateAndTrackEvent($remotePeerId, $event, $networkScope, $applicationId);
        if (!$res['accepted']) {
            return ['accepted' => false, 'dropped_stale' => $res['dropped_stale'], 'reason' => $res['reason']];
        }
        if ($res['needs_inject']) {
            $this->injector->inject($event);
        }
        if ($res['panic']) {
            $this->triggerPanic($remotePeerId);

            return ['accepted' => true, 'dropped_stale' => false, 'reason' => 'Panic chord triggered emergency stop and released all inputs.'];
        }

        return ['accepted' => true, 'dropped_stale' => false, 'reason' => $res['reason']];
    }

    /**
     * @return array{accepted: bool, dropped_stale: bool, reason: string, needs_inject: bool, panic: bool, stop_batch: bool, handled_by_release: bool}
     */
    private function validateAndTrackEvent(
        string $remotePeerId,
        HidEvent $event,
        NetworkScope $networkScope,
        ?string $applicationId = null,
    ): array {
        if ($this->policy->isEmergencyStopped()) {
            $this->releaseAllPeers();

            return ['accepted' => false, 'dropped_stale' => false, 'reason' => 'Emergency stop is active on this machine.', 'needs_inject' => false, 'panic' => false, 'stop_batch' => true, 'handled_by_release' => false];
        }

        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null || $peer->revoked || $peer->isExpired()) {
            $this->releasePeer($remotePeerId);

            return ['accepted' => false, 'dropped_stale' => false, 'reason' => 'Peer is untrusted, expired, or revoked.', 'needs_inject' => false, 'panic' => false, 'stop_batch' => true, 'handled_by_release' => false];
        }

        if ($event->kind === InputEventKind::ReleaseAll) {
            $this->releasePeer($remotePeerId);

            return ['accepted' => true, 'dropped_stale' => false, 'reason' => 'Released all held inputs for peer.', 'needs_inject' => false, 'panic' => false, 'stop_batch' => true, 'handled_by_release' => true];
        }

        $scope = $event->requiredScope();
        if ($scope === null) {
            return ['accepted' => false, 'dropped_stale' => false, 'reason' => 'Unsupported input event kind.', 'needs_inject' => false, 'panic' => false, 'stop_batch' => false, 'handled_by_release' => false];
        }

        $context = [
            'network_scope' => $networkScope,
        ];
        if ($applicationId !== null && $applicationId !== '') {
            $context['application_id'] = $applicationId;
        }
        $decision = $this->policy->authorize($peer, $scope, $context);
        if (!$decision->allowed) {
            return ['accepted' => false, 'dropped_stale' => false, 'reason' => PrivacySanitizer::sanitizeString($decision->reason), 'needs_inject' => false, 'panic' => false, 'stop_batch' => false, 'handled_by_release' => false];
        }

        // Enforce exclusive keyboard/pointer focus lock when held by another peer.
        if ($scope === CapabilityScope::InputKeyboard || $scope === CapabilityScope::InputPointer) {
            $focusOwner = $this->leases->activeFocusPeerId();
            if ($focusOwner !== null && $focusOwner !== $remotePeerId) {
                return ['accepted' => false, 'dropped_stale' => false, 'reason' => 'Input focus is locked by another peer.', 'needs_inject' => false, 'panic' => false, 'stop_batch' => false, 'handled_by_release' => false];
            }
        }

        // Clipboard requires explicit server opt-in + hard byte cap; never log raw bytes.
        if ($event->kind === InputEventKind::ClipboardSync) {
            if (!$this->allowClipboard) {
                return ['accepted' => false, 'dropped_stale' => false, 'reason' => 'Remote clipboard sync is disabled by default.', 'needs_inject' => false, 'panic' => false, 'stop_batch' => false, 'handled_by_release' => false];
            }
            $bytes = $event->clipboardBytes ?? '';
            if (strlen($bytes) > $this->maxClipboardBytes) {
                return ['accepted' => false, 'dropped_stale' => false, 'reason' => "Clipboard payload exceeds max cap ({$this->maxClipboardBytes} bytes).", 'needs_inject' => false, 'panic' => false, 'stop_batch' => false, 'handled_by_release' => false];
            }
            $this->lastClipboardSha256 = hash('sha256', $bytes);
            $this->lastClipboardBytes = strlen($bytes);

            return ['accepted' => true, 'dropped_stale' => false, 'reason' => 'Clipboard accepted.', 'needs_inject' => true, 'panic' => false, 'stop_batch' => false, 'handled_by_release' => false];
        }

        // Drop stale out-of-order continuous state packets (motion/gamepad), never discrete key/button transitions.
        if ($event->isContinuousState() && $event->seq > 0) {
            $last = $this->lastContinuousSeq[$remotePeerId][$event->kind->value] ?? 0;
            if ($event->seq <= $last) {
                $this->droppedStaleDatagrams++;

                return ['accepted' => false, 'dropped_stale' => true, 'reason' => 'Dropped stale out-of-order continuous event.', 'needs_inject' => false, 'panic' => false, 'stop_batch' => false, 'handled_by_release' => false];
            }
            $this->lastContinuousSeq[$remotePeerId][$event->kind->value] = $event->seq;
        }

        $this->stateTracker->record($remotePeerId, $event);
        $panic = $this->stateTracker->isPanicChordActive($remotePeerId);

        return ['accepted' => true, 'dropped_stale' => false, 'reason' => 'Accepted.', 'needs_inject' => true, 'panic' => $panic, 'stop_batch' => false, 'handled_by_release' => false];
    }

    private function triggerPanic(string $remotePeerId): void
    {
        $this->panicTriggers++;
        $this->releaseAllPeers();
        $this->policy->triggerEmergencyStop();
        if ($this->onPanic !== null) {
            ($this->onPanic)($remotePeerId);
        }
    }

    public function releasePeer(string $peerId): int
    {
        $events = $this->stateTracker->buildReleaseEvents($peerId);
        foreach ($events as $ev) {
            $this->injector->inject($ev);
        }
        unset($this->lastContinuousSeq[$peerId]);

        return count($events);
    }

    public function revokePeer(string $peerId): int
    {
        $this->leases->revokePeer($peerId);
        $released = $this->releasePeer($peerId);
        $this->injector->releaseAll();

        return $released;
    }

    public function releaseAllPeers(): int
    {
        $total = 0;
        foreach ($this->stateTracker->buildReleaseAllPeers() as $events) {
            foreach ($events as $ev) {
                $this->injector->inject($ev);
                $total++;
            }
        }
        $this->lastContinuousSeq = [];
        $this->injector->releaseAll();

        return $total;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return [
            'driver' => $this->injector->driverName(),
            'provenance' => $this->injector->provenance()->value,
            'listening' => $this->isListening(),
            'clipboard_enabled' => $this->allowClipboard,
            'max_clipboard_bytes' => $this->maxClipboardBytes,
            'last_clipboard_bytes' => $this->lastClipboardBytes,
            'last_clipboard_sha256' => $this->lastClipboardSha256,
            'focus_owner_peer_id' => $this->leases->activeFocusPeerId(),
            'active_leases' => count($this->leases->activeLeases()),
            'dropped_stale_datagrams' => $this->droppedStaleDatagrams,
            'panic_triggers' => $this->panicTriggers,
            'emergency_stopped' => $this->policy->isEmergencyStopped(),
        ];
    }

    public function close(): void
    {
        $this->releaseAllPeers();
        if ($this->tcpServer !== null) {
            $this->tcpServer->close();
            $this->tcpServer = null;
        }
        if ($this->udpServer !== null) {
            $this->udpServer->close();
            $this->udpServer = null;
        }
        if ($this->relayEndpoint !== null) {
            $this->relayEndpoint->close();
            $this->relayEndpoint = null;
        }
    }

    private function handleLeaseAcquire(Frame $frame, string $remotePeerId, NetworkScope $networkScope): Frame
    {
        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null) {
            return new Frame(['error' => 'untrusted peer']);
        }
        $rawScopes = $frame->header['scopes'] ?? [];
        if (!is_array($rawScopes) || $rawScopes === []) {
            return new Frame(['error' => 'at least one input scope is required']);
        }
        $authorizedScopes = [];
        foreach ($rawScopes as $val) {
            $scope = CapabilityScope::tryFrom((string) $val);
            if ($scope === null) {
                return new Frame(['error' => "unknown scope: {$val}"]);
            }
            $decision = $this->policy->authorize($peer, $scope, ['network_scope' => $networkScope]);
            if (!$decision->allowed) {
                return new Frame(['error' => PrivacySanitizer::sanitizeString($decision->reason)]);
            }
            $authorizedScopes[] = $scope;
        }

        $lease = $this->leases->acquire(
            peerId: $remotePeerId,
            targetPeerId: $this->localPeerId,
            grantedScopes: $authorizedScopes,
            networkScope: $networkScope,
            ttlSeconds: (int) ($frame->header['ttl_seconds'] ?? 3_600),
            idleTimeoutSeconds: (int) ($frame->header['idle_timeout_seconds'] ?? 300),
            requestFocusLock: (bool) ($frame->header['request_focus_lock'] ?? true),
        );

        return new Frame(['ok' => true, 'lease' => $lease->toArray()]);
    }

    private function handleLeaseRelease(Frame $frame, string $remotePeerId): Frame
    {
        $leaseId = (string) ($frame->header['lease_id'] ?? '');
        $revoked = $leaseId !== '' ? $this->leases->revoke($leaseId) : ($this->leases->revokePeer($remotePeerId) > 0);
        $releasedCount = $this->releasePeer($remotePeerId);

        return new Frame(['ok' => true, 'revoked' => $revoked, 'released_events' => $releasedCount]);
    }

    private function handleEventFrame(Frame $frame, string $remotePeerId, NetworkScope $networkScope): Frame
    {
        $rawEvent = $frame->header['event'] ?? null;
        if (!is_array($rawEvent)) {
            return new Frame(['error' => 'missing event object']);
        }
        $event = HidEvent::fromArray($rawEvent);
        $appId = isset($frame->header['application_id']) ? (string) $frame->header['application_id'] : null;
        $result = $this->processEvent($remotePeerId, $event, $networkScope, $appId);
        if (!$result['accepted'] && !$result['dropped_stale']) {
            return new Frame(['error' => $result['reason']]);
        }

        return new Frame(['ok' => true, 'dropped_stale' => $result['dropped_stale'], 'event' => $event->toSafeSummaryArray()]);
    }

    private function handleReleaseAllFrame(string $remotePeerId): Frame
    {
        $releasedCount = $this->releasePeer($remotePeerId);

        return new Frame(['ok' => true, 'released_events' => $releasedCount]);
    }
}
