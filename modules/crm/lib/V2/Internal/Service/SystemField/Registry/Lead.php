<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * The system fields of a lead, sorted by the classification of the product.
 *
 * Names of the classification are brought to the canonical ones: a lead renames eight fields of the
 * modern dictionary, and the classification was written in the names of the card - `STATUS_ID` is
 * `STAGE_ID` here, `STATUS_SEMANTIC_ID` is `STAGE_SEMANTIC_ID`, `DATE_CREATE` and `DATE_MODIFY` are
 * `CREATED_TIME` and `UPDATED_TIME`, `CREATED_BY_ID` and `MODIFY_BY_ID` are `CREATED_BY` and
 * `UPDATED_BY`, `MOVED_BY_ID` is `MOVED_BY`.
 *
 * The address of a lead is one setting over all of its columns, and the columns carry no canonical name
 * of their own, so the row is `ADDRESS` alone. The phone, the e-mail, the site and the messenger of the
 * classification are types of the multifield: the factory keeps them in the single field `FM`, and their
 * names reach the dictionary through the provider of the block of the multifields, together with the
 * service link the classification does not mention.
 *
 * The links to the parent entities are the one group of rows that cannot be spelled out: a name of such
 * a field carries the id of a smart process of this very portal, so the rows are built from the same
 * source the dictionary of the factory reads them from.
 *
 * Eight fields the classification calls configurable are never configurable here, by a decision of the
 * owner of the task made after it: the setting is opened from the field in the card, so a field the card
 * of a lead never shows gets none. Who created and changed the lead, the last activity and the date of
 * the closing are not declared in the card at all; the external source comes only as a parameter of the
 * integration that creates the lead; the repeated lead is a mark in the title.
 */
final class Lead implements SystemFieldDeclaration
{
	public function neverConfigurable(EntityType $entityType): array
	{
		$fields = [
			// The identity, the stage and the money of a lead: the list, the kanban and the counters are
			// built on them, and the sum over a column of the kanban is computed from them.
			'ID',
			'TITLE',
			'STAGE_ID',
			'STAGE_SEMANTIC_ID',
			'OPPORTUNITY',
			'CURRENCY_ID',
			'IS_MANUAL_OPPORTUNITY',
			'OPENED',
			'ASSIGNED_BY_ID',
			'HAS_PHONE',
			'HAS_EMAIL',
			'HAS_IMOL',
			'MOVED_BY',
			'MOVED_TIME',

			// The conversion carries these into fields of a contact and of a company nobody may hide - the
			// parts of the name of a contact and the title of a company - so hiding them here would hide
			// nothing.
			'HONORIFIC',
			'NAME',
			'SECOND_NAME',
			'LAST_NAME',
			'COMPANY_TITLE',

			// Containers and derived views: the setting is made on the fields the values live in.
			'FM',
			'UTM',
			'CONTACTS',
			'CONTACT_BINDINGS',

			// The types of the multifield the product never lets anybody hide.
			'PHONE',
			'LINK',

			// Service and computed fields the classification of the product does not mention. A field
			// stays here until the product moves it out knowingly.
			'FULL_NAME',
			'BIRTHDAY_SORT',
			'EXCH_RATE',
			'ACCOUNT_CURRENCY_ID',
			'OPPORTUNITY_ACCOUNT',
			'PRODUCT_ROWS',
			'WEBFORM_ID',
			'OBSERVERS',
			'LAST_COMMUNICATION_CALL_TIME',
			'LAST_COMMUNICATION_EMAIL_TIME',
			'LAST_COMMUNICATION_IMOL_TIME',
			'LAST_COMMUNICATION_WEBFORM_TIME',

			// Named configurable by the classification of the product, while the card of a lead never shows
			// them, and the setting is opened from the card.
			'CREATED_BY',
			'UPDATED_BY',
			'IS_RETURN_CUSTOMER',
			'DATE_CLOSED',
			'ORIGINATOR_ID',
			'ORIGIN_ID',
			'LAST_ACTIVITY_TIME',
			'LAST_ACTIVITY_BY',
		];

		// The links to the parent entities of a lead. The classification of the product says nothing
		// about them here - for a deal, an invoice and a smart process it does - so they keep the default
		// mark of an unclassified field.
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId());

		return array_merge($fields, array_keys($parentFields));
	}

	public function configurable(EntityType $entityType): array
	{
		return [
			'BIRTHDATE',
			'SOURCE_ID',
			'SOURCE_DESCRIPTION',
			'STATUS_DESCRIPTION',
			'POST',
			'COMMENTS',
			'WEB',
			'IM',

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
		return [
			'ADDRESS' => 'CRM_V2_SYSTEM_FIELD_WARNING_LEAD_ADDRESS',
			'CREATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_LEAD_CREATED_UPDATED',
			'UPDATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_LEAD_CREATED_UPDATED',
			'COMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_LEAD_CLIENT',
			'CONTACT_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_LEAD_CLIENT',
			'CONTACT_IDS' => 'CRM_V2_SYSTEM_FIELD_WARNING_LEAD_CLIENT',
			'LAST_COMMUNICATION_TIME' => null,
			'EMAIL' => 'CRM_V2_SYSTEM_FIELD_WARNING_LEAD_EMAIL',
		];
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}
}
