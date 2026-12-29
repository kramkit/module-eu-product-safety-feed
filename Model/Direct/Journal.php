<?php
declare(strict_types=1);

namespace KramKit\EuProductSafetyFeed\Model\Direct;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;

class Journal
{
    private const TTL = 900;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** One current plan per physical seller offer, even across multiple stores and connections. */
    public function plan(string $key, string $scope, string $identity, string $digest): array
    {
        $db = $this->resource->getConnection();
        $now = time();
        $db->update($this->table(), ['status' => 'expired', 'active_key' => null], [
            'active_key = ?' => $key,
            'status = ?' => 'planned',
            'expires_at <= ?' => $now,
        ]);
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        $row = [
            'command_id' => $id,
            'active_key' => $key,
            'scope_hash' => $scope,
            'identity_hash' => $identity,
            'plan_hash' => $digest,
            'status' => 'planned',
            'expires_at' => $now + self::TTL,
        ];
        try {
            $db->insert($this->table(), $row);
            return $row;
        } catch (DuplicateException $error) {
            $existing = $db->fetchRow($db->select()->from($this->table())->where('active_key = ?', $key));
            if ($existing && $existing['scope_hash'] === $scope && $existing['plan_hash'] === $digest
                && $existing['status'] === 'planned' && (int)$existing['expires_at'] > $now
            ) {
                return $existing;
            }
            throw new LocalizedException(__('This seller offer has an open plan. Cancel or observe it first.'));
        }
    }

    public function find(string $id, string $scope): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->table())->where('command_id = ?', $id));
        if (!$row || $row['command_id'] !== $id || !hash_equals($row['scope_hash'], $scope)) {
            throw new LocalizedException(__('Plan ID, connection or approved mapping does not match.'));
        }
        return $row;
    }

    /** Reserve in one committed statement. No network operation runs in a database transaction. */
    public function transition(string $id, string $from, string $to): void
    {
        $db = $this->resource->getConnection();
        $where = ['command_id = ?' => $id, 'status = ?' => $from];
        if ($to === 'dispatching') {
            $where['expires_at > ?'] = time();
            if ($db->getTransactionLevel() !== 0) {
                throw new LocalizedException(__('Dispatch requires an independent committed reservation.'));
            }
        }
        $fields = ['status' => $to];
        if (!in_array($to, ['dispatching', 'submitted', 'uncertain'], true)) {
            $fields['active_key'] = null;
        }
        if ($db->update($this->table(), $fields, $where) !== 1) {
            throw new LocalizedException(__('The plan expired or another operator changed its state. Check its status.'));
        }
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_safety_dispatch');
    }
}
