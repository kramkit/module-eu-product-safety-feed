<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Console;

use KramKit\EuProductSafetyFeed\Model\Direct\Workflow;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Direct extends Command
{
    private const FIELDS = ['store', 'locale', 'environment', 'account', 'marketplace', 'sku', 'offer-id'];

    public function __construct(private readonly State $state, private readonly Workflow $workflow)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:safety:direct')
            ->setDescription('Check seller safety fields and review targeted Allegro updates.')
            ->addArgument('operation', InputArgument::REQUIRED, 'check, plan, apply, observe, status or cancel')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Authorized deployment connection name')
            ->addOption('channel', null, InputOption::VALUE_REQUIRED, 'allegro or ebay')
            ->addOption('mapping', null, InputOption::VALUE_REQUIRED, 'Local approved mapping JSON file')
            ->addOption('plan', null, InputOption::VALUE_REQUIRED, 'Exact reviewed plan UUID')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Submit this one reviewed change during apply')
            ->addOption('show-fields', null, InputOption::VALUE_NONE, 'Show proposed public fields for check or plan');
        foreach (self::FIELDS as $field) {
            $this->addOption($field, null, InputOption::VALUE_REQUIRED, 'Exact approved ' . $field);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $target = [];
            foreach (self::FIELDS as $field) {
                $target[str_replace('-', '_', $field)] = $input->getOption($field);
            }
            $approved = $this->mapping($input->getOption('mapping'));
            $result = $this->state->emulateAreaCode(Area::AREA_ADMINHTML, fn (): array => $this->workflow->run(
                $input->getArgument('operation'),
                (string)$input->getOption('connection'),
                (string)$input->getOption('channel'),
                $target,
                $approved,
                $input->getOption('plan'),
                $input->getOption('confirm'),
                $input->getOption('show-fields')
            ));
        } catch (Failure $error) {
            $result = ['status' => 'blocked', 'error' => 'marketplace_request_failed',
                'http_status' => $error->httpStatus, 'retry_after' => $error->retryAfter];
        } catch (LocalizedException $error) {
            $result = ['status' => 'blocked', 'error' => $error->getMessage()];
        } catch (\Throwable $error) {
            $result = ['status' => 'blocked', 'error' => 'request_could_not_be_verified'];
        }
        $output->writeln(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
        return match ($result['status']) {
            'matched', 'planned', 'verified', 'cancelled' => self::SUCCESS,
            'different' => self::FAILURE,
            'pending', 'dispatching', 'submitted' => 3,
            default => self::INVALID,
        };
    }

    private function mapping(mixed $path): array
    {
        if (!is_string($path) || str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
            throw new LocalizedException(__('Choose a readable local mapping file.'));
        }
        $data = file_get_contents($path, false, null, 0, 65537);
        if ($data === false || strlen($data) > 65536) {
            throw new LocalizedException(__('The mapping must fit within 64 KiB.'));
        }
        $value = json_decode($data, true, 32);
        if (!is_array($value) || array_is_list($value)) {
            throw new LocalizedException(__('Provide a valid JSON mapping object.'));
        }
        return $value;
    }
}
