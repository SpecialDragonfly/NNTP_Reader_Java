<?php

declare(strict_types=1);

namespace Reader;

/** What the home page shows for one component. */
final readonly class Status
{
    public function __construct(
        public string $label,
        public bool $ok,
        public string $text,
        public ?string $detail = null,
    ) {
    }
}
