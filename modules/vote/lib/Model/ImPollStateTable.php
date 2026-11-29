<?php

declare(strict_types=1);

namespace Bitrix\Vote\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\IntegerField;

final class ImPollStateTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_vote_im_state';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('VOTE_ID'))->configurePrimary(),
			(new IntegerField('CYCLE_VERSION'))->configureDefaultValue(0),
			(new IntegerField('STATE_VERSION'))->configureDefaultValue(0),
			(new BooleanField('PROTOCOL_ENABLED'))->configureValues('N', 'Y')->configureDefaultValue(true),
		];
	}
}
