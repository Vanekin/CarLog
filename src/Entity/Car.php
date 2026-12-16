<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CarRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CarRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_car_owner_vin', columns: ['owner_id', 'vin'])]
class Car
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
        private User $owner,
        #[ORM\Column]
        private string $brand,
        #[ORM\Column]
        private string $model,
        #[ORM\Column]
        private int $year,
        #[ORM\Column]
        private string $fuelType,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private DateTimeImmutable $ownershipStartDate,
        #[ORM\Column]
        private int $initialMileage,
        #[ORM\Column]
        private int $currentMileage,
        #[ORM\Column]
        private int $serviceIntervalKm,
        #[ORM\Column(length: 17, nullable: true)]
        private ?string $vin = null,
        #[ORM\Column(nullable: true)]
        private ?int $lastServiceMileageAtPurchase = null,
    ) {
        $vin = strtoupper(trim($vin ?? ''));
        $this->vin = $vin === '' ? null : $vin;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getBrand(): string
    {
        return $this->brand;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getYear(): int
    {
        return $this->year;
    }

    public function getFuelType(): string
    {
        return $this->fuelType;
    }

    public function getOwnershipStartDate(): DateTimeImmutable
    {
        return $this->ownershipStartDate;
    }

    public function getInitialMileage(): int
    {
        return $this->initialMileage;
    }

    public function getCurrentMileage(): int
    {
        return $this->currentMileage;
    }

    public function getServiceIntervalKm(): int
    {
        return $this->serviceIntervalKm;
    }

    public function getVin(): ?string
    {
        return $this->vin;
    }

    public function getLastServiceMileageAtPurchase(): ?int
    {
        return $this->lastServiceMileageAtPurchase;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
