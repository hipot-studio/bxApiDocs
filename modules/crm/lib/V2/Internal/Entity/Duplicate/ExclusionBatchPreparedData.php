<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

use Bitrix\Crm\Controller\Autorun\Dto\PreparedData;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Dto\Caster;
use Bitrix\Crm\Dto\Validator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class ExclusionBatchPreparedData extends PreparedData
{
	protected bool $isCollectPropertiesFromParent = true;
	public int $ownerId;
	public string $mode;
	public int $maxExclusionId;
	public string $requestId;
	public array $entityIds = [];

	public function getCastByPropertyName(string $propertyName): ?Caster
	{
		return $propertyName === 'entityIds' ? new Caster\RawArrayCaster() : parent::getCastByPropertyName($propertyName);
	}

	protected function getValidators(array $fields): array
	{
		$validators = parent::getValidators($fields);
		$validators[] = new class($this) extends Validator {
			public function validate(array $fields): Result
			{
				$valid = is_int($fields['ownerId'] ?? null) && $fields['ownerId'] > 0
					&& is_int($fields['entityTypeId'] ?? null) && $fields['entityTypeId'] > 0
					&& in_array($fields['mode'] ?? null, ['page', 'all'], true)
					&& is_int($fields['maxExclusionId'] ?? null) && $fields['maxExclusionId'] >= 0
					&& is_string($fields['requestId'] ?? null) && $fields['requestId'] !== ''
					&& strlen($fields['requestId']) <= 128 && is_array($fields['entityIds'] ?? null)
				;
				$ids = is_array($fields['entityIds'] ?? null) ? $fields['entityIds'] : [];
				$valid = $valid && count($ids) <= 100;
				foreach ($ids as $id)
				{
					$valid = $valid && is_int($id) && $id > 0;
				}
				$valid = $valid && count($ids) === count(array_unique($ids));
				$valid = $valid && (($fields['mode'] ?? '') === 'page' ? $ids !== [] : $ids === []);

				return $valid ? new Result() : (new Result())->addError(new Error(
					ErrorCode::getGeneralError()->getMessage(), 'INVALID_ARGUMENT',
				));
			}
		};

		return $validators;
	}
}
