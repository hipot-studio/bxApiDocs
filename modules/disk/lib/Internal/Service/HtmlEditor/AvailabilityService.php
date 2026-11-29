<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\HtmlEditor;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\HtmlViewerPolicy;
use Bitrix\Disk\Internal\Service\Restrictions\EditingRestrictionResolver;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class AvailabilityService
{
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
		if ($file->isDeleted())
		{
			return $this->error('access_denied');
		}
		if (
			!$file->canUpdate($securityContext)
			&& !($attachedObject && $attachedObject->canUpdate($securityContext->getUserId()))
		)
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
