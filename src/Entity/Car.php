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
        $this->vin = self::normalizeVin($vin);
        $this->createdAt = new DateTimeImmutable();
    }

    public static function normalizeVin(?string $vin): ?string
    {
        $vin = strtoupper(trim($vin ?? ''));

        return $vin === '' ? null : $vin;
    }

    public function updateDetails(
        string $brand,
        string $model,
        int $year,
        string $fuelType,
        DateTimeImmutable $ownershipStartDate,
        int $initialMileage,
        int $currentMileage,
        int $serviceIntervalKm,
        ?string $vin,
        ?int $lastServiceMileageAtPurchase,
    ): void {
        $this->brand = $brand;
        $this->model = $model;
        $this->year = $year;
        $this->fuelType = $fuelType;
        $this->ownershipStartDate = $ownershipStartDate;
        $this->initialMileage = $initialMileage;
        $this->currentMileage = $currentMileage;
        $this->serviceIntervalKm = $serviceIntervalKm;
        $this->vin = self::normalizeVin($vin);
        $this->lastServiceMileageAtPurchase = $lastServiceMileageAtPurchase;
    }

    public function setCurrentMileage(int $mileage): void
    {
        if ($mileage < $this->initialMileage) {
            throw new \InvalidArgumentException('Пробег ниже начального.');
        }

        $this->currentMileage = $mileage;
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

    public function isBeforePurchase(DateTimeImmutable $date): bool
    {
        return $date->format('Y-m-d') < $this->ownershipStartDate->format('Y-m-d');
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
