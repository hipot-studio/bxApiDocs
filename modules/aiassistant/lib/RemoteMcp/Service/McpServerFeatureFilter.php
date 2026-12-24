<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpServerInternalCode;
use Bitrix\Main\ORM\Query\Query;

class McpServerFeatureFilter
{
	private const CACHE_CONTEXT_ENABLED = 'enabled';
	private const CACHE_CONTEXT_DISABLED = 'disabled';

	public function applyToQuery(Query $query): void
	{
		$excludedInternalCodes = $this->getExcludedInternalCodes();
		if (!empty($excludedInternalCodes))
		{
			$query->where(
				Query::filter()
					->logic('or')
					->whereNotIn('INTERNAL_CODE', $excludedInternalCodes)
					->whereNull('INTERNAL_CODE')
			);
		}

		if ($this->isBasic1cExcluded())
		{
			$query->where(
				Query::filter()
					->logic('or')
					->whereNot('AUTH_TYPE', McpAuthType::Basic1c->value)
					->whereNull('AUTH_TYPE')
			);
		}
	}

	/**
	 * The same rule as applyToQuery(), for a server row already at hand. A caller that resolved the
	 * row by its primary key never went through the query and would otherwise ignore the product
	 * switches; both sides read the rule from the same place so they cannot drift apart.
	 */
	public function isAllowed(McpServerDto $server): bool
	{
		if ($server->internalCode !== null && in_array($server->internalCode, $this->getExcludedInternalCodes(), true))
		{
			return false;
		}

		return !($this->isBasic1cExcluded() && $server->authType === McpAuthType::Basic1c);
	}

	/**
	 * @return string[]
	 */
	private function getExcludedInternalCodes(): array
	{
		$feature = Feature::getInstance();

		$excludedInternalCodes = [];
		if (!$feature->isGdriveMcpServersEnabled())
		{
			$excludedInternalCodes[] = McpServerInternalCode::BitrixGdrive->value;
		}
		if (!$feature->isGmailMcpServerEnabled())
		{
			$excludedInternalCodes[] = McpServerInternalCode::BitrixGmail->value;
		}
		if (!$feature->isSmartwayMcpServerEnabled())
		{
			$excludedInternalCodes[] = McpServerInternalCode::BitrixSmartway->value;
		}

		return $excludedInternalCodes;
	}

	private function isBasic1cExcluded(): bool
	{
		return !Feature::getInstance()->is1cMcpServerEnabled();
	}

	public function getCacheContextId(): string
	{
		$feature = Feature::getInstance();

		return implode('_', [
			McpServerInternalCode::BitrixGdrive->value,
			$feature->isGdriveMcpServersEnabled() ? self::CACHE_CONTEXT_ENABLED : self::CACHE_CONTEXT_DISABLED,
			McpServerInternalCode::BitrixGmail->value,
			$feature->isGmailMcpServerEnabled() ? self::CACHE_CONTEXT_ENABLED : self::CACHE_CONTEXT_DISABLED,
			McpServerInternalCode::Bitrix1c->value,
			$feature->is1cMcpServerEnabled() ? self::CACHE_CONTEXT_ENABLED : self::CACHE_CONTEXT_DISABLED,
			McpServerInternalCode::BitrixSmartway->value,
			$feature->isSmartwayMcpServerEnabled() ? self::CACHE_CONTEXT_ENABLED : self::CACHE_CONTEXT_DISABLED,
		]);
	}
}
