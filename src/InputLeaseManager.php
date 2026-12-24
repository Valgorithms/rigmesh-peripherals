<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals;

use RuntimeException;
use Valgorithms\Rigmesh\Peripherals\Model\InputLeaseDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;

/**
 * Time-boxed peripheral lease manager enforcing exclusive keyboard/pointer focus lock
 * while allowing up to 4 concurrent gamepad slots (0..3) for local/WAN co-op play.
 */
final class InputLeaseManager
{
    public const int MAX_GAMEPAD_SLOTS = 4;

    /** @var array<string, array{desc: InputLeaseDescriptor, last_activity_unix: int}> */
    private array $leases = [];

    private ?string $exclusiveFocusPeerId = null;

    /** @var array<int, string> slot => peerId */
    private array $gamepadSlots = [];

    /**
     * @param list<CapabilityScope> $grantedScopes
     */
    public function acquire(
        string $peerId,
        string $targetPeerId,
        array $grantedScopes,
        NetworkScope $networkScope = NetworkScope::Lan,
        int $ttlSeconds = 3_600,
        int $idleTimeoutSeconds = 300,
        bool $requestFocusLock = true,
        ?int $nowUnix = null,
    ): InputLeaseDescriptor {
        $now = $nowUnix ?? time();
        $this->pruneExpired($now);

        $wantsFocus = $requestFocusLock && (
            in_array(CapabilityScope::InputKeyboard, $grantedScopes, true)
            || in_array(CapabilityScope::InputPointer, $grantedScopes, true)
        );
        if ($wantsFocus && $this->exclusiveFocusPeerId !== null && $this->exclusiveFocusPeerId !== $peerId) {
            throw new RuntimeException("Keyboard/pointer focus lock is currently held by '{$this->exclusiveFocusPeerId}'.");
        }

        $gamepadSlot = null;
        if (in_array(CapabilityScope::InputGamepad, $grantedScopes, true)) {
            foreach ($this->gamepadSlots as $slot => $ownerPeer) {
                if ($ownerPeer === $peerId) {
                    $gamepadSlot = $slot;
                    break;
                }
            }
            if ($gamepadSlot === null) {
                for ($slot = 0; $slot < self::MAX_GAMEPAD_SLOTS; $slot++) {
                    if (!isset($this->gamepadSlots[$slot])) {
                        $gamepadSlot = $slot;
                        $this->gamepadSlots[$slot] = $peerId;
                        break;
                    }
                }
                if ($gamepadSlot === null) {
                    throw new RuntimeException('All 4 gamepad slots are currently occupied.');
                }
            }
        }

        if ($wantsFocus) {
            $this->exclusiveFocusPeerId = $peerId;
        }

        $leaseId = 'lease_' . bin2hex(random_bytes(8));
        $desc = new InputLeaseDescriptor(
            leaseId: $leaseId,
            peerId: $peerId,
            targetPeerId: $targetPeerId,
            grantedScopes: array_values($grantedScopes),
            networkScope: $networkScope,
            gamepadSlot: $gamepadSlot,
            issuedAtUnix: $now,
            expiresAtUnix: $now + max(1, $ttlSeconds),
            idleTimeoutSeconds: max(1, $idleTimeoutSeconds),
            active: true,
            revoked: false,
        );
        $this->leases[$leaseId] = ['desc' => $desc, 'last_activity_unix' => $now];

        return $desc;
    }

    public function activeFocusPeerId(?int $nowUnix = null): ?string
    {
        $this->pruneExpired($nowUnix ?? time());

        return $this->exclusiveFocusPeerId;
    }

    public function gamepadSlotForPeer(string $peerId, ?int $nowUnix = null): ?int
    {
        $this->pruneExpired($nowUnix ?? time());
        foreach ($this->gamepadSlots as $slot => $ownerPeer) {
            if ($ownerPeer === $peerId) {
                return $slot;
            }
        }

        return null;
    }

    public function touchLease(string $leaseId, ?int $nowUnix = null): void
    {
        if (isset($this->leases[$leaseId])) {
            $this->leases[$leaseId]['last_activity_unix'] = $nowUnix ?? time();
        }
    }

    public function isLeaseActive(string $leaseId, ?int $nowUnix = null): bool
    {
        $now = $nowUnix ?? time();
        $state = $this->leases[$leaseId] ?? null;
        if ($state === null || $state['desc']->revoked || !$state['desc']->active) {
            return false;
        }
        if ($now > $state['desc']->expiresAtUnix) {
            $this->revoke($leaseId);

            return false;
        }
        if ($now - $state['last_activity_unix'] > $state['desc']->idleTimeoutSeconds) {
            $this->revoke($leaseId);

            return false;
        }

        return true;
    }

    public function hasActiveLeaseForPeer(string $peerId, CapabilityScope $scope, ?int $nowUnix = null): bool
    {
        $now = $nowUnix ?? time();
        $this->pruneExpired($now);
        foreach ($this->leases as $state) {
            $desc = $state['desc'];
            if ($desc->peerId === $peerId && $desc->active && !$desc->revoked && in_array($scope, $desc->grantedScopes, true)) {
                $this->touchLease($desc->leaseId, $now);

                return true;
            }
        }

        return false;
    }

    public function revoke(string $leaseId): bool
    {
        $state = $this->leases[$leaseId] ?? null;
        if ($state === null) {
            return false;
        }
        $old = $state['desc'];
        $this->leases[$leaseId]['desc'] = new InputLeaseDescriptor(
            leaseId: $old->leaseId,
            peerId: $old->peerId,
            targetPeerId: $old->targetPeerId,
            grantedScopes: [],
            networkScope: $old->networkScope,
            gamepadSlot: null,
            issuedAtUnix: $old->issuedAtUnix,
            expiresAtUnix: $old->expiresAtUnix,
            idleTimeoutSeconds: $old->idleTimeoutSeconds,
            active: false,
            revoked: true,
        );
        $this->reconcileLocks();

        return true;
    }

    public function revokePeer(string $peerId): int
    {
        $count = 0;
        foreach ($this->leases as $leaseId => $state) {
            if ($state['desc']->peerId === $peerId && !$state['desc']->revoked) {
                $this->revoke($leaseId);
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return list<InputLeaseDescriptor>
     */
    public function activeLeases(?int $nowUnix = null): array
    {
        $this->pruneExpired($nowUnix ?? time());
        $out = [];
        foreach ($this->leases as $state) {
            if ($state['desc']->active && !$state['desc']->revoked) {
                $out[] = $state['desc'];
            }
        }

        return $out;
    }

    private function pruneExpired(int $now): void
    {
        foreach (array_keys($this->leases) as $leaseId) {
            $this->isLeaseActive($leaseId, $now);
        }
    }

    private function reconcileLocks(): void
    {
        $focusStillHeld = false;
        $activeSlots = [];
        foreach ($this->leases as $state) {
            $desc = $state['desc'];
            if (!$desc->active || $desc->revoked) {
                continue;
            }
            if ($this->exclusiveFocusPeerId !== null && $desc->peerId === $this->exclusiveFocusPeerId) {
                if (
                    in_array(CapabilityScope::InputKeyboard, $desc->grantedScopes, true)
                    || in_array(CapabilityScope::InputPointer, $desc->grantedScopes, true)
                ) {
                    $focusStillHeld = true;
                }
            }
            if ($desc->gamepadSlot !== null) {
                $activeSlots[$desc->gamepadSlot] = $desc->peerId;
            }
        }
        if (!$focusStillHeld) {
            $this->exclusiveFocusPeerId = null;
        }
        $this->gamepadSlots = $activeSlots;
    }
}
