<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Car;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<string, Car> */
final class CarVoter extends Voter
{
    public const ACCESS = 'CAR_ACCESS';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::ACCESS && $subject instanceof Car;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        return $user instanceof User
            && !$user->isBlocked()
            && $user->getId() !== null
            && $user->getId() === $subject->getOwner()->getId();
    }
}
