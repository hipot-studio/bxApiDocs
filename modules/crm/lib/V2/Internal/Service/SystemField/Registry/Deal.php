<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * The system fields of a deal, sorted by the classification of the product.
 *
 * Names of the classification are brought to the canonical ones: the deal renames six fields of the
 * modern dictionary, and the classification was written in the names of the card - `CREATED_BY_ID` and
 * `MODIFY_BY_ID` are `CREATED_BY` and `UPDATED_BY` here, `DATE_CREATE` and `DATE_MODIFY` are
 * `CREATED_TIME` and `UPDATED_TIME`, `MOVED_BY_ID` is `MOVED_BY`, `OBSERVER_IDS` is `OBSERVERS`.
 *
 * The links to the parent entities are the one group of rows that cannot be spelled out: a name of such
 * a field carries the id of a smart process of this very portal, so the rows are built from the same
 * source the dictionary of the factory reads them from. The classification of the product names them
 * (`PARENT_ID_*`) among the fields configurable with a warning.
 *
 * `PRODUCT_ROWS` stands apart: the product put it among the fields configurable with a warning and said
 * in the same line that the first iteration does not configure it. This release is that iteration, so
 * the row is never configurable here - a separate tab holding an entity of its own is not hidden by a
 * setting of a system field.
 *
 * Twelve more fields the classification calls configurable are never configurable here, by a decision of
 * the owner of the task made after it: the setting is opened from the field in the card, so a field the
 * card of a deal never shows gets none. Who created and changed the deal and the last activity are not
 * declared in the card at all; the external source comes only as a parameter of the integration that
 * creates the deal; the lead and the quote are bindings of the conversion rather than fields of the form;
 * the repeated deal is a mark in the title; the tax is shown in the totals of the products only.
 */
final class Deal implements SystemFieldDeclaration
{
	public function neverConfigurable(EntityType $entityType): array
	{
		$fields = [
			// The identity, the funnel, the stage and the money of a deal: the list, the kanban and the
			// counters are built on them, and the sum over a column of the kanban is computed from them.
			'ID',
			'TITLE',
			'CATEGORY_ID',
			'STAGE_ID',
			'PREVIOUS_STAGE_ID',
			'STAGE_SEMANTIC_ID',
			'IS_NEW',
			'CLOSED',
			'OPPORTUNITY',
			'CURRENCY_ID',
			'IS_MANUAL_OPPORTUNITY',
			'OPPORTUNITY_ACCOUNT',
			'ACCOUNT_CURRENCY_ID',
			'EXCH_RATE',
			'TAX_VALUE_ACCOUNT',
			'OPENED',
			'OBSERVERS',
			'ASSIGNED_BY_ID',
			'MOVED_BY',
			'MOVED_TIME',

			// The products of a deal: a tab and an entity of their own, out of the first iteration.
			'PRODUCT_ROWS',

			// The mark of a recurring deal: the section of the templates and the block of the recurrence
			// tell it anyway, and a card of a template read without it opens as an ordinary deal.
			'IS_RECURRING',

			// Containers and derived views: the setting is made on the fields the values live in.
			'UTM',
			'CONTACTS',
			'CONTACT_BINDINGS',

			// Service and computed fields the classification of the product does not mention. A field
			// stays here until the product moves it out knowingly.
			'WEBFORM_ID',
			'LAST_COMMUNICATION_CALL_TIME',
			'LAST_COMMUNICATION_EMAIL_TIME',
			'LAST_COMMUNICATION_IMOL_TIME',
			'LAST_COMMUNICATION_WEBFORM_TIME',

			// Named configurable by the classification of the product, while the card of a deal never shows
			// them, and the setting is opened from the card.
			'ADDITIONAL_INFO',
			'IS_RETURN_CUSTOMER',
			'IS_REPEATED_APPROACH',
			'TAX_VALUE',
			'QUOTE_ID',
			'LEAD_ID',
			'CREATED_BY',
			'UPDATED_BY',
			'ORIGINATOR_ID',
			'ORIGIN_ID',
			'LAST_ACTIVITY_TIME',
			'LAST_ACTIVITY_BY',
		];

		$repeatSaleAvailabilityChecker = Container::getInstance()->getRepeatSaleAvailabilityChecker();
		if ($repeatSaleAvailabilityChecker->isAvailable() && $repeatSaleAvailabilityChecker->hasPermission())
		{
			$fields[] = 'REPEAT_SALE_SEGMENT_ID';
		}

		return $fields;
	}

	public function configurable(EntityType $entityType): array
	{
		return [
			'TYPE_ID',
			'PROBABILITY',
			'COMMENTS',
			'SOURCE_ID',
			'SOURCE_DESCRIPTION',

			// The five columns of the utm tags are one setting of the product; the aggregate name `UTM`
			// is a derived view of them and is never configurable on its own.
			'UTM_SOURCE',
			'UTM_MEDIUM',
			'UTM_CAMPAIGN',
			'UTM_CONTENT',
			'UTM_TERM',
		];
	}

	public function configurableWithWarning(EntityType $entityType): array
	{
		// A row names the phrase of its warning, written into the language file of this class: what the
		// administrator has to know about the field once it is hidden, as the portal actually behaves.
		// Fields sharing that consequence share the phrase; a row carries null where hiding the field has
		// no consequence to tell, and the field is configurable with no warning shown.
		$fields = [
			'COMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_CLIENT',
			'CONTACT_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_CLIENT',
			'CONTACT_IDS' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_CLIENT',
			'MYCOMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_MY_COMPANY',
			'BEGINDATE' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_BEGINDATE',
			'CLOSEDATE' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_CLOSEDATE',
			'CREATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_CREATED_UPDATED',
			'UPDATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_CREATED_UPDATED',
			// In the card in the mode of the taxes by the location only.
			'LOCATION_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_LOCATION',
			'LAST_COMMUNICATION_TIME' => null,
		];

		// The links to the parent entities of a deal. The classification of the product counts them as one
		// setting of the group, so they share one warning.
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId());
		foreach (array_keys($parentFields) as $canonicalName)
		{
			$fields[$canonicalName] = 'CRM_V2_SYSTEM_FIELD_WARNING_DEAL_PARENT';
		}

		return $fields;
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}
}
