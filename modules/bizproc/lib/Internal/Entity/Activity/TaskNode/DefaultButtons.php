<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Localization\Loc;

/**
 * C-DEFAULTS: the buttons a task node has until the author sets up its own. The one declaration of them:
 * the properties of the activity at runtime, the description of the node for the catalog and the settings
 * dialog of a block without the key `Buttons` read it here. The exits they lead to are {@see DefaultRules}.
 */
final class DefaultButtons
{
	public const APPROVE_ID = 'approve';
	public const REJECT_ID = 'reject';

	/**
	 * @return list<array{Id: string, Title: string, Style: string, Sort: int}> the wire shape of the
	 *     property `Buttons`
	 */
	public static function toArray(): array
	{
		return [
			[
				'Id' => self::APPROVE_ID,
				'Title' => Loc::getMessage('BIZPROC_TASK_NODE_DEFAULT_APPROVE') ?? 'Approve',
				'Style' => ButtonStyle::Success->value,
				'Sort' => 10,
			],
			[
				'Id' => self::REJECT_ID,
				'Title' => Loc::getMessage('BIZPROC_TASK_NODE_DEFAULT_REJECT') ?? 'Reject',
				'Style' => ButtonStyle::Danger->value,
				'Sort' => 20,
			],
		];
	}
}
