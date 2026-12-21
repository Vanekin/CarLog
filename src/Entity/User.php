<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = ['ROLE_USER'];

    #[ORM\Column]
    private bool $isVerified = false;

    #[ORM\Column]
    private bool $isBlocked = false;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(unique: true)]
        private string $email,
        #[ORM\Column]
        private string $name,
        #[ORM\Column]
        private string $password,
    ) {
        $this->email = self::normalizeEmail($email);
        $this->createdAt = new DateTimeImmutable();
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function eraseCredentials(): void
    {
        // Открытый пароль в сущность не попадает.
    }

    public function isEqualTo(UserInterface $user): bool
    {
        // Symfony сравнивает пользователя из сессии с актуальными данными из БД.
        return $user instanceof self
            && !$user->isBlocked()
            && $this->id === $user->getId()
            && $this->email === $user->getEmail()
            && $this->password === $user->getPassword()
            && $this->roles === $user->getRoles();
    }

    public function updateAccount(
        string $name,
        string $email,
        ?string $passwordHash,
        bool $verified,
        bool $blocked,
    ): void {
        $this->name = $name;
        $this->email = $email;
        $this->password = $passwordHash ?? $this->password;
        $this->isVerified = $verified;
        $this->isBlocked = $blocked;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function verifyEmail(): void
    {
        $this->isVerified = true;
    }

    public function isVerified(): bool
    {
        return $this->isVerified;
    }

    public function isBlocked(): bool
    {
        return $this->isBlocked;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
