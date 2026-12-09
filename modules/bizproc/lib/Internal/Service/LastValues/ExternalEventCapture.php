<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\LastValues;

use Bitrix\Bizproc\Activity\BaseTrigger;

final class ExternalEventCapture
{
	public static function beforeHandler(object $handler, array $params): void
	{
		try
		{
			if (!$handler instanceof BaseTrigger || !empty($params['DebugEvent'])
				|| !$handler->canPrepareLastValuesEvent())
			{
				return;
			}
			$actual = $handler->getLastValuesContext();
			$accepted = $handler->prepareLastValuesEvent($params);
			if ($accepted === null)
			{
				return;
			}
			$blockId = $handler->getName();
			$event = $accepted->getEvent($blockId);
			if (!$actual->hasSameVersion($accepted) || $event === null
				|| $event['workflowId'] !== (string)$handler->getWorkflowInstanceId())
			{
				(new CaptureService())->discard($accepted);

				return;
			}
			$handler->setLastValuesContext($actual->withEvent($blockId, $event['id'], $event['workflowId']));
		}
		catch (\Throwable)
		{
			// A derived snapshot must not change how the accepted event is handled.
		}
	}
}
