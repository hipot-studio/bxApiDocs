<?php

namespace Bitrix\Sign\Agent\B2e;

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Update\Stepper;
use Bitrix\Sign\Debug\Logger;
use Bitrix\Sign\Item\B2e\GoskeyReplacement\PassCursor;
use Bitrix\Sign\Service\B2e\GoskeyReplacement\PassService;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\B2e\GoskeyReplacementStage;
use Throwable;

/**
 * One page of the Goskey replacement pass per tick. Preconditions, lock and cursor only;
 * the unit of work lives in {@see PassService::processNextPage()}.
 */
final class GoskeyReplacementStepper extends Stepper
{
	private const LOCK_NAME = 'sign_b2e_goskey_auto_replacement';

	protected static $moduleId = 'sign';

	private readonly PassService $passService;

	/**
	 * The kernel builds a stepper without arguments, so this agent entry point resolves the pass
	 * service itself.
	 */
	public function __construct(?PassService $passService = null)
	{
		$this->passService = $passService ?? ServiceLocator::getInstance()->get(PassService::class);
	}

	public function execute(array &$option): bool
	{
		if (!$this->passService->isEnabled())
		{
			return self::FINISH_EXECUTION;
		}

		$connection = Application::getConnection();
		if (!$connection->lock(self::LOCK_NAME))
		{
			return self::CONTINUE_EXECUTION;
		}

		try
		{
			$cursor = PassCursor::fromOption($option);
			$this->logTickStarted($cursor);
			$next = $this->passService->processNextPage($cursor);
			if ($next === null)
			{
				$this->passService->logPassSummary(
					(int)($option['companies'] ?? 0),
					(int)($option['replaced'] ?? 0),
					(int)($option['failed'] ?? 0),
				);

				return self::FINISH_EXECUTION;
			}

			$this->logTickFinished($cursor, $next);
			$option = array_merge($option, $next->toOption());
			$option['steps'] = (int)($option['steps'] ?? 0) + 1;

			return self::CONTINUE_EXECUTION;
		}
		catch (Throwable $exception)
		{
			// The saved state dies with this step, so the totals of the pass go into the journal
			// here: after the step finishes there is nothing left to count them from.
			$this->getLogger()->error(
				'[{stage}] GoskeyReplacementStepper: {message}',
				[
					'stage' => GoskeyReplacementStage::Agent->value,
					'message' => $exception->getMessage(),
				],
			);
			$this->passService->logPassSummary(
				(int)($option['companies'] ?? 0),
				(int)($option['replaced'] ?? 0),
				(int)($option['failed'] ?? 0),
			);

			return self::FINISH_EXECUTION;
		}
		finally
		{
			$connection->unlock(self::LOCK_NAME);
		}
	}

	private function getLogger(): Logger
	{
		return Container::instance()->getLogger('Agent');
	}

	private function logTickStarted(PassCursor $cursor): void
	{
		$this->getLogger()->debug(
			'[{stage}] Goskey replacement: tick started after company {lastCompanyId},'
			. ' document {lastDocumentId}, open company {openCompanyId}',
			[
				'stage' => GoskeyReplacementStage::Agent->value,
				'lastCompanyId' => $cursor->lastCompanyId,
				'lastDocumentId' => $cursor->lastDocumentId,
				'openCompanyId' => $cursor->openCompanyId,
			],
		);
	}

	/**
	 * Counters of the cursor accumulate over the whole pass, so the tick reports its own delta
	 * next to the running total.
	 */
	private function logTickFinished(PassCursor $before, PassCursor $after): void
	{
		$this->getLogger()->debug(
			'[{stage}] Goskey replacement: tick finished, replaced {replaced} of {replacedTotal},'
			. ' failed {failed} of {failedTotal}',
			[
				'stage' => GoskeyReplacementStage::Agent->value,
				'replaced' => $after->replaced - $before->replaced,
				'failed' => $after->failed - $before->failed,
				'replacedTotal' => $after->replaced,
				'failedTotal' => $after->failed,
			],
		);
	}
}
