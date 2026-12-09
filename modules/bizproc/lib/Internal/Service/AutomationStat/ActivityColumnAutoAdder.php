<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

/**
 * Appends the column of the activity to the views of the grid a user saved, once in the life of the user.
 *
 * The addition itself is made by GridColumnsAutoAdder: the column goes to the end of every view with columns
 * of its own, a view without them and the common view of an administrator are left as they are, and a column
 * hidden after the mark is set is not brought back.
 */
final class ActivityColumnAutoAdder
{
	public const MARK_OPTION = 'template_processes_activity_column_added';
	public const FORGOTTEN_COLUMNS_MARK_OPTION = 'template_processes_forgotten_columns_added';

	private readonly GridColumnsAutoAdder $autoAdder;

	public function __construct(string $gridId, string $columnId)
	{
		$this->autoAdder = new GridColumnsAutoAdder($gridId, [$columnId], self::MARK_OPTION);
	}

	public function addOnce(int $userId): void
	{
		$this->autoAdder->addOnce($userId);
	}
}
