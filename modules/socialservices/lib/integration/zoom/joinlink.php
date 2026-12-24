<?php

namespace Bitrix\SocialServices\Integration\Zoom;

use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Security\Random;

final class JoinLink
{
	public const JOIN_ACTION = 'crm.api.zoomUser.registerJoinMeeting';
	public const CODE_LENGTH = 23;
	public const MAX_ATTEMPTS = 3;
	public const NEW_CODE_PATTERN = '/^~[A-Za-z0-9]{23}$/D';
	public const LEGACY_PATH_PATTERN = '#^/~[A-Za-z0-9]{5}$#D';

	private JoinToken $token;
	private \Closure $isCodeTaken;
	private \Closure $addShortUri;

	public function __construct(?JoinToken $token = null, ?\Closure $isCodeTaken = null, ?\Closure $addShortUri = null)
	{
		$this->token = $token ?? new JoinToken();
		$this->isCodeTaken = $isCodeTaken ?? static fn(string $code): bool => \CBXShortUri::GetUri($code) !== null;
		$this->addShortUri = $addShortUri ?? static fn(array $fields): int|false => \CBXShortUri::Add($fields);
	}

	public function generateCode(): ?string
	{
		for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++)
		{
			$code = '~' . Random::getString(self::CODE_LENGTH, true);
			if (!($this->isCodeTaken)($code))
			{
				return $code;
			}
		}

		return null;
	}

	public function buildJoinUri(int $conferenceId, string $linkCode): string
	{
		return UrlManager::getInstance()->create(
			self::JOIN_ACTION,
			[
				'conferenceId' => $conferenceId,
				'linkCode' => $linkCode,
				'joinToken' => $this->token->create($conferenceId, $linkCode),
			]
		)->getUri();
	}

	public function register(int $conferenceId): ?string
	{
		try
		{
			$code = $this->generateCode();
			if ($code === null)
			{
				return null;
			}

			$addResult = ($this->addShortUri)([
				'URI' => $this->buildJoinUri($conferenceId, $code),
				'SHORT_URI' => $code,
				'STATUS' => 301,
			]);
			if ($addResult === false)
			{
				return null;
			}

			return '/' . $code;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public static function isLegacyShortLink(?string $shortLink): bool
	{
		$path = self::getPath($shortLink);

		return $path !== null && preg_match(self::LEGACY_PATH_PATTERN, $path) === 1;
	}

	public static function extractCode(?string $shortLink): ?string
	{
		$path = self::getPath($shortLink);
		if ($path === null || !str_starts_with($path, '/'))
		{
			return null;
		}

		$code = mb_substr($path, 1);

		return $code === '' ? null : $code;
	}

	private static function getPath(?string $shortLink): ?string
	{
		if ($shortLink === null || $shortLink === '')
		{
			return null;
		}

		$path = parse_url($shortLink, PHP_URL_PATH);

		return is_string($path) && $path !== '' ? $path : null;
	}
}
