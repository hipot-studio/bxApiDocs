<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\V2\Public\Command\Activity\DeleteActivityCommand;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Provider\Activity\ActivityProvider;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListFilter;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListSort;
use Bitrix\Main\DB\Order;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Result;

/**
 * The entry point of CRM for the activity «Visit» of a deal (CRM-VISIT-ENTRY): it creates the activity of a visit
 * and applies an event of the journal of a visit to its copy, the history and the badge of the deal.
 *
 * The entry point is a class of crm next to the provider of the activity, a newer crm than the one stafftrack may meet:
 * it is named by a string and asked for by `class_exists`, so a portal without it simply has no activity. Its methods
 * are called statically, so a method that is not static is no entry point. A failure of CRM never
 * reaches the caller: an exception or a refusal gives `null` or `false`, and an exception goes into the log of the
 * module with no data of the visit or of the client.
 *
 * An activity created for a visit that was never tied to it (the creation broke in between) is found and deleted
 * through the activity provider and the commands of CRM V2 Public with the CRM permissions of the author of the
 * visit, the responsible of the activity. The lookup tells the absence of the activity from a failure of CRM, so the
 * draft of the visit is kept until its activity is known to be gone.
 */
class VisitActivityGateway
{
	private const MODULE_ID = 'stafftrack';

	/** The entry point of crm, {@see \Bitrix\Crm\Activity\Provider\StaffTrack\VisitEntry}. */
	private const ENTRY_CLASS = 'Bitrix\\Crm\\Activity\\Provider\\StaffTrack\\VisitEntry';

	private const ENTRY_METHODS = ['createActivity', 'applyEvent'];

	public const DATA_ACTIVITY_ID = 'activityId';

	/** {@see \Bitrix\Crm\Activity\Provider\StaffTrack\Visit::PROVIDER_ID} */
	public const PROVIDER_ID = 'STAFFTRACK_VISIT';

