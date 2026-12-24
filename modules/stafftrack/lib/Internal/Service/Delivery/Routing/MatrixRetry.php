<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Application;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Repository\Delivery\MatrixRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;

/**
 * The background retry of the matrix of a date OSRM missed: after the response, the matrix is asked once more with
 * the usual deadline, and the pages of the date read it again when it comes. A date has one retry at a time: the
 * date holds it for a minute, and a retry that misses gives no retry of its own.
 */
class MatrixRetry
{
	use WithTravelMode;

	/** Seconds the retry waits for OSRM: no logist waits for it. */
	public const DEADLINE_SECONDS = 20;

	/** Seconds a date holds its retry: longer than the retry may take. */
	private const HOLD_SECONDS = 60;
	private const MODULE_ID = 'stafftrack';

	public function __construct(
		private readonly MatrixRepository $repository = new MatrixRepository(),
	)
	{
	}

	/**
	 * Gives the date a retry of the matrix of the places, unless the date has one already.
	 *
	 * @param array<string, array{float, float}> $places [latitude, longitude] by the key of the place
	 * @return bool false when the date has a retry already or cannot be held for one
	 */
	public function schedule(Date $date, array $places): bool
	{
		$repository = $this->repository->forMode($this->mode);
		if (!$repository->lock($date))
		{
			return false;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$until = $repository->retryUntil($date);
			$now = time();
			if ($until !== null && $until->getTimestamp() > $now)
			{
				return false;
			}

			$repository->setRetryUntil($date, DateTime::createFromTimestamp($now + self::HOLD_SECONDS));
		}
		catch (\Throwable $exception)
		{
			$this->log($exception);

			return false;
		}
		finally
		{
			$pool->useMasterOnly(false);
			$repository->unlock($date);
		}

		$this->addJob(function () use ($date, $places): void {
			$this->run($date, $places);
		});

		return true;
	}

	protected function addJob(\Closure $job): void
	{
		Application::getInstance()->addBackgroundJob($job);
	}

	protected function service(): MatrixService
	{
		return new MatrixService(retry: null);
	}

	/**
	 * @param array<string, array{float, float}> $places
	 */
	private function run(Date $date, array $places): void
	{
		try
		{
			$ensured = $this->service()->forMode($this->mode)->ensure(
				$date,
				$places,
				self::DEADLINE_SECONDS,
				retryRoads: true,
			);
			if ($ensured['matrix'] !== null && $ensured['pendingKeys'] === [] && !$ensured['straight'])
			{
				RunChangeNotifier::getInstance()->addViewDates($date);
			}
		}
		catch (\Throwable $exception)
		{
			$this->log($exception);
		}
	}

	private function log(\Throwable $exception): void
	{
		AddMessage2Log(
			'MatrixRetry: ' . $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine(),
			self::MODULE_ID,
		);
	}
}
