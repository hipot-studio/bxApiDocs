<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\HtmlEditor;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Repository\UnifiedLinkAccessRepository;
use Bitrix\Disk\Internal\Service\HtmlViewerPolicy;
use Bitrix\Disk\Internal\Service\Restrictions\EditingRestrictionResolver;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class AvailabilityService
{
	public static function matchesUniqueCode(File $file, string $uniqueCode): bool
	{
		return $uniqueCode !== '' && hash_equals((string)$file->getUniqueCode(), $uniqueCode);
	}

	public function getFreshSecurityContext(
		File $file,
		int $userId,
		bool $shouldCheckUnifiedLink,
	): ?SecurityContext
	{
		$securityContext = $file->getStorage()?->getProxyType()->getSecurityContextByUser($userId);
		if ($securityContext instanceof DiskSecurityContext)
		{
			if ($shouldCheckUnifiedLink)
			{
				UnifiedLinkAccessRepository::forgetCachedLevel((int)$file->getId());
			}
			$securityContext->checkUnifiedLink($shouldCheckUnifiedLink);
		}

		return $securityContext;
	}

	public function canEdit(File $file, SecurityContext $securityContext, ?AttachedObject $attachedObject): bool
	{
		return !$file->isDeleted()
			&& ($file->canUpdate($securityContext) || $attachedObject?->canUpdate($securityContext->getUserId()))
		;
	}

	public function validate(
		File $file,
		SecurityContext $securityContext,
		?AttachedObject $attachedObject,
	): Result
	{
		if (!Configuration::isEnabledHtmlEditor())
		{
			return $this->error('feature_disabled');
		}
		if (!$this->canEdit($file, $securityContext, $attachedObject))
		{
			return $this->error('access_denied');
		}
		if (!HtmlViewerPolicy::isViewableFile($file))
		{
			return $this->error('unsupported_format');
		}
		$lock = Configuration::isEnabledObjectLock() ? $file->getLock() : null;
		if ($lock && $lock->isExclusive() && !$lock->canUnlock($securityContext->getUserId()))
		{
			return $this->error('file_locked');
		}

		$refusal = (new EditingRestrictionResolver())->findRefusal($file->getName(), $file);
		if ($refusal?->getCode() === File::ERROR_FORMAT_RESTRICTED)
		{
			return $this->error('format_restricted');
		}
		if ($refusal?->getCode() === File::ERROR_PERSONAL_QUOTA_EXCEEDED)
		{
			return $this->error('personal_quota_exceeded');
		}

		return new Result();
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
