<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox;

/**
 * The web interface address of a mailbox is stored as the user typed it. Only an absolute http(s) address
 * with a host may become a link; any other value is shown as escaped text or not shown at all.
 */
final class MailboxLinkPolicy
{
	public static function toSafeHref(?string $link): ?string
	{
		$link = trim((string)$link);
		if ($link === '')
		{
			return null;
		}

		$parts = parse_url($link);
		if (!is_array($parts))
		{
			return null;
		}

		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = trim((string)($parts['host'] ?? ''));
		if (!in_array($scheme, ['http', 'https'], true) || $host === '')
		{
			return null;
		}

		return $link;
	}
}
