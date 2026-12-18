<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class RecordFilterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('category', CategoryChoiceType::class, ['required' => false, 'placeholder' => 'Все категории'])
            ->add('from', CalendarDateType::class, ['required' => false, 'label' => 'Дата от'])
            ->add('to', CalendarDateType::class, [
                'required' => false,
                'label' => 'Дата до',
                'constraints' => [new Assert\GreaterThanOrEqual(
                    propertyPath: 'parent[from].data',
                    message: 'Дата начала не может быть позже даты окончания.',
                )],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['method' => 'GET', 'csrf_protection' => false]);
    }
}
