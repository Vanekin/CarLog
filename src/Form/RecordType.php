<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Car;
use App\Entity\Record;
use DateTimeImmutable;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class RecordType extends AbstractType
{
    /** @return array<string, mixed> */
    public static function initialData(Car $car, ?Record $record): array
    {
        if ($record === null) {
            return [
                'date' => new DateTimeImmutable('today'),
                'mileage' => $car->getCurrentMileage(),
                'prefilledMileage' => (string) $car->getCurrentMileage(),
            ];
        }

        return [
            'category' => $record->getCategory(),
            'date' => $record->getDate(),
            'mileage' => $record->getMileage(),
            'amount' => $record->getAmount(),
            'liters' => $record->getLiters(),
            'description' => $record->getDescription(),
        ];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if (isset($options['data']['prefilledMileage'])) {
            // Снимок подсказки для сравнения. Сам пробег берём только из проверенного поля mileage.
            $builder->add('prefilledMileage', HiddenType::class, [
                'invalid_message' => 'Откройте форму заново.',
                'constraints' => [
                    new Assert\NotBlank(message: 'Откройте форму заново.'),
                    new Assert\Regex(pattern: '/^[0-9]{1,10}$/D', message: 'Откройте форму заново.'),
                ],
            ]);
        }

        $decimal = [
            'required' => false,
            'attr' => ['inputmode' => 'decimal'],
            'invalid_message' => 'Введите число.',
        ];
        $builder
            ->add('category', CategoryChoiceType::class, [
                'placeholder' => 'Выберите категорию',
                'constraints' => [new Assert\NotNull(message: 'Выберите категорию.')],
            ])
            ->add('date', CalendarDateType::class, [
                'label' => 'Дата события',
                'attr' => ['max' => date('Y-m-d')],
                'constraints' => [new Assert\NotNull(message: 'Укажите дату события.')],
            ])
            ->add('mileage', WholeNumberType::class, [
                'label' => 'Пробег, км',
                'constraints' => [new Assert\NotNull(message: 'Введите пробег.')],
            ])
            ->add('amount', TextType::class, [
                'label' => 'Стоимость, ₽',
                'help' => 'Укажите общую сумму. Если расходов не было, введите 0.',
            ] + $decimal)
            ->add('liters', TextType::class, ['label' => 'Количество литров, л'] + $decimal)
            ->add('description', TextareaType::class, [
                'label' => 'Описание (необязательно)',
                'required' => false,
                'attr' => ['rows' => 3],
                'invalid_message' => 'Введите текст.',
                'constraints' => [
                    new Assert\Regex(pattern: '/\x00/', match: false, message: 'Недопустимый символ.'),
                    new Assert\Length(min: 0, charsetMessage: 'Недопустимая кодировка текста.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_message' => 'Обновите страницу и отправьте форму ещё раз.',
            'extra_fields_message' => 'В форме есть недопустимые поля.',
            'invalid_message' => 'Проверьте данные формы.',
        ]);
    }
}
