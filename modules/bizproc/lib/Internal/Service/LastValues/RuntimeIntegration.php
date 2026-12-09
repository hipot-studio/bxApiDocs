<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\LastValues;

use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;
use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\CurrentUser;

final class RuntimeIntegration
{
	public static function bind(
		\CBPActivity $root,
		?LastValuesContext $accepted,
		\CBPRuntime $runtime,
		string $workflowId,
	): void
	{
		$actual = $root->getOwnLastValuesContext();
		$isProduction = $root->getTestRunContext() === null
			&& $runtime->getDebugSessionService() === null
			&& $root->getDocumentEventType() !== \CBPDocumentEventType::Debug;
		$matches = $isProduction && $actual !== null && $accepted !== null
			&& $actual->hasSameVersion($accepted);
		if ($matches)
		{
			foreach ($accepted->getEvents() as $event)
			{
				if (($event['workflowId'] ?? null) !== $workflowId)
				{
					$matches = false;

					break;
				}
			}
		}
		if ($matches)
		{
			(new CaptureService())->supersede($accepted);
		}
		elseif ($accepted !== null && $isProduction && $actual === null)
		{
			(new CaptureService())->dropEvents($accepted);
		}
		elseif ($accepted !== null)
		{
			(new CaptureService())->discard($accepted);
		}
		$root->setLastValuesContext($isProduction ? ($matches ? $accepted : $actual) : null);
	}

	public static function isCaptureAllowed(int $templateId): bool
	{
		if (\CBPRuntime::getRuntime()->getDebugSessionService()?->findDebugSession() !== null)
		{
			return false;
		}
		if (!Feature::isEnabled(ProcessDebuggerFlag::class))
		{
			return true;
		}

		$userId = CurrentUser::get()?->getId();

		return $userId === null
			|| Container::getDebugService()?->getDebug((int)$userId, $templateId, isEnabled: true) === null;
	}

	public static function discardForDebug(?LastValuesContext $context): ?LastValuesContext
	{
		if ($context !== null)
		{
			(new CaptureService())->discard($context);
		}

		return null;
	}
}
