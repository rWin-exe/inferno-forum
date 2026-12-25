<?php

declare(strict_types=1);

namespace Inferno\Support\QrCode;

/**
 * Append-only bit sequence (most significant bit first).
 *
 * @internal
 */
final class BitBuffer
{
    /** @var list<int> */
    private array $bits = [];

    public function append(int $value, int $length): void
    {
        for ($i = $length - 1; $i >= 0; $i--) {
            $this->bits[] = ($value >> $i) & 1;
        }
    }

    public function length(): int
    {
        return count($this->bits);
    }

    /**
     * @return list<int> packed bytes; the length must be a multiple of 8
     */
    public function bytes(): array
    {
        $bytes = [];
        foreach (array_chunk($this->bits, 8) as $chunk) {
            $byte = 0;
            foreach ($chunk as $bit) {
                $byte = ($byte << 1) | $bit;
            }
            $bytes[] = $byte << (8 - count($chunk));
        }
        return $bytes;
    }
}
