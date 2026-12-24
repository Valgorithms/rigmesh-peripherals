<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals;

use React\Promise\PromiseInterface;
use Valgorithms\Rigmesh\Peripherals\Codec\InputPacketCodec;
use Valgorithms\Rigmesh\Peripherals\Model\HidEvent;
use Valgorithms\Rigmesh\Peripherals\Model\InputEventKind;
use Valgorithms\Rigmesh\Peripherals\Model\InputLeaseDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Transport\TransportInterface;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportClient;

/**
 * Transport-agnostic remote peripheral client supporting LAN TCP, WAN direct UDP
 * (with binary RMHI datagram fast-path), and WAN blind relay transports.
 */
final class PeripheralClient
{
    public function __construct(private readonly TransportInterface $transport)
    {
    }

    /**
     * @param list<CapabilityScope> $scopes
     * @return PromiseInterface<InputLeaseDescriptor>
     */
    public function acquireLease(
        array $scopes,
        int $ttlSeconds = 3_600,
        int $idleTimeoutSeconds = 300,
        bool $requestFocusLock = true,
    ): PromiseInterface {
        return $this->transport->sendFrame(new Frame([
            'op' => 'peripheral_lease_acquire',
            'scopes' => array_map(static fn (CapabilityScope $s): string => $s->value, $scopes),
            'ttl_seconds' => $ttlSeconds,
            'idle_timeout_seconds' => $idleTimeoutSeconds,
            'request_focus_lock' => $requestFocusLock,
        ]))->then(static function (Frame $reply): InputLeaseDescriptor {
            /** @var array<string, mixed> $lease */
            $lease = is_array($reply->header['lease'] ?? null) ? $reply->header['lease'] : [];

            return InputLeaseDescriptor::fromArray($lease);
        });
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function releaseLease(?string $leaseId = null): PromiseInterface
    {
        $header = ['op' => 'peripheral_lease_release'];
        if ($leaseId !== null && $leaseId !== '') {
            $header['lease_id'] = $leaseId;
        }

        return $this->transport->sendFrame(new Frame($header))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * Send an HID event over reliable RPC or, when preferDatagram=true on UdpTransportClient,
     * as a compact 54-byte encrypted UDP datagram (ClipboardSync always uses reliable RPC).
     *
     * @return PromiseInterface<array<string, mixed>|null>
     */
    public function sendEvent(HidEvent $event, bool $preferDatagram = false, ?string $applicationId = null): PromiseInterface
    {
        if (
            $preferDatagram
            && $this->transport instanceof UdpTransportClient
            && $event->kind !== InputEventKind::ClipboardSync
        ) {
            $wire = InputPacketCodec::encode($event);

            return $this->transport->sendDatagram($wire)->then(static fn (): ?array => null);
        }

        $header = [
            'op' => 'peripheral_event',
            'event' => $event->toArray(),
        ];
        if ($applicationId !== null && $applicationId !== '') {
            $header['application_id'] = $applicationId;
        }

        return $this->transport->sendFrame(new Frame($header))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function releaseAll(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'peripheral_release_all']))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function status(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'peripheral_status']))
            ->then(static fn (Frame $r): array => $r->header);
    }
}
