<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Connection;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RotatingFileHandler;
use Psr\Log\LoggerInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;
use App\Support\Config;
use App\Support\Database;
use App\Support\Session;
use App\Support\Cache;
use App\Support\Encrypter;
use App\Support\Queue;
use App\Support\Scheduler;
use Slim\Views\TwigExtension;
use Slim\Interfaces\RouteParserInterface;
use App\Auth\AuthManager;
use App\Auth\TenantContext;

return function (ContainerBuilder $builder): void {

    $builder->addDefinitions([

        // ── Config ──────────────────────────────────────────────────────────
        Config::class => \DI\factory(function () {
            return new Config(require BASE_PATH . '/config/app.php');
        }),

        // ── Database connection ──────────────────────────────────────────────
        Connection::class => \DI\factory(function (Config $config) {
            $params = [
                'dbname'        => $config->get('database.name'),
                'user'          => $config->get('database.user'),
                'password'      => $config->get('database.password'),
                'host'          => $config->get('database.host'),
                'port'          => (int) $config->get('database.port', 3306),
                'driver'        => 'pdo_mysql',
                'charset'       => 'utf8mb4',
                'driverOptions' => [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
                ],
            ];
            return DriverManager::getConnection($params);
        }),

        // ── Logger ──────────────────────────────────────────────────────────
        LoggerInterface::class => \DI\factory(function (Config $config) {
            $logger = new Logger('expirytrack');
            $logPath = BASE_PATH . '/storage/logs/app.log';
            $level   = $config->get('app.debug') ? Logger::DEBUG : Logger::WARNING;

            $logger->pushHandler(
                new RotatingFileHandler($logPath, 14, $level)
            );

            if ($config->get('app.env') === 'local') {
                $logger->pushHandler(new StreamHandler('php://stderr', Logger::DEBUG));
            }

            return $logger;
        }),

        // ── Twig templating ──────────────────────────────────────────────────
        TwigEnvironment::class => \DI\factory(function (Config $config) {
            $loader = new FilesystemLoader(BASE_PATH . '/resources/views');

            $options = [
                'cache'       => $config->get('app.debug')
                    ? false
                    : BASE_PATH . '/storage/cache/twig',
                'debug'       => (bool) $config->get('app.debug'),
                'auto_reload' => (bool) $config->get('app.debug'),
            ];

            $twig = new TwigEnvironment($loader, $options);

            // Global helpers available in every template
            $twig->addGlobal('app_name', $config->get('app.name'));
            $twig->addGlobal('app_url',  $config->get('app.url'));

            // json_decode filter for plan features in templates
            $twig->addFilter(new \Twig\TwigFilter('json_decode', function ($v) {
                return is_string($v) ? (json_decode($v, true) ?? []) : [];
            }));

            return $twig;
        }),

        // ── Encrypter (field-level encryption for sensitive values) ──────────
        Encrypter::class => \DI\factory(function (Config $config) {
            $key = trim((string) $config->get('security.encryption_key'));
            $decoded = hex2bin($key);
            if ($decoded === false || strlen($decoded) !== 32) {
                throw new \InvalidArgumentException('security.encryption_key must be a 64-character hex string representing 32 bytes');
            }
            return new Encrypter($decoded);
        }),

        // ── Cache ────────────────────────────────────────────────────────────
        Cache::class => \DI\factory(function (Connection $db, Config $config) {
            return new Cache($db, $config->get('cache.prefix', 'etp_'));
        }),

        // ── Session ──────────────────────────────────────────────────────────
        Session::class => \DI\factory(function (Connection $db, Config $config) {
            return new Session($db, $config);
        }),

        // ── Queue ────────────────────────────────────────────────────────────
        Queue::class => \DI\factory(function (Connection $db, LoggerInterface $logger, Config $config) {
            return new Queue($db, $logger, $config);
        }),

        // ── Scheduler (cron helper)
        Scheduler::class => \DI\factory(function (Queue $queue, Config $config, LoggerInterface $logger) {
            return new Scheduler($queue, $config, $logger);
        }),

        // ── Auth ─────────────────────────────────────────────────────────────
        AuthManager::class => \DI\factory(function (
            Connection $db,
            Session $session,
            Cache $cache,
            Config $config,
            LoggerInterface $logger,
            Encrypter $encrypter
        ) {
            return new AuthManager($db, $session, $cache, $config, $logger, $encrypter);
        }),

        // ── Tenant context (request-scoped, populated by middleware) ─────────
        // Starts empty; TenantMiddleware resolves and sets the active tenant.
        TenantContext::class => \DI\factory(function () {
            return new TenantContext();
        }),

    ]);
};
