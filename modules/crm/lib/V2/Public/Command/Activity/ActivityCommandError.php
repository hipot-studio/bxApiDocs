<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity;

/**
 * The codes a command of the activity domain refuses with. Every refusal is a failed {@see \Bitrix\Main\Result}
 * carrying one of them; a code the pipeline of the operation refused with comes out as it was.
 */
final class ActivityCommandError
{
	/** The activity does not exist, or the user may not perform the operation on it, or it lies outside the context. */
	public const NOT_FOUND = 'CRM_ACTIVITY_NOT_FOUND';

	/** The pipeline of a delete refused to remove the record of a call from a user administering none of its types. */
	public const ACCESS_DENIED = 'CRM_ACTIVITY_ACCESS_DENIED';

	/** The parent of a binding does not exist, or the user may not change it: one answer for both. */
	public const PARENT_ACCESS_DENIED = 'CRM_ACTIVITY_PARENT_ACCESS_DENIED';

	/** The binding a move starts from is not a binding of the activity. */
	public const BINDING_NOT_FOUND = 'CRM_ACTIVITY_BINDING_NOT_FOUND';

	/** The pipeline of an update refused to leave the activity without a binding. */
	public const WITHOUT_BINDINGS = 'CRM_ACTIVITY_WITHOUT_BINDINGS';

	/**
	 * A field of the write breaks a rule of its kind of activity. One error per field, the REST name of the field
	 * under the `field` key of its custom data.
	 */
	public const INVALID_FIELD = 'CRM_ACTIVITY_INVALID_FIELD';

	/** The activity is completed and is not changed any more. */
	public const COMPLETED = 'CRM_ACTIVITY_COMPLETED';

	private function __construct()
	{
	}
}
