<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * The system fields of a company, sorted by the classification of the product.
 *
 * Names of the classification are brought to the canonical ones: the company renames seven fields of
 * the modern dictionary, and the classification was written in the names of the card - `COMPANY_TYPE` is
 * `TYPE_ID` here, `CONTACT_ID` is `CONTACT_IDS`, `DATE_CREATE` and `DATE_MODIFY` are `CREATED_TIME` and
 * `UPDATED_TIME`, `CREATED_BY_ID` and `MODIFY_BY_ID` are `CREATED_BY` and `UPDATED_BY`, `OBSERVER_IDS`
 * is `OBSERVERS`.
 *
 * Both addresses of a company are one setting each over all of their columns, and the columns carry no
 * canonical name of their own, so the rows are `ADDRESS` and `ADDRESS_LEGAL` alone; `REG_ADDRESS` of the
 * classification is the second legacy spelling of the legal one. The phone, the e-mail, the site and the
 * messenger of the classification are types of the multifield: the factory keeps them in the single field
 * `FM`, and their names reach the dictionary through the provider of the block of the multifields,
 * together with the service link the classification does not mention.
 *
 * `CURRENCY_ID` of a company belongs to the annual revenue rather than to a sum of its own, and the
 * product hides the pair together, so both rows sit in the same group.
 *
 * The links to the parent entities are the one group of rows that cannot be spelled out: a name of such
 * a field carries the id of a smart process of this very portal, so the rows are built from the same
 * source the dictionary of the factory reads them from.
 *
 * Ten fields the classification calls configurable are never configurable here, by a decision of the
 * owner of the task made after it: the setting is opened from the field in the card, so a field the card
 * of a company never shows gets none. Who created and changed the company and the last activity are not
 * declared in the card at all; the external source comes only as a parameter of the integration that
 * creates the company; the lead is a binding of the conversion rather than a field of the form; "my
 * company" is a mode of the card, and the declaration of its field there is commented out. The legal
 * address is declared only in the mode of the outmoded fields of the address, and the card keeps that
 * mode switched off for good (`enableOutmodedFields` of `crm.company.details` is a literal false).
 */
final class Company implements SystemFieldDeclaration
{
	public function neverConfigurable(EntityType $entityType): array
	{
		$fields = [
			// The identity of a company and who works with it: the list, the search and the counters are
			// built on them.
			'ID',
			'TITLE',
			'OPENED',
			'ASSIGNED_BY_ID',
			'HAS_PHONE',
			'HAS_EMAIL',
			'HAS_IMOL',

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
			'CATEGORY_ID',
			'OBSERVERS',
			'WEBFORM_ID',
			'LAST_COMMUNICATION_CALL_TIME',
			'LAST_COMMUNICATION_EMAIL_TIME',
			'LAST_COMMUNICATION_IMOL_TIME',
			'LAST_COMMUNICATION_WEBFORM_TIME',

			// Named configurable by the classification of the product, while the card of a company never
			// shows them, and the setting is opened from the card.
			'IS_MY_COMPANY',
			'CREATED_BY',
			'UPDATED_BY',
			'LEAD_ID',
			'ORIGINATOR_ID',
			'ORIGIN_ID',
			'ORIGIN_VERSION',
			'LAST_ACTIVITY_TIME',
			'LAST_ACTIVITY_BY',
			'ADDRESS_LEGAL',
		];

		// The links to the parent entities of a company. The classification of the product says nothing
		// about them here - for a deal, an invoice and a smart process it does - so they keep the default
		// mark of an unclassified field.
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId());

		return array_merge($fields, array_keys($parentFields));
	}

	public function configurable(EntityType $entityType): array
	{
		return [
			'TYPE_ID',
			'LOGO',
			'INDUSTRY',
			'EMPLOYEES',
			'COMMENTS',

			// The old text field of the bank details, and the address, whose values are read from the
			// addresses of the requisites rather than kept in the company. The classification put them among
			// the fields with a caveat; the requisites are another entity the setting does not touch, so
			// there is nothing about them to warn of.
			'BANKING_DETAILS',
			'ADDRESS',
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
			'REVENUE' => 'CRM_V2_SYSTEM_FIELD_WARNING_COMPANY_REVENUE',
			'CURRENCY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_COMPANY_REVENUE',
			'CREATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_COMPANY_CREATED_UPDATED',
			'UPDATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_COMPANY_CREATED_UPDATED',
			'CONTACT_IDS' => 'CRM_V2_SYSTEM_FIELD_WARNING_COMPANY_CONTACT',
			'LAST_COMMUNICATION_TIME' => null,
			'EMAIL' => 'CRM_V2_SYSTEM_FIELD_WARNING_COMPANY_EMAIL',
		];
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}
}
