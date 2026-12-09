<?php

namespace Bitrix\Sale\PaySystem\Polling;

use Bitrix\Main;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sale\Internals\PaySystemExternalPaymentTable;

/**
 * Storage of polled external payments.
 */
final class ExternalPaymentRepository
{
	private const POLLABLE_STATES = ExternalPayment::POLLABLE_STATES;

	public function findById(int $id): ?ExternalPayment
	{
		$row = PaySystemExternalPaymentTable::getById($id)->fetch();

		return $row ? $this->createItem($row) : null;
	}

	/**
	 * Returns the latest active record of the payment that has not expired.
	 */
	public function findActiveByPayment(int $paymentId): ?ExternalPayment
	{
		$row = PaySystemExternalPaymentTable::getList([
			'filter' => [
				'=PAYMENT_ID' => $paymentId,
				'=STATE' => ExternalPayment::STATE_ACTIVE,
				[
					'LOGIC' => 'OR',
					'=DATE_EXPIRE' => null,
					'>DATE_EXPIRE' => new DateTime(),
				],
			],
			'order' => [
				'ID' => 'DESC',
			],
			'limit' => 1,
		])->fetch();

		return $row ? $this->createItem($row) : null;
	}

	/**
	 * Returns the latest record of the payment that is still polled: active or already paid.
	 */
	public function findPollableByPayment(int $paymentId): ?ExternalPayment
	{
		$row = PaySystemExternalPaymentTable::getList([
			'filter' => [
				'=PAYMENT_ID' => $paymentId,
				'@STATE' => self::POLLABLE_STATES,
			],
			'order' => [
				'ID' => 'DESC',
			],
			'limit' => 1,
		])->fetch();

		return $row ? $this->createItem($row) : null;
	}

	/**
	 * Returns pollable records whose check time has come, the longest waiting first.
	 *
	 * @param int[] $exceptPaySystemIds Pay systems whose records are not returned.
	 * @return ExternalPayment[]
	 */
	public function findDue(DateTime $now, int $limit, array $exceptPaySystemIds = []): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$filter = [
			'@STATE' => self::POLLABLE_STATES,
			'<=NEXT_CHECK' => $now,
		];
		if (!empty($exceptPaySystemIds))
		{
			$filter['!@PAY_SYSTEM_ID'] = array_values(array_map('intval', $exceptPaySystemIds));
		}

		$rows = PaySystemExternalPaymentTable::getList([
			'filter' => $filter,
			'order' => [
				'NEXT_CHECK' => 'ASC',
				'ID' => 'ASC',
			],
			'limit' => $limit,
		]);

		$items = [];
		while ($row = $rows->fetch())
		{
			$items[] = $this->createItem($row);
		}

		return $items;
	}

	/**
	 * @param int|null $paySystemId Pay system to check, or null for any pay system.
	 */
	public function hasPollable(?int $paySystemId = null): bool
	{
		$filter = [
			'@STATE' => self::POLLABLE_STATES,
		];
		if ($paySystemId !== null)
		{
			$filter['=PAY_SYSTEM_ID'] = $paySystemId;
		}

		$row = PaySystemExternalPaymentTable::getList([
			'select' => ['ID'],
			'filter' => $filter,
			'limit' => 1,
		])->fetch();

		return (bool)$row;
	}

	public function save(ExternalPayment $item): Main\Result
	{
		$fields = [
			'PAY_SYSTEM_ID' => $item->paySystemId,
			'PAYMENT_ID' => $item->paymentId,
			'EXTERNAL_ID' => $item->externalId,
			'URL' => $item->url,
			'SUM' => $item->sum,
			'CURRENCY' => $item->currency,
			'DATE_CREATE' => $item->dateCreate,
			'DATE_EXPIRE' => $item->dateExpire,
			'STATE' => $item->state,
			'NEXT_CHECK' => $item->nextCheck,
			'FAIL_COUNT' => $item->failCount,
			'DATA' => $item->data !== [] ? $item->data : null,
		];

		if ($item->id === null)
		{
			return PaySystemExternalPaymentTable::add($fields);
		}

		return PaySystemExternalPaymentTable::update($item->id, $fields);
	}

	/**
	 * Closes the pollable records of the payment except the given one, so only one record of the payment is polled.
	 *
	 * @return int Number of closed records.
	 */
	public function closeOthersByPayment(int $paymentId, int $keepId): int
	{
		return $this->closeByFilter([
			'=PAYMENT_ID' => $paymentId,
			'!=ID' => $keepId,
		]);
	}

	/**
	 * Closes the pollable records of the given pay systems, so the agent stops checking them.
	 *
	 * @param int[] $paySystemIds
	 * @return int Number of closed records.
	 */
	public function closeByPaySystems(array $paySystemIds): int
	{
		$paySystemIds = array_values(array_unique(array_map('intval', $paySystemIds)));
		if (empty($paySystemIds))
		{
			return 0;
		}

		return $this->closeByFilter([
			'@PAY_SYSTEM_ID' => $paySystemIds,
		]);
	}

	private function closeByFilter(array $filter): int
	{
		$ids = array_column(
			PaySystemExternalPaymentTable::getList([
				'select' => ['ID'],
				'filter' => array_merge($filter, [
					'@STATE' => self::POLLABLE_STATES,
				]),
			])->fetchAll(),
			'ID',
		);

		if (empty($ids))
		{
			return 0;
		}

		$result = PaySystemExternalPaymentTable::updateMulti($ids, ['STATE' => ExternalPayment::STATE_CLOSED]);

		return $result->isSuccess() ? count($ids) : 0;
	}

	private function createItem(array $row): ExternalPayment
	{
		return new ExternalPayment(
			id: (int)$row['ID'],
			paymentId: (int)$row['PAYMENT_ID'],
			paySystemId: (int)$row['PAY_SYSTEM_ID'],
			externalId: (string)$row['EXTERNAL_ID'],
			url: (string)$row['URL'],
			sum: (float)$row['SUM'],
			currency: (string)$row['CURRENCY'],
			dateCreate: $row['DATE_CREATE'],
			dateExpire: $row['DATE_EXPIRE'] instanceof DateTime ? $row['DATE_EXPIRE'] : null,
			state: (string)$row['STATE'],
			nextCheck: $row['NEXT_CHECK'],
			failCount: (int)$row['FAIL_COUNT'],
			data: is_array($row['DATA']) ? $row['DATA'] : [],
		);
	}
}
