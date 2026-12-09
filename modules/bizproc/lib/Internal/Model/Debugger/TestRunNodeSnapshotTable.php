<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Debugger;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Query\Join;

/**
 * The private snapshot of the nodes of the very version a protected test run was started on, one per session:
 * it lives and goes with its session and is never a part of the trace or of the metadata of the session.
 */
final class TestRunNodeSnapshotTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_test_run_node_snapshot';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('DEBUG_SESSION_ID'))
				->configureSize(8)
				->configurePrimary()
				->configureRequired()
			,
			(new TextField('SNAPSHOT'))
				->configureRequired()
			,
			(new Reference(
				'SESSION',
				DebugSessionTable::class,
				Join::on('this.DEBUG_SESSION_ID', 'ref.ID'),
			))
				->configureJoinType(Join::TYPE_LEFT)
			,
		];
	}
}
