<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeElementType;
use Bitrix\Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider;

/**
 * Properties of a block that are a part of it rather than a setting: the journal names the part.
 */
final class BlockPartKinds
{
	private const KINDS = [
		UnifiedPanelDescriptorProvider::CONDITION_PROPERTY => TemplateChangeElementType::Condition,
		'FilterSettings' => TemplateChangeElementType::Filter,
		'FilterReturnPropertiesMap' => TemplateChangeElementType::Filter,
		UnifiedPanelDescriptorProvider::RELATIONS_PROPERTY => TemplateChangeElementType::Relations,
		'RelationReturnPropertiesMap' => TemplateChangeElementType::Relations,
		'Rules' => TemplateChangeElementType::Rules,
		UnifiedPanelDescriptorProvider::LINKS_PROPERTY => TemplateChangeElementType::Rules,
		UnifiedPanelDescriptorProvider::INPUT_NAMES_PROPERTY => TemplateChangeElementType::Rules,
		UnifiedPanelDescriptorProvider::OUTPUT_NAMES_PROPERTY => TemplateChangeElementType::Rules,
		'BaseSettingsAction' => TemplateChangeElementType::BaseSettings,
	];

	public static function of(string $propertyKey): ?TemplateChangeElementType
	{
		return self::KINDS[$propertyKey] ?? null;
	}
}
