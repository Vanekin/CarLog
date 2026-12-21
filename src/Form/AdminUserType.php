<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Constraints as Assert;

final class AdminUserType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Имя',
                'attr' => ['autocomplete' => 'name', 'maxlength' => 255],
                'invalid_message' => 'Введите имя текстом.',
                'constraints' => [
                    new Assert\NotBlank(message: 'Введите имя.'),
                    new Assert\Length(max: 255, maxMessage: 'Имя не должно превышать 255 символов.'),
                    new Assert\Regex(pattern: '/\x00/', match: false, message: 'Недопустимый символ в имени.'),
                ],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Email',
                'help' => 'При смене адреса подтверждение сбросится. Подтвердите новый email отдельным сохранением.',
                'attr' => ['autocomplete' => 'email', 'maxlength' => 255],
                'invalid_message' => 'Введите адрес электронной почты.',
                'constraints' => [
                    new Assert\NotBlank(message: 'Введите адрес электронной почты.'),
                    new Assert\Length(max: 255, maxMessage: 'Адрес не должен превышать 255 символов.'),
                    new Assert\Email(message: 'Укажите корректный адрес электронной почты.'),
                ],
            ])
            ->add('password', PasswordType::class, [
                'label' => 'Новый пароль',
                'required' => false,
                'help' => 'Оставьте поле пустым, чтобы сохранить текущий пароль',
                'attr' => ['autocomplete' => 'new-password'],
                'invalid_message' => 'Введите пароль текстом.',
                'constraints' => [
                    new Assert\Length(min: 8, minMessage: 'Пароль должен содержать не менее 8 символов.'),
                    new Assert\Length(
                        max: PasswordHasherInterface::MAX_PASSWORD_LENGTH,
                        countUnit: Assert\Length::COUNT_BYTES,
                        maxMessage: 'Слишком длинный пароль.',
                    ),
                ],
            ])
            ->add('verified', CheckboxType::class, ['required' => false, 'label' => 'Email подтверждён'])
            ->add('blocked', CheckboxType::class, ['required' => false, 'label' => 'Аккаунт заблокирован']);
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
