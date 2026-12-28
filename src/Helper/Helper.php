<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Helper;

use Lle\ImportBundle\Contracts\ImportHelperInterface;
use Lle\ImportBundle\Exception\HelperException;

class Helper
{
    public function __construct(
        protected iterable $helpers,
    ) {
    }

    /**
     * @param class-string $class
     */
    public function getHelper(string $class): ImportHelperInterface
    {
        // The exact class first, then a subclass (a lazy proxy of a helper is a subclass of it).
        foreach ([true, false] as $exact) {
            /** @var ImportHelperInterface $helper */
            foreach ($this->helpers as $helper) {
                if ($exact ? $helper::class === $class : $helper instanceof $class) {
                    return $helper;
                }
            }
        }

        throw new HelperException('Import helper: class "' . $class . '" not found');
    }
}
