<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * How far the administrator may go in configuring the availability of a system field.
 *
 * The product sorts every system field into one of the three groups; the mark is that decision written
 * in code, next to the field it belongs to
 * ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\Registry\SystemFieldDeclaration}). No mark ever
 * comes from the database.
 *
 * A field carrying no mark at all - one no declaration of its entity type mentions - is not
 * configurable either: a new system field defaults to "no setting" and gets a mark knowingly. From the
 * outside the two are deliberately the same answer: the registry tells a caller whether the setting
 * exists, not why it does not.
 *
 * The value of a case reaches the form of the field through the projection of its settings, so it stays
 * as it is once released.
 *
 * @internal
 */
enum FieldMark: string
{
	/** The field is not configurable and does not appear among the settings of the entity type at all. */
	case NeverConfigurable = 'neverConfigurable';

	/** The field is configurable, and hiding it costs the portal nothing worth telling. */
	case Configurable = 'configurable';

	/**
	 * The field is configurable, and the administrator is told what hiding it costs. The text of the
	 * warning is a language phrase of the declaration and may be missing; the field then behaves as
	 * {@see self::Configurable} - see
	 * {@see \Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldRegistry::getWarning()}.
	 */
	case ConfigurableWithWarning = 'configurableWithWarning';
}
