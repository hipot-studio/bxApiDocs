<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Dto;

use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Enum\RestartRuleEnum;
use Bitrix\AiAssistant\Trigger\Enum\UrlMatchTypeEnum;
use Bitrix\Main\Type\DateTime;

class TriggerInitDto
{
	protected ?int $concurrencyLockTime = null;
	protected ?int $restartTimeValue  = null;
	protected ?RestartRuleEnum $restartRuleEnum  = null;
	protected ?UrlMatchTypeEnum $urlMatchTypeEnum = null;
	protected bool $shouldStart = true;
	protected bool $welcomeRun = false;
	protected int $priority = 0;

	public function __construct(
		public readonly int $triggerId,
		public readonly string $classAction,
		public readonly string $moduleName,
		public readonly int $userId,
		public readonly int $status
	)
	{
	}

	public function setConcurrencyLockTime(int $time): void
	{
		$this->concurrencyLockTime = $time;
	}

	public function getConcurrencyLockTime(): ?int
	{
		return $this->concurrencyLockTime;
	}

	public function setRestartData(
		RestartRuleEnum $rule,
		int $numberOfUnitsInRuleRestart,
	): void
	{
		$this->restartRuleEnum = $rule;
		$this->restartTimeValue = $numberOfUnitsInRuleRestart;
	}

	public function getRestartRuleEnum(): ?RestartRuleEnum
	{
		return $this->restartRuleEnum;
	}

	public function shouldStart(): bool
	{
		return $this->shouldStart;
	}

	public function getRestartTimeValue(): ?int
	{
		return $this->restartTimeValue;
	}

	public function blockStart(): void
	{
		$this->shouldStart = false;
	}

	public function enableStart(): void
	{
		$this->shouldStart = true;
	}

	public function markAsWelcomeRun(): void
	{
		$this->welcomeRun = true;
	}

	public function isWelcomeRun(): bool
	{
		return $this->welcomeRun;
	}

	public function getStatusEnum(): ?ProgressStatusEnum
	{
		return ProgressStatusEnum::tryFrom($this->status);
	}

	public function getUrlMatchTypeEnum(): ?UrlMatchTypeEnum
	{
		return $this->urlMatchTypeEnum ?? null;
	}

	public function setUrlMatchType(string $urlMatchType): void
	{
		$this->urlMatchTypeEnum = UrlMatchTypeEnum::tryFrom($urlMatchType);
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): void
	{
		$this->priority = $priority;
	}

	/**
	 * @throws \Exception
	 */
	public function getTimeForRestartTrigger(int $timestampNow): ?DateTime
	{
		$ruleRestart = $this->getRestartRuleEnum();
		if ($ruleRestart === null)
		{
			return null;
		}

		$timestampNowForUser = DateTime::createFromTimestamp($timestampNow)->toUserTime()->getTimestamp();

		$dateInString = date('Y-m-d', $timestampNowForUser);
		$numberOfUnitsInRuleRestart = $this->getRestartTimeValue();

		$date =  match ($ruleRestart)
		{
			RestartRuleEnum::SecondsCount => (new \DateTime(
				date('Y-m-d H:i:s', $timestampNowForUser + $numberOfUnitsInRuleRestart))
			),

			RestartRuleEnum::NextDay => (new \DateTime($dateInString))
				->modify("+{$numberOfUnitsInRuleRestart} day"),

			RestartRuleEnum::NextWeek => (new \DateTime($dateInString))
				->modify("+" . (7 * $numberOfUnitsInRuleRestart) . " day"),

			RestartRuleEnum::NextYear =>  (new \DateTime($dateInString))
				->modify("+{$numberOfUnitsInRuleRestart} year"),

			default => null,
		};

		if ($date === null)
		{
			return null;
		}

		return DateTime::createFromTimestamp($date->getTimestamp());
	}
}
