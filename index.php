<?php

declare(strict_types=1);
require __DIR__.'/backend/vendor/autoload.php';
\App\Config::load();
\App\Application::create()->run();
