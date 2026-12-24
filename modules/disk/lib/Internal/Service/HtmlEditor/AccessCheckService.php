<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\HtmlEditor;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\HtmlViewerPolicy;
use Bitrix\Disk\Internal\Service\UnifiedLink\BaseObjectResolver;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Main\DI\ServiceLocator;

final class AccessCheckService
{
	/** @return array{access: 'edit'|'read'|'denied', viewUrl?: string} */
	public function check(string $uniqueCode, int $userId, ?int $attachedObjectId = null): array
	{
		$file = BaseObject::loadByUniqueCode($uniqueCode)?->getRealObject();
		if (!$file instanceof File || $file->isDeleted() || !HtmlViewerPolicy::isViewableFile($file))
		{
			return ['access' => 'denied'];
		}

		$attachment = null;
		if ($attachedObjectId !== null)
		{
			$attachment = BaseObjectResolver::resolveAttachedObject(
				$file,
				AttachedObject::loadById($attachedObjectId, ['OBJECT']),
			);
			if ($attachment === null || $attachment->isSpecificVersion())
			{
				return ['access' => 'denied'];
			}
		}

		$accessService = ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);

		return match ($accessService->check($file, $attachment, $userId))
		{
			UnifiedLinkAccessLevel::Edit => ['access' => 'edit'],
			UnifiedLinkAccessLevel::Read => [
				'access' => 'read',
				'viewUrl' => Driver::getInstance()->getUrlManager()->getUnifiedLink($file, [
					'attachedId' => $attachedObjectId,
					'exactMode' => true,
				]),
			],
			UnifiedLinkAccessLevel::Denied => ['access' => 'denied'],
		};
	}
}
