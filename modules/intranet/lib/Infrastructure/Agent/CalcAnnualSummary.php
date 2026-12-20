<?php

namespace Bitrix\Intranet\Infrastructure\Agent;

use Bitrix\HumanResources\Model\NodeMemberTable;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Util\StructureHelper;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\SummaryProgressStorage;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\Summary;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryRepository;
use Bitrix\Intranet\Public\Event\OnInitSummaryProvidersEvent;
use Bitrix\Intranet\Public\Provider\AnnualSummary\SummaryProviderInterface;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;
use Bitrix\Main\UserTable;

class CalcAnnualSummary extends Stepper
{
	private const USER_PROCESSING_ATTEMPT_LIMIT = 100;

	protected static $moduleId = "intranet";
	private Date $from;
	private Date $to;
	private Date $closeDate;
	private array $providers;
	private AnnualSummaryRepository $annualSummaryRepository;

	public function __construct()
	{
		$this->closeDate = new Date('31.12.2026', 'd.m.Y');
		$this->from = new Date('01.01.2026', 'd.m.Y');
		$this->to = new Date('01.12.2026', 'd.m.Y');
		$this->providers = $this->getProviders();
		$this->annualSummaryRepository = new AnnualSummaryRepository();
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function execute(array &$option): bool
	{
		if ((new Date()) >= $this->closeDate)
		{
			return self::FINISH_EXECUTION;
		}
		if (empty($option))
		{
			$option["steps"] = 0;
			$option["count"] = 1;
			$option['lastId'] = 0;
		}
		$option['providerIndex'] ??= 0;

		if (empty($option['providerIdList']))
		{
			$option['providerIdList'] = array_keys($this->providers);
		}
		$provider = $this->findProviderToOption($option);
		if (!$provider)
		{
			unset($option['watchdog']);
			PrepareAnnualSummaryTexts::bind(1);

			return self::FINISH_EXECUTION;
		}
		$userIds = $this->getUserIds((int)$option['lastId'], $provider->getUserIdLimit());
		$trackedUserId = null;
		if ($userIds !== [])
		{
			$trackedUserId = (int)reset($userIds);
			$this->updateWatchdog($option, $provider->getId(), $trackedUserId);
		}
		else
		{
			unset($option['watchdog']);
		}

		$collection = $provider->provide($userIds);
		$lastId = $provider->getLastUserId();
		$progressStorage = $this->handleUserProcessingAttempt($option, $provider, $collection, $trackedUserId, $lastId);
		$this->annualSummaryRepository->saveCollection($collection);

		$option['lastId'] = $lastId;
		if ($progressStorage !== null)
		{
			try
			{
				$progressStorage->delete();
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			}
		}

		$nextUserId = null;
		foreach ($userIds as $userId)
		{
			if ($userId > $option['lastId'])
			{
				$nextUserId = (int)$userId;

				break;
			}
		}

		if (count($userIds) < $provider->getUserIdLimit())
		{
			$option['providerIndex']++;
			$option['lastId'] = 0;
			unset($option['watchdog']);
		}
		elseif ($nextUserId !== null)
		{
			$this->updateWatchdog($option, $provider->getId(), $nextUserId);
		}
		else
		{
			unset($option['watchdog']);
		}

		return self::CONTINUE_EXECUTION;
	}

	private function handleUserProcessingAttempt(
		array &$option,
		SummaryProviderInterface $provider,
		EntityCollection $collection,
		?int $trackedUserId,
		int &$lastId
	): ?SummaryProgressStorage
	{
		$progressStorage = null;
		if ($trackedUserId !== null && $trackedUserId > $lastId)
		{
			$option['watchdog']['attempts']++;
			if ($option['watchdog']['attempts'] >= self::USER_PROCESSING_ATTEMPT_LIMIT)
			{
				if ($provider->getId() === 'im.received_reactions' && class_exists(SummaryProgressStorage::class))
				{
					$storage = new SummaryProgressStorage($provider->getId(), $this->from, $this->to);
					$progress = $storage->read($trackedUserId);
					if ($progress !== null)
					{
						$summary = $collection->find(
							static fn ($item) => $item->getUserId() === $trackedUserId
								&& $item->getId() === $provider->getId(),
						);
						if ($summary === null)
						{
							$collection->add(new Summary($trackedUserId, $provider->getId(), $progress->total));
						}
						$progressStorage = $storage;
					}
				}
				$lastId = $trackedUserId;
			}
		}

		return $progressStorage;
	}

	private function updateWatchdog(array &$option, string $providerId, int $userId): void
	{
		if (
			($option['watchdog']['providerId'] ?? null) !== $providerId
			|| ($option['watchdog']['userId'] ?? null) !== $userId
			|| !isset($option['watchdog']['attempts'])
		)
		{
			$option['watchdog'] = [
				'providerId' => $providerId,
				'userId' => $userId,
				'attempts' => 0,
			];
		}
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	private function getUserIds($lastId = 0, int $step = 5): array
	{
		if (!Loader::includeModule('humanresources'))
		{
			return [];
		}

		$structureId = StructureHelper::getDefaultStructure()?->id;
		if ($structureId === null)
		{
			return [];
		}

		$result = NodeMemberTable::query()
			->setSelect(['ENTITY_ID'])
			->registerRuntimeField(
				(new Reference('USER', UserTable::class, Join::on('this.ENTITY_ID', 'ref.ID')))
					->configureJoinType(Join::TYPE_INNER),
			)
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
			->where('ACTIVE', true)
			->where('NODE.TYPE', NodeEntityType::DEPARTMENT->value)
			->where('NODE.STRUCTURE_ID', $structureId)
			->where('USER.REAL_USER', 'expr', true)
			->where('USER.ACTIVE', true)
			->where('USER.DATE_REGISTER', '<', new DateTime('2026-10-01', 'Y-m-d'))
			->where('ENTITY_ID', '>', $lastId)
			->setGroup(['ENTITY_ID'])
			->addOrder('ENTITY_ID', 'ASC')
			->setLimit($step)
			->exec()
		;

		$userIds = [];
		while ($row = $result->fetch())
		{
			$userIds[] = (int)$row['ENTITY_ID'];
		}

		return $userIds;
	}

	/**
	 * @return SummaryProviderInterface[]
	 */
	private function getProviders(): array
	{
		$disabledProviderIds = json_decode(Option::get('intranet', 'annual_summary_disabled_provider_ids', '[]'));
		if (!is_array($disabledProviderIds) || !array_is_list($disabledProviderIds))
		{
			$disabledProviderIds = [];
		}
		foreach ($disabledProviderIds as $id)
		{
			if (!is_string($id))
			{
				$disabledProviderIds = [];

				break;
			}
		}

		/** @var SummaryProviderInterface[] $providers */
		$providers = [];
		$event = new OnInitSummaryProvidersEvent($this->from, $this->to);
		$event->send();

		foreach ($event->getResults() as $result)
		{
			if ($result->getType() === EventResult::SUCCESS)
			{
				$provider = $result->getParameters()['provider'] ?? [];
				if (
					$provider instanceof SummaryProviderInterface
					&& !in_array($provider->getId(), $disabledProviderIds, true)
				)
				{
					$providers[$provider->getId()] = $provider;
				}
			}
		}

		return $providers;
	}

	private function getProviderById(string $id): ?SummaryProviderInterface
	{
		return $this->providers[$id] ?? null;
	}

	private function findProviderToOption(array &$option): ?SummaryProviderInterface
	{
		while (!empty($option['providerIdList'][$option['providerIndex']]))
		{
			$provider = $this->getProviderById($option['providerIdList'][$option['providerIndex']]);
			if ($provider)
			{
				return $provider;
			}

			$option['providerIndex']++;
			$option['lastId'] = 0;
			unset($option['watchdog']);
		}

		return null;
	}
}
