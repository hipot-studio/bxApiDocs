<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * The system fields of a commercial quote, sorted by the classification made for it by analogy with the
 * six entity types the product classified itself. The quote entered the scope after that classification
 * was written, so the layout below is ours and the product is asked to confirm it; the shape of every row
 * follows a decision the product did make for a neighbouring entity type.
 *
 * The quote renames seven names of the modern dictionary. Five are the usual ones - `STATUS_ID` is
 * `STAGE_ID`, `DATE_CREATE` and `DATE_MODIFY` are `CREATED_TIME` and `UPDATED_TIME`, `CREATED_BY_ID` and
 * `MODIFY_BY_ID` are `CREATED_BY` and `UPDATED_BY`. The other two are not columns at all: `COMPANY_BY`
 * and `LEAD_BY` are orm references over `COMPANY_ID` and `LEAD_ID`, and they reach the canonical
 * dictionary as `COMPANY` and `LEAD` - derived views, never configurable on their own.
 *
 * `OBSERVER_IDS` corrects the classification rather than follows it: the layout was written from the card
 * of the quote and states that a quote keeps no observers, while rest v3 does publish `observers` over
 * the column `OBSERVER_IDS`. The name is therefore part of the dictionary and, being unmentioned, is
 * never configurable.
 *
 * `CONTACTS` the layout counts inside the client block, and it stays never configurable all the same: it
 * is a derived view of the bindings, and the setting of the block is made on `CONTACT_ID` and
 * `CONTACT_IDS`. `UTM` is the same kind of name against the five columns of the utm tags.
 *
 * The layout spells the seven fields of "the last activity and the communications" out, unlike the
 * classification of the product, which names the setting only. The aggregate `LAST_COMMUNICATION_TIME` is
 * configurable with a warning, the four channels of the communication are not.
 *
 * Five fields the layout calls configurable are never configurable here, by a decision of the owner of
 * the task made after it, applied to the quote the same way as to the six classified entity types: the
 * setting is opened from the field in the card, and the factory of the quote marks the tax, the CRM form,
 * the last activity and the type of the payer - `TAX_VALUE`, `WEBFORM_ID`, `LAST_ACTIVITY_TIME`,
 * `LAST_ACTIVITY_BY`, `PERSON_TYPE_ID` - as not displayed unconditionally. The location stays
 * configurable: the card shows it in the mode of the taxes by the location.
 *
 * `PRODUCT_ROWS` is printed among the fields configurable with a warning and carries a note in the same
 * line that the first iteration does not configure it. The note wins over the group, exactly as with the
 * deal and the invoice: a separate tab holding an entity of its own is not hidden by a setting of a
 * system field.
 *
 * Two families of names carry no row at all, and neither is an omission. The client block of the printed
 * form (`CLIENT_TITLE`, `CLIENT_ADDR`, `CLIENT_CONTACT`, `CLIENT_EMAIL`, `CLIENT_PHONE`, `CLIENT_TP_ID`,
 * `CLIENT_TPA_ID`) lives in the legacy layer only and reaches neither dictionary, so a setting cannot be
 * addressed to it - the printed forms are a known limit of the first iteration anyway. And the fields the
 * six classified entity types have while the quote has none of them: the observers under that name,
 * `MOVED_BY` and `MOVED_TIME`, `SOURCE_ID` and `SOURCE_DESCRIPTION`, `XML_ID`, `ORIGINATOR_ID` and
 * `ORIGIN_ID`.
 *
 * The links to the parent entities are the one group of rows that cannot be spelled out: a name of such
 * a field carries the id of a smart process of this very portal, so the rows are built from the same
 * source the dictionary of the factory reads them from. The layout names them (`PARENT_ID_*`) among the
 * fields configurable with a warning.
 */
final class Quote implements SystemFieldDeclaration
{
	public function neverConfigurable(EntityType $entityType): array
	{
		return [
			// The identity, the stage and the money of a quote: the list, the counters and the sums in the
			// currency of the reports are built on them.
			'ID',
			'TITLE',
			'STAGE_ID',
			'CLOSED',
			'OPPORTUNITY',
			'CURRENCY_ID',
			'IS_MANUAL_OPPORTUNITY',
			'OPPORTUNITY_ACCOUNT',
			'ACCOUNT_CURRENCY_ID',
			'EXCH_RATE',
			'TAX_VALUE_ACCOUNT',
			'ASSIGNED_BY_ID',
			'OPENED',

			// The products of a quote: a tab and an entity of their own, out of the first iteration.
			'PRODUCT_ROWS',

			// Containers and derived views: the setting is made on the fields the values live in.
			'UTM',
			'CONTACTS',
			'CONTACT_BINDINGS',
			'COMPANY',
			'LEAD',

			// The observers of a quote, which the layout does not mention. A field stays here until the
			// product moves it out knowingly.
			'OBSERVER_IDS',

			// The channels of the last communication. The set keeps the aggregates of the family
			// configurable and the channels of it not, on every entity type.
			'LAST_COMMUNICATION_CALL_TIME',
			'LAST_COMMUNICATION_EMAIL_TIME',
			'LAST_COMMUNICATION_IMOL_TIME',
			'LAST_COMMUNICATION_WEBFORM_TIME',

			// Named configurable by the layout, while the card of a quote never shows them, and the setting is
			// opened from the card.
			'TAX_VALUE',
			'WEBFORM_ID',
			'LAST_ACTIVITY_TIME',
			'LAST_ACTIVITY_BY',
			'PERSON_TYPE_ID',
		];
	}

	public function configurable(EntityType $entityType): array
	{
		return [
			'COMMENTS',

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
			'QUOTE_NUMBER' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_NUMBER',
			'ACTUAL_DATE' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_ACTUAL_DATE',
			'BEGINDATE' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_DATES',
			'CLOSEDATE' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_DATES',
			'COMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_CLIENT',
			'CONTACT_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_CLIENT',
			'CONTACT_IDS' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_CLIENT',
			'MYCOMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_MY_COMPANY',
			'DEAL_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_DEAL',
			'LEAD_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_LEAD',
			'CREATED_BY' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_CREATED_UPDATED',
			'UPDATED_BY' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_CREATED_UPDATED',
			'CREATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_CREATED_UPDATED',
			'UPDATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_CREATED_UPDATED',
			// In the card in the mode of the taxes by the location only.
			'LOCATION_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_LOCATION',
			'LAST_COMMUNICATION_TIME' => null,

			// The document itself and what the portal prints it from. The text and the terms are printed,
			// and the printed forms are out of the first iteration, so the administrator has to learn that
			// before closing the access; the storage of the files never reaches the printed form as a value,
			// and there is nothing to warn about.
			'STORAGE_TYPE_ID' => null,
			'STORAGE_ELEMENT_IDS' => null,
			'CONTENT' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_PRINT',
			'TERMS' => 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_PRINT',
		];

		// The links to the parent entities of a quote. The layout counts them as one setting of the group,
		// so they share one warning.
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId());
		foreach (array_keys($parentFields) as $canonicalName)
		{
			$fields[$canonicalName] = 'CRM_V2_SYSTEM_FIELD_WARNING_QUOTE_PARENT';
		}

		return $fields;
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}
}
