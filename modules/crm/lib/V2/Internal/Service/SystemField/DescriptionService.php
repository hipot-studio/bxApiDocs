<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\FieldDescription;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Internal\Model\SystemField\FieldDescriptionTable;
use Bitrix\Crm\V2\Internal\Repository\SystemField\DescriptionRepositoryInterface;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ManagedCache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;

/**
 * Hands a reader the descriptions an administrator wrote for the system fields of an entity type, and
 * hands the panel of languages the same texts language by language.
 *
 * Everything is read in one batch per entity type - every pipeline and every language of it - and the
 * language of the reader is chosen on that batch, in memory. The language is not part of the key of the
 * cache on purpose: a portal working in several languages would otherwise pay a query per language, and
 * a batch cut by the language of whoever asked first would be a wrong answer for everybody else. Both
 * reads of this service work on the very same batch, so the raw one costs no extra query.
 *
 * **The text is raw.** It is returned the way it was typed, and encoding it belongs to whoever renders
 * it. The service never escapes anything, or the first new consumer would get either a doubly encoded
 * text or markup of somebody else in its page. The link "read more" travels as the code of a help
 * article and never as an address: an arbitrary url is not something a consumer may put into an href.
 *
 * A field nobody described is simply absent from an answer, and an empty text is never returned - a
 * consumer keeps the phrase of the product it already had, instead of replacing the title of a field
 * with an empty hint.
 *
 * Take the service from the service locator - one instance serves the request. The answers of the
 * request live in the memory of the process and {@see self::reset()} drops them; a write handler and
 * the purge of the settings call it, without which a description saved and read back inside one request
 * would answer with the wording it had before the save.
 *
 * Rule of use: ask once per surface and reuse the answer. A call inside a loop over the fields of a
 * card or over the rows of a list is forbidden - the methods are shaped as maps for exactly that
 * reason.
 *
 * @internal
 */
final class DescriptionService
{
	private const CACHE_TTL = 86400;
	private const CACHE_KEY_RECORDS = 'crm_system_field_description_records_';
	private const CACHE_KEY_HAS_ANY = 'crm_system_field_description_has_any_';

	/**
	 * The cached answer travels inside an envelope so that "nothing is described here" survives the
	 * round trip: {@see ManagedCache::get()} reports a miss with false, and an answer that is itself
	 * false or empty must not be read as one.
	 */
	private const CACHE_PAYLOAD_KEY = 'payload';

	/**
	 * The pair of languages a reader of any language is brought to (ALG-02, step 2). The base language
	 * of the reader comes first, the remaining one of the pair after it.
	 */
	private const BASE_LANGUAGES = ['ru', 'en'];

	/**
	 * @var array<int, array<int, array<string, array<string, array<string, mixed>>>>>
	 *      entityTypeId => categoryId => canonicalName => languageId => record
	 */
	private static array $recordsMemory = [];

	/** @var array<int, bool> entityTypeId => the entity type has at least one description */
	private static array $hasAnyMemory = [];

	private readonly DescriptionRepositoryInterface $repository;
	private readonly ?SystemFieldFeature $feature;
	private readonly ManagedCache $cache;

	public function __construct(
		?DescriptionRepositoryInterface $repository = null,
		?SystemFieldFeature $feature = null,
		?ManagedCache $cache = null,
	)
	{
		$this->repository = $repository
			?? ServiceLocator::getInstance()->get(DescriptionRepositoryInterface::class);
		$this->feature = $feature;
		$this->cache = $cache ?? Application::getInstance()->getManagedCache();
	}

