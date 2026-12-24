<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Disk\FileSaver;
use Bitrix\StaffTrack\Internal\Integration\Disk\UploadedFileSet;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorEffectRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Service\CheckIn\DialogSelectionCodec;
use Bitrix\StaffTrack\Internal\Service\CheckIn\ManualCheckInPersistence;
use Bitrix\StaffTrack\Internal\Service\CheckIn\PreparedCheckInFiles;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorEligibility;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorMarkWriter;
use Bitrix\StaffTrack\Internal\Service\Delivery\PortalDeliveryCalendar;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorMobileAvailabilityProvider;

/**
 * @phpstan-import-type PreparedPoster from FileSaver
 * @phpstan-import-type ChatSelection from ExecutorEffectRepository
 */
final class SubmitExecutorCheckIn
{
	private const MAX_CHATS = 25;
	private const CHAT_LIMIT_EXCEEDED = 'STAFFTRACK_CHECK_IN_CHAT_LIMIT_EXCEEDED';

	public function __construct(
		private readonly ExecutorMobileAvailabilityProvider $availability = new ExecutorMobileAvailabilityProvider(),
		private readonly ?PortalDeliveryCalendar $calendar = null,
		private readonly ExecutorMarkWriter $writer = new ExecutorMarkWriter(),
		private readonly ExecutorSubmissionRepository $submissions = new ExecutorSubmissionRepository(),
		private readonly ManualCheckInPersistence $checkIns = new ManualCheckInPersistence(),
		private readonly PreparedCheckInFiles $attachments = new PreparedCheckInFiles(),
	)
	{
	}

