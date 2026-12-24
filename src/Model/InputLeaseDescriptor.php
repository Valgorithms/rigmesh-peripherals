<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Model;

use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;

final readonly class InputLeaseDescriptor
{
    /**
     * @param list<CapabilityScope> $grantedScopes
     */
    public function __construct(
        public string $leaseId,
        public string $peerId,
        public string $targetPeerId,
        public array $grantedScopes,
        public NetworkScope $networkScope,
        public ?int $gamepadSlot,
        public int $issuedAtUnix,
        public int $expiresAtUnix,
        public int $idleTimeoutSeconds,
        public bool $active = true,
        public bool $revoked = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'lease_id' => $this->leaseId,
            'peer_id' => $this->peerId,
            'target_peer_id' => $this->targetPeerId,
            'granted_scopes' => array_map(static fn (CapabilityScope $s): string => $s->value, $this->grantedScopes),
            'network_scope' => $this->networkScope->value,
            'gamepad_slot' => $this->gamepadSlot,
            'issued_at_unix' => $this->issuedAtUnix,
            'expires_at_unix' => $this->expiresAtUnix,
            'idle_timeout_seconds' => $this->idleTimeoutSeconds,
            'active' => $this->active,
            'revoked' => $this->revoked,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $scopes = [];
        if (isset($data['granted_scopes']) && is_array($data['granted_scopes'])) {
            foreach ($data['granted_scopes'] as $val) {
                $scope = CapabilityScope::tryFrom((string) $val);
                if ($scope !== null) {
                    $scopes[] = $scope;
                }
            }
        }

        return new self(
            leaseId: (string) ($data['lease_id'] ?? ''),
            peerId: (string) ($data['peer_id'] ?? ''),
            targetPeerId: (string) ($data['target_peer_id'] ?? ''),
            grantedScopes: $scopes,
            networkScope: NetworkScope::tryFrom((string) ($data['network_scope'] ?? 'lan')) ?? NetworkScope::Lan,
            gamepadSlot: isset($data['gamepad_slot']) ? (int) $data['gamepad_slot'] : null,
            issuedAtUnix: (int) ($data['issued_at_unix'] ?? 0),
            expiresAtUnix: (int) ($data['expires_at_unix'] ?? 0),
            idleTimeoutSeconds: (int) ($data['idle_timeout_seconds'] ?? 300),
            active: (bool) ($data['active'] ?? false),
            revoked: (bool) ($data['revoked'] ?? false),
        );
    }
}
