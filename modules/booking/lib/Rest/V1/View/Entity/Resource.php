<?php

declare(strict_types=1);

namespace Bitrix\Booking\Rest\V1\View\Entity;

use Bitrix\Rest\Integration\View\Attributes;
use Bitrix\Rest\Integration\View\DataType;
use Bitrix\Booking\Rest\V1\View\View;

class Resource extends View
{
	private const DEAL_CATEGORY_ID = 'DEAL_CATEGORY_ID';

	public function getFields(): array
	{
		return [
			'ID' => [
				'TYPE' => DataType::TYPE_INT,
				'ATTRIBUTES' => [
					Attributes::READONLY,
				],
			],
			'NAME' => [
				'TYPE' => DataType::TYPE_STRING,
				'ATTRIBUTES' => [
					Attributes::REQUIRED_ADD,
				],
			],
			'DESCRIPTION' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'TYPE_ID' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'IS_INFO_NOTIFICATION_ON' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'TEMPLATE_TYPE_INFO' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'INFO_NOTIFICATION_DELAY' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'IS_CANCELLATION_NOTIFICATION_ON' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'CANCELLATION_NOTIFICATION_DELAY' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'IS_CONFIRMATION_NOTIFICATION_ON' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'TEMPLATE_TYPE_CONFIRMATION' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'CONFIRMATION_NOTIFICATION_DELAY' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'CONFIRMATION_NOTIFICATION_REPETITIONS' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'CONFIRMATION_NOTIFICATION_REPETITIONS_INTERVAL' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'CONFIRMATION_COUNTER_DELAY' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'IS_REMINDER_NOTIFICATION_ON' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'TEMPLATE_TYPE_REMINDER' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'REMINDER_NOTIFICATION_DELAY' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'IS_FEEDBACK_NOTIFICATION_ON' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'TEMPLATE_TYPE_FEEDBACK' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'IS_DELAYED_NOTIFICATION_ON' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'TEMPLATE_TYPE_DELAYED' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'DELAYED_NOTIFICATION_DELAY' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'DELAYED_COUNTER_DELAY' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'SENDER_CODE' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'IS_MAIN' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			// an empty beginning means "from the current moment"
			'UNAVAILABLE_FROM' => [
				'TYPE' => DataType::TYPE_INT,
				'ATTRIBUTES' => [
					Attributes::READONLY,
				],
			],
			'UNAVAILABLE_UNTIL' => [
				'TYPE' => DataType::TYPE_INT,
				'ATTRIBUTES' => [
					Attributes::READONLY,
				],
			],
			'IS_OVERBOOKING_ALLOWED' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'IS_DEAL_CREATION_ENABLED' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'DEAL_CATEGORY_ID' => [
				'TYPE' => DataType::TYPE_INT,
			],
		];
	}

	public function getFilterFields(): array
	{
		return [
			'IS_MAIN' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'IS_OVERBOOKING_ALLOWED' => [
				'TYPE' => DataType::TYPE_BOOLEAN,
			],
			'TYPE_ID' => [
				'TYPE' => DataType::TYPE_INT,
			],
			'NAME' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'SEARCH_QUERY' => [
				'TYPE' => DataType::TYPE_STRING,
			],
			'DESCRIPTION' => [
				'TYPE' => DataType::TYPE_STRING,
			],
		];
	}

	public function getOrderFields(): array
	{
		return [
			'ID',
			'NAME',
		];
	}

	public function internalizeFieldsAdd($fields, $fieldsInfo = []): array
	{
		return $this->keepMalformedDealCategoryId($fields, parent::internalizeFieldsAdd($fields, $fieldsInfo));
	}

	public function internalizeFieldsUpdate($fields, $fieldsInfo = []): array
	{
		return $this->keepMalformedDealCategoryId($fields, parent::internalizeFieldsUpdate($fields, $fieldsInfo));
	}

	/**
	 * rest turns whatever comes under an int field into a number before booking sees it, so a funnel sent as
	 * "abc" would arrive as zero, which is the identifier of a real funnel. Such a value travels on untouched
	 * for the factory to refuse; an empty value keeps the conversion rest has always applied to it.
	 */
	private function keepMalformedDealCategoryId(array $fields, array $internalized): array
	{
		if (!array_key_exists(self::DEAL_CATEGORY_ID, $fields))
		{
			return $internalized;
		}

		$value = $fields[self::DEAL_CATEGORY_ID];
		$isWellFormed = $value === null
			|| $value === ''
			|| is_int($value)
			|| (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1)
		;

		if (!$isWellFormed)
		{
			$internalized[self::DEAL_CATEGORY_ID] = $value;
		}

		return $internalized;
	}
}
