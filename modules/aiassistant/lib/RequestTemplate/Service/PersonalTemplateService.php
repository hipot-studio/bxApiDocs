<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\AiAssistant\RequestTemplate\Enum\ErrorCode;
use Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateFavoriteTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTextTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateUsageTable;
use Bitrix\AiAssistant\RequestTemplate\Repository\FavoriteRepository;
use Bitrix\AiAssistant\RequestTemplate\Repository\TemplateRepository;
use Bitrix\AiAssistant\RequestTemplate\Repository\Transaction;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UuidGenerator;

/**
 * The records a user writes: creating, editing and deleting one.
 *
 * Editing and deleting are stricter than reading. Where the catalog asks the visibility scope
 * whether a record may be shown, these two ask whether it belongs to the caller: TYPE personal and
 * OWNER_ID of the user, and anything else is ITEM_NOT_FOUND rather than a refusal naming a record
 * the user is not supposed to know of. A system record is changed by the loading of the set alone.
 *
 * A record and its text are written in one transaction: a failed second step must not leave a
 * record without a text, or a new text under an old version.
 */
final class PersonalTemplateService
{
	/** Not published to the client: a user meets it once and the number is of no use to them. */
	public const PERSONAL_LIMIT = 100;

	/** No owner in the key: the launch triple travels in a message everyone in the chat sees. */
	private const KEY_PREFIX = 'p_';

	private readonly TemplateValidator $validator;
	private readonly TemplateRepository $templates;
	private readonly FavoriteRepository $favorites;
	private readonly LanguageResolver $languageResolver;
	private readonly VersionPolicy $versionPolicy;
	private readonly CatalogPresenter $presenter;

	public function __construct(
		?TemplateValidator $validator = null,
		?TemplateRepository $templates = null,
		?FavoriteRepository $favorites = null,
		?LanguageResolver $languageResolver = null,
		?VersionPolicy $versionPolicy = null,
		?CatalogPresenter $presenter = null,
	)
	{
		$this->validator = $validator ?? new TemplateValidator();
		$this->templates = $templates ?? new TemplateRepository();
		$this->favorites = $favorites ?? new FavoriteRepository();
		$this->languageResolver = $languageResolver ?? new LanguageResolver();
		$this->versionPolicy = $versionPolicy ?? new VersionPolicy();
		$this->presenter = $presenter ?? new CatalogPresenter();
	}

	public function create(int $userId, string $title, string $instruction): Result
	{
		$validated = $this->validator->validate($title, $instruction);
		if (!$validated->isSuccess())
		{
			return $validated;
		}

		$result = new Result();
		if ($userId < 1)
		{
			return $result->addError(ErrorCode::AccessDenied->toError());
		}

		if ($this->countOwn($userId) >= self::PERSONAL_LIMIT)
		{
			return $result->addError(ErrorCode::PersonalLimitReached->toError());
		}

		$language = $this->inputLanguage();
		$key = $this->generateKey();

		$written = Transaction::run(function () use ($userId, $key, $language, $title, $instruction): Result {
			$added = RequestTemplateTable::add([
				'TEMPLATE_KEY' => $key,
				'TYPE' => TemplateType::Personal->value,
				'OWNER_ID' => $userId,
				'VERSION' => VersionPolicy::INITIAL_VERSION,
				'INSTRUCTION_HASH' => $this->versionPolicy->hash([$language => $instruction]),
				'IS_ACTIVE' => true,
				'DATE_CREATE' => new DateTime(),
			]);
			if (!$added->isSuccess())
			{
				return $added;
			}

			return RequestTemplateTextTable::add([
				'TEMPLATE_ID' => (int)$added->getId(),
				'LANGUAGE_ID' => $language,
				'TITLE' => $title,
				'INSTRUCTION' => $instruction,
			]);
		});
		if (!$written->isSuccess())
		{
			return $written;
		}

		return $this->view($userId, $key);
	}

