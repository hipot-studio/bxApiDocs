<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\V2\Public\EntityType;

/**
 * The classification of the system fields of one entity type: three lists of names by the mark they
 * carry ({@see \Bitrix\Crm\V2\Internal\Entity\SystemField\FieldMark}) plus the stop list of the
 * descriptions. One declaration per entity type, one file named after it, no logic beyond the lists
 * themselves; {@see \Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldRegistry} is the only reader
 * and finds a declaration through a map of its own, so an entity type laid out later means a file here
 * plus a row in that map.
 *
 * A row is a canonical name - the name of the modern (factory) dictionary. The classification of the
 * product speaks the dictionary of the surface it was written from, so a name from it is brought to the
 * canonical one by {@see \Bitrix\Crm\V2\Internal\Service\SystemField\FieldNameMap} before it becomes a
 * row: `STATUS_ID` of a lead is `STAGE_ID`, `DATE_CREATE` is `CREATED_TIME`. The whole set to sort out
 * is `FieldNameMap::canonicalNames()` of the entity type.
 *
 * **The entity type is an argument of every method, and a declaration stays stateless.** One
 * declaration serves every smart process of a portal at once, and the set of rows it builds is not the
 * same for all of them: the links to the parent entities of one smart process carry the ids of the
 * others. A declaration standing for a single entity type ignores the argument; one standing for a
 * family builds its portal-dependent rows from it. The alternative - the type given to the constructor -
 * was rejected: the registry would start telling declarations apart instead of instantiating them all
 * the same way.
 *
 * Rules a declaration follows, all of them paid for by an error that would otherwise reach a portal:
 *
 * - a name belongs to exactly one of the three lists. Listed twice, it keeps the stricter mark, so a
 *   slip makes a field less configurable and never more;
 * - a field the classification of the product does not mention goes to {@see self::neverConfigurable()}:
 *   a new system field is not configurable until someone decides it is;
 * - a name standing for a container or for a derived view of other fields is never configurable on its
 *   own - `FM`, `UTM`, `CONTACT_BINDINGS`, `CONTACTS`. The setting is made on the fields the values
 *   really live in, and tying the views to them belongs to the registry of derived views;
 * - the types of a multifield (`PHONE`, `EMAIL`, `WEB`, `IM`, `LINK`) are not names of the factory
 *   dictionary at all - the factory keeps them in one field `FM` - and reach the dictionary through the
 *   provider of the block that owns multifields; their marks are rows here like any other;
 * - a name neither dictionary of the entity type knows carries no row at all: a setting cannot be
 *   addressed to a field that does not exist, and the absence behaves exactly as
 *   {@see self::neverConfigurable()} would. Such a name of the classification is named in the docblock
 *   of the declaration instead, so the next reader does not look for it as a mistake;
 * - a set of names that depends on the portal is built, not spelled out - which is why the lists are
 *   methods and not constants. The links to the parent entities are such a set: the name of one carries
 *   the id of a smart process of this portal, so the rows come from
 *   `Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId())` - the
 *   very source the dictionary of the factory reads them from, so no name is invented and none is
 *   missed. Rows built this way go into the list the classification of the product points at, and into
 *   {@see self::neverConfigurable()} when it says nothing about them, exactly as a spelled-out name
 *   would.
 */
interface SystemFieldDeclaration
{
	/**
	 * Fields the administrator never configures. They do not appear among the settings of the entity
	 * type at all.
	 *
	 * @return list<string> canonical names
	 */
	public function neverConfigurable(EntityType $entityType): array;

	/**
	 * Fields the administrator configures with nothing to warn about.
	 *
	 * @return list<string> canonical names
	 */
	public function configurable(EntityType $entityType): array;

	/**
	 * Fields the administrator configures while being told what hiding them costs.
	 *
	 * The value of a row is the code of the language phrase of the warning. The phrase itself lives in
	 * the language file of the declaration - `crm/lang/<language>/lib/V2/Internal/Service/SystemField/
	 * Registry/<EntityType>.php` - and the registry reads it from there.
	 *
	 * The text of a phrase states what happens to the field once it is hidden, as the code of the portal
	 * behaves, and nothing beyond it. Fields may share a phrase only where that is the same for all of
	 * them; a code carries the entity type in its name, because the phrases of every loaded declaration
	 * live in one namespace.
	 *
	 * The value is `null` where the classification names the field and gives no reason for it, or where
	 * hiding the field has no consequence the administrator has to know: the mark stays, the warning is
	 * absent, and the field behaves as a configurable one. Do not invent a reason to fill the gap.
	 *
	 * @return array<string, string|null> canonical name => phrase code of the warning, or null
	 */
	public function configurableWithWarning(EntityType $entityType): array;

	/**
	 * Fields the administrator may not describe: service and computed ones, whose description would
	 * either mean nothing or contradict what the portal does with the value.
	 *
	 * The list is independent of the marks above: a field nobody can hide may still deserve a
	 * description, and a configurable one may deserve none.
	 *
	 * @return list<string> canonical names
	 */
	public function descriptionStopList(EntityType $entityType): array;
}
