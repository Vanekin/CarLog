<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Car;
use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<string, Car> */
final class CarVoter extends Voter
{
    public const ACCESS = 'CAR_ACCESS';

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::ACCESS && $subject instanceof Car;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User || $user->isBlocked() || $user->getId() === null) {
            return false;
        }
        if ($user->getId() !== $subject->getOwner()->getId()) {
            $this->logger->warning('Отказ в доступе к чужому автомобилю', [
                'userId' => $user->getId(),
                'carId' => $subject->getId(),
            ]);

            return false;
        }

        return true;
    }
}
