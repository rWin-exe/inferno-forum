<?php

declare(strict_types=1);

namespace Inferno\Extension;

/**
 * The class an extension names in extension.json ("class"). The board builds
 * it with the container, so its constructor can ask for the board's services.
 * Every method is optional.
 */
abstract class Extension
{
    /**
     * Runs on every request while the extension is turned on, before the
     * page is handled: listen to events, fill template hooks, add commands.
     * Keep it quick; build what you need when an event or page asks for it.
     */
    public function boot(ExtensionContext $context): void
    {
    }

    /** After its migrations ran, when it is installed: add the data it starts with. */
    public function install(ExtensionContext $context): void
    {
    }

    /** After its new migrations ran, when its files were replaced by version $from's successor. */
    public function update(ExtensionContext $context, string $from): void
    {
    }

    /** Before its migrations are undone, when it is uninstalled: remove what they do not (files it stored). */
    public function uninstall(ExtensionContext $context): void
    {
    }
}
