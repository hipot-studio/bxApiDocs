<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\Facade\User;
use Bitrix\Main\SiteTable;

class LanguageDirectiveBuilder
{
	private const LANGUAGE_CODE_MAP = [
		'br' => 'pt-BR',
		'kz' => 'kk',
		'la' => 'es',
		'sc' => 'zh-CN',
		'tc' => 'zh-TW',
		'ua' => 'uk',
		'vn' => 'vi',
	];
	private const TPL_TEXT = 'Always respond in the portal language (BCP 47 language tag: {code}), '
		. 'regardless of the language of the user\'s message. '
		. 'The language the user writes in is NOT a language request. '
		. 'Switch to another language only if the user explicitly asks for it in words (e.g. "answer in French").';
	private const TPL_JSON = 'Use the portal language (BCP 47 language tag: {code}) for all '
		. 'human-readable text values in the response, '
		. 'regardless of the language of the user\'s message. '
		. 'The language the user writes in is NOT a language request. '
		. 'Do not translate JSON keys, enum values, or identifiers. '
		. 'Use another language for human-readable values only if the user explicitly asks for it in words.';

	public function build(int $userId, string $responseType): ?string
	{
		return $this->buildForLanguageCode($this->resolveLanguageCode($userId), $responseType);
	}

	public function buildForLanguageCode(?string $languageCode, string $responseType): ?string
	{
		if ($languageCode === null || !$this->isValidStandardLanguageCode($languageCode))
		{
			return null;
		}

		$template = $responseType === 'json' ? self::TPL_JSON : self::TPL_TEXT;

		return str_replace('{code}', $languageCode, $template);
	}

	public function resolveLanguageCode(int $userId): ?string
	{
		$userLanguageCode = $this->explicitUserLanguageCode($userId);
		if ($userLanguageCode !== null)
		{
			$normalizedUserLanguageCode = $this->normalizeLanguageCode($userLanguageCode);
			if ($normalizedUserLanguageCode !== null)
			{
				return $normalizedUserLanguageCode;
			}
		}

		return $this->normalizeLanguageCode($this->portalLanguageCode());
	}

	private function normalizeLanguageCode(string $code): ?string
	{
		if (!$this->isValidLanguageCode($code))
		{
			return null;
		}

		$normalizedCode = self::LANGUAGE_CODE_MAP[$code] ?? $code;

		return $this->isValidStandardLanguageCode($normalizedCode) ? $normalizedCode : null;
	}

	private function isValidLanguageCode(string $code): bool
	{
		return (bool)preg_match('/^[a-z0-9]{2,3}$/', $code);
	}

	private function isValidStandardLanguageCode(string $code): bool
	{
		return (bool)preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/', $code);
	}

	protected function explicitUserLanguageCode(int $userId): ?string
	{
		return User::getExplicitLanguageId($userId);
	}

	protected function portalLanguageCode(): string
	{
		return SiteTable::getDefaultLanguageId() ?? (defined('LANGUAGE_ID') ? (string)LANGUAGE_ID : '');
	}
}
