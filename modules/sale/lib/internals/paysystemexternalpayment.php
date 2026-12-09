<?php

namespace Bitrix\Sale\Internals;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\DecimalField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Sale\PaySystem\Polling\ExternalPayment;

/**
 * Payments registered in external payment systems and polled for their status.
 */
class PaySystemExternalPaymentTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_sale_pay_system_external_payment';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('PAY_SYSTEM_ID'))
				->configureRequired()
			,
			(new IntegerField('PAYMENT_ID'))
				->configureRequired()
			,
			(new StringField('EXTERNAL_ID'))
				->configureRequired()
				->configureSize(250)
			,
			(new StringField('URL'))
				->configureSize(500)
				->configureDefaultValue('')
			,
			(new DecimalField('SUM'))
				->configureRequired()
				->configurePrecision(18)
				->configureScale(2)
			,
			(new StringField('CURRENCY'))
				->configureRequired()
				->configureSize(3)
			,
			(new DatetimeField('DATE_CREATE'))
				->configureRequired()
			,
			(new DatetimeField('DATE_EXPIRE'))
				->configureNullable()
			,
			(new StringField('STATE'))
				->configureRequired()
				->configureSize(10)
				->configureDefaultValue(ExternalPayment::STATE_ACTIVE)
			,
			(new DatetimeField('NEXT_CHECK'))
				->configureRequired()
			,
			(new IntegerField('FAIL_COUNT'))
				->configureDefaultValue(0)
			,
			(new ArrayField('DATA'))
				->configureNullable()
				->configureSerializationJson()
			,
		];
	}
}
