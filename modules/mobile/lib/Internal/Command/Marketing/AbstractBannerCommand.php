<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Command\Marketing;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\AbstractBannerCodeHandler;
use Bitrix\Mobile\Public\Features\BannerSlotFeature;

/**
 * A command about one banner of a user. It is let through only for a known user and a code a manifest
 * declares; while the placement banners are switched off it answers with the day of the portal and does
 * nothing at all, not even a read of the manifests.
 *
 * The rules are a gate and not a validate(): a failed validate() of the base throws, while the client has
 * to get a refusal back as a Result with a stable code, as with the dismiss command.
 */
abstract class AbstractBannerCommand extends AbstractCommand
{
	public const ERROR_INVALID_USER = 'MARKETING_INVALID_USER';
	public const ERROR_UNKNOWN_BANNER = 'MARKETING_UNKNOWN_BANNER';
	public const ERROR_WRITE_FAILED = 'MARKETING_BANNER_WRITE_FAILED';

	public function __construct(
		public readonly int $userId,
		public readonly string $code,
	)
	{
	}

	abstract protected function getHandler(): AbstractBannerCodeHandler;

	/**
	 * Why the banner may not be written by this command, null when it may.
	 */
	protected function refuse(BannerDefinition $banner): ?Error
	{
		return null;
	}

	protected function beforeRun(): ?Result
	{
		if (Feature::isDisabled(BannerSlotFeature::class))
		{
			return (new Result())->setData($this->getHandler()->getDayInfo());
		}

		if ($this->userId <= 0)
		{
			return (new Result())->addError(new Error('The user is unknown.', self::ERROR_INVALID_USER));
		}

		$banner = $this->getHandler()->findBanner($this->code);
		if ($banner === null)
		{
			return (new Result())->addError(new Error('The banner is unknown.', self::ERROR_UNKNOWN_BANNER));
		}

		$refusal = $this->refuse($banner);

		return $refusal === null ? null : (new Result())->addError($refusal);
	}
}
