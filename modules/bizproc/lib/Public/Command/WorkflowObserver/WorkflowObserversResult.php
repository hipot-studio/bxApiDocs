<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowObserver;

use Bitrix\Main\Result;

/**
 * The result of a changing operation of the observers of a process: the users the operation actually added and
 * removed, the user of a failed write whose change could not be checked, and the error codes of the operation.
 */
final class WorkflowObserversResult extends Result
{
	public const ERROR_FEATURE_DISABLED = 'FEATURE_DISABLED';
	public const ERROR_WORKFLOW_ID_EMPTY = 'WORKFLOW_ID_EMPTY';
	public const ERROR_WORKFLOW_NOT_FOUND = 'WORKFLOW_NOT_FOUND';
	public const ERROR_USER_ID_EMPTY = 'USER_ID_EMPTY';
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const ERROR_INVALID_CODE = 'INVALID_CODE';
	public const ERROR_USER_NOT_FOUND = 'USER_NOT_FOUND';
	public const ERROR_EMPTY_RESOLUTION = 'EMPTY_RESOLUTION';
	public const ERROR_LIMIT_EXCEEDED = 'LIMIT_EXCEEDED';
	public const ERROR_STORAGE_FAILURE = 'STORAGE_FAILURE';

	/** The most unique users one request may resolve into. */
	public const LIMIT = 500;

	/**
	 * @param list<int> $addedUserIds the users actually added, ascending
	 * @param list<int> $removedUserIds the users actually removed, ascending
	 * @param list<int> $uncertainUserIds the user of the failed call whose change could not be checked, ascending
	 */
	public function __construct(
		public readonly array $addedUserIds = [],
		public readonly array $removedUserIds = [],
		public readonly array $uncertainUserIds = [],
	)
	{
		parent::__construct();
	}
}
