<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

use KramKit\EuProductSafetyFeed\Model\Adapter;
use KramKit\EuProductSafetyFeed\Model\Allegro;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Exception\LocalizedException;

class Workflow
{
    private const IN_FLIGHT = ['dispatching', 'submitted', 'uncertain'];

    public function __construct(
        private readonly Adapter $adapter,
        private readonly Connections $connections,
        private readonly Journal $journal,
        private readonly AllegroChannel $allegro,
        private readonly EbayChannel $ebay,
        private readonly Allegro $scope
    ) {
    }

    public function run(
        string $operation,
        string $name,
        string $channel,
        array $target,
        array $approved,
        ?string $plan = null,
        bool $confirm = false,
        bool $showFields = false
    ): array {
        $this->validate($operation, $channel, $target, $approved, $plan, $confirm, $showFields);
        $scope = $this->digest([$channel, $name, $target, $approved]);
        $row = $plan === null ? null : $this->journal->find($plan, $scope);
        $result = ['channel' => $channel, 'scope' => $target,
            'profile_id' => $approved['profile_id'], 'revision' => $approved['revision']];
        if ($row) {
            $result += ['plan' => $plan, 'expires_at' => gmdate('c', (int)$row['expires_at'])];
            if ($operation === 'status') {
                return ['status' => $row['status'] === 'planned' && (int)$row['expires_at'] <= time()
                    ? 'expired' : $row['status']] + $result;
            }
            if ($operation === 'cancel') {
                $this->journal->transition($plan, 'planned', 'cancelled');
                return ['status' => 'cancelled'] + $result;
            }
            if ($operation === 'apply' && ($row['status'] !== 'planned' || (int)$row['expires_at'] <= time())) {
                throw new LocalizedException(__('This plan has expired or was already used. Check its status.'));
            }
            if ($operation === 'observe' && $row['status'] === 'planned') {
                throw new LocalizedException(__('This plan has not been submitted. Use status to check it locally.'));
            }
            if ($operation === 'observe' && !in_array($row['status'], self::IN_FLIGHT, true)) {
                return ['status' => $row['status']] + $result;
            }
        }

        $api = $this->connections->open($name, $channel, $target, $operation === 'apply');
        if ($operation === 'observe') {
            return $this->observe($api, $row, $target, $approved) + $result;
        }
        $provider = $channel === 'allegro' ? $this->allegro : $this->ebay;
        $panel = $this->adapter->publication($approved);
        $review = $provider->inspect($api, $target, $approved, $panel);
        $result['differences'] = $review['differences'];
        if (isset($review['reason'])) {
            $result['reason'] = $review['reason'];
        }
        if ($showFields && isset($review['suggestion'])) {
            $result['suggestion'] = $review['suggestion'];
        }
        $digest = $this->digest([$panel, $review['before'], $review['change']]);
        if ($operation === 'apply') {
            if (!$review['change'] || isset($review['reason']) || !hash_equals($row['plan_hash'], $digest)
                || $this->adapter->publication($approved) !== $panel
            ) {
                throw new LocalizedException(__('The proposed update changed. Cancel this plan and review a fresh one.'));
            }
            return $this->dispatch($api, $target, $plan, $review['change']) + $result;
        }
        if ($channel === 'allegro' && isset($review['reason'])) {
            return ['status' => 'blocked'] + $result;
        }
        if (!$review['differences']) {
            return ['status' => 'matched'] + $result;
        }
        if ($operation === 'check' || !$review['change'] || $channel !== 'allegro') {
            return ['status' => 'different'] + $result;
        }
        $key = $this->digest([$channel, $target['environment'], $target['account'], $target['offer_id']]);
        $row = $this->journal->plan($key, $scope, $this->digest($review['identity']), $digest);
        return [
            'status' => 'planned',
            'plan' => $row['command_id'],
            'expires_at' => gmdate('c', (int)$row['expires_at']),
        ] + $result;
    }

