<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Internal\Integration\Im\ExecutorChatSendOutcome;
use Bitrix\StaffTrack\Internal\Integration\Im\MessageService;
use Bitrix\StaffTrack\Internal\Service\CheckIn\DialogSelectionWriter;
use Bitrix\StaffTrack\Internal\Integration\Pull\PushCommand;
use Bitrix\StaffTrack\Internal\Integration\Pull\PushSender;
use Bitrix\StaffTrack\Internal\Integration\Pull\Tag;
use Bitrix\StaffTrack\Internal\Model\CheckInTable;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorEffectRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Repository\Mapper\CheckInMapper;
use Bitrix\StaffTrack\Internal\Service\CheckIn\LinkedCheckInReader;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\StaffTrack\Public\Provider\DepartmentProvider;
use Bitrix\StaffTrack\Public\Services\DailyStatsUpdater;
use Bitrix\StaffTrack\Public\Services\FirstManualCheckInCache;
use Bitrix\StaffTrack\Public\Services\MapDataCache;
use Bitrix\StaffTrack\Public\Services\PointSnapshot;

/**
 * @phpstan-import-type Claim from ExecutorEffectRepository
 * @phpstan-import-type StoredSubmission from ExecutorSubmissionRepository
 * @phpstan-type PreparedEffect array{claim: Claim, submission: StoredSubmission, dates: array<string, Date>}
 */
final class ExecutorEffectWorker
{
	private const TYPES = [
		ExecutorMarkWriter::EFFECT_CHECK_IN_PUBLISH,
		ExecutorMarkWriter::EFFECT_CHECK_IN_CHAT,
		ExecutorMarkWriter::EFFECT_CHECK_IN_DELIVERY_CHANGED,
		ExecutorMarkWriter::EFFECT_DELIVERY_CHANGED,
	];
	private const LEASE_SECONDS = 120;
	private const BATCH_SIZE = 25;
	private const MAX_ATTEMPTS = 10;

	/**
	 * @param (\Closure(int, int): void)|null $invalidateCheckIn
	 * @param (\Closure(int, int): void)|null $publishCheckIn
	 * @param (\Closure(string): void)|null $invalidateDay
	 * @param (\Closure(CheckInDto): void)|null $applyPresence
	 * @param (\Closure(CheckInDto, string, \Closure(): bool): (ExecutorChatSendOutcome|null))|null $sendToChats
	 * @param (\Closure(int, list<string>, int): void)|null $saveChatSelection
	 */
	public function __construct(
		private readonly ?\Closure $invalidateCheckIn = null,
		private readonly ?\Closure $publishCheckIn = null,
		private readonly ?\Closure $invalidateDay = null,
		private readonly ?\Closure $applyPresence = null,
		private readonly ?\Closure $sendToChats = null,
		private readonly ExecutorEffectRepository $effects = new ExecutorEffectRepository(),
		private readonly ?\Closure $saveChatSelection = null,
	)
	{
	}

	public function run(): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$this->processBatch($this->effects->findDueIds(new DateTime(), self::BATCH_SIZE, self::TYPES));
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function runOne(int $id, DateTime $now): void
	{
		$this->runBatch([$id], $now);
	}

	/** @param list<int> $ids */
	public function runBatch(array $ids, DateTime $now): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$this->processBatch(array_slice($ids, 0, self::BATCH_SIZE), $now);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** @param list<int> $ids */
	private function processBatch(array $ids, ?DateTime $now = null): void
	{
		$prepared = [];
		$dates = [];
		foreach ($ids as $id)
		{
			$effect = $this->prepare($id, $now ?? new DateTime());
			if ($effect !== null)
			{
				$prepared[$id] = $effect;
				$dates += $effect['dates'];
			}
		}
		if ($prepared === [])
		{
			return;
		}

		$datesError = null;
		try
		{
			$this->publishDates($dates);
		}
		catch (\Throwable $exception)
		{
			$datesError = $exception;
		}

		foreach ($prepared as $id => $effect)
		{
			$claim = $effect['claim'];
			$now ??= new DateTime();
			if ($claim['type'] === ExecutorMarkWriter::EFFECT_CHECK_IN_CHAT)
			{
				$this->processChat($effect, $now);

				continue;
			}

			try
			{
				if ($claim['type'] === ExecutorMarkWriter::EFFECT_CHECK_IN_PUBLISH)
				{
					$this->publishPoint($effect['submission']);
					if ($claim['chatSelection'] !== null)
					{
						$this->effects->completeCheckInPublishWithChats(
							$id,
							$claim['leaseToken'],
							ExecutorMarkWriter::EFFECT_CHECK_IN_CHAT,
							$effect['submission']['checkInId'],
							$now,
							$claim['chatSelection'],
						);

						continue;
					}
				}
				elseif ($datesError !== null)
				{
					throw $datesError;
				}
			}
			catch (\Throwable $exception)
			{
				$this->fail($id, $claim, $now, $exception);

				continue;
			}

			$this->effects->complete($id, $claim['leaseToken'], 'done');
		}
	}

