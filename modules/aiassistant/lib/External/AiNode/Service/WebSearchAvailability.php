<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Service\Capability\SkillsResolver;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class WebSearchAvailability
{
	public const ERROR_DISABLED_BY_ADMIN = 'disabled_by_admin';
	public const ERROR_LIMIT_EXCEEDED = 'limit_exceeded';

	public function __construct(
		private readonly Feature $feature,
		private readonly SkillsResolver $skillsResolver,
		private readonly bool $aiTuningEnabled,
		private readonly string $region,
		private readonly bool $marketplaceSubscriptionAvailable,
	)
	{
	}

	public function check(): Result
	{
		if (!$this->feature->isWebSearchEnabled())
		{
			return $this->makeErrorResult(
				self::ERROR_DISABLED_BY_ADMIN,
				'Web search is disabled by administrator',
			);
		}

		if (!$this->feature->isBitrixGptV2Available('copilot_force_search_available', 'im'))
		{
			return $this->makeErrorResult(
				self::ERROR_LIMIT_EXCEEDED,
				'Web search is not available on the current plan',
			);
		}

		if (!$this->aiTuningEnabled)
		{
			return $this->makeErrorResult(
				self::ERROR_DISABLED_BY_ADMIN,
				'Web search is disabled in AI settings',
			);
		}

		$skills = $this->skillsResolver->resolve();
		if (!SkillsResolver::hasSkill($skills, 'web-search'))
		{
			return $this->makeErrorResult(
				self::ERROR_DISABLED_BY_ADMIN,
				'Web search skill is disabled',
			);
		}

		if (!$this->isMarketplaceSubscriptionAvailable())
		{
			return $this->makeErrorResult(
				self::ERROR_LIMIT_EXCEEDED,
				'BitrixGPT + Marketplace subscription is required for web search',
			);
		}

		return (new Result())->setData([
			'skills' => $skills,
		]);
	}

	private function isMarketplaceSubscriptionAvailable(): bool
	{
		if (!in_array($this->region, ['ru', 'by'], true))
		{
			return true;
		}

		return $this->marketplaceSubscriptionAvailable;
	}

	private function makeErrorResult(string $code, string $message): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}
}
