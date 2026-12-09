<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Stepper;

use Bitrix\Bizproc\Public\Service\WorkflowTemplate\ForgottenBulkActionService;
use Bitrix\Main\Update\Stepper;

/**
 * The background of one bulk action over the forgotten processes of a template. The job is named by its ID
 * alone - the agent parameter; what to do and for whom is read by the service, and the step is the service's
 * too. The stepper only hands the call over.
 */
class ForgottenBulkActionStepper extends Stepper
{
	protected static $moduleId = 'bizproc';

	/**
	 * Greater than zero for the same reason as at TerminateWorkflowStepper: on a delay of zero the platform runs
	 * the first step inside bind, that is inside the request that starts the action.
	 */
	private const BIND_DELAY_SECONDS = 1;

	public static function bindJob(int $jobId): void
	{
		static::bind(self::BIND_DELAY_SECONDS, [$jobId]);
	}

	public function execute(array &$option): bool
	{
		$jobId = (int)($this->getOuterParams()[0] ?? 0);

		$hasMore = ForgottenBulkActionService::forJob($jobId)?->runStep($jobId) ?? false;

		return $hasMore ? self::CONTINUE_EXECUTION : self::FINISH_EXECUTION;
	}
}
