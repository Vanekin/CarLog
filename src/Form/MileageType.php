<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class MileageType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('currentMileage', WholeNumberType::class, [
            'label' => 'Новый пробег, км',
            'constraints' => [new Assert\NotNull(message: 'Введите новый пробег.')],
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
