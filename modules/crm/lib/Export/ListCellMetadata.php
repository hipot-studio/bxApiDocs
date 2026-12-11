<?php

namespace Bitrix\Crm\Export;

use Bitrix\Crm\Service\Factory;

final class ListCellMetadata
{
	private array $kinds = [];
	private array $textColumns = [];
	private array $currencyFormats = [];

	/** Returns metadata for the values selected by legacy list serializers. */
	public static function forLegacy(int $entityTypeId): self
	{
		$metadata = new self();
		$classes = [
			\CCrmOwnerType::Lead => \CCrmLead::class,
			\CCrmOwnerType::Deal => \CCrmDeal::class,
			\CCrmOwnerType::Contact => \CCrmContact::class,
			\CCrmOwnerType::Company => \CCrmCompany::class,
			\CCrmOwnerType::Quote => \CCrmQuote::class,
		];
		$class = $classes[$entityTypeId];
		$metadata->addLegacyFields($class);
		foreach ([\CCrmContact::class => 'CONTACT_', \CCrmCompany::class => 'COMPANY_'] as $client => $prefix)
		{
			$metadata->addLegacyFields($client, $prefix);
			$metadata->kinds[$prefix . 'RAW_ID'] = CellKind::Number;
			$metadata->kinds[$prefix . 'WEBFORM_ID'] = CellKind::Text;
		}

		$textFields = [
			'ASSIGNED_BY', 'CREATED_BY', 'MODIFY_BY', 'CURRENCY_ID',
			'CONTACT_CREATED_BY_ID', 'CONTACT_MODIFY_BY_ID', 'CONTACT_ASSIGNED_BY_ID',
			'COMPANY_CREATED_BY_ID', 'COMPANY_MODIFY_BY_ID', 'COMPANY_ASSIGNED_BY_ID',
		];
		if ($entityTypeId !== \CCrmOwnerType::Lead)
		{
			$textFields = array_merge($textFields, ['COMPANY_ID', 'CONTACT_ID', 'MYCOMPANY_ID', 'CATEGORY_ID']);
		}
		foreach ($textFields as $fieldName)
		{
			$metadata->kinds[$fieldName] = CellKind::Text;
		}

		return $metadata;
	}

	/** Returns metadata for scalar factory fields and the list's display aliases. */
	public static function forItem(?Factory $factory): self
	{
		$metadata = new self();
		if ($factory)
		{
			foreach ($factory->getFieldsCollection() as $field)
			{
				$userField = $field->getUserField();
				if ($field->isUserField() && ($userField['USER_TYPE_ID'] ?? '') === 'string')
				{
					$metadata->textColumns[$field->getName()] = true;
				}
				$metadata->kinds[$field->getName()] = self::resolveKind(
					$field->isUserField() ? ($userField['USER_TYPE_ID'] ?? '') : $field->getType(),
					$field->isMultiple() || ($userField['MULTIPLE'] ?? 'N') === 'Y',
				);
			}
		}
		foreach (['CATEGORY_ID', 'COMPANY_ID', 'CONTACT_ID', 'MYCOMPANY_ID', 'CLIENT_INFO'] as $fieldName)
		{
			$metadata->kinds[$fieldName] = CellKind::Text;
		}
		foreach ([\CCrmContact::class => 'CONTACT_', \CCrmCompany::class => 'COMPANY_'] as $client => $prefix)
		{
			$metadata->addLegacyFields($client, $prefix);
			$metadata->kinds[$prefix . 'RAW_ID'] = CellKind::Number;
			$metadata->kinds[$prefix . 'ID'] = CellKind::Text;
			$metadata->kinds[$prefix . 'WEBFORM_ID'] = CellKind::Text;
		}
		$metadata->kinds['OPPORTUNITY_WITH_CURRENCY'] = CellKind::FormattedMoney;

		return $metadata;
	}

	/** Returns the semantic kind of the final exported column. */
	public function getKind(string $fieldName): CellKind
	{
		return match ($fieldName) {
			'PRODUCT_PRICE', 'PRODUCT_QUANTITY' => CellKind::Number,
			default => $this->kinds[$fieldName] ?? CellKind::Text,
		};
	}

	/** Returns whether the final exported column should preserve its value as text in Excel. */
	public function isTextColumn(string $fieldName): bool
	{
		return isset($this->textColumns[$fieldName])
			|| self::isCommunicationColumn($fieldName)
			|| self::isRequisiteSelector($fieldName);
	}

