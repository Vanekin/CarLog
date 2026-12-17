<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Car;
use App\Validator\Vin;
use DateTimeImmutable;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class CarType extends AbstractType
{
    private const FUELS = ['Бензин', 'Дизель', 'Газ', 'Гибрид', 'Другое'];

    /** @return array<string, string|int|DateTimeImmutable|null> */
    public static function initialData(?Car $car): array
    {
        if ($car === null) {
            return ['serviceIntervalKm' => 10000];
        }

        return [
            'brand' => $car->getBrand(),
            'model' => $car->getModel(),
            'year' => $car->getYear(),
            'vin' => $car->getVin(),
            'fuelType' => $car->getFuelType(),
            'ownershipStartDate' => $car->getOwnershipStartDate(),
            'initialMileage' => $car->getInitialMileage(),
            'currentMileage' => $car->getCurrentMileage(),
            'serviceIntervalKm' => $car->getServiceIntervalKm(),
            'lastServiceMileageAtPurchase' => $car->getLastServiceMileageAtPurchase(),
        ];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $today = new DateTimeImmutable('today');
        $year = (int) $today->format('Y');
        foreach (['brand' => 'Марка', 'model' => 'Модель'] as $name => $label) {
            $builder->add($name, TextType::class, [
                'label' => $label,
                'attr' => ['maxlength' => 255],
                'invalid_message' => 'Введите текст.',
                'constraints' => [
                    new Assert\NotBlank(message: 'Заполните поле «' . $label . '».'),
                    new Assert\Length(
                        max: 255,
                        maxMessage: 'Допускается до 255 символов.',
                        charsetMessage: 'Недопустимая кодировка текста.',
                    ),
                    new Assert\Regex(pattern: '/\x00/', match: false, message: 'Недопустимый символ.'),
                ],
            ]);
        }

        $builder
            ->add('year', WholeNumberType::class, [
                'label' => 'Год выпуска',
                'invalid_message' => 'Введите год целым числом.',
                'constraints' => [
                    new Assert\NotNull(message: 'Введите год выпуска.'),
                    new Assert\Range(min: 1900, max: $year, notInRangeMessage: "Укажите год от 1900 до $year."),
                ],
            ])
            ->add('vin', TextType::class, [
                'label' => 'VIN (необязательно)',
                'required' => false,
                'invalid_message' => 'Введите VIN текстом.',
                'constraints' => [new Vin()],
            ])
            ->add('fuelType', ChoiceType::class, [
                'label' => 'Тип топлива',
                'placeholder' => 'Выберите топливо',
                'choices' => array_combine(self::FUELS, self::FUELS),
                'invalid_message' => 'Выберите тип топлива из списка.',
                'constraints' => [new Assert\NotBlank(message: 'Выберите тип топлива.')],
            ])
            ->add('ownershipStartDate', DateType::class, [
                'label' => 'Дата покупки',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => ['max' => $today->format('Y-m-d')],
                'invalid_message' => 'Введите корректную дату покупки.',
                'constraints' => [
                    new Assert\NotNull(message: 'Укажите дату покупки.'),
                    new Assert\LessThanOrEqual($today, message: 'Дата покупки не может быть в будущем.'),
                ],
            ])
            ->add('initialMileage', WholeNumberType::class, [
                'label' => 'Пробег при покупке, км',
                'help' => 'Показания одометра на момент приобретения автомобиля',
                'constraints' => [new Assert\NotNull(message: 'Введите пробег при покупке.')],
            ])
            ->add('currentMileage', WholeNumberType::class, [
                'label' => 'Текущий пробег, км',
                'help' => 'Текущие показания одометра автомобиля',
                'constraints' => [new Assert\NotNull(message: 'Введите текущий пробег.')],
            ])
            ->add('serviceIntervalKm', WholeNumberType::class, [
                'label' => 'Интервал ТО, км',
                'help' => 'Расстояние между плановыми техническими обслуживаниями',
                'constraints' => [
                    new Assert\NotNull(message: 'Укажите интервал ТО.'),
                    new Assert\Positive(message: 'Интервал ТО должен быть больше нуля.'),
                ],
            ])
            ->add('lastServiceMileageAtPurchase', WholeNumberType::class, [
                'label' => 'Пробег последнего ТО до покупки, км (необязательно)',
                'help' => 'Пробег, на котором проводилось последнее ТО до приобретения автомобиля. '
                    . 'Если неизвестно, оставьте поле пустым',
                'required' => false,
            ]);

        // IntlDateFormatter может принять дату с посторонним текстом в конце.
        $builder->get('ownershipStartDate')->addViewTransformer(new CallbackTransformer(
            static fn (string $value): string => $value,
            static function (string $value): string {
                if ($value !== '' && !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
                    throw new TransformationFailedException();
                }

                return $value;
            },
        ));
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
