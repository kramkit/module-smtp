<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\History;

use KramKit\Smtp\Model\History\FilterState;
use KramKit\Smtp\Model\History\Repository;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;

class Export extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::export';

    public function __construct(
        Action\Context $context,
        private readonly FilterState $filters,
        private readonly Repository $repository
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_Smtp::history');
    }

    public function execute(): ResultInterface
    {
        try {
            $data = $this->filters->current();
            $result = $this->repository->listing(array_keys($data['stores']), $data['filters'], null, false, true);
            $body = $this->csv($result['rows']);
            return $this->resultFactory->create('raw')
                ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="smtp-delivery-history.csv"', true)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)
                ->setContents($body);
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The current history view could not be exported.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
    }

    private function csv(array $rows): string
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open the CSV stream.');
        }
        try {
            fputcsv($stream, [
                'UTC observation', 'Store ID', 'Submission', 'Template class', 'Relay role', 'Transport status',
                'Stage', 'SMTP reply', 'Elapsed milliseconds', 'Provider observations',
            ], ',', '"', '');
            foreach ($rows as $row) {
                $evidence = array_map(static fn (array $receipt): string =>
                    $receipt['provider'] . ' ' . $receipt['status'] . ' @ ' . gmdate('c', (int) $receipt['observed_at']),
                    $row['receipts']);
                $fields = [
                    gmdate('c', (int) $row['observed_at']), $row['store_id'], $row['submission_id'], $row['template_class'],
                    $row['relay_role'], $row['status'], $row['stage'], $row['smtp_code'], $row['elapsed_ms'],
                    implode(' | ', $evidence),
                ];
                $safe = array_map(static function ($value): string {
                    $value = (string) $value;
                    return preg_match('/^[\s\x00-\x20]*[=+@-]/', $value) ? "'" . $value : $value;
                }, $fields);
                fputcsv($stream, $safe, ',', '"', '');
            }
            rewind($stream);
            $body = stream_get_contents($stream);
            if ($body === false) {
                throw new \RuntimeException('Unable to read the CSV stream.');
            }
            return $body;
        } finally {
            fclose($stream);
        }
    }
}
