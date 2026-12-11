<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\FieldNameMap;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The system fields of a smart process, sorted by the classification of the product. One declaration
 * stands for every smart process of a portal at once, and the entity type it is asked about is the
 * argument of every method.
 *
 * The dictionary of a smart process is not the same for two of them: the classification is written for
 * the full set of the possibilities, and a possibility switched off in the settings of the type leaves no
 * field behind - a type with no money keeps no `OPPORTUNITY`, one with no client block keeps no
 * `COMPANY_ID`. So the lists here are built rather than spelled out, each from the dictionary of the type
 * asked about:
 *
 * - the two configurable lists are the names of the classification reduced to the ones the type knows. A
 *   name the type does not have carries no row, exactly as the rule of an unknown name says, and the
 *   setting simply does not appear among the fields of that smart process;
 * - the never configurable list is everything else of the dictionary. That is the same principle the
 *   spelled-out declarations follow name by name - what the classification does not mention is never
 *   configurable - applied to a set no file can enumerate, because the ids of the parent entities and the
 *   composition of the type both belong to the portal. Written as a remainder it also cannot go stale: a
 *   system field added to a smart process later lands among the never configurable ones by itself.
 *
 * Five names the classification uses belong to no smart process of the modern dictionary at all and
 * therefore never produce a row: `COMMENTS`, `LOCATION_ID` and the segment of the repeated sales
 * `REPEAT_SALE_SEGMENT_ID` among the configurable ones, the semantics of the stage `STAGE_SEMANTIC_ID`
 * and the rate of the exchange `EXCH_RATE` among the ones nobody configures. They stay spelled out here
 * so that a portal that does have them is served without a change, and so that the next reader does not
 * look for them as a mistake.
 *
 * `PRODUCT_ROWS` is never configurable here, although the classification prints it among the fields
 * configurable with a warning. The reason the product gave for the deal - a separate tab holding an
 * entity of its own, out of the first iteration - is a technical one and holds for a smart process word
 * for word: the products live in the same subsystem and on the same tab. The product is asked to confirm
 * it, and returning the row to the configurable ones is one line here.
 *
 * `IS_RECURRING` is not spelled out among the configurable names either, by a decision of the product made
 * after the classification: the mark of a recurring item is not hidden on any entity type, so it falls
 * into the remainder nobody configures. The count of the group therefore reads 10 settings against the 12
 * of the product.
 *
 * The classification counts "the last activity and the communications" as four fields, and the aggregate
 * `LAST_COMMUNICATION_TIME` is what stays configurable with a warning. The four channels of the
 * communication are never configurable, as on every other entity type.
 *
 * Four names the classification calls configurable are not spelled out, by a decision of the owner of the
 * task made after it, and fall into the remainder nobody configures: the setting is opened from the field
 * in the card, and the factory of a smart process marks the tax, the CRM form and the last activity -
 * `TAX_VALUE`, `WEBFORM_ID`, `LAST_ACTIVITY_TIME`, `LAST_ACTIVITY_BY` - as not displayed whatever
 * possibilities the type has switched on. The fields behind the switches of the type - the source, my
 * company, the dates, the client - are in the card exactly when the switch is on, and stay configurable.
 *
 * The links to the parent entities are read from the same source the dictionary of the factory reads them
 * from: a name of such a field carries the id of another entity type of this very portal, and for a smart
 * process the parents differ from one type to the next. The classification names them (`PARENT_ID_*`)
 * among the fields configurable with a warning.
 */
final class SmartProcess implements SystemFieldDeclaration
{
	/**
	 * The names of the classification, kept as constants rather than written inside the methods so that a
	 * case can read them and check every one of them against the portal. Without such a case a misspelled
	 * name would be silent here: the reduction to the dictionary drops it, the field quietly stops being
	 * configurable, and nothing else notices. A spelled-out declaration is guarded from that by the
	 * completeness of its marks - a name its entity type does not know shows up there - and this one, whose
	 * whole point is to drop the names the entity type does not know, cannot be.
	 *
	 * @var list<string>
	 */
	private const CONFIGURABLE = [
		'XML_ID',
		'COMMENTS',
		'SOURCE_ID',
		'SOURCE_DESCRIPTION',
	];

	/**
	 * The phrase of the warning of a row is written into the language file of this class from the reason
	 * the classification of the product gives for the field. The classification names the client block
	 * with a reason and every other field of the group without one, and such a row carries null: the field
	 * is configurable and no warning is shown.
	 *
	 * @var array<string, string|null> canonical name => phrase code of the warning, or null
	 */
	private const CONFIGURABLE_WITH_WARNING = [
		'MYCOMPANY_ID' => null,
		'COMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_PROCESS_CLIENT',
		'CONTACT_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_PROCESS_CLIENT',
		'CONTACT_IDS' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_PROCESS_CLIENT',
		'BEGINDATE' => null,
		'CLOSEDATE' => null,
		'CREATED_BY' => null,
		'UPDATED_BY' => null,
		'CREATED_TIME' => null,
		'UPDATED_TIME' => null,
		'LOCATION_ID' => null,
		'REPEAT_SALE_SEGMENT_ID' => null,
		'LAST_COMMUNICATION_TIME' => null,
	];

	/**
	 * The dictionary the lists are reduced to and subtracted from. The shared one, so that a type another
	 * surface has already read costs nothing here and the declaration does not rebuild it three times per
	 * entity type; the classification itself carries no state, and the entity type stays an argument. A
	 * case hands a map of its own in.
	 */
	private readonly FieldNameMap $fieldNameMap;

	public function __construct(?FieldNameMap $fieldNameMap = null)
	{
		$this->fieldNameMap = $fieldNameMap ?? ServiceLocator::getInstance()->get(FieldNameMap::class);
	}

	public function neverConfigurable(EntityType $entityType): array
	{
		// Everything the two configurable lists leave: `ID`, `TITLE`, the funnel and the stages, the money
		// and the fields computed from it, the owner, `OPENED`, the observers, who moved the item and when -
		// plus the containers, the channels of the last communication, the products and every name the
		// classification says nothing about.
		$configurable = [
			...$this->configurable($entityType),
			...array_keys($this->configurableWithWarning($entityType)),
		];

		return array_values(array_diff($this->fieldNameMap->canonicalNames($entityType), $configurable));
	}

	public function configurable(EntityType $entityType): array
	{
		return $this->namesKnownTo($entityType, self::CONFIGURABLE);
	}

	public function configurableWithWarning(EntityType $entityType): array
	{
		$fields = array_intersect_key(
			self::CONFIGURABLE_WITH_WARNING,
			array_flip($this->namesKnownTo($entityType, array_keys(self::CONFIGURABLE_WITH_WARNING))),
		);

		// The links to the parent entities: the classification names them without a reason.
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId());
		foreach (array_keys($parentFields) as $canonicalName)
		{
			$fields[$canonicalName] = null;
		}

		return $fields;
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}

	/**
	 * @param list<string> $canonicalNames
	 * @return list<string>
	 */
	private function namesKnownTo(EntityType $entityType, array $canonicalNames): array
	{
		return array_values(
			array_intersect($canonicalNames, $this->fieldNameMap->canonicalNames($entityType)),
		);
	}
}
