<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

/**
 * Palette a user label may be painted with. Case values are stored in b_mail_user_label.COLOR and
 * travel to the client as is, so they must stay within 32 chars and never change. The server owns
 * which codes are allowed; the color behind a code and its name belong to the client
 * (mail.label.core). An empty or unknown stored value reads as DEFAULT.
 */
enum LabelColor: string
{
	case Green = 'green';
	case Blue = 'blue';
	case Cyan = 'cyan';
	case Teal = 'teal';
	case Orange = 'orange';
	case Brown = 'brown';
	case Red = 'red';
	case Pink = 'pink';
	case Violet = 'violet';
	case Gray = 'gray';

	public const DEFAULT = self::Blue;

	public static function resolve(?string $code): self
	{
		return ($code === null ? null : self::tryFrom($code)) ?? self::DEFAULT;
	}
}
