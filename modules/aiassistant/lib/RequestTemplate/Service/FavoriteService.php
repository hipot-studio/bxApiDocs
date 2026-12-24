<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\AiAssistant\RequestTemplate\Enum\ErrorCode;
use Bitrix\AiAssistant\RequestTemplate\Repository\FavoriteRepository;
use Bitrix\AiAssistant\RequestTemplate\Repository\TemplateRepository;
use Bitrix\Main\Result;

/**
 * The marking of a record as a favorite.
 *
 * The answer repeats the state the record ends in rather than the state it moved to, so a client
 * that pressed the button twice, or lost the first answer, ends up showing what is stored.
 *
 * A record the user cannot see is refused as ITEM_NOT_FOUND: the mark is kept by key, and without
 * the check a key guessed by hand would leave a row behind a record of somebody else.
 */
final class FavoriteService
{
	private readonly TemplateRepository $templates;
	private readonly FavoriteRepository $favorites;
	private readonly LanguageResolver $languageResolver;

	public function __construct(
		?TemplateRepository $templates = null,
		?FavoriteRepository $favorites = null,
		?LanguageResolver $languageResolver = null,
	)
	{
		$this->templates = $templates ?? new TemplateRepository();
		$this->favorites = $favorites ?? new FavoriteRepository();
		$this->languageResolver = $languageResolver ?? new LanguageResolver();
	}

	public function toggle(int $userId, string $id, bool $isFavorite): Result
	{
		$result = new Result();
		if ($userId < 1)
		{
			return $result->addError(ErrorCode::AccessDenied->toError());
		}

		$languages = $this->languageResolver->resolve();
		if ($this->templates->findByKey($userId, $id, $languages) === null)
		{
			return $result->addError(ErrorCode::ItemNotFound->toError());
		}

		$saved = $this->favorites->set($userId, $id, $isFavorite);
		if (!$saved->isSuccess())
		{
			return $saved;
		}

		return $result->setData(['id' => $id, 'isFavorite' => $isFavorite]);
	}
}
