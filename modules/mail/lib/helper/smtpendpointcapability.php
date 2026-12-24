<?php

namespace Bitrix\Mail\Helper;

use Bitrix\Main\Mail\Sender;
use Bitrix\Main\Result;

/**
 * The only place where mail asks for the public mail server endpoint API of the main module.
 * Each class and method is checked separately: a main module released before that API keeps
 * the connections and the sending of mail as they were before it.
 */
final class SmtpEndpointCapability
{
	/**
	 * @return \Bitrix\Main\Mail\Smtp\PublicEndpointResolver|null Null when the main module has no resolver
	 */
	public static function createResolver()
	{
		$class = \Bitrix\Main\Mail\Smtp\PublicEndpointResolver::class;
		if (
			!class_exists($class)
			|| !method_exists($class, 'isEnforced')
			|| !method_exists($class, 'resolvePublicEndpoint')
		)
		{
			return null;
		}

		return new $class();
	}

	/**
	 * Validates the SMTP settings of a mailbox sender, with the public endpoint check
	 * when the main module has it.
	 *
	 * @param bool $observe Whether the main module reports the authentication outcome into $observed
	 */
	public static function prepareMailboxSmtpConfig(array &$smtp, &$observed = null, bool $observe = false): Result
	{
		if (method_exists(Sender::class, 'prepareMailboxSmtpConfigForSender'))
		{
			return Sender::prepareMailboxSmtpConfigForSender($smtp, $observed);
		}

		return $observe
			? Sender::prepareSmtpConfigForSender($smtp, $observed)
			: Sender::prepareSmtpConfigForSender($smtp)
		;
	}

	/**
	 * Marks the sending context as going to a server the user has set, when the main module can pin it.
	 *
	 * @param \Bitrix\Main\Mail\Context $context
	 */
	public static function markMailUserSmtpEndpoint($context): void
	{
		if (method_exists($context, 'markMailUserSmtpEndpoint'))
		{
			$context->markMailUserSmtpEndpoint();
		}
	}
}