    private function dispatch(Gateway $api, array $target, string $id, array $change): array
    {
        $this->journal->transition($id, 'planned', 'dispatching');
        $state = 'submitted';
        try {
            $this->allegro->send($api, ['command_id' => $id] + $target, $change);
        } catch (Failure $error) {
            $state = in_array($error->httpStatus, [400, 401, 403, 405, 413, 415, 422, 429], true)
                ? 'rejected' : 'uncertain';
        } catch (\Throwable $error) {
            $state = 'uncertain';
        }
        try {
            $this->journal->transition($id, 'dispatching', $state);
        } catch (\Throwable $error) {
            // The committed reservation survives a worker failure, including failure to record acceptance.
            $state = 'uncertain';
        }
        return ['status' => $state, 'command_id' => $id];
    }

    private function observe(Gateway $api, array $row, array $target, array $approved): array
    {
        $this->scope->validateSeller($target, [
            'environment' => $target['environment'], 'seller' => $api->get('/me'),
        ]);
        $id = $row['command_id'];
        $response = $api->get('/sale/offer-modification-commands/' . $id);
        if (($response['id'] ?? null) !== $id) {
            throw new LocalizedException(__('The marketplace returned a different command ID.'));
        }
        if (empty($response['completedAt'])) {
            return ['status' => 'pending'];
        }
        $counts = $response['taskCount'] ?? [];
        if (($counts['total'] ?? null) !== 1
            || !in_array([$counts['success'] ?? null, $counts['failed'] ?? null], [[1, 0], [0, 1]], true)
        ) {
            throw new LocalizedException(__('The command result does not account for exactly one offer.'));
        }
        if ($counts['failed'] === 1) {
            $this->journal->transition($id, $row['status'], 'failed');
            return ['status' => 'failed'];
        }
        try {
            $panel = $this->adapter->publication($approved);
            $review = $this->allegro->inspect($api, $target, $approved, $panel);
            $valid = !isset($review['reason']) && !$review['differences']
                && hash_equals($row['identity_hash'], $this->digest($review['identity']))
                && $this->adapter->publication($approved) === $panel;
        } catch (LocalizedException $error) {
            $valid = false;
        }
        $state = $valid ? 'verified' : 'review_required';
        $this->journal->transition($id, $row['status'], $state);
        return ['status' => $state, 'differences' => $review['differences'] ?? []];
    }

    private function validate(
        string $operation,
        string $channel,
        array $target,
        array $approved,
        ?string $plan,
        bool $confirm,
        bool $showFields
    ): void {
        $preview = in_array($operation, ['check', 'plan'], true);
        if (!in_array($channel, ['allegro', 'ebay'], true)
            || (!$preview && (!in_array($operation, ['apply', 'observe', 'cancel', 'status'], true)
                || $channel !== 'allegro' || !$plan || $showFields))
            || ($preview && $plan !== null) || $confirm !== ($operation === 'apply')
        ) {
            throw new LocalizedException(__('Check the operation, plan and flags. Only apply requires --confirm.'));
        }
        foreach (['store', 'locale', 'account', 'environment', 'marketplace', 'offer_id', 'sku'] as $key) {
            $value = $target[$key] ?? null;
            if (!is_string($value) || trim($value) === '' || trim($value) !== $value || strlen($value) > 255
                || preg_match('/\p{Cc}/u', $value) !== 0 || $value !== ($approved[$key] ?? null)
            ) {
                throw new LocalizedException(__('Check the exact approved value for %1.', $key));
            }
        }
        $ref = $approved['approval_reference'] ?? null;
        if (!is_int($approved['profile_id'] ?? null) || $approved['profile_id'] < 1
            || !is_int($approved['revision'] ?? null) || $approved['revision'] < 1
            || !is_string($ref) || trim($ref) === '' || mb_strlen($ref) > 255 || preg_match('/\p{Cc}/u', $ref) !== 0
        ) {
            throw new LocalizedException(__('Supply a positive profile ID, published revision and approval reference.'));
        }
    }

    private function digest(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
