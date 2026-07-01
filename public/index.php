<?php

declare(strict_types=1);

// ── Bootstrap ────────────────────────────────────────────────────────────────
define('BASE_PATH', dirname(__DIR__));
define('START_TIME', microtime(true));

require BASE_PATH . '/vendor/autoload.php';

// Load environment
$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->load();
$dotenv->required([
    'APP_KEY', 'APP_ENV', 'DB_HOST', 'DB_NAME', 'DB_USER',
    'JWT_SECRET', 'ENCRYPTION_KEY',
]);

// ── DI Container ─────────────────────────────────────────────────────────────
$builder = new \DI\ContainerBuilder();

if ($_ENV['APP_ENV'] === 'production') {
    $builder->enableCompilation(BASE_PATH . '/storage/cache/di');
    $builder->writeProxiesToFile(true, BASE_PATH . '/storage/cache/proxies');
}

(require BASE_PATH . '/app/bootstrap.php')($builder);

$container = $builder->build();

// ── Slim Application ─────────────────────────────────────────────────────────
$app = \Slim\Factory\AppFactory::createFromContainer($container);

$basePath = '';
if (! empty($_SERVER['SCRIPT_NAME'])) {
    $basePath = dirname($_SERVER['SCRIPT_NAME']);
    if ($basePath === '/' || $basePath === '\\') {
        $basePath = '';
    }
}
if ($basePath !== '') {
    $app->setBasePath($basePath);
}

// Error handling
$app->addErrorMiddleware(
    displayErrorDetails: $_ENV['APP_DEBUG'] === 'true',
    logErrors:           true,
    logErrorDetails:     true,
    logger:              $container->get(\Psr\Log\LoggerInterface::class)
);

// Body parsing (JSON + form)
$app->addBodyParsingMiddleware();

// Routing
$app->addRoutingMiddleware();


// ── Register Twig route helper (needs route parser, available after routing middleware) ──
$routeParser = $app->getRouteCollector()->getRouteParser();
$twig = $container->get(\Twig\Environment::class);
$twig->addFunction(new \Twig\TwigFunction('path', function (string $name, array $data = [], array $query = []) use ($routeParser) {
    $url = $routeParser->urlFor($name, $data);
    if ($query) { $url .= '?' . http_build_query($query); }
    return $url;
}));

// ── Register routes ─────────────────────────────────────────────────────────
(require BASE_PATH . '/app/routes.php')($app, $container);

// ── Run ──────────────────────────────────────────────────────────────────────
$app->run();
