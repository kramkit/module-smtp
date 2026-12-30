<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

final readonly class TemplateContext
{
    public function __construct(
        public string $templateClass = 'unknown',
        public ?int $orderId = null,
        public ?int $orderStoreId = null
    ) {
    }
}