	public function update(int $userId, string $id, string $title, string $instruction): Result
	{
		$validated = $this->validator->validate($title, $instruction);
		if (!$validated->isSuccess())
		{
			return $validated;
		}

		// Read under the lock: two edits of one record must not both grow the version from the same value.
		$written = Transaction::run(function () use ($userId, $id, $title, $instruction): Result {
			$record = $this->lockOwn($userId, $id);
			if ($record === null)
			{
				return (new Result())->addError(ErrorCode::ItemNotFound->toError());
			}

			$templateId = (int)$record['ID'];
			$text = $this->findText($templateId);
			$language = $text === null ? $this->inputLanguage() : (string)$text['LANGUAGE_ID'];

			$saved = $text === null
				? RequestTemplateTextTable::add([
					'TEMPLATE_ID' => $templateId,
					'LANGUAGE_ID' => $language,
					'TITLE' => $title,
					'INSTRUCTION' => $instruction,
				])
				: RequestTemplateTextTable::update((int)$text['ID'], [
					'TITLE' => $title,
					'INSTRUCTION' => $instruction,
				])
			;
			if (!$saved->isSuccess())
			{
				return $saved;
			}

			$hash = $this->versionPolicy->hash([$language => $instruction]);

			return RequestTemplateTable::update($templateId, [
				'VERSION' => $this->versionPolicy->nextVersion(
					(int)$record['VERSION'],
					$record['INSTRUCTION_HASH'] === null ? null : (string)$record['INSTRUCTION_HASH'],
					$hash,
				),
				'INSTRUCTION_HASH' => $hash,
				'DATE_MODIFY' => new DateTime(),
			]);
		});
		if (!$written->isSuccess())
		{
			return $written;
		}

		return $this->view($userId, $id);
	}

	public function delete(int $userId, string $id): Result
	{
		$result = new Result();
		$record = $this->findOwn($userId, $id);
		if ($record === null)
		{
			return $result->addError(ErrorCode::ItemNotFound->toError());
		}

		$deleted = Transaction::run(static function () use ($record, $id, $userId): Result {
			RequestTemplateTextTable::deleteByFilter(['=TEMPLATE_ID' => (int)$record['ID']]);

			$deleted = RequestTemplateTable::delete((int)$record['ID']);
			if (!$deleted->isSuccess())
			{
				return $deleted;
			}

			// The states are kept by the key, and after the record nothing is going to answer by it.
			// Only the owner sees a personal record, so only the owner has states by its key.
			RequestTemplateFavoriteTable::deleteByFilter(['=USER_ID' => $userId, '=TEMPLATE_KEY' => $id]);
			RequestTemplateUsageTable::deleteByFilter(['=USER_ID' => $userId, '=TEMPLATE_KEY' => $id]);

			return $deleted;
		});
		if (!$deleted->isSuccess())
		{
			return $deleted;
		}

		return $result->setData(['id' => $id]);
	}

	/** The record as the client is going to see it, read back the way every other path reads it. */
	private function view(int $userId, string $key): Result
	{
		$result = new Result();
		$template = $this->templates->findByKey($userId, $key, $this->languageResolver->resolve());
		if ($template === null)
		{
			return $result->addError(ErrorCode::ItemNotFound->toError());
		}

		$isFavorite = in_array($key, $this->favorites->getKeys($userId), true);

		return $result->setData($this->presenter->full($template, $isFavorite));
	}

	/**
	 * The language the record is written in. It is stored beside the text and, on output, is not
	 * applied to a personal record (PRD D-017): the text is shown whatever the interface is.
	 */
	private function inputLanguage(): string
	{
		return $this->languageResolver->resolve()[0];
	}

	private function generateKey(): string
	{
		return self::KEY_PREFIX . str_replace('-', '', UuidGenerator::generateV4());
	}

	private function countOwn(int $userId): int
	{
		return (int)RequestTemplateTable::getCount([
			'=TYPE' => TemplateType::Personal->value,
			'=OWNER_ID' => $userId,
		]);
	}

	/** @return array<string, mixed>|null */
	private function findOwn(int $userId, string $key): ?array
	{
		if ($userId < 1 || $key === '')
		{
			return null;
		}

		$row = $this->ownQuery($userId, $key)->fetch();

		return $row === false ? null : $row;
	}

	/**
	 * The same record through a locking read. The ORM has no clause for the lock, so the clause
	 * is appended, as UsageRepository does for a counter row.
	 *
	 * @return array<string, mixed>|null
	 */
	private function lockOwn(int $userId, string $key): ?array
	{
		if ($userId < 1 || $key === '')
		{
			return null;
		}

		$sql = $this->ownQuery($userId, $key)->getQuery();
		$row = Application::getConnection()->query($sql . ' FOR UPDATE')->fetch();

		return is_array($row) ? array_change_key_case($row, CASE_UPPER) : null;
	}

	private function ownQuery(int $userId, string $key): Query
	{
		return RequestTemplateTable::query()
			->setSelect(['ID', 'VERSION', 'INSTRUCTION_HASH'])
			->where('TEMPLATE_KEY', $key)
			->where('TYPE', TemplateType::Personal->value)
			->where('OWNER_ID', $userId)
		;
	}

	/** @return array<string, mixed>|null */
	private function findText(int $templateId): ?array
	{
		$row = RequestTemplateTextTable::query()
			->setSelect(['ID', 'LANGUAGE_ID'])
			->where('TEMPLATE_ID', $templateId)
			->setOrder(['ID' => 'ASC'])
			->fetch()
		;

		return $row === false ? null : $row;
	}
}
