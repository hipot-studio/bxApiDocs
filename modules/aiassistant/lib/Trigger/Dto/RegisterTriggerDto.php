<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Dto;

use Bitrix\AiAssistant\Trigger\Action\BaseAction;
use Bitrix\AiAssistant\Trigger\Enum\RestartRuleEnum;
use Bitrix\AiAssistant\Trigger\Enum\UrlMatchTypeEnum;
use Bitrix\Main\SystemException;

class RegisterTriggerDto
{
	private const CODE_ALL_USER = 'UA';
	private const CODE_PATTERN = '/^[a-z][a-z0-9.-]{1,99}$/';

	public function __construct(
		public readonly string $code,
		public readonly array $modulesForStart,
		public readonly string $className,
		public readonly string $moduleName,
		public readonly array $accessCodes = [self::CODE_ALL_USER],
		public readonly int $priority = 500,
		public readonly bool $enableUserLock = true,
		public readonly int $userLockTime = 60 * 10,
		public readonly bool $enableConcurrencyLock = false,
		public readonly int $concurrencyLockTime = 60 * 10,
		public readonly ?RestartRuleEnum $restartRule = null,
		public readonly int $restartTimeValue = 1,
		public readonly int $isActive = 1,
		public readonly UrlMatchTypeEnum $urlMatchType = UrlMatchTypeEnum::DoNotCompare,
	)
	{
		if (!preg_match(self::CODE_PATTERN, $this->code))
		{
			throw new \InvalidArgumentException(
				'RegisterTriggerDto: code must match ' . self::CODE_PATTERN
			);
		}

		if (!class_exists($className))
		{
			throw new SystemException('Not class');
		}

		if (!is_subclass_of($className, BaseAction::class))
		{
			throw new SystemException('Class is not a subclass of ' . BaseAction::class);
		}

		if ($urlMatchType !== UrlMatchTypeEnum::DoNotCompare)
		{
			foreach ($modulesForStart as $moduleData)
			{
				if (!empty($moduleData->url))
				{
					return;
				}
			}

			throw new SystemException(
				"For UrlMatchTypeEnum ({$urlMatchType->value}) at least one item in modulesForStart list must have an url"
			);
		}
	}
}