	/**
	 * The description of every described field of the pipeline, in the language chosen for the reader:
	 * canonical name => the record the chain of ALG-02 picked. A field nobody described is absent, and
	 * the text of a record that is there is never empty.
	 *
	 * `null` in $categoryId asks for the level "all pipelines" itself. A pipeline described on its own
	 * is described by its own texts, and a pipeline that is not inherits that level - per field, the way
	 * the availability inherits it (ALG-01, step 2), so a pipeline describing one field keeps inheriting
	 * the rest. Within one field the pipeline replaces the level rather than adding languages to it: a
	 * mixture would show one reader the wording of the pipeline and another the wording of the level.
	 *
	 * $languageId is the language of the current context of the interface and not the language of the
	 * profile of the employee - a surface passes `Loc::getCurrentLang()`.
	 *
	 * @return array<string, FieldDescription> canonicalName => description
	 */
	public function getDescriptions(EntityType $entityType, ?int $categoryId, string $languageId): array
	{
		$descriptions = [];
		foreach ($this->getEffectiveRecords($entityType, $categoryId) as $canonicalName => $recordsByLanguage)
		{
			$chosenLanguageId = $this->chooseLanguage($recordsByLanguage, $languageId);
			if ($chosenLanguageId === null)
			{
				continue;
			}

			$descriptions[(string)$canonicalName] = $this->toDescription(
				$entityType,
				(string)$canonicalName,
				$chosenLanguageId,
				$recordsByLanguage[$chosenLanguageId],
			);
		}

		return $descriptions;
	}

	/**
	 * The descriptions in the shape the schema of a card carries them: canonical name => the value of
	 * `_hint` of the element of the field, which is what `TooltipConfigurator` reads (DTO-01).
	 *
	 * A field with no description is absent from the map instead of carrying an empty string, and that
	 * is the whole point of the shape: the text of the administrator wins over the phrase of the
	 * product, while a field they described in no language keeps the phrase the product gave it. A
	 * missing phrase is a normal state of a portal waiting for a translation, and an empty hint written
	 * over it would take the title of the field away as well.
	 *
	 * @return array<string, string> canonicalName => raw text of the hint
	 */
	public function getHints(EntityType $entityType, ?int $categoryId, string $languageId): array
	{
		$hints = [];
		foreach ($this->getDescriptions($entityType, $categoryId, $languageId) as $canonicalName => $description)
		{
			$hints[$canonicalName] = $description->text;
		}

		return $hints;
	}

	/**
	 * The texts of one field as they are stored, language by language: `[<LID> => text]`.
	 *
	 * Only the records that exist, with no chain and with no phrase of the product substituted for a
	 * language nobody filled - such a language is absent from the answer, and an empty string never
	 * appears in it because an emptied text means the removal of the record (CMD-02). The panel of
	 * languages needs the texts of the administrator as they are: a chain would show them the wording of
	 * a neighbouring language in the row of an empty one, and their next save would store it as their
	 * own.
	 *
	 * The level is exactly the one that was asked for, without the inheritance
	 * {@see self::getDescriptions()} applies: this read is what a write of the same level replaces, and
	 * an inherited text shown here would be copied down by the first save.
	 *
	 * The name is the canonical one - a surface holding a name of its own layer brings it to the
	 * canonical one through {@see FieldNameMap} first, the same way a write does.
	 *
	 * @return array<string, string> languageId => raw text
	 */
	public function getRawTextsByLanguage(EntityType $entityType, ?int $categoryId, string $canonicalName): array
	{
		$categoryRecords = $this->getRecords($entityType)[$this->resolveCategoryId($categoryId)] ?? [];

		$texts = [];
		foreach ($categoryRecords[$canonicalName] ?? [] as $languageId => $record)
		{
			$texts[(string)$languageId] = (string)$record['text'];
		}

		return $texts;
	}

	/**
	 * The languages every described field of the level already carries a text in: canonical name =>
	 * language ids. A field nobody described is absent, and an empty text never appears in the answer
	 * for the same reason it never appears above - an emptied text is the removal of the record (CMD-02).
	 *
	 * This is the read the form of the settings counts "filled in N languages out of M" by, and it is
	 * shaped as the whole batch on purpose: the form asks about every field of a card at once, and a
	 * question per field would walk the batch - and the switch of the feature behind it - once per field.
	 *
	 * The level is the one that was asked for, with no inheritance, exactly as
	 * {@see self::getRawTextsByLanguage()} reads it: the count belongs to the texts a write of that level
	 * replaces.
	 *
	 * @return array<string, list<string>> canonicalName => languageIds
	 */
	public function getFilledLanguageIds(EntityType $entityType, ?int $categoryId): array
	{
		$categoryRecords = $this->getRecords($entityType)[$this->resolveCategoryId($categoryId)] ?? [];

		$languageIds = [];
		foreach ($categoryRecords as $canonicalName => $recordsByLanguage)
		{
			$languageIds[(string)$canonicalName] = array_map('strval', array_keys($recordsByLanguage));
		}

		return $languageIds;
	}