	public function execute(
		int $actorId,
		string $requestId,
		CheckInDto $dto,
		array $uploadedFiles,
		ExecutorResult $delivery,
	): Result
	{
		if ($actorId <= 0 || !ExecutorMarkWriter::isValidKey($requestId))
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::INVALID_RESULT);
		}

		$uploaded = UploadedFileSet::fromRaw($uploadedFiles);
		$hash = self::requestHash($dto, $uploaded, $delivery);

		return $this->writer->onMaster(function () use ($actorId, $requestId, $dto, $uploaded, $delivery, $hash): Result {
			$receipt = $this->replay($actorId, $requestId, $hash);
			if ($receipt !== null)
			{
				return $receipt;
			}
			if (
				$delivery->visitId <= 0 || $delivery->runId <= 0 || $delivery->stopId <= 0
				|| !ExecutorResult::isValidPair($delivery->status, $delivery->reason, $delivery->reasonText)
				|| !($this->calendar ?? new PortalDeliveryCalendar())->isValidDate($delivery->planDate)
			)
			{
				return ExecutorMarkWriter::error(ExecutorMarkWriter::INVALID_RESULT);
			}
			if (!$this->availability->isAvailable($actorId))
			{
				return ExecutorMarkWriter::error(ExecutorMarkWriter::UNAVAILABLE);
			}

			return $this->submit($actorId, $requestId, $hash, $dto, $uploaded, $delivery);
		});
	}

	private function submit(
		int $actorId,
		string $requestId,
		string $hash,
		CheckInDto $dto,
		UploadedFileSet $uploaded,
		ExecutorResult $delivery,
	): Result
	{
		$dialogIds = (new DialogSelectionCodec())->normalize($dto->dialogIds ?? []);
		if (count($dialogIds) > self::MAX_CHATS)
		{
			return (new Result())->addError(new Error(
				self::CHAT_LIMIT_EXCEEDED,
				self::CHAT_LIMIT_EXCEEDED,
				['limit' => self::MAX_CHATS],
			));
		}
		$chatSelection = [
			'dialogIds' => $dialogIds,
			'save' => $dto->dialogIds !== null && !$dto->skipDialogSelectionSave,
			'send' => $dialogIds !== [],
		];

		$hasEvent = false;
		$effectIds = [];
		try
		{
			$posters = $this->attachments->preparePosters($uploaded, $actorId, count($dto->fileIds));
			$result = $this->writer->inTransaction(function (Connection $connection) use (
				$actorId, $requestId, $hash, $dto, $uploaded, $delivery, $posters, $chatSelection, &$hasEvent, &$effectIds,
			): Result {
				return $this->write(
					$connection, $actorId, $requestId, $hash, $dto, $uploaded, $delivery, $posters, $chatSelection,
					$hasEvent, $effectIds,
				);
			});
		}
		catch (SqlException | PersistenceException)
		{
			try
			{
				$recovered = $this->replay($actorId, $requestId, $hash);
				if ($recovered !== null)
				{
					return $recovered;
				}
				if ($this->submissions->findByVisit($delivery->visitId) !== null)
				{
					return ExecutorMarkWriter::error(ExecutorMarkWriter::ALREADY_MARKED);
				}
			}
			catch (SqlException)
			{
				// The client can retry the same key when the master is available.
			}

			return ExecutorMarkWriter::error(ExecutorMarkWriter::BUSY);
		}

		if ($result->isSuccess())
		{
			$this->writer->scheduleEffects(...$effectIds);
		}
		$this->writer->scheduleJournal($result->isSuccess() && $hasEvent);

		return $result;
	}

	/**
	 * @param array<string, PreparedPoster> $posters
	 * @param ChatSelection $chatSelection
	 * @param list<int> $effectIds
	 */
	private function write(
		Connection $connection,
		int $actorId,
		string $requestId,
		string $hash,
		CheckInDto $dto,
		UploadedFileSet $uploaded,
		ExecutorResult $delivery,
		array $posters,
		array $chatSelection,
		bool &$hasEvent,
		array &$effectIds,
	): Result
	{
		$calendar = $this->calendar ?? new PortalDeliveryCalendar();
		$eligibility = new ExecutorEligibility($calendar);
		$point = $this->writer->livePoint(
			$delivery->runId, $delivery->stopId, $delivery->visitId, $actorId, $delivery->planDate, $eligibility,
		);
		$receipt = $this->replay($actorId, $requestId, $hash);
		if ($receipt !== null)
		{
			return $receipt;
		}
		if ($point === null || !$this->writer->canMark($point[0], $delivery->planDate, $eligibility))
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::UNAVAILABLE);
		}
		if ($this->submissions->findByVisit($delivery->visitId) !== null)
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::ALREADY_MARKED);
		}

		$time = DateTime::createFromTimestamp($calendar->timestamp());
		$prepared = $this->checkIns->prepareLinked($dto, $actorId, (int)\CTimeZone::GetOffset($actorId, true), $time);
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}
		$files = $this->attachments->prepare($uploaded, $dto->fileIds, $actorId, $posters);
		if (!$files->isSuccess())
		{
			return $files;
		}
		$preparedDto = $prepared->getData()['dto'];
		$preparedDto->setFileIds($files->getData()['fileIds']);
		$written = $this->checkIns->writePrepared($preparedDto, $connection, omitMissingCoordinates: true);
		if (!$written->isSuccess())
		{
			return $written;
		}

		$checkInId = $written->getData()['checkInId'];
		$this->submissions->add([
			'actorId' => $actorId,
			'requestId' => $requestId,
			'requestHash' => $hash,
			'visitId' => $delivery->visitId,
			'runId' => $delivery->runId,
			'stopId' => $delivery->stopId,
			'planDate' => new Date($delivery->planDate, 'Y-m-d'),
			'checkInId' => $checkInId,
			'submittedAt' => $time,
			'executorStatus' => $delivery->status,
			'executorReason' => $delivery->reason,
			'executorReasonText' => $delivery->reasonText,
		]);

		$hasEvent = $this->writer->writeMobile(
			$point[0], $point[1], $delivery->status, $actorId, $delivery->reasonText,
		);
		$effects = new ExecutorEffectRepository();
		$effectIds[] = $effects->enqueue(
			ExecutorMarkWriter::EFFECT_CHECK_IN_PUBLISH,
			(string)$checkInId,
			$time,
		);
		$effectIds[] = $effects->enqueue(ExecutorMarkWriter::EFFECT_CHECK_IN_DELIVERY_CHANGED, (string)$checkInId, $time);
		$effectIds = [...$effectIds, ...$effects->enqueueCheckInChats(
			ExecutorMarkWriter::EFFECT_CHECK_IN_CHAT,
			$checkInId,
			$time,
			$chatSelection,
		)];

		$promoted = $this->attachments->promote($uploaded, $actorId, $connection);
		if (!$promoted->isSuccess())
		{
			return $promoted;
		}

		return $this->receipt($checkInId, $delivery->visitId, $delivery->status, $time->getTimestamp());
	}

	private function replay(int $actorId, string $requestId, string $hash): ?Result
	{
		$stored = $this->submissions->findByRequest($actorId, $requestId);
		if ($stored === null)
		{
			return null;
		}
		if (!hash_equals($stored['requestHash'], $hash))
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::CONFLICT);
		}

		$receipt = $stored['receipt'];

		return $this->receipt(
			$receipt['checkInId'], $receipt['visitId'], $receipt['status'], $receipt['markTime']->getTimestamp(),
		);
	}

	private function receipt(int $checkInId, int $visitId, string $status, int $markTime): Result
	{
		return (new Result())->setData([
			'checkInId' => $checkInId,
			'visitId' => $visitId,
			'status' => $status,
			'markTime' => $markTime,
		]);
	}

	private static function requestHash(CheckInDto $dto, UploadedFileSet $uploaded, ExecutorResult $delivery): string
	{
		$attachments = [];
		foreach ($uploaded->getAttachmentTokens() as $token)
		{
			$attachments[] = [$token, $uploaded->getPosterTokenFor($token)];
		}

		return hash('sha256', serialize([
			$delivery->visitId, $delivery->runId, $delivery->stopId, $delivery->planDate,
			$delivery->status, $delivery->reason,
			$dto->description, $dto->address, $dto->latitude, $dto->longitude, array_values($dto->fileIds),
			$dto->dialogIds, $dto->skipDialogSelectionSave, (bool)$dto->snapshotUrl, $attachments,
			...($delivery->reasonText === null ? [] : [$delivery->reasonText]),
		]));
	}
}
