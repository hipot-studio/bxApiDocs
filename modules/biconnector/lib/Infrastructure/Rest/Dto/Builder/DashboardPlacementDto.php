<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\Builder;

use Bitrix\BIConnector\Infrastructure\Rest\Access\PlacementFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(PlacementFieldAccessProvider::class)]
final class DashboardPlacementDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public int $dashboardId;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_GROUPS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?array $groups;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_SCOPES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?array $scopes;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_SELECTED_GROUP_IDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?array $selectedGroupIds;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_CAN_CLEAR_GROUPS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $canClearGroups;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_CAN_MODIFY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $canModify;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_CAN_MODIFY_SCOPES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $canModifyScopes;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_PUBLISHED_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $published;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_REST_BUILDER_DASHBOARD_PLACEMENT_DTO_FIELD_CHANGED_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?bool $changed;
}