	/**
	 * Whether the entity type carries any description at all - the cheap check that lets a reader skip
	 * the per-field work entirely. `false` means a surface will not read the batch either.
	 */
	public function hasAnyDescription(EntityType $entityType): bool
	{
		if (!$this->isEnabled())
		{
			return false;
		}

		$entityTypeId = $entityType->getId();
		$known = $this->peekHasAnyDescription($entityTypeId);
		if ($known !== null)
		{
			return $known;
		}

		$hasAny = $this->repository->hasAnyDescription($entityType);
		$this->rememberHasAnyDescription($entityTypeId, $hasAny);

		return $hasAny;
	}

	/**
	 * Drops what the service remembers, for one entity type or for all of them, and the answers shared
	 * with the requests that follow. A handler of a write command calls it: without that, a description
	 * saved and read back inside one request would answer with the wording it had before the write.
	 */
	public function reset(?EntityType $entityType = null): void
	{
		$this->forgetMemory($entityType);

		// The shared answers are purged by the model on every write, so this is not what a caller comes
		// here for. It matters for a rolled back transaction: the rows are gone while the answer built
		// from them is not, and a reset that stopped at the memory of the request would let those rows
		// answer the next reader.
		FieldDescriptionTable::cleanCache();
	}

	/**
	 * Drops the memory of the process alone, for a caller whose own write has already emptied the shared
	 * answers: every write through the model ends in `cleanCache()` of the table, and the answers of this
	 * service live in the directory that empties. Repeating it here would empty the same directory a
	 * second time - and a deleted entity type reaches this once per pipeline of it.
	 */
	public function forgetMemory(?EntityType $entityType = null): void
	{
		if ($entityType === null)
		{
			self::$recordsMemory = [];
			self::$hasAnyMemory = [];

			return;
		}

		$entityTypeId = $entityType->getId();
		unset(self::$recordsMemory[$entityTypeId], self::$hasAnyMemory[$entityTypeId]);
	}

	/**
	 * Whether the mechanism works on this portal. Asked at the entrance of every read: switched off, the
	 * service answers "nothing is described" without touching the storage. The rows already stored are
	 * not lost by that - switching the feature back on returns every description that was written.
	 */
	private function isEnabled(): bool
	{
		// A fresh switch when none was given: an instance kept for the whole process answers with the
		// value it memoized first, and a walk over the states of the switch would never see the next one.
		$feature = $this->feature ?? new SystemFieldFeature();

		return $feature->isDescriptionEnabled();
	}

	/**
	 * The records of the pipeline and of the level it inherits, merged per field.
	 *
	 * @return array<string, array<string, array<string, mixed>>> canonicalName => languageId => record
	 */
	private function getEffectiveRecords(EntityType $entityType, ?int $categoryId): array
	{
		$records = $this->getRecords($entityType);
		$resolvedCategoryId = $this->resolveCategoryId($categoryId);

		$ownRecords = $records[$resolvedCategoryId] ?? [];
		$inheritedRecords = $resolvedCategoryId === FieldDescription::CATEGORY_ID_ALL
			? []
			: ($records[FieldDescription::CATEGORY_ID_ALL] ?? [])
		;

		return $ownRecords + $inheritedRecords;
	}

