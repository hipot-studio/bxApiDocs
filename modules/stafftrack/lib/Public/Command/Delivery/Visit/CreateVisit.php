<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealProductReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitDraftRemoval;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitFieldsRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitSnapshot;
use Bitrix\StaffTrack\Public\Command\Delivery\SyncActivity;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitProvider;

/**
 * Creates a visit of a deal from its form: first the visit, then its activity in CRM (Р28, Р34). The draft of the
 * visit with its products is written, CRM creates the activity with the author as the responsible (Q6), the visit is
 * tied to it, becomes active and gets its stop on the date without a driver. CRM is called outside the lock of the
 * runs and outside a transaction; a draft whose activity CRM refused or that is not tied to its activity is deleted
 * after its activity by {@see VisitDraftRemoval} (ERR-012); one whose activity is not known to be gone, or left by a
 * broken request, is deleted with its activity by
 * {@see \Bitrix\StaffTrack\Infrastructure\Agent\Delivery\VisitDraftCleanupAgent}.
 *
 * The command checks no rights: the controller checks them.
 *
 * @phpstan-import-type VisitFields from VisitFieldsRule
 * @phpstan-import-type VisitProduct from VisitProductRepository
 * @phpstan-import-type DealProductRow from DealProductReader
 */
class CreateVisit
{
	private const MODULE_ID = 'stafftrack';
	/** Quantities of a row are compared up to this difference. */
	private const QUANTITY_EPSILON = 0.000001;

	private readonly VisitRepository $visits;
	private readonly VisitProductRepository $products;

	public function __construct(protected readonly int $userId)
	{
		$this->visits = new VisitRepository();
		$this->products = new VisitProductRepository();
	}

