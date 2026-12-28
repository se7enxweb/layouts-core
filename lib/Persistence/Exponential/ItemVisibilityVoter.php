<?php

declare(strict_types=1);

namespace Netgen\Layouts\Persistence\Exponential;

use Netgen\Layouts\API\Values\Collection\Item;
use Netgen\Layouts\Collection\Item\VisibilityVoterInterface;

/**
 * Hides the items which are not visible now according to their settings in Exponential.
 */
final class ItemVisibilityVoter implements VisibilityVoterInterface
{
    public function __construct(
        private BlockSettings $blockSettings,
        private PageLifetime $pageLifetime,
    ) {}

    public function vote(Item $item): int
    {
        $settings = $this->blockSettings->recall($item->id->toString(), $item->status);
        if ($settings === null) {
            return self::ABSTAIN;
        }

        [$isVisible, $nextChange] = BlockSettings::getVisibility($settings['config']);
        $this->pageLifetime->limitUntil($nextChange);

        return $isVisible ? self::ABSTAIN : self::NO;
    }
}
