<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\FieldMark;
use Bitrix\Crm\V2\Internal\Service\SystemField\Registry\SystemFieldDeclaration;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Localization\Loc;

/**
 * What the administrator is allowed to configure about a system field: the mark of its availability, the
 * warning that comes with the mark, and whether its description may be set at all.
 *
 * The answers live in code, in one declaration per entity type
 * ({@see SystemFieldDeclaration}), and the registry makes no query to the database: the classification
 * of the product is a property of the release, not data of a portal.
 *
 * The default is defensive on purpose. A field no declaration mentions has no mark, and a field with no
 * mark has no setting: a system field added to CRM later is invisible to the settings until someone
 * marks it knowingly. `isAvailabilityConfigurable()` answers `false` both for the mark
 * {@see FieldMark::NeverConfigurable} and for a field that is simply absent, and a caller has no reason
 * to tell the two apart.
 *
 * Names are canonical - of the modern (factory) dictionary. A surface holding a name of its own layer
 * translates it through {@see FieldNameMap} first.
 *
 * @internal
 */
final class SystemFieldRegistry
{
	/**
	 * The classification of the product is written for the full set of the possibilities of a smart
	 * process, so a single declaration stands for all of them and is keyed by this word instead of an
	 * entity type id; the dictionary of a particular smart process is a subset of that set, and the
	 * declaration builds its lists from the entity type it is given. The smart invoice, the smart document
	 * and the smart b2e document are static entity types and keep rows of their own.
	 */
	private const SMART_PROCESS_KEY = 'smartProcess';

	/** @var array<int|string, class-string<SystemFieldDeclaration>> entityTypeId or SMART_PROCESS_KEY => declaration */
	private const DECLARATIONS = [
		EntityType::LEAD => Registry\Lead::class,
		EntityType::DEAL => Registry\Deal::class,
		EntityType::CONTACT => Registry\Contact::class,
		EntityType::COMPANY => Registry\Company::class,
		EntityType::QUOTE => Registry\Quote::class,
		EntityType::SMART_INVOICE => Registry\SmartInvoice::class,
		EntityType::SMART_DOCUMENT => Registry\UnclassifiedEntityType::class,
		EntityType::SMART_B2E_DOCUMENT => Registry\UnclassifiedEntityType::class,
		self::SMART_PROCESS_KEY => Registry\SmartProcess::class,
	];

	/** @var array<int, array<string, FieldMark>> entityTypeId => canonicalName => mark */
	private array $marks = [];

	/** @var array<int, array<string, string>> entityTypeId => canonicalName => phrase code of the warning */
	private array $warningPhraseCodes = [];

	/** @var array<int, array<string, true>> entityTypeId => canonicalName => true */
	private array $descriptionStopList = [];

	/** `null` - the entity type has no such system field in its classification, hence no setting for it. */
	public function getMark(EntityType $entityType, string $canonicalName): ?FieldMark
	{
		return $this->marks[$this->load($entityType)][$canonicalName] ?? null;
	}

	public function isAvailabilityConfigurable(EntityType $entityType, string $canonicalName): bool
	{
		$mark = $this->getMark($entityType, $canonicalName);

		return $mark !== null && $mark !== FieldMark::NeverConfigurable;
	}

	/**
	 * Whether the administrator may write a description for the field. The stop list of the descriptions
	 * is independent of the mark of the availability, and the defensive default is the same: a field
	 * outside the classification carries no description either.
	 */
	public function isDescriptionConfigurable(EntityType $entityType, string $canonicalName): bool
	{
		$entityTypeId = $this->load($entityType);

		return isset($this->marks[$entityTypeId][$canonicalName])
			&& !isset($this->descriptionStopList[$entityTypeId][$canonicalName]);
	}

	/**
	 * The text telling the administrator what hiding the field costs, for a field of the group
	 * {@see FieldMark::ConfigurableWithWarning}.
	 *
	 * `null` means there is no text to show, and that is a normal state, not a failure: the declaration
	 * may carry no phrase code (the classification gives no reason for the field, or hiding it has no
	 * consequence to tell), and a phrase written for `ru` only is absent in every other language until the
	 * translation arrives. The field stays configurable
	 * either way - refusing to show the setting without its warning would turn the feature off on every
	 * portal that is not russian.
	 */
	public function getWarning(EntityType $entityType, string $canonicalName): ?string
	{
		$entityTypeId = $this->load($entityType);

		if (($this->marks[$entityTypeId][$canonicalName] ?? null) !== FieldMark::ConfigurableWithWarning)
		{
			return null;
		}

		$phraseCode = $this->warningPhraseCodes[$entityTypeId][$canonicalName] ?? null;

		return $phraseCode === null ? null : Loc::getMessage($phraseCode);
	}

	/**
	 * Every marked field of the entity type at once, for the form of the settings.
	 *
	 * @return array<string, FieldMark> canonicalName => mark
	 */
	public function getMarks(EntityType $entityType): array
	{
		return $this->marks[$this->load($entityType)];
	}

	private function load(EntityType $entityType): int
	{
		$entityTypeId = $entityType->getId();
		if (!isset($this->marks[$entityTypeId]))
		{
			$this->build($entityType, $entityTypeId);
		}

		return $entityTypeId;
	}

	private function build(EntityType $entityType, int $entityTypeId): void
	{
		$this->marks[$entityTypeId] = [];
		$this->warningPhraseCodes[$entityTypeId] = [];
		$this->descriptionStopList[$entityTypeId] = [];

		$declarationClass = $this->declarationClass($entityType);
		if ($declarationClass === null)
		{
			return;
		}

		$declaration = new $declarationClass();

		// The phrases of the warnings live next to the declaration, so the file of the declaration is the
		// one whose language resource has to be known here.
		Loc::loadMessages((string)(new \ReflectionClass($declaration))->getFileName());

		$marks = [];
		$warningPhraseCodes = [];
		$descriptionStopList = [];

		foreach ($declaration->configurable($entityType) as $canonicalName)
		{
			$marks[$canonicalName] = FieldMark::Configurable;
		}

		foreach ($declaration->configurableWithWarning($entityType) as $canonicalName => $phraseCode)
		{
			$marks[$canonicalName] = FieldMark::ConfigurableWithWarning;
			if ($phraseCode !== null)
			{
				$warningPhraseCodes[$canonicalName] = $phraseCode;
			}
		}

		// Last, so that a name listed in two groups by mistake keeps the strictest mark of them.
		foreach ($declaration->neverConfigurable($entityType) as $canonicalName)
		{
			$marks[$canonicalName] = FieldMark::NeverConfigurable;
		}

		foreach ($declaration->descriptionStopList($entityType) as $canonicalName)
		{
			$descriptionStopList[$canonicalName] = true;
		}

		$this->marks[$entityTypeId] = $marks;
		$this->warningPhraseCodes[$entityTypeId] = $warningPhraseCodes;
		$this->descriptionStopList[$entityTypeId] = $descriptionStopList;
	}

	/** @return class-string<SystemFieldDeclaration>|null */
	private function declarationClass(EntityType $entityType): ?string
	{
		$key = $entityType->isSmartProcess() ? self::SMART_PROCESS_KEY : $entityType->getId();

		return self::DECLARATIONS[$key] ?? null;
	}
}
