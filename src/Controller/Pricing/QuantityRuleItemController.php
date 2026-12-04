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

namespace BackOfficeDefaultTwigBundle\Controller\Pricing;

use BackOfficeDefaultTwigBundle\Repository\QuantityRuleItemRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleRepository;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleRefusedException;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleWriteGate;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleWriter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\QuantityRule;

#[Route('/admin/pricing/quantity-rules/{quantity_rule_id}/items', name: 'admin.pricing.quantity_rule.item_', requirements: ['quantity_rule_id' => '\d+'], methods: ['POST'])]
final class QuantityRuleItemController
{
    public const ADD_LABEL = 'Quantity rule line addition';
    public const UPDATE_LABEL = 'Quantity rule line update';
    public const DELETION_LABEL = 'Quantity rule line deletion';

    public function __construct(
        private readonly QuantityRuleRepository $rules,
        private readonly QuantityRuleItemRepository $items,
        private readonly QuantityRuleWriter $writer,
        private readonly QuantityRuleWriteGate $gate,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/add', name: 'add')]
    public function add(int $quantity_rule_id, Request $request): Response
    {
        return $this->write($quantity_rule_id, $request, AccessManager::CREATE, self::ADD_LABEL, 'Line added.', function (QuantityRule $rule) use ($request): string {
            $saleElementId = (int) $request->request->get('pse_id', 0);
            $productId = (int) $request->request->get('product_id', 0);
            $item = $this->writer->saveItem(
                $rule,
                null,
                $saleElementId > 0 ? null : ($productId > 0 ? $productId : null),
                $saleElementId > 0 ? $saleElementId : null,
                $this->writer->readConstraints($request->request),
            );

            return \sprintf('Line %d added to the quantity rule set %s', $item->getId(), $rule->getCode());
        });
    }

    #[Route('/{item_id}/update', name: 'update', requirements: ['item_id' => '\d+'])]
    public function update(int $quantity_rule_id, int $item_id, Request $request): Response
    {
        return $this->write($quantity_rule_id, $request, AccessManager::UPDATE, self::UPDATE_LABEL, 'Line saved.', function (QuantityRule $rule) use ($item_id, $request): string {
            $item = $this->items->findInRule((int) $rule->getId(), $item_id)
                ?? throw new QuantityRuleRefusedException($this->translator->trans('This line does not exist.'));

            $this->writer->saveItem($rule, $item, null, null, $this->writer->readConstraints($request->request));

            return \sprintf('Line %d of the quantity rule set %s updated', $item_id, $rule->getCode());
        });
    }

    #[Route('/{item_id}/delete', name: 'delete', requirements: ['item_id' => '\d+'])]
    public function delete(int $quantity_rule_id, int $item_id, Request $request): Response
    {
        return $this->write($quantity_rule_id, $request, AccessManager::DELETE, self::DELETION_LABEL, 'Line deleted.', function (QuantityRule $rule) use ($item_id): string {
            $item = $this->items->findInRule((int) $rule->getId(), $item_id)
                ?? throw new QuantityRuleRefusedException($this->translator->trans('This line does not exist.'));

            $this->writer->deleteItem($item);

            return \sprintf('Line %d of the quantity rule set %s deleted', $item_id, $rule->getCode());
        });
    }

    /**
     * @param callable(QuantityRule): string $write
     */
    private function write(int $quantityRuleId, Request $request, string $access, string $label, string $success, callable $write): Response
    {
        $back = $this->urls->generate('admin.pricing.quantity_rule.view', array_filter([
            'quantity_rule_id' => $quantityRuleId,
            'tab' => 'items',
            'q' => trim((string) $request->request->get('q', '')),
            'page' => max(1, (int) $request->request->get('page', 1)),
        ], static fn (mixed $value): bool => '' !== $value && 1 !== $value));

        return $this->gate->run($request, $access, $label, $back, $quantityRuleId, $success, function () use ($quantityRuleId, $write): string {
            $rule = $this->rules->find($quantityRuleId)
                ?? throw new QuantityRuleRefusedException($this->translator->trans('This quantity rule set does not exist.'));

            return $write($rule);
        });
    }
}
