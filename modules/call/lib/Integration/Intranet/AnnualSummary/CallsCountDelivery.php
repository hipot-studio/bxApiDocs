<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\Intranet\AnnualSummary;

use Bitrix\Intranet\Infrastructure\Agent\CalcAnnualSummary;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Puts call.calls_count into the running yearly walk of the annual summary from inside a step of the walk.
 *
 * Update 26.1200.0 appends the id to the provider list of a running walk, and a step that runs at that moment
 * writes its own copy of the state at its end, without the id. So the update marks the walk before it appends,
 * and while the mark is there every step puts the id in itself: the handler of the providers runs in the
 * constructor of the collector, before the step reads the state ({@see \Bitrix\Main\Update\Stepper::execAgent()}).
 * A step that overwrote the append started before the mark, so the next one sees it; a step that starts with the
 * id in the list takes the mark off.
 */
class CallsCountDelivery
{
	/** Option of the module: 'Y' while the walk the update marked may still lack the id. */
	public const MARK_OPTION = 'annual_summary_calls_count_delivery';

	private const MARK = 'Y';

	private const MODULE_ID = 'call';

	private const STEPPER_MODULE = 'main.stepper.intranet';

	private const LOGGER_ID = 'call.annual_summary_provider';

	private readonly LoggerInterface $logger;

	public function __construct(?LoggerInterface $logger = null)
	{
		$this->logger = $logger ?? (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}

	public function deliver(): void
	{
		try
		{
			if ($this->getOption(self::MODULE_ID, self::MARK_OPTION) !== self::MARK)
			{
				return;
			}

			$state = $this->readStepperState();
			// No state, no list or an empty one: the collector seeds the list from the live providers, this one
			// among them, and the step that walks with the id takes the mark off.
			if ($state === null)
			{
				return;
			}

			if (in_array(CallsCountProvider::PROVIDER_ID, $state['providerIdList'], true))
			{
				$this->deleteOption(self::MODULE_ID, self::MARK_OPTION);

				return;
			}

			$state['providerIdList'][] = CallsCountProvider::PROVIDER_ID;
			$this->setOption(self::STEPPER_MODULE, CalcAnnualSummary::class, serialize($state));
		}
		catch (Throwable $throwable)
		{
			// The delivery runs in the constructor of the collector: an exception would stop the walk of every module.
			$this->logger->error('Failed to deliver {providerId} into the walk of the annual summary: {exception}', [
				'providerId' => CallsCountProvider::PROVIDER_ID,
				'exception' => $throwable,
			]);
		}
	}

	/**
	 * The state of the walk read the way the stepper reads it; null when it holds no list to put the id into.
	 */
	private function readStepperState(): ?array
	{
		$stored = $this->getOption(self::STEPPER_MODULE, CalcAnnualSummary::class);
		$state = $stored === '' ? false : unserialize($stored, ['allowed_classes' => false]);
		if (!is_array($state) || !is_array($state['providerIdList'] ?? null) || $state['providerIdList'] === [])
		{
			return null;
		}

		return $state;
	}

	/**
	 * @internal The seam of the tests over {@see Option::get()}.
	 */
	protected function getOption(string $moduleId, string $name): string
	{
		return (string)Option::get($moduleId, $name);
	}

	/**
	 * @internal The seam of the tests over {@see Option::set()}.
	 */
	protected function setOption(string $moduleId, string $name, string $value): void
	{
		Option::set($moduleId, $name, $value);
	}

	/**
	 * @internal The seam of the tests over {@see Option::delete()}.
	 */
	protected function deleteOption(string $moduleId, string $name): void
	{
		Option::delete($moduleId, ['name' => $name]);
	}
}
