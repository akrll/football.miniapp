<?php
declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';
\App\Config::load();
chdir(__DIR__);

$application = new \Phinx\Console\PhinxApplication();
$command = new \Symfony\Component\Console\Command\Command('user:create-admin');
$command->setDescription('Создать администратора со скрытым вводом пароля')
    ->addArgument('email', \Symfony\Component\Console\Input\InputArgument::REQUIRED)
    ->addOption('name', null, \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED, 'Имя администратора', 'Администратор')
    ->setCode(static function (\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output) use ($command): int {
        if (!$input->isInteractive()) {
            $output->writeln('<error>Запустите команду в интерактивном терминале для скрытого ввода пароля.</error>');
            return 1;
        }
        $question = new \Symfony\Component\Console\Question\Question('Пароль (минимум 12 символов): ');
        $question->setHidden(true)->setHiddenFallback(false);
        $password = $command->getHelper('question')->ask($input, $output, $question);
        try {
            $user = (new \App\Users(new \App\Database()))->create(['name' => $input->getOption('name'), 'email' => $input->getArgument('email'), 'password' => $password, 'role' => 'admin']);
        } catch (\App\ApiException $error) {
            $output->writeln('<error>'.htmlspecialchars($error->getMessage()).'</error>');
            return 1;
        }
        $output->writeln('Администратор создан: '.$user['email']);
        return 0;
    });
$application->addCommand($command);
exit($application->run());
