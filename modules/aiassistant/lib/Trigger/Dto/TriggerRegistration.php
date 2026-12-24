<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Dto;

use Bitrix\AiAssistant\Trigger\Action\BaseAction;
use Bitrix\AiAssistant\Trigger\Enum\RestartRuleEnum;
use Bitrix\AiAssistant\Trigger\Enum\UrlMatchTypeEnum;

final class TriggerRegistration
{
	public function __construct(
		public readonly string $className,
		public readonly string $moduleName,
		/** @var ModuleTriggerDto[] */
		public readonly array $modulesForStart,
		public readonly array $accessCodes = ['UA'],
		public readonly int $priority = 500,
		public readonly bool $enableUserLock = true,
		public readonly int $userLockTime = 600,
		public readonly bool $enableConcurrencyLock = false,
		public readonly int $concurrencyLockTime = 600,
		public readonly ?RestartRuleEnum $restartRule = null,
		public readonly int $restartTimeValue = 1,
		public readonly int $isActive = 1,
		public readonly UrlMatchTypeEnum $urlMatchType = UrlMatchTypeEnum::DoNotCompare,
	)
	{
		if (!class_exists($this->className))
		{
			throw new \InvalidArgumentException(
				"TriggerRegistration: class '{$this->className}' does not exist"
			);
		}

		if (!is_subclass_of($this->className, BaseAction::class))
		{
			throw new \InvalidArgumentException(
				"TriggerRegistration: class '{$this->className}' must extend " . BaseAction::class
			);
		}
	}

	public function toRegisterDto(): RegisterTriggerDto
	{
		return new RegisterTriggerDto(
			code: $this->className::getCode(),
			modulesForStart: $this->modulesForStart,
			className: $this->className,
			moduleName: $this->moduleName,
			accessCodes: $this->accessCodes,
			priority: $this->priority,
			enableUserLock: $this->enableUserLock,
			userLockTime: $this->userLockTime,
			enableConcurrencyLock: $this->enableConcurrencyLock,
			concurrencyLockTime: $this->concurrencyLockTime,
			restartRule: $this->restartRule,
			restartTimeValue: $this->restartTimeValue,
			isActive: $this->isActive,
			urlMatchType: $this->urlMatchType,
		);
	}
}
