<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use SymfonyCasts\Bundle\VerifyEmail\Exception\ExpiredSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final readonly class EmailVerificationService
{
    public const VERIFIED = 'Электронная почта успешно подтверждена.';
    public const ALREADY = 'Электронная почта уже подтверждена.';
    public const INVALID = 'Ссылка подтверждения недействительна.';
    public const EXPIRED = 'Срок действия ссылки истёк. Для получения нового письма обратитесь к администратору.';

    public function __construct(
        private UserRepository $users,
        private EntityManagerInterface $em,
        private VerifyEmailHelperInterface $helper,
        private LoggerInterface $logger,
    ) {
    }

    public function verify(Request $request): string
    {
        $params = $request->query->all();
        foreach (['id', 'signature', 'token', 'expires'] as $name) {
            if (!is_string($params[$name] ?? null) || $params[$name] === '') {
                return $this->invalid();
            }
        }
        $id = filter_var($params['id'], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2_147_483_647],
        ]);
        if ($id === false) {
            return $this->invalid();
        }

        $result = $this->em->wrapInTransaction(function () use ($id, $request): string {
            // До завершения проверки и flush Root не сможет заменить адрес.
            $user = $this->users->forVerification($id, lock: true);
            if ($user === null) {
                return self::INVALID;
            }

            try {
                $this->helper->validateEmailConfirmationFromRequest($request, (string) $id, $user->getEmail());
            } catch (ExpiredSignatureException) {
                return self::EXPIRED;
            } catch (VerifyEmailExceptionInterface) {
                return self::INVALID;
            }

            if ($user->isVerified()) {
                return self::ALREADY;
            }
            $user->verifyEmail();

            return self::VERIFIED;
        });

        if ($result === self::VERIFIED) {
            $this->logger->info('Электронная почта подтверждена пользователем', ['userId' => $id]);
        } elseif ($result !== self::ALREADY) {
            $this->logger->warning($result);
        }

        return $result;
    }

    private function invalid(): string
    {
        $this->logger->warning(self::INVALID);

        return self::INVALID;
    }
}
