<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Cache\Cache;
use Inferno\Cache\GuestPageCache;
use Inferno\Cache\RedisCache;
use Inferno\Database\Connection;
use Inferno\Discovery\IndexNow;
use Inferno\Http\Request;
use Inferno\I18n\Translator;
use Inferno\Install\Requirements;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Config;
use Inferno\Kernel\Environment;
use Inferno\Kernel\Paths;
use Inferno\Mail\BounceCollector;
use Inferno\Mail\MailLog;
use Inferno\Mail\MailStatus;
use Inferno\Mail\PhpMailTransport;
use Inferno\Media\ImageProxyCache;
use Inferno\Queue\JobQueue;
use Inferno\Redis\RedisException;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Storage\FileRemover;
use Inferno\Storage\Stores;
use Inferno\Support\Ini;
use Inferno\Support\Value;
use Inferno\Validation\Validator;
use Inferno\View\RelativeTime;
use Inferno\View\Runtime;
use Time\Duration;

use function Inferno\View\bytes;

/**
 * The board's health as the Admin control panel shows it: how it is
 * configured, whether its background work runs, and what needs attention,
 * each with a hint how to put it right. Everything is read from this server
 * and the database; nothing is sent anywhere.
 */
final readonly class SystemCheck
{
    /** Cron should run every 5 to 15 minutes; an hour without it is worth a warning. */
    private const int CRON_LATE_SECONDS = 3600;
    private const int PRIVATE_FILES_SECONDS = 900;
    /** Jobs run after each request and with cron; one waiting this long means neither happens. */
    private const int QUEUE_LATE_SECONDS = 900;
    /** Avatars may be this large (see account.avatar_lead). */
    private const int AVATAR_BYTES = 5 * 1024 * 1024;
    /** Measuring tables reads through all of them on SQLite; the result is kept this long. */
    private const int TABLE_SIZES_SECONDS = 3600;
    /** The test file in the store is written at most this often. */
    private const int STORAGE_TEST_SECONDS = 600;

    public function __construct(
        private Config $config,
        private Paths $paths,
        private Environment $environment,
        private Connection $db,
        private Settings $settings,
        private SystemState $state,
        private JobQueue $queue,
        private Requirements $requirements,
        private Clock $clock,
        private Translator $translator,
        private GuestPageCache $guestPages,
        private Cache $cache,
        private ImageProxyCache $images,
        private IndexNow $indexNow,
        private Stores $stores,
        private FileRemover $remover,
        private BackgroundTasks $tasks,
        private MailLog $mailLog,
        private BounceCollector $returnedMail,
        private PrivateFiles $privateFiles,
    ) {
    }

    /**
     * @param bool $quick for the dashboard: what takes long (measuring tables,
     *        writing a test file to the store) is only reported as last found
     * @return array<string, list<Check>> checks by group title
     */
    public function run(Request $request, bool $quick = false): array
    {
        return [
            $this->t('group_board') => $this->board($request),
            $this->t('group_server') => $this->server($request, $quick),
            $this->t('group_database') => $this->database($quick),
            $this->t('group_background') => $this->background(),
            $this->t('group_mail') => $this->mail(),
        ];
    }

    /**
     * @param array<string, list<Check>> $groups
     * @return array{problem: int, warning: int}
     */
    public static function summary(array $groups): array
    {
        $summary = ['problem' => 0, 'warning' => 0];
        foreach ($groups as $checks) {
            foreach ($checks as $check) {
                if (isset($summary[$check->state->value])) {
                    $summary[$check->state->value]++;
                }
            }
        }
        return $summary;
    }

    /**
     * @return list<Check>
     */
    private function board(Request $request): array
    {
        $checks = [new Check($this->t('version'), CheckState::Info, Application::VERSION, $this->t('version_schema', ['schema' => Application::SCHEMA]))];
        // Names only: the values may be passwords.
        $fromEnvironment = Config::environmentNames(getenv());
        if ($fromEnvironment !== []) {
            $checks[] = new Check($this->t('environment'), CheckState::Info, implode(', ', $fromEnvironment), $this->t('environment_hint'));
        }
        $checks[] = $this->environment->isProduction()
            ? new Check($this->t('mode'), CheckState::Ok, $this->t('mode_production'))
            : new Check($this->t('mode'), CheckState::Warning, $this->t('mode_development'), $this->t('mode_development_hint', $this->settingsFile()));
        if ((bool) $this->config->get('app.debug_toolbar', false)) {
            $checks[] = new Check($this->t('debug_toolbar'), CheckState::Warning, $this->t('on'), $this->t('debug_toolbar_hint', $this->settingsFile()));
        }

        $url = rtrim(Value::string($this->config->get('app.url')), '/');
        $parts = parse_url($url);
        $configured = is_array($parts) ? strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '')) : '';
        $reached = strtolower(($request->isSecure() ? 'https' : 'http') . '://' . ($request->header('host') ?? ''));
        $checks[] = match (true) {
            !str_starts_with($url, 'https://') => new Check($this->t('address'), CheckState::Warning, $url, $this->t('address_http_hint', $this->settingsFile())),
            self::withoutDefaultPort($reached) !== self::withoutDefaultPort($configured) => new Check($this->t('address'), CheckState::Warning, $url, $this->t('address_mismatch_hint', ['reached' => $reached])),
            default => new Check($this->t('address'), CheckState::Ok, $url),
        };
        return $checks;
    }

    /**
     * @return list<Check>
     */
    private function server(Request $request, bool $quick): array
    {
        $checks = [new Check('PHP', CheckState::Ok, PHP_VERSION . ' (' . PHP_SAPI . ')')];

        $missing = array_column(array_filter(
            $this->requirements->check(),
            static fn (array $check): bool => str_starts_with($check['check'], 'extension_') && !$check['ok'],
        ), 'subject');
        $checks[] = $missing === []
            ? new Check($this->t('extensions'), CheckState::Ok, $this->t('extensions_ok'))
            : new Check($this->t('extensions'), CheckState::Problem, implode(', ', $missing), $this->t('extensions_hint'));

        $opcache = function_exists('opcache_get_status') ? (@opcache_get_status(false) ?: []) : [];
        if ($opcache['opcache_enabled'] ?? false) {
            $jit = isset($opcache['jit']) && is_array($opcache['jit']) && ($opcache['jit']['enabled'] ?? false) ? $this->t('opcache_jit') : '';
            $checks[] = new Check('OPcache', CheckState::Ok, trim($this->t('on') . ' ' . $jit), ini_get('opcache.validate_timestamps') === '0' ? $this->t('opcache_no_revalidate') : '');
        } else {
            $checks[] = new Check('OPcache', $this->environment->isProduction() ? CheckState::Warning : CheckState::Info, $this->t('off'), $this->t('opcache_hint'));
        }

        if ($this->cache instanceof RedisCache) {
            try {
                $checks[] = new Check($this->t('cache'), CheckState::Ok, $this->cache->describe());
            } catch (RedisException $e) {
                $checks[] = new Check($this->t('cache'), CheckState::Problem, $e->getMessage(), $this->t('cache_redis_hint', $this->settingsFile()));
            }
        } else {
            $checks[] = new Check($this->t('cache'), CheckState::Ok, $this->t('cache_files'));
        }

        $lifetime = $this->guestPages->lifetime();
        $checks[] = new Check($this->t('guest_cache'), $lifetime > 0 ? CheckState::Ok : CheckState::Info, $lifetime > 0 ? $this->t('guest_cache_on', ['seconds' => $lifetime]) : $this->t('off'), $lifetime > 0 ? '' : $this->t('guest_cache_hint'));

        $checks[] = $this->storage($quick);
        $checks[] = $this->imageProxy();
        $linkPreviews = $this->linkPreviews();
        if ($linkPreviews !== null) {
            $checks[] = $linkPreviews;
        }

        $memory = Ini::bytes((string) ini_get('memory_limit'));
        $checks[] = $memory !== -1 && $memory < 128 * 1024 * 1024
            ? new Check($this->t('memory'), CheckState::Warning, bytes($memory), $this->t('memory_hint'))
            : new Check($this->t('memory'), CheckState::Ok, $memory === -1 ? $this->t('unlimited') : bytes($memory));

        $php = Ini::largestUpload();
        $needed = max($this->settings->int(Setting::MaxAttachmentKilobytes) * 1024, self::AVATAR_BYTES);
        $checks[] = $php < $needed
            ? new Check($this->t('uploads'), CheckState::Warning, $this->t('uploads_limited', ['php' => bytes($php), 'needed' => bytes($needed)]), $this->t('uploads_hint'))
            : new Check($this->t('uploads'), CheckState::Ok, $php === PHP_INT_MAX ? $this->t('unlimited') : $this->t('uploads_ok', ['php' => bytes($php)]));

        // Hosting packages may switch both off.
        $free = function_exists('disk_free_space') ? @disk_free_space($this->paths->storage()) : false;
        $total = function_exists('disk_total_space') ? @disk_total_space($this->paths->storage()) : false;
        if ($free !== false && $total !== false && $total > 0) {
            $low = $free < 1024 ** 3 || $free / $total < 0.05;
            $checks[] = new Check($this->t('disk'), $low ? CheckState::Warning : CheckState::Ok, $this->t('disk_free', ['free' => bytes($free), 'total' => bytes($total)]), $low ? $this->t('disk_hint') : '');
        }

        $private = $this->privateFiles($request, $quick);
        if ($private !== null) {
            $checks[] = $private;
        }

        $unwritable = array_values(array_filter(['storage', 'storage/cache', 'storage/logs', 'public/data'], fn (string $directory): bool => !is_writable($this->paths->base($directory))));
        $checks[] = $unwritable === []
            ? new Check($this->t('writable'), CheckState::Ok, $this->t('writable_ok'))
            : new Check($this->t('writable'), CheckState::Problem, implode(', ', array_map(static fn (string $directory): string => $directory . '/', $unwritable)), $this->t('writable_hint'));

        if ($this->environment->isProduction()) {
            $issues = [];
            // On hosting packages all files belong to the user PHP runs as; there is nobody else to give config/ to.
            if (is_writable($this->paths->config()) && !is_writable($this->paths->base('src'))) {
                $issues[] = $this->t('config_writable');
            }
            // Windows keeps access lists instead, which PHP cannot read: it reports 0666 for any file that can be written.
            $permissions = PHP_OS_FAMILY === 'Windows' ? false : @fileperms($this->paths->localConfig);
            $file = ['file' => $this->paths->relative($this->paths->localConfig)];
            if ($permissions !== false && ($permissions & 0o004) !== 0) {
                $issues[] = $this->t('config_readable', $file);
            }
            if ($issues !== []) {
                $checks[] = new Check($this->t('config'), CheckState::Warning, implode(' ', $issues), $this->t('config_hint', $file));
            } elseif (PHP_OS_FAMILY !== 'Windows') {
                // Not claimed where it could not be checked.
                $checks[] = new Check($this->t('config'), CheckState::Ok, $this->t('config_ok'));
            }
        }
        return $checks;
    }

    /**
     * @return list<Check>
     */
    private function database(bool $quick): array
    {
        $driver = $this->db->driver();
        [$engine, $size] = match ($driver) {
            'pgsql' => ['PostgreSQL ' . $this->db->scalar('SHOW server_version'), (int) $this->db->scalar('SELECT pg_database_size(current_database())')],
            'mysql' => ['MariaDB/MySQL ' . $this->db->scalar('SELECT VERSION()'), (int) $this->db->scalar('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()')],
            default => ['SQLite ' . $this->db->scalar('SELECT sqlite_version()'), (int) $this->db->scalar('PRAGMA page_count') * (int) $this->db->scalar('PRAGMA page_size')],
        };
        $checks = [
            new Check($this->t('db_engine'), CheckState::Info, $engine),
            new Check($this->t('db_size'), CheckState::Info, bytes($size)),
        ];
        $largest = $this->largestTables($driver, $quick);
        if ($largest !== []) {
            $checks[] = new Check($this->t('db_largest'), CheckState::Info, implode(' · ', array_map(
                static fn (string $table, int $bytes): string => $table . ' ' . bytes($bytes),
                array_keys($largest),
                $largest,
            )));
        }
        if ($driver === 'mysql') {
            $memory = (int) $this->db->scalar('SELECT @@innodb_buffer_pool_size');
            $index = $largest['search_index'] ?? 0;
            if ($index > $memory) {
                $checks[] = new Check($this->t('db_memory'), CheckState::Info, $this->t('db_memory_small', ['memory' => bytes($memory), 'index' => bytes($index)]), $this->t('db_memory_hint'));
            }
        }
        $checks[] = $this->backup();
        if ($driver === 'sqlite') {
            $mode = strtolower((string) $this->db->scalar('PRAGMA journal_mode'));
            $checks[] = match ($mode) {
                'wal' => new Check($this->t('db_journal'), CheckState::Ok, 'WAL'),
                'memory' => new Check($this->t('db_journal'), CheckState::Info, $this->t('db_in_memory')),
                default => new Check($this->t('db_journal'), CheckState::Warning, strtoupper($mode), $this->t('db_journal_hint')),
            };
        }
        return $checks;
    }

    /**
     * The five largest tables with their indexes, in bytes; kept for an hour.
     * Nothing where the database cannot tell (SQLite built without dbstat).
     *
     * @return array<string, int>
     */
    private function largestTables(string $driver, bool $quick): array
    {
        $sizes = $quick ? $this->cache->get('system.table_sizes') : $this->cache->remember('system.table_sizes', Duration::fromSeconds(self::TABLE_SIZES_SECONDS), function () use ($driver): array {
            try {
                $rows = match ($driver) {
                    'pgsql' => $this->db->select("SELECT c.relname AS name, pg_total_relation_size(c.oid) AS size FROM pg_class c INNER JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind = 'r' AND n.nspname = current_schema() ORDER BY size DESC LIMIT 5"),
                    'mysql' => $this->db->select('SELECT table_name AS name, data_length + index_length AS size FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY size DESC LIMIT 5'),
                    default => $this->db->select('SELECT m.tbl_name AS name, SUM(s.pgsize) AS size FROM dbstat s INNER JOIN sqlite_master m ON m.name = s.name GROUP BY m.tbl_name ORDER BY size DESC LIMIT 5'),
                };
            } catch (\Throwable) {
                return [];
            }
            $sizes = [];
            foreach ($rows as $row) {
                $sizes[Value::string($row['name'] ?? null)] = Value::int($row['size'] ?? null);
            }
            return $sizes;
        });
        $largest = [];
        foreach (Value::map($sizes) as $table => $bytes) {
            $largest[(string) $table] = Value::int($bytes);
        }
        return $largest;
    }

    /**
     * Whether settings, database and logs can be fetched from the web, asked
     * anew at most once in a while; null where the web server knows only
     * public/ and there is nothing to ask, and for the dashboard as long as
     * nobody has looked here.
     */
    private function privateFiles(Request $request, bool $quick): ?Check
    {
        $address = $this->privateFiles->address($request, 'storage/');
        if ($address === null) {
            return null;
        }
        $found = $this->cache->get('system.private_files');
        if (!is_string($found)) {
            if ($quick) {
                return null;
            }
            $found = $this->privateFiles->check($request)->name;
            $this->cache->set('system.private_files', $found, Duration::fromSeconds(self::PRIVATE_FILES_SECONDS));
        }
        return match ($found) {
            Reach::Hidden->name => new Check($this->t('private_files'), CheckState::Ok, $this->t('private_files_ok')),
            Reach::Exposed->name => new Check($this->t('private_files'), CheckState::Problem, $this->t('private_files_exposed'), $this->t('private_files_hint')),
            default => new Check($this->t('private_files'), CheckState::Info, $this->t('private_files_unknown'), $this->t('private_files_look', ['address' => $address])),
        };
    }

    /** When the last backup was made with bin/inferno backup; a week ago or more is worth a look. */
    private function backup(): Check
    {
        $last = \Inferno\Support\Value::map(json_decode($this->state->get(\Inferno\Backup\BackupWriter::STATE) ?? '', true));
        $at = \Inferno\Support\Value::int($last['at'] ?? null);
        if ($at === 0) {
            return new Check($this->t('backup'), CheckState::Info, $this->t('backup_never'), $this->t('backup_hint'));
        }
        $detail = $this->t('backup_last', [
            'ago' => $this->ago($at),
            'size' => bytes(\Inferno\Support\Value::int($last['size'] ?? null)),
            'files' => \Inferno\Support\Value::bool($last['files'] ?? null) ? 'yes' : 'no',
            'encrypted' => \Inferno\Support\Value::bool($last['encrypted'] ?? null) ? 'yes' : 'no',
        ]);
        return $this->clock->timestamp() - $at > 7 * 86_400
            ? new Check($this->t('backup'), CheckState::Warning, $detail, $this->t('backup_hint'))
            : new Check($this->t('backup'), CheckState::Ok, $detail);
    }

    /**
     * @return list<Check>
     */
    private function background(): array
    {
        $now = $this->clock->timestamp();
        $finished = $this->state->get(SystemState::CRON_FINISHED_AT);
        $visited = $this->state->get(SystemState::VISIT_FINISHED_AT);
        if ($visited !== null && (int) $visited > (int) $finished && $now - (int) $finished > self::CRON_LATE_SECONDS) {
            $checks = [new Check($this->t('cron'), CheckState::Info, $this->t('cron_visits', ['ago' => $this->ago((int) $visited)]), $this->t('cron_visits_hint'))];
        } elseif ($finished === null) {
            $checks = [new Check($this->t('cron'), CheckState::Problem, $this->t('cron_never'), $this->cronHint())];
        } else {
            $late = $now - (int) $finished > self::CRON_LATE_SECONDS;
            $detail = $this->t('cron_last', ['ago' => $this->ago((int) $finished), 'seconds' => round((int) $this->state->get(SystemState::CRON_DURATION_MS) / 1000, 1)]);
            $checks = [new Check($this->t('cron'), $late ? CheckState::Warning : CheckState::Ok, $detail, $late ? $this->cronHint() : '')];
        }
        $failing = $this->tasks->failing();
        if ($failing !== []) {
            $checks[] = new Check($this->t('tasks_failing'), CheckState::Warning, $this->t('tasks_failing_list', [
                'count' => count($failing),
                'tasks' => implode(', ', array_map(fn (string $key): string => $this->t('task_' . $key), $failing)),
            ]), $this->t('tasks_failing_hint'));
        }

        $stats = $this->queue->stats();
        $oldest = $this->queue->oldestWaitingSince();
        $checks[] = match (true) {
            $oldest !== null && $now - $oldest > self::QUEUE_LATE_SECONDS => new Check($this->t('queue'), CheckState::Warning, $this->t('queue_late', ['count' => $stats['pending'], 'ago' => $this->ago($oldest)]), $this->t('queue_late_hint')),
            default => new Check($this->t('queue'), CheckState::Ok, $this->t('queue_waiting', ['count' => $stats['pending']])),
        };
        if ($stats['failed'] > 0) {
            $checks[] = new Check($this->t('queue_failed'), CheckState::Warning, $this->t('queue_failed_count', ['count' => $stats['failed']]), $this->t('queue_failed_hint'));
        }
        $checks[] = $this->indexNow();
        $turnedOff = (int) $this->db->scalar("SELECT COUNT(*) FROM webhooks WHERE disabled_reason <> ''");
        if ($turnedOff > 0) {
            $checks[] = new Check($this->t('webhooks_off'), CheckState::Warning, $this->t('webhooks_off_count', ['count' => $turnedOff]), $this->t('webhooks_off_hint'));
        }
        return $checks;
    }

    /** Whether search engines hear about changes, and how the last submission went. */
    private function indexNow(): Check
    {
        if (!$this->indexNow->isEnabled()) {
            return new Check($this->t('indexnow'), CheckState::Info, $this->t('indexnow_off'));
        }
        $last = $this->indexNow->lastRun();
        return match (true) {
            $last === null => new Check($this->t('indexnow'), CheckState::Info, $this->t('indexnow_waiting')),
            $last['status'] === 200 || $last['status'] === 202 => new Check($this->t('indexnow'), CheckState::Ok, $this->t('indexnow_sent', ['ago' => $this->ago($last['at']), 'count' => $last['count']])),
            $last['status'] === 0 => new Check($this->t('indexnow'), CheckState::Warning, $this->t('indexnow_unreachable', ['ago' => $this->ago($last['at'])]), $this->t('indexnow_retry_hint')),
            IndexNow::isTransient($last['status']) => new Check($this->t('indexnow'), CheckState::Warning, $this->t('indexnow_busy', ['ago' => $this->ago($last['at']), 'status' => $last['status']]), $this->t('indexnow_retry_hint')),
            default => new Check($this->t('indexnow'), CheckState::Warning, $this->t('indexnow_refused', ['ago' => $this->ago($last['at']), 'status' => $last['status'], 'count' => $last['count']]), $this->t('indexnow_refused_hint', $this->settingsFile())),
        };
    }

    /**
     * @return list<Check>
     */
    private function mail(): array
    {
        $checks = [];
        if ($this->config->get('mail.transport', 'log') === 'php') {
            $checks[] = PhpMailTransport::isAvailable()
                ? new Check($this->t('mail'), CheckState::Ok, $this->t('mail_php'))
                : new Check($this->t('mail'), CheckState::Problem, $this->t('mail_php_off'), $this->t('mail_log_hint', $this->settingsFile()));
        } elseif ($this->config->get('mail.transport', 'log') === 'smtp') {
            $checks[] = new Check($this->t('mail'), CheckState::Ok, $this->t('mail_smtp', [
                'host' => Value::string($this->config->get('mail.smtp.host')),
                'port' => Value::string($this->config->get('mail.smtp.port')),
                'encryption' => strtoupper(Value::string($this->config->get('mail.smtp.encryption'), 'none')),
            ]));
        } else {
            $checks[] = new Check($this->t('mail'), $this->environment->isProduction() ? CheckState::Problem : CheckState::Info, $this->t('mail_log'), $this->t('mail_log_hint', $this->settingsFile()));
        }

        $from = Value::string($this->config->get('mail.from_address'));
        $domain = strtolower(substr($from, (int) strrpos($from, '@') + 1));
        $checks[] = !Validator::isEmail($from) || in_array($domain, ['localhost', 'example.com', 'example.org'], true) || str_ends_with($domain, '.local')
            ? new Check($this->t('mail_from'), CheckState::Warning, $from, $this->t('mail_from_hint', $this->settingsFile()))
            : new Check($this->t('mail_from'), CheckState::Ok, $from);

        $totals = $this->mailLog->totals($this->clock->timestamp() - 86_400);
        $handed = $totals[MailStatus::Sent->value] + $totals[MailStatus::Bounced->value];
        $failed = $totals[MailStatus::Failed->value];
        if ($handed + $failed > 0) {
            $checks[] = $failed > $handed
                ? new Check($this->t('mail_day'), CheckState::Problem, $this->t('mail_day_failed', ['failed' => $failed, 'sent' => $handed]), $this->t('mail_day_hint'))
                : new Check($this->t('mail_day'), $failed > 0 ? CheckState::Warning : CheckState::Ok, $this->t($failed > 0 ? 'mail_day_failed' : 'mail_day_sent', ['failed' => $failed, 'sent' => $handed]), $failed > 0 ? $this->t('mail_day_hint') : '');
        }
        $visit = $this->returnedMail->last();
        $checks[] = match (true) {
            !$this->returnedMail->hasMailbox() => new Check($this->t('mail_returned'), CheckState::Info, $this->t('mail_returned_off'), $this->t('mail_returned_hint', $this->settingsFile())),
            $visit === null => new Check($this->t('mail_returned'), CheckState::Info, $this->t('mail_returned_waiting')),
            $visit['error'] !== '' => new Check($this->t('mail_returned'), CheckState::Warning, $visit['error'], $this->t('mail_returned_hint', $this->settingsFile())),
            default => new Check($this->t('mail_returned'), CheckState::Ok, $this->t('mail_returned_read', ['ago' => $this->ago($visit['at'])])),
        };

        $checks[] = extension_loaded('curl')
            ? new Check($this->t('push'), CheckState::Ok, $this->t('push_ok'))
            : new Check($this->t('push'), CheckState::Warning, $this->t('push_curl'), $this->t('push_curl_hint'));
        return $checks;
    }

    /** How images from other sites reach readers, and what the board keeps of them. */
    private function storage(bool $quick): Check
    {
        if ($this->stores->problem !== '') {
            return new Check($this->t('storage'), CheckState::Problem, $this->stores->problem, $this->t('storage_problem_hint', $this->settingsFile()));
        }
        $where = $this->stores->remote ? $this->t('storage_bucket', ['bucket' => (string) $this->stores->s3?->address()]) : $this->t('storage_local');
        $error = $this->storageTest($quick);
        if ($error !== '') {
            return new Check($this->t('storage'), CheckState::Problem, $where . ' ' . $this->t('storage_test_failed', ['error' => $error]), $this->t('storage_test_hint'));
        }
        $waiting = $this->remover->waiting();
        return $waiting > 0
            ? new Check($this->t('storage'), CheckState::Warning, $where, $this->t('storage_waiting', ['count' => $waiting]))
            : new Check($this->t('storage'), CheckState::Ok, $where, $this->t('storage_hint'));
    }

    /**
     * Writes, reads back and removes a small file in the attachments store;
     * what went wrong, or '' when all of it worked (or it was not tried). Done at most every ten
     * minutes, and not for the dashboard, which shows the last result: a
     * bucket that cannot be reached would hold up the page until it times out.
     */
    private function storageTest(bool $quick): string
    {
        if ($quick) {
            return Value::string($this->cache->get('system.storage_test'));
        }
        return Value::string($this->cache->remember('system.storage_test', Duration::fromSeconds(self::STORAGE_TEST_SECONDS), function (): string {
            $key = 'status-check-' . bin2hex(random_bytes(8)) . '.txt';
            $contents = 'Written by the system status of Inferno Forum at ' . $this->clock->timestamp() . '.';
            try {
                $this->stores->attachments->putContents($key, $contents, 'text/plain');
                $read = $this->stores->attachments->get($key);
                $this->stores->attachments->delete($key);
                return match (true) {
                    $read === null => $this->t('storage_test_unread'),
                    $read !== $contents => $this->t('storage_test_changed'),
                    $this->stores->attachments->exists($key) => $this->t('storage_test_kept'),
                    default => '',
                };
            } catch (\Throwable $e) {
                return $e->getMessage();
            }
        }));
    }

    private function imageProxy(): Check
    {
        $mode = $this->settings->string(Setting::ExternalImages);
        if ($mode !== 'proxy') {
            return new Check($this->t('image_proxy'), CheckState::Info, $this->t('image_proxy_' . ($mode === 'consent' ? 'consent' : 'links')));
        }
        if (!function_exists('curl_init')) {
            return new Check($this->t('image_proxy'), CheckState::Problem, $this->t('image_proxy_curl'), $this->t('image_proxy_curl_hint'));
        }
        $usage = $this->images->usage();
        return new Check($this->t('image_proxy'), CheckState::Ok, $this->t('image_proxy_on', ['count' => $usage['images'], 'size' => bytes($usage['bytes'])]));
    }

    /** Reading the pages that members link to needs cURL; without cards for them there is nothing to check. */
    private function linkPreviews(): ?Check
    {
        if (!in_array($this->settings->string(Setting::LinkPreviews), ['text', 'pictures'], true)) {
            return null;
        }
        return function_exists('curl_init')
            ? new Check($this->t('link_previews'), CheckState::Ok, $this->t('link_previews_on', ['count' => (int) $this->db->scalar("SELECT COUNT(*) FROM link_previews WHERE title <> ''")]))
            : new Check($this->t('link_previews'), CheckState::Problem, $this->t('image_proxy_curl'), $this->t('link_previews_curl_hint'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function t(string $key, array $parameters = []): string
    {
        return $this->translator->get('system.' . $key, $parameters);
    }

    /**
     * How to get cron running: in the container image it runs by itself, and
     * the container's log says why it does not.
     */
    private function cronHint(): string
    {
        $interval = $this->config->get('cron.container_interval');
        return is_int($interval) ? $this->t('cron_container_hint', ['minutes' => intdiv($interval + 30, 60)]) : $this->t('cron_hint');
    }

    /**
     * The installation's settings file, for the hints that send the reader
     * there: config/local.php, or where the container keeps it.
     *
     * @return array{file: string}
     */
    private function settingsFile(): array
    {
        return ['file' => $this->paths->relative($this->paths->localConfig)];
    }

    private function ago(int $timestamp): string
    {
        return RelativeTime::format($timestamp, $this->clock->timestamp(), Runtime::timezone(), $this->translator->locale());
    }

    /** "https://example.com:443" and "https://example.com" are the same origin. */
    private static function withoutDefaultPort(string $origin): string
    {
        return preg_replace(['~^(https://[^/]+):443$~', '~^(http://[^/]+):80$~'], '$1', $origin) ?? $origin;
    }
}
