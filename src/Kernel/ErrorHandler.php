<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use ErrorException;
use Inferno\Support\Logger;

/**
 * What PHP itself complains about: a value that is not there, a file that
 * cannot be written. During development it ends what is running, so nobody
 * overlooks it. In production the page goes on and the log says where it
 * was, once for each place; visitors never see it, even where the server's
 * settings would show such messages in the page.
 */
final class ErrorHandler
{
    private bool $registered = false;
    /** @var array<string, true> places that are in the log */
    private array $logged = [];

    public function __construct(
        private readonly Environment $environment,
        private readonly Logger $logger,
    ) {
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }
        $this->registered = true;

        error_reporting(E_ALL);
        // Some hosts take this function away.
        if (function_exists('ini_set')) {
            ini_set('display_errors', $this->environment->exposesErrors() ? '1' : '0');
        }
        set_error_handler($this->handleError(...));
    }

    public function handleError(int $level, string $message, string $file = '', int $line = 0): bool
    {
        if ((error_reporting() & $level) === 0) {
            return false; // silenced with @
        }
        if (!$this->environment->isProduction()) {
            throw new ErrorException($message, 0, $level, $file, $line);
        }

        $place = "{$file}:{$line}";
        if (!isset($this->logged[$place])) {
            $this->logged[$place] = true;
            $context = ['file' => $file, 'line' => $line];
            // Something a later version of PHP will not do any more works for now.
            in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true)
                ? $this->logger->warning("PHP: {$message}", $context)
                : $this->logger->error("PHP: {$message}", $context);
        }
        return true;
    }
}
