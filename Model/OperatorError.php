<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model;

use Magento\Framework\Exception\LocalizedException;

/** A validation error whose message is safe to display in Admin. */
final class OperatorError extends LocalizedException
{
}
