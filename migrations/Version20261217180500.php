<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217180500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Категория обновления пробега и недостающие исходные показания автомобилей';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            INSERT INTO category (name, slug, is_fuel) VALUES ('Обновление пробега', 'mileage', false)
            ON CONFLICT (slug) DO NOTHING
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO record (car_id, category_id, date, created_at, mileage, amount, description, liters)
            SELECT c.id, k.id, CURRENT_DATE, LOCALTIMESTAMP, c.current_mileage, 0, 'Исходный пробег автомобиля', NULL
            FROM car c
            JOIN category k ON k.slug = 'mileage'
            WHERE c.current_mileage > c.initial_mileage
              AND NOT EXISTS (
                  SELECT 1 FROM record r WHERE r.car_id = c.id AND r.mileage = c.current_mileage
              )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Нельзя безопасно отличить добавленные показания от пользовательских.');
    }
}
