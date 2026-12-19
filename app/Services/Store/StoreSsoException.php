<?php

namespace App\Services\Store;

final class StoreSsoException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status,
    ) {
        parent::__construct($reason);
    }
}
