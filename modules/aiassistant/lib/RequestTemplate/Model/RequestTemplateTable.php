<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\OneToMany;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Query\Join;

/**
 * A record of the request template catalog. System and personal records share this table and are
 * told apart by TYPE, so one query serves both.
 *
 * TEMPLATE_KEY, not ID, is the id of the launch contract: user states are bound to the key and
 * survive a reload of the system set, which rewrites rows but keeps their keys.
 */
class RequestTemplateTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_request_template';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new StringField('TEMPLATE_KEY'))
				->configureSize(100)
				->configureRequired(),
			(new StringField('TYPE'))
				->configureSize(20)
				->configureRequired(),
			// Zero for a system record: it has no owner.
			(new IntegerField('OWNER_ID'))
				->configureRequired()
				->configureDefaultValue(0),
			(new IntegerField('VERSION'))
				->configureRequired()
				->configureDefaultValue(1),
			(new StringField('INSTRUCTION_HASH'))
				->configureSize(32)
				->configureNullable(),
			(new StringField('CLUSTER_CODE'))
				->configureSize(100)
				->configureNullable(),
			(new IntegerField('SORT'))
				->configureRequired()
				->configureDefaultValue(500),
			(new BooleanField('IS_NEW'))
				->configureValues('N', 'Y')
				->configureDefaultValue('N'),
			(new BooleanField('IS_ACTIVE'))
				->configureValues('N', 'Y')
				->configureDefaultValue('Y'),
			(new BooleanField('IS_RECOMMENDED'))
				->configureValues('N', 'Y')
				->configureDefaultValue('N'),
			// A comma separated list wrapped in commas (",chat_main,chat_sidebar,"): only that shape
			// lets a LIKE match a whole element instead of a substring of a foreign one.
			(new StringField('SURFACES'))
				->configureSize(255)
				->configureNullable(),
			(new DatetimeField('DATE_CREATE'))
				->configureRequired(),
			(new DatetimeField('DATE_MODIFY'))
				->configureNullable(),
			new OneToMany('TEXTS', RequestTemplateTextTable::class, 'TEMPLATE'),
			// Left, because a record outside any cluster is a normal record and must not fall out
			// of the catalog together with its missing cluster.
			(new Reference(
				'CLUSTER',
				RequestTemplateClusterTable::class,
				Join::on('this.CLUSTER_CODE', 'ref.CODE'),
			))
				->configureJoinType(Join::TYPE_LEFT),
		];
	}
}
