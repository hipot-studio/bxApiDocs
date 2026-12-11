<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\DerivedNames;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * A source of derived names the foundation cannot read by itself.
 *
 * The machine-readable sources of {@see CompositeFieldRegistry} do not cover the multifields: the
 * factory keeps all of them in the single field `FM`, and that field carries no type of its own - which
 * of them a value belongs to (a phone, an e-mail, a messenger) is known to the block that owns them.
 * A provider is how such a block hands the knowledge over, and its own class is the only thing it has
 * to write: the two classes of the foundation, {@see CompositeFieldRegistry} and {@see FieldNameMap},
 * pick it up from their list of providers.
 *
 * Both of them ask the providers after their own sources and before the defensive default, and the
 * first provider to answer gives the result. Two providers answering about one name is a defect of the
 * declarations - the reverse folding stops being unambiguous - and the test of the registry turns red
 * on it.
 *
 * {@see self::getCanonicalNameByDerived()} is asked separately instead of being derived from
 * {@see self::getDerivedNames()}, because a layer may name values rather than fields: the export of the
 * multifields spells a column per type of value (`PHONE_WORK`, `EMAIL_HOME`), and such a set folds by a
 * rule while it cannot be listed.
 *
 * @internal
 */
interface DerivedNamesProvider
{
	/** Whether the provider answers about this field of this entity type at all. */
	public function supports(EntityType $entityType, string $canonicalName): bool;

	/** `null` - the provider knows the field but adds nothing for this entity type. */
	public function getDerivedNames(EntityType $entityType, string $canonicalName): ?DerivedNames;

	/** The canonical name the derived name belongs to; `null` - the name is none of the provider's. */
	public function getCanonicalNameByDerived(EntityType $entityType, string $derivedName): ?string;

	/**
	 * Canonical names the provider adds to the entity type - the ones the dictionary of the factory does
	 * not hold.
	 *
	 * @return list<string>
	 */
	public function canonicalNames(EntityType $entityType): array;
}