	/**
	 * The whole batch of an entity type, grouped for the reads: the memory of the request first, the
	 * shared cache after it, the storage last and at most once.
	 *
	 * A portal that described nothing is free: the cheap answer of {@see self::hasAnyDescription()},
	 * once it is known, stops the batch from being asked for at all.
	 *
	 * @return array<int, array<string, array<string, array<string, mixed>>>>
	 *         categoryId => canonicalName => languageId => record
	 */
	private function getRecords(EntityType $entityType): array
	{
		if (!$this->isEnabled())
		{
			// Not remembered: the answer belongs to the state of the switch and not to the entity type,
			// and a machine walking the states inside one process would keep getting the first of them.
			return [];
		}

		$entityTypeId = $entityType->getId();
		if (isset(self::$recordsMemory[$entityTypeId]))
		{
			return self::$recordsMemory[$entityTypeId];
		}

		if ($this->peekHasAnyDescription($entityTypeId) === false)
		{
			return self::$recordsMemory[$entityTypeId] = [];
		}

		$cached = $this->readFromCache(self::CACHE_KEY_RECORDS . $entityTypeId);
		if (is_array($cached))
		{
			return self::$recordsMemory[$entityTypeId] = $cached;
		}

		$records = $this->groupRecords($this->repository->getDescriptions($entityType));
		$this->writeToCache(self::CACHE_KEY_RECORDS . $entityTypeId, $records);
		$this->rememberHasAnyDescription($entityTypeId, $records !== []);

		return self::$recordsMemory[$entityTypeId] = $records;
	}

	/**
	 * The records of the storage as the cache and the reads keep them: primitives only.
	 *
	 * Objects are deliberately not what is cached. A shared cache outlives the release that filled it,
	 * and an object graph read back after the shape of its class changed breaks the read of a
	 * description - which is not allowed to break the rendering of a card.
	 *
	 * A record with an empty text is left out here, in the one place both reads go through: an empty
	 * text is not a description, and letting one in would make it win the last step of the chain and
	 * show a reader an empty hint.
	 *
	 * @param FieldDescription[] $descriptions
	 * @return array<int, array<string, array<string, array<string, mixed>>>>
	 */
	private function groupRecords(array $descriptions): array
	{
		$grouped = [];
		foreach ($descriptions as $description)
		{
			if ($description->text === '')
			{
				continue;
			}

			$grouped[$description->categoryId][$description->key->canonicalName][$description->languageId] = [
				'categoryId' => $description->categoryId,
				'text' => $description->text,
				'helpArticleCode' => $description->helpArticleCode,
				'updatedAt' => $description->updatedTime->getTimestamp(),
				'updatedBy' => $description->updatedBy,
			];
		}

		return $grouped;
	}

	/**
	 * ALG-02 on the records of one field: the language of the context, then the base language of the
	 * reader and the remaining language of the pair, then the freshest record of all.
	 *
	 * The choice is total - a described field answers every reader - and `null` comes back only for a
	 * field with no record at all. The price of that totality is a reader who may see a text in a
	 * language they do not speak, and it is paid knowingly: a description is written to be read.
	 *
	 * @param array<string, array<string, mixed>> $recordsByLanguage
	 */
	private function chooseLanguage(array $recordsByLanguage, string $languageId): ?string
	{
		if ($recordsByLanguage === [])
		{
			return null;
		}

		foreach ($this->languageChain($languageId) as $candidateLanguageId)
		{
			if (isset($recordsByLanguage[$candidateLanguageId]))
			{
				return $candidateLanguageId;
			}
		}

		return $this->freshestLanguage($recordsByLanguage);
	}

	/**
	 * The languages to look for, in the order of the first two steps of ALG-02. The base language comes
	 * from {@see Loc::getDefaultLang()} - the same substitution the phrases of the platform follow, so a
	 * description falls back where a phrase would - and the pair after it covers the language a portal
	 * of a custom substitution ends up in.
	 *
	 * @return string[]
	 */
	private function languageChain(string $languageId): array
	{
		$chain = [$languageId, (string)Loc::getDefaultLang($languageId), ...self::BASE_LANGUAGES];

		return array_values(array_unique(array_filter($chain, static fn(string $lang): bool => $lang !== '')));
	}

