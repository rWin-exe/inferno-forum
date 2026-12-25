<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use Inferno\Http\Request;
use Inferno\Support\Value;

/**
 * Where the board is: at the top of a website ("https://forum.example"), or
 * in a directory of one ("https://example.com/forum").
 *
 * Inside the board, paths are those of its routes, wherever it is: "/threads/5"
 * (Request::path()). Addresses that leave it, in links, forms, redirects and
 * scripts, begin with that directory: the router and the assets put it there.
 */
final readonly class BoardAddress
{
    /**
     * @param string $origin "https://example.com"
     * @param string $path the directory without a slash at its end, '' at the top of a website
     */
    public function __construct(
        public string $origin,
        public string $path = '',
    ) {
    }

    /** The address in the settings (app.url). */
    public static function of(string $url): self
    {
        return preg_match('~^([^/?#]*//[^/?#]*)([^?#]*)~', trim($url), $m) === 1 ? new self($m[1], rtrim($m[2], '/')) : new self(rtrim($url, '/'));
    }

    /**
     * Where a request found the board, as long as no settings say it. The web
     * server names the script it ran: "/forum/index.php" is a board in /forum,
     * and so is "/forum/public/index.php" for an address without "public",
     * which the .htaccess file above public/ added.
     */
    public static function found(Request $request): self
    {
        $origin = self::of($request->uri->toString())->origin;
        $script = Value::string($request->server['SCRIPT_NAME'] ?? null);
        if (basename($script) !== 'index.php') {
            return new self($origin);
        }
        $directory = rtrim(strtr(dirname($script), '\\', '/'), '/');
        $asked = $request->uri->getPath() . '/';
        foreach ([$directory, str_ends_with($directory, '/public') ? substr($directory, 0, -7) : $directory] as $path) {
            if (str_starts_with($asked, $path . '/')) {
                return new self($origin, $path);
            }
        }
        return new self($origin);
    }

    /** The address of the board itself, without a slash at its end. */
    public function url(): string
    {
        return $this->origin . $this->path;
    }

    /**
     * An address as administrators and members write it, for a link: a path
     * such as "/pages/rules" means the board, wherever it is. Anything else
     * stays as it is.
     */
    public function link(string $address): string
    {
        return preg_match('~^/(?![/\\\\])~', $address) === 1 ? $this->path . $address : $address;
    }
}