	/** Returns money contexts only for selected scalar money columns from unformatted row data. */
	public function getMoneyContexts(array $rawValues, array $selectedFields): array
	{
		$contexts = [];
		foreach ($selectedFields as $fieldName)
		{
			if ($this->getKind($fieldName) !== CellKind::FormattedMoney)
			{
				continue;
			}
			if ($fieldName === 'OPPORTUNITY_WITH_CURRENCY')
			{
				$contexts[$fieldName] = $this->getMoneyContext(
					$rawValues['OPPORTUNITY'] ?? null,
					(string)($rawValues['CURRENCY_ID'] ?? ''),
				);

				continue;
			}
			$value = $rawValues[$fieldName] ?? null;
			if (!is_string($value))
			{
				continue;
			}
			$parts = explode('|', $value);
			if (count($parts) === 2)
			{
				$contexts[$fieldName] = $this->getMoneyContext($parts[0], $parts[1], false);
			}
		}

		return $contexts;
	}

	/** Builds provenance from a raw amount, never from the formatted cell. */
	public function getMoneyContext(
		mixed $amount,
		string $currencyId,
		bool $useHideZero = true,
	): ?FormattedMoneyContext
	{
		if (
			!is_int($amount) && !is_float($amount)
			&& !(is_string($amount) && preg_match('/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/', $amount) === 1)
		)
		{
			return null;
		}
		if ($currencyId === '')
		{
			return null;
		}
		if (!array_key_exists($currencyId, $this->currencyFormats))
		{
			$this->currencyFormats[$currencyId] = \CCrmCurrency::GetCurrencyFormatParams($currencyId);
		}

		$format = $this->currencyFormats[$currencyId];
		if (!$useHideZero)
		{
			$format['HIDE_ZERO'] = 'N';
		}

		return new FormattedMoneyContext((float)$amount, $currencyId, $format);
	}

	private function addLegacyFields(string $class, string $prefix = ''): void
	{
		foreach ($class::GetFieldsInfo() as $fieldName => $field)
		{
			$this->kinds[$prefix . $fieldName] = self::resolveKind(
				($field['TYPE'] ?? '') === 'user' && $prefix === '' ? 'integer' : ($field['TYPE'] ?? ''),
				in_array(\CCrmFieldInfoAttr::Multiple, $field['ATTRIBUTES'] ?? [], true),
			);
		}
		global $USER_FIELD_MANAGER;
		foreach ($USER_FIELD_MANAGER->GetUserFields($class::$sUFEntityID) as $fieldName => $field)
		{
			if (($field['USER_TYPE_ID'] ?? '') === 'string')
			{
				$this->textColumns[$prefix . $fieldName] = true;
			}
			$this->kinds[$prefix . $fieldName] = self::resolveKind(
				$field['USER_TYPE_ID'] ?? '',
				($field['MULTIPLE'] ?? 'N') === 'Y',
			);
		}
	}

	private static function isCommunicationColumn(string $fieldName): bool
	{
		if (str_starts_with($fieldName, 'CONTACT_'))
		{
			$fieldName = substr($fieldName, strlen('CONTACT_'));
		}
		elseif (str_starts_with($fieldName, 'COMPANY_'))
		{
			$fieldName = substr($fieldName, strlen('COMPANY_'));
		}

		return $fieldName === 'PHONE'
			|| str_starts_with($fieldName, 'PHONE_')
			|| $fieldName === 'EMAIL'
			|| str_starts_with($fieldName, 'EMAIL_')
			|| $fieldName === 'WEB'
			|| str_starts_with($fieldName, 'WEB_')
			|| $fieldName === 'IM'
			|| str_starts_with($fieldName, 'IM_');
	}

	private static function isRequisiteSelector(string $fieldName): bool
	{
		return preg_match('/\\ARQ_(?:RQ_[A-Z0-9_]+|UF_[A-Z0-9_]+)\\|[0-9]+\\z/', $fieldName) === 1;
	}

	private static function resolveKind(string $type, bool $isMultiple): CellKind
	{
		if ($isMultiple)
		{
			return CellKind::Text;
		}

		return match ($type) {
			'integer', 'double' => CellKind::Number,
			'money' => CellKind::FormattedMoney,
			default => CellKind::Text,
		};
	}
}