	/**
	 * The last step of ALG-02: the freshest record by the time of the edit, and the smaller code of the
	 * language when two of them share the moment. The tie has to be broken by something stable - every
	 * language of one write shares its moment by design, and the order the storage returns rows in is
	 * not an answer.
	 *
	 * @param array<string, array<string, mixed>> $recordsByLanguage
	 */
	private function freshestLanguage(array $recordsByLanguage): string
	{
		$languageIds = array_keys($recordsByLanguage);
		sort($languageIds, SORT_STRING);

		$freshestLanguageId = (string)$languageIds[0];
		foreach ($languageIds as $languageId)
		{
			$isFresher = (int)$recordsByLanguage[$languageId]['updatedAt']
				> (int)$recordsByLanguage[$freshestLanguageId]['updatedAt']
			;
			if ($isFresher)
			{
				$freshestLanguageId = (string)$languageId;
			}
		}

		return $freshestLanguageId;
	}

	/**
	 * @param array<string, mixed> $record
	 */
	private function toDescription(
		EntityType $entityType,
		string $canonicalName,
		string $languageId,
		array $record,
	): FieldDescription
	{
		return new FieldDescription(
			key: new SystemFieldKey($entityType, $canonicalName),
			categoryId: (int)$record['categoryId'],
			languageId: $languageId,
			text: (string)$record['text'],
			helpArticleCode: $record['helpArticleCode'] === null ? null : (string)$record['helpArticleCode'],
			updatedTime: DateTime::createFromTimestamp((int)$record['updatedAt']),
			updatedBy: (int)$record['updatedBy'],
		);
	}

	/**
	 * The cheap answer if it is already known, and `null` while it is not: the peek never queries, so a
	 * read of the batch stays a single query.
	 */
	private function peekHasAnyDescription(int $entityTypeId): ?bool
	{
		if (array_key_exists($entityTypeId, self::$hasAnyMemory))
		{
			return self::$hasAnyMemory[$entityTypeId];
		}

		$cached = $this->readFromCache(self::CACHE_KEY_HAS_ANY . $entityTypeId);

		return is_bool($cached) ? self::$hasAnyMemory[$entityTypeId] = $cached : null;
	}

	private function rememberHasAnyDescription(int $entityTypeId, bool $hasAny): void
	{
		self::$hasAnyMemory[$entityTypeId] = $hasAny;
		$this->writeToCache(self::CACHE_KEY_HAS_ANY . $entityTypeId, $hasAny);
	}

	private function resolveCategoryId(?int $categoryId): int
	{
		return $categoryId ?? FieldDescription::CATEGORY_ID_ALL;
	}

	private function readFromCache(string $cacheKey): mixed
	{
		$ttl = $this->getCacheTtl();
		if ($ttl <= 0 || !$this->cache->read($ttl, $cacheKey, $this->getCacheDir()))
		{
			return null;
		}

		$cached = $this->cache->get($cacheKey);

		return is_array($cached) && array_key_exists(self::CACHE_PAYLOAD_KEY, $cached)
			? $cached[self::CACHE_PAYLOAD_KEY]
			: null
		;
	}

	private function writeToCache(string $cacheKey, mixed $value): void
	{
		if ($this->getCacheTtl() > 0)
		{
			$this->cache->set($cacheKey, [self::CACHE_PAYLOAD_KEY => $value]);
		}
	}

	/**
	 * The directory the ORM keeps the cached queries of the table in. The answers of this service live
	 * there deliberately: every write goes through the model, and the model empties that whole directory
	 * ({@see \Bitrix\Main\ORM\Entity::cleanCache()}), so a saved description can never be served from an
	 * answer built before it - including the purge of the settings of a deleted pipeline.
	 */
	private function getCacheDir(): string
	{
		return 'orm_' . FieldDescriptionTable::getTableName();
	}

	/**
	 * The same ttl the ORM would give a cached query of this table. A portal that switched the cache of
	 * the table off through `cache_flags` gets a zero, and then nothing is cached at all: the model would
	 * not empty the directory either, and the answer would outlive the description it carries.
	 */
	private function getCacheTtl(): int
	{
		return FieldDescriptionTable::getEntity()->getCacheTtl(self::CACHE_TTL);
	}
}
