<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ReminderStatus;
use App\Repository\ReminderRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ReminderRepository::class)]
#[ORM\Index(name: 'idx_reminder_status_date', columns: ['status', 'due_date'])]
class Reminder
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(enumType: ReminderStatus::class)]
    private ReminderStatus $status = ReminderStatus::Pending;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $sentAt = null;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(options: ['default' => 0])]
    private int $dispatchVersion = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Car $car,
        #[ORM\Column]
        private string $title,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?DateTimeImmutable $dueDate = null,
        #[ORM\Column(nullable: true)]
        private ?int $dueMileage = null,
    ) {
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCar(): Car
    {
        return $this->car;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDueDate(): ?DateTimeImmutable
    {
        return $this->dueDate;
    }

    public function getDueMileage(): ?int
    {
        return $this->dueMileage;
    }

    public function getStatus(): ReminderStatus
    {
        return $this->status;
    }

    public function getSentAt(): ?DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function edit(string $title, ?DateTimeImmutable $date, ?int $mileage): void
    {
        if (!$this->status->editable()) {
            throw new \LogicException('Редактирование недоступно.');
        }
        $this->title = $title;
        $this->dueDate = $date;
        $this->dueMileage = $mileage;
        $this->status = ReminderStatus::Pending;
    }

    public function isQueued(int $version): bool
    {
        return $this->status === ReminderStatus::Queued && $this->dispatchVersion === $version;
    }

    public function finish(bool $sent): void
    {
        if ($this->status !== ReminderStatus::Queued) {
            throw new \LogicException('Задача уже завершена.');
        }
        $this->status = $sent ? ReminderStatus::Sent : ReminderStatus::Failed;
        $this->sentAt = $sent ? new DateTimeImmutable() : null;
    }
}
