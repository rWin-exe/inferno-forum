<?php

declare(strict_types=1);

namespace Inferno\Support\QrCode;

/**
 * Result of encoding: the chosen version, level and mask plus the module
 * matrix ([row][column], true = dark, no quiet zone).
 */
final readonly class EncodedQr
{
    public int $size;

    /**
     * @param list<list<bool>> $matrix
     */
    public function __construct(
        public int $version,
        public string $ecc,
        public int $mask,
        public array $matrix,
    ) {
        $this->size = count($matrix);
    }
}
