<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Registry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * The system fields of a contact, sorted by the classification of the product.
 *
 * Names of the classification are brought to the canonical ones: the contact renames four fields of the
 * modern dictionary, and the classification was written in the names of the card - `CREATED_BY_ID` and
 * `MODIFY_BY_ID` are `CREATED_BY` and `UPDATED_BY` here, `DATE_CREATE` and `DATE_MODIFY` are
 * `CREATED_TIME` and `UPDATED_TIME`.
 *
 * The address of a contact is one setting over all of its columns, and the columns carry no canonical
 * name of their own, so the row is `ADDRESS` alone. The phone, the e-mail, the site and the messenger of
 * the classification are types of the multifield: the factory keeps them in the single field `FM`, and
 * their names reach the dictionary through the provider of the block of the multifields, together with the
 * service link the classification does not mention.
 *
 * `FACE_ID` the classification counts among the fields nobody configures, and it carries no row: neither
 * dictionary of a contact knows the name, so no setting can be addressed to it - and an unknown field
 * behaves exactly as a field nobody configures.
 *
 * The links to the parent entities are the one group of rows that cannot be spelled out: a name of such
 * a field carries the id of a smart process of this very portal, so the rows are built from the same
 * source the dictionary of the factory reads them from.
 *
 * Eight fields the classification calls configurable are never configurable here, by a decision of the
 * owner of the task made after it: the setting is opened from the field in the card, so a field the card
 * of a contact never shows gets none. Who created and changed the contact and the last activity are not
 * declared in the card at all; the external source comes only as a parameter of the integration that
 * creates the contact; the lead is a binding of the conversion rather than a field of the form.
 */
final class Contact implements SystemFieldDeclaration
{
	public function neverConfigurable(EntityType $entityType): array
	{
		$fields = [
			// The title of a contact is assembled from the parts of its name, and the list and the search
			// show that title: hiding a part would hide nothing.
			'ID',
			'HONORIFIC',
			'NAME',
			'SECOND_NAME',
			'LAST_NAME',
			'FULL_NAME',
			'BIRTHDAY_SORT',
			'OPENED',
			'ASSIGNED_BY_ID',
			'HAS_PHONE',
			'HAS_EMAIL',
			'HAS_IMOL',

			// Containers and derived views: the setting is made on the fields the values live in.
			'FM',
			'UTM',
			'COMPANIES',
			'COMPANY_BINDINGS',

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

			// Named configurable by the classification of the product, while the card of a contact never
			// shows them, and the setting is opened from the card.
			'CREATED_BY',
			'UPDATED_BY',
			'LEAD_ID',
			'ORIGINATOR_ID',
			'ORIGIN_ID',
			'ORIGIN_VERSION',
			'LAST_ACTIVITY_TIME',
			'LAST_ACTIVITY_BY',
		];

		// The links to the parent entities of a contact. The classification of the product says nothing
		// about them here - for a deal, an invoice and a smart process it does - so they keep the default
		// mark of an unclassified field.
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsInfo($entityType->getId());

		return array_merge($fields, array_keys($parentFields));
	}

	public function configurable(EntityType $entityType): array
	{
		return [
			'PHOTO',
			'TYPE_ID',
			'SOURCE_ID',
			'SOURCE_DESCRIPTION',
			'POST',
			'COMMENTS',

			// The address is read from the address of the requisites rather than kept in the contact. The
			// classification put it among the fields with a caveat; the requisites are another entity the
			// setting does not touch, so there is nothing about them to warn of.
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
			'BIRTHDATE' => null,
			'EXPORT' => 'CRM_V2_SYSTEM_FIELD_WARNING_CONTACT_EXPORT',
			'CREATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_CONTACT_CREATED_UPDATED',
			'UPDATED_TIME' => 'CRM_V2_SYSTEM_FIELD_WARNING_CONTACT_CREATED_UPDATED',
			'COMPANY_ID' => 'CRM_V2_SYSTEM_FIELD_WARNING_CONTACT_COMPANY',
			'COMPANY_IDS' => 'CRM_V2_SYSTEM_FIELD_WARNING_CONTACT_COMPANY',
			'LAST_COMMUNICATION_TIME' => null,
			'EMAIL' => 'CRM_V2_SYSTEM_FIELD_WARNING_CONTACT_EMAIL',
		];
	}

	public function descriptionStopList(EntityType $entityType): array
	{
		// The composition belongs to the block of the descriptions of system fields.
		return [];
	}
}
