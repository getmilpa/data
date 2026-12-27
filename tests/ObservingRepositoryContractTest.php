<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/data
 */

declare(strict_types=1);

namespace Milpa\Data\Tests;

use Milpa\Data\InMemoryRepository;
use Milpa\Data\ObservingRepository;
use Milpa\Data\RepositoryInterface;
use Milpa\Data\Tests\Fixtures\TestEntity;
use Milpa\Data\WriteEvent;
use Milpa\Data\WriteObserverInterface;

/**
 * Verifies that {@see ObservingRepository} preserves the complete {@see RepositoryInterface}
 * and {@see \Milpa\Data\PagesResults} contract without altering backend behavior.
 */
final class ObservingRepositoryContractTest extends RepositoryContractTestCase
{
    protected function createRepository(): RepositoryInterface
    {
        $noop = new class () implements WriteObserverInterface {
            public function onWrite(WriteEvent $event): void
            {
            }
        };

        return new ObservingRepository(
            new InMemoryRepository(TestEntity::class),
            TestEntity::class,
            $noop,
        );
    }
}
