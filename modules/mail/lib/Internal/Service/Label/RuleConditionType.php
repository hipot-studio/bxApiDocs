<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

/**
 * Vocabulary of auto-label rule conditions. Case values travel to the client as is and are
 * stored in b_mail_user_label_rule_cond.TYPE, so they must stay within 32 chars and never change.
 * Everything else about a condition - value type, validation, matching, title - lives in
 * RuleConditionRegistry.
 */
enum RuleConditionType: string
{
	case Sender = 'sender';
	case SenderDomain = 'sender_domain';
	case SubjectContains = 'subject_contains';
	case Recipient = 'recipient';
	case HasAttachments = 'has_attachments';
}
