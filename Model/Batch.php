<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model;

use Magento\Framework\Exception\LocalizedException;
use stdClass;

class Batch
{
    private const MAX_OFFERS = 1000;
    private const MAX_LINE_BYTES = 5 * 1024 * 1024;
    private const MAX_FILE_BYTES = 64 * 1024 * 1024;

    public function __construct(
        private readonly Adapter $adapter,
        private readonly Allegro $allegro
    ) {
    }

    /**
     * Read one seller header and one offer per subsequent JSON line.
     *
     * @param array $target Exact store, locale and seller destination
     * @param mixed $path Local JSON Lines path
     * @param callable(array): void $writeRow Emits the result for a processed offer
     */
    public function compare(array $target, mixed $path, callable $writeRow): array
    {
        $counts = ['matched' => 0, 'different' => 0, 'blocked' => 0];
        $summary = ['type' => 'summary'];
        $bytes = 0;
        $line = 1;
        $seenOffers = [];
        $stream = null;
        try {
            $this->allegro->validateDestination($target);
            $stream = $this->openFile($path);
            $header = $this->object($this->readLine($stream, $bytes) ?? '');
            $seller = [
                'environment' => $header->environment ?? null,
                'seller' => [
                    'id' => $header->seller->id ?? null,
                    'baseMarketplace' => ['id' => $header->seller->baseMarketplace->id ?? null],
                ],
            ];
            $this->allegro->validateSeller($target, $seller);
            $producers = $this->contactIds($header->responsible_producers ?? null, 'responsibleProducers');
            $personPages = property_exists($header, 'responsible_persons') ? $header->responsible_persons : [];
            $persons = $this->contactIds($personPages, 'responsiblePersons');

            $pending = [];
            $buffered = 0;
            $flush = function () use (&$pending, &$buffered, &$counts, $seller, $writeRow): void {
                $rows = $pending;
                $pending = [];
                $buffered = 0;
                $this->flush($rows, $seller, $writeRow, $counts);
            };
            try {
                for ($line = 2; ($data = $this->readLine($stream, $bytes)) !== null; ++$line) {
                    if ($line > self::MAX_OFFERS + 1) {
                        throw new LocalizedException(__('The batch exceeds the limit of %1 offer rows.', self::MAX_OFFERS));
                    }
                    if ($buffered + strlen($data) > 524288) {
                        $flush();
                    }
                    $offerId = null;
                    try {
                        $record = $this->object($data);
                        $offerId = $record->offer_id ?? null;
                        if (!$this->allegro->isNumericId($offerId)) {
                            throw new LocalizedException(__('Provide offer_id as the exact numeric Allegro ID string.'));
                        }
                        if (isset($seenOffers[$offerId])) {
                            throw new LocalizedException(
                                __('This offer ID first appeared on line %1.', $seenOffers[$offerId])
                            );
                        }
                        $seenOffers[$offerId] = $line;
                        $pending[$line] = $this->prepareOffer($target, $record, $producers, $persons, $offerId);
                    } catch (LocalizedException $error) {
                        $pending[$line] = $this->blocked($error, $offerId);
                    }
                    $buffered += strlen($data);
                    if (count($pending) >= 50) {
                        $flush();
                    }
                }
            } catch (LocalizedException $error) {
                $flush();
                throw $error;
            }
            $flush();
            if ($line === 2) {
                throw new LocalizedException(__('Provide at least one offer row after the seller header.'));
            }
        } catch (LocalizedException $error) {
            $summary += ['line' => $line, 'error' => $error->getMessage()];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $status = 'matched';
        if ($counts['different']) {
            $status = 'different';
        }
        if ($counts['blocked'] || isset($summary['error'])) {
            $status = 'blocked';
        }
        return $summary + ['status' => $status, 'counts' => $counts];
    }

    /** Share reads within one window only. Preserve failure isolation and the original output order. */
    private function flush(array $pending, array $seller, callable $writeRow, array &$counts): void
    {
        $mappings = [];
        foreach ($pending as $line => $row) {
            if (isset($row['mapping'])) {
                $mappings[$line] = $row['mapping'];
            }
        }
        try {
            $panels = $this->adapter->publications($mappings);
        } catch (LocalizedException $error) {
            $panels = array_fill_keys(array_keys($mappings), $error);
        }
        foreach ($pending as $line => $row) {
            $result = $row;
            if (isset($row['mapping'])) {
                try {
                    $panel = $panels[$line];
                    if ($panel instanceof LocalizedException) {
                        throw $panel;
                    }
                    $result = $this->adapter->comparison(
                        $this->adapter->listing($row['mapping'], $panel),
                        $seller + ['offer' => $row['offer']],
                        $row['offer_id']
                    );
                } catch (LocalizedException $error) {
                    $result = $this->blocked($error, $row['offer_id']);
                }
            }
            ++$counts[$result['status']];
            $writeRow(['type' => 'offer', 'line' => $line] + $result);
        }
    }

    private function blocked(LocalizedException $error, mixed $offerId): array
    {
        $result = ['status' => 'blocked', 'error' => $error->getMessage()];
        if ($this->allegro->isNumericId($offerId)) {
            $result['offer_id'] = $offerId;
        }
        return $result;
    }

    private function prepareOffer(
        array $target,
        stdClass $record,
        array $producers,
        array $persons,
        string $offerId
    ): array {
        $approved = $record->mapping ?? null;
        if (!$approved instanceof stdClass) {
            throw new LocalizedException(__('Provide the approved mapping as a JSON object.'));
        }
        $offer = $record->offer ?? null;
        if (!$offer instanceof stdClass || !is_array($offer->productSet ?? null)
            || count($offer->productSet) !== 1 || !$offer->productSet[0] instanceof stdClass
        ) {
            throw new LocalizedException(__('Provide an offer object with one product in the offer.productSet array.'));
        }
        $target['sku'] = $record->sku ?? null;
        $mapping = $this->allegro->mapping($target, (array)$approved);
        if (!isset($producers[$mapping['responsible_producer_id']])) {
            throw new LocalizedException(
                __('The approved producer ID is missing from the captured seller producer pages.')
            );
        }
        $personId = $mapping['responsible_person_id'];
        if ($personId !== null && !isset($persons[$personId])) {
            throw new LocalizedException(
                __('The approved person ID is missing from the captured seller person pages.')
            );
        }
        return ['mapping' => $mapping, 'offer' => $this->toArray($offer), 'offer_id' => $offerId];
    }

    private function contactIds(mixed $pages, string $field): array
    {
        if (!is_array($pages) || ($field === 'responsibleProducers' && !$pages)) {
            throw new LocalizedException(__('Provide captured list response pages for %1 as a JSON array.', $field));
        }
        $ids = [];
        $totalCount = null;
        foreach ($pages as $index => $page) {
            $entries = $page->{$field} ?? null;
            $count = $page->count ?? null;
            $total = $page->totalCount ?? null;
            if (!is_array($entries) || $count !== count($entries) || $count > 1000
                || !is_int($total) || $total < $count || ($totalCount !== null && $total !== $totalCount)
            ) {
                throw new LocalizedException(
                    __('The %1 page %2 has invalid list or pagination metadata.', $field, $index + 1)
                );
            }
            $totalCount = $total;
            foreach ($entries as $entry) {
                $id = $entry->id ?? null;
                if (!$this->allegro->isContactId($id) || isset($ids[$id])) {
                    throw new LocalizedException(
                        __('The %1 page %2 has an invalid or repeated seller contact ID.', $field, $index + 1)
                    );
                }
                $ids[$id] = true;
            }
            if (count($ids) > $totalCount) {
                throw new LocalizedException(__('The captured %1 pages contain more records than totalCount.', $field));
            }
        }
        return $ids;
    }

    private function openFile(mixed $path)
    {
        if (!is_string($path) || str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
            throw new LocalizedException(__('Choose a readable local JSON Lines file.'));
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new LocalizedException(__('The JSON Lines file could not be opened.'));
        }
        return $stream;
    }

    /** @param resource $stream */
    private function readLine($stream, int &$bytes): ?string
    {
        $line = fgets($stream, self::MAX_LINE_BYTES + 2);
        if ($line === false) {
            if (feof($stream)) {
                return null;
            }
            throw new LocalizedException(__('The JSON Lines file could not be read to completion.'));
        }
        $length = strlen($line);
        if ($length > self::MAX_LINE_BYTES) {
            throw new LocalizedException(__('A JSON Lines record exceeds the 5 MiB limit.'));
        }
        $bytes += $length;
        if ($bytes > self::MAX_FILE_BYTES) {
            throw new LocalizedException(__('The JSON Lines file exceeds the 64 MiB limit.'));
        }
        return $line;
    }

    private function object(string $data): stdClass
    {
        try {
            $value = json_decode($data, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new LocalizedException(__('Invalid JSON record. %1', $error->getMessage()));
        }
        if (!$value instanceof stdClass) {
            throw new LocalizedException(__('Provide a JSON object on each line.'));
        }
        return $value;
    }

    private function toArray(array|stdClass $value): array
    {
        $result = [];
        foreach ((array)$value as $key => $item) {
            $result[$key] = is_array($item) || $item instanceof stdClass ? $this->toArray($item) : $item;
        }
        return $result;
    }
}
