<?php
declare(strict_types=1);
namespace App;

interface SessionStore
{
    public function start(): void;
    public function get(string $key): mixed;
    public function set(string $key, mixed $value): void;
    public function rotate(): void;
    public function clear(): void;
}
