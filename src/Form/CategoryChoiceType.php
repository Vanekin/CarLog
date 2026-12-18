<?php

declare(strict_types=1);

namespace App\Form;

use App\Repository\CategoryRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CategoryChoiceType extends AbstractType
{
    public function __construct(private readonly CategoryRepository $categories)
    {
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => 'Категория',
            'choices' => fn (Options $options): array => $this->categories->findBy([], ['id' => 'ASC']),
            'choice_value' => 'slug',
            'choice_label' => 'name',
            'invalid_message' => 'Выберите категорию из списка.',
        ]);
    }
}
