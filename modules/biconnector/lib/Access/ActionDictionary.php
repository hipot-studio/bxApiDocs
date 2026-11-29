<?php

namespace Bitrix\BIConnector\Access;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;

final class ActionDictionary
{
	public const PREFIX = 'bic_';

	public const ACTION_BIC_ACCESS = 'bic_access';
	public const ACTION_BIC_SETTINGS_ACCESS = 'bic_settings_access';
	public const ACTION_BIC_SETTINGS_EDIT_RIGHTS = 'bic_settings_edit_rights';
	public const ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS = 'bic_settings_edit_table_rights';
	public const ACTION_BIC_SECTION_EDIT_DASHBOARD_RIGHTS = 'bic_section_edit_dashboard_rights';
	public const ACTION_BIC_SETTINGS_EDIT_ROW_RULES = 'bic_settings_edit_row_rules';
	public const ACTION_BIC_EXTERNAL_DASHBOARD_CONFIG = 'bic_external_dashboard_config';
	public const ACTION_BIC_EXTERNAL_DATA_ADD = 'bic_external_data_add';
	public const ACTION_BIC_SETTINGS_EDIT_SOURCE_RIGHTS = 'bic_settings_edit_source_rights';
	public const ACTION_BIC_SOURCE_USE = 'bic_source_use';
	public const ACTION_BIC_SOURCE_MANAGE = 'bic_source_manage';
	public const ACTION_BIC_DELETE_ALL_UNUSED_ELEMENTS = 'bic_delete_unused_elements';
	public const ACTION_BIC_DASHBOARD_VIEW = 'bic_dashboard_view';
	public const ACTION_BIC_DASHBOARD_EDIT = 'bic_dashboard_edit';
	public const ACTION_BIC_DASHBOARD_DELETE = 'bic_dashboard_delete';
	public const ACTION_BIC_DASHBOARD_EXPORT = 'bic_dashboard_export';
	public const ACTION_BIC_DASHBOARD_COPY = 'bic_dashboard_copy';
	public const ACTION_BIC_DASHBOARD_MODIFY_SETTINGS = 'bic_dashboard_modify_settings';
	public const ACTION_BIC_DASHBOARD_TAG_MODIFY = 'bic_tag_modify';
	public const ACTION_BIC_DASHBOARD_SHARE = 'bic_dashboard_share';
	public const ACTION_BIC_SHARE_CONTROL = 'bic_share_control';

	public const ACTION_BIC_TABLE_VIEW = 'bic_table_view';
	public const ACTION_BIC_TABLE_EDIT = 'bic_table_edit';
	public const ACTION_BIC_TABLE_EXPORT = 'bic_table_export';
	public const ACTION_BIC_TABLE_GROUP_MANAGE = 'bic_table_group_manage';

	/** @var string @deprecated */
	public const ACTION_BIC_GROUP_MODIFY = 'bic_group_modify';
	public const ACTION_BIC_DASHBOARD_CREATE = 'bic_create';


	public static function getActionPermissionMap(): array
	{
		return [
			self::ACTION_BIC_ACCESS => PermissionDictionary::BIC_ACCESS,
			self::ACTION_BIC_SETTINGS_ACCESS => PermissionDictionary::BIC_SETTINGS_ACCESS,
			self::ACTION_BIC_SETTINGS_EDIT_RIGHTS => PermissionDictionary::BIC_SETTINGS_EDIT_RIGHTS,
			self::ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS => PermissionDictionary::BIC_SETTINGS_EDIT_TABLE_RIGHTS,
			self::ACTION_BIC_SECTION_EDIT_DASHBOARD_RIGHTS => PermissionDictionary::BIC_SECTION_EDIT_DASHBOARD_RIGHTS,
			self::ACTION_BIC_SETTINGS_EDIT_ROW_RULES => PermissionDictionary::BIC_SETTINGS_EDIT_ROW_RULES,
			self::ACTION_BIC_EXTERNAL_DASHBOARD_CONFIG => PermissionDictionary::BIC_EXTERNAL_DASHBOARD_CONFIG,
			self::ACTION_BIC_EXTERNAL_DATA_ADD => PermissionDictionary::BIC_EXTERNAL_DATA_ADD,
			self::ACTION_BIC_SETTINGS_EDIT_SOURCE_RIGHTS => PermissionDictionary::BIC_SETTINGS_EDIT_SOURCE_RIGHTS,
			self::ACTION_BIC_DELETE_ALL_UNUSED_ELEMENTS => PermissionDictionary::BIC_DELETE_ALL_UNUSED_ELEMENTS,
			self::ACTION_BIC_DASHBOARD_VIEW => PermissionDictionary::BIC_DASHBOARD,
			self::ACTION_BIC_DASHBOARD_EDIT => PermissionDictionary::BIC_DASHBOARD,
			self::ACTION_BIC_DASHBOARD_MODIFY_SETTINGS => PermissionDictionary::BIC_DASHBOARD,
			self::ACTION_BIC_DASHBOARD_TAG_MODIFY => PermissionDictionary::BIC_DASHBOARD_TAG_MODIFY,
			self::ACTION_BIC_DASHBOARD_DELETE => PermissionDictionary::BIC_DASHBOARD,
			self::ACTION_BIC_DASHBOARD_EXPORT => PermissionDictionary::BIC_DASHBOARD,
			self::ACTION_BIC_DASHBOARD_COPY => PermissionDictionary::BIC_DASHBOARD,
			self::ACTION_BIC_DASHBOARD_SHARE => PermissionDictionary::BIC_DASHBOARD_SHARE,
			self::ACTION_BIC_SHARE_CONTROL => PermissionDictionary::BIC_SHARE_CONTROL,
			self::ACTION_BIC_TABLE_VIEW => PermissionDictionary::BIC_TABLE,
			self::ACTION_BIC_TABLE_EDIT => PermissionDictionary::BIC_TABLE,
			self::ACTION_BIC_TABLE_EXPORT => PermissionDictionary::BIC_TABLE,
		];
	}

	public static function getDashboardPermissionsMap(): array
	{
		return [
			self::ACTION_BIC_DASHBOARD_VIEW => PermissionDictionary::BIC_DASHBOARD_VIEW,
			self::ACTION_BIC_DASHBOARD_EDIT => PermissionDictionary::BIC_DASHBOARD_EDIT,
			self::ACTION_BIC_DASHBOARD_MODIFY_SETTINGS => PermissionDictionary::BIC_DASHBOARD_MODIFY_SETTINGS,
			self::ACTION_BIC_DASHBOARD_DELETE => PermissionDictionary::BIC_DASHBOARD_DELETE,
			self::ACTION_BIC_DASHBOARD_EXPORT => PermissionDictionary::BIC_DASHBOARD_EXPORT,
			self::ACTION_BIC_DASHBOARD_COPY => PermissionDictionary::BIC_DASHBOARD_COPY,
		];
	}

	public static function getTablePermissionsMap(): array
	{
		return [
			self::ACTION_BIC_TABLE_VIEW => PermissionDictionary::BIC_TABLE_VIEW,
			self::ACTION_BIC_TABLE_EDIT => PermissionDictionary::BIC_TABLE_EDIT,
			self::ACTION_BIC_TABLE_EXPORT => PermissionDictionary::BIC_TABLE_EXPORT,
		];
	}
}
