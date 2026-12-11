<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AccessCodePrefix;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldError;
use Bitrix\Crm\V2\Internal\Model\SystemField\FieldAvailabilityTable;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Result;

/**
 * The single place where it is decided whether a setting of a system field may be written.
 *
 * It checks on the write and not while the form is being assembled, because a form that hides an item
 * is bypassed by calling the controller directly: the answer of a check made for the sake of the
 * layout is not a permission to store anything.
 *
 * The user is the current one - the set knows no writes on behalf of somebody else - and a `null`
 * $categoryId means the level "all pipelines".
 *
 * A successful check carries the canonical name of the field in
 * {@see self::DATA_KEY_CANONICAL_NAME}, so that a handler does not translate the name a second time, and a
 * check of a description carries the texts the write may store in {@see self::DATA_KEY_TEXTS_BY_LANGUAGE},
 * so that what is checked and what is written cannot part.
 * A refusal carries exactly one error - the first check that did not pass: permission first, the
 * subject of the write after it. A list of everything wrong at once is not collected: the form needs the
 * reason, not a full report.
 *
 * @internal
 */
final class SystemFieldGuard
{
	/** The canonical name of the field, in the data of a successful check. */
	public const DATA_KEY_CANONICAL_NAME = 'canonicalName';

	/**
	 * The fields of the registry a successful check of the availability addresses: the field itself, or
	 * every part of a composite field of the card. {@see self::DATA_KEY_CANONICAL_NAME} of a composite is
	 * the name of the composite as it was given.
	 */
	public const DATA_KEY_CANONICAL_NAMES = 'canonicalNames';

	/** The texts of a description the write may store, by language, in the data of a successful check of one. */
	public const DATA_KEY_TEXTS_BY_LANGUAGE = 'textsByLanguage';

	/**
	 * The limit the configurator of the description keeps on the client as well
	 * (`ui/install/js/ui/entity-editor/user-field-configurators/tooltip-configurator`), so a text
	 * refused here is one that did not come from the form.
	 *
	 * The panel of all languages is handed this very number (API-40) rather than one of its own: the
	 * counter it draws and the check that refuses a write may not part.
	 */
	public const DESCRIPTION_MAX_LENGTH = 250;

	/** A language of the platform is two lowercase letters, which is also the width of the column. */
	private const LANGUAGE_ID_PATTERN = '/^[a-z]{2}$/';

	private readonly SystemFieldRegistry $registry;
	private readonly FieldNameMap $fieldNameMap;
	private readonly ?SystemFieldFeature $feature;
	private ?CompositeFieldRegistry $composites;

	public function __construct(
		?SystemFieldRegistry $registry = null,
		?FieldNameMap $fieldNameMap = null,
		?SystemFieldFeature $feature = null,
		?CompositeFieldRegistry $composites = null,
	)
	{
		$this->composites = $composites;
		$locator = ServiceLocator::getInstance();
		$this->registry = $registry ?? $locator->get(SystemFieldRegistry::class);
		$this->fieldNameMap = $fieldNameMap ?? $locator->get(FieldNameMap::class);
		$this->feature = $feature;
	}

	/**
	 * @param string[] $accessCodes
	 */
	public function checkAvailabilityWrite(
		EntityType $entityType,
		?int $categoryId,
		string $fieldName,
		array $accessCodes,
	): Result
	{
		$check = $this->checkAvailabilityAddress($entityType, $categoryId, $fieldName);
		if (!$check->isSuccess())
		{
			return $check;
		}

		$maxLength = $this->getAccessCodeMaxLength();
		foreach ($accessCodes as $accessCode)
		{
			if (!$this->isAccessCodeAllowed($accessCode, $maxLength))
			{
				return self::refuse(SystemFieldError::ACCESS_CODE_NOT_ALLOWED);
			}
		}

		return $check;
	}

	public function checkAvailabilityReset(EntityType $entityType, ?int $categoryId, string $fieldName): Result
	{
		return $this->checkAvailabilityAddress($entityType, $categoryId, $fieldName);
	}

