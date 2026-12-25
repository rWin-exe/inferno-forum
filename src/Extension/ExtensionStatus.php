<?php

declare(strict_types=1);

namespace Inferno\Extension;

/** One extension as the Admin control panel lists it, with what can be done to it. */
final readonly class ExtensionStatus
{
    public function __construct(
        public string $id,
        public ExtensionState $state,
        /** Null when its extension.json is missing or broken. */
        public ?Manifest $manifest,
        /** The version whose migrations ran; null when it is not installed. */
        public ?string $installedVersion,
        /** Whether it is turned on (also while its update is pending or it cannot run). */
        public bool $enabled = false,
        /** Why it cannot be installed, updated or turned on, or why it does not run. */
        public ?ExtensionProblem $problem = null,
    ) {
    }

    public function name(): string
    {
        return $this->manifest !== null ? $this->manifest->name : $this->id;
    }

    public function isInstalled(): bool
    {
        return $this->installedVersion !== null;
    }

    public function canInstall(): bool
    {
        return $this->state === ExtensionState::Available;
    }

    public function canUpdate(): bool
    {
        return $this->state === ExtensionState::UpdatePending && $this->problem?->key === 'update';
    }

    public function canEnable(): bool
    {
        return $this->state === ExtensionState::Disabled && $this->problem === null;
    }

    public function canDisable(): bool
    {
        return $this->isInstalled() && $this->enabled;
    }

    public function canUninstall(): bool
    {
        return $this->isInstalled();
    }
}