	/**
	 * @param array $fields `{date: 'Y-m-d', window: {from, to}, address: {text, latitude, longitude}, comment,
	 *     products: list<{productRowId, quantity}>}`
	 * @return Result data `visit` — the view of {@see VisitProvider::get()}; errors
	 *     {@see DeliveryErrorCode::FIELD_INVALID} with `customData.field`,
	 *     {@see DeliveryErrorCode::VISIT_ACTIVITY_NOT_CREATED}
	 */
	public function execute(int $dealId, array $fields): Result
	{
		$result = new Result();

		$read = (new VisitFieldsRule())->read($fields, $this->today());
		if (!$read->isSuccess())
		{
			return $result->addErrors($read->getErrors());
		}

		/** @var VisitFields $visitFields */
		$visitFields = $read->getData()['fields'];

		$dealRows = $visitFields['products'] === [] ? [] : $this->dealProductReader()->rows($this->userId, $dealId);
		$products = $this->chosenProducts($dealRows, $visitFields['products']);
		if ($products === null)
		{
			return $result->addError((new VisitFieldsRule())->invalid(VisitFieldsRule::FIELD_PRODUCTS));
		}

		$client = $this->dealReader()->clientOf($dealId);
		if ($client === null)
		{
			return $result->addError($this->notCreated());
		}

		$visitId = $this->addDraft($dealId, $visitFields, $client, $products);

		$gateway = $this->gateway();
		$activityId = $gateway->createActivity($this->snapshotOf($visitId, $products, $dealRows));
		if ($activityId === null || !$this->activate($visitId, $activityId, $visitFields))
		{
			// No visit is shown for the activity left behind: it goes first, the draft only after it (ERR-012).
			// A refusal may still have left an activity, so it is looked up; a draft whose activity is not known
			// to be gone stays for the cleanup agent.
			(new VisitDraftRemoval($gateway, $this->visits, $this->products))
				->remove($visitId, $this->userId, $dealId, $activityId)
			;

			return $result->addError($this->notCreated());
		}

		// The visit is active already: the sync of the runs of its date puts it there later when the runs are busy, and
		// until then it is a point without a driver of its date.
		RunChangeNotifier::getInstance()->addDates($visitFields['date']);
		$this->syncActivity()->execute($visitId);

		return $result->setData(['visit' => $this->readFromMaster($visitId)]);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function dealProductReader(): DealProductReader
	{
		return new DealProductReader();
	}

	protected function gateway(): VisitActivityGateway
	{
		return new VisitActivityGateway();
	}

	protected function syncActivity(): SyncActivity
	{
		return new SyncActivity($this->userId);
	}

	protected function visitProvider(): VisitProvider
	{
		return new VisitProvider($this->userId);
	}

	/**
	 * The chosen rows of the deal with the snapshot of their product and the chosen quantity.
	 *
	 * @param list<DealProductRow> $dealRows
	 * @param list<array{productRowId: int, quantity: float}> $chosen
	 * @return list<VisitProduct>|null null when a row is not in the deal or its quantity is above the one of the deal
	 */
	private function chosenProducts(array $dealRows, array $chosen): ?array
	{
		/** @var array<int, DealProductRow> $rows */
		$rows = array_column($dealRows, null, 'productRowId');

		$products = [];
		foreach ($chosen as $product)
		{
			$row = $rows[$product['productRowId']] ?? null;
			if ($row === null || $product['quantity'] > $row['quantity'] + self::QUANTITY_EPSILON)
			{
				return null;
			}

			$products[] = [
				'productRowId' => $row['productRowId'],
				'productId' => $row['productId'],
				'name' => $row['name'],
				'measure' => $row['measure'],
				'quantity' => $product['quantity'],
			];
		}

		return $products;
	}

	/**
	 * @param VisitFields $fields
	 * @param array{clientType: string, clientId: int} $client
	 * @param list<VisitProduct> $products
	 */
	private function addDraft(int $dealId, array $fields, array $client, array $products): int
	{
		return $this->inTransaction(function () use ($dealId, $fields, $client, $products): int {
			$visitId = $this->visits->addDraft([
				'dealId' => $dealId,
				'date' => $fields['date'],
				'windowFrom' => $fields['window']['from'],
				'windowTo' => $fields['window']['to'],
				'address' => $fields['address']['text'],
				'latitude' => $fields['address']['latitude'],
				'longitude' => $fields['address']['longitude'],
				'clientType' => $client['clientType'],
				'clientId' => $client['clientId'],
				'comment' => $fields['comment'],
				'createdBy' => $this->userId,
			]);
			$this->products->replace($visitId, $products);

			return $visitId;
		});
	}

	/**
	 * @param list<VisitProduct> $products
	 * @param list<DealProductRow> $dealRows
	 */
	private function snapshotOf(int $visitId, array $products, array $dealRows): array
	{
		$visit = $this->visits->get($visitId);
		if ($visit === null)
		{
			return [];
		}

		$dealRowIds = array_column($dealRows, 'productRowId');

		return (new VisitSnapshot())->of($visit, null, $products, $dealRowIds === [] ? null : $dealRowIds);
	}

	/**
	 * Ties the draft to its activity, makes it active and records its creation with the date and the window it was
	 * created on: the event may reach CRM after the visit is moved, with the snapshot of the moved visit.
	 *
	 * @param VisitFields $fields
	 * @return bool false when the draft is not tied or the transaction failed
	 */
	private function activate(int $visitId, int $activityId, array $fields): bool
	{
		try
		{
			return $this->inTransaction(function () use ($visitId, $activityId, $fields): bool {
				if (!$this->visits->linkActivity($visitId, $activityId))
				{
					$this->log('CreateVisit: activity ' . $activityId . ' is not tied to visit ' . $visitId);

					return false;
				}

				$this->visits->setState($visitId, VisitRepository::STATE_ACTIVE);
				(new VisitJournal(visits: $this->visits))->record(
					$visitId,
					VisitJournal::TYPE_CREATED,
					[
						'date' => $fields['date']->format('Y-m-d'),
						'windowFrom' => $fields['window']['from'],
						'windowTo' => $fields['window']['to'],
					],
					$this->userId,
				);

				return true;
			});
		}
		catch (\Throwable $exception)
		{
			$this->log(
				'CreateVisit: visit ' . $visitId . ' is not activated: ' . $exception::class
				. ' at ' . $exception->getFile() . ':' . $exception->getLine(),
			);

			return false;
		}
	}

	private function notCreated(): Error
	{
		return new Error(
			'The activity of the visit is not created in CRM',
			DeliveryErrorCode::VISIT_ACTIVITY_NOT_CREATED,
		);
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

	/**
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 */
	private function inTransaction(callable $write): mixed
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$value = $write();
			$connection->commitTransaction();

			return $value;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function log(string $message): void
	{
		AddMessage2Log($message, self::MODULE_ID);
	}
}
