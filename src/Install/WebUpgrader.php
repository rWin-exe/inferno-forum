<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Cache\Cache;
use Inferno\Cache\CacheDirectory;
use Inferno\Console\Commands\UpgradeCommand;
use Inferno\Database\Migrator;
use Inferno\Http\Handler;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Paths;
use Inferno\Support\Logger;
use Inferno\System\Leases;
use Inferno\View\Engine;

/**
 * Answers every request while the database lacks changes the code needs,
 * which is the case after new files of the board were deployed. Visitors
 * learn that the board is being updated (503, so search engines come back
 * later); whoever can read the update token from the server's storage
 * directory applies the changes here, without a command line, and the board
 * opens again.
 */
final readonly class WebUpgrader implements Handler
{
    public function __construct(
        private Paths $paths,
        private Engine $view,
        private Translator $translator,
        private ServerToken $token,
        private SchemaState $schema,
        private Migrator $migrator,
        private CacheDirectory $cacheDirectory,
        private Cache $cache,
        private Logger $logger,
        private Leases $leases,
        #[FromConfig('app.url')] private string $url = '',
    ) {
    }

    public function handle(Request $request): Response
    {
        $this->translator->setLocale(SetupPage::locale($request));
        if ($request->isApi()) {
            return new Response(
                (string) json_encode(['error' => $this->translator->get('install.upgrade_api'), 'code' => 'board_updating'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                503,
                ['Content-Type' => 'application/json', 'Retry-After' => '300', 'Cache-Control' => 'no-store'],
            );
        }

        $csrf = SetupPage::csrf($request);
        $errors = [];
        if ($request->method === 'POST') {
            if (!SetupPage::validCsrf($request, $csrf)) {
                $errors['form'] = $this->translator->get('install.error_expired');
            } elseif (!$this->token->matches(ServerToken::UPGRADE, $request->string('token'))) {
                $errors['token'] = $this->translator->get('install.upgrade_error_token', ['file' => ServerToken::UPGRADE]);
            } else {
                return $this->upgrade($request, $csrf);
            }
        }
        return $this->page($request, $csrf, $errors, $errors === [] ? 503 : 422);
    }

    private function upgrade(Request $request, string $csrf): Response
    {
        // One update at a time, even when the button is pressed twice, or on two servers.
        $lock = @fopen($this->paths->storage('upgrade.lock'), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $this->page($request, $csrf, ['form' => $this->translator->get('install.upgrade_running')], 409);
        }
        $lease = null;
        try {
            $lease = $this->leases->acquire(UpgradeCommand::LEASE, 900);
            if ($lease === null) {
                return $this->page($request, $csrf, ['form' => $this->translator->get('install.upgrade_running')], 409);
            }
            $applied = $this->migrator->migrate();
        } catch (\Throwable $e) {
            $this->logger->error('The update failed: ' . $e->getMessage(), ['exception' => $e]);
            return $this->page($request, $csrf, ['form' => $this->translator->get('install.upgrade_failed', ['reason' => mb_substr($e->getMessage(), 0, 500)])], 500);
        } finally {
            if ($lease !== null) {
                $this->leases->release(UpgradeCommand::LEASE, $lease);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        // Compiled templates, routes and phrases may belong to the old files.
        $this->cache->clear();
        $this->cacheDirectory->clear();
        $this->token->delete(ServerToken::UPGRADE);
        $this->logger->info('Database updated in the browser: ' . (implode(', ', $applied) ?: 'nothing to apply'));

        return SetupPage::respond($this->view->render('install/upgraded', [
            'applied' => $applied,
            'url' => $this->url !== '' ? rtrim($this->url, '/') : '/',
            'locale' => $this->translator->locale(),
        ]), $csrf, $request);
    }

    /**
     * @param array<string, string> $errors
     */
    private function page(Request $request, string $csrf, array $errors, int $status): Response
    {
        return SetupPage::respond($this->view->render('install/upgrade', [
            'pending' => count($this->schema->pending()),
            'tokenFile' => ServerToken::UPGRADE,
            'tokenAvailable' => $this->token->get(ServerToken::UPGRADE) !== null,
            'errors' => $errors,
            'csrf' => $csrf,
            'locale' => $this->translator->locale(),
        ]), $csrf, $request, $status, $status === 503 ? ['Retry-After' => '300'] : []);
    }
}