	/** @return PreparedEffect|null */
	private function prepare(int $id, DateTime $now): ?array
	{
		$lease = DateTime::createFromTimestamp($now->getTimestamp() + self::LEASE_SECONDS);
		$claim = $this->effects->claim($id, $now, $lease, self::TYPES);
		if ($claim === null)
		{
			return null;
		}

		try
		{
			$operationId = (int)$claim['operationId'];
			$submissions = new ExecutorSubmissionRepository();
			if ($claim['type'] === ExecutorMarkWriter::EFFECT_DELIVERY_CHANGED)
			{
				$visitId = $submissions->findCorrectedVisitId($operationId);
				$submission = $visitId === null ? null : $submissions->findByVisit($visitId);
			}
			else
			{
				$submission = $submissions->findByCheckIn($operationId);
			}

			if ($submission === null)
			{
				$this->effects->complete($id, $claim['leaseToken'], 'missing');
				$this->log($claim, 'missing operation');

				return null;
			}

			$dates = match ($claim['type'])
			{
				ExecutorMarkWriter::EFFECT_CHECK_IN_DELIVERY_CHANGED,
				ExecutorMarkWriter::EFFECT_DELIVERY_CHANGED => $this->datesOf($submission),
				default => [],
			};

			return ['claim' => $claim, 'submission' => $submission, 'dates' => $dates];
		}
		catch (\Throwable $exception)
		{
			$this->fail($id, $claim, $now, $exception);

			return null;
		}
	}

	/** @param Claim $claim */
	private function fail(int $id, array $claim, DateTime $now, \Throwable $exception): void
	{
		$this->log($claim, $exception::class);
		if ($claim['attempts'] >= self::MAX_ATTEMPTS)
		{
			$this->effects->complete($id, $claim['leaseToken'], 'failed');

			return;
		}

		$backoff = min(3600, 15 * (2 ** $claim['attempts']));
		$this->effects->retry($id, $claim['leaseToken'], DateTime::createFromTimestamp($now->getTimestamp() + $backoff));
	}

	/** @param StoredSubmission $submission */
	private function publishPoint(array $submission): void
	{
		$actor = $submission['actorId'];
		$id = $submission['checkInId'];
		$dto = $this->point($submission);
		if ($this->invalidateCheckIn !== null)
		{
			($this->invalidateCheckIn)($actor, $id);
		}
		else
		{
			FirstManualCheckInCache::invalidate($actor);
			$offset = (int)($dto->userTimezone ?? 0);
			$date = DailyStatsUpdater::localDateOf($submission['submittedAt']->getTimestamp(), $offset)->format('Y-m-d');
			MapDataCache::invalidateForEmployeeDates([$actor => [$date]]);
		}

		if ($dto !== null)
		{
			if ($this->applyPresence !== null)
			{
				($this->applyPresence)($dto);
			}
			elseif (!(new PresenceService())->applyPoints($actor, [$dto]))
			{
				throw new \RuntimeException('Cannot apply executor check-in presence');
			}
		}

		if ($this->publishCheckIn !== null)
		{
			($this->publishCheckIn)($actor, $id);
		}
		else
		{
			$this->publishCheckInPull($actor, $id);
		}
	}

	private function publishCheckInPull(int $actor, int $id): void
	{
		$heads = Feature::isCheckInDeputyAccessEnabled()
			? DepartmentProvider::getManagerIdsForEmployees([$actor])
			: DepartmentProvider::getDepartmentHeadsIdsByUserId($actor)
		;
		$heads = array_unique([...$heads, ...DepartmentProvider::getPeerHeadIds($actor)]);
		$payload = ['checkIn' => ['id' => $id, 'userId' => $actor]];
		PushSender::sendByTag(Tag::getUserTag($actor), PushCommand::CHECK_IN_ADD, $payload);
		foreach ($heads as $head)
		{
			if ($head !== $actor && DepartmentProvider::canReadCheckInsOf($head, $actor))
			{
				PushSender::sendByTag(Tag::getUserTag($head), PushCommand::CHECK_IN_ADD, $payload);
			}
		}
	}

