<?php

declare(strict_types=1);

namespace Lle\ImportBundle\Tests\Helper;

use Lle\ImportBundle\Contracts\ImportHelperInterface;
use Lle\ImportBundle\Exception\HelperException;
use Lle\ImportBundle\Helper\Helper;
use PHPUnit\Framework\TestCase;

class HelperTest extends TestCase
{
    public function testFindsTheHelperByItsClass(): void
    {
        $helper = new BaseHelper();

        $this->assertSame($helper, (new Helper([$helper]))->getHelper(BaseHelper::class));
    }

    public function testExactClassIsPreferredToASubclass(): void
    {
        $child = new ChildHelper();
        $base = new BaseHelper();

        $this->assertSame($base, (new Helper([$child, $base]))->getHelper(BaseHelper::class));
    }

    public function testSubclassIsFoundWhenTheClassIsNotRegistered(): void
    {
        $child = new ChildHelper();

        $this->assertSame($child, (new Helper([$child]))->getHelper(BaseHelper::class));
    }

    public function testUnknownHelperIsRefused(): void
    {
        $this->expectException(HelperException::class);

        (new Helper([]))->getHelper(BaseHelper::class);
    }
}

class BaseHelper implements ImportHelperInterface
{
    public function completeData(object &$entity, array $data, array $additionnalData = []): void
    {
    }

    public function beforeImport(array $additionnalData = []): void
    {
    }

    public function afterImport(array $additionnalData = []): void
    {
    }
}

class ChildHelper extends BaseHelper
{
}
