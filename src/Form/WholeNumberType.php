<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\CarService;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class WholeNumberType extends AbstractType
{
    public function getParent(): string
    {
        return TextType::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Проверяем исходную строку до приведения к int, чтобы не округлить дробь.
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?int $value): string => (string) $value,
            static function (?string $value): ?int {
                if ($value === null || $value === '') {
                    return null;
                }
                if (!ctype_digit($value) || (int) $value > CarService::MAX_MILEAGE) {
                    throw new TransformationFailedException();
                }

                return (int) $value;
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'attr' => ['inputmode' => 'numeric'],
            'invalid_message' => 'Введите целое число от 0 до 2 147 483 647.',
        ]);
    }
}
