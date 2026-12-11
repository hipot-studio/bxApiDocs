<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\V2\Internal\Service\SystemField\FieldNameMap;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The entity types the classification of the product does not cover at all - today the smart document and
 * the smart b2e document. Nothing about their system fields is configurable: the product decided that a
 * system field is not configurable until someone marks it knowingly, and a whole entity type nobody has
 * looked at is that same case at its largest.
 *
 * Seen from the outside the defensive default of the registry answers the same - a type with no
 * declaration has no marks, and a field with no mark has no setting. The declaration exists for what the
 * default cannot say: with it the case of the completeness stops being silent about a type nobody laid
 * out, and a new entity type of CRM cannot appear past the registry unnoticed. A row in the map of the
 * registry pointing here is a statement - this type is known and deliberately closed - while a missing
 * row is indistinguishable from a forgotten one.
 *
 * One declaration serves every such type instead of a file each, and that is possible because the entity
 * type is an argument: the list is the dictionary of the type asked about. A file per type would spell the
 * same four dozen names out twice and go stale on the first field added to either of them, turning the
 * case of the completeness red with no decision behind the fix.
 *
 * When the product classifies one of these types, the row of that type in the map of the registry points
 * at a declaration of its own and this one stops serving it.
 */
final class UnclassifiedEntityType implements SystemFieldDeclaration
{
	/**
	 * The dictionary the whole list is read from. The shared one, so that a type another surface has
	 * already read costs nothing here and no call of the method builds it anew. A case hands a map of its
	 * own in.
	 */
	private readonly FieldNameMap $fieldNameMap;

	public function __construct(?FieldNameMap $fieldNameMap = null)
	{
		$this->fieldNameMap = $fieldNameMap ?? ServiceLocator::getInstance()->get(FieldNameMap::class);
	}

	public function neverConfigurable(EntityType $entityType): array
	{
		return $this->fieldNameMap->canonicalNames($entityType);
	}

	public function configurable(EntityType $entityType): array
	{
		return [];
	}

	public function configurableWithWarning(EntityType $entityType): array
	{
		return [];
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}
}
