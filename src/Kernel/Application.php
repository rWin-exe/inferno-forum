<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use Closure;
use Inferno\Cache\Cache;
use Inferno\Cache\FileCache;
use Inferno\Database\Connection;
use Inferno\Event\EventDispatcher;
use Inferno\Extension\ExtensionRegistry;
use Inferno\Extension\ExtensionStore;
use Inferno\Http\HttpKernel;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Mail\BounceCollector;
use Inferno\Mail\LogTransport;
use Inferno\Mail\MailLog;
use Inferno\Mail\Mailer;
use Inferno\Mail\PhpMailTransport;
use Inferno\Mail\Pop3Mailbox;
use Inferno\Mail\SmtpTransport;
use Inferno\Mail\Transport;
use Inferno\Routing\RouteCache;
use Inferno\Routing\Router;
use Inferno\Support\LogLevel;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Inferno\System\SystemState;
use Inferno\System\TasksByVisits;
use Inferno\View\Assets;
use Inferno\View\Engine;
use Inferno\View\Hooks;
use Inferno\View\Runtime;
use ReflectionClass;

/**
 * Composition root: loads configuration and wires the service graph.
 * One Application exists per request (FPM) or per test.
 */
final class Application
{
    public const string VERSION = '0.1.0';
    /** The newest database migration this code needs (SchemaVersionTest keeps it in step with database/migrations). */
    public const string SCHEMA = '2026_12_23_001000_search';

    public readonly Container $container;
    public readonly Config $config;
    public readonly Paths $paths;
    public readonly Environment $environment;

    /** @var list<Closure(): void> */
    private array $terminating = [];
    /** Whether the board itself answered, not the installer or the update page. */
    private bool $open = false;

    /**
     * @param array<string, mixed> $overrides config overrides (tests, CLI)
     */
    public function __construct(string $basePath, array $overrides = [])
    {
        $environment = getenv();
        // The container image keeps config/local.php with the board's data, in a volume.
        $this->paths = new Paths($basePath, $environment['INFERNO_LOCAL_CONFIG'] ?? null);
        $this->config = Config::load($this->paths->config(), $overrides, $this->paths->localConfig, $environment);
        $this->environment = Environment::tryFrom(Value::string($this->config->get('app.env', 'production'))) ?? Environment::Production;
        $this->container = new Container($this->config);

        date_default_timezone_set('UTC');
        $this->registerServices();
        Runtime::boot($this->container);
        // Compiled templates, routes and phrases are not checked against their sources in production.
        if ($this->environment->isProduction()) {
            // Cached data may hold objects of classes that changed with the code (in Redis, it is not in that directory).
            new \Inferno\Cache\CacheDirectory($this->paths)->refreshIfOutdated(fn () => $this->container->get(Cache::class)->clear());
        }
    }

    public function handle(Request $request): Response
    {
        // Both see the request as the board does behind a reverse proxy, so that they
        // know about HTTPS (in the container image the proxies come from INFERNO_TRUSTED_PROXIES).
        $proxies = fn (): \Inferno\Http\Middleware\TrustedProxies => $this->container->get(\Inferno\Http\Middleware\TrustedProxies::class);
        if (!$this->isInstalled()) {
            // No configuration yet: every address leads to the installer, which stands where it was found.
            $address = BoardAddress::found($request);
            $this->container->instance(BoardAddress::class, $address);
            return $proxies()->process($request->within($address->path), $this->container->get(\Inferno\Install\WebInstaller::class));
        }
        $request = $request->within($this->container->get(BoardAddress::class)->path);
        if (!$this->schemaIsCurrent()) {
            // New files were deployed and the database lags behind: closed until it is updated.
            return $proxies()->process($request, $this->container->get(\Inferno\Install\WebUpgrader::class));
        }
        $this->open = true;
        return $this->container->get(HttpKernel::class)->handle($request);
    }

    private function schemaIsCurrent(): bool
    {
        if ($this->environment === Environment::Testing) {
            return true;
        }
        try {
            return $this->container->get(\Inferno\Install\SchemaState::class)->isCurrent();
        } catch (\Throwable) {
            // The database cannot be reached: the board reports that itself, with its error page.
            return true;
        }
    }

    /**
     * Registers work to run after the response has been flushed to the
     * client (notification fan-out, search indexing, mail).
     *
     * @param Closure(): void $callback
     */
    public function defer(Closure $callback): void
    {
        $this->terminating[] = $callback;
    }

    /** Drops the work registered so far: a read-only look at the board writes nothing, not even afterwards. */
    public function forgetDeferred(): void
    {
        $this->terminating = [];
    }

