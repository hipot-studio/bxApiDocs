<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * One stored rule of availability: an access code that may see the field addressed by $key in the
 * pipeline $categoryId, along the permission axis $permissionId.
 *
 * A rule is a single row and not the whole setting of a field: a field configured for three
 * addressees is three rules. The effective rule of a pipeline is assembled from them by
 * {@see \Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService}, which is also the only
 * place that knows the reader.
 *
 * Two values of a row are service ones rather than plain data, and nothing else marks the kind of a
 * row: {@see self::CATEGORY_ID_ALL} in $categoryId is the "all pipelines" level that pipelines
 * created later inherit, and {@see self::ACCESS_CODE_ALL} in $accessCode is the record that lifts
 * that level for one pipeline. A rule addressing everyone is never stored - its equivalent is having
 * no rules for the field at all.
 *
 * @internal
 */
final readonly class AvailabilityRule
{
	/**
	 * The pipeline-independent level of a setting. A pipeline with rules of its own overrides it; a
	 * pipeline without them inherits it.
	 *
	 * The value lies outside the range of the identifiers of pipelines, and that is why it is not 0: 0
	 * is the default pipeline of deals, contacts and companies, so a level stored under it would be the
	 * very same rows as the setting of that pipeline - hiding a field in the default pipeline alone
	 * would be inexpressible. -1 is what the module itself already means by "all pipelines".
	 */
	public const CATEGORY_ID_ALL = -1;

	/**
	 * The access code of the record that lifts {@see self::CATEGORY_ID_ALL} for one pipeline. It
	 * addresses no one, which is why it needs a value of its own instead of an empty string: an empty
	 * access code would read as a broken row rather than as a deliberate one.
	 */
	public const ACCESS_CODE_ALL = '*ALL*';

	/**
	 * The only permission axis of the first iteration. The column is a string so that the hierarchy of
	 * {@see \Bitrix\Main\Access\Permission\PermissionDictionary} - a parent path separated by dots -
	 * stays possible without changing the schema; the first iteration declares no hierarchy.
	 */
	public const PERMISSION_ID_VIEW = 'view';

	public function __construct(
		public SystemFieldKey $key,
		public int $categoryId,
		public string $permissionId,
		public string $accessCode,
		public int $value,
	)
	{
	}
}
