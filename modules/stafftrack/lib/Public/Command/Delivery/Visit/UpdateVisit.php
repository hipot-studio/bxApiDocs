<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitEditor;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitProvider;

/**
 * The manager edits the visit from its activity in the deal until it is issued (AC-017, Р19): the date, the window,
 * the address, the comment and the products, each changed group with the value he saw (Р62). A visit on no date —
 * restored with a past date — goes back to the runs once its date is today or later.
 *
 * The command checks no rights: the controller checks them.
 */
class UpdateVisit
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param array $changes groups `date: 'Y-m-d'`, `window: {from, to}`, `address: {text, latitude, longitude}`,
	 *     `comment`, `products: list<{productRowId, quantity}>`
	 * @param array $expected the values the manager saw: `date`, `window`, `address: {text, latitude, longitude}`
	 *     (or an address string from an older client), `comment`, `products`
	 * @return Result data `visit` — the view of {@see VisitProvider::get()}; errors
	 *     {@see DeliveryErrorCode::FIELD_INVALID} with `customData.field`, {@see DeliveryErrorCode::VISIT_NOT_FOUND},
	 *     {@see DeliveryErrorCode::VISIT_ISSUED}, {@see DeliveryErrorCode::BUSY},
	 *     {@see DeliveryErrorCode::STOP_CHANGED} with the current visit in `customData.visit`,
	 *     {@see DeliveryErrorCode::VISIT_CANCELLED} when the changes have a date and the visit is cancelled
	 */
	public function execute(int $visitId, array $changes, array $expected): Result
	{
		$result = new Result();

		$edited = $this->editor()->editVisit($visitId, $changes, $expected);
		if (!$edited->isSuccess())
		{
			foreach ($edited->getErrors() as $error)
			{
				$result->addError($this->answerOf($error, $visitId));
			}

			return $result;
		}

		return $result->setData(['visit' => $this->readFromMaster($visitId)]);
	}

	protected function editor(): VisitEditor
	{
		return new VisitEditor($this->userId);
	}

	protected function visitProvider(): VisitProvider
	{
		return new VisitProvider($this->userId);
	}

	private function answerOf(Error $error, int $visitId): Error
	{
		return match ($error->getCode())
		{
			DeliveryErrorCode::STOP_ISSUED => new Error('The visit is issued', DeliveryErrorCode::VISIT_ISSUED),
			DeliveryErrorCode::STOP_CHANGED => new Error(
				$error->getMessage(),
				DeliveryErrorCode::STOP_CHANGED,
				['visit' => $this->readFromMaster($visitId)],
			),
			default => $error,
		};
	}

	private function readFromMaster(int $visitId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->visitProvider()->get($visitId);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
