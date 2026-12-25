<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Handler;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Kernel\Application;
use Inferno\Kernel\BoardAddress;
use Inferno\Kernel\Container;
use Inferno\Kernel\Paths;
use Inferno\Mail\MailException;
use Inferno\Mail\PhpMailTransport;
use Inferno\Mail\SmtpTransport;
use Inferno\Support\PhpFile;
use Inferno\Support\TimeZones;
use Inferno\Support\Value;
use Inferno\System\PrivateFiles;
use Inferno\System\Reach;
use Inferno\Validation\Validator;
use Inferno\View\Engine;
use Inferno\View\Runtime;
use SensitiveParameter;

/**
 * The installer in the browser, shown for every request while
 * config/local.php does not exist. It needs neither a database nor an app
 * key: it checks the server, asks for the install token from storage/ (so
 * only someone with access to the server's files can install), tests the
 * database connection, then runs the same installation as the command line
 * and writes config/local.php, which switches the board on.
 */
final readonly class WebInstaller implements Handler
{
    public function __construct(
        private Paths $paths,
        private Engine $view,
        private Translator $translator,
        private Requirements $requirements,
        private ServerToken $token,
        private Container $container,
        private EnvironmentSettings $environment,
        private BoardAddress $address,
        private PrivateFiles $privateFiles,
    ) {
    }

    public function handle(Request $request): Response
    {
        $this->translator->setLocale(SetupPage::locale($request));
        $checks = $this->requirements->check();
        $reach = $this->privateFiles->check($request);
        $checks[] = ['check' => 'private_files', 'subject' => '', 'ok' => $reach === Reach::Hidden, 'required' => $reach !== Reach::Unknown];
        $csrf = SetupPage::csrf($request);

        $errors = [];
        $input = [];
        if ($request->method === 'POST' && Requirements::met($checks)) {
            // Shown again in the form: text fields only, never passwords or the token.
            $input = array_filter(
                array_diff_key($request->body, array_flip(['admin_password', 'admin_password_confirmation', 'db_password', 'mail_password', 'token'])),
                is_string(...),
            );
            if (isset($input['timezone'])) {
                // As it stands in the list, also when the browser named it by an older name.
                $input['timezone'] = TimeZones::known($input['timezone']) ?? 'UTC';
            }
            if (!SetupPage::validCsrf($request, $csrf)) {
                $errors['form'] = $this->translator->get('install.error_expired');
            } else {
                try {
                    return SetupPage::respond($this->install($request), $csrf, $request);
                } catch (ValidationException $e) {
                    $errors = $e->errors;
                }
            }
        }

        $token = Requirements::met($checks) ? $this->token->get(ServerToken::INSTALL) : null;
        $defaultUrl = $this->environment->url() ?? self::origin($request) . $this->address->path;
        $fromEnvironment = $this->environment->database();
        return SetupPage::respond($this->view->render('install/page', [
            'checks' => $checks,
            'ready' => Requirements::met($checks),
            'allPassed' => array_all($checks, static fn (array $check): bool => $check['ok']),
            'tokenFile' => ServerToken::INSTALL,
            'tokenAvailable' => $token !== null,
            // Where to see for oneself whether private files are safe, when the board found that they are not, or could not find out.
            'exposed' => $reach === Reach::Exposed,
            'privateAddress' => $reach === Reach::Hidden ? null : $this->privateFiles->address($request, ServerToken::INSTALL),
            'drivers' => $this->requirements->drivers(),
            'databaseFromEnvironment' => $fromEnvironment === null ? null : [
                'engine' => $this->translator->get('install.driver_' . Value::string($fromEnvironment['driver'] ?? null, 'sqlite')),
                'name' => Value::string($fromEnvironment['database'] ?? null),
                // A file needs no host; the message leaves it out then.
                'host' => ($fromEnvironment['driver'] ?? '') === 'sqlite' || Value::string($fromEnvironment['host'] ?? null) === '' ? 'none' : Value::string($fromEnvironment['host'] ?? null),
                'variables' => implode(', ', $this->environment->names('INFERNO_DB_')),
            ],
            'errors' => $errors,
            'input' => $input,
            'csrf' => $csrf,
            'defaultUrl' => $defaultUrl,
            // The container's environment may say how to send e-mails; then the form does not ask.
            'mailTransports' => $this->environment->names('INFERNO_MAIL_TRANSPORT') !== [] ? [] : (PhpMailTransport::isAvailable() ? ['php', 'smtp', 'log'] : ['smtp', 'log']),
            'defaultTransport' => self::hasMailProgram() ? 'php' : 'log',
            'defaultSender' => self::sender($defaultUrl),
            'locale' => $this->translator->locale(),
            'timezones' => TimeZones::options(),
        ]), $csrf, $request, $errors === [] ? 200 : 422, script: true);
    }

    /** Installs and returns the page to show next. */
    private function install(Request $request): string
    {
        $errors = [];
        if (!$this->token->matches(ServerToken::INSTALL, $request->string('token'))) {
            $errors['token'] = $this->translator->get('install.error_token', ['file' => ServerToken::INSTALL]);
        }
        $fromEnvironment = $this->environment->database();
        $driver = $request->string('db_driver');
        if ($fromEnvironment === null && !in_array($driver, $this->requirements->drivers(), true)) {
            $errors['db_driver'] = $this->translator->get('install.error_driver');
        }
        // Perhaps copied from the address bar.
        $url = preg_replace('~/(?:index\.php/?)?$~', '', trim($request->string('url'))) ?? '';
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('~^https?://[^?#]+$~i', $url)) {
            $errors['url'] = $this->translator->get('install.error_url');
        }
        $title = trim($request->string('title'));
        if ($title === '' || mb_strlen($title) > 100) {
            $errors['title'] = $this->translator->get('install.error_title');
        }
        $password = $request->string('admin_password');
        if ($password !== $request->string('admin_password_confirmation')) {
            $errors['admin_password_confirmation'] = $this->translator->get('install.error_password_confirmation');
        }
        $timezone = TimeZones::known($request->string('timezone', 'UTC'));
        if ($timezone === null) {
            $errors['timezone'] = $this->translator->get('validation.invalid');
        }
        if ($errors !== [] || $timezone === null) {
            throw new ValidationException($errors);
        }

        $database = $fromEnvironment ?? $this->database($request, $driver);
        $this->testConnection($database);
        $mail = $this->mail($request, $title);
        // What the container's environment gives stays there: the file holds only the rest.
        $config = $this->environment->remaining('production', $url, $database, $mail);

        // The installation runs in a board configured as it will be, before the configuration is saved.
        $app = new Application($this->paths->base(), $config);
        $app->container->get(Translator::class)->setLocale($this->translator->locale());
        try {
            $app->container->get(Installer::class)->install($title, $request->string('admin_username'), $request->string('admin_email'), $password, timezone: $timezone);
        } catch (ValidationException $e) {
            throw new ValidationException(self::adminFields($e->errors));
        } catch (\RuntimeException $e) {
            throw new ValidationException(['form' => $this->translator->get('install.error_installed', ['file' => $this->paths->relative($this->paths->localConfig)])]);
        } finally {
            // The new board booted the shared view runtime; this request continues as the installer.
            Runtime::boot($this->container);
        }

        $this->translator->setLocale(SetupPage::locale($request));
        $directory = dirname($this->paths->localConfig);
        $interval = $app->config->get('cron.container_interval');
        // Before the settings exist: with them this request would count as the board's, which it knows nothing of yet.
        $page = $this->view->render('install/done', [
            'url' => $url,
            'admin' => $request->string('admin_username'),
            'locale' => $this->translator->locale(),
            'settingsFile' => $this->paths->relative($this->paths->localConfig),
            // Inside storage/ (the container) the web server keeps writing there anyway.
            'settingsDirectory' => str_starts_with($directory . '/', $this->paths->storage() . '/') ? null : $this->paths->relative($directory) . '/',
            'cronMinutes' => is_int($interval) ? intdiv($interval + 30, 60) : null,
            'keyFromEnvironment' => $this->environment->givesKey(),
            'mailIsSetUp' => $mail !== [] || $this->environment->names('INFERNO_MAIL_TRANSPORT') !== [],
        ]);
        PhpFile::write($this->paths->localConfig, $config, 0o640);
        $this->token->delete(ServerToken::INSTALL);
        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function database(Request $request, string $driver): array
    {
        if ($driver === 'sqlite') {
            $path = trim($request->string('db_path')) ?: 'storage/inferno.sqlite';
            $directory = realpath(dirname($this->paths->absolute($path)));
            if ($directory === false || !is_writable($directory) || is_dir($directory . '/' . basename($path))) {
                throw new ValidationException(['db_path' => $this->translator->get('install.error_sqlite_path')]);
            }
            // Anyone could download a database kept below public/.
            $public = realpath($this->paths->public()) ?: $this->paths->public();
            if (str_starts_with($directory . '/', rtrim($public, '/') . '/')) {
                throw new ValidationException(['db_path' => $this->translator->get('install.error_sqlite_public')]);
            }
            return ['driver' => 'sqlite', 'database' => $path];
        }
        $errors = [];
        foreach (['db_host', 'db_name', 'db_user'] as $field) {
            if (trim($request->string($field)) === '') {
                $errors[$field] = $this->translator->get('validation.required');
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return [
            'driver' => $driver,
            'host' => trim($request->string('db_host')),
            'port' => $request->int('db_port') > 0 ? $request->int('db_port') : ($driver === 'mysql' ? 3306 : 5432),
            'database' => trim($request->string('db_name')),
            'username' => trim($request->string('db_user')),
            'password' => $request->string('db_password'),
            // Reusing PostgreSQL connections per PHP-FPM worker saves the SCRAM handshake (see DEPLOYMENT.md).
            'persistent' => $driver === 'pgsql',
        ];
    }

    /**
     * How the board sends e-mails, for its settings; empty to decide that later.
     *
     * @return array<string, mixed>
     */
    private function mail(Request $request, string $title): array
    {
        $transport = $request->string('mail_transport');
        if (!in_array($transport, ['php', 'smtp'], true) || $this->environment->names('INFERNO_MAIL_TRANSPORT') !== []) {
            return [];
        }
        $errors = [];
        $from = trim($request->string('mail_from'));
        if (!Validator::isEmail($from)) {
            $errors['mail_from'] = $this->translator->get('validation.email');
        }
        $mail = ['transport' => $transport, 'from_address' => $from, 'from_name' => $title];
        if ($transport === 'php') {
            return $errors === [] ? $mail : throw new ValidationException($errors);
        }
        $host = trim($request->string('mail_host'));
        if ($host === '') {
            $errors['mail_host'] = $this->translator->get('validation.required');
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $encryption = in_array($request->string('mail_encryption'), ['ssl', 'none'], true) ? $request->string('mail_encryption') : 'tls';
        $port = $request->int('mail_port') > 0 ? $request->int('mail_port') : ['tls' => 587, 'ssl' => 465, 'none' => 25][$encryption];
        [$username, $password] = [trim($request->string('mail_user')), $request->string('mail_password')];
        try {
            new SmtpTransport($host, $port, $encryption, $username, $password)->check();
        } catch (MailException $e) {
            // The server's answer helps (wrong password, wrong port); it never contains the password.
            throw new ValidationException(['mail_transport' => $this->translator->get('install.error_smtp', ['reason' => mb_substr($e->getMessage(), 0, 300)])]);
        }
        return [...$mail, 'smtp' => ['host' => $host, 'port' => $port, 'encryption' => $encryption, 'username' => $username, 'password' => $password]];
    }

    /** Whether PHP's mail() has something to hand e-mails to, as far as PHP can see. */
    private static function hasMailProgram(): bool
    {
        if (!PhpMailTransport::isAvailable()) {
            return false;
        }
        $program = strtok((string) ini_get('sendmail_path'), ' ');
        // Behind open_basedir, as on hosting packages, PHP cannot see it; there it is taken for granted.
        return $program !== false && ((string) ini_get('open_basedir') !== '' || @is_executable($program));
    }

    /** An address of the board's domain that e-mails could come from; '' for a board without one. */
    private static function sender(string $url): string
    {
        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST))) ?? '';
        return str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false ? "noreply@{$host}" : '';
    }

    /**
     * @param array<string, mixed> $database
     */
    private function testConnection(#[SensitiveParameter] array $database): void
    {
        if ($database['driver'] === 'sqlite') {
            $database['database'] = $this->paths->absolute(Value::string($database['database'] ?? null));
        }
        try {
            Connection::fromConfig($database)->scalar('SELECT 1');
        } catch (\Throwable $e) {
            // The driver's message helps (wrong password, unknown database); it never contains the password.
            throw new ValidationException(['db_driver' => $this->translator->get('install.error_connection', ['reason' => mb_substr($e->getMessage(), 0, 300)])]);
        }
    }

    /**
     * Installer errors about the administrator, keyed by the form's fields.
     *
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    private static function adminFields(array $errors): array
    {
        $fields = [];
        foreach ($errors as $field => $message) {
            $fields[in_array($field, ['username', 'email', 'password'], true) ? 'admin_' . $field : $field] = $message;
        }
        return $fields;
    }

    /** The address the board is being reached at, as a suggestion for its URL. */
    private static function origin(Request $request): string
    {
        $scheme = $request->isSecure() ? 'https' : 'http';
        return $scheme . '://' . ($request->header('host') ?? 'localhost');
    }
}
