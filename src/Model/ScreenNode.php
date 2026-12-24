<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Peripherals\Model;

/**
 * Virtual screen topology entry used by FocusRouter for seamless edge-crossing switching.
 */
final readonly class ScreenNode
{
    /**
     * @param array<string, string> $neighbors map of 'left'|'right'|'top'|'bottom' => targetPeerId
     */
    public function __construct(
        public string $peerId,
        public string $label,
        public int $width = 1920,
        public int $height = 1080,
        public array $neighbors = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'peer_id' => $this->peerId,
            'label' => $this->label,
            'width' => $this->width,
            'height' => $this->height,
            'neighbors' => $this->neighbors,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $neighbors = [];
        if (isset($data['neighbors']) && is_array($data['neighbors'])) {
            foreach ($data['neighbors'] as $dir => $target) {
                $d = strtolower((string) $dir);
                if (in_array($d, ['left', 'right', 'top', 'bottom'], true) && (string) $target !== '') {
                    $neighbors[$d] = (string) $target;
                }
            }
        }

        return new self(
            peerId: (string) ($data['peer_id'] ?? ''),
            label: (string) ($data['label'] ?? ''),
            width: max(1, (int) ($data['width'] ?? 1920)),
            height: max(1, (int) ($data['height'] ?? 1080)),
            neighbors: $neighbors,
        );
    }
}
