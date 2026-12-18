<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Отмена D07. Удаление пустого поля ТО до покупки и его ограничения';
    }

    public function up(Schema $schema): void
    {
        // Между проверкой и удалением никто не должен успеть записать показание.
        $this->addSql('LOCK TABLE car IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM car WHERE last_service_mileage_at_purchase IS NOT NULL) THEN
                    RAISE EXCEPTION 'Есть пробеги ТО до покупки. Сначала сохраните их отдельно.';
                END IF;
            END $$;
            SQL);
        $this->addSql('ALTER TABLE car DROP CONSTRAINT chk_car_service, DROP COLUMN last_service_mileage_at_purchase');
    }

    public function down(Schema $schema): void
    {
        // Возвращаем только структуру. Заполненные значения up() удалять запрещает.
        $this->addSql('ALTER TABLE car ADD COLUMN last_service_mileage_at_purchase INT DEFAULT NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE car ADD CONSTRAINT chk_car_service
                CHECK (last_service_mileage_at_purchase BETWEEN 0 AND initial_mileage)
            SQL);
    }
}
