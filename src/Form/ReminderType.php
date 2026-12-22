<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class ReminderType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'Название напоминания',
                'attr' => ['maxlength' => 255],
                'constraints' => [
                    new Assert\NotBlank(message: 'Введите название напоминания.'),
                    new Assert\Length(max: 255, maxMessage: 'Допускается до 255 символов.'),
                    new Assert\Regex(pattern: '/\x00/', match: false, message: 'Недопустимый символ.'),
                ],
            ])
            ->add('dueDate', CalendarDateType::class, [
                'label' => 'Дата события',
                'required' => false,
            ])
            ->add('dueMileage', WholeNumberType::class, [
                'label' => 'Пробег события, км',
                'required' => false,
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
