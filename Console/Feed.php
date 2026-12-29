<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Console;

use KramKit\EuProductSafetyFeed\Model\Adapter;
use KramKit\EuProductSafetyFeed\Model\Batch;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Feed extends Command
{
    private const MAX_MAPPING_BYTES = 65536;
    private const MAX_READBACK_BYTES = 5242880;

    public function __construct(
        private readonly State $state,
        private readonly Adapter $adapter,
        private readonly Json $json,
        private readonly Batch $batch
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:safety:feed')
            ->setDescription('Preview or compare published Allegro safety fields offline.')
            ->addArgument('operation', InputArgument::REQUIRED, 'preview, compare or compare-batch')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Exact Magento store view code')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Exact Magento store locale')
            ->addOption('environment', null, InputOption::VALUE_REQUIRED, 'sandbox or production')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'Exact Allegro seller account ID')
            ->addOption('marketplace', null, InputOption::VALUE_REQUIRED, 'Exact Allegro base marketplace')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Exact SKU in Magento and the Product Feed listing')
            ->addOption('mapping', null, InputOption::VALUE_REQUIRED, 'Local approved mapping JSON file')
            ->addOption('readback', null, InputOption::VALUE_REQUIRED, 'Local read-back JSON or batch JSON Lines file')
            ->addOption('offer-id', null, InputOption::VALUE_REQUIRED, 'Expected Allegro offer ID for compare');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn (): array => $this->runOffline($input, $output)
            );
            $exit = match ($result['status']) {
                'different' => self::FAILURE,
                'blocked' => self::INVALID,
                default => self::SUCCESS,
            };
        } catch (LocalizedException | \JsonException $error) {
            $result = ['status' => 'blocked', 'error' => $error->getMessage()];
            $exit = self::INVALID;
        }
        $this->write($output, $result);
        return $exit;
    }

    private function runOffline(InputInterface $input, OutputInterface $output): array
    {
        $operation = $input->getArgument('operation');
        if (!in_array($operation, ['preview', 'compare', 'compare-batch'], true)) {
            throw new LocalizedException(__('Choose preview, compare or compare-batch.'));
        }
        $target = [];
        foreach (['store', 'locale', 'environment', 'account', 'marketplace'] as $field) {
            $target[$field] = $input->getOption($field);
        }
        if ($operation === 'compare-batch') {
            foreach (['sku', 'mapping', 'offer-id'] as $option) {
                if ($input->getOption($option) !== null) {
                    return [
                        'type' => 'summary',
                        'status' => 'blocked',
                        'error' => (string)__('Specify sku, mapping and offer_id inside each batch offer row.'),
                        'counts' => ['matched' => 0, 'different' => 0, 'blocked' => 0],
                    ];
                }
            }
            return $this->batch->compare(
                $target,
                $input->getOption('readback'),
                fn (array $row) => $this->write($output, $row)
            );
        }

        $target['sku'] = $input->getOption('sku');
        $approved = $this->localJson($input->getOption('mapping'), self::MAX_MAPPING_BYTES);
        if ($operation === 'preview') {
            return ['status' => 'preview'] + $this->adapter->preview($target, $approved);
        }
        return $this->adapter->compare(
            $target,
            $approved,
            $this->localJson($input->getOption('readback'), self::MAX_READBACK_BYTES),
            (string)$input->getOption('offer-id')
        );
    }

    private function write(OutputInterface $output, array $result): void
    {
        $output->writeln($this->json->serialize($result), OutputInterface::OUTPUT_RAW);
    }

    private function localJson(mixed $path, int $limit): array
    {
        if (!is_string($path) || str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
            throw new LocalizedException(__('Choose a readable local JSON file.'));
        }
        $data = file_get_contents($path, false, null, 0, $limit + 1);
        if ($data === false || strlen($data) > $limit) {
            throw new LocalizedException(__('The JSON file is unavailable or exceeds its size limit.'));
        }
        $parsed = json_decode($data, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($parsed) || array_is_list($parsed)) {
            throw new LocalizedException(__('Provide a JSON object.'));
        }
        return $parsed;
    }
}
