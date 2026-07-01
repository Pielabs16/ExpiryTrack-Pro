<?php

// Lightweight stubs to aid static analysis (intelephense) when vendor
// dependencies are not installed in the workspace. These are intentionally
// minimal and only declare the types used by the application.

namespace Psr\Http\Message;

interface ServerRequestInterface {
    public function getAttribute(string $name, mixed $default = null): mixed;
    public function getParsedBody(): mixed;
}

interface StreamInterface {
    public function write(string $data): void;
    public function __toString(): string;
}

interface ResponseInterface {
    public function getBody(): StreamInterface;
    public function withHeader(string $name, string|array $value): ResponseInterface;
    public function withStatus(int $code, string $reasonPhrase = ""): ResponseInterface;
}

namespace DI;

class ContainerBuilder { public function addDefinitions(array $defs): void {} }
function factory(callable $c) { return $c; }
function get(mixed $id) { return $id; }

class Container { public function get(string $id): mixed { return null; } }

namespace Monolog;

class Logger {
    public const DEBUG = 100;
    public const WARNING = 300;
    public function __construct(string $name) {}
    public function pushHandler($handler): void {}
}

namespace Monolog\Handler;

class RotatingFileHandler { public function __construct(string $path, int $maxFiles = 0, int $level = 0) {} }
class StreamHandler { public function __construct(string $stream, int $level = 0) {} }

namespace Twig\Loader;

class FilesystemLoader { public function __construct(string|array $paths) {} }

namespace Twig;

class Environment { public function render(string $tpl, array $ctx = []): string { return ''; } public function addGlobal(string $name, mixed $value): void {} }

namespace Psr\Log;

interface LoggerInterface { 
    public function error(string $msg, array $ctx = []);
    public function info(string $msg, array $ctx = []);
    public function warning(string $msg, array $ctx = []);
}

namespace Doctrine\DBAL;

/** Minimal Connection stub used only for static analysis */
interface Connection {
    public function fetchAllAssociative(string $sql, array $params = []): array;
    public function fetchAssociative(string $sql, array $params = []): array|null;
    public function fetchOne(string $sql, array $params = []): mixed;
    public function insert(string $table, array $data): void;
    public function update(string $table, array $data, array $identifier): void;
    public function executeStatement(string $sql, array $params = []): int;
    public function lastInsertId(): string;
    public function delete(string $table, array $criteria): int;
}

class DriverManager { public static function getConnection(array $params): Connection|null { return null; } }

namespace PHPMailer\PHPMailer;

class PHPMailer {
    public const ENCRYPTION_SMTPS = 'ssl';
    public const ENCRYPTION_STARTTLS = 'tls';
    public function __construct(bool $exceptions = false) {}
    public function isSMTP(): void {}
    public function isHTML(bool $isHtml = true): void {}
    public function send(): bool { return true; }
    public function setFrom(string $address, string $name = ''): void {}
    public function addAddress(string $address): void {}
    public function __set(string $name, $value): void {}
}

class SMTP { public const DEBUG_OFF = 0; }

class Exception extends \Exception {}
