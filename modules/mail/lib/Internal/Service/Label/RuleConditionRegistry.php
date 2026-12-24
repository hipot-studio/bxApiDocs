<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Main\Localization\Loc;

/**
 * Single source of truth about auto-label rule conditions: which types exist, what kind of value
 * each of them carries, how that value is validated and normalized and how the condition is
 * checked against a message. The condition constructor is fed from here, so the set of conditions
 * cannot drift between the client and the server.
 *
 * A condition may only rest on a feature the message defines by itself and never changes
 * afterwards. A feature whose answer depends on the moment of the check would make the same rule
 * assign a label today and skip it tomorrow, so "is read" and "has a CRM binding" are not here.
 *
 * Checks are pure: the caller prepares the whole message context, nothing is read from the
 * database or the network.
 *
 * @phpstan-type MessageContext array{
 *     senderEmail: string,
 *     recipientEmails: string[],
 *     subject: string,
 *     hasAttachments: bool,
 * }
 */
class RuleConditionRegistry
{
	public const VALUE_TYPE_EMAIL = 'email';
	public const VALUE_TYPE_DOMAIN = 'domain';
	public const VALUE_TYPE_STRING = 'string';
	public const VALUE_TYPE_BOOL = 'bool';

	public const BOOL_YES = 'Y';
	public const BOOL_NO = 'N';

	/**
	 * Mirrors b_mail_user_label_rule_cond.VALUE.
	 */
	public const VALUE_MAX_LENGTH = 255;

	public function getValueType(RuleConditionType $type): string
	{
		return match ($type)
		{
			RuleConditionType::Sender, RuleConditionType::Recipient => self::VALUE_TYPE_EMAIL,
			RuleConditionType::SenderDomain => self::VALUE_TYPE_DOMAIN,
			RuleConditionType::SubjectContains => self::VALUE_TYPE_STRING,
			RuleConditionType::HasAttachments => self::VALUE_TYPE_BOOL,
		};
	}

	/**
	 * Applied before both validation and storage, so a value that passed the check is stored as is.
	 */
	public function normalizeValue(RuleConditionType $type, string $value): string
	{
		$value = $this->trimValue($value);
		if ($type === RuleConditionType::SenderDomain)
		{
			return $this->trimValue(ltrim($value, '@'));
		}

		return $this->getValueType($type) === self::VALUE_TYPE_BOOL ? mb_strtoupper($value) : $value;
	}

	private function trimValue(string $value): string
	{
		return preg_replace(
			'/^[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+|[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+$/u',
			'',
			$value,
		) ?? '';
	}

	public function isValueValid(RuleConditionType $type, string $value): bool
	{
		$value = $this->normalizeValue($type, $value);
		if ($value === '' || mb_strlen($value) > self::VALUE_MAX_LENGTH)
		{
			return false;
		}

		return match ($this->getValueType($type))
		{
			self::VALUE_TYPE_EMAIL => $this->isEmail($value),
			self::VALUE_TYPE_DOMAIN => $this->isDomain($value),
			self::VALUE_TYPE_BOOL => $value === self::BOOL_YES || $value === self::BOOL_NO,
			self::VALUE_TYPE_STRING => true,
			default => false,
		};
	}

	/**
	 * Address and subject comparisons ignore case on both sides: the stored value keeps the case
	 * the user typed, and a message never repeats it exactly. The sender domain holds for its
	 * subdomains too.
	 *
	 * @param MessageContext $message
	 */
	public function matchesCondition(RuleConditionType $type, string $value, array $message): bool
	{
		$value = $this->normalizeValue($type, $value);
		if ($value === '')
		{
			return false;
		}

		return match ($type)
		{
			RuleConditionType::Sender => $this->equalsIgnoringCase($value, (string)($message['senderEmail'] ?? '')),
			RuleConditionType::SenderDomain => $this->coversDomain($value, $this->senderDomain($message)),
			RuleConditionType::SubjectContains => mb_stripos((string)($message['subject'] ?? ''), $value) !== false,
			RuleConditionType::Recipient => $this->hasRecipient($value, $message),
			RuleConditionType::HasAttachments => $this->hasAttachments($message) === ($value === self::BOOL_YES),
		};
	}

	/**
	 * Payload of the condition constructor: every type known to the server, titles and hints included.
	 *
	 * @return array<int, array{type: string, valueType: string, title: string, hint: string}>
	 */
	public function getTypeDescriptions(): array
	{
		$descriptions = [];
		foreach (RuleConditionType::cases() as $type)
		{
			$descriptions[] = [
				'type' => $type->value,
				'valueType' => $this->getValueType($type),
				'title' => (string)Loc::getMessage($this->getTitleKey($type)),
				'hint' => $this->getHint($type),
			];
		}

		return $descriptions;
	}

	/**
	 * What the name of the condition does not say. The line travels from the same registry that decides
	 * the behaviour, so it cannot promise the user something the check does not do.
	 */
	private function getHint(RuleConditionType $type): string
	{
		$key = match ($type)
		{
			RuleConditionType::SenderDomain => 'MAIL_LABEL_RULE_CONDITION_HINT_SENDER_DOMAIN',
			RuleConditionType::Sender,
			RuleConditionType::SubjectContains,
			RuleConditionType::Recipient,
			RuleConditionType::HasAttachments => null,
		};

		return $key === null ? '' : (string)Loc::getMessage($key);
	}

	private function getTitleKey(RuleConditionType $type): string
	{
		return match ($type)
		{
			RuleConditionType::Sender => 'MAIL_LABEL_RULE_CONDITION_SENDER',
			RuleConditionType::SenderDomain => 'MAIL_LABEL_RULE_CONDITION_SENDER_DOMAIN',
			RuleConditionType::SubjectContains => 'MAIL_LABEL_RULE_CONDITION_SUBJECT_CONTAINS',
			RuleConditionType::Recipient => 'MAIL_LABEL_RULE_CONDITION_RECIPIENT',
			RuleConditionType::HasAttachments => 'MAIL_LABEL_RULE_CONDITION_HAS_ATTACHMENTS',
		};
	}

	/**
	 * @param MessageContext $message
	 */
	private function senderDomain(array $message): string
	{
		$email = (string)($message['senderEmail'] ?? '');
		$separator = mb_strrpos($email, '@');

		return $separator === false ? '' : mb_substr($email, $separator + 1);
	}

	/**
	 * A rule on a company domain covers its subdomains as well: a mailing list usually sends from
	 * one of them. The dot keeps a domain that merely ends with the same letters out.
	 */
	private function coversDomain(string $value, string $domain): bool
	{
		if ($this->equalsIgnoringCase($value, $domain))
		{
			return true;
		}

		return str_ends_with(mb_strtolower($domain), '.' . mb_strtolower($value));
	}

	/**
	 * @param MessageContext $message
	 */
	private function hasRecipient(string $value, array $message): bool
	{
		foreach ((array)($message['recipientEmails'] ?? []) as $recipient)
		{
			if ($this->equalsIgnoringCase($value, (string)$recipient))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param MessageContext $message
	 */
	private function hasAttachments(array $message): bool
	{
		return (bool)($message['hasAttachments'] ?? false);
	}

	private function equalsIgnoringCase(string $value, string $other): bool
	{
		return mb_strtolower($value) === mb_strtolower($other);
	}

	private function isEmail(string $value): bool
	{
		return (bool)check_email($value, true);
	}

	/**
	 * A domain is accepted when it can serve as the domain part of an address: one check keeps the
	 * sender and the sender domain conditions in agreement.
	 */
	private function isDomain(string $value): bool
	{
		return $this->isEmail('user@' . $value);
	}
}
