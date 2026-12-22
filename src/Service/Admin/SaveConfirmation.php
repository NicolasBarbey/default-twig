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

namespace BackOfficeDefaultTwigBundle\Service\Admin;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Says a form was saved, unless the save already left something to read: a message of
 * its own, a warning or a refusal.
 *
 * Read the messages waiting before the save, then confirm with them once it is done.
 */
final readonly class SaveConfirmation
{
    public function __construct(
        private RequestStack $requestStack,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function waitingMessages(): array
    {
        return $this->flashBag()?->peekAll() ?? [];
    }

    /**
     * @param array<string, mixed> $waitingBeforeTheSave
     */
    public function confirm(array $waitingBeforeTheSave): void
    {
        $flashBag = $this->flashBag();
        if ($flashBag === null || $flashBag->peekAll() !== $waitingBeforeTheSave) {
            return;
        }

        $flashBag->add('success', $this->translator->trans('Your changes have been saved.'));
    }

    private function flashBag(): ?FlashBagInterface
    {
        $request = $this->requestStack->getMainRequest();
        $session = $request?->hasSession() ? $request->getSession() : null;

        return $session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag() : null;
    }
}
