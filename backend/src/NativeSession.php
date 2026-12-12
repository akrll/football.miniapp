<?php
declare(strict_types=1);
namespace App;

final class NativeSession implements SessionStore
{
    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $directory = dirname(__DIR__).'/storage/sessions';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Не удалось создать каталог сессий.');
        }
        session_name('FOOTBALLSESSID');
        session_save_path($directory);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        $lifetime = max(1, (int) Config::get('SESSION_LIFETIME', '120')) * 60;
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        session_cache_limiter('');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => Config::boolean('SESSION_SECURE_COOKIE'), 'httponly' => true, 'samesite' => 'Lax']);
        if (!session_start()) {
            throw new \RuntimeException('Не удалось открыть сессию.');
        }
        if (isset($_SESSION['last_activity']) && $_SESSION['last_activity'] < time() - $lifetime) {
            $this->clear();
            $this->rotate();
        }
        $_SESSION['last_activity'] = time();
    }

    public function get(string $key): mixed { return $_SESSION[$key] ?? null; }
    public function set(string $key, mixed $value): void { $_SESSION[$key] = $value; }
    public function rotate(): void { session_regenerate_id(true); }
    public function clear(): void { $_SESSION = []; }
}
