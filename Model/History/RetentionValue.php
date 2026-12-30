<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class RetentionValue extends Value
{
    public function beforeSave()
    {
        if (filter_var($this->getValue(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]) === false) {
            throw new LocalizedException(__('Enter an SMTP history retention from 1 to 90 days.'));
        }
        return parent::beforeSave();
    }
}
