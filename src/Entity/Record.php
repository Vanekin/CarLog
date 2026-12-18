<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RecordRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RecordRepository::class)]
#[ORM\Index(name: 'idx_record_car_date', columns: ['car_id', 'date'])]
class Record
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Car $car,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private Category $category,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private DateTimeImmutable $date,
        #[ORM\Column]
        private int $mileage,
        #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
        private string $amount,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $description = null,
        #[ORM\Column(type: Types::DECIMAL, precision: 6, scale: 2, nullable: true)]
        private ?string $liters = null,
    ) {
        $this->createdAt = new DateTimeImmutable();
    }

    public function update(
        Category $category,
        DateTimeImmutable $date,
        int $mileage,
        string $amount,
        ?string $description,
        ?string $liters,
    ): void {
        $this->category = $category;
        $this->date = $date;
        $this->mileage = $mileage;
        $this->amount = $amount;
        $this->description = $description;
        $this->liters = $liters;
    }

    public function isBeforePurchase(): bool
    {
        return $this->car->isBeforePurchase($this->date);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCar(): Car
    {
        return $this->car;
    }

    public function getCategory(): Category
    {
        return $this->category;
    }

    public function getDate(): DateTimeImmutable
    {
        return $this->date;
    }

    public function getMileage(): int
    {
        return $this->mileage;
    }

    public function getAmount(): string
    {
        return $this->amount;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getLiters(): ?string
    {
        return $this->liters;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
