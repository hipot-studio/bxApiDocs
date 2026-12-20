<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Service;

use Bitrix\AI\Public\Features\BoxPortalMemberId;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;

/**
 * Cloud member ID or, for boxes with BoxPortalMemberId enabled, the public license hash.
 *
 * Empty is a legitimate answer: a request without the identity still goes out, so nothing here throws.
 */
class PortalMemberId
{
	public function get(): string
	{
		try
		{
			if ($this->isCloud())
			{
				return $this->readCloudMemberId();
			}

			if (!$this->isBoxFlagEnabled())
			{
				return '';
			}

			return $this->readBoxMemberId();
		}
		catch (\Throwable)
		{
			return '';
		}
	}

	protected function isCloud(): bool
	{
		return Loader::includeModule('bitrix24') && class_exists(\CBitrix24::class);
	}

	protected function readCloudMemberId(): string
	{
		$memberId = \CBitrix24::getMemberId();

		return is_string($memberId) ? $memberId : '';
	}

	/**
	 * Asked for the portal as a whole: the identity does not depend on who is behind the request.
	 */
	protected function isBoxFlagEnabled(): bool
	{
		return class_exists(BoxPortalMemberId::class)
			&& Feature::isEnabled(BoxPortalMemberId::class, new Context());
	}

	protected function readBoxMemberId(): string
	{
		return Application::getInstance()->getLicense()->getPublicHashKey();
	}
}
