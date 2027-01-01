<?php

/**
 * This file is part of Milpa Data — the runtime-native persistence primitive of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/data
 */

declare(strict_types=1);

namespace Milpa\Data;

/**
 * Subscriber notified by {@see ObservingRepository} after a `save()`, `delete()`, `transition()`,
 * or `transitionAll()` commits.
 *
 * Cache tag invalidators, URL history recorders, and audit sinks implement this seam to react to
 * persistence writes without coupling to any concrete storage backend. Notifications fire strictly
 * after storage commits; if a subscriber throws, the write remains committed and remaining
 * subscribers are not notified.
 */
interface WriteObserverInterface
{
    /**
     * Handles a committed repository mutation event.
     *
     * @param WriteEvent<EntityInterface> $event the committed save or delete notification
     */
    public function onWrite(WriteEvent $event): void;
}
