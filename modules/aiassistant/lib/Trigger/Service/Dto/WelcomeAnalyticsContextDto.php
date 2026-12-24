<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Dto;

use Bitrix\Main\Web\Uri;

final class WelcomeAnalyticsContextDto
{
	public const PLATFORM_WEB = 'web';
	public const PLATFORM_MOBILE = 'mobile';
	public const CHAT_TYPE_GENERAL = 'general';
	public const CHAT_TYPE_RIGHT = 'right';

	private const SECTION_UNKNOWN = 'unknown';
	private const TOGGLE_OFF = 'off';
	private const ALLOWED_SECTIONS = [
		'crm',
		'tasks',
		'calendar',
		'marketplace',
		'workgroups',
		'bizproc',
		'mail',
		'sign',
	];

	private function __construct(
		public readonly string $section,
		public readonly string $platform,
		public readonly string $chatType,
		public readonly string $mcp = self::TOGGLE_OFF,
		public readonly string $reasoning = self::TOGGLE_OFF,
		public readonly string $webSearch = self::TOGGLE_OFF,
		public readonly string $agentMode = self::TOGGLE_OFF,
		public readonly string $mcpServer = '',
		public readonly string $roleMode = self::TOGGLE_OFF,
	)
	{
	}

	public static function fromActivationUrl(string $url): self
	{
		$segments = self::getPathSegments($url);
		$isMobile = ($segments[0] ?? null) === 'mobile';
		$platform = $isMobile ? self::PLATFORM_MOBILE : self::PLATFORM_WEB;

		return new self(
			section: $isMobile ? self::SECTION_UNKNOWN : self::findSection($segments),
			platform: $platform,
			chatType: self::getDefaultChatType($platform),
		);
	}

	public static function fromCommandData(array $commandData, string $actualPlatform): self
	{
		$platform = self::normalizePlatform($actualPlatform);
		$context = is_array($commandData['context'] ?? null) ? $commandData['context'] : [];

		return new self(
			section: self::normalizeSection($commandData['section'] ?? null),
			platform: $platform,
			chatType: self::normalizeChatType($context['chatType'] ?? null, $platform),
		);
	}

	/** @return array<string, string> */
	public function toCommandContext(): array
	{
		return [
			'mcp' => $this->mcp,
			'reasoning' => $this->reasoning,
			'webSearch' => $this->webSearch,
			'agentMode' => $this->agentMode,
			'mcpServer' => $this->mcpServer,
			'roleMode' => $this->roleMode,
			'chatType' => $this->chatType,
			'platform' => $this->platform,
		];
	}

	/** @return array<string, string> */
	public function toAnalyticsContext(): array
	{
		return [
			'mcp' => $this->mcp,
			'reasoning' => $this->reasoning,
			'web_search' => $this->webSearch,
			'agent_mode' => $this->agentMode,
			'mcp_server' => $this->mcpServer,
			'role_mode' => $this->roleMode,
			'chat_type' => $this->chatType,
			'platform' => $this->platform,
		];
	}

	/** @return string[] */
	private static function getPathSegments(string $url): array
	{
		try
		{
			$path = (new Uri($url))->getPath();
		}
		catch (\Throwable)
		{
			return [];
		}

		return array_values(array_filter(
			explode('/', strtolower($path)),
			static fn(string $segment): bool => $segment !== '',
		));
	}

	/** @param string[] $segments */
	private static function findSection(array $segments): string
	{
		foreach ($segments as $segment)
		{
			if (in_array($segment, self::ALLOWED_SECTIONS, true))
			{
				return $segment;
			}
		}

		return self::SECTION_UNKNOWN;
	}

	private static function normalizeSection(mixed $section): string
	{
		if (!is_string($section))
		{
			return self::SECTION_UNKNOWN;
		}

		$section = strtolower(trim($section));

		return in_array($section, self::ALLOWED_SECTIONS, true) ? $section : self::SECTION_UNKNOWN;
	}

	private static function normalizePlatform(string $platform): string
	{
		return $platform === self::PLATFORM_MOBILE ? self::PLATFORM_MOBILE : self::PLATFORM_WEB;
	}

	private static function normalizeChatType(mixed $chatType, string $platform): string
	{
		return in_array($chatType, [self::CHAT_TYPE_GENERAL, self::CHAT_TYPE_RIGHT], true)
			? $chatType
			: self::getDefaultChatType($platform)
		;
	}

	private static function getDefaultChatType(string $platform): string
	{
		return $platform === self::PLATFORM_MOBILE ? self::CHAT_TYPE_GENERAL : self::CHAT_TYPE_RIGHT;
	}
}
