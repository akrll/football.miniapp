<?php
declare(strict_types=1);
namespace App;

final class Validation
{
    public static function text(array $data, string $field, bool $required = true, int $max = 255): ?string
    {
        $value = $data[$field] ?? null;
        if (!$required && ($value === null || $value === '')) {
            return null;
        }
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
            $label = ['name' => 'Имя', 'email' => 'Email', 'venue' => 'Место проведения', 'starts_at' => 'Дата матча'][$field] ?? $field;
            self::fail($field, "{$label}: укажите значение не длиннее {$max} символов.");
        }
        return trim($value);
    }

    public static function email(array $data): string
    {
        $email = self::text($data, 'email');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            self::fail('email', 'Укажите корректный email.');
        }
        return mb_strtolower($email);
    }

    public static function password(array $data): string
    {
        $password = $data['password'] ?? null;
        if (!is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72) {
            self::fail('password', 'Пароль должен содержать минимум 12 символов и не более 72 байт.');
        }
        return $password;
    }

    public static function role(array $data): string
    {
        $role = $data['role'] ?? null;
        if (!in_array($role, ['admin', 'organizer', 'player'], true)) {
            self::fail('role', 'Выберите роль: admin, organizer или player.');
        }
        return $role;
    }

    public static function date(array $data): string
    {
        $value = self::text($data, 'starts_at', true, 64);
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            self::fail('starts_at', 'Укажите корректную дату матча.');
        }
        if (\DateTimeImmutable::getLastErrors() !== false) {
            self::fail('starts_at', 'Укажите корректную дату матча.');
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function integer(array $data, string $field, int $min = 0, int $max = PHP_INT_MAX): int
    {
        $value = $data[$field] ?? null;
        if ((!is_int($value) && !is_string($value)) || filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < $min || (int) $value > $max) {
            $label = ['team_count' => 'Количество команд', 'field_count' => 'Количество полей', 'home_score' => 'Счет первой команды', 'away_score' => 'Счет второй команды', 'home_team_id' => 'Первая команда', 'away_team_id' => 'Вторая команда'][$field] ?? $field;
            self::fail($field, "{$label}: укажите целое число от {$min} до {$max}.");
        }
        return (int) $value;
    }

    public static function fail(string $field, string $message): never
    {
        throw new ApiException(422, $message, [$field => [$message]]);
    }
}