	public function isAvailable(): bool
	{
		if (!Loader::includeModule('crm'))
		{
			return false;
		}

		$entryClass = $this->entryClass();
		if (!class_exists($entryClass))
		{
			return false;
		}

		foreach (self::ENTRY_METHODS as $method)
		{
			if (!is_callable([$entryClass, $method]))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Creates the activity of a visit in its deal.
	 *
	 * @param array<string, mixed> $snapshot the visit, contract VISIT-SNAPSHOT
	 * @return int|null identifier of the activity; null when CRM has no entry point, refused or failed
	 */
	public function createActivity(array $snapshot): ?int
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		$result = $this->call('createActivity', [$snapshot], $this->visitIdOf($snapshot));
		if ($result === null)
		{
			return null;
		}

		$activityId = (int)($result->getData()[self::DATA_ACTIVITY_ID] ?? 0);

		return $activityId > 0 ? $activityId : null;
	}

	/**
	 * Applies an event of the journal of a visit to its activity.
	 *
	 * @param array<string, mixed> $event `{id, type, authorId, data, snapshot}`, contract VISIT-EVENTS
	 * @return bool whether CRM applied the event; false when it has no entry point, refused or failed
	 */
	public function applyEvent(int $activityId, array $event): bool
	{
		if ($activityId <= 0 || !$this->isAvailable())
		{
			return false;
		}

		$snapshot = is_array($event['snapshot'] ?? null) ? $event['snapshot'] : [];

		return $this->call('applyEvent', [$activityId, $event], $this->visitIdOf($snapshot)) !== null;
	}

	/**
	 * The activity CRM created for a visit: it is looked for among the activities «Visit» of the deal of the visit
	 * that the user may read, by the visit the activity points at. A deal that is gone has no activities (CRM deletes
	 * them with it); a deal the user may not read or CRM without the entry point of visits is a failure, since its
	 * activities are not known.
	 *
	 * @return Result success with the identifier of the activity under {@see self::DATA_ACTIVITY_ID} — the least one
	 *     when there are several, null when there is none; an error when CRM cannot answer
	 */
	public function findActivityOfVisit(int $userId, int $dealId, int $visitId): Result
	{
		$result = new Result();
		if ($userId <= 0 || $dealId <= 0 || $visitId <= 0)
		{
			return $result->addError(new Error('The activity of the visit cannot be looked up'));
		}

		// CRM that is not there now may have created the activity before: its absence is not known.
		if (!$this->isAvailable())
		{
			return $result->addError(new Error('CRM is not available to look up the activity of the visit'));
		}

		try
		{
			return $this->findInDeal(new ActivityProvider($userId), $dealId, $visitId);
		}
		catch (\Throwable $exception)
		{
			$this->log(sprintf(
				'VisitActivityGateway: crm failed on looking up the activity of visit %d: %s at %s:%d',
				$visitId,
				$exception::class,
				$exception->getFile(),
				$exception->getLine(),
			));

			return $result->addError(new Error('CRM failed on looking up the activity of the visit'));
		}
	}

	/**
	 * Deletes the activity of a visit that is not created (ERR-012) with the CRM permissions of the user; CRM moves
	 * it to its recycle bin where its settings say so.
	 *
	 * @return bool whether CRM deleted the activity
	 */
	public function deleteActivity(int $userId, int $activityId): bool
	{
		if ($userId <= 0 || $activityId <= 0 || !$this->isAvailable() || !class_exists(DeleteActivityCommand::class))
		{
			return false;
		}

		try
		{
			$result = (new DeleteActivityCommand($activityId, $userId, EntityType::DEAL))->run();
		}
		catch (\Throwable $exception)
		{
			$this->log(sprintf(
				'VisitActivityGateway: crm failed on deleting activity %d: %s at %s:%d',
				$activityId,
				$exception::class,
				$exception->getFile(),
				$exception->getLine(),
			));

			return false;
		}

		return $result->isSuccess();
	}

	/**
	 * The class of the entry point; a test puts a double of CRM in its place.
	 */
	protected function entryClass(): string
	{
		return self::ENTRY_CLASS;
	}

	protected function log(string $message): void
	{
		AddMessage2Log($message, self::MODULE_ID);
	}

	/**
	 * How many activities of a deal one page of {@see self::findActivityOfVisit()} reads.
	 */
	protected function pageSize(): int
	{
		return ActivityProvider::MAX_LIMIT;
	}

	/**
	 * Whether the deal is there, whatever the permissions.
	 */
	protected function dealExists(int $dealId): bool
	{
		return (new DealReader())->clientOf($dealId) !== null;
	}

	/**
	 * The activities «Visit» of the deal page by page in the order of the identifiers, until a page is empty or the
	 * activity of the visit is found. Only the identifier and the visit of an activity are taken from the read model
	 * of the provider: any other shape of its answer is thrown as a failure of CRM.
	 *
	 * @return Result success with the activity or null under {@see self::DATA_ACTIVITY_ID}; the error of CRM when the
	 *     deal is there but not read
	 */
	private function findInDeal(ActivityProvider $provider, int $dealId, int $visitId): Result
	{
		$afterId = 0;
		do
		{
			$result = $provider->getListInContext(
				EntityType::DEAL,
				$dealId,
				new ActivityListFilter(
					conditions: (new ConditionTree())
						->where('providerId', self::PROVIDER_ID)
						->where('id', '>', $afterId),
				),
				new ActivityListSort(['id' => Order::Asc]),
				new Pager($this->pageSize()),
				['id'],
			);
			if (!$result->isSuccess())
			{
				// CRM answers the same for a deal that is gone and for one the user may not read.
				return $this->dealExists($dealId)
					? (new Result())->addErrors($result->getErrors())
					: (new Result())->setData([self::DATA_ACTIVITY_ID => null]);
			}

			$items = $result->getData()[ActivityProvider::DATA_ITEMS] ?? null;
			if (!is_array($items))
			{
				throw new \UnexpectedValueException('The activity provider of CRM answered without a list');
			}

			foreach ($items as $item)
			{
				$activity = $item[ActivityProvider::DATA_ACTIVITY];
				$activityId = $activity->getId();
				if (!is_int($activityId) || $activityId <= $afterId)
				{
					throw new \UnexpectedValueException('The activity provider of CRM broke the order of identifiers');
				}

				$afterId = $activityId;
				if ($activity->getAssociatedEntityId() === $visitId)
				{
					return (new Result())->setData([self::DATA_ACTIVITY_ID => $activityId]);
				}
			}
		}
		while ($items !== []);

		return (new Result())->setData([self::DATA_ACTIVITY_ID => null]);
	}

	/**
	 * @param list<mixed> $arguments
	 * @return Result|null the successful answer of CRM; null when CRM refused or failed
	 */
	private function call(string $method, array $arguments, int $visitId): ?Result
	{
		$entry = [$this->entryClass(), $method];
		if (!is_callable($entry))
		{
			return null;
		}

		try
		{
			$result = $entry(...$arguments);
		}
		catch (\Throwable $exception)
		{
			// The message of the exception may carry the data of the visit, so only where it was thrown is logged.
			$this->log(sprintf(
				'VisitActivityGateway: crm failed on %s of visit %d: %s at %s:%d',
				$method,
				$visitId,
				$exception::class,
				$exception->getFile(),
				$exception->getLine(),
			));

			return null;
		}

		return $result instanceof Result && $result->isSuccess() ? $result : null;
	}

	/**
	 * @param array<mixed> $snapshot
	 */
	private function visitIdOf(array $snapshot): int
	{
		return (int)($snapshot['visitId'] ?? 0);
	}
}
