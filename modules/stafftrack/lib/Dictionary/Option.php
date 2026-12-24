<?php

namespace Bitrix\StaffTrack\Dictionary;

enum Option: string
{
	case DEFAULT_MESSAGE = 'default_message';
	case DEFAULT_LOCATION = 'default_location';
	case DEFAULT_CUSTOM_LOCATION = 'default_custom_location';
	case SEND_MESSAGE = 'send_message';
	case SEND_GEO = 'send_geo';
	case TIMEZONE_OFFSET = 'timezone_offset';
	case LAST_SELECTED_DIALOG_ID = 'last_selected_dialog_id';
	case SELECTED_DEPARTMENT_ID = 'selected_department_id';
	case IS_FIRST_HELP_VIEWED = 'is_first_help_viewed';
	case TIMEMAN_INTEGRATION_ENABLED = 'timeman_integration_enabled';
	case CHECKIN_ONBOARDING_ENABLED = 'checkin_onboarding_enabled';
	case CHECKIN_ONBOARDING_BANNER_COUNT = 'checkin_onboarding_banner_count';
	case CHECKIN_ONBOARDING_BANNER_LAST_SHOWN_AT = 'checkin_onboarding_banner_last_shown_at';
	case CHECKIN_ONBOARDING_EMPLOYEE_SHOWN = 'checkin_onboarding_employee_shown';
	case CHECKIN_ONBOARDING_EMPLOYEE_AHA_RESUME = 'checkin_onboarding_employee_aha_resume';
	case CHECKIN_ONBOARDING_EMPLOYEE_GEO_AHA_STATE = 'checkin_onboarding_employee_geo_aha_state';
	case CHECKIN_PRESENCE_AHA_SHOWN = 'checkin_presence_aha_shown';
	case CHECKIN_GEO_PERMISSION_STATE = 'checkin_geo_permission_state';
	case CHECKIN_GEO_DECLINED_SCENARIOS = 'checkin_geo_declined_scenarios';
	case CHECKIN_GEO_DECLINED_COUNT = 'checkin_geo_declined_count';
	case CHECKIN_GEO_DECLINED_AT = 'checkin_geo_declined_at';
	case CHECKIN_HANDOFF_INTENT = 'checkin_handoff_intent';
	case WEB_PRESENCE_CONSENT = 'web_presence_consent';
	case WEB_PRESENCE_CONSENT_AT = 'web_presence_consent_at';
	case WEB_PRESENCE_POSTPONED_COUNT = 'web_presence_postponed_count';
	case WEB_PRESENCE_POSTPONED_AT = 'web_presence_postponed_at';
	case OFFICES_ONBOARDING_STAGE1_POPUP_SHOWN = 'offices_onboarding_stage1_popup_shown';
	case OFFICES_ONBOARDING_GENERAL_AHA_SHOWN = 'offices_onboarding_general_aha_shown';
	case OFFICES_ONBOARDING_MAP_HINT_SHOWN = 'offices_onboarding_map_hint_shown';
	case OFFICES_ONBOARDING_TAB_AHA_SHOWN = 'offices_onboarding_tab_aha_shown';
	case OFFICES_ONBOARDING_PROFILE_POPUP_SHOWN = 'offices_onboarding_profile_popup_shown';
	case OFFICES_ONBOARDING_OFFICES_VISITED = 'offices_onboarding_offices_visited';
	case DELIVERIES_ONBOARDING_INTRO_SHOWN = 'deliveries_onboarding_intro_shown';
	case DELIVERIES_ONBOARDING_WIZARD_PENDING_AT = 'deliveries_onboarding_wizard_pending_at';
	case DELIVERIES_ONBOARDING_WIZARD_CLOSED = 'deliveries_onboarding_wizard_closed';
	case DELIVERIES_ONBOARDING_DISTRIBUTE_AHA_SHOWN = 'deliveries_onboarding_distribute_aha_shown';
	case DELIVERIES_ONBOARDING_ISSUE_AHA_SHOWN = 'deliveries_onboarding_issue_aha_shown';
	case DELIVERIES_ONBOARDING_PRINT_AHA_SHOWN = 'deliveries_onboarding_print_aha_shown';
	case DELIVERIES_ONBOARDING_MARKS_AHA_SHOWN = 'deliveries_onboarding_marks_aha_shown';
	case DELIVERIES_ONBOARDING_BASES_AHA_SHOWN = 'deliveries_onboarding_bases_aha_shown';
	case AUTO_START_INTRO_POSTPONED_COUNT = 'auto_start_intro_postponed_count';
	case AUTO_START_INTRO_EPOCH = 'auto_start_intro_epoch';
	case AUTO_START_INTRO_SHOWN_DATE = 'auto_start_intro_shown_date';
	case AUTO_START_INTRO_ACKNOWLEDGED = 'auto_start_intro_acknowledged';
	case AUTO_START_NOTICE_COUNT = 'auto_start_notice_count';
	case AUTO_START_NOTICE_RECORD_ID = 'auto_start_notice_record_id';
	case AUTO_START_PROMO_SHOWN = 'auto_start_promo_shown';
}