	/**
	 * The length is checked on the texts the write may store - the languages a row cannot address are left
	 * out first - and exactly those texts travel in {@see self::DATA_KEY_TEXTS_BY_LANGUAGE}: a text nobody
	 * would store cannot refuse the ones that would be.
	 *
	 * @param array<string, string> $textsByLanguage
	 */
	public function checkDescriptionWrite(
		EntityType $entityType,
		?int $categoryId,
		string $fieldName,
		array $textsByLanguage,
	): Result
	{
		$refusal = $this->refuseAccess($entityType, $categoryId, $this->feature()->isDescriptionEnabled());
		if ($refusal !== null)
		{
			return $refusal;
		}

		$canonicalName = $this->fieldNameMap->toCanonical($entityType, $fieldName);
		if ($canonicalName === null)
		{
			return self::refuse(SystemFieldError::FIELD_UNKNOWN);
		}

		// The stop list of the descriptions is independent of the mark of the availability, and a field
		// the registry does not know is refused by the same answer: for the form both mean that the item
		// should not have been there.
		if (!$this->registry->isDescriptionConfigurable($entityType, $canonicalName))
		{
			return self::refuse(SystemFieldError::DESCRIPTION_NOT_CONFIGURABLE);
		}

		$writableTexts = $this->writableTexts($textsByLanguage);
		foreach ($writableTexts as $text)
		{
			if (mb_strlen($text) > self::DESCRIPTION_MAX_LENGTH)
			{
				return self::refuse(SystemFieldError::DESCRIPTION_TOO_LONG);
			}
		}

		return self::allow($canonicalName, [self::DATA_KEY_TEXTS_BY_LANGUAGE => $writableTexts]);
	}

	/**
	 * What a write and a reset of the availability check alike: the right to configure this pipeline and
	 * the field the setting is addressed to.
	 */
	private function checkAvailabilityAddress(EntityType $entityType, ?int $categoryId, string $fieldName): Result
	{
		$refusal = $this->refuseAccess($entityType, $categoryId, $this->feature()->isAvailabilityEnabled());
		if ($refusal !== null)
		{
			return $refusal;
		}

		// A composite field of the card is written to all of its parts, and only when every one of them may
		// be configured - the same answer the form is assembled by (SurfaceAvailability::settingsProjections).
		$canonicalName = $this->fieldNameMap->toCanonical($entityType, $fieldName);
		$canonicalNames = SurfaceAvailability::settingTargets(
			$entityType,
			$fieldName,
			$this->fieldNameMap,
			$this->registry,
			$this->composites(),
		);
		if ($canonicalNames === [])
		{
			return self::refuse(SystemFieldError::FIELD_UNKNOWN);
		}

		foreach ($canonicalNames as $target)
		{
			if (!$this->registry->isAvailabilityConfigurable($entityType, $target))
			{
				return self::refuse(SystemFieldError::FIELD_NOT_CONFIGURABLE);
			}
		}

		return self::allow($canonicalName ?? $fieldName, [self::DATA_KEY_CANONICAL_NAMES => $canonicalNames]);
	}

	/**
	 * The registry of the composites is asked only on the way to a write of the availability, so it is not
	 * built for the checks of a description.
	 */
	private function composites(): CompositeFieldRegistry
	{
		return $this->composites ??= ServiceLocator::getInstance()->get(CompositeFieldRegistry::class);
	}

	/**
	 * The refusals that do not depend on the field: the switch of the feature, the right of the current
	 * user in this very pipeline, and the pipeline itself.
	 */
	private function refuseAccess(EntityType $entityType, ?int $categoryId, bool $isFeatureEnabled): ?Result
	{
		if (!$isFeatureEnabled)
		{
			return self::refuse(SystemFieldError::FEATURE_DISABLED);
		}

		// The pipeline of the request and not the entity type alone: an administrator of one automated
		// solution is not an administrator of the pipelines of another.
		if (!Container::getInstance()->getUserPermissions()->isAdminForEntity($entityType->getId(), $categoryId))
		{
			return self::refuse(SystemFieldError::PERMISSION_DENIED);
		}

		if (!$this->isCategoryOfEntityType($entityType, $categoryId))
		{
			return self::refuse(SystemFieldError::CATEGORY_NOT_IN_ENTITY_TYPE);
		}

		return null;
	}

