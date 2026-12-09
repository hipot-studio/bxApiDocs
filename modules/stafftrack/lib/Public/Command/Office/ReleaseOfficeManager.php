<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeEligibility;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeStanding;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeManagerReleaseRetry;

/**
 * Takes a person who stopped being an active employee of the intranet - dismissed, deactivated, removed or
 * turned external - off the field of every office he manages. A successful result carries
 * `['releasedOfficeIds' => int[]]`.
 *
 * The command stands beside {@see AbstractCommand} and not under it: nobody's right is asked, the release
 * follows the account and may run in an agent. Nobody is notified either, and the standing of the person is
 * read anew rather than taken from the memory of the request: the request is the one that changed it.
 *
 * Every office is cleared under its own lock, and only while its field still names the person: an office
 * handed over meanwhile is left alone. An office left uncleared - busy, its write failed or raised - is retried by
 * an agent ({@see OfficeManagerReleaseRetry}) for as long as the office is there and its field names the person: a
 * field outliving the deactivation would give the rights back with a restoration. The retry does not read the
 * standing again, since it follows the deactivation that already happened, and a save taking the person off
 * the field cancels it. The version of the card changes with the field, so a form left open runs into a
 * conflict instead of writing the person back.
 */
class ReleaseOfficeManager
{
	private const RELEASED = 'released';
	private const LEFT = 'left';
	private const PENDING = 'pending';

	protected OfficeRepository $officeRepository;
	protected OfficeChangeNotifier $changeNotifier;
	protected OfficeManagerReleaseRetry $releaseRetry;

	public function __construct()
	{
		$this->init();
	}

	protected function init(): void
	{
		$this->officeRepository = new OfficeRepository();
		$this->changeNotifier = new OfficeChangeNotifier();
		$this->releaseRetry = new OfficeManagerReleaseRetry();
	}

	public function execute(int $userId): Result
	{
		$result = new Result();

		$officeIds = $this->findOfficeIdsToRelease($userId);
		if ($officeIds === [])
		{
			return $result->setData(['releasedOfficeIds' => []]);
		}

		$releasedOfficeIds = [];

		foreach ($officeIds as $officeId)
		{
			$outcome = $this->attemptRelease($officeId, $userId);

			if ($outcome === self::RELEASED)
			{
				$releasedOfficeIds[] = $officeId;
			}
			elseif ($outcome === self::PENDING)
			{
				$this->scheduleRetry($officeId, $userId);
			}
		}

		return $result->setData(['releasedOfficeIds' => $releasedOfficeIds]);
	}

	/**
	 * One more attempt at an office the release could not clear, run by the agent of the retry. A successful
	 * result carries `['releasedOfficeIds' => int[], 'nextAgentName' => string]`: the office, or nothing when
	 * it is gone or its field no longer names the person, and the name the agent runs again under while the
	 * office is still not cleared - empty once the retry is over.
	 */
	public function retryOffice(int $officeId, int $userId): Result
	{
		$outcome = $this->attemptRelease($officeId, $userId);

		return (new Result())->setData([
			'releasedOfficeIds' => $outcome === self::RELEASED ? [$officeId] : [],
			'nextAgentName' => $outcome === self::PENDING ? $this->releaseRetry->getAgentName($officeId, $userId) : '',
		]);
	}

	protected function getStanding(int $userId): EmployeeStanding
	{
		return (new EmployeeEligibility())->standingOf($userId);
	}

	/**
	 * Kept behind a method of its own, as in {@see Update}: a test has a single connection and no replica.
	 */
	protected function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	protected function logFailure(string $operation, string $reason): void
	{
		AddMessage2Log(static::class . '::' . $operation . ' failed: ' . $reason, 'stafftrack');
	}

	/**
	 * The offices of the person and his standing are read from the master: the request deactivating him has just
	 * written his account, yet the pool would send a reading of the offices to a replica, which may not know of an
	 * appointment yet - an office missed here is neither cleared nor retried.
	 *
	 * @return int[] nothing while the person is still eligible
	 */
	private function findOfficeIdsToRelease(int $userId): array
	{
		$this->useMasterOnly(true);

		try
		{
			$officeIds = $this->officeRepository->getIdsByOfficeManagerId($userId);
			if ($officeIds === [] || $this->getStanding($userId) === EmployeeStanding::Eligible)
			{
				return [];
			}

			return $officeIds;
		}
		finally
		{
			$this->useMasterOnly(false);
		}
	}

	/**
	 * A failure raised while an office is cleared leaves the office pending and is logged without its message:
	 * the other offices of the person are released all the same, and a retry goes on under its name instead of
	 * leaving the failure to the core of the agents.
	 */
	private function attemptRelease(int $officeId, int $userId): string
	{
		try
		{
			return $this->releaseOffice($officeId, $userId);
		}
		catch (\Throwable $exception)
		{
			$this->logQuietly(
				'releaseOffice',
				'the office ' . $officeId . ' raised ' . $this->describeThrowable($exception),
			);

			return self::PENDING;
		}
	}

	/**
	 * Clears the field under the lock of the office. An office not cleared is pending while it is there and
	 * still named after the person: it is busy, or its write failed.
	 */
	private function releaseOffice(int $officeId, int $userId): string
	{
		if (!$this->officeRepository->lock($officeId))
		{
			return self::PENDING;
		}

		$this->useMasterOnly(true);

		try
		{
			if ($this->officeRepository->findOfficeManagerId($officeId) !== $userId)
			{
				return self::LEFT;
			}

			$updateResult = $this->officeRepository->update($officeId, ['OFFICE_MANAGER_ID' => null]);
			if (!$updateResult->isSuccess())
			{
				$this->logFailure(__FUNCTION__, implode('; ', $updateResult->getErrorMessages()));

				return self::PENDING;
			}
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->officeRepository->unlock($officeId);
		}

		$this->changeNotifier->notifyUpdated($officeId);

		return self::RELEASED;
	}

	/**
	 * A failure to schedule is logged and stops nothing: the other offices of the person are released all the
	 * same.
	 */
	private function scheduleRetry(int $officeId, int $userId): void
	{
		try
		{
			$isScheduled = $this->releaseRetry->schedule($officeId, $userId);
			$reason = $isScheduled ? 'a retry is scheduled' : 'the retry was not scheduled';
		}
		catch (\Throwable $exception)
		{
			$reason = 'the retry was not scheduled: ' . $this->describeThrowable($exception);
		}

		$this->logQuietly('releaseOffice', 'the office ' . $officeId . ' is not released, ' . $reason);
	}

	private function logQuietly(string $operation, string $reason): void
	{
		try
		{
			$this->logFailure($operation, $reason);
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * The class of a failure and the frame it was raised in, never its message.
	 */
	private function describeThrowable(\Throwable $exception): string
	{
		return $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine();
	}
}
