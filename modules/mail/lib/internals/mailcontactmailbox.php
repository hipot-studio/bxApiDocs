<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internals;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/**
 * A contact of the personal address book linked with a mailbox its owner wrote to the contact from. USER_ID repeats
 * the owner of the contact, so the links of a book with a mailbox are read by the index without the contacts.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_MailContactMailbox_Query query()
 * @method static EO_MailContactMailbox_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_MailContactMailbox_Result getById($id)
 * @method static EO_MailContactMailbox_Result getList(array $parameters = [])
 * @method static EO_MailContactMailbox_Entity getEntity()
 * @method static \Bitrix\Mail\Internals\EO_MailContactMailbox createObject($setDefaultValues = true)
 * @method static \Bitrix\Mail\Internals\EO_MailContactMailbox_Collection createCollection()
 * @method static \Bitrix\Mail\Internals\EO_MailContactMailbox wakeUpObject($row)
 * @method static \Bitrix\Mail\Internals\EO_MailContactMailbox_Collection wakeUpCollection($rows)
 */
class MailContactMailboxTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_mail_contact_mailbox';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('CONTACT_ID'))
				->configurePrimary()
			,
			(new IntegerField('MAILBOX_ID'))
				->configurePrimary()
			,
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new Reference('CONTACT', MailContactTable::class, Join::on('this.CONTACT_ID', 'ref.ID')))
				->configureJoinType(Join::TYPE_INNER)
			,
		];
	}
}
