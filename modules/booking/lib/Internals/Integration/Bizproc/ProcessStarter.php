<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Bizproc;

use Bitrix\Bizproc\Public\Service\Trigger\TriggerService;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Dto\DocumentDto;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Result\StartResult;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Main\Loader;

/**
 * Not final, and both methods are overridable on purpose: neither the absence of the engine nor a
 * real start can be arranged within one process.
 */
class ProcessStarter
{
	private const CONTEXT_MODULE_ID = 'booking';

	/** @var array<string, bool> */
	private array $subscribedCodes = [];

	public function isAvailable(): bool
	{
		return Loader::includeModule('bizproc')
			&& class_exists(Starter::class)
			&& Starter::isEnabled()
		;
	}

	/**
	 * A code whose trigger node is not published has no subscriber at all, so neither the parameters of
	 * the event nor the booking behind them are worth building. Published rows are only stored for an
	 * active template, so the row itself answers the question; the presence of the activity file does
	 * not, it is on the disk of every portal with both modules. The answer is remembered for the
	 * request: a mass deletion asks it once per booking.
	 */
	public function supportsEvent(string $code): bool
	{
		return $this->subscribedCodes[$code] ??= $this->hasSubscribedTemplate($code);
	}

	private function hasSubscribedTemplate(string $code): bool
	{
		if (!$this->isAvailable() || !class_exists(TriggerService::class))
		{
			return false;
		}

		return (new TriggerService())->hasStartTrigger($code, BookingDocument::getComplexType());
	}

	public function startEvent(string $code, array $parameters, int $userId, int $bookingId): StartResult
	{
		// The journal fan-out runs under a global lock, so the workflow is only created here and its
		// activities run from the scheduler instead of holding that lock for as long as they take.
		return Starter::getByScenario(Scenario::onEvent)
			->setContext(new ContextDto(self::CONTEXT_MODULE_ID))
			->setDelay(0)
			->addEvent(
				$code,
				[
					new DocumentDto(
						BookingDocument::getComplexId($bookingId),
						BookingDocument::getComplexType(),
					),
				],
				$parameters,
				userId: $userId,
			)
			->start()
		;
	}
}
