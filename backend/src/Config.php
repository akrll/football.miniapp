<?php
declare(strict_types=1);
namespace App;

use Dotenv\Dotenv;

final class Config
{
    public static function load(): void
    {
        Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
        date_default_timezone_set('UTC');
    }

    public static function get(string $name, string $default = ''): string
    {
        $process = getenv($name);
        return $process !== false ? $process : (string) ($_ENV[$name] ?? $default);
    }

    public static function boolean(string $name, bool $default = false): bool
    {
        return filter_var(self::get($name, $default ? 'true' : 'false'), FILTER_VALIDATE_BOOLEAN);
    }

    public static function sqlitePath(): string
    {
        $path = self::get('DB_DATABASE', dirname(__DIR__).'/database/database.sqlite');
        if ($path === ':memory:' || preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~', $path)) {
            return $path;
        }
        return dirname(__DIR__).'/'.$path;
    }
}
