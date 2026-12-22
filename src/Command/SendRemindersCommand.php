<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ReminderQueue;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reminders:send', description: 'Проверить дату и пробег и поставить напоминания в очередь')]
final class SendRemindersCommand extends Command
{
    public function __construct(private readonly ReminderQueue $queue)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $today = new DateTimeImmutable('today');
        $io->title('Проверка напоминаний Бортжурнала');
        $io->writeln('Дата проверки: ' . $today->format('d.m.Y'));
        $stats = $this->queue->run($today);
        if (!$stats['found'] && !$stats['errors']) {
            $io->writeln('Подходящих напоминаний не найдено.');
        } else {
            $io->writeln([
                'Найдено подходящих напоминаний: ' . $stats['found'],
                'Поставлено в очередь: ' . $stats['queued'],
                'Отклонено из-за состояния аккаунта: ' . $stats['rejected'],
                'Технических ошибок: ' . $stats['errors'],
            ]);
        }

        return $stats['errors'] ? Command::FAILURE : Command::SUCCESS;
    }
}
