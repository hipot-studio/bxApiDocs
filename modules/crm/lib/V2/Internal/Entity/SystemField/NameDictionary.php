<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * The dictionary a surface names its fields in, and therefore the shape a set of unavailable names is
 * asked for in ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability}).
 *
 * A setting of a system field is addressed by the canonical name
 * ({@see \Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey}), while a surface knows the field
 * under the name of its own layer. There are six of them rather than four because the export of a list
 * and REST 2.0 have sources of names of their own and their consumers branch on them apart from the grid
 * and from REST v3.
 *
 * `NameSpace` would have been the shorter name for this and is impossible: `namespace` is a keyword.
 *
 * @internal
 */
enum NameDictionary: string
{
	/** The name of the modern (factory) dictionary - the one a setting is addressed by. */
	case Canonical = 'canonical';

	/** The entity-specific name the old surfaces of CRM speak, the filter among them. */
	case Legacy = 'legacy';

	/** The camelCase keys of REST v3 - the dictionary the Item and its field registry speak. */
	case RestV3 = 'restV3';

	/** The keys of REST 2.0. */
	case Rest20 = 'rest20';

	/** The identifiers of the columns of a list. */
	case GridColumn = 'gridColumn';

	/** The columns of an export of a list. */
	case Export = 'export';
}