	/**
	 * @param StoredSubmission $submission
	 * @return array<string, Date>
	 */
	private function datesOf(array $submission): array
	{
		$visit = (new VisitRepository())->get($submission['visitId']);
		$planDay = $submission['planDate'];
		$dates = [$planDay->format('Y-m-d') => $planDay];
		if ($visit !== null)
		{
			$dates[$visit['date']->format('Y-m-d')] = $visit['date'];
		}

		return $dates;
	}

	/** @param array<string, Date> $dates */
	private function publishDates(array $dates): void
	{
		if ($dates === [])
		{
			return;
		}
		if ($this->invalidateDay !== null)
		{
			foreach (array_keys($dates) as $date)
			{
				($this->invalidateDay)($date);
			}

			return;
		}

		// With deliveries enabled the notifier invalidates the cache as part of refreshing the menu.
		if (!Feature::isDeliveriesFlagEnabled())
		{
			(new DeliveryCountsCache())->clean();
		}
		$notifier = RunChangeNotifier::getInstance();
		$notifier->addDates(...array_values($dates));
		$notifier->flush();
	}

	/** @param StoredSubmission $submission */
	private function point(array $submission): ?CheckInDto
	{
		$id = $submission['checkInId'];
		$actorId = $submission['actorId'];
		$time = $submission['submittedAt'];
		$checkIn = CheckInTable::getByPrimary($id)->fetchObject();
		if ($checkIn !== null)
		{
			if (
				$checkIn->getUserId() !== $actorId
				|| $checkIn->getEntityType() !== CheckInType::MANUAL->value
				|| $checkIn->getDateCreate()->getTimestamp() !== $time->getTimestamp()
			)
			{
				return null;
			}

			$dto = CheckInMapper::createDtoFromEntity($checkIn);
			$dto->setDescription(Emoji::decode($dto->description ?? ''));

			return $dto;
		}

		$archived = (new LinkedCheckInReader())->read($id, $actorId, $time->getTimestamp());
		if ($archived === null)
		{
			return null;
		}

		return (new CheckInDto())
			->setId($id)
			->setUserId($actorId)
			->setDateCreate($time)
			->setEntityType(CheckInType::MANUAL->value)
			->setDescription(Emoji::decode($archived['DESCRIPTION'] ?? ''))
			->setFileIds($archived['FILE_IDS']);
	}

	/** @param PreparedEffect $effect */
	private function processChat(array $effect, DateTime $now): void
	{
		$claim = $effect['claim'];
		$id = $claim['id'];
		$token = $claim['leaseToken'];
		$selection = $claim['chatSelection'];
		$started = false;
		try
		{
			$dto = $selection === null ? null : $this->point($effect['submission']);
			if ($dto !== null && $selection !== null)
			{
				if ($selection['save'])
				{
					$saveChatSelection = $this->saveChatSelection ?? (new DialogSelectionWriter())->save(...);
					$saveChatSelection($dto->userId, $selection['dialogIds'], $dto->id);
				}
				if ($selection['send'] && isset($selection['dialogIds'][0]))
				{
					$dto->snapshotUrl = (new PointSnapshot())->getStoredUrl($dto->latitude, $dto->longitude);
					$sendToChat = $this->sendToChats ?? MessageService::sendExecutorCheckInToDialog(...);
					$outcome = $sendToChat($dto, $selection['dialogIds'][0], function () use ($id, $token, &$started): bool {
						// An IM attempt with an unknown outcome must never be repeated.
						return $started = $this->effects->complete($id, $token, 'done');
					});
					if ($outcome === ExecutorChatSendOutcome::Skipped)
					{
						$this->effects->complete($id, $token, 'skipped');

						return;
					}
					if ($outcome === ExecutorChatSendOutcome::LeaseLost)
					{
						return;
					}
				}
			}
			if (!$started)
			{
				$this->effects->complete($id, $token, 'done');
			}
		}
		catch (\Throwable $exception)
		{
			if ($started)
			{
				$this->log($claim, $exception::class);

				return;
			}

			$this->fail($id, $claim, $now, $exception);
		}
	}

	/** @param Claim $claim */
	private function log(array $claim, string $reason): void
	{
		ExecutorEffectLog::failure($claim['type'] . '/' . $claim['operationId'], $reason);
	}
}
