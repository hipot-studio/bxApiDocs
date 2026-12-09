<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\Activity\Entity\ToDo;
use Bitrix\Crm\Activity\Provider;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Provider\Activity\ActivityProvider;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListFilter;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListSort;
use Bitrix\Main\DB\Order;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Type\DateTime;

/**
 * The activity "Check the delivery, close the deal" a manager gets in a deal when its stop is issued (AC-051). The CRM
 * permissions are those of the current user, the issuer: an issuer who may not change the deal creates nothing.
 *
 * The activity keeps the mark of its stop in ORIGIN_ID, so the activity of a stop is found again when the issue broke
 * before the stop was marked ({@see self::findByStops()}): it is looked for by the mark among the activities of the
 * deal of the stop that the issuer may read, through the activity provider of CRM V2 Public. A deal the issuer may
 * not read or that is gone has no activities.
 */
class ActivityWriter
{
	private const MODULE_ID = 'stafftrack';
	private const STOP_ORIGIN_PREFIX = 'stafftrack.delivery.stop.';

	/**
	 * @param int $responsibleId the person responsible for the deal
	 * @param int $authorId the issuer
	 * @param DateTime $deadline in the time of the server
	 * @param int $stopId the stop the activity is created for: its mark goes into the activity
	 * @return int|null identifier of the activity; null when it is not created
	 */
	public function create(int $dealId, int $responsibleId, int $authorId, DateTime $deadline, int $stopId): ?int
	{
		if (!Loader::includeModule('crm'))
		{
			return null;
		}

		try
		{
			$todo = (new ToDo(new ItemIdentifier(EntityType::DEAL, $dealId), new Provider\ToDo\ToDo()))
				->setSubject((string)Loc::getMessage('STAFFTRACK_DELIVERY_ACTIVITY_SUBJECT'))
				->setDeadline($deadline)
				->setResponsibleId($responsibleId)
				->setAuthorId($authorId)
				->setCheckPermissions(true)
				->setAdditionalFields(['ORIGIN_ID' => $this->originOf($stopId)])
			;

			if (!$todo->save()->isSuccess())
			{
				return null;
			}
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'ActivityWriter: crm failed on deal ' . $dealId . ': ' . $exception->getMessage(),
				self::MODULE_ID,
			);

			return null;
		}

		$activityId = (int)$todo->getId();

		return $activityId > 0 ? $activityId : null;
	}

	/**
	 * The activities of this module created for the stops: each is looked for by the mark of its stop among the to-do
	 * activities of the deal of the stop that the user may read ({@see ActivityProvider::getListInContext()}). A deal
	 * the user may not read or that is gone has no activities. Each deal is asked once, page by page in the order of
	 * the identifiers, until a page is empty or the activities of all its stops are found.
	 *
	 * @param int $userId the issuer: the deals are read with the CRM permissions of this user
	 * @param array<int, int> $dealIdsByStop stop id => the deal of the stop
	 * @return array<int, int>|null stop id => identifier of its activity, the least one when the stop has several, by
	 *     stop id; null when CRM cannot be asked
	 */
	public function findByStops(int $userId, array $dealIdsByStop): ?array
	{
		$stopIdsByDeal = [];
		foreach ($dealIdsByStop as $stopId => $dealId)
		{
			$stopId = (int)$stopId;
			$dealId = (int)$dealId;
			if ($stopId > 0 && $dealId > 0)
			{
				$stopIdsByDeal[$dealId][$this->originOf($stopId)] = $stopId;
			}
		}

		if ($stopIdsByDeal === [])
		{
			return [];
		}

		if (!Loader::includeModule('crm'))
		{
			return null;
		}

		$activityIds = [];
		try
		{
			$provider = new ActivityProvider($userId);
			foreach ($stopIdsByDeal as $dealId => $stopIdsByOrigin)
			{
				$activityIds += $this->findInDeal($provider, $dealId, $stopIdsByOrigin);
			}
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'ActivityWriter: crm failed on looking up the activities of stops: ' . $exception->getMessage(),
				self::MODULE_ID,
			);

			return null;
		}

		ksort($activityIds);

		return $activityIds;
	}

	/**
	 * How many activities of a deal one page of {@see self::findByStops()} reads.
	 */
	protected function pageSize(): int
	{
		return ActivityProvider::MAX_LIMIT;
	}

	/**
	 * Only the identifier and the mark of an activity are taken from the read model of the provider: any other shape
	 * of its answer is thrown as a failure of CRM.
	 *
	 * @param array<string, int> $stopIdsByOrigin mark => stop id of the stops of the deal
	 * @return array<int, int> stop id => identifier of its activity
	 */
	private function findInDeal(ActivityProvider $provider, int $dealId, array $stopIdsByOrigin): array
	{
		$activityIds = [];
		$afterId = 0;
		do
		{
			$result = $provider->getListInContext(
				EntityType::DEAL,
				$dealId,
				new ActivityListFilter(
					conditions: (new ConditionTree())
						->where('providerId', Provider\ToDo\ToDo::PROVIDER_ID)
						->where('id', '>', $afterId),
				),
				new ActivityListSort(['id' => Order::Asc]),
				new Pager($this->pageSize()),
				['id', 'originId'],
			);
			if (!$result->isSuccess())
			{
				// The deal is gone or the user may not read it: the stops of the deal have no activities.
				return [];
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
				$stopId = $stopIdsByOrigin[(string)$activity->getOriginId()] ?? null;
				if ($stopId !== null && !isset($activityIds[$stopId]))
				{
					$activityIds[$stopId] = $activityId;
				}
			}
		}
		while ($items !== [] && count($activityIds) < count($stopIdsByOrigin));

		return $activityIds;
	}

	private function originOf(int $stopId): string
	{
		return self::STOP_ORIGIN_PREFIX . $stopId;
	}
}
