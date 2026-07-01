<?php

declare(strict_types=1);

namespace App\Support;

final class Config
{
    public function __construct(private readonly array $data) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $parts   = explode('.', $key);
        $current = $this->data;

        foreach ($parts as $part) {
            if (! is_array($current) || ! array_key_exists($part, $current)) {
                return $default;
            }
            $current = $current[$part];
        }

        return $current;
    }

    public function all(): array
    {
        return $this->data;
    }
}
