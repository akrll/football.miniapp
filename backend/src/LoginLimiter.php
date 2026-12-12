<?php
declare(strict_types=1);
namespace App;

final class LoginLimiter
{
    public function __construct(private readonly string $directory) {}

    public function hit(string $ip): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Не удалось создать каталог ограничения запросов.');
        }
        $handle = fopen($this->directory.'/'.hash('sha256', $ip).'.json', 'c+');
        if ($handle === false) {
            throw new \RuntimeException('Не удалось проверить ограничение запросов.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Не удалось заблокировать счетчик запросов.');
            }
            $state = json_decode(stream_get_contents($handle), true);
            if (!is_array($state) || ($state['until'] ?? 0) <= time()) {
                $state = ['until' => time() + 60, 'count' => 0];
            }
            if ($state['count'] >= 5) {
                throw new ApiException(429, 'Слишком много попыток входа. Повторите через минуту.');
            }
            $state['count']++;
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
