<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateBlock;

use Bitrix\Bizproc\FieldType;

final class TemplateBlockFieldAdapter
{
	private const NATIVE_FIELDS = [
		'RandomStringActivity' => [
			'StringLength' => ['string_length', FieldType::INT, 'native-string-length'],
		],
		'TerminateActivity' => [
			'StateTitle' => ['state_title', FieldType::STRING, 'native-state-title'],
			'KillWorkflow' => ['kill_workflow', FieldType::BOOL, 'native-kill-workflow'],
		],
		'MailActivity' => [
			'MailSubject' => ['mail_subject', FieldType::STRING, 'native-mail-subject'],
		],
	];
	private const DESCRIPTOR_KEYS = [
		'Type' => true,
		'Multiple' => true,
		'Options' => true,
		'Settings' => true,
		'Subtype' => true,
		'subtype' => true,
		'AllowSelection' => true,
	];

	/**
	 * Describes only native fields whose expression carrier survives selection, save and reopen.
	 *
	 * @param string $activityType Native activity type.
	 * @param string $propertyKey Native stored property name.
	 * @param array $property Server-side form descriptor, before Getter/Setter are removed.
	 * @return array|null Capability, or null for an unconfirmed mapping.
	 */
	public static function buildCapability(string $activityType, string $propertyKey, array $property): ?array
	{
		$nativeField = self::NATIVE_FIELDS[$activityType][$propertyKey] ?? null;
		if ($nativeField === null)
		{
			return null;
		}

		[$fieldName, $type, $adapterId] = $nativeField;
		if (
			($property['FieldName'] ?? null) !== $fieldName
			|| ($property['Type'] ?? null) !== $type
			|| !empty($property['ReadOnly'])
			|| !empty($property['Multiple'])
			|| (array_key_exists('AllowSelection', $property) && $property['AllowSelection'] !== true)
			|| array_key_exists('Getter', $property)
			|| array_key_exists('Setter', $property)
		)
		{
			return null;
		}

		return [
			'fieldName' => $fieldName,
			'adapterId' => $adapterId,
			'descriptor' => array_intersect_key($property, self::DESCRIPTOR_KEYS),
			'canDeclareInput' => true,
		];
	}
}
