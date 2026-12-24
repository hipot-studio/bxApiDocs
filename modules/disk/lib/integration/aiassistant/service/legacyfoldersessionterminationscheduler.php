<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Service;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeSessionTerminator;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Ends the sessions of editing left without a right by a revoke or a lowering of the access to a folder, the way
 * the window "Access" does it: nothing of the subtree is read before the sharing is changed, and the folder and the
 * documents inside it are gone over after the response, a portion at a time, by RightsRevokeSessionTerminator -
 * after the rights have been rebuilt, within a time budget, with an agent for what a pass leaves open
 * (Bitrix24 task 794050).
 */
final class LegacyFolderSessionTerminationScheduler implements FolderSessionTerminationScheduler
{
	public function prepare(Folder $folder, SecurityContext $securityContext): FolderSessionTerminationPlan
	{
		return new FolderSessionTerminationPlan($folder, [], (int)$securityContext->getUserId());
	}

	public function schedule(FolderSessionTerminationPlan $plan): void
	{
		$realObject = $plan->folder->getRealObject();
		if (!$realObject instanceof BaseObject)
		{
			return;
		}

		ServiceLocator::getInstance()->get(RightsRevokeSessionTerminator::class)->scheduleFor(
			$realObject,
			$plan->operatorId,
		);
	}
}
