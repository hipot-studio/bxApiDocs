<?php

declare(strict_types=1);

namespace Bitrix\BizprocMobile\Workflow\Observer;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Public\Feature\WorkflowObserver\WorkflowObserversFlag;
use Bitrix\Bizproc\UI\WorkflowObserversView;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Diag\LoggerFactory;

/**
 * The observers of a process for the mobile card, in the format the web card shows them.
 *
 * The reader is the seam between bizprocmobile and the versions of bizproc: a version without the flag or the
 * source of the observers, a portal with the flag off, a user who may not view the timeline of the process or a
 * failed reading all answer null, and the card is then answered without the observers.
 */
final class WorkflowObserversReader
{
	public const SERVICE_ID = 'bizprocmobile.workflow.observers.reader';
	public const LOGGER_ID = 'bizproc.workflow_observer';

	public function __construct(
		private readonly string $flagClass = WorkflowObserversFlag::class,
		private readonly string $viewClass = WorkflowObserversView::class,
	)
	{
	}

	/**
	 * @return array{items: list<array{id: int, name: string, avatar: ?string, profileUrl: string}>, canEdit: bool}|null
	 *   null when the observers are not given to the card
	 */
	public function read(string $workflowId, int $currentUserId): ?array
	{
		// The classes are checked before anything of bizproc is asked: main takes an unknown flag for enabled.
		if (!class_exists($this->flagClass) || !class_exists($this->viewClass))
		{
			return null;
		}

		// The flag is the value of the portal, as the web card reads it: a rule of a user does not change it.
		if (!Feature::isEnabled($this->flagClass, new Context()))
		{
			return null;
		}

		try
		{
			if (!$this->canViewObservers($workflowId, $currentUserId))
			{
				return null;
			}

			$view = new $this->viewClass($workflowId, $currentUserId);

			return $view->jsonSerialize();
		}
		catch (\Throwable $exception)
		{
			(new LoggerFactory(alwaysReturnLogger: false))
				->createById(self::LOGGER_ID)
				?->error(
					'Reading the observers of the process {workflowId} for the mobile card failed',
					[
						'workflowId' => $workflowId,
						'exception' => $exception,
					],
				)
			;

			return null;
		}
	}

	private function canViewObservers(string $workflowId, int $currentUserId): bool
	{
		if ((new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser))->isAdmin())
		{
			return true;
		}

		return (new WorkflowAccessService())
			->canViewTimeline(new CanViewTimelineRequest($workflowId, $currentUserId))
			->isSuccess()
		;
	}
}
