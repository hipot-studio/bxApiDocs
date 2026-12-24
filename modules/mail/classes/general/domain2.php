<?php

/**
 * IMAP endpoint for existing Yandex domain mailboxes.
 */
class CMailDomain2
{
	public static function getImapData()
	{
		return array(
			'server' => 'imap.yandex.ru',
			'port'   => 993,
			'secure' => 'Y',
		);
	}

}
