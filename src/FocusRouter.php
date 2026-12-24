<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals;

use RuntimeException;
use Valgorithms\Rigmesh\Peripherals\Model\ScreenNode;

/**
 * Multi-screen focus router (Barrier/Synergy-style edge crossing) that always invokes
 * onBeforeSwitch($oldPeerId) before moving input focus so held keys/buttons are released.
 */
final class FocusRouter
{
    /** @var array<string, ScreenNode> */
    private array $screens = [];

    private ?string $activePeerId = null;

    /** @var (callable(string): void)|null */
    private $onBeforeSwitch;

    /**
     * @param list<ScreenNode> $screens
     * @param (callable(string): void)|null $onBeforeSwitch
     */
    public function __construct(array $screens = [], ?string $initialPeerId = null, ?callable $onBeforeSwitch = null)
    {
        $this->onBeforeSwitch = $onBeforeSwitch;
        foreach ($screens as $screen) {
            $this->registerScreen($screen);
        }
        if ($initialPeerId !== null && isset($this->screens[$initialPeerId])) {
            $this->activePeerId = $initialPeerId;
        }
    }

    public function registerScreen(ScreenNode $screen): void
    {
        $this->screens[$screen->peerId] = $screen;
        if ($this->activePeerId === null) {
            $this->activePeerId = $screen->peerId;
        }
    }

    public function activePeerId(): ?string
    {
        return $this->activePeerId;
    }

    public function switchFocus(string $targetPeerId): string
    {
        if (!isset($this->screens[$targetPeerId])) {
            throw new RuntimeException("Unknown screen node '{$targetPeerId}'.");
        }
        $old = $this->activePeerId;
        if ($old !== null && $old !== $targetPeerId && $this->onBeforeSwitch !== null) {
            ($this->onBeforeSwitch)($old);
        }
        $this->activePeerId = $targetPeerId;

        return $targetPeerId;
    }

    /**
     * Switch focus to the screen mapped on the given edge ('left'|'right'|'top'|'bottom'),
     * returning the new active peerId or null if no neighbor is configured on that edge.
     */
    public function handleEdgeCrossing(string $direction): ?string
    {
        if ($this->activePeerId === null) {
            return null;
        }
        $current = $this->screens[$this->activePeerId] ?? null;
        if ($current === null) {
            return null;
        }
        $dir = strtolower($direction);
        $neighbor = $current->neighbors[$dir] ?? null;
        if ($neighbor === null || !isset($this->screens[$neighbor])) {
            return null;
        }

        return $this->switchFocus($neighbor);
    }

    /**
     * @return array<string, mixed>
     */
    public function topologySummary(): array
    {
        return [
            'active_peer_id' => $this->activePeerId,
            'screens' => array_values(array_map(static fn (ScreenNode $s): array => $s->toArray(), $this->screens)),
        ];
    }
}
