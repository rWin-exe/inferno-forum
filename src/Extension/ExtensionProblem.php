<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Inferno\I18n\Translator;

/**
 * Why an extension does not run, cannot be installed or refused what was
 * asked of it, as a phrase of the board ("extensions.problem.<key>"), so the
 * Admin control panel says it in the administrator's language.
 */
final readonly class ExtensionProblem
{
    /**
     * @param array<string, string|int> $arguments
     */
    public function __construct(
        public string $key,
        public array $arguments = [],
    ) {
    }

    public function message(Translator $translator): string
    {
        return $translator->get('extensions.problem.' . $this->key, $this->arguments);
    }
}
