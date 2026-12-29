<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

interface ChannelInterface
{
    /** Return field names, remote state for drift checks and an optional isolated correction. */
    public function inspect(Gateway $api, array $target, array $approved, array $panel): array;

    /** The caller must reserve the command before handing it to a remote service. */
    public function send(Gateway $api, array $target, array $change): void;
}
