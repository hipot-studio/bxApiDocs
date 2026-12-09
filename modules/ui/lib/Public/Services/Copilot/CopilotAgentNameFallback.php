<?php

declare(strict_types=1);

namespace Bitrix\UI\Public\Services\Copilot;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\Config\Feature\CopilotAgentRenamingByFlag;
use Bitrix\UI\Config\Feature\CopilotAgentRenamingKzFlag;
use Bitrix\UI\Config\Feature\CopilotAgentRenamingRuFlag;
use Bitrix\UI\Config\Feature\CopilotAgentRenamingUzFlag;
use Bitrix\UI\Public\Enum\Copilot\CopilotAgentName;

final class CopilotAgentNameFallback
{
	private const RENAMING_FLAGS = [
		'ru' => CopilotAgentRenamingRuFlag::class,
		'by' => CopilotAgentRenamingByFlag::class,
		'kz' => CopilotAgentRenamingKzFlag::class,
		'uz' => CopilotAgentRenamingUzFlag::class,
	];

	public static function getRenamingFlag(string $region): ?string
	{
		return self::RENAMING_FLAGS[strtolower($region)] ?? null;
	}

	public static function isAgentRenamed(string $region): bool
	{
		$flag = self::getRenamingFlag($region);

		return $flag !== null && class_exists($flag) && Feature::isEnabled($flag, new Feature\Context());
	}

	public static function getAgentName(string $region): string
	{
		return self::getName($region, false);
	}

	public static function getAgentShortName(string $region): string
	{
		return self::getName($region, true);
	}

	public static function getCopilotName(string $region): string
	{
		return self::getRenamingFlag($region) !== null ? 'BitrixGPT' : 'CoPilot';
	}

	public static function getRenamedAgentName(): string
	{
		$language = Loc::getCurrentLang() === 'ru' ? 'ru' : 'en';

		return Loc::getMessage('UI_COPILOT_AGENT_COWORK_CODE', null, $language)
			?? CopilotAgentName::COWORK_CODE->value
		;
	}

	/** @return list<string> */
	public static function getRenamedAgentSearchAliases(): array
	{
		$aliases = [
			Loc::getMessage('UI_COPILOT_AGENT_SEARCH_ALIAS', null, 'ru'),
			Loc::getMessage('UI_COPILOT_AGENT_SEARCH_ALIAS', null, 'en'),
		];

		return array_values(array_filter($aliases));
	}

	private static function getName(string $region, bool $short): string
	{
		if (self::isAgentRenamed($region))
		{
			return self::getRenamedAgentName();
		}

		$isCis = self::getRenamingFlag($region) !== null;
		if ($short)
		{
			return $isCis ? 'BitrixGPT' : 'CoPilot';
		}

		return $isCis ? 'BitrixGPT Agent' : 'CoPilot Agent';
	}
}
