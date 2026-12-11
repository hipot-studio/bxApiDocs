<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Measure;

use Bitrix\Crm\V2\Internal\Access\Measure\MeasureAccess;
use Bitrix\Crm\V2\Internal\Integration\Catalog\Measure\MeasureFormGateway;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

class SaveMeasureCommand
{
	private const FIELDS = [
		'CODE',
		'MEASURE_TITLE',
		'SYMBOL_RUS',
		'SYMBOL_INTL',
		'SYMBOL_LETTER_INTL',
		'IS_DEFAULT',
	];

	public function __construct(
		private readonly MeasureAccess $access = new MeasureAccess(),
		private readonly MeasureFormGateway $gateway = new MeasureFormGateway(),
	)
	{
	}

	public function execute(string $measureId, array $fields): Result
	{
		if (!$this->access->canEdit())
		{
			return $this->error('ACCESS_DENIED');
		}

		$id = $this->parseId($measureId);
		if ($id === false)
		{
			return $this->error('INVALID_ID');
		}

		if ($id !== null)
		{
			try
			{
				if ($this->gateway->findById($id) === null)
				{
					return $this->error('NOT_FOUND');
				}
			}
			catch (\Throwable)
			{
				return $this->error('SAVE_FAILED');
			}
		}

		if (count($fields) !== count(self::FIELDS) || array_diff(array_keys($fields), self::FIELDS) !== [])
		{
			return $this->error('INVALID_PAYLOAD');
		}

		foreach (self::FIELDS as $field)
		{
			if (!array_key_exists($field, $fields) || !is_string($fields[$field]))
			{
				return $this->error('INVALID_PAYLOAD');
			}
		}

		if (!in_array($fields['IS_DEFAULT'], ['Y', 'N'], true))
		{
			return $this->error('INVALID_PAYLOAD');
		}

		$code = trim($fields['CODE']);
		if ($code === '')
		{
			return $this->error('REQUIRED', 'CODE');
		}

		if (preg_match('/^[0-9]+$/D', $code) !== 1 || !$this->fitsInt($code))
		{
			return $this->error('INVALID_CODE', 'CODE');
		}

		$fields['MEASURE_TITLE'] = trim($fields['MEASURE_TITLE']);
		if ($fields['MEASURE_TITLE'] === '')
		{
			return $this->error('REQUIRED', 'MEASURE_TITLE');
		}
		if (mb_strlen($fields['MEASURE_TITLE']) > 500)
		{
			return $this->error('TOO_LONG', 'MEASURE_TITLE');
		}
		foreach (['SYMBOL_RUS', 'SYMBOL_INTL', 'SYMBOL_LETTER_INTL'] as $field)
		{
			if (mb_strlen($fields[$field]) > 20)
			{
				return $this->error('TOO_LONG', $field);
			}
		}

		try
		{
			$otherId = $this->gateway->findIdByCode((int)$code);
			if ($otherId !== null && $otherId !== $id)
			{
				return $this->error('DUPLICATE_CODE', 'CODE');
			}
		}
		catch (\Throwable)
		{
			return $this->error('SAVE_FAILED');
		}

		$fields['CODE'] = (string)(int)$code;
		$result = $this->gateway->save($id, $fields);
		if (!$result->isSuccess())
		{
			return $this->error('SAVE_FAILED');
		}

		return $result;
	}

	private function parseId(string $measureId): int|false|null
	{
		if ($measureId === '0')
		{
			return null;
		}
		if (preg_match('/^[1-9][0-9]*$/D', $measureId) !== 1 || !$this->fitsInt($measureId))
		{
			return false;
		}

		return (int)$measureId;
	}

	private function fitsInt(string $decimal): bool
	{
		$significant = ltrim($decimal, '0');
		if ($significant === '')
		{
			return true;
		}

		$max = (string)PHP_INT_MAX;

		return strlen($significant) < strlen($max)
			|| (strlen($significant) === strlen($max) && strcmp($significant, $max) <= 0)
		;
	}

	private function error(string $code, ?string $field = null): Result
	{
		$message = Loc::getMessage('CRM_MEASURE_FORM_' . $code) ?: 'Unable to save measure';
		$data = $field === null ? [] : ['field' => $field];

		return (new Result())->addError(new Error($message, $code, $data));
	}
}
