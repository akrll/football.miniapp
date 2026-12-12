<?php
declare(strict_types=1);

require_once __DIR__.'/vendor/autoload.php';
\App\Config::load();
$db = new \App\Database();
$adapter = \App\Config::get('DB_CONNECTION', 'sqlite');

return [
    'paths' => ['migrations' => __DIR__.'/migrations'],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => 'app',
        'app' => [
            'adapter' => $adapter,
            'suffix' => '',
            'name' => $adapter === 'sqlite' ? \App\Config::sqlitePath() : \App\Config::get('DB_DATABASE', 'football'),
            'connection' => $db->connection(),
        ],
    ],
    'version_order' => 'creation',
];
