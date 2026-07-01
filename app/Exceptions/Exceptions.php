<?php declare(strict_types=1);
namespace App\Exceptions;

class AuthException extends \RuntimeException {}
class AccountLockedException extends \RuntimeException {}
class TenantContextMissingException extends \LogicException {}
class NotFoundException extends \RuntimeException {}
class PlanLimitExceededException extends \RuntimeException {}
class ValidationException extends \RuntimeException {
    public function __construct(private array $errors, string $message = '') {
        parent::__construct($message ?: implode(' ', $errors));
    }
    public function getErrors(): array { return $this->errors; }
}