    public function terminate(): void
    {
        $tasksDue = $this->open && TasksByVisits::canFollowTheAnswer() && $this->tasksAreDue();
        if ($this->terminating === [] && !$this->queuedJobs() && !$tasksDue) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        $this->runDeferred();
        // Jobs this request queued (e-mails) go out right away; cron or `queue:work`
        // take care of anything left over and of retries. Jobs can leave something for
        // later as well (a batch that approves threads announces them), once.
        for ($round = 0; $round < 2 && $this->queuedJobs(); $round++) {
            try {
                $this->container->get(\Inferno\Queue\JobRunner::class)->run(maxJobs: 25, maxSeconds: 5.0);
            } catch (\Throwable $e) {
                $this->container->get(Logger::class)->error('Running queued jobs failed: ' . $e->getMessage(), ['exception' => $e]);
            }
            if ($this->terminating === []) {
                break;
            }
            $this->runDeferred();
        }
        if ($tasksDue) {
            try {
                $this->container->get(TasksByVisits::class)->run();
            } catch (\Throwable $e) {
                $this->container->get(Logger::class)->error('Running the background tasks after a visit failed: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /** Whether cron has not run for long and this visit is the one to do its work (see TasksByVisits). */
    private function tasksAreDue(): bool
    {
        try {
            return $this->container->get(TasksByVisits::class)->isUpToThisVisit();
        } catch (\Throwable) {
            // The database cannot be reached: the page has said so already.
            return false;
        }
    }

    private function runDeferred(): void
    {
        while ($callback = array_shift($this->terminating)) {
            try {
                $callback();
            } catch (\Throwable $e) {
                $this->container->get(Logger::class)->error('Deferred task failed: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
    }

    private function queuedJobs(): bool
    {
        return $this->container->resolved(\Inferno\Queue\JobQueue::class)
            && $this->container->get(\Inferno\Queue\JobQueue::class)->pushedJobs();
    }

    public function isInstalled(): bool
    {
        return is_file($this->paths->localConfig) || $this->environment === Environment::Testing;
    }

    /**
     * The database settings, with a relative SQLite path taken from the
     * installation directory.
     *
     * @return array<string, mixed>
     */
    private function databaseConfig(): array
    {
        $config = $this->config->map('database');
        if (($config['driver'] ?? null) === 'sqlite' && is_string($config['database'] ?? null)) {
            $config['database'] = $this->paths->absolute($config['database']);
        }
        return $config;
    }

    private function registerServices(): void
    {
        $c = $this->container;
        $c->instance(self::class, $this);
        $c->instance(Container::class, $c);
        $c->instance(Paths::class, $this->paths);
        $c->instance(Environment::class, $this->environment);

        $debug = !$this->environment->isProduction();

        // Request-scoped values are injected by middleware via instance(); resolving them
        // earlier is a bug and must fail loudly rather than autowire an empty object.
        foreach ([Request::class, \Inferno\Session\Session::class, \Inferno\Auth\Visitor::class] as $scoped) {
            $c->singleton($scoped, static fn (): never => throw new \LogicException("{$scoped} is not available before its middleware has run."));
        }

        $c->singleton(Clock::class, static fn (): Clock => new SystemClock());
        $c->singleton(BoardAddress::class, fn (): BoardAddress => BoardAddress::of($this->config->string('app.url', '')));

        // Interface bindings (autowiring cannot guess an implementation).
        $c->bind(\Inferno\Formatter\MentionResolver::class, \Inferno\Forum\MentionResolver::class);
        $c->bind(\Inferno\Push\PushTransport::class, \Inferno\Push\HttpPushTransport::class);
        $c->bind(\Inferno\Webhook\WebhookTransport::class, \Inferno\Webhook\CurlWebhookTransport::class);
        $c->bind(\Inferno\Webhook\HostResolver::class, \Inferno\Webhook\DnsHostResolver::class);
        $c->bind(\Inferno\Media\ImageFetcher::class, \Inferno\Media\CurlImageFetcher::class);
        $c->bind(\Inferno\Media\OembedLookup::class, \Inferno\Media\CurlOembedLookup::class);
        $c->bind(\Inferno\Link\PageFetcher::class, \Inferno\Link\CurlPageFetcher::class);
        $c->bind(\Inferno\Auth\Oidc\OidcHttp::class, \Inferno\Auth\Oidc\CurlOidcHttp::class);
        $c->bind(\Inferno\Discovery\IndexNowTransport::class, \Inferno\Discovery\HttpIndexNowTransport::class);

        $c->singleton(Logger::class, fn (): Logger => new Logger(
            $this->paths->storage('logs'),
            $this->environment->isProduction() ? LogLevel::Info : LogLevel::Debug,
        ));

        // Opened when it is first asked something: pages kept for guests go out without it.
        $c->singleton(Connection::class, fn (): Connection => new ReflectionClass(Connection::class)->newLazyProxy(fn (): Connection => Connection::fromConfig(
            $this->databaseConfig(),
            logging: $debug || (bool) $this->config->get('app.debug_toolbar', false),
        )));

        $c->singleton(\Inferno\Database\Migrator::class, fn (Container $c): \Inferno\Database\Migrator => new \Inferno\Database\Migrator(
            $c->get(Connection::class),
            $this->paths->base('database/migrations'),
            $c->get(Clock::class),
        ));

        $c->singleton(Cache::class, fn (Container $c): Cache => $this->config->get('cache.driver', 'file') === 'redis'
            ? new \Inferno\Cache\RedisCache(
                \Inferno\Redis\RedisClient::fromConfig($this->config->map('cache.redis')),
                Value::string($this->config->get('cache.redis.prefix', 'inferno:')),
                $c->get(\Inferno\Security\Keyring::class),
                $c->get(Logger::class),
            )
            : new FileCache($this->paths->cache('data'), $c->get(Clock::class)));

        $c->singleton(\Inferno\Storage\Stores::class, fn (): \Inferno\Storage\Stores => \Inferno\Storage\Stores::fromConfig($this->config, $this->paths));

        $c->singleton(\Inferno\Cache\GuestPageCache::class, fn (Container $c): \Inferno\Cache\GuestPageCache => new \Inferno\Cache\GuestPageCache(
            $this->paths->cache('pages'),
            // In development, pages carry error details and the debug toolbar. Tests turn it on where they need it.
            $this->environment->isProduction() && !(bool) $this->config->get('app.debug_toolbar', false),
            $c->get(\Inferno\Settings\Settings::class),
            $c->get(\Inferno\Cache\GuestPageVersion::class),
            $c->get(\Inferno\I18n\LocaleNegotiator::class),
            $c->get(Clock::class),
        ));

        $this->registerExtensions($c);

        // Routes, views and phrases include those of the extensions that run; their cached
        // routes and phrases are named for that set, so a change needs no clearing.
        $c->singleton(RouteCache::class, function (Container $c) use ($debug): RouteCache {
            $extensions = $c->get(ExtensionRegistry::class);
            $key = $extensions->cacheKey();
            return new RouteCache(
                $this->paths->base('src'),
                $this->paths->cache('routes' . ($key !== '' ? ".{$key}" : '') . '.php'),
                checkFreshness: $debug,
                extensions: $extensions->controllerSources(),
            );
        });

        $c->singleton(Router::class, static fn (Container $c): Router => new Router($c->get(RouteCache::class)->load(), $c->get(BoardAddress::class)->path));

        $c->singleton(Engine::class, fn (Container $c): Engine => new Engine(
            $this->paths->resources('views'),
            $this->paths->cache('views'),
            checkFreshness: $debug,
            hooks: $c->get(Hooks::class),
            extensionViews: static fn (): array => $c->get(ExtensionRegistry::class)->viewDirectories(),
            // In production a failing extension leaves a gap in the page; elsewhere its author sees the error.
            hookFailed: $this->environment->isProduction()
                ? static function (\Throwable $e, string $owner, string $hook) use ($c): void {
                    $c->get(Logger::class)->error("The extension {$owner} failed in the template hook {$hook}: {$e->getMessage()}", ['exception' => $e]);
                }
                : null,
        ));

        $c->singleton(Translator::class, fn (Container $c): Translator => new Translator(
            $this->paths->resources('lang'),
            $this->paths->cache(),
            Value::string($this->config->get('app.locale', 'en'), 'en'),
            checkFreshness: $debug,
            extensions: static fn (): array => [$c->get(ExtensionRegistry::class)->cacheKey(), $c->get(ExtensionRegistry::class)->languageDirectories()],
            // Before installation there is no database to keep changed texts in.
            overrides: fn (): ?\Inferno\I18n\OverrideSource => $this->isInstalled() ? $c->get(\Inferno\I18n\PhraseOverrides::class) : null,
            pseudoLocales: $this->config->get('app.pseudo_locales') === true,
        ));

        $c->singleton(Assets::class, fn (Container $c): Assets => new Assets(
            $this->paths->public(),
            $this->paths->cache('assets.php'),
            checkFreshness: $debug,
            basePath: $c->get(BoardAddress::class)->path,
        ));

        $c->singleton(Transport::class, fn (): Transport => match ($this->config->get('mail.transport', 'log')) {
            'smtp' => new SmtpTransport(
                host: $this->config->string('mail.smtp.host'),
                port: $this->config->int('mail.smtp.port', 587),
                encryption: $this->config->string('mail.smtp.encryption', 'tls'),
                username: $this->config->string('mail.smtp.username', ''),
                password: $this->config->string('mail.smtp.password', ''),
                timeout: $this->config->int('mail.smtp.timeout', 10),
            ),
            'php' => new PhpMailTransport(),
            default => new LogTransport($this->paths->storage('mail')),
        });

        $c->singleton(Mailer::class, fn (Container $c): Mailer => new Mailer(
            $c->get(Transport::class),
            $c->get(Engine::class),
            Value::string($this->config->get('mail.from_address')),
            Value::string($this->config->get('mail.from_name')),
            $c->get(MailLog::class),
            $c->get(Logger::class),
            returnAddress: $this->config->string('mail.returned.address', ''),
            plusTags: $this->config->get('mail.returned.plus_tags') === true,
        ));

        $c->singleton(BounceCollector::class, fn (Container $c): BounceCollector => new BounceCollector(
            $this->config->string('mail.returned.pop3.host', '') === '' ? null : new Pop3Mailbox(
                host: $this->config->string('mail.returned.pop3.host'),
                port: $this->config->int('mail.returned.pop3.port', 995),
                encryption: $this->config->string('mail.returned.pop3.encryption', 'ssl'),
                username: $this->config->string('mail.returned.pop3.username', ''),
                password: $this->config->string('mail.returned.pop3.password', ''),
            ),
            $c->get(MailLog::class),
            $c->get(SystemState::class),
            $c->get(Clock::class),
        ));

        $c->singleton(HttpKernel::class, fn (Container $c): HttpKernel => new HttpKernel($c, $this->middleware()));
    }

    private function registerExtensions(Container $c): void
    {
        $c->singleton(EventDispatcher::class, fn (Container $c): EventDispatcher => new EventDispatcher(
            $c,
            $c->get(Logger::class),
            // A listener's failure is logged in production; elsewhere it is thrown, for its author to see.
            rethrow: !$this->environment->isProduction(),
        ));

        $c->singleton(Hooks::class, static fn (): Hooks => new Hooks());

        $c->singleton(ExtensionRegistry::class, fn (Container $c): ExtensionRegistry => new ExtensionRegistry(
            rtrim($this->paths->absolute(Value::string($this->config->get('extensions.path', 'extensions'), 'extensions')), '/\\'),
            // Until the board is installed there is nothing to ask; a database without the table throws, which means none.
            fn (): array => $this->isInstalled() ? $c->get(ExtensionStore::class)->enabled() : [],
            $c,
            $c->get(Logger::class),
            safeMode: (bool) $this->config->get('extensions.safe_mode', false),
        ));
    }

    /**
     * Starts the extensions that run, for commands (pages start them in
     * BootExtensions). Not before the board is installed and its database
     * is up to date: an extension may need what the update brings.
     */
    public function bootExtensions(): void
    {
        if ($this->isInstalled() && $this->schemaIsCurrent()) {
            $this->container->get(ExtensionRegistry::class)->boot();
        }
    }

    /**
     * Global middleware, outermost first.
     *
     * @return list<class-string<Middleware>>
     */
    private function middleware(): array
    {
        return [
            \Inferno\Http\Middleware\ExceptionBoundary::class,
            \Inferno\Http\Middleware\TrustedProxies::class,
            \Inferno\Http\Middleware\SecurityHeaders::class,
            \Inferno\Http\Middleware\CacheGuestPages::class,
            \Inferno\Http\Middleware\BootExtensions::class,
            \Inferno\Http\Middleware\StartSession::class,
            \Inferno\Http\Middleware\Authenticate::class,
            \Inferno\Http\Middleware\ShareViewData::class,
            \Inferno\Http\Middleware\RenderErrors::class,
            \Inferno\Http\Middleware\MatchRoute::class,
            \Inferno\Http\Middleware\VerifyCsrfToken::class,
            \Inferno\Http\Middleware\ViewAsGuard::class,
            \Inferno\Http\Middleware\BoardAccess::class,
            \Inferno\Http\Middleware\LegalAcceptance::class,
            \Inferno\Http\Middleware\TrackActivity::class,
        ];
    }
}
