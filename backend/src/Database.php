<?php
declare(strict_types=1);
namespace App;

use PDO;
use Throwable;

final class Database
{
    public function __construct(private ?PDO $pdo = null) {}

    public function connection(): PDO
    {
        if ($this->pdo === null) {
            $driver = Config::get('DB_CONNECTION', 'sqlite');
            if ($driver === 'sqlite') {
                $this->pdo = new PDO('sqlite:'.Config::sqlitePath());
            } elseif ($driver === 'mysql') {
                $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', Config::get('DB_HOST', '127.0.0.1'), Config::get('DB_PORT', '3306'), Config::get('DB_DATABASE', 'football'));
                $this->pdo = new PDO($dsn, Config::get('DB_USERNAME'), Config::get('DB_PASSWORD'));
            } else {
                throw new \RuntimeException('Поддерживаются только MySQL и SQLite.');
            }
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
        } else {
            $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        }
        return $this->pdo;
    }

    public function run(string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $this->connection()->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    public function one(string $sql, array $parameters = []): ?array
    {
        return $this->run($sql, $parameters)->fetch() ?: null;
    }

    public function all(string $sql, array $parameters = []): array
    {
        return $this->run($sql, $parameters)->fetchAll();
    }

    public function transaction(callable $callback): mixed
    {
        $this->connection()->beginTransaction();
        try {
            $result = $callback();
            $this->connection()->commit();
            return $result;
        } catch (Throwable $error) {
            $this->connection()->rollBack();
            throw $error;
        }
    }
}
