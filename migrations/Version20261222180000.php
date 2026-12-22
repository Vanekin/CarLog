<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Версия постановки напоминания для защиты от старых задач Messenger';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reminder ADD dispatch_version INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reminder DROP dispatch_version');
    }
}
