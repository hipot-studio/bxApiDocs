<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

/**
 * An element of item.fields of the deal kanban card for a field of a related entity: the primary contact,
 * the company or a parent element. The frontend draws it by the "related" part, the value is always null.
 */
final class FieldDescriptorFactory
{
	public const OWNER_CONTACT = 'contact';
	public const OWNER_COMPANY = 'company';
	public const OWNER_PARENT = 'parent';

	private const CLIENT_FIELD_PREFIXES = [
		self::OWNER_CONTACT => 'CONTACT_',
		self::OWNER_COMPANY => 'COMPANY_',
	];

	private const CHANNELS = [
		'PHONE' => 'phone',
		'EMAIL' => 'email',
		'IM' => 'im',
		'WEB' => 'web',
	];

	/** Values of these fields of a client tell what they are by themselves: no label before them. */
	private const SELF_DESCRIPTIVE_CLIENT_FIELDS = [
		'PHONE',
		'EMAIL',
		'IM',
		'WEB',
		'POST',
		'FULL_NAME',
		'NAME',
		'LAST_NAME',
		'SECOND_NAME',
		'TITLE',
		'ADDRESS',
		'REG_ADDRESS',
	];

	private const SELF_DESCRIPTIVE_CLIENT_TYPES = ['address'];
	private const SELF_DESCRIPTIVE_PARENT_TYPES = ['address', 'url'];

	/**
	 * @param string $owner One of OWNER_* constants.
	 * @param string $fieldId Code of the field in the set of the card, e.g. CONTACT_PHONE or RELATED_1032_TITLE.
	 * @param string $fieldTitle Title of the field without the owner.
	 * @param string $fieldType Type of the field, case-insensitive.
	 * @param array<string|array{value: string, title?: string, href?: string}> $values Plain text values in the order
	 *     to show; href is the address a site leads to.
	 *
	 * @return array{code: string, value: null, html: false, related: array{owner: string, ownerEntityTypeId: int,
	 *     ownerId: int, ownerTitle: string, fieldTitle: string, label: string, channel: ?string,
	 *     values: list<array{value: string, title: string, href?: string}>}}|null Null when there is no value to show.
	 */
	public function create(
		string $owner,
		int $ownerEntityTypeId,
		int $ownerId,
		string $ownerTitle,
		string $fieldId,
		string $fieldTitle,
		string $fieldType,
		array $values,
	): ?array
	{
		$values = $this->normalizeValues($values);
		if (empty($values))
		{
			return null;
		}

		$fieldName = $this->getFieldName($owner, $fieldId);
		$fieldType = mb_strtolower($fieldType);

		return [
			'code' => $fieldId,
			'value' => null,
			'html' => false,
			'related' => [
				'owner' => $owner,
				'ownerEntityTypeId' => $ownerEntityTypeId,
				'ownerId' => $ownerId,
				'ownerTitle' => $ownerTitle,
				'fieldTitle' => $fieldTitle,
				'label' => $this->isSelfDescriptive($owner, $fieldName, $fieldType) ? '' : $fieldTitle,
				'channel' => $this->isClientOwner($owner) ? (self::CHANNELS[$fieldName] ?? null) : null,
				'values' => $values,
			],
		];
	}

	/**
	 * @return list<array{value: string, title: string, href?: string}>
	 */
	private function normalizeValues(array $values): array
	{
		$result = [];
		foreach ($values as $value)
		{
			$href = '';
			$valueType = '';
			if (is_array($value))
			{
				$text = trim((string)($value['value'] ?? ''));
				$title = trim((string)($value['title'] ?? ''));
				$valueType = is_string($value['valueType'] ?? null) ? $value['valueType'] : '';
				$href = is_string($value['href'] ?? null) ? trim($value['href']) : '';
			}
			else
			{
				$text = trim((string)$value);
				$title = '';
			}

			if ($text === '')
			{
				continue;
			}

			$item = [
				'value' => $text,
				'title' => $title !== '' ? $title : $text,
			];
			if ($href !== '')
			{
				$item['href'] = $href;
			}
			if ($valueType !== '')
			{
				$item['valueType'] = $valueType;
			}
			$result[] = $item;
		}

		return $result;
	}

	private function getFieldName(string $owner, string $fieldId): string
	{
		if ($owner === self::OWNER_PARENT)
		{
			return ParentFieldCode::parse($fieldId)['fieldName'] ?? $fieldId;
		}

		$prefix = self::CLIENT_FIELD_PREFIXES[$owner] ?? '';
		if ($prefix !== '' && str_starts_with($fieldId, $prefix))
		{
			return mb_substr($fieldId, mb_strlen($prefix));
		}

		return $fieldId;
	}

	private function isSelfDescriptive(string $owner, string $fieldName, string $fieldType): bool
	{
		if ($owner === self::OWNER_PARENT)
		{
			return in_array($fieldType, self::SELF_DESCRIPTIVE_PARENT_TYPES, true);
		}

		return
			in_array($fieldName, self::SELF_DESCRIPTIVE_CLIENT_FIELDS, true)
			|| in_array($fieldType, self::SELF_DESCRIPTIVE_CLIENT_TYPES, true)
		;
	}

	private function isClientOwner(string $owner): bool
	{
		return isset(self::CLIENT_FIELD_PREFIXES[$owner]);
	}
}
