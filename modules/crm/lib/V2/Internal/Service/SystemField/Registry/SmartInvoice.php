<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * The system fields of the smart invoice, sorted by the classification of the product.
 *
 * The invoice is a static entity type running on the engine of the smart processes, and it renames
 * nothing: its `getFieldsMap()` is empty, so the modern names are the only ones it has. The names the
 * classification of a lead or a deal uses for the same meanings - `MOVED_BY_ID`, `DATE_CREATE`,
 * `DATE_MODIFY`, `CREATED_BY_ID`, `MODIFY_BY_ID` - do not exist here at all; the rows are `MOVED_BY`,
 * `CREATED_TIME`, `UPDATED_TIME`, `CREATED_BY`, `UPDATED_BY`.
 *
 * Two names the classification counts among the fields nobody configures carry no row: neither
 * dictionary of the invoice knows `STAGE_SEMANTIC_ID` (the semantics of the stage) or `EXCH_RATE` (the
 * rate of the exchange), so no setting can be addressed to them - and an unknown field behaves exactly
 * as a field nobody configures. The invoice also keeps no multifield and no columns of the utm tags: the
 * aggregate `UTM` is the only name of that family it has, and a container is never configurable.
 *
 * `PRODUCT_ROWS` is brought in line with the deal and is never configurable here, although the
 * classification of the product prints it among the fields configurable with a warning. The reason the
 * product named for the deal - a separate tab holding an entity of its own - is a technical one and
 * holds for the invoice word for word: the products of an invoice live in the same subsystem of the
 * product rows and on the same tab, so the note that the first iteration does not configure them
 * describes the mechanism rather than one entity. The cost of the two possible mistakes decides the
 * rest: a setting the subsystem of the product rows may fail to honour leaks the value of a hidden
 * field, and the invariant of the feature is that such a value is absent from every point of output,
 * while a setting that is missing is a visible loss of one declared possibility and comes back as one
 * row. The product is asked to confirm it; returning the row to the configurable ones is one line here.
 *
 * `IS_RECURRING` is never configurable either, by a decision of the product made after the
 * classification: the mark of a recurring item is not hidden on any entity type. The count of the group
 * therefore reads 10 against the 12 of the product.
 *
 * The links to the parent entities are the one group of rows that cannot be spelled out: a name of such
 * a field carries the id of a smart process of this very portal, so the rows are built from the same
 * source the dictionary of the factory reads them from. The classification of the product names them
 * (`PARENT_ID_*`) among the fields configurable with a warning.
 *
 * Four more fields the classification calls configurable are never configurable here, by a decision of
 * the owner of the task made after it: the setting is opened from the field in the card, and the factory
 * of the invoice marks the tax, the CRM form and the last activity as not displayed whatever the settings
 * of the type are. The location stays configurable: the card shows it in the mode of the taxes by the
 * location.
 */
final class SmartInvoice implements SystemFieldDeclaration
{
	public function neverConfigurable(EntityType $entityType): array
	{
		return [
			// The identity, the funnel, the stage and the money of an invoice: the list, the kanban and the
			// counters are built on them, and the sum over a column of the kanban is computed from them.
			'ID',
			'TITLE',
			'CATEGORY_ID',
			'STAGE_ID',
			'PREVIOUS_STAGE_ID',
			'OPPORTUNITY',
			'CURRENCY_ID',
			'IS_MANUAL_OPPORTUNITY',
			'OPPORTUNITY_ACCOUNT',
			'ACCOUNT_CURRENCY_ID',
			'TAX_VALUE_ACCOUNT',
			'ASSIGNED_BY_ID',
			'OPENED',
			'OBSERVERS',
			'MOVED_BY',
			'MOVED_TIME',

			// The products of an invoice: a tab and an entity of their own, out of the first iteration,
			// exactly as with a deal.
			'PRODUCT_ROWS',

			// The mark of a recurring invoice is never hidden, exactly as with a deal: the block of the
			// recurrence tells it anyway.
			'IS_RECURRING',

			// Containers and derived views: the setting is made on the fields the values live in.
			'UTM',
			'CONTACTS',
			'CONTACT_BINDINGS',

			// The channels of the last communication. The classification of the product names the
			// aggregate only, so the rows of the channels keep the default mark.
			'LAST_COMMUNICATION_CALL_TIME',
			'LAST_COMMUNICATION_EMAIL_TIME',
			'LAST_COMMUNICATION_IMOL_TIME',
			'LAST_COMMUNICATION_WEBFORM_TIME',

			// Named configurable by the classification of the product, while the card of an invoice never
			// shows them, and the setting is opened from the card.
			'TAX_VALUE',
			'WEBFORM_ID',
			'LAST_ACTIVITY_TIME',
			'LAST_ACTIVITY_BY',
		];
	}

	public function configurable(EntityType $entityType): array
	{
		return [
			'XML_ID',
			'COMMENTS',
			'SOURCE_ID',
			'SOURCE_DESCRIPTION',
		];
	}

	public function configurableWithWarning(EntityType $entityType): array
	{
		// A row names the phrase of its warning, written into the language file of this class: what the
		// administrator has to know about the field once it is hidden, as the portal actually behaves.
		// A row carries null where the classification names the field and gives no reason for it, or
		// where hiding the field has no consequence to tell: the field is configurable and no warning is
		// shown.
		$fields = [
			'ACCOUNT_NUMBER' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_ACCOUNT_NUMBER',
			'MYCOMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_MY_COMPANY',
			'COMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_CLIENT',
			'CONTACT_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_CLIENT',
			'CONTACT_IDS' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_CLIENT',
			'BEGINDATE' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_DATES',
			'CLOSEDATE' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_CLOSEDATE',
			'CREATED_BY' => null,
			'UPDATED_BY' => null,
			'CREATED_TIME' => null,
			'UPDATED_TIME' => null,
			// In the card in the mode of the taxes by the location only.
			'LOCATION_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_SMART_INVOICE_LOCATION',
			'LAST_COMMUNICATION_TIME' => null,
		];

		// The links to the parent entities of an invoice. The classification of the product counts them as
		// one setting of the group and gives no reason for it, so they carry no warning either.
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId());
		foreach (array_keys($parentFields) as $canonicalName)
		{
			$fields[$canonicalName] = null;
		}

		return $fields;
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}
}