	/**
	 * A `null` asks about the level "all pipelines", which every entity type has - including the ones
	 * with no pipelines at all. Anything else has to be an existing pipeline of this entity type, the
	 * default pipeline `0` among them.
	 *
	 * The value standing for the level is refused when it arrives as a pipeline: a client means the
	 * level by sending a `null`, and one that sent the number instead is a client whose pipeline got
	 * lost on the way - writing the setting of every pipeline for it would be silent.
	 */
	private function isCategoryOfEntityType(EntityType $entityType, ?int $categoryId): bool
	{
		if ($categoryId === null)
		{
			return true;
		}

		if ($categoryId === AvailabilityRule::CATEGORY_ID_ALL)
		{
			return false;
		}

		$factory = Container::getInstance()->getFactory($entityType->getId());

		// Asked before the pipelines themselves: a factory that has none throws instead of answering
		// with an empty list.
		return $factory !== null
			&& $factory->isCategoriesSupported()
			&& $factory->isCategoryExists($categoryId)
		;
	}

	/**
	 * An access code the storage may take from a client. The service code that lifts the level is
	 * written by the module itself and never arrives from outside; an empty code addresses nobody and
	 * would read as a broken row; a code longer than the column is stored cut short
	 * ({@see StringField::cast()}), and a cut code addresses somebody else.
	 *
	 * The kind of the code is checked last and by the same vocabulary the reader resolves an addressee
	 * with ({@see AccessCodePrefix}). A code of an unknown kind is not merely unusual: it addresses
	 * nobody, so it hides the field from everyone; the move of a portal to the new company structure
	 * does not rename it; and the form shows it as its own text where the name of the addressee belongs.
	 * The write is refused instead of being stored, because nothing downstream can tell such a row from
	 * a deliberate one.
	 */
	private function isAccessCodeAllowed(mixed $accessCode, int $maxLength): bool
	{
		if (!is_string($accessCode) || trim($accessCode) === '')
		{
			return false;
		}

		if ($accessCode === AvailabilityRule::ACCESS_CODE_ALL)
		{
			return false;
		}

		if ($maxLength > 0 && mb_strlen($accessCode) > $maxLength)
		{
			return false;
		}

		return AccessCodePrefix::detect($accessCode)?->idOf($accessCode) !== null;
	}

	/**
	 * Taken from the column rather than repeated as a number of its own: a widened column would
	 * otherwise keep being refused here, and a narrowed one would go on storing cut codes.
	 */
	private function getAccessCodeMaxLength(): int
	{
		$field = FieldAvailabilityTable::getEntity()->getField('ACCESS_CODE');

		return $field instanceof StringField ? (int)$field->getSize() : 0;
	}

	/**
	 * A fresh switch when none was given: an instance kept for the whole process answers with the value
	 * it memoized first, and a walk over the states of the switch would never see the next one.
	 */
	private function feature(): SystemFieldFeature
	{
		return $this->feature ?? new SystemFieldFeature();
	}

	/**
	 * The texts by the language they belong to, with the languages a row cannot address left out.
	 *
	 * The column holds two characters, and a longer value would be stored cut short
	 * ({@see StringField::cast()}) - `russian` would become the row of `ru` and quietly replace the text of a
	 * language nobody meant to touch. Such a language is skipped instead: it appears in neither list of the
	 * answer of the command, which is how the form learns it was not written.
	 *
	 * A text of nothing but spaces is an emptied text: without that, clearing a field in a form would store a
	 * space and give "no description" a second state.
	 *
	 * @param array<string, string> $textsByLanguage
	 * @return array<string, string>
	 */
	private function writableTexts(array $textsByLanguage): array
	{
		$writable = [];
		foreach ($textsByLanguage as $languageId => $text)
		{
			$languageId = mb_strtolower(trim((string)$languageId));
			if (preg_match(self::LANGUAGE_ID_PATTERN, $languageId) !== 1)
			{
				continue;
			}

			// The text itself is kept the way it was typed: the service returns it raw, and trimming it here
			// would change the wording of an administrator who indented their own text.
			$text = (string)$text;
			$writable[$languageId] = trim($text) === '' ? '' : $text;
		}

		return $writable;
	}

	/**
	 * @param array<string, mixed> $data what the check hands the handler besides the canonical name
	 */
	private static function allow(string $canonicalName, array $data = []): Result
	{
		return (new Result())->setData([self::DATA_KEY_CANONICAL_NAME => $canonicalName] + $data);
	}

	private static function refuse(SystemFieldError $error): Result
	{
		return (new Result())->addError($error->toError());
	}
}
