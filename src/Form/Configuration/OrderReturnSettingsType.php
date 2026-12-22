<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BackOfficeDefaultTwigBundle\Form\Configuration;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Action\OrderReturn;

/**
 * The settings of the product returns: whether customers can ask for one, for which orders,
 * and what the shop does with the goods and with the requests it leaves unanswered.
 */
final class OrderReturnSettingsType extends AbstractType
{
    public const FIELD_ENABLED = 'enabled';
    public const FIELD_WINDOW_DAYS = 'window_days';
    public const FIELD_ORDER_STATUSES = 'order_statuses';
    public const FIELD_CUMULATIVE_QUANTITY = 'cumulative_quantity';
    public const FIELD_RESTOCK_MODE = 'restock_mode';
    public const FIELD_UNANSWERED_REQUEST_DAYS = 'unanswered_request_days';

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(self::FIELD_ENABLED, CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('Let customers ask for a return'),
            ])
            ->add(self::FIELD_WINDOW_DAYS, IntegerType::class, [
                'constraints' => [new NotNull(), new Range(min: 0)],
                'label' => $this->translator->trans('Return period (days)'),
                'help' => $this->translator->trans('Days a customer can ask for a return, counted from the last time the order went to Sent.'),
            ])
            ->add(self::FIELD_ORDER_STATUSES, ChoiceType::class, [
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'choices' => $options['order_status_choices'],
                'label' => $this->translator->trans('Order statuses that can be returned'),
                'help' => $this->translator->trans('None ticked: any paid status'),
            ])
            ->add(self::FIELD_CUMULATIVE_QUANTITY, CheckboxType::class, [
                'required' => false,
                'label' => $this->translator->trans('Units already returned can\'t be asked back'),
                'help' => $this->translator->trans('Untick it for a shop that settles an exchange with a new shipment: the same units can then be asked back again.'),
            ])
            ->add(self::FIELD_RESTOCK_MODE, ChoiceType::class, [
                'constraints' => [new NotBlank()],
                'label' => $this->translator->trans('Putting returned goods back in stock'),
                'expanded' => true,
                'choices' => [
                    $this->translator->trans('Every item received goes back in stock') => OrderReturn::RESTOCK_MODE_AUTO,
                    $this->translator->trans('Only the items marked resellable on reception go back in stock') => OrderReturn::RESTOCK_MODE_RESELLABLE,
                    $this->translator->trans('Nothing goes back in stock') => OrderReturn::RESTOCK_MODE_NEVER,
                ],
            ])
            ->add(self::FIELD_UNANSWERED_REQUEST_DAYS, IntegerType::class, [
                'constraints' => [new NotNull(), new Range(min: 0)],
                'label' => $this->translator->trans('Days before an unanswered request expires'),
                'help' => $this->translator->trans('Days a request waits for your answer before it expires by itself, counted from its last change. 0 = never.'),
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults(['csrf_token_id' => 'admin.order-return-settings', 'order_status_choices' => []])
            ->setAllowedTypes('order_status_choices', 'array');
    }
}
